<?php

namespace App\Http\Controllers\Workspace\WhatsApp;

use App\Domain\Identity\Permission;
use App\Domain\WhatsApp\Audience;
use App\Domain\WhatsApp\Campaigns;
use App\Domain\WhatsApp\Viewer;
use App\Domain\WhatsApp\WhatsAppModule;
use App\Support\WorkScheduleClock;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/** Campaigns: choosing contacts, sending, pausing and the numbers of the report. */
final class CampaignController extends WhatsAppController
{
    public function __construct(private readonly Campaigns $campaigns, private readonly Audience $audience) {}

    public function index(Request $request): JsonResponse
    {
        $this->enter($request, Permission::ManageCompany);

        return response()->json(['data' => $this->campaigns->all()]);
    }

    public function show(Request $request, string $campaign): JsonResponse
    {
        $this->enter($request, Permission::ManageCompany);
        $row = $this->campaigns->find($campaign);

        return response()->json(['data' => $this->campaigns->present($row) + ['statuses' => (object) $this->campaigns->statusCounts($row)]]);
    }

    /** Counts what a list would reach. The contacts themselves stay on the server, apart from a few examples. */
    public function audience(Request $request): JsonResponse
    {
        $viewer = $this->enter($request, Permission::ManageCompany);
        $found = $this->contacts($request, $viewer);
        $examples = [];
        foreach (array_slice($found['contacts'], 0, 5, true) as $phone => $name) {
            $examples[] = ['name' => $name, 'phone' => WhatsAppModule::display((string) $phone)];
        }
        unset($found['contacts']);

        return response()->json(['data' => $found + ['examples' => $examples, 'limit' => (int) config('whatsapp.campaign_contacts')]]);
    }

    public function people(Request $request): JsonResponse
    {
        $viewer = $this->enter($request, Permission::ManageCompany);
        $input = $request->validate(['search' => ['nullable', 'string', 'max:80']]);

        return response()->json(['data' => $this->audience->people($viewer, trim((string) ($input['search'] ?? '')))]);
    }

    public function store(Request $request): JsonResponse
    {
        $viewer = $this->enter($request, Permission::ManageCompany);
        $input = $request->validate($this->messageRules() + [
            'name' => ['required', 'string', 'max:80'], 'consent' => ['accepted'], 'request_key' => $this->requestKey(),
            'when' => ['required', 'in:now,later'],
            'scheduled_at' => ['nullable', 'required_if:when,later', 'date_format:Y-m-d\TH:i'],
        ], $this->words() + ['consent.accepted' => 'Confirm that these contacts agreed to get messages from you.', 'scheduled_at.required_if' => 'Choose a date and time.']);
        $at = null;
        if ($input['when'] === 'later') {
            $at = Carbon::createFromFormat('Y-m-d\TH:i', $input['scheduled_at'], WorkScheduleClock::TIMEZONE)->utc();
            if ($at->isPast() || $at->gt(now()->addDays(90))) {
                throw ValidationException::withMessages(['scheduled_at' => 'Choose a time in the next 90 days.']);
            }
        }
        $row = $this->campaigns->create([
            'name' => $input['name'], 'channel' => $input['channel'], 'template' => $input['template'], 'values' => array_filter($input['values'] ?? [], filled(...)),
            'audience' => (string) $request->input('audience'), 'scheduled_at' => $at, 'request_key' => strtolower($input['request_key']),
        ], $this->contacts($request, $viewer)['contacts'], $request->file('header_file'), $input['copy_file_from'] ?? null, $viewer);

        return response()->json(['data' => $this->campaigns->present($row)], 201);
    }

    public function test(Request $request): JsonResponse
    {
        $viewer = $this->enter($request, Permission::ManageCompany);
        $input = $request->validate($this->messageRules() + ['phone' => ['required', 'string', 'max:32']], $this->words());
        $phone = WhatsAppModule::phone($input['phone']) ?? throw ValidationException::withMessages(['phone' => 'Enter a phone number with 10 to 15 digits.']);
        $this->campaigns->test($input['channel'], $input['template'], array_filter($input['values'] ?? [], filled(...)), $phone, $request->file('header_file'), $input['copy_file_from'] ?? null, $viewer);

        return response()->json(['sent' => true]);
    }

    public function act(Request $request, string $campaign, string $action): JsonResponse
    {
        $this->enter($request, Permission::ManageCompany);
        $row = $this->campaigns->find($campaign);
        $action === 'pause' ? $this->campaigns->pause($row) : $this->campaigns->resume($row);

        return response()->json(['data' => $this->campaigns->present($this->campaigns->find($campaign))]);
    }

    /** @return array<string, mixed> */
    private function contacts(Request $request, Viewer $viewer): array
    {
        $input = $request->validate([
            'audience' => ['required', 'in:file,crm,paste'],
            'file' => ['nullable', 'required_if:audience,file', 'file', 'max:'.config('whatsapp.upload_kilobytes')],
            'name_column' => ['nullable', 'integer', 'between:-1,200'], 'phone_column' => ['nullable', 'integer', 'between:0,200'],
            'people' => ['nullable', 'required_if:audience,crm', 'string', 'max:400000'],
            'numbers' => ['nullable', 'required_if:audience,paste', 'string', 'max:400000'],
        ], [
            'file.required_if' => 'Add a CSV or Excel file.', 'file.max' => 'Choose a file up to 5 MB.', 'file.uploaded' => 'The file could not be uploaded. Choose a file up to 5 MB.',
            'people.required_if' => 'Choose at least one contact.', 'numbers.required_if' => 'Enter at least one phone number.',
        ]);
        if ($input['audience'] === 'crm') {
            // One text field, because PHP cuts long lists of form fields without a word.
            $ids = array_filter(explode(',', $input['people']), static fn (string $id): bool => preg_match('/\A(?:lead|client):[0-9A-Z]{26}\z/', $id) === 1);

            return $this->audience->chosen(array_values($ids), $viewer);
        }
        if ($input['audience'] === 'paste') {
            return $this->audience->typed($input['numbers']);
        }
        $name = isset($input['name_column']) ? (int) $input['name_column'] : null;
        $found = $this->audience->file($request->file('file'), $name === -1 ? null : $name, isset($input['phone_column']) ? (int) $input['phone_column'] : null);
        if ($name === -1) {
            // The file has names, but the person chose not to use them.
            $found['name_column'] = null;
            $found['contacts'] = array_map(static fn (): null => null, $found['contacts']);
        }

        return $found;
    }

    /** @return array<string, mixed> */
    private function messageRules(): array
    {
        return [
            'channel' => ['required', 'ulid'], 'template' => ['required', 'ulid'],
            'values' => ['nullable', 'array', 'max:50'], 'values.*' => ['nullable', 'string', 'max:500'],
            'header_file' => ['nullable', 'file', 'max:'.config('whatsapp.upload_kilobytes')], 'copy_file_from' => ['nullable', 'ulid'],
        ];
    }

    /** @return array<string, string> */
    private function words(): array
    {
        return ['channel.required' => 'Choose a number.', 'template.required' => 'Choose a template.',
            'header_file.max' => 'Choose a file up to 5 MB.', 'header_file.uploaded' => 'The file could not be uploaded. Choose a file up to 5 MB.'];
    }
}
