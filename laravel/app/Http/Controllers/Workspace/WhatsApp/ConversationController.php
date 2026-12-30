<?php

namespace App\Http\Controllers\Workspace\WhatsApp;

use App\Domain\Crm\LeadDirectory;
use App\Domain\Identity\Permission;
use App\Domain\WhatsApp\ChatAccess;
use App\Domain\WhatsApp\Inbox;
use App\Domain\WhatsApp\LeadChat;
use App\Domain\WhatsApp\LeadLink;
use App\Domain\WhatsApp\Templates;
use App\Domain\WhatsApp\Viewer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\HeaderUtils;

/** The team inbox. A member only ever reaches the chats ChatAccess gives them. Deciding about the lead stays with whoever handles leads. */
final class ConversationController extends WhatsAppController
{
    /** Shown inside the page. Everything else is a download, so a file can never run as part of this site. */
    private const INLINE = ['image/jpeg', 'image/png', 'image/webp', 'video/mp4', 'audio/ogg', 'audio/mpeg', 'audio/mp4', 'audio/aac'];

    public function __construct(private readonly Inbox $inbox, private readonly LeadLink $leads) {}

    public function index(Request $request): JsonResponse
    {
        $viewer = $this->enterChats($request);

        return response()->json(['version' => $this->inbox->version($viewer)] + $this->inbox->list($viewer, $this->query($request)));
    }

    /** What an open page asks every few seconds. Nothing new is answered without reading any chat. */
    public function feed(Request $request): JsonResponse
    {
        $viewer = $this->enterChats($request);
        $query = $this->query($request) + $request->validate(['version' => ['nullable', 'string', 'max:60'], 'chat' => ['nullable', 'ulid']]);
        $version = $this->inbox->version($viewer);
        if (($query['version'] ?? null) === $version) {
            return response()->json(['version' => $version, 'changed' => false]);
        }

        return response()->json(['version' => $version, 'changed' => true] + $this->inbox->list($viewer, $query)
            + (filled($query['chat'] ?? null) ? ['chat' => $this->inbox->thread($this->inbox->find($viewer, $query['chat']), $viewer)] : []));
    }

    public function show(Request $request, string $conversation): JsonResponse
    {
        $viewer = $this->enterChats($request);
        $input = $request->validate(['before' => ['nullable', 'ulid']]);

        return response()->json(['data' => $this->inbox->thread($this->inbox->find($viewer, $conversation), $viewer, $input['before'] ?? null)]);
    }

    public function read(Request $request, string $conversation): JsonResponse
    {
        $viewer = $this->enter($request, Permission::EditLeads);
        $this->inbox->read($this->inbox->find($viewer, $conversation));

        return response()->json(['data' => ['unread' => 0]]);
    }

    public function update(Request $request, string $conversation): JsonResponse
    {
        $viewer = $this->enter($request, Permission::EditLeads);
        $input = $request->validate([
            'assignee' => ['sometimes', 'nullable', 'ulid'], 'priority' => ['sometimes', 'required', Rule::in(Inbox::PRIORITIES)],
            'opted_out' => ['sometimes', 'required', 'boolean'], 'stage' => ['sometimes', 'required', 'ulid'], 'not_lead' => ['sometimes', 'accepted'],
        ]);
        $row = $this->inbox->find($viewer, $conversation);
        if (isset($input['stage'])) {
            $this->leads->changeStage((int) $row->id, $input['stage'], $viewer);
        }
        if (isset($input['not_lead'])) {
            $this->leads->markNotLead((int) $row->id);
        }
        if (array_key_exists('opted_out', $input)) {
            $input['opted_out'] = $request->boolean('opted_out');
        }
        $this->inbox->change($row, $input);

        return $this->answer($viewer, $conversation);
    }

    /** Sends a reply with an optional file, or saves a note only the team can read. */
    public function send(Request $request, string $conversation): JsonResponse
    {
        $viewer = $this->enterChats($request);
        $input = $request->validate([
            'kind' => ['required', 'in:reply,note'], 'request_key' => $this->requestKey(),
            'text' => ['nullable', 'required_without:file', 'string', $request->hasFile('file') ? 'max:1024' : 'max:4096'],
            'file' => ['nullable', 'file', 'prohibited_if:kind,note', 'max:'.config('whatsapp.upload_kilobytes')],
        ], [
            'text.required_without' => 'Write a message or add a file.', 'text.max' => 'This text is too long. The limit is :max characters.',
            'file.max' => 'Choose a file up to 5 MB.', 'file.uploaded' => 'The file could not be uploaded. Choose a file up to 5 MB.',
        ]);
        $row = $this->inbox->find($viewer, $conversation);
        if ($input['kind'] === 'note') {
            $this->inbox->note($row, trim($input['text']), $input['request_key'], $viewer);
        } else {
            $this->inbox->reply($row, filled($input['text'] ?? null) ? trim($input['text']) : null, $request->file('file'), $input['request_key'], $viewer);
        }

        return $this->answer($viewer, $conversation, 201);
    }

    public function retry(Request $request, string $conversation, string $message): JsonResponse
    {
        $viewer = $this->enterChats($request);
        $this->inbox->retry($this->inbox->find($viewer, $conversation), $message);

        return $this->answer($viewer, $conversation);
    }

    public function fetch(Request $request, string $conversation, string $message): JsonResponse
    {
        $viewer = $this->enterChats($request);
        $this->inbox->fetchFile($this->inbox->find($viewer, $conversation), $message);

        return $this->answer($viewer, $conversation);
    }

    public function template(Request $request, Templates $templates, string $conversation): JsonResponse
    {
        $viewer = $this->enterChats($request);
        $input = $request->validate([
            'template' => ['required', 'ulid'], 'request_key' => $this->requestKey(),
            'values' => ['sometimes', 'array', 'max:50'], 'values.*' => ['nullable', 'string', 'max:500'],
            'file' => ['nullable', 'file', 'max:'.config('whatsapp.upload_kilobytes')],
        ], ['file.max' => 'Choose a file up to 5 MB.', 'file.uploaded' => 'The file could not be uploaded. Choose a file up to 5 MB.']);
        $row = $this->inbox->find($viewer, $conversation);
        $this->inbox->template($row, $templates->find($input['template']), array_filter($input['values'] ?? [], filled(...)), $request->file('file'), $input['request_key'], $viewer);

        return $this->answer($viewer, $conversation, 201);
    }

    public function lead(Request $request, string $conversation): JsonResponse
    {
        $viewer = $this->enter($request, Permission::EditLeads);
        $input = $request->validate([
            'name' => ['required', 'string', 'max:116'], 'phone' => ['nullable', 'string', 'max:32'], 'requirement' => ['nullable', 'string', 'max:2000'],
            'assignee' => ['nullable', 'ulid'], 'request_key' => $this->requestKey(),
        ]);
        $this->leads->add((int) $this->inbox->find($viewer, $conversation)->id, $input, $viewer);

        return $this->answer($viewer, $conversation, 201);
    }

    /** Opens the chat of a lead from its own page. */
    public function start(Request $request, LeadDirectory $directory, LeadChat $chats, ChatAccess $access, string $lead): JsonResponse
    {
        $viewer = $this->enterChats($request);
        $record = $directory->find($lead);
        abort_if($record->archived_at !== null, 409, 'Restore this lead before you write to it.');
        abort_unless($access->covers($viewer, $record), 403, 'You can only access leads assigned to you.');

        return response()->json(['chat' => $chats->start($record, $viewer)]);
    }

    public function media(Request $request, string $message): BinaryFileResponse
    {
        $file = $this->inbox->media($this->enterChats($request), $message);
        $inline = in_array($file->media_mime, self::INLINE, true) && ! $request->boolean('download');
        $name = str_replace(['/', '\\', '%'], '_', $file->media_name ?? $file->type.'.'.pathinfo($file->absolute, PATHINFO_EXTENSION));

        return response()->file($file->absolute, [
            'Content-Type' => $file->media_mime, 'X-Content-Type-Options' => 'nosniff',
            // A sent file never changes, so the browser may keep it for this person.
            'Cache-Control' => 'private, max-age=86400',
            'Content-Disposition' => HeaderUtils::makeDisposition($inline ? 'inline' : 'attachment', $name, (string) preg_replace('/[^\x20-\x7E]/', '_', $name)),
        ]);
    }

    /** @return array<string, mixed> */
    private function query(Request $request): array
    {
        return $request->validate([
            'channel' => ['nullable', 'ulid'], 'filter' => ['nullable', Rule::in(Inbox::FILTERS)],
            'search' => ['nullable', 'string', 'max:80'], 'page' => ['nullable', 'integer', 'between:1,500'],
        ]);
    }

    private function answer(Viewer $viewer, string $conversation, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $this->inbox->thread($this->inbox->find($viewer, $conversation), $viewer)], $status);
    }
}
