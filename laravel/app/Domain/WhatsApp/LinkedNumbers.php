<?php

namespace App\Domain\WhatsApp;

use App\Domain\Entitlements\PlanConflict;
use App\Domain\Tenancy\TenantContext;
use App\Domain\WhatsApp\Jobs\RemoveLinks;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Numbers linked by scanning a QR code with the phone. The bridge holds the connection to WhatsApp; this class decides
 * what a change there means for the company. A linked number has the id of its session in phone_number_id.
 */
class LinkedNumbers
{
    public const TYPE = 'qr';

    /** Stands where an official number has its Meta app. Meta's ids are digits, so the two never meet. */
    private const APP = 'link';

    /** Noted on a disconnected number whose link is still on the phone, because the bridge was away. */
    public const REMOVE_LATER = 'The link on the phone is removed as soon as the WhatsApp link service answers again.';

    private const PROBLEMS = [
        'offline' => 'This number lost its connection to WhatsApp. It reconnects by itself. Check that the phone is switched on and online.',
        'logged_out' => 'The phone removed this link. Reconnect and scan the QR code again. Past chats stay.',
        'blocked' => 'WhatsApp has restricted this number. Open WhatsApp on the phone to see why.',
        'outdated' => 'The WhatsApp link service needs an update before this number can connect.',
        'replaced' => 'Another program took over this link. Choose Reconnect to use it here again.',
        'unreadable' => 'The saved link of this number cannot be opened any more. Reconnect and scan the QR code again. Past chats stay.',
        'missing' => 'This link is no longer known. Reconnect and scan the QR code again. Past chats stay.',
    ];

    public function __construct(private TenantContext $context, private BridgeClient $bridge, private Channels $channels) {}

    /** Where a call of the bridge belongs. Used before any company is known. */
    public static function endpoint(string $session): ?object
    {
        return DB::table('whatsapp_channels as channel')->join('tenants', 'tenants.id', '=', 'channel.tenant_id')->whereIn('tenants.status', WebhookInbox::KEEPS_FOR)
            ->where('channel.type', self::TYPE)->where('channel.phone_number_id', $session)->where('channel.status', '<>', 'disconnected')->first(['channel.*']);
    }

    /** Makes a place for the new number and asks WhatsApp for a code. */
    public function link(string $name, int $actorId, int $membershipId, string $leadMode = 'default'): object
    {
        $session = (string) Str::ulid();
        $row = $this->channels->add([
            'type' => self::TYPE, 'name' => $name, 'phone_number_id' => $session, 'waba_id' => $session, 'app_id' => self::APP, 'created_by' => $actorId, 'lead_mode' => $leadMode,
        ], $membershipId);
        try {
            $this->bridge->start($session);
        } catch (GraphFailure $failure) {
            // Without the bridge there is nothing to scan, so no half-made number is left behind.
            $this->channels->disconnect($row, forget: true);
            throw $failure;
        }

        return $row;
    }

    /** Connects again, with a new code when the phone has removed the link. */
    public function relink(object $row): void
    {
        $this->requireLinked($row);
        if ($row->status === 'disconnected') {
            throw new PlanConflict('This number was disconnected. Connect it as a new number; its past chats come back.');
        }
        $this->bridge->start($row->phone_number_id);
        $this->channels->rows()->where('channel.id', $row->id)->whereIn('channel.status', ['connecting', 'attention'])->update(['last_error' => null, 'updated_at' => now()]);
    }

    /** The number behind an open QR panel. It can have joined its own earlier entry meanwhile. */
    public function find(string $publicId): object
    {
        $row = $this->channels->rows()->where('channel.public_id', $publicId)->first();
        if ($row === null && is_string($joined = Cache::get($this->joinKey($publicId)))) {
            $row = $this->channels->find($joined);
        }

        return $this->requireLinked($row ?? abort(404));
    }

    /**
     * What the QR panel shows right now. The code itself is never stored.
     *
     * @return array{state: string, qr: string|null, message: string|null, channel: string}
     */
    public function progress(object $row): array
    {
        $answer = static fn (string $state, ?string $message = null, ?string $qr = null): array => ['state' => $state, 'qr' => $qr, 'message' => $message, 'channel' => $row->public_id];
        if (in_array($row->status, ['connected', 'paused'], true)) {
            return $answer('connected');
        }
        if ($row->status === 'connecting' && $row->last_error !== null) {
            return $answer('refused', $row->last_error);
        }
        try {
            $now = $this->bridge->show($row->phone_number_id);
        } catch (GraphFailure $failure) {
            if ($failure->graphCode !== 404) {
                throw $failure;
            }

            return $row->last_error !== null ? $answer('refused', $row->last_error) : $answer('expired');
        }

        return match ($now['state']) {
            // The phone is linked, but the CRM has not worked through that news yet.
            'connected' => $answer('linking'),
            'qr' => $now['qr'] === null ? $answer('starting') : $answer('qr', qr: $now['qr']),
            'starting', 'linking', 'expired' => $answer($now['state']),
            'failed' => $answer('failed', 'WhatsApp did not give a code. Check the internet connection of the server, then try again.'),
            default => $answer('failed', self::PROBLEMS[$now['state']] ?? BridgeClient::DOWN),
        };
    }

    /**
     * Works through a change of the connection. Returns a session that has to be removed from its phone again.
     *
     * @param  array<string, mixed>  $value
     */
    public function changed(object $channel, array $value): ?string
    {
        $state = is_string($value['state'] ?? null) ? $value['state'] : '';
        if ($state === 'connected') {
            return $this->connected($channel, $value);
        }
        if (! isset(self::PROBLEMS[$state])) {
            return null;
        }
        $row = $this->channels->rows()->where('channel.id', $channel->id);
        // A paused number stays paused during a short outage. It needs a person only when the link itself is gone.
        $row->whereIn('channel.status', $state === 'offline' ? ['connected'] : ['connected', 'paused', 'attention'])
            ->update(['status' => 'attention', 'last_error' => self::PROBLEMS[$state], 'updated_at' => now()]);

        return null;
    }

    /** Compares every linked number with the bridge, so a silent failure is noticed before a customer waits. */
    public function compare(): void
    {
        try {
            $sessions = collect($this->bridge->sessions())->keyBy('id');
        } catch (GraphFailure) {
            self::due()->where('status', 'connected')->update(['status' => 'attention', 'last_error' => BridgeClient::DOWN, 'updated_at' => now()]);
            self::due()->update(['checked_at' => now()]);

            return;
        }
        foreach (self::due()->where('status', '<>', 'disconnected')->orderBy('id')->limit(1000)->get(['id', 'status', 'phone_number_id']) as $row) {
            $state = $sessions->get($row->phone_number_id)['state'] ?? 'missing';
            $problem = $state === 'offline' ? null : (self::PROBLEMS[$state] ?? null);
            $change = match (true) {
                $problem !== null => ['status' => 'attention', 'last_error' => $problem] + ($row->status === 'attention' ? [] : ['updated_at' => now()]),
                $state === 'connected' && $row->status === 'attention' => ['status' => 'connected', 'last_error' => null],
                default => [],
            };
            DB::table('whatsapp_channels')->where('id', $row->id)->where('status', $row->status)->update($change + ['checked_at' => now()]);
        }
        $removals = [];
        foreach ($sessions->chunk(500) as $some) {
            $known = DB::table('whatsapp_channels')->where('type', self::TYPE)->whereIn('phone_number_id', $some->keys()->all())->pluck('status', 'phone_number_id');
            foreach ($some as $id => $session) {
                // A working link that is not known here is left alone and only noted: this may be a copy of the database,
                // or a backup from before that number was added, and removing it would sign a real phone out.
                if ($known->has($id) ? $known[$id] === 'disconnected' : ! $session['linked'] && in_array($session['state'], ['expired', 'failed'], true)) {
                    $removals[] = (string) $id;
                } elseif (! $known->has($id) && $session['linked'] && Cache::add('whatsapp-unknown-link:'.$id, 1, 86400)) {
                    Log::warning('The WhatsApp link service holds a number that this database does not know. It is left as it is.', ['session' => $id]);
                }
            }
        }
        $left = $this->remove($removals);
        self::removals()->update(['checked_at' => now()]);
        self::removals()->whereNotIn('phone_number_id', $left)->update(['last_error' => null]);
    }

    /**
     * Removes links from their phones, now or as soon as the bridge answers again.
     *
     * @param  list<string>  $sessions
     */
    public function forget(array $sessions): void
    {
        $left = $this->remove($sessions);
        if ($left !== []) {
            RemoveLinks::dispatch($left)->delay(60);
        }
    }

    /**
     * @param  list<string>  $sessions
     * @return list<string> those whose link may still be on the phone, because the bridge is away
     */
    public function remove(array $sessions): array
    {
        foreach ($sessions as $done => $session) {
            if (! $this->bridge->remove($session)) {
                return array_slice($sessions, $done);
            }
        }

        return [];
    }

    public static function due(): Builder
    {
        return DB::table('whatsapp_channels')->where('type', self::TYPE)
            ->where(fn (Builder $state) => $state->whereIn('status', ['connected', 'paused', 'attention'])
                ->orWhere(fn (Builder $gone) => $gone->where('status', 'disconnected')->where('last_error', self::REMOVE_LATER)))
            ->where(fn (Builder $old) => $old->whereNull('checked_at')->orWhere('checked_at', '<', now()->subMinutes(5)));
    }

    /** Disconnected numbers whose link is still on the phone. */
    private static function removals(): Builder
    {
        return DB::table('whatsapp_channels')->where('type', self::TYPE)->where('status', 'disconnected')->where('last_error', self::REMOVE_LATER);
    }

    /** @param  array<string, mixed>  $value */
    private function connected(object $channel, array $value): ?string
    {
        $digits = is_string($value['phone'] ?? null) ? WhatsAppModule::phone('+'.$value['phone']) : null;
        if ($digits === null) {
            return null;
        }
        $phone = WhatsAppModule::display($digits);
        $refuse = function (string $reason) use ($channel): string {
            $this->channels->rows()->where('channel.id', $channel->id)->update(['status' => $channel->phone === null ? 'connecting' : 'attention', 'last_error' => $reason, 'updated_at' => now()]);

            return $channel->phone_number_id;
        };
        if ($channel->phone !== null && $channel->phone !== $phone) {
            return $refuse('This connection belongs to '.$channel->phone.'. Scan the code with that phone, or connect the other phone as a new number.');
        }
        $others = $this->channels->rows()->where('channel.phone', $phone)->where('channel.id', '<>', $channel->id);
        $twin = (clone $others)->where('channel.status', '<>', 'disconnected')->first();
        if ($twin !== null) {
            return $refuse('This phone is already connected as '.$twin->name.'. Scan the code with another phone.');
        }
        if ($channel->phone === null) {
            try {
                $this->channels->requireRoom(self::TYPE);
            } catch (PlanConflict $full) {
                return $refuse($full->getMessage());
            }
        }
        $earlier = $channel->phone !== null ? null : $others->where('channel.type', self::TYPE)->orderByDesc('channel.id')->lockForUpdate()->first();
        $id = $earlier !== null && $this->join($channel, $earlier) ? (int) $earlier->id : (int) $channel->id;
        $this->channels->rows()->where('channel.id', $id)->update([
            'status' => $channel->status === 'paused' ? 'paused' : 'connected', 'phone' => $phone, 'last_error' => null, 'checked_at' => now(), 'updated_at' => now(),
            'verified_name' => is_string($value['name'] ?? null) ? (Str::limit(trim($value['name']), 150, '') ?: null) : null,
        ]);

        return null;
    }

    /** The same phone was connected before: its entry with all chats takes over the new link. */
    private function join(object $new, object $earlier): bool
    {
        $tenantId = $this->context->id();
        $of = static fn (string $table): Builder => DB::table($table)->where('tenant_id', $tenantId)->where('channel_id', $new->id);
        if ($of('whatsapp_conversations')->exists()) {
            return false;
        }
        $members = $of('whatsapp_channel_members')->pluck('membership_id');
        $of('whatsapp_channel_members')->delete();
        $of('whatsapp_webhook_receipts')->update(['channel_id' => $earlier->id]);
        DB::table('whatsapp_channels')->where('tenant_id', $tenantId)->where('id', $new->id)->delete();
        $this->channels->rows()->where('channel.id', $earlier->id)->update([
            'name' => $new->name, 'phone_number_id' => $new->phone_number_id, 'waba_id' => $new->waba_id, 'is_default' => $new->is_default, 'lead_mode' => $new->lead_mode,
        ]);
        foreach ($members as $membershipId) {
            DB::table('whatsapp_channel_members')->insertOrIgnore(['tenant_id' => $tenantId, 'channel_id' => $earlier->id, 'membership_id' => $membershipId]);
        }
        Cache::put($this->joinKey($new->public_id), $earlier->public_id, 900);

        return true;
    }

    private function joinKey(string $publicId): string
    {
        return 'whatsapp-joined:'.$this->context->id().':'.$publicId;
    }

    private function requireLinked(object $row): object
    {
        if ($row->type !== self::TYPE) {
            throw new PlanConflict('This number uses the official WhatsApp API and has no QR code.');
        }

        return $row;
    }
}
