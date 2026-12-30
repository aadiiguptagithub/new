<?php

namespace App\Domain\WhatsApp;

use App\Domain\Crm\LeadWork;
use App\Domain\Crm\WorkspaceSettings;
use App\Domain\Entitlements\PlanConflict;
use App\Domain\Tenancy\TenantContext;
use App\Domain\WhatsApp\Jobs\RemoveLinks;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/** The WhatsApp numbers of a company: connecting, testing, who may use them and their settings. */
class Channels
{
    /** Numbers added but not scanned yet. They use no place of the plan, so their number is kept small. */
    private const MAX_UNSCANNED = 3;

    /** Stored in place of a number when Meta sets no daily limit. */
    public const UNLIMITED = 4000000000;

    /** What happens with a new chat: a person decides, it becomes a lead, or the workspace setting applies. */
    public const LEAD_MODES = ['default', 'ask', 'auto'];

    public const UNREADABLE = 'The saved access of this number cannot be opened, because the APP_KEY of the server was changed. Ask the person who runs your server to add the old key to APP_PREVIOUS_KEYS, or connect the number again.';

    private const SECRETS = ['access_token', 'app_secret', 'verify_token', 'pin'];

    public function __construct(private TenantContext $context, private GraphClient $graph, private BridgeClient $bridge, private LeadWork $work, private WorkspaceSettings $settings) {}

    public function rows(): Builder
    {
        return DB::table('whatsapp_channels as channel')->where('channel.tenant_id', $this->context->id());
    }

    public function find(string $publicId): object
    {
        return $this->rows()->where('channel.public_id', $publicId)->firstOrFail();
    }

    /** Numbers that Meta runs. Only these have templates, campaigns and credentials. */
    public function official(): Builder
    {
        return $this->rows()->where('channel.type', 'official');
    }

    public function findOfficial(string $publicId): object
    {
        $row = $this->find($publicId);
        if ($row->type !== 'official') {
            throw new PlanConflict($row->name.' is linked with a QR code. This needs a number on the official WhatsApp API.');
        }

        return $row;
    }

    /** The numbers a member may read and answer. */
    public function forMember(int $membershipId): Builder
    {
        return $this->rows()->whereExists(fn (Builder $member) => $member->selectRaw('1')->from('whatsapp_channel_members as access')
            ->whereColumn('access.tenant_id', 'channel.tenant_id')->whereColumn('access.channel_id', 'channel.id')
            ->where('access.membership_id', $membershipId));
    }

    /** @return array{public_id: string, name: string, type: string, phone: string|null, status: string} */
    public static function badge(object $row): array
    {
        return ['public_id' => $row->public_id, 'name' => $row->name, 'type' => $row->type, 'phone' => $row->phone, 'status' => $row->status];
    }

    /** @return list<array<string, mixed>> disconnected numbers are left out; their chats stay readable */
    public function overview(): array
    {
        $rows = $this->rows()->where('channel.status', '<>', 'disconnected')->orderByDesc('channel.is_default')->orderBy('channel.id')->get();
        $staff = DB::table('whatsapp_channel_members as access')
            ->joinSub($this->work->members(), 'member', 'member.id', '=', 'access.membership_id')
            ->where('access.tenant_id', $this->context->id())->orderBy('member.name')
            ->get(['access.channel_id', 'member.public_id', 'member.name'])->groupBy('channel_id');
        $used = [];

        return $rows->map(function (object $row) use ($staff, &$used): array {
            $used[$row->waba_id] ??= $this->usedToday($row->waba_id);

            return $this->present($row, $staff->get($row->id) ?? collect(), $used[$row->waba_id]);
        })->all();
    }

    /** @return array<string, mixed> */
    public function detail(object $row): array
    {
        $staff = DB::table('whatsapp_channel_members as access')
            ->joinSub($this->work->members(), 'member', 'member.id', '=', 'access.membership_id')
            ->where('access.tenant_id', $this->context->id())->where('access.channel_id', $row->id)
            ->orderBy('member.name')->get(['member.public_id', 'member.name']);

        return $this->present($row, $staff, $this->usedToday($row->waba_id));
    }

    /**
     * What the plan allows and what is used, for each kind of number. A number nobody has scanned yet is not in use.
     *
     * @return array{official: array{included: bool, used: int, limit: int, full: bool}, qr: array{included: bool, used: int, limit: int, full: bool}}
     */
    public function allowance(): array
    {
        $used = $this->inUse()->groupBy('channel.type')->selectRaw('channel.type, COUNT(*) total')->pluck('total', 'type');
        $kind = function (string $type) use ($used): array {
            $limit = WhatsAppModule::limit($this->context->id(), $type);
            $count = (int) ($used[$type] ?? 0);

            return ['included' => WhatsAppModule::inPlan($this->context->id(), $type), 'used' => $count, 'limit' => $limit, 'full' => $count >= $limit];
        };

        return ['official' => $kind('official'), 'qr' => $kind(LinkedNumbers::TYPE)];
    }

    /** A lower limit never switches off a connected number. It only stops new ones, here and once more when the phone is linked. */
    public function requireRoom(string $type): void
    {
        DB::table('tenants')->where('id', $this->context->id())->lockForUpdate()->first(['id']);
        $limit = WhatsAppModule::limit($this->context->id(), $type);
        if ($this->inUse()->where('channel.type', $type)->count() >= $limit) {
            throw new PlanConflict('Your plan allows '.$limit.' '.($type === LinkedNumbers::TYPE ? 'QR ' : 'Business API ').Str::plural('number', $limit).'. Disconnect one first, or choose a larger plan in Plan & Billing.');
        }
    }

    private function inUse(): Builder
    {
        return $this->rows()->where('channel.status', '<>', 'disconnected')->whereNot(fn (Builder $row) => $this->unscanned($row));
    }

    private function unscanned(Builder $row): Builder
    {
        return $row->where('channel.type', LinkedNumbers::TYPE)->where('channel.status', 'connecting')->whereNull('channel.phone');
    }

    /** The workspace setting for numbers that have none of their own. */
    public function defaultLeadMode(): string
    {
        return ($this->settings->read()['values']['whatsapp']['lead_mode'] ?? null) === 'auto' ? 'auto' : 'ask';
    }

    public function saveDefaultLeadMode(string $mode, int $actorId): void
    {
        DB::transaction(function () use ($mode, $actorId): void {
            $tenantId = $this->context->id();
            DB::table('tenants')->where('id', $tenantId)->lockForUpdate()->firstOrFail();
            $current = $this->settings->read(fresh: true);
            $values = ['whatsapp' => ['lead_mode' => $mode] + ($current['values']['whatsapp'] ?? [])] + $current['values'];
            DB::table('workspace_settings')->upsert([
                'tenant_id' => $tenantId, 'revision' => (int) $current['revision'] + 1, 'preferences' => json_encode($values, JSON_THROW_ON_ERROR),
                'updated_by' => $actorId, 'created_at' => now(), 'updated_at' => now(),
            ], ['tenant_id'], ['revision', 'preferences', 'updated_by', 'updated_at']);
        }, 3);
    }

    public function makesLeads(object $row): bool
    {
        return ($row->lead_mode === 'default' ? $this->defaultLeadMode() : $row->lead_mode) === 'auto';
    }

    /** @return array{messages: int, received: int, sent: int} */
    public function today(string $dayStartUtc): array
    {
        $counts = DB::table('whatsapp_messages')->where('tenant_id', $this->context->id())->where('sent_at', '>=', $dayStartUtc)
            ->whereIn('direction', ['in', 'out'])->selectRaw("COALESCE(SUM(direction = 'in'), 0) received, COALESCE(SUM(direction = 'out' AND status <> 'failed'), 0) sent")->first();

        return ['messages' => (int) $counts->received + (int) $counts->sent, 'received' => (int) $counts->received, 'sent' => (int) $counts->sent];
    }

    /** People who got a template from this WhatsApp account in the last 24 hours. Meta counts the same way. */
    public function usedToday(string $wabaId): int
    {
        return DB::table('whatsapp_messages as message')
            ->join('whatsapp_conversations as conversation', 'conversation.id', '=', 'message.conversation_id')
            ->join('whatsapp_channels as channel', 'channel.id', '=', 'conversation.channel_id')
            ->where('message.tenant_id', $this->context->id())->where('channel.waba_id', $wabaId)
            ->where('message.direction', 'out')->where('message.type', 'template')->where('message.status', '<>', 'failed')
            ->where('message.sent_at', '>=', now()->subDay())->distinct()->count('conversation.contact_id');
    }

    /**
     * Checks the details with Meta, then saves the number. Blank secrets keep their saved value when reconnecting.
     *
     * @param  array{name?: string, app_id: string, waba_id: string, phone_number_id: string, app_secret?: string|null, access_token?: string|null, pin?: string|null, lead_mode?: string}  $input
     */
    public function connect(array $input, int $actorId, int $membershipId, ?object $existing = null): object
    {
        $existing ??= $this->official()->where('channel.phone_number_id', $input['phone_number_id'])->first();
        if ($existing !== null && $existing->phone_number_id !== $input['phone_number_id']) {
            throw ValidationException::withMessages(['phone_number_id' => 'This connection belongs to another number. Connect the new number separately.']);
        }
        $secrets = $existing === null ? [] : $this->secrets($existing);
        foreach (['app_secret' => 'app secret', 'access_token' => 'permanent access token'] as $key => $label) {
            $typed = trim((string) ($input[$key] ?? ''));
            $secrets[$key] = $typed !== '' ? $typed : ($secrets[$key] ?? '');
            if ($secrets[$key] === '') {
                throw ValidationException::withMessages([$key => "Enter the $label."]);
            }
        }
        if (filled($input['pin'] ?? null)) {
            $secrets['pin'] = (string) $input['pin'];
        }
        $secrets['verify_token'] ??= 'wa_'.bin2hex(random_bytes(18));
        $phone = $this->verify($input, $secrets);

        $tenantId = $this->context->id();
        $id = DB::transaction(function () use ($input, $actorId, $membershipId, $existing, $secrets, $phone, $tenantId): int {
            $fields = [
                'name' => $input['name'] ?? $existing->name ?? 'WhatsApp', 'app_id' => $input['app_id'], 'waba_id' => $input['waba_id'],
                'credentials_encrypted' => $this->seal($secrets), 'last_error' => null, 'updated_at' => now(), ...$phone,
            ] + (isset($input['lead_mode']) ? ['lead_mode' => $input['lead_mode']] : []);
            if ($existing === null) {
                return (int) $this->add($fields + ['phone_number_id' => $input['phone_number_id'], 'created_by' => $actorId], $membershipId)->id;
            }
            if ($existing->status === 'disconnected') {
                $this->requireRoom('official');
            }
            // A new app has to verify the address again; the same app keeps working.
            $sameApp = $existing->app_id === $input['app_id'] && $existing->webhook_verified_at !== null && $existing->status !== 'disconnected';
            DB::table('whatsapp_channels')->where('tenant_id', $tenantId)->where('id', $existing->id)->update($fields + [
                'status' => 'connecting', 'webhook_verified_at' => $sameApp ? $existing->webhook_verified_at : null,
            ]);
            $this->share((int) $existing->id, $membershipId);

            return (int) $existing->id;
        }, 3);

        return $this->rows()->where('channel.id', $id)->firstOrFail();
    }

    /**
     * Adds a number of either kind. The person who connects it can use it at once.
     *
     * @param  array<string, mixed>  $fields
     */
    public function add(array $fields, int $membershipId): object
    {
        $tenantId = $this->context->id();

        return DB::transaction(function () use ($fields, $membershipId, $tenantId): object {
            $this->requireRoom($fields['type'] ?? 'official');
            if (($fields['type'] ?? null) === LinkedNumbers::TYPE && $this->unscanned($this->rows())->count() >= self::MAX_UNSCANNED) {
                throw new PlanConflict(self::MAX_UNSCANNED.' numbers are still waiting for their QR code to be scanned. Scan or disconnect one of them first.');
            }
            $id = DB::table('whatsapp_channels')->insertGetId($fields + [
                'public_id' => (string) Str::ulid(), 'tenant_id' => $tenantId, 'status' => 'connecting', 'lead_mode' => 'default', 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->share($id, $membershipId);

            return $this->rows()->where('channel.id', $id)->firstOrFail();
        }, 3);
    }

    private function share(int $id, int $membershipId): void
    {
        DB::table('whatsapp_channel_members')->insertOrIgnore(['tenant_id' => $this->context->id(), 'channel_id' => $id, 'membership_id' => $membershipId]);
        if (! $this->rows()->where('channel.is_default', true)->where('channel.status', '<>', 'disconnected')->exists()) {
            $this->rows()->update(['is_default' => DB::raw('id = '.$id)]);
        }
    }

    /**
     * Runs the four checks of the last connection step and finishes the setup with Meta.
     *
     * @return list<array{key: string, label: string, state: string, note: string}>
     */
    public function test(object $row): array
    {
        $checks = [
            'token' => ['Token accepted by Meta', 'idle', ''], 'phone' => ['Phone number found', 'idle', ''],
            'webhook' => ['Webhook verified', 'idle', ''], 'message' => ['Test message received', 'idle', ''],
        ];
        $updates = ['checked_at' => now(), 'updated_at' => now()];
        $secrets = $this->secrets($row);
        $token = $secrets['access_token'] ?? '';
        $step = 'token';
        try {
            if ($token === '') {
                throw new GraphFailure('No access token is saved. Reconnect this number.', 190);
            }
            $this->graph->get($token, $row->waba_id, ['fields' => 'id,name']);
            $checks['token'][1] = 'pass';
            $step = 'phone';
            $phone = $this->phoneFields($token, $row->phone_number_id);
            if (! $phone['registered']) {
                if (blank($secrets['pin'] ?? null)) {
                    throw new GraphFailure('Meta has not registered this number yet. Go back, enter the two-step PIN, then test again.');
                }
                // Meta can take a moment to show the number as registered, and it allows only a few registrations in three days.
                if (Cache::add('whatsapp-registering:'.$row->id, 1, 900)) {
                    try {
                        $this->graph->post($token, $row->phone_number_id.'/register', ['messaging_product' => 'whatsapp', 'pin' => $secrets['pin']]);
                    } catch (GraphFailure $failure) {
                        Cache::forget('whatsapp-registering:'.$row->id);
                        throw $failure;
                    }
                }
            }
            $this->graph->post($token, $row->waba_id.'/subscribed_apps');
            $registered = $phone['registered'];
            unset($phone['registered']);
            $updates += $phone;
            $checks['phone'][1] = 'pass';
            // Once Meta shows the number as registered the PIN has done its work and is not kept.
            if ($registered && isset($secrets['pin'])) {
                unset($secrets['pin']);
                $updates['credentials_encrypted'] = $this->seal($secrets);
            }
            // Meta calls the address on its own time, so the row is read again here.
            $fresh = $this->rows()->where('channel.id', $row->id)->firstOrFail();
            if ($fresh->webhook_verified_at === null) {
                $checks['webhook'] = ['Webhook verified', 'fail', 'Meta has not opened the callback URL yet. In Meta, paste the URL and verify token from step 2, choose Verify and save, then test again.'];
            } else {
                $checks['webhook'][1] = 'pass';
                $checks['message'] = $fresh->last_received_at !== null
                    ? ['Test message received', 'pass', '']
                    : ['Test message received', 'wait', 'Send a WhatsApp message to this number from another phone, then test again.'];
            }
            $updates['status'] = $checks['webhook'][1] === 'pass' ? ($row->status === 'paused' ? 'paused' : 'connected') : 'connecting';
            $updates['last_error'] = null;
        } catch (GraphFailure $failure) {
            $checks[$step][1] = 'fail';
            $checks[$step][2] = $failure->getMessage();
            $updates['last_error'] = Str::limit($failure->getMessage(), 290);
            if (in_array($row->status, ['connected', 'paused'], true) && $failure->tokenRefused()) {
                $updates['status'] = 'attention';
            }
        }
        $this->rows()->where('channel.id', $row->id)->update($updates);

        return array_map(static fn (string $key, array $check): array => ['key' => $key, 'label' => $check[0], 'state' => $check[1], 'note' => $check[2]], array_keys($checks), $checks);
    }

    /** @param  array{name?: string, staff?: list<string>, default_assignee?: string|null, lead_mode?: string}  $input */
    public function update(object $row, array $input): void
    {
        DB::transaction(function () use ($row, $input): void {
            $this->rows()->where('channel.id', $row->id)->lockForUpdate()->firstOrFail();
            $members = $this->work->members()->get()->keyBy('public_id');
            if (array_key_exists('staff', $input)) {
                $ids = collect($input['staff'])->map(fn (string $id) => $members->get($id)->id
                    ?? throw ValidationException::withMessages(['staff' => 'Choose active teammates of this workspace.']))->unique();
                DB::table('whatsapp_channel_members')->where('tenant_id', $this->context->id())->where('channel_id', $row->id)->delete();
                $access = [];
                foreach ($ids as $id) {
                    $access[] = ['tenant_id' => $this->context->id(), 'channel_id' => $row->id, 'membership_id' => (int) $id];
                }
                DB::table('whatsapp_channel_members')->insert($access);
                // A chat never stays with someone who can no longer open it.
                DB::table('whatsapp_conversations')->where('tenant_id', $this->context->id())->where('channel_id', $row->id)
                    ->whereNotNull('assignee_id')->whereNotIn('assignee_id', $ids->all())
                    ->update(['assignee_id' => null, 'version' => DB::raw('version + 1')]);
            }
            $fields = array_intersect_key($input, array_flip(['name', 'lead_mode']));
            if (array_key_exists('default_assignee', $input)) {
                $assignee = $input['default_assignee'] === null ? null : $members->get($input['default_assignee']);
                if ($input['default_assignee'] !== null && ($assignee === null || ! $this->hasAccess((int) $row->id, (int) $assignee->id))) {
                    throw ValidationException::withMessages(['default_assignee' => 'Give this person access to the number first.']);
                }
                $fields['default_assignee_id'] = $assignee?->id;
            }
            $this->rows()->where('channel.id', $row->id)->update($fields + ['updated_at' => now()]);
        }, 3);
    }

    public function hasAccess(int $channelId, int $membershipId): bool
    {
        return DB::table('whatsapp_channel_members')->where('tenant_id', $this->context->id())
            ->where('channel_id', $channelId)->where('membership_id', $membershipId)->exists();
    }

    public function makeDefault(object $row): void
    {
        if ($row->status === 'disconnected') {
            throw new PlanConflict('Reconnect this number first.');
        }
        $this->rows()->update(['is_default' => DB::raw('id = '.(int) $row->id)]);
    }

    public function pause(object $row): void
    {
        if ($this->rows()->where('channel.id', $row->id)->where('channel.status', 'connected')->update(['status' => 'paused', 'updated_at' => now()]) === 0) {
            throw new PlanConflict('Only a connected number can be paused.');
        }
    }

    public function resume(object $row): void
    {
        if ($this->rows()->where('channel.id', $row->id)->where('channel.status', 'paused')->update(['status' => 'connected', 'updated_at' => now()]) === 0) {
            throw new PlanConflict('This number is not paused.');
        }
    }

    /**
     * Forgets the credentials, or removes the link on the phone. Chats, templates and reports stay.
     * A number that was never scanned leaves nothing behind.
     */
    public function disconnect(object $row, bool $forget = false): void
    {
        $linked = $row->type === LinkedNumbers::TYPE;
        $removed = $linked && $this->bridge->remove($row->phone_number_id);
        $forget = $linked && $row->phone === null && ($removed || $forget);
        // When the bridge is away, the regular comparison removes the link later; the note keeps this number in that check.
        $waits = $linked && ! $forget && ! $removed;
        if ($forget && ! $removed) {
            RemoveLinks::dispatch([$row->phone_number_id])->delay(60);
        }
        $secrets = $this->secrets($row);
        // Meta sends nothing more for a whole business account after this, also not for its numbers in another company here.
        $shared = $linked || DB::table('whatsapp_channels')->where('waba_id', $row->waba_id)->where('id', '<>', $row->id)->where('status', '<>', 'disconnected')->exists();
        if (! $shared && ($secrets['access_token'] ?? '') !== '') {
            try {
                $this->graph->delete($secrets['access_token'], $row->waba_id.'/subscribed_apps');
            } catch (GraphFailure) {
                // The token may already be dead; without credentials nothing is accepted from Meta anyway.
            }
        }
        DB::transaction(function () use ($row, $forget, $waits): void {
            DB::table('whatsapp_campaigns')->where('tenant_id', $this->context->id())->where('channel_id', $row->id)
                ->whereIn('status', ['scheduled', 'running'])->update(['status' => 'paused', 'note' => 'The number was disconnected.', 'updated_at' => now()]);
            $this->rows()->where('channel.id', $row->id)->update([
                'status' => 'disconnected', 'credentials_encrypted' => null, 'is_default' => false, 'webhook_verified_at' => null,
                'last_received_at' => null, 'last_error' => $waits ? LinkedNumbers::REMOVE_LATER : null, 'updated_at' => now(),
            ]);
            $next = $this->rows()->where('channel.status', '<>', 'disconnected')->orderByDesc('channel.is_default')->orderBy('channel.id')->value('channel.id');
            if ($next !== null) {
                $this->rows()->where('channel.id', $next)->update(['is_default' => true]);
            }
            if ($forget) {
                foreach (['whatsapp_channel_members', 'whatsapp_webhook_receipts'] as $table) {
                    DB::table($table)->where('tenant_id', $this->context->id())->where('channel_id', $row->id)->delete();
                }
                DB::table('whatsapp_channels')->where('tenant_id', $this->context->id())->where('id', $row->id)->delete();
            }
        }, 3);
    }

    /** Meta refused the token in the middle of work: sending stops until someone reconnects. */
    public function noteFailure(object $row, GraphFailure $failure): void
    {
        if ($failure->tokenRefused()) {
            $this->rows()->where('channel.id', $row->id)->whereIn('channel.status', ['connected', 'paused'])
                ->update(['status' => 'attention', 'last_error' => Str::limit($failure->getMessage(), 290), 'updated_at' => now()]);
        }
    }

    /** Reads quality, limit and status again, so a dead token is noticed before a customer waits. */
    public function refresh(object $row): void
    {
        $updates = ['checked_at' => now()];
        if ($this->unreadable($row)) {
            $this->noteUnreadable($row);
            $this->rows()->where('channel.id', $row->id)->update($updates);

            return;
        }
        if ($row->last_error === self::UNREADABLE) {
            // The old key is back.
            $this->rows()->where('channel.id', $row->id)->where('channel.status', 'attention')->update(['status' => 'connected', 'last_error' => null, 'updated_at' => now()]);
        }
        try {
            $phone = $this->phoneFields($this->token($row), $row->phone_number_id);
            unset($phone['registered']);
            $updates += $phone;
        } catch (GraphFailure $failure) {
            $this->noteFailure($row, $failure);
        }
        $this->rows()->where('channel.id', $row->id)->update($updates);
    }

    /** The access token of a number that may send right now. A linked number needs none, so its token is empty. */
    public function sendingToken(object $row): string
    {
        WhatsAppModule::requirePlan($this->context->id(), $row->type);
        if ($row->status !== 'connected') {
            throw new PlanConflict(match ($row->status) {
                'paused' => $row->name.' is paused. Resume it in Connections to send.',
                'connecting' => 'Finish connecting '.$row->name.' first.',
                default => $row->name.' is not connected. Reconnect it in Connections to send.',
            });
        }

        return $row->type === LinkedNumbers::TYPE ? '' : $this->token($row);
    }

    public function token(object $row): string
    {
        if ($this->unreadable($row)) {
            throw new PlanConflict(self::UNREADABLE);
        }

        return $this->secrets($row)['access_token'] ?? throw new PlanConflict($row->name.' has no access token. Reconnect it in Connections.');
    }

    /** @return array<string, string> */
    public function secrets(object $row): array
    {
        if (blank($row->credentials_encrypted)) {
            return [];
        }
        try {
            $values = json_decode(Crypt::decryptString($row->credentials_encrypted), true, flags: JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return [];
        }

        return array_filter(array_intersect_key(is_array($values) ? $values : [], array_flip(self::SECRETS)), static fn ($value): bool => is_string($value) && $value !== '');
    }

    /**
     * The app secrets this company has saved for the Meta app of a number. Numbers of one app can hold an old one and a new one.
     *
     * @return list<string>
     */
    public function appSecrets(object $row): array
    {
        return DB::table('whatsapp_channels')->where('tenant_id', $row->tenant_id)->where('type', $row->type)->where('app_id', $row->app_id)
            ->where('status', '<>', 'disconnected')->orderByRaw('id = ? DESC', [$row->id])->orderByDesc('id')->limit(20)->get(['credentials_encrypted'])
            ->map(fn (object $one): string => $this->secrets($one)['app_secret'] ?? '')->filter()->unique()->values()->all();
    }

    /** Whether the saved access was sealed with another APP_KEY than the one this server has now. */
    public function unreadable(object $row): bool
    {
        return filled($row->credentials_encrypted) && $this->secrets($row) === [];
    }

    /** Says on the number itself, in the bell and by email that its saved access cannot be opened any more. */
    public function noteUnreadable(object $row): void
    {
        DB::table('whatsapp_channels')->where('id', $row->id)->where('status', 'connected')
            ->update(['status' => 'attention', 'last_error' => self::UNREADABLE, 'updated_at' => now()]);
    }

    /** @param  array<string, string>  $secrets */
    private function seal(array $secrets): string
    {
        return Crypt::encryptString(json_encode(array_intersect_key($secrets, array_flip(self::SECRETS)), JSON_THROW_ON_ERROR));
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, string>  $secrets
     * @return array<string, mixed>
     */
    private function verify(array $input, array $secrets): array
    {
        $fail = static fn (string $field, string $message) => throw ValidationException::withMessages([$field => $message]);
        try {
            // Only the right app ID and secret together may ask Meta about a token.
            $about = $this->graph->get($input['app_id'].'|'.$secrets['app_secret'], 'debug_token', ['input_token' => $secrets['access_token']])['data'] ?? [];
        } catch (GraphFailure $failure) {
            $failure->temporary ? throw $failure : $fail('app_secret', 'Meta does not accept this App ID and app secret together.');
        }
        if (! is_array($about) || ! ($about['is_valid'] ?? false)) {
            $fail('access_token', 'Meta does not accept this access token.');
        }
        if (isset($about['app_id']) && (string) $about['app_id'] !== $input['app_id']) {
            $fail('access_token', 'This token was made for a different Meta app.');
        }
        if (is_array($about['scopes'] ?? null) && array_diff(['whatsapp_business_messaging', 'whatsapp_business_management'], $about['scopes']) !== []) {
            $fail('access_token', 'Give this token the whatsapp_business_messaging and whatsapp_business_management permissions.');
        }
        if (($about['expires_at'] ?? 0) > 0 && $about['expires_at'] < now()->addDays(7)->timestamp) {
            $fail('access_token', 'This token expires soon. Create a permanent token from a system user.');
        }
        try {
            $numbers = $this->graph->get($secrets['access_token'], $input['waba_id'].'/phone_numbers', ['fields' => 'id', 'limit' => 100])['data'] ?? [];
        } catch (GraphFailure $failure) {
            $failure->temporary ? throw $failure : $fail('waba_id', 'Meta did not find this WhatsApp Business Account for the token.');
        }
        if (! in_array($input['phone_number_id'], array_map(static fn ($number): string => (string) ($number['id'] ?? ''), is_array($numbers) ? $numbers : []), true)) {
            $fail('phone_number_id', 'This phone number ID is not in the WhatsApp Business Account above.');
        }
        try {
            $phone = $this->phoneFields($secrets['access_token'], $input['phone_number_id']);
        } catch (GraphFailure $failure) {
            $failure->temporary ? throw $failure : $fail('phone_number_id', $failure->getMessage());
        }
        if (! $phone['registered'] && blank($secrets['pin'] ?? null)) {
            $fail('pin', 'Enter the 6-digit PIN. Meta needs it to register this number.');
        }
        unset($phone['registered']);

        return $phone;
    }

    /** @return array<string, mixed> */
    private function phoneFields(string $token, string $phoneNumberId): array
    {
        $phone = $this->graph->get($token, $phoneNumberId, ['fields' => 'id,display_phone_number,verified_name,quality_rating,status,whatsapp_business_manager_messaging_limit']);
        $digits = (string) preg_replace('/\D+/', '', (string) ($phone['display_phone_number'] ?? ''));

        return [
            'registered' => ($phone['status'] ?? '') === 'CONNECTED',
            'phone' => $digits !== '' ? WhatsAppModule::display($digits) : null,
            'verified_name' => Str::limit((string) ($phone['verified_name'] ?? ''), 150, '') ?: null,
            'quality' => self::quality($phone['quality_rating'] ?? null),
            'daily_limit' => self::limit($phone['whatsapp_business_manager_messaging_limit'] ?? null),
        ];
    }

    public static function quality(mixed $rating): ?string
    {
        return match (strtoupper(is_string($rating) ? $rating : '')) {
            'GREEN' => 'High', 'YELLOW' => 'Medium', 'RED' => 'Low', default => null,
        };
    }

    /** TIER_250, TIER_2K, TIER_100K and TIER_UNLIMITED become numbers. */
    public static function limit(mixed $tier): ?int
    {
        if (! is_string($tier) || preg_match('/(?:(\d+)(K?)|(UNLIMITED))\z/i', $tier, $part) !== 1) {
            return null;
        }

        return ($part[3] ?? '') !== '' ? self::UNLIMITED : (int) $part[1] * (strtoupper($part[2]) === 'K' ? 1000 : 1);
    }

    /**
     * @param  Collection<int, \stdClass>  $staff
     * @return array<string, mixed>
     */
    private function present(object $row, Collection $staff, int $used): array
    {
        return self::badge($row) + [
            'is_default' => (bool) $row->is_default, 'verified_name' => $row->verified_name, 'quality' => $row->quality,
            'daily_limit' => $row->daily_limit === null ? null : (int) $row->daily_limit, 'unlimited' => (int) $row->daily_limit === self::UNLIMITED,
            'sent_today' => $used, 'last_activity_at' => $row->last_activity_at, 'last_error' => $row->last_error,
            'app_id' => $row->app_id, 'waba_id' => $row->waba_id, 'phone_number_id' => $row->phone_number_id,
            'lead_mode' => $row->lead_mode,
            'default_assignee' => $row->default_assignee_id === null ? null : $this->work->members()->where('member.id', $row->default_assignee_id)->first()?->public_id,
            'staff' => $staff->map(static fn (object $person): array => ['public_id' => $person->public_id, 'name' => $person->name])->values()->all(),
        ];
    }
}
