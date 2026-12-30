<?php

namespace App\Domain\WhatsApp;

use App\Domain\Entitlements\EntitlementDenied;
use App\Domain\Entitlements\PlanConflict;
use App\Domain\Tenancy\TenantContext;
use App\Domain\WhatsApp\Jobs\SendCampaignBatch;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Ramsey\Uuid\Uuid;

/** Sends one approved template to many contacts, each of them at most once. */
class Campaigns
{
    /** Stands for the name of each contact inside a variable. */
    public const NAME = '[name]';

    private const BATCH = 60;

    private const SECONDS = 20;

    /** How often one contact is tried when Meta keeps saying "later", with a longer pause each time (about five hours in all). */
    private const TRIES = 10;

    /** "Too many messages to this contact": nobody else in the campaign has to wait for it. */
    private const ONE_CONTACT = 131056;

    /** Problems of the whole account or template: going on would only fail for everyone else too. */
    private const STOPPERS = [190, 10, 200, 294, 368, 131031, 131042, 131048, 132001, 132007, 132015, 132016, 133010];

    private const COUNTS = "campaign_id, SUM(sent_at IS NOT NULL) as sent, SUM(delivered_at IS NOT NULL) as delivered, SUM(read_at IS NOT NULL) as been_read, SUM(status = 'replied') as replied, SUM(status = 'failed') as failed, SUM(status IN ('queued', 'sending')) as waiting";

    public function __construct(private TenantContext $context, private Channels $channels, private Templates $templates, private Messenger $messenger, private MediaStore $files) {}

    public function rows(): Builder
    {
        return DB::table('whatsapp_campaigns as campaign')->join('whatsapp_channels as channel', 'channel.id', '=', 'campaign.channel_id')
            ->where('campaign.tenant_id', $this->context->id())
            ->select(['campaign.*', 'channel.public_id as channel_public_id', 'channel.name as channel_name', 'channel.type as channel_type',
                'channel.status as channel_status', 'channel.phone as channel_phone']);
    }

    public function find(string $publicId): object
    {
        return $this->rows()->where('campaign.public_id', $publicId)->firstOrFail();
    }

    /** @return list<array<string, mixed>> */
    public function all(): array
    {
        $rows = $this->rows()->orderByDesc('campaign.id')->limit(500)->get();
        $counts = $this->recipients()->whereIn('campaign_id', $rows->pluck('id'))->selectRaw(self::COUNTS)->groupBy('campaign_id')->get()->keyBy('campaign_id');

        return array_values($rows->map(fn (object $row): array => $this->present($row, $counts->get($row->id)))->all());
    }

    /** @return array<string, mixed> */
    public function present(object $row, ?object $counts = null): array
    {
        $counts ??= $this->recipients()->where('campaign_id', $row->id)->selectRaw(self::COUNTS)->groupBy('campaign_id')->first();
        $content = json_decode($row->content, true);

        return [
            'public_id' => $row->public_id, 'name' => $row->name, 'template' => $content['name'], 'status' => $row->status, 'note' => $row->note,
            'recipients' => (int) $row->recipients, 'sent' => (int) ($counts->sent ?? 0), 'delivered' => (int) ($counts->delivered ?? 0),
            'read' => (int) ($counts->been_read ?? 0), 'replied' => (int) ($counts->replied ?? 0), 'failed' => (int) ($counts->failed ?? 0),
            'waiting' => (int) ($counts->waiting ?? 0),
            'send_at' => Inbox::at($row->scheduled_at ?? $row->started_at ?? $row->created_at), 'finished_at' => Inbox::at($row->finished_at),
            'channel' => ['public_id' => $row->channel_public_id, 'name' => $row->channel_name, 'type' => $row->channel_type, 'status' => $row->channel_status, 'phone' => $row->channel_phone],
        ];
    }

    /** @return LengthAwarePaginator<int, \stdClass> */
    public function report(object $row, ?string $status, string $search, int $perPage): LengthAwarePaginator
    {
        $rows = $this->recipients()->where('campaign_id', $row->id);
        if ($status !== null) {
            $status === 'queued' ? $rows->whereIn('status', ['queued', 'sending']) : $rows->where('status', $status);
        }
        if ($search !== '') {
            $like = '%'.addcslashes($search, '%_\\').'%';
            $digits = (string) preg_replace('/\D+/', '', $search);
            $rows->where(fn (Builder $match) => $match->where('name', 'like', $like)->when($digits !== '', fn (Builder $phone) => $phone->orWhere('phone', 'like', '%'.$digits.'%')));
        }

        return $rows->orderBy('id')->select('*')
            ->selectRaw('(SELECT chat.public_id FROM whatsapp_conversations chat WHERE chat.id = whatsapp_campaign_recipients.conversation_id) as conversation')->paginate($perPage);
    }

    /** @return array<string, int> recipients by status, for the filters of the report */
    public function statusCounts(object $row): array
    {
        return $this->recipients()->where('campaign_id', $row->id)->selectRaw("IF(status = 'sending', 'queued', status) as state, COUNT(*) as people")->groupBy('state')
            ->pluck('people', 'state')->map(fn (mixed $people): int => (int) $people)->all();
    }

    /**
     * @param  array{name: string, channel: string, template: string, values: array<int|string, string>, audience: string, scheduled_at: Carbon|null, request_key: string}  $input
     * @param  array<int|string, string|null>  $contacts  phone => name
     */
    public function create(array $input, array $contacts, ?UploadedFile $file, ?string $copyFileFrom, Viewer $viewer): object
    {
        $earlier = $this->rows()->where('campaign.request_key', $input['request_key'])->first();
        if ($earlier !== null) {
            return $earlier;
        }
        [$channel, $template] = $this->ready($input['channel'], $input['template'], $input['values']);
        if ($contacts === []) {
            throw ValidationException::withMessages(['audience' => 'Choose at least one contact.']);
        }
        if (count($contacts) > config('whatsapp.campaign_contacts')) {
            throw ValidationException::withMessages(['audience' => 'One campaign can have up to '.number_format(config('whatsapp.campaign_contacts')).' contacts.']);
        }
        $header = $this->header($template, $file, $copyFileFrom);
        $id = DB::transaction(function () use ($input, $contacts, $viewer, $channel, $template, $header): int {
            $tenantId = $this->context->id();
            $now = now();
            $id = DB::table('whatsapp_campaigns')->insertGetId($header + [
                'public_id' => (string) Str::ulid(), 'tenant_id' => $tenantId, 'channel_id' => $channel->id, 'template_id' => $template->id, 'name' => $input['name'],
                'status' => $input['scheduled_at'] === null ? 'running' : 'scheduled', 'content' => json_encode($this->templates->content($template), JSON_THROW_ON_ERROR),
                'variables' => json_encode((object) $input['values'], JSON_THROW_ON_ERROR), 'audience' => $input['audience'], 'recipients' => count($contacts),
                'scheduled_at' => $input['scheduled_at'], 'started_at' => $input['scheduled_at'] === null ? $now : null, 'consent_at' => $now,
                'created_by' => $viewer->userId, 'request_key' => $input['request_key'], 'created_at' => $now, 'updated_at' => $now,
            ]);
            foreach (array_chunk($contacts, 500, true) as $part) {
                DB::table('whatsapp_campaign_recipients')->insert(array_map(static fn (int|string $phone, ?string $name): array => [
                    'tenant_id' => $tenantId, 'campaign_id' => $id, 'phone' => (string) $phone, 'name' => $name, 'created_at' => $now, 'updated_at' => $now,
                ], array_keys($part), $part));
            }

            return $id;
        }, 3);
        if ($input['scheduled_at'] === null) {
            SendCampaignBatch::dispatch($this->context->id(), $id);
        }

        return $this->rows()->where('campaign.id', $id)->firstOrFail();
    }

    /** @param  array<int|string, string>  $values */
    public function test(string $channelId, string $templateId, array $values, string $phone, ?UploadedFile $file, ?string $copyFileFrom, Viewer $viewer): void
    {
        [$channel, $template] = $this->ready($channelId, $templateId, $values);
        $token = $this->channels->sendingToken($channel);
        $contact = $this->messenger->contactByPhone($phone);
        if ($contact->opted_out_at !== null && $template->category === 'marketing') {
            throw new PlanConflict('This contact opted out of marketing messages.');
        }
        $header = $this->header($template, $file, $copyFileFrom);
        $values = $this->personal($values, $contact->name);
        $content = $this->templates->content($template);
        $conversation = $this->messenger->conversation($channel, $contact);
        $message = $this->messenger->add($conversation, $this->fields($content, $values) + ['author_id' => $viewer->userId]
            + ($header === [] ? [] : ['media_path' => $header['header_path'], 'media_mime' => $header['header_mime'], 'media_name' => $header['header_name'], 'media_state' => 'ready']), quiet: true);
        try {
            $mediaId = $header === [] ? null : $this->messenger->upload($channel, $token, $header['header_path'], $header['header_mime'], $header['header_name']);
        } catch (GraphFailure $failure) {
            DB::table('whatsapp_messages')->where('id', $message->id)->update(['status' => 'failed', 'error' => Str::limit($failure->getMessage(), 290), 'updated_at' => now()]);
            throw $failure;
        }
        $this->messenger->deliver($channel, $conversation, $contact->phone, $message, Templates::outgoing($content, $values, $mediaId, $header['header_name'] ?? null), $token);
    }

    public function pause(object $row): void
    {
        if (DB::table('whatsapp_campaigns')->where('id', $row->id)->whereIn('status', ['scheduled', 'running'])
            ->update(['status' => 'paused', 'note' => 'Paused by your team.', 'updated_at' => now()]) === 0) {
            throw new PlanConflict('Only a scheduled or running campaign can be paused.');
        }
    }

    public function resume(object $row): void
    {
        $this->channels->sendingToken($this->channels->rows()->where('channel.id', $row->channel_id)->firstOrFail());
        $later = $row->started_at === null && $row->scheduled_at !== null && Carbon::parse($row->scheduled_at, 'UTC')->isFuture();
        $changed = DB::table('whatsapp_campaigns')->where('id', $row->id)->where('status', 'paused')->update([
            'status' => $later ? 'scheduled' : 'running', 'started_at' => $later ? null : ($row->started_at ?? now()),
            // A file stays with Meta for 30 days only, so it is uploaded again.
            'note' => null, 'resume_at' => null, 'header_media_id' => null, 'updated_at' => now(),
        ]);
        if ($changed === 0) {
            throw new PlanConflict('This campaign is not paused.');
        }
        if (! $later) {
            SendCampaignBatch::dispatch($this->context->id(), (int) $row->id);
        }
    }

    /** Sends the next part. Returns the seconds to wait before the one after, or null when nothing is left to do now. */
    public function sendBatch(int $campaignId): ?int
    {
        $campaign = DB::table('whatsapp_campaigns')->where('tenant_id', $this->context->id())->where('id', $campaignId)->first();
        if ($campaign === null || $campaign->status !== 'running' || ($campaign->resume_at !== null && Carbon::parse($campaign->resume_at, 'UTC')->isFuture())) {
            return null;
        }
        $channel = $this->channels->rows()->where('channel.id', $campaign->channel_id)->firstOrFail();
        $content = json_decode($campaign->content, true, flags: JSON_THROW_ON_ERROR);
        $values = json_decode($campaign->variables, true, flags: JSON_THROW_ON_ERROR);
        try {
            $token = $this->channels->sendingToken($channel);
            $mediaId = $campaign->header_media_id;
            if ($campaign->header_path !== null && $mediaId === null) {
                $mediaId = $this->messenger->upload($channel, $token, $campaign->header_path, $campaign->header_mime, $campaign->header_name);
                DB::table('whatsapp_campaigns')->where('id', $campaignId)->update(['header_media_id' => $mediaId]);
            }
        } catch (GraphFailure $failure) {
            $this->channels->noteFailure($channel, $failure);

            return $failure->temporary ? $this->wait($campaignId, 300, $failure->getMessage()) : $this->halt($campaignId, $failure->getMessage());
        } catch (PlanConflict|EntitlementDenied $exception) {
            return $this->halt($campaignId, $exception->getMessage());
        }
        $room = $channel->daily_limit === null ? self::BATCH : (int) $channel->daily_limit - $this->channels->usedToday($channel->waba_id);
        if ($room <= 0) {
            return $this->wait($campaignId, 3600, 'The daily limit of this number is used up. Sending goes on by itself.');
        }
        DB::table('whatsapp_campaigns')->where('id', $campaignId)->update(['resume_at' => null, 'note' => null]);
        $until = microtime(true) + self::SECONDS;
        for ($sent = 0; $sent < min($room, self::BATCH) && microtime(true) < $until; $sent++) {
            if (DB::table('whatsapp_campaigns')->where('id', $campaignId)->value('status') !== 'running') {
                return null;
            }
            $recipient = $this->claim($campaignId);
            if ($recipient === null) {
                $again = $this->recipients()->where('campaign_id', $campaignId)->where('status', 'queued')->min('claimed_at');
                if ($again !== null) {
                    return $this->wait($campaignId, max(30, (int) now()->diffInSeconds(Carbon::parse($again, 'UTC'))), 'The last contacts are tried again soon.');
                }
                $this->finish($campaignId);

                return null;
            }
            $failure = $this->sendOne($campaign, $channel, $recipient, $content, $values, $mediaId, $token);
            if ($failure !== null) {
                return $failure->temporary ? $this->wait($campaignId, 120, $failure->getMessage()) : $this->halt($campaignId, $failure->getMessage());
            }
        }

        return 0;
    }

    /** Marks a campaign finished once nobody is waiting any more. */
    public function finish(int $campaignId): void
    {
        $left = $this->recipients()->where('campaign_id', $campaignId)
            ->selectRaw("SUM(status IN ('queued', 'sending')) as waiting, SUM(sent_at IS NOT NULL) as sent")->first();
        if ((int) $left->waiting === 0) {
            DB::table('whatsapp_campaigns')->where('id', $campaignId)->where('status', 'running')
                ->update(['status' => (int) $left->sent > 0 ? 'completed' : 'failed', 'finished_at' => now(), 'note' => null, 'updated_at' => now()]);
        }
    }

    /**
     * Returns a failure only when the whole campaign has to wait or stop.
     *
     * @param  array<string, mixed>  $content
     * @param  array<int|string, string>  $values
     */
    private function sendOne(object $campaign, object $channel, object $recipient, array $content, array $values, ?string $mediaId, string $token): ?GraphFailure
    {
        $row = fn (): Builder => DB::table('whatsapp_campaign_recipients')->where('id', $recipient->id);
        $contact = $this->messenger->contactByPhone($recipient->phone, $recipient->name);
        if ($contact->opted_out_at !== null) {
            $row()->update(['status' => 'failed', 'reason' => 'This contact opted out.', 'updated_at' => now()]);

            return null;
        }
        $conversation = $this->messenger->conversation($channel, $contact);
        $personal = $this->personal($values, $recipient->name ?? $contact->name);
        $message = $this->messenger->add($conversation, $this->fields($content, $personal) + ['author_id' => $campaign->created_by, 'campaign_id' => $campaign->id],
            Uuid::uuid5(Uuid::NAMESPACE_URL, 'whatsapp-campaign-recipient:'.$recipient->id)->toString(), quiet: true);
        $row()->update(['message_id' => $message->id, 'conversation_id' => $conversation->id]);
        if ($message->repeated ?? false) {
            // Only a message Meta clearly refused is sent once more. Anything else may have arrived.
            $refused = self::tries($recipient->reason) > 0 && DB::table('whatsapp_messages')->where('id', $message->id)->where('status', 'failed')->whereNull('wamid')
                ->update(['status' => 'sending', 'error' => null, 'updated_at' => now()]) === 1;
            if (! $refused) {
                $row()->update(['status' => 'failed', 'reason' => 'The result of an earlier try is unknown, so it was not sent again.', 'updated_at' => now()]);

                return null;
            }
        }
        try {
            $this->messenger->deliver($channel, $conversation, $contact->phone, $message, Templates::outgoing($content, $personal, $mediaId, $campaign->header_name), $token);
        } catch (GraphFailure $failure) {
            $wide = $failure->temporary || in_array($failure->graphCode, self::STOPPERS, true);
            // A contact Meta keeps putting off goes behind the others and is given up in the end, so it never holds up the campaign.
            $tries = self::tries($recipient->reason) + ($failure->temporary ? 1 : 0);
            if (! $wide || $failure->uncertain || $tries >= self::TRIES) {
                $row()->update(['status' => 'failed', 'updated_at' => now(), 'reason' => DB::table('whatsapp_messages')->where('id', $message->id)->value('error')]);

                return $wide && $tries < self::TRIES ? $failure : null;
            }
            $row()->update(['status' => 'queued', 'reason' => 'refused:'.max(1, $tries), 'updated_at' => now(),
                'claimed_at' => $failure->temporary ? now()->addSeconds(min(3600, 120 * 2 ** ($tries - 1))) : now()]);

            return $failure->graphCode === self::ONE_CONTACT ? null : $failure;
        }
        // Meta's own report may have moved the contact further already.
        $row()->where('status', 'sending')->update(['status' => 'sent']);
        $row()->update(['sent_at' => DB::raw('COALESCE(sent_at, UTC_TIMESTAMP())'), 'reason' => null, 'updated_at' => now()]);

        return null;
    }

    /** How often Meta has refused this contact clearly, so that sending again is safe. While it waits, claimed_at says from when. */
    private static function tries(?string $reason): int
    {
        return preg_match('/\Arefused(?::(\d+))?\z/', (string) $reason, $found) === 1 ? (int) ($found[1] ?? 1) : 0;
    }

    /** Takes the next contact, so two workers never send to the same one. New contacts first, then those that were refused before. */
    private function claim(int $campaignId): ?object
    {
        return DB::transaction(function () use ($campaignId): ?object {
            $queued = fn (): Builder => $this->recipients()->where('campaign_id', $campaignId)->where('status', 'queued')->lock('for update skip locked');
            $next = $queued()->whereNull('reason')->orderBy('id')->first()
                ?? $queued()->where(fn (Builder $due) => $due->whereNull('claimed_at')->orWhere('claimed_at', '<=', now()))->orderBy('claimed_at')->orderBy('id')->first();
            if ($next !== null) {
                DB::table('whatsapp_campaign_recipients')->where('id', $next->id)->update(['status' => 'sending', 'claimed_at' => now(), 'updated_at' => now()]);
            }

            return $next;
        }, 3);
    }

    private function halt(int $campaignId, string $note): null
    {
        DB::table('whatsapp_campaigns')->where('id', $campaignId)->where('status', 'running')->update(['status' => 'paused', 'note' => Str::limit($note, 290), 'updated_at' => now()]);

        return null;
    }

    private function wait(int $campaignId, int $seconds, string $note): int
    {
        DB::table('whatsapp_campaigns')->where('id', $campaignId)->where('status', 'running')
            ->update(['resume_at' => now()->addSeconds($seconds), 'note' => Str::limit($note, 290), 'updated_at' => now()]);

        return $seconds;
    }

    /**
     * @param  array<int|string, string>  $values
     * @return array{object, object}
     */
    private function ready(string $channelId, string $templateId, array $values): array
    {
        $channel = $this->channels->official()->where('channel.public_id', $channelId)->first() ?? throw ValidationException::withMessages(['channel' => 'Choose a number.']);
        $this->channels->sendingToken($channel);
        $template = $this->templates->rows()->where('template.public_id', $templateId)->where('template.waba_id', $channel->waba_id)->first()
            ?? throw ValidationException::withMessages(['template' => 'Choose a template of this number.']);
        $this->templates->requireSendable($template, $values);

        return [$channel, $template];
    }

    /** @return array{}|array{header_path: string, header_mime: string, header_name: string} */
    private function header(object $template, ?UploadedFile $file, ?string $copyFrom): array
    {
        if ($template->header_type === null || $template->header_type === 'text') {
            return [];
        }
        if ($file !== null) {
            $kept = $this->files->keepUpload($file, [$template->header_type === 'document' ? 'pdf' : $template->header_type], 'header_file');

            return ['header_path' => $kept['path'], 'header_mime' => $kept['mime'], 'header_name' => $kept['name']];
        }
        $source = $copyFrom === null ? null
            : $this->rows()->where('campaign.public_id', $copyFrom)->where('campaign.template_id', $template->id)->whereNotNull('campaign.header_path')->first();
        $source ??= $template->header_path !== null ? $template : null;
        if ($source === null) {
            throw ValidationException::withMessages(['header_file' => 'Add the '.$template->header_type.' for the header of this template.']);
        }

        return ['header_path' => $this->files->copy($source->header_path), 'header_mime' => $source->header_mime, 'header_name' => $source->header_name];
    }

    /**
     * @param  array<string, mixed>  $content
     * @param  array<int|string, string>  $values
     * @return array<string, mixed>
     */
    private function fields(array $content, array $values): array
    {
        return ['direction' => 'out', 'type' => 'template', 'status' => 'sending', 'template_name' => $content['name'], 'body' => Templates::fill($content['body'], $values),
            'payload' => json_encode(['content' => $content, 'values' => (object) $values], JSON_THROW_ON_ERROR)];
    }

    /**
     * @param  array<int|string, string>  $values
     * @return array<int|string, string>
     */
    private function personal(array $values, string $name): array
    {
        // A number is no name to greet someone with.
        $name = preg_match('/\A[+@]/', $name) === 1 ? 'there' : $name;

        return array_map(static fn (string $value): string => str_ireplace(self::NAME, $name, $value), $values);
    }

    private function recipients(): Builder
    {
        return DB::table('whatsapp_campaign_recipients')->where('whatsapp_campaign_recipients.tenant_id', $this->context->id());
    }
}
