<?php

namespace App\Domain\Tenancy\Actions;

use App\Domain\Billing\KeptInvoices;
use App\Domain\Billing\SaasFinanceReport;
use App\Domain\Crm\StudioImages;
use App\Domain\Entitlements\Actions\ManageQuota;
use App\Domain\Entitlements\Actions\ManageSubscriptions;
use App\Domain\Entitlements\Actions\RunPlanMutation;
use App\Domain\Entitlements\PlanConflict;
use App\Domain\Entitlements\QuotaResource;
use App\Domain\Identity\Actions\AccountInvitations;
use App\Domain\Identity\Actions\RevokeSessions;
use App\Domain\Identity\Models\PlatformUser;
use App\Domain\Identity\Panel;
use App\Domain\Platform\Actions\PlatformSettings;
use App\Domain\Platform\Actions\QueueCompanyDocument;
use App\Domain\Platform\Actions\RecordPlatformAudit;
use App\Domain\Platform\Actions\SaasEmails;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Domain\WhatsApp\LinkedNumbers;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Filesystem\FilesystemManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ManageCompanies
{
    public function __construct(
        private RunPlanMutation $mutations,
        private AccountInvitations $invitations,
        private RecordPlatformAudit $audit,
        private RevokeSessions $sessions,
        private ManageQuota $quota,
        private TenantContext $context,
        private ManageSubscriptions $subscriptions,
        private QueueCompanyDocument $documents,
    ) {}

    public function create(PlatformUser $actor, array $data): array
    {
        $profile = $this->profile($data) + ['slug' => $data['slug']];
        $ownerPassword = is_string($data['owner_password'] ?? null) ? trim($data['owner_password']) : '';
        if ($ownerPassword !== '') {
            Gate::forUser($actor)->authorize('manageAccess', Tenant::class);
        }
        $plan = array_intersect_key($data, array_flip(['plan', 'cycle', 'initial_status']));
        $uploads = $data['documents'] ?? [];
        ksort($uploads);
        $files = [];
        if ($uploads !== []) {
            Gate::forUser($actor)->authorize('manageAccess', Tenant::class);
            foreach ($uploads as $type => $file) {
                $files[$type] = $this->documents->inspect($file, 'documents.'.$type);
            }
        }
        $payload = $profile + $plan + ['direct_password' => $ownerPassword !== ''] + ($files === [] ? [] : ['documents' => $files]);
        $paths = [];
        try {
            return $this->mutations->handle($actor, $data['request_key'], 'company.create', $payload, function () use ($actor, $data, $profile, $plan, $files, $uploads, $ownerPassword, &$paths) {
                $company = new Tenant;
                if ($ownerPassword !== '') {
                    Gate::forUser($actor->fresh())->authorize('manageAccess', Tenant::class);
                }
                $company->forceFill($profile)->save();
                // Every workspace has a private token from day one, so the device check always applies.
                app(WorkspaceDeviceToken::class)->ensureTenantToken((int) $company->getKey());
                if ($ownerPassword !== '') {
                    $ownerEmail = mb_strtolower(trim($profile['contact_email']));
                    $ownerUser = User::query()->where('normalized_email', $ownerEmail)->first();
                    if ($ownerUser === null) {
                        $ownerUser = new User;
                        $ownerUser->forceFill([
                            'public_id' => (string) Str::ulid(),
                            'name' => $profile['contact_name'],
                            'email' => $ownerEmail,
                            'password' => Hash::make($ownerPassword),
                            'email_verified_at' => now(),
                            'status' => 'active',
                            'security_version' => 1,
                        ])->save();
                    } else {
                        // Whoever registered this email first would be handed the new studio with a
                        // password the admin never set. Only the invitation proves who owns the inbox.
                        throw ValidationException::withMessages(['owner_password' => 'An account with this contact email already exists, so a password cannot be set here. Leave the owner password empty to send an owner invitation, or use a different contact email.']);
                    }
                    DB::table('memberships')->insert([
                        'public_id' => (string) Str::ulid(),
                        'tenant_id' => $company->id,
                        'user_id' => $ownerUser->id,
                        'role' => 'owner',
                        'status' => 'active',
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                    // An invited owner gets the PIN inside the invitation email instead.
                    app(EmailWorkspacePin::class)->queue((int) $company->getKey(), $ownerEmail);
                }
                if (isset($plan['plan'])) {
                    $defaultTrialDays = max(1, min(90, (int) (app(PlatformSettings::class)->read('general')['default_trial_days'] ?? 14)));
                    $assignment = ['request_key' => $data['request_key'], 'tenant' => $company->public_id, 'trial_days' => $defaultTrialDays] + $plan;
                    if ($plan['initial_status'] === 'active') {
                        $this->subscriptions->activateFree($actor, $assignment);
                    } else {
                        $this->subscriptions->startTrial($actor, $assignment);
                    }
                }
                if ($files !== []) {
                    Gate::forUser($actor->fresh())->authorize('manageAccess', Tenant::class);
                    foreach ($files as $type => $metadata) {
                        $id = (string) Str::ulid();
                        $paths[$id] = $company->id.'/'.$id;
                        $this->documents->stage($company->id, $actor->id, $id, QueueCompanyDocument::ONBOARDING_TYPES[$type], $uploads[$type], $metadata, $type);
                    }
                }
                $this->audit->handle($actor->id, 'company.created', $company->public_id, $company->id, changes: [
                    'owner_access' => $ownerPassword !== '' ? 'direct_password' : 'invitation',
                ]);
                if ($ownerPassword === '') {
                    $this->invitations->issue($actor, Panel::Workspace, 'owner', $company->id, $profile['contact_name'], $profile['contact_email']);
                }

                return ['body' => ['company' => $company->public_id], 'status' => 201];
            }, Tenant::class);
        } catch (PlanConflict $conflict) {
            // The slug is the workspace's address, so two companies cannot share one. The form says so
            // next to the field and keeps what was typed, instead of a page about plans.
            $cause = $conflict->getPrevious();
            if ($cause instanceof UniqueConstraintViolationException && str_contains($cause->getMessage(), 'tenants_slug_unique')) {
                throw ValidationException::withMessages(['slug' => 'Another company already uses this workspace slug. Choose a different one.']);
            }
            throw $conflict;
        } finally {
            $this->documents->removeRolledBackFiles($paths);
        }
    }

    public function update(PlatformUser $actor, string $id, array $data): array
    {
        $profile = $this->profile($data);

        return $this->change($actor, $id, $data, 'company.updated', $profile, function (Tenant $company) use ($profile) {
            $company->forceFill($profile);
            if ($company->isDirty('contact_email')) {
                $this->invitations->revokePendingWorkspaceOwners($company->id);
            }

            return ['fields' => array_keys($company->getDirty())];
        });
    }

    public function status(PlatformUser $actor, string $id, array $data): array
    {
        // Suspending signs every member of the studio out at once, so only the SaaS owner may do it.
        // Operations staff can still bring a suspended company back.
        if ($data['status'] === 'suspended') {
            Gate::forUser($actor)->authorize('manageAccess', Tenant::class);
        }

        return $this->change($actor, $id, $data, 'company.status', ['status' => $data['status']], function (Tenant $company, PlatformUser $current) use ($data) {
            if ($data['status'] === 'suspended') {
                Gate::forUser($current)->authorize('manageAccess', Tenant::class);
            }
            $before = $company->status;
            if ($before === $data['status']) {
                throw new PlanConflict('The company already has this status.');
            }
            $company->status = $data['status'];
            if ($company->status === 'suspended') {
                DB::table('sessions')->where('panel', 'workspace')->where('tenant_id', $company->id)->delete();
                DB::table('account_invitations')->where('tenant_id', $company->id)->whereNull('accepted_at')->whereNull('revoked_at')->update(['revoked_at' => now()]);
                app(SaasEmails::class)->enqueue($company->id, 'account-suspension', 'revision:'.$company->revision, []);
            }

            return ['from' => $before, 'to' => $company->status];
        });
    }

    public function inviteOwner(PlatformUser $actor, string $id, array $data): array
    {
        return $this->change($actor, $id, $data, 'company.owner-invited', [], function (Tenant $company, PlatformUser $current) {
            Gate::forUser($current)->authorize('manageAccess', Tenant::class);
            if ($company->status !== 'active' || ! $company->contact_email || ! $company->contact_name || DB::table('memberships')->where('tenant_id', $company->id)->where('role', 'owner')->where('status', 'active')->exists()) {
                throw new PlanConflict('An active company with a contact and no active owner is required.');
            }
            $this->invitations->issue($current, Panel::Workspace, 'owner', $company->id, $company->contact_name, $company->contact_email);

            return [];
        });
    }

    public function updateMember(PlatformUser $actor, string $id, string $member, array $data): array
    {
        $next = ['role' => $data['role'], 'status' => $data['status']];

        return $this->change($actor, $id, $data, 'company.member-updated', $next + ['member' => $member], function (Tenant $company, PlatformUser $current) use ($member, $next) {
            Gate::forUser($current)->authorize('manageAccess', Tenant::class);
            abort_unless($company->status === 'active', 409);
            $row = DB::table('memberships')->where('tenant_id', $company->id)->where('public_id', $member)->lockForUpdate()->firstOrFail();
            abort_if($row->role === 'owner' || $row->status === 'revoked', 403, 'The owner and revoked memberships cannot be changed here.');
            if ($row->role === $next['role'] && $row->status === $next['status']) {
                throw new PlanConflict('The membership already has this role and status.');
            }
            $reference = $row->quota_reference ?? 'membership:'.$row->public_id;
            if ($row->status !== $next['status'] && DB::table('tenant_subscriptions')->where('tenant_id', $company->id)->exists()) {
                $this->context->set($company->id);
                try {
                    if ($next['status'] === 'active' && in_array($row->status, ['suspended', 'revoked'], true)) {
                        $reference = 'membership:'.$row->public_id.':'.$company->revision;
                        $this->quota->reserve(QuotaResource::Seats, $reference);
                    } elseif (in_array($row->status, ['active', 'invited'], true) && in_array($next['status'], ['suspended', 'revoked'], true)) {
                        $this->quota->release(QuotaResource::Seats, $reference);
                    }
                } finally {
                    $this->context->clear();
                }
            }
            DB::table('memberships')->where('id', $row->id)->update($next + ['custom_role_id' => null, 'quota_reference' => $reference, 'updated_at' => now()]);
            $this->sessions->handle(User::query()->lockForUpdate()->findOrFail($row->user_id));

            return ['membership' => $member, 'from' => ['role' => $row->role, 'status' => $row->status], 'to' => $next];
        });
    }

    /**
     * Issue a new workspace PIN and email it to everyone who signs in with it.
     *
     * @return int how many people the new PIN was sent to
     */
    public function rotatePin(PlatformUser $actor, string $id, bool $signOutMembers): int
    {
        return DB::transaction(function () use ($actor, $id, $signOutMembers): int {
            $company = $this->companyForPin($actor, $id);
            app(WorkspaceDeviceToken::class)->rotateTenantToken((int) $company->id, $signOutMembers);
            $emails = app(EmailWorkspacePin::class);
            $recipients = $emails->recipients((int) $company->id);
            foreach ($recipients as $email) {
                $emails->queue((int) $company->id, $email, changed: true);
            }
            $this->audit->handle($actor->id, 'company.workspace-pin.changed', $company->public_id, $company->id, ['recipients' => count($recipients), 'sign_out_members' => $signOutMembers]);

            return count($recipients);
        }, 3);
    }

    /**
     * Email the current PIN to the company's owner again.
     *
     * @return list<string> the addresses it was sent to
     */
    public function emailPin(PlatformUser $actor, string $id): array
    {
        return DB::transaction(function () use ($actor, $id): array {
            $company = $this->companyForPin($actor, $id);
            $emails = app(EmailWorkspacePin::class);
            $recipients = $emails->recipients((int) $company->id, ownersOnly: true);
            if ($recipients === []) {
                throw new PlanConflict('This company has no active or invited owner yet. Invite the owner first.');
            }
            foreach ($recipients as $email) {
                $emails->queue((int) $company->id, $email);
            }
            $this->audit->handle($actor->id, 'company.workspace-pin.emailed', $company->public_id, $company->id, ['recipients' => count($recipients)]);

            return $recipients;
        }, 3);
    }

    private function companyForPin(PlatformUser $actor, string $id): Tenant
    {
        Gate::forUser($actor)->authorize('manageAccess', Tenant::class);
        $company = Tenant::query()->where('public_id', $id)->lockForUpdate()->firstOrFail();
        if ($company->status !== 'active') {
            throw new PlanConflict('Reactivate the company before sending its workspace PIN.');
        }

        return $company;
    }

    private function change(PlatformUser $actor, string $id, array $data, string $operation, array $payload, callable $apply): array
    {
        $revision = (int) $data['revision'];

        return $this->mutations->handle($actor, $data['request_key'], $operation, ['company' => $id, 'revision' => $revision] + $payload, function () use ($actor, $id, $revision, $operation, $apply) {
            $company = Tenant::query()->where('public_id', $id)->lockForUpdate()->firstOrFail();
            if ((int) $company->revision !== $revision) {
                throw new PlanConflict('This company changed. Refresh before making another change.');
            }
            $changes = $apply($company, $actor->fresh());
            $company->revision = $revision + 1;
            $company->save();
            $this->audit->handle($actor->id, $operation, $id, $company->id, $changes);

            return ['body' => ['company' => $id, 'revision' => $company->revision], 'status' => 200];
        }, Tenant::class);
    }

    /** @param array{request_key: string, revision: int|string} $data */
    public function delete(PlatformUser $actor, string $id, array $data): array
    {
        Gate::forUser($actor)->authorize('manageAccess', Tenant::class);
        $revision = (int) $data['revision'];

        return $this->mutations->handle($actor, $data['request_key'], 'company.deleted', ['company' => $id, 'revision' => $revision], function () use ($actor, $id, $revision): array {
            Gate::forUser($actor->fresh())->authorize('manageAccess', Tenant::class);
            $company = Tenant::query()->where('public_id', $id)->lockForUpdate()->firstOrFail();
            if ((int) $company->revision !== $revision) {
                throw new PlanConflict('This company changed. Refresh before deleting it.');
            }
            $tenantId = (int) $company->id;
            $name = (string) $company->name;
            $slug = (string) $company->slug;

            // S-08: Collect tenant private files before deleting DB rows so disk cleanup runs after commit
            $companyDocIds = DB::table('company_documents')->where('tenant_id', $tenantId)->pluck('public_id')->all();
            $clientDocIds = DB::table('client_documents')->where('tenant_id', $tenantId)->pluck('public_id')->all();
            $visitPaths = DB::table('lead_task_attachments')->where('tenant_id', $tenantId)->pluck('stored_path')->all();
            $proofPaths = DB::table('manual_subscription_payments')->where('tenant_id', $tenantId)->whereNotNull('proof_path')->pluck('proof_path')->all();

            $chatPaths = DB::table('support_messages')->where('tenant_id', $tenantId)->whereNotNull('attachment_path')->pluck('attachment_path')->all();

            $linkedPhones = DB::table('whatsapp_channels')->where('tenant_id', $tenantId)->where('type', LinkedNumbers::TYPE)->where('status', '<>', 'disconnected')->pluck('phone_number_id')->values()->all();

            // Invoices and refunds are accounting records and stay. A database without that update keeps their totals.
            $invoices = app(KeptInvoices::class);
            $keepsInvoices = $invoices->available();
            if ($keepsInvoices) {
                $invoices->keep($tenantId);
            } else {
                app(SaasFinanceReport::class)->archiveCompany($tenantId);
            }

            // Break nullable self-references / cross-references before deleting
            DB::table('boq_quotations')->where('tenant_id', $tenantId)->update(['previous_id' => null]);
            DB::table('boq_template_lines')->where('tenant_id', $tenantId)->update(['current_calculation_id' => null]);
            DB::table('boq_template_groups')->where('tenant_id', $tenantId)->update(['parent_id' => null]);
            DB::table('boq_catalogue_items')->where('tenant_id', $tenantId)->update(['current_version_id' => null]);
            DB::table('billing_orders')->where('tenant_id', $tenantId)->update(['upgrade_from_subscription_id' => null]);
            if (DB::getSchemaBuilder()->hasColumn('leads', 'distribution_rule_id')) {
                DB::table('leads')->where('tenant_id', $tenantId)->update(['distribution_rule_id' => null]);
            }

            $orderedTables = [
                'support_notification_outbox', 'support_ticket_events', 'support_reads', 'support_messages', 'support_tickets',
                'client_document_events', 'client_documents',
                'whatsapp_webhook_receipts', 'whatsapp_campaign_recipients', 'whatsapp_messages', 'whatsapp_campaigns', 'whatsapp_templates',
                'whatsapp_conversations', 'whatsapp_contacts', 'whatsapp_channel_members', 'whatsapp_channels',
                'lead_conversions', 'projects', 'clients',
                'boq_quotation_remarks', 'boq_quotation_deliveries', 'boq_quotation_events', 'boq_quotations', 'boq_quotation_sequences',
                'boq_workspace_versions', 'boq_line_calculations', 'boq_template_lines', 'boq_template_groups', 'boq_template_requests', 'boq_templates',
                'boq_catalogue_item_versions', 'boq_catalogue_items', 'boq_subcategories', 'boq_categories', 'boq_units',
                'integration_conversion_deliveries', 'integration_webhook_receipts', 'integration_form_mappings', 'integration_connections',
                'lead_distribution_logs', 'lead_distribution_targets', 'lead_distribution_conditions', 'lead_distribution_rules',
                'lead_boq_assignments', 'lead_boq_requests', 'site_visit_locations',
                'lead_task_attachments', 'lead_tasks', 'site_visit_statuses', 'call_logs', 'lead_activity', 'lead_form_responses', 'lead_questionnaire_shares', 'lead_form_versions', 'lead_forms', 'leads', 'lead_statuses',
                'saas_refunds', 'saas_invoices', 'manual_subscription_payments',
                'billing_captures', 'billing_mandate_charges', 'billing_mandates', 'billing_order_requests', 'billing_orders',
                'subscription_period_grants', 'subscription_events', 'renewal_work', 'quota_claims', 'entitlement_usage', 'tenant_subscriptions',
                'company_documents', 'account_invitations', 'ai_connections', 'saas_email_outbox', 'platform_announcements', 'workspace_settings', 'sessions', 'personal_access_tokens', 'memberships', 'workspace_roles',
            ];

            foreach (array_diff($orderedTables, $keepsInvoices ? ['saas_refunds', 'saas_invoices'] : []) as $table) {
                DB::table($table)->where('tenant_id', $tenantId)->delete();
            }

            DB::table('platform_work_tasks')->where('tenant_id', $tenantId)->update(['tenant_id' => null]);
            DB::table('platform_audit_events')->where('tenant_id', $tenantId)->update(['tenant_id' => null]);

            DB::table('tenants')->where('id', $tenantId)->delete();

            $this->audit->handle($actor->id, 'company.deleted', $id, null, ['name' => $name, 'slug' => $slug]);

            DB::afterCommit(static function () use ($tenantId, $companyDocIds, $clientDocIds, $visitPaths, $proofPaths, $chatPaths, $linkedPhones): void {
                app(LinkedNumbers::class)->forget($linkedPhones);
                foreach ($companyDocIds as $docId) {
                    Storage::disk('company-documents')->delete($tenantId.'/'.$docId);
                }
                Storage::disk('company-documents')->deleteDirectory((string) $tenantId);
                $clientDocsDisk = app(FilesystemManager::class)->createLocalDriver(config('client_documents.disk'));
                foreach ($clientDocIds as $docId) {
                    $clientDocsDisk->delete($tenantId.'/'.$docId);
                }
                $clientDocsDisk->deleteDirectory((string) $tenantId);
                Storage::disk('local')->deleteDirectory('tenants/'.$tenantId.'/whatsapp');
                $quotationsDir = storage_path('app/private/quotations/'.$tenantId);
                if (is_dir($quotationsDir)) {
                    File::deleteDirectory($quotationsDir);
                }
                $privateRoot = realpath(storage_path('app/private'));
                if (is_string($privateRoot)) {
                    $tenantPrefix = 'tenants/'.$tenantId.'/';
                    foreach ($visitPaths as $rel) {
                        if (! is_string($rel) || ! str_starts_with(str_replace('\\', '/', $rel), $tenantPrefix)) {
                            continue;
                        }
                        $full = realpath(storage_path('app/private/'.ltrim($rel, '/\\')));
                        if (is_string($full) && str_starts_with($full, $privateRoot.DIRECTORY_SEPARATOR)) {
                            File::delete($full);
                        }
                    }
                    foreach ($proofPaths as $rel) {
                        if (! is_string($rel) || $rel === '') {
                            continue;
                        }
                        Storage::disk('local')->delete($rel);
                    }
                    foreach ($chatPaths as $rel) {
                        Storage::disk('local')->delete((string) $rel);
                    }
                    $tenantFolder = storage_path('app/private/tenants/'.$tenantId);
                    if (is_dir($tenantFolder)) {
                        File::deleteDirectory($tenantFolder);
                    }
                    foreach (['workspace-logos', StudioImages::FOLDER] as $folder) {
                        File::deleteDirectory(storage_path('app/private/'.$folder.'/'.$tenantId));
                    }
                }
            });

            return ['body' => ['deleted' => true, 'company' => $id], 'status' => 200];
        }, Tenant::class);
    }

    private function profile(array $data): array
    {
        return ['name' => $data['name'], 'contact_name' => $data['contact_name'], 'contact_email' => mb_strtolower($data['contact_email']), 'city' => $data['city'] ?? null, 'phone' => $data['phone'] ?? null]
            + array_intersect_key($data, array_flip(['business_type', 'business_address', 'gstin', 'registration_reference', 'onboarding_notes']));
    }
}
