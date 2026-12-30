<?php

namespace App\Domain\Support;

use App\Domain\Entitlements\PlanConflict;
use App\Domain\Identity\Models\PlatformUser;
use App\Domain\Identity\Panel;
use App\Domain\Identity\Permission;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use App\Support\FriendlyUrl;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

class SupportTickets
{
    public function __construct(private TenantContext $tenant) {}

    public function listing(Panel $panel): Builder
    {
        return DB::table('support_tickets')
            ->when($panel === Panel::Workspace, fn (Builder $query) => $query->where('support_tickets.tenant_id', $this->tenant->id()));
    }

    /** @param array{path: string, name: string, mime: string, bytes: int, digest: string}|null $attachment */
    public function create(int $actor, string $key, string $subject, string $body, ?array $attachment = null): string
    {
        return DB::transaction(function () use ($actor, $key, $subject, $body, $attachment): string {
            $tenantId = $this->tenant->id();
            DB::table('tenants')->where('id', $tenantId)->where('status', 'active')->lockForUpdate()->firstOrFail();
            $this->authorizeActor(Panel::Workspace, $actor);
            $hash = hash('sha256', json_encode($attachment === null ? [$subject, $body] : [$subject, $body, $attachment['digest']], JSON_THROW_ON_ERROR));
            $query = $this->listing(Panel::Workspace)->where('created_by', $actor)->where('request_key', $key);
            $existing = $query->lockForUpdate()->first();
            if ($existing !== null) {
                if (! hash_equals($existing->request_hash, $hash)) {
                    throw new PlanConflict('This request has already been used for a different ticket.');
                }

                return $existing->public_id;
            }
            $publicId = (string) Str::ulid();
            $now = now();
            $ticket = DB::table('support_tickets')->insertGetId([
                'tenant_id' => $tenantId, 'public_id' => $publicId, 'created_by' => $actor, 'request_key' => $key,
                'request_hash' => $hash, 'subject' => $subject, 'created_at' => $now, 'updated_at' => $now,
            ]);
            FriendlyUrl::claim('support_tickets', $ticket, $subject);
            DB::table('support_messages')->insert([
                'tenant_id' => $tenantId, 'ticket_id' => $ticket, 'user_id' => $actor,
                'replay_key' => hash('sha256', 'first|'.$key), 'body' => $body, 'created_at' => $now,
            ] + self::attachmentColumns($attachment));
            $this->event($this->listing(Panel::Workspace)->where('id', $ticket)->firstOrFail(), Panel::Workspace, $actor, 'created');

            return $publicId;
        }, 3);
    }

    public function createFromPlatform(
        int $platformActor,
        string $companyPublicId,
        string $key,
        string $subject,
        string $body,
        string $priority = 'normal',
        ?string $assigneePublicId = null,
    ): string {
        return DB::transaction(function () use ($platformActor, $companyPublicId, $key, $subject, $body, $priority, $assigneePublicId): string {
            $this->authorizeActor(Panel::Platform, $platformActor);
            $tenant = DB::table('tenants')->where('public_id', $companyPublicId)->where('status', 'active')->lockForUpdate()->firstOrFail();
            $hash = hash('sha256', json_encode([$companyPublicId, $subject, $body, $priority], JSON_THROW_ON_ERROR));

            $existing = DB::table('support_tickets')
                ->where('tenant_id', $tenant->id)
                ->where('created_by_platform_user_id', $platformActor)
                ->where('request_key', $key)
                ->lockForUpdate()
                ->first();
            if ($existing !== null) {
                if (! hash_equals($existing->request_hash, $hash)) {
                    throw new PlanConflict('This request has already been used for a different ticket.');
                }

                return (string) $existing->public_id;
            }

            $assignee = $assigneePublicId === null || $assigneePublicId === ''
                ? null
                : PlatformUser::query()->where('public_id', $assigneePublicId)->where('status', 'active')->whereIn('role', ['owner', 'support'])->firstOrFail();

            $publicId = (string) Str::ulid();
            $now = now();
            $ticket = DB::table('support_tickets')->insertGetId([
                'tenant_id' => $tenant->id,
                'public_id' => $publicId,
                'created_by' => null,
                'created_by_platform_user_id' => $platformActor,
                'assigned_to' => $assignee !== null ? $assignee->id : $platformActor,
                'priority' => $priority,
                'request_key' => $key,
                'request_hash' => $hash,
                'subject' => $subject,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            FriendlyUrl::claim('support_tickets', $ticket, $subject);
            DB::table('support_messages')->insert([
                'tenant_id' => $tenant->id,
                'ticket_id' => $ticket,
                'platform_user_id' => $platformActor,
                'replay_key' => hash('sha256', 'platform-first|'.$key),
                'body' => $body,
                'created_at' => $now,
            ]);
            $this->event($this->listing(Panel::Platform)->where('id', $ticket)->firstOrFail(), Panel::Platform, $platformActor, 'created', [
                'priority' => $priority,
                'initiated_by' => 'platform',
            ]);

            return $publicId;
        }, 3);
    }

    public function messages(object $ticket): Builder
    {
        return DB::table('support_messages')->where('tenant_id', $ticket->tenant_id)->where('ticket_id', $ticket->id);
    }

    /**
     * @param  array{path: string, name: string, mime: string, bytes: int, digest: string}|null  $attachment
     * @return bool false when this reply was already saved by an earlier identical request
     */
    public function reply(Panel $panel, string $id, int $actor, string $key, string $body, ?array $attachment = null): bool
    {
        return DB::transaction(function () use ($panel, $id, $actor, $key, $body, $attachment): bool {
            $this->authorizeActor($panel, $actor);
            $query = FriendlyUrl::where($this->listing($panel), $id, 'support_tickets');
            $ticket = $query->lockForUpdate()->firstOrFail();
            if ($panel === Panel::Workspace) {
                DB::table('tenants')->where('id', $ticket->tenant_id)->where('status', 'active')->lockForUpdate()->firstOrFail();
            }
            $replayKey = hash('sha256', $panel->value.'|'.$actor.'|'.$key);
            $existing = $this->messages($ticket)->where('replay_key', $replayKey)->lockForUpdate()->first();
            if ($existing !== null) {
                if ($existing->body !== $body) {
                    throw new PlanConflict('This request has already been used for a different reply.');
                }

                return false;
            }
            if ($ticket->state !== 'open') {
                throw new PlanConflict($panel === Panel::Workspace
                    ? 'This ticket is closed. Open a new support ticket to continue.'
                    : 'Reopen the ticket before replying.');
            }
            $now = now();
            DB::table('support_messages')->insert([
                'tenant_id' => $ticket->tenant_id, 'ticket_id' => $ticket->id,
                $panel === Panel::Platform ? 'platform_user_id' : 'user_id' => $actor,
                'replay_key' => $replayKey, 'body' => $body, 'created_at' => $now,
            ] + self::attachmentColumns($attachment));
            $query->update(['updated_at' => $now]);
            $this->event($ticket, $panel, $actor, 'replied');

            return true;
        }, 3);
    }

    /**
     * Tell the customer the result of a payment check inside the same chat. The caller has already
     * authorised the finance decision, so this does not ask for the support permission as well.
     */
    public function postPaymentDecision(int $tenantId, int $ticketId, int $platformActor, string $reference, string $body): void
    {
        $ticket = DB::table('support_tickets')->where('tenant_id', $tenantId)->where('id', $ticketId)->lockForUpdate()->first();
        if ($ticket === null) {
            return;
        }
        $now = now();
        DB::table('support_messages')->insertOrIgnore([
            'tenant_id' => $tenantId, 'ticket_id' => $ticketId, 'platform_user_id' => $platformActor,
            'replay_key' => hash('sha256', 'payment|'.$reference), 'body' => $body, 'created_at' => $now,
        ]);
        DB::table('support_tickets')->where('id', $ticketId)->update(['updated_at' => $now]);
        $this->event($ticket, Panel::Platform, $platformActor, 'replied');
    }

    public function changeState(string $id, string $state, int $revision, Panel $panel = Panel::Platform, ?int $actor = null): void
    {
        DB::transaction(function () use ($id, $state, $revision, $panel, $actor): void {
            $actor ??= auth()->id();
            $this->authorizeActor($panel, $actor);
            $query = FriendlyUrl::where($this->listing($panel), $id, 'support_tickets');
            $ticket = $query->lockForUpdate()->firstOrFail();
            if ($panel === Panel::Workspace) {
                DB::table('tenants')->where('id', $ticket->tenant_id)->where('status', 'active')->lockForUpdate()->firstOrFail();
                if ($ticket->state === 'closed' && $state === 'open') {
                    throw new PlanConflict('Closed tickets cannot be reopened by workspace members. Open a new support ticket instead.');
                }
            }
            if ($ticket->state === $state) {
                return;
            }
            if ((int) $ticket->revision !== $revision) {
                throw new PlanConflict('This ticket changed. Refresh before updating it.');
            }
            $query->update(['state' => $state, 'revision' => $revision + 1, 'updated_at' => now()]);
            $this->event($ticket, $panel, $actor, 'state.changed', ['state' => $state]);
        }, 3);
    }

    public function metadata(string $id, int $actor, int $revision, string $priority, ?string $assignee): void
    {
        DB::transaction(function () use ($id, $actor, $revision, $priority, $assignee): void {
            $this->authorizeActor(Panel::Platform, $actor);
            $query = FriendlyUrl::where($this->listing(Panel::Platform), $id, 'support_tickets');
            $ticket = $query->lockForUpdate()->firstOrFail();
            if ((int) $ticket->revision !== $revision) {
                throw new PlanConflict('This ticket changed. Refresh before updating it.');
            }
            $user = $assignee === null ? null : PlatformUser::query()->where('public_id', $assignee)->where('status', 'active')->whereIn('role', ['owner', 'support'])->firstOrFail();
            $query->update(['priority' => $priority, 'assigned_to' => $user?->id, 'revision' => $revision + 1, 'updated_at' => now()]);
            $this->event($ticket, Panel::Platform, $actor, 'metadata.changed', ['priority' => $priority, 'assigned' => $user?->public_id]);
        }, 3);
    }

    public function unread(object $ticket, Panel $panel, int $actor): int
    {
        $cursor = DB::table('support_reads')->where('ticket_id', $ticket->id)->where('panel', $panel->value)->where('actor_id', $actor)->value('last_message_id') ?? 0;

        return $this->messages($ticket)->where('id', '>', $cursor)->whereNotNull($panel === Panel::Workspace ? 'platform_user_id' : 'user_id')->count();
    }

    public function acknowledge(Panel $panel, string $public, int $actor, int $message): void
    {
        DB::transaction(function () use ($panel, $public, $actor, $message): void {
            $this->authorizeActor($panel, $actor);
            $ticket = FriendlyUrl::where($this->listing($panel), $public, 'support_tickets')->lockForUpdate()->firstOrFail();
            if ($panel === Panel::Workspace) {
                DB::table('tenants')->where('id', $ticket->tenant_id)->where('status', 'active')->lockForUpdate()->firstOrFail();
            }
            $this->messages($ticket)->where('id', $message)->firstOrFail();
            $query = DB::table('support_reads')->where('tenant_id', $ticket->tenant_id)->where('ticket_id', $ticket->id)->where('panel', $panel->value)->where('actor_id', $actor);
            $previous = $query->first();
            if ($previous !== null && $previous->last_message_id >= $message) {
                return;
            }
            DB::table('support_reads')->upsert(['tenant_id' => $ticket->tenant_id, 'ticket_id' => $ticket->id, 'panel' => $panel->value, 'actor_id' => $actor,
                'last_message_id' => $message, 'created_at' => now(), 'updated_at' => now()], ['ticket_id', 'panel', 'actor_id'], ['last_message_id', 'updated_at']);
        }, 3);
    }

    /** @return array<string, int|string> */
    private static function attachmentColumns(?array $attachment): array
    {
        return $attachment === null ? [] : [
            'attachment_path' => $attachment['path'], 'attachment_name' => $attachment['name'],
            'attachment_mime' => $attachment['mime'], 'attachment_bytes' => $attachment['bytes'],
        ];
    }

    private function authorizeActor(Panel $panel, int $id): void
    {
        $model = $panel === Panel::Platform ? PlatformUser::class : User::class;
        $actor = $model::query()->whereKey($id)->where('status', 'active')->firstOrFail();
        Gate::forUser($actor)->authorize(($panel === Panel::Platform ? Permission::ManageSupport : Permission::ManageCompany)->value);
    }

    private function event(object $ticket, Panel $panel, int $actor, string $kind, array $details = []): void
    {
        $event = DB::table('support_ticket_events')->insertGetId(['tenant_id' => $ticket->tenant_id, 'ticket_id' => $ticket->id, 'kind' => $kind, 'panel' => $panel->value,
            'actor_id' => $actor, 'details' => json_encode($details, JSON_THROW_ON_ERROR), 'created_at' => now()]);
        app(SupportNotifications::class)->enqueue($ticket, $event, $panel);
    }
}
