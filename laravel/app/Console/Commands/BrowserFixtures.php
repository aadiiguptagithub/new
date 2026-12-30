<?php

namespace App\Console\Commands;

use App\Domain\Identity\Models\PlatformUser;
use App\Domain\Tenancy\Models\Tenant;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class BrowserFixtures extends Command
{
    protected $signature = 'foundation:browser-fixtures {--cleanup}';

    protected $description = 'Provision disposable browser accounts only in the isolated test schema';

    public function handle(): int
    {
        if (! app()->environment('testing') || ! str_ends_with((string) DB::connection()->getDatabaseName(), '_test')) {
            $this->error('An isolated testing database is required.');

            return self::FAILURE;
        }
        $path = base_path('../.tools/day01-browser.json');
        if ($this->option('cleanup')) {
            if (file_exists($path)) {
                $fixture = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
                $invitedUsers = [];
                if (Schema::hasTable('account_invitations')) {
                    $invitations = DB::table('account_invitations as i')->join('tenants as t', 't.id', '=', 'i.tenant_id')
                        ->where('i.issued_by', $fixture['platform']['id'])->where('i.panel', 'workspace')->where('t.slug', 'like', 'browser-day2-%')
                        ->get(['i.tenant_id', 'i.email']);
                    $fixture['tenant_ids'] = array_values(array_unique(array_merge($fixture['tenant_ids'], $invitations->pluck('tenant_id')->all())));
                    $invitedUsers = DB::table('users')->whereIn('normalized_email', $invitations->pluck('email'))->pluck('id')->all();
                    DB::table('account_invitations')->where('issued_by', $fixture['platform']['id'])->delete();
                    DB::table('platform_audit_events')->where('actor_id', $fixture['platform']['id'])->orWhereIn('tenant_id', $fixture['tenant_ids'])->delete();
                }
                // Remove only business records owned by these disposable browser fixtures.
                foreach (['whatsapp_webhook_receipts', 'whatsapp_campaign_recipients', 'whatsapp_messages', 'whatsapp_campaigns', 'whatsapp_templates', 'whatsapp_conversations', 'whatsapp_contacts', 'whatsapp_channel_members', 'whatsapp_channels', 'support_notification_outbox', 'support_ticket_events', 'support_reads', 'support_messages', 'support_tickets', 'workspace_settings', 'saas_email_outbox', 'lead_form_responses', 'lead_questionnaire_shares', 'lead_form_versions', 'lead_forms', 'lead_tasks', 'lead_activity', 'leads', 'lead_statuses'] as $table) {
                    if (Schema::hasTable($table)) {
                        DB::table($table)->whereIn('tenant_id', $fixture['tenant_ids'])->delete();
                    }
                }
                if (Schema::hasTable('tenant_subscriptions')) {
                    foreach (['renewal_work', 'subscription_period_grants', 'quota_claims', 'subscription_events', 'entitlement_usage', 'tenant_subscriptions'] as $table) {
                        if (Schema::hasTable($table)) {
                            DB::table($table)->whereIn('tenant_id', $fixture['tenant_ids'])->delete();
                        }
                    }
                    $planIds = DB::table('plans')->where('created_by', $fixture['platform']['id'])->pluck('id');
                    DB::table('plans')->whereIn('id', $planIds)->update(['status' => 'draft', 'latest_version_id' => null, 'published_version_id' => null]);
                    DB::table('plan_events')->whereIn('plan_id', $planIds)->delete();
                    DB::table('plan_versions')->whereIn('plan_id', $planIds)->delete();
                    DB::table('plans')->whereIn('id', $planIds)->delete();
                    DB::table('idempotency_keys')->where('scope', 'atelier:testing:platform:actor:'.$fixture['platform']['id'])->delete();
                }
                foreach (['platform', 'workspace'] as $panel) {
                    $id = $fixture[$panel]['id'];
                    DB::table('sessions')->where('panel', $panel)->where('user_id', $id)->delete();
                    if ($panel === 'workspace') {
                        DB::table('memberships')->where('user_id', $id)->delete();
                    }
                    DB::table($panel === 'platform' ? 'platform_users' : 'users')->where('id', $id)->delete();
                }
                if ($invitedUsers !== []) {
                    DB::table('sessions')->where('panel', 'workspace')->whereIn('user_id', $invitedUsers)->delete();
                    DB::table('memberships')->whereIn('user_id', $invitedUsers)->whereIn('tenant_id', $fixture['tenant_ids'])->delete();
                    DB::table('users')->whereIn('id', $invitedUsers)->delete();
                }
                DB::table('tenants')->whereIn('id', $fixture['tenant_ids'])->delete();
                unlink($path);
            }

            return self::SUCCESS;
        }
        $this->callSilent('foundation:browser-fixtures', ['--cleanup' => true]);
        $fixture = DB::transaction(function () {
            $suffix = strtolower((string) Str::ulid());
            $result = ['tenant_ids' => []];
            foreach (['platform' => PlatformUser::class, 'workspace' => User::class] as $panel => $model) {
                $password = bin2hex(random_bytes(20));
                $account = $model::create(['name' => 'Browser '.ucfirst($panel), 'email' => $panel.'.'.$suffix.'@example.test', 'password' => $password]);
                $account->markEmailAsVerified();
                $result[$panel] = ['id' => $account->id, 'email' => $account->email, 'password' => $password];
            }
            foreach (['A' => 'owner', 'B' => 'viewer'] as $name => $role) {
                $tenant = Tenant::create(['name' => 'Browser Studio '.$name, 'slug' => $suffix.'-'.strtolower($name)]);
                DB::table('memberships')->insert(['public_id' => (string) Str::ulid(), 'tenant_id' => $tenant->id, 'user_id' => $result['workspace']['id'], 'role' => $role, 'status' => 'active']);
                $result['tenant_ids'][] = $tenant->id;
            }

            return $result;
        });
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0700, true);
        }
        file_put_contents($path, json_encode($fixture, JSON_THROW_ON_ERROR));
        $this->info('Disposable browser accounts created; credentials remain in ignored private storage.');

        return self::SUCCESS;
    }
}
