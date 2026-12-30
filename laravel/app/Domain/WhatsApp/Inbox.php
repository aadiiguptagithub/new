<?php

namespace App\Domain\WhatsApp;

use App\Domain\Crm\LeadWork;
use App\Domain\Entitlements\PlanConflict;
use App\Domain\Tenancy\TenantContext;
use App\Domain\WhatsApp\Jobs\DownloadMedia;
use App\Support\FriendlyUrl;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Number;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** The team inbox: what a member sees and does in Chats. Every query starts from the chats that member reaches: see ChatAccess. */
class Inbox
{
    public const FILTERS = ['all', 'unread', 'mine', 'unassigned', 'lead', 'undecided'];

    public const PRIORITIES = ['high', 'medium', 'low'];

    private const PER_PAGE = 40;

    private const THREAD = 50;

    /** A deleted lead leaves the contact undecided again. */
    private const LEAD_STATE = "IF(contact.lead_state = 'lead' AND lead.id IS NULL, 'undecided', contact.lead_state)";

    public function __construct(private TenantContext $context, private Channels $channels, private Messenger $messenger, private MediaStore $files, private Templates $templates, private LeadWork $work, private ChatAccess $access) {}

    /**
     * @param  array{channel?: string|null, filter?: string|null, search?: string|null, page?: int|string|null}  $query
     * @return array<string, mixed>
     */
    public function list(Viewer $viewer, array $query): array
    {
        // A contact who only got a campaign shows up here with the first reply.
        $rows = $this->rows($viewer)->whereNotNull('conversation.last_message_id');
        if (filled($query['channel'] ?? null)) {
            $rows->where('channel.public_id', $query['channel']);
        }
        $counts = (clone $rows)->selectRaw('COUNT(*) as total')
            ->selectRaw('COALESCE(SUM(conversation.unread > 0), 0) as unread, COALESCE(SUM(conversation.assignee_id = ?), 0) as mine', [$viewer->membershipId])
            ->selectRaw('COALESCE(SUM(conversation.assignee_id IS NULL), 0) as unassigned')
            ->selectRaw('COALESCE(SUM('.self::LEAD_STATE." = 'lead'), 0) as leads, COALESCE(SUM(".self::LEAD_STATE." = 'undecided'), 0) as undecided")
            ->first();
        match ($query['filter'] ?? 'all') {
            'unread' => $rows->where('conversation.unread', '>', 0),
            'mine' => $rows->where('conversation.assignee_id', $viewer->membershipId),
            'unassigned' => $rows->whereNull('conversation.assignee_id'),
            'lead' => $rows->whereRaw(self::LEAD_STATE." = 'lead'"),
            'undecided' => $rows->whereRaw(self::LEAD_STATE." = 'undecided'"),
            default => null,
        };
        $search = trim((string) ($query['search'] ?? ''));
        if ($search !== '') {
            $like = '%'.addcslashes($search, '%_\\').'%';
            $digits = (string) preg_replace('/\D+/', '', $search);
            $rows->where(fn (Builder $match) => $match->where('contact.name', 'like', $like)->orWhere('contact.username', 'like', $like)
                ->when(strlen($digits) >= 3, fn (Builder $phone) => $phone->orWhere('contact.phone', 'like', '%'.$digits.'%'))
                ->orWhereExists(fn (Builder $text) => $text->selectRaw('1')->from('whatsapp_messages as said')
                    ->whereColumn('said.conversation_id', 'conversation.id')->where('said.body', 'like', $like)));
        }
        $page = max(1, (int) ($query['page'] ?? 1));
        $found = $this->columns($rows)->orderByDesc('conversation.last_message_at')->orderByDesc('conversation.id')
            ->offset(($page - 1) * self::PER_PAGE)->limit(self::PER_PAGE + 1)->get();

        return [
            'items' => $found->take(self::PER_PAGE)->map(fn (object $row): array => $this->summary($row, $viewer))->all(),
            'more' => $found->count() > self::PER_PAGE,
            'counts' => ['all' => (int) $counts->total, 'unread' => (int) $counts->unread, 'mine' => (int) $counts->mine,
                'unassigned' => (int) $counts->unassigned, 'lead' => (int) $counts->leads, 'undecided' => (int) $counts->undecided],
        ];
    }

    /** Changes whenever any chat this member can see changes. For the BOQ team and site visitors: any chat of the company, which is cheaper to ask. */
    public function version(Viewer $viewer): string
    {
        $chats = DB::table('whatsapp_conversations as conversation')->where('conversation.tenant_id', $this->context->id());
        $state = ($viewer->worker === null ? $this->access->limit($chats, $viewer) : $chats)
            ->selectRaw('COUNT(*) as chats, COALESCE(SUM(conversation.version), 0) as versions')->first();

        return $state->chats.'-'.$state->versions;
    }

    public function find(Viewer $viewer, string $publicId): object
    {
        return $this->columns($this->rows($viewer))->where('conversation.public_id', $publicId)->firstOrFail();
    }

    /** @return array<string, mixed> */
    public function thread(object $row, Viewer $viewer, ?string $before = null): array
    {
        $messages = $this->messages($row);
        if ($before !== null) {
            $messages->where('message.id', '<', (clone $messages)->where('message.public_id', $before)->select('message.id')->firstOrFail()->id);
        }
        $found = $messages->orderByDesc('message.id')->limit(self::THREAD + 1)->get();
        $answer = ['messages' => $found->take(self::THREAD)->reverse()->values()->map(fn (object $message): array => $this->message($message))->all(), 'more' => $found->count() > self::THREAD];

        return $before !== null ? $answer : $this->summary($row, $viewer) + $this->details($row, $viewer) + $answer;
    }

    public function read(object $row): void
    {
        if ((int) $row->unread > 0) {
            $this->messenger->touch((int) $row->id, ['unread' => 0]);
        }
    }

    public function note(object $row, string $text, string $requestKey, Viewer $viewer): void
    {
        $this->messenger->add($row, ['direction' => 'note', 'body' => $text, 'author_id' => $viewer->userId], $requestKey);
    }

    /** Sends a free reply with an optional file. Only possible while the 24-hour window is open. */
    public function reply(object $row, ?string $text, ?UploadedFile $file, string $requestKey, Viewer $viewer): void
    {
        $channel = $this->channels->rows()->where('channel.id', $row->channel_id)->firstOrFail();
        $token = $this->channels->sendingToken($channel);
        $this->requireOpenWindow($row);
        $kept = null;
        if ($file !== null && ! DB::table('whatsapp_messages')->where('tenant_id', $this->context->id())->where('request_key', $requestKey)->exists()) {
            $kept = $this->files->keepUpload($file, ['image', 'document']);
        }
        try {
            $message = $this->messenger->add($row, [
                'direction' => 'out', 'type' => $kept['kind'] ?? 'text', 'body' => $text, 'status' => 'sending', 'author_id' => $viewer->userId,
            ] + ($kept === null ? [] : ['media_path' => $kept['path'], 'media_mime' => $kept['mime'], 'media_name' => $kept['name'], 'media_size' => $kept['size'], 'media_state' => 'ready']), $requestKey);
        } catch (\Throwable $exception) {
            $this->files->discard($kept['path'] ?? null);
            throw $exception;
        }
        if ($message->repeated ?? false) {
            $this->files->discard($kept['path'] ?? null);

            return;
        }
        $this->send($channel, $row, $message, $token);
    }

    /**
     * @param  array<int|string, string>  $values
     */
    public function template(object $row, object $template, array $values, ?UploadedFile $file, string $requestKey, Viewer $viewer): void
    {
        $channel = $this->channels->rows()->where('channel.id', $row->channel_id)->firstOrFail();
        $token = $this->channels->sendingToken($channel);
        if ($template->waba_id !== $channel->waba_id) {
            throw new PlanConflict('This template belongs to another number.');
        }
        if ($template->category === 'marketing' && $row->opted_out_at !== null) {
            throw new PlanConflict('This contact opted out of marketing messages.');
        }
        $content = $this->templates->content($template);
        $this->templates->requireSendable($template, $values);
        $repeated = DB::table('whatsapp_messages')->where('tenant_id', $this->context->id())->where('request_key', $requestKey)->exists();
        $media = [];
        if ($content['header_type'] !== null && $content['header_type'] !== 'text' && ! $repeated) {
            $kept = $file !== null
                ? $this->files->keepUpload($file, [$content['header_type'] === 'document' ? 'pdf' : $content['header_type']])
                : ['path' => $this->files->copy((string) $template->header_path), 'mime' => $template->header_mime, 'name' => $template->header_name, 'size' => null];
            $media = ['media_path' => $kept['path'], 'media_mime' => $kept['mime'], 'media_name' => $kept['name'], 'media_size' => $kept['size'], 'media_state' => 'ready'];
        }
        $message = $this->messenger->add($row, $media + [
            'direction' => 'out', 'type' => 'template', 'body' => Templates::fill($content['body'], $values), 'status' => 'sending',
            'author_id' => $viewer->userId, 'template_name' => $template->name,
            'payload' => json_encode(['content' => $content, 'values' => (object) $values], JSON_THROW_ON_ERROR),
        ], $requestKey);
        if (! ($message->repeated ?? false)) {
            $this->send($channel, $row, $message, $token);
        }
    }

    /** Sends a failed message once more, as the same message. */
    public function retry(object $row, string $messageId): void
    {
        $channel = $this->channels->rows()->where('channel.id', $row->channel_id)->firstOrFail();
        $token = $this->channels->sendingToken($channel);
        $message = $this->messages($row)->where('message.public_id', $messageId)->firstOrFail();
        if ($message->direction !== 'out' || $message->campaign_id !== null) {
            throw new PlanConflict('This message cannot be sent again from here.');
        }
        if ($message->type !== 'template') {
            $this->requireOpenWindow($row);
        }
        // Two people pressing the button together send it once.
        if (DB::table('whatsapp_messages')->where('id', $message->id)->where('status', 'failed')
            ->update(['status' => 'sending', 'error' => null, 'wamid' => null, 'updated_at' => now()]) === 0) {
            throw new PlanConflict('This message is already on its way.');
        }
        $this->send($channel, $row, $message, $token);
    }

    /** Asks WhatsApp once more for a file that could not be saved. */
    public function fetchFile(object $row, string $messageId): void
    {
        $message = $this->messages($row)->where('message.public_id', $messageId)->firstOrFail();
        // Two people pressing the button together fetch it once.
        if (blank($message->media_id) || DB::table('whatsapp_messages')->where('id', $message->id)->where('media_state', 'failed')
            ->update(['media_state' => 'pending', 'error' => null, 'updated_at' => now()]) === 0) {
            throw new PlanConflict('This file cannot be fetched again.');
        }
        $this->messenger->touch((int) $row->id);
        DownloadMedia::dispatch($this->context->id(), (int) $message->id)->afterCommit();
    }

    /** @param  array{assignee?: string|null, priority?: string, opted_out?: bool}  $input */
    public function change(object $row, array $input): void
    {
        $fields = array_intersect_key($input, ['priority' => true]);
        if (array_key_exists('assignee', $input)) {
            $member = $input['assignee'] === null ? null : $this->work->members()->where('member.public_id', $input['assignee'])->first();
            if ($input['assignee'] !== null && ($member === null || ! $this->channels->hasAccess((int) $row->channel_id, (int) $member->id))) {
                throw ValidationException::withMessages(['assignee' => 'This teammate has no access to the number of this chat.']);
            }
            $fields['assignee_id'] = $member?->id;
        }
        $this->messenger->touch((int) $row->id, $fields);
        if (array_key_exists('opted_out', $input)) {
            $this->messenger->optOut((int) $row->contact_id, $input['opted_out']);
        }
    }

    /** @return Collection<int, \stdClass> teammates who can be given chats of the numbers this member uses */
    public function staff(Viewer $viewer): Collection
    {
        return $viewer->worker !== null ? collect() : $this->work->members()->whereExists(fn (Builder $access) => $access->selectRaw('1')->from('whatsapp_channel_members as access')
            ->whereColumn('access.membership_id', 'member.id')->where('access.tenant_id', $this->context->id())
            ->whereIn('access.channel_id', $this->channels->forMember($viewer->membershipId)->select('channel.id')))
            ->orderBy('user.name')->get();
    }

    /** A file of a message, only for whoever reaches its chat. */
    public function media(Viewer $viewer, string $messageId): object
    {
        $files = DB::table('whatsapp_messages as message')->join('whatsapp_conversations as conversation', 'conversation.id', '=', 'message.conversation_id')
            ->where('message.tenant_id', $this->context->id())->where('message.public_id', $messageId)->where('message.media_state', 'ready');
        $file = $this->access->limit($files, $viewer)
            ->firstOrFail(['message.media_path', 'message.media_mime', 'message.media_name', 'message.type', 'message.public_id']);
        $file->absolute = $this->files->absolute((string) $file->media_path);

        return $file;
    }

    private function send(object $channel, object $row, object $message, string $token): void
    {
        try {
            $content = $this->outgoing($channel, $message, $token);
        } catch (\Throwable $exception) {
            $reason = $exception instanceof GraphFailure ? $exception->getMessage() : 'The message could not be sent.';
            DB::table('whatsapp_messages')->where('id', $message->id)->update(['status' => 'failed', 'error' => Str::limit($reason, 290), 'updated_at' => now()]);
            $this->messenger->touch((int) $row->id);
            if ($exception instanceof GraphFailure) {
                $this->channels->noteFailure($channel, $exception);

                return;
            }
            throw $exception;
        }
        try {
            $this->messenger->deliver($channel, $row, $row->phone, $message, $content, $token);
        } catch (GraphFailure) {
            // The reason is saved on the message, where the chat shows it with "Try again".
        }
    }

    /** @return array<string, mixed> */
    private function outgoing(object $channel, object $message, string $token): array
    {
        $mediaId = $message->media_path === null ? null
            : $this->messenger->upload($channel, $token, $message->media_path, $message->media_mime, $message->media_name);
        if ($message->type === 'template') {
            $saved = json_decode((string) $message->payload, true, flags: JSON_THROW_ON_ERROR);

            return Templates::outgoing($saved['content'], $saved['values'], $mediaId, $message->media_name);
        }
        if ($mediaId === null) {
            return ['type' => 'text', 'text' => ['body' => (string) $message->body, 'preview_url' => true]];
        }

        return ['type' => $message->type, $message->type => array_filter(['id' => $mediaId, 'caption' => $message->body,
            'filename' => $message->type === 'document' ? $message->media_name : null], filled(...))];
    }

    private function requireOpenWindow(object $row): void
    {
        // Only Meta's API has the 24-hour rule.
        if ($row->channel_type === LinkedNumbers::TYPE) {
            return;
        }
        if ($row->window_ends_at === null || Carbon::parse($row->window_ends_at, 'UTC')->isPast()) {
            throw new PlanConflict('The 24-hour window has closed. Send an approved template to start the chat again.');
        }
    }

    private function rows(Viewer $viewer): Builder
    {
        $chats = DB::table('whatsapp_conversations as conversation')
            ->join('whatsapp_channels as channel', 'channel.id', '=', 'conversation.channel_id')
            ->join('whatsapp_contacts as contact', 'contact.id', '=', 'conversation.contact_id')
            ->leftJoin('leads as lead', fn ($join) => $join->on('lead.id', '=', 'contact.lead_id')->on('lead.tenant_id', '=', 'contact.tenant_id'))
            ->where('conversation.tenant_id', $this->context->id());

        return $this->access->limit($chats, $viewer);
    }

    private function columns(Builder $rows): Builder
    {
        return $rows->leftJoin('lead_statuses as stage', fn ($join) => $join->on('stage.id', '=', 'lead.status_id')->on('stage.tenant_id', '=', 'lead.tenant_id'))
            ->leftJoin('memberships as member', fn ($join) => $join->on('member.id', '=', 'conversation.assignee_id')->on('member.tenant_id', '=', 'conversation.tenant_id'))
            ->leftJoin('users as assignee', 'assignee.id', '=', 'member.user_id')
            ->leftJoin('whatsapp_messages as last', 'last.id', '=', 'conversation.last_message_id')
            ->select(['conversation.*', 'contact.public_id as contact_public_id', 'contact.name', 'contact.phone', 'contact.username', 'contact.opted_out_at', 'contact.lead_id',
                'channel.public_id as channel_public_id', 'channel.name as channel_name', 'channel.type as channel_type', 'channel.status as channel_status', 'channel.phone as channel_phone', 'channel.waba_id',
                'member.public_id as assignee_public_id', 'assignee.name as assignee_name',
                'lead.public_id as lead_public_id', 'lead.url_reference as lead_reference', 'lead.assignee_id as lead_assignee_id', 'lead.email as lead_email',
                'lead.requirements as lead_requirements', 'lead.intake as lead_intake', 'stage.public_id as stage_public_id', 'stage.name as stage_name',
                'last.type as last_type', 'last.direction as last_direction', 'last.status as last_status', 'last.sent_at as last_at'])
            ->selectRaw(self::LEAD_STATE.' as lead_state')->selectRaw('LEFT(last.body, 160) as last_text')
            ->selectRaw('EXISTS(SELECT 1 FROM lead_conversions AS won WHERE won.lead_id = lead.id AND won.tenant_id = lead.tenant_id) as lead_won');
    }

    /** @return array<string, mixed> */
    private function summary(object $row, Viewer $viewer): array
    {
        $leadShown = $row->lead_state === 'lead' && LeadLink::visible($row->lead_assignee_id, $viewer);

        return [
            'public_id' => $row->public_id, 'version' => (int) $row->version, 'contact_name' => $row->name,
            'phone' => WhatsAppModule::display($row->phone), 'username' => $row->username,
            'channel' => ['public_id' => $row->channel_public_id, 'name' => $row->channel_name, 'type' => $row->channel_type, 'status' => $row->channel_status],
            // Unread means that whoever handles the lead has not opened it yet, so it stays their mark.
            'unread' => $viewer->worker === null ? (int) $row->unread : 0, 'lead_state' => $row->lead_state,
            'assignee' => $row->assignee_public_id === null ? null : ['public_id' => $row->assignee_public_id, 'name' => $row->assignee_name],
            'stage' => $leadShown && $row->stage_public_id !== null ? ['public_id' => $row->stage_public_id, 'name' => $row->stage_name] : null,
            'last' => ['text' => $row->last_text, 'type' => $row->last_type, 'direction' => $row->last_direction, 'status' => $row->last_status, 'at' => self::at($row->last_at)],
        ];
    }

    /** @return array<string, mixed> */
    private function details(object $row, Viewer $viewer): array
    {
        $leadShown = $row->lead_state === 'lead' && LeadLink::visible($row->lead_assignee_id, $viewer);
        $intake = $leadShown ? json_decode((string) $row->lead_intake, true) : null;

        return [
            'lead_won' => $row->lead_state === 'lead' && (bool) $row->lead_won,
            'priority' => $row->priority, 'opted_out' => $row->opted_out_at !== null, 'window_ends_at' => self::at($row->window_ends_at),
            'lead' => $leadShown ? [
                'public_id' => $row->lead_public_id, 'reference' => FriendlyUrl::ref($row->lead_reference, $row->lead_public_id, $row->name),
                'email' => $row->lead_email, 'city' => is_string($intake['city'] ?? null) ? $intake['city'] : null,
                'requirement' => $row->lead_requirements === null ? null : Str::limit($row->lead_requirements, 200),
            ] : null,
            'photos' => DB::table('whatsapp_messages')->where('conversation_id', $row->id)->where('type', 'image')->where('media_state', 'ready')
                ->orderByDesc('id')->limit(12)->pluck('public_id')->all(),
        ];
    }

    private function messages(object $row): Builder
    {
        return DB::table('whatsapp_messages as message')->leftJoin('users as author', 'author.id', '=', 'message.author_id')
            ->where('message.tenant_id', $this->context->id())->where('message.conversation_id', $row->id)
            ->select(['message.*', 'author.name as author_name']);
    }

    /** @return array<string, mixed> */
    private function message(object $row): array
    {
        $place = $row->type === 'location' ? json_decode((string) $row->payload, true) : null;

        return [
            'id' => $row->public_id, 'direction' => $row->direction, 'type' => $row->type, 'text' => (string) $row->body, 'at' => self::at($row->sent_at),
            'status' => $row->status, 'error' => $row->error, 'author' => $row->author_name ?? ($row->direction === 'in' ? null : ($row->campaign_id !== null ? 'Campaign' : ($row->request_key === null ? 'Phone' : 'Former teammate'))),
            'from_phone' => $row->direction === 'out' && $row->campaign_id === null && $row->author_id === null && $row->request_key === null,
            'template' => $row->template_name, 'can_retry' => $row->direction === 'out' && $row->status === 'failed' && $row->campaign_id === null,
            'file' => $row->media_state === null ? null : ['state' => $row->media_state, 'name' => $row->media_name, 'mime' => $row->media_mime,
                'can_fetch' => $row->media_state === 'failed' && filled($row->media_id), 'problem' => $row->media_state === 'failed' ? $row->error : null,
                'size' => $row->media_size === null ? null : Number::fileSize((int) $row->media_size)],
            'place' => $place === null ? null : ['name' => $row->media_name, 'latitude' => $place['latitude'], 'longitude' => $place['longitude']],
        ];
    }

    public static function at(?string $utc): ?string
    {
        return $utc === null ? null : Carbon::parse($utc, 'UTC')->toIso8601ZuluString();
    }
}
