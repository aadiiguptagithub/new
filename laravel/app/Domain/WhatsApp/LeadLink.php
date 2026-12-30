<?php

namespace App\Domain\WhatsApp;

use App\Domain\Crm\LeadDirectory;
use App\Domain\Crm\LeadDistributor;
use App\Domain\Crm\LeadIntake;
use App\Domain\Crm\LeadSource;
use App\Domain\Crm\LeadWork;
use App\Domain\Entitlements\EntitlementDenied;
use App\Domain\Entitlements\PlanConflict;
use App\Domain\Integrations\IntegrationPlan;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Turns WhatsApp contacts into leads through the same rules as every other lead source. */
class LeadLink
{
    public function __construct(private TenantContext $context, private LeadDirectory $leads, private LeadWork $work, private LeadDistributor $distributor, private Messenger $messenger) {}

    /** For numbers set to add every new contact. Does nothing once someone has decided. */
    public function addAutomatically(int $conversationId): void
    {
        [$conversation, $contact] = $this->load($conversationId);
        if ($contact->lead_state !== 'undecided' || IntegrationPlan::onHold($this->context->id())) {
            return;
        }
        $first = DB::table('whatsapp_messages')->where('conversation_id', $conversation->id)->where('direction', 'in')->whereNotNull('body')->orderBy('id')->value('body');
        $details = $this->details($contact->name, $contact->phone, $first === null ? null : Str::limit($first, 1000));
        if ($conversation->assignee_id !== null) {
            $details['assignee_id'] = (int) $conversation->assignee_id;
        }
        $lead = $this->leads->record($details, 'whatsapp-auto:'.$contact->public_id, null, deduplicate: $contact->phone !== null, publicSubmission: true);
        $this->link($contact, $lead);
    }

    /** @param  array{name: string, phone?: string|null, requirement?: string|null, assignee?: string|null, request_key: string}  $input */
    public function add(int $conversationId, array $input, Viewer $viewer): object
    {
        $this->requireRunningPlan();
        [$conversation, $contact] = $this->load($conversationId);
        // Somebody whose work was won is a client. When they ask for new work, that is a new lead.
        if ($contact->lead_state === 'lead' && $contact->lead_id !== null
            && ! DB::table('lead_conversions')->where('tenant_id', $this->context->id())->where('lead_id', $contact->lead_id)->exists()) {
            throw new PlanConflict('This contact is already a lead.');
        }
        $phone = null;
        if (filled($input['phone'] ?? null)) {
            $phone = WhatsAppModule::phone($input['phone']) ?? throw ValidationException::withMessages(['phone' => 'Enter a phone number with 10 to 15 digits.']);
        }
        $details = $this->details($input['name'], $phone ?? $contact->phone, $input['requirement'] ?? null);
        $tenantId = $this->context->id();
        if (filled($input['assignee'] ?? null)) {
            $member = $this->work->members()->where('member.public_id', $input['assignee'])->first()
                ?? throw ValidationException::withMessages(['assignee' => 'Choose an active teammate in this workspace.']);
            if (! $viewer->seesAllLeads && (int) $member->id !== $viewer->membershipId) {
                throw ValidationException::withMessages(['assignee' => 'You can assign a lead to yourself only.']);
            }
            if ($this->distributor->isMemberManagedByDistribution($tenantId, (int) $member->id)) {
                throw ValidationException::withMessages(['assignee' => 'Auto Distribution gives leads to this teammate. Leave the lead unassigned to follow its rules.']);
            }
            $details['assignee_id'] = (int) $member->id;
        } elseif (! $viewer->seesAllLeads && ! $this->distributor->hasActiveRules($tenantId)) {
            $details['assignee_id'] = $viewer->membershipId;
        }
        $lead = $this->leads->record($details, 'whatsapp:'.strtolower($input['request_key']), $viewer->userId, deduplicate: true,
            restrictMergeToMemberId: $viewer->seesAllLeads ? null : $viewer->membershipId);
        $this->link($contact, $lead, $input['name'], $phone);

        return $lead;
    }

    public function markNotLead(int $conversationId): void
    {
        [, $contact] = $this->load($conversationId);
        DB::table('whatsapp_contacts')->where('id', $contact->id)->update(['lead_state' => 'not_lead', 'lead_id' => null, 'updated_at' => now()]);
        $this->bump((int) $contact->id);
    }

    public function changeStage(int $conversationId, string $statusPublicId, Viewer $viewer): void
    {
        $this->requireRunningPlan();
        [$conversation, $contact] = $this->load($conversationId);
        $lead = $contact->lead_id === null ? null : DB::table('leads')->where('tenant_id', $this->context->id())->where('id', $contact->lead_id)->first(['public_id', 'assignee_id']);
        if ($lead === null || ! self::visible($lead->assignee_id, $viewer)) {
            throw new PlanConflict('You cannot change the stage of this lead.');
        }
        $this->leads->quickStatus($lead->public_id, $statusPublicId, $viewer->userId);
        $this->messenger->touch((int) $conversation->id);
    }

    /** Someone who may only see their own leads learns nothing about the lead of a teammate. */
    public static function visible(mixed $leadAssigneeId, Viewer $viewer): bool
    {
        return $viewer->seesAllLeads || (int) $leadAssigneeId === $viewer->membershipId;
    }

    /** @return array<string, mixed> */
    private function details(string $name, ?string $phone, ?string $requirement): array
    {
        return array_filter([
            'name' => Str::limit(trim($name), 116, '') ?: 'WhatsApp contact', 'phone' => $phone === null ? null : '+'.$phone,
            'source' => LeadSource::WhatsApp->value, 'requirements' => $requirement,
            'intake' => $phone === null ? null : LeadIntake::encode(['whatsapp' => '+'.$phone]),
        ], filled(...));
    }

    private function link(object $contact, object $lead, ?string $name = null, ?string $phone = null): void
    {
        $free = $phone !== null && $contact->phone === null
            && ! DB::table('whatsapp_contacts')->where('tenant_id', $this->context->id())->where('phone', $phone)->exists();
        DB::table('whatsapp_contacts')->where('id', $contact->id)->update(['lead_id' => $lead->id, 'lead_state' => 'lead', 'updated_at' => now()]
            + ($name !== null ? ['name' => $name] : []) + ($free ? ['phone' => $phone] : []));
        ChatOwner::followLead($this->context->id(), (int) $lead->id);
        $this->bump((int) $contact->id);
    }

    private function bump(int $contactId): void
    {
        DB::table('whatsapp_conversations')->where('tenant_id', $this->context->id())->where('contact_id', $contactId)
            ->update(['version' => DB::raw('version + 1'), 'updated_at' => now()]);
    }

    /** @return array{object, object} */
    private function load(int $conversationId): array
    {
        $conversation = DB::table('whatsapp_conversations')->where('tenant_id', $this->context->id())->where('id', $conversationId)->firstOrFail();

        return [$conversation, DB::table('whatsapp_contacts')->where('tenant_id', $this->context->id())->where('id', $conversation->contact_id)->firstOrFail()];
    }

    private function requireRunningPlan(): void
    {
        if (IntegrationPlan::lapsed($this->context->id())) {
            throw new EntitlementDenied('Your subscription has ended. Renew it in Plan & Billing to keep working on leads.');
        }
    }
}
