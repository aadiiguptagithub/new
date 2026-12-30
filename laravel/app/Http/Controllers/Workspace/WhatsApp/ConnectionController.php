<?php

namespace App\Http\Controllers\Workspace\WhatsApp;

use App\Domain\Identity\Permission;
use App\Domain\Tenancy\TenantContext;
use App\Domain\WhatsApp\Channels;
use App\Domain\WhatsApp\LinkedNumbers;
use App\Domain\WhatsApp\WhatsAppModule;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** The numbers of the company. Only people who manage the company come here. */
final class ConnectionController extends WhatsAppController
{
    public function __construct(private readonly Channels $channels) {}

    public function index(Request $request): JsonResponse
    {
        $this->enter($request, Permission::ManageCompany);

        return response()->json(['data' => $this->channels->overview(), 'allowance' => $this->channels->allowance(), 'default_lead_mode' => $this->channels->defaultLeadMode()]);
    }

    /** What happens with new chats on every number that has no setting of its own. */
    public function defaults(Request $request): JsonResponse
    {
        $viewer = $this->enter($request, Permission::ManageCompany);
        $mode = $request->validate(['lead_mode' => ['required', 'in:auto,ask']])['lead_mode'];
        $this->channels->saveDefaultLeadMode($mode, $viewer->userId);

        return response()->json(['data' => ['lead_mode' => $mode]]);
    }

    public function show(Request $request, string $channel): JsonResponse
    {
        $this->enter($request, Permission::ManageCompany);

        return $this->answer($this->channels->find($channel));
    }

    public function store(Request $request, TenantContext $context): JsonResponse
    {
        $viewer = $this->enter($request, Permission::ManageCompany);
        WhatsAppModule::requirePlan($context->id());

        return $this->answer($this->channels->connect($this->credentials($request, true), $viewer->userId, $viewer->membershipId), 201);
    }

    /** Reconnects a number. Secrets left blank keep their saved value. */
    public function reconnect(Request $request, TenantContext $context, string $channel): JsonResponse
    {
        $viewer = $this->enter($request, Permission::ManageCompany);
        WhatsAppModule::requirePlan($context->id());

        return $this->answer($this->channels->connect($this->credentials($request, false), $viewer->userId, $viewer->membershipId, $this->channels->findOfficial($channel)));
    }

    /** Starts linking an ordinary WhatsApp number. The page then asks for the QR code until the phone has scanned it. */
    public function link(Request $request, TenantContext $context, LinkedNumbers $linked): JsonResponse
    {
        $viewer = $this->enter($request, Permission::ManageCompany);
        WhatsAppModule::requirePlan($context->id(), LinkedNumbers::TYPE);
        $input = $request->validate(['name' => ['required', 'string', 'max:60'], 'lead_mode' => ['sometimes', 'required', Rule::in(Channels::LEAD_MODES)]]);

        return $this->answer($linked->link($input['name'], $viewer->userId, $viewer->membershipId, $input['lead_mode'] ?? 'default'), 201);
    }

    public function linkState(Request $request, LinkedNumbers $linked, string $channel): JsonResponse
    {
        $this->enter($request, Permission::ManageCompany);

        // The code opens the WhatsApp account of whoever scans it, so nothing on the way may keep a copy.
        return response()->json(['data' => $linked->progress($linked->find($channel))])->header('Cache-Control', 'no-store, private');
    }

    public function relink(Request $request, TenantContext $context, LinkedNumbers $linked, string $channel): JsonResponse
    {
        $this->enter($request, Permission::ManageCompany);
        WhatsAppModule::requirePlan($context->id(), LinkedNumbers::TYPE);
        $linked->relink($this->channels->find($channel));

        return $this->answer($this->channels->find($channel));
    }

    public function update(Request $request, string $channel): JsonResponse
    {
        $this->enter($request, Permission::ManageCompany);
        $input = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:60'],
            'staff' => ['sometimes', 'present', 'array', 'max:500'], 'staff.*' => ['required', 'ulid', 'distinct'],
            'default_assignee' => ['sometimes', 'nullable', 'ulid'],
            'lead_mode' => ['sometimes', 'required', Rule::in(Channels::LEAD_MODES)],
        ]);
        $this->channels->update($this->channels->find($channel), $input);

        return $this->answer($this->channels->find($channel));
    }

    public function test(Request $request, TenantContext $context, string $channel): JsonResponse
    {
        $this->enter($request, Permission::ManageCompany);
        WhatsAppModule::requirePlan($context->id());
        $checks = $this->channels->test($this->channels->findOfficial($channel));

        return response()->json(['checks' => $checks, 'data' => $this->channels->detail($this->channels->find($channel))]);
    }

    public function act(Request $request, string $channel, string $action): JsonResponse
    {
        $this->enter($request, Permission::ManageCompany);
        $row = $this->channels->find($channel);
        match ($action) {
            'default' => $this->channels->makeDefault($row),
            'pause' => $this->channels->pause($row),
            'resume' => $this->channels->resume($row),
            default => $this->channels->disconnect($row),
        };

        // A number that was never scanned is gone completely after a disconnect.
        $now = $this->channels->rows()->where('channel.public_id', $channel)->first();

        return $now === null ? response()->json(['data' => null]) : $this->answer($now);
    }

    /** @return array<string, mixed> */
    private function credentials(Request $request, bool $new): array
    {
        $secret = $new ? 'required' : 'nullable';

        return $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:60'],
            'lead_mode' => ['sometimes', 'required', Rule::in(Channels::LEAD_MODES)],
            'app_id' => ['required', 'string', 'regex:/\A\d{5,25}\z/'],
            'waba_id' => ['required', 'string', 'regex:/\A\d{5,25}\z/'],
            'phone_number_id' => ['required', 'string', 'regex:/\A\d{5,25}\z/'],
            'app_secret' => [$secret, 'string', 'regex:/\A[A-Za-z0-9]{16,128}\z/'],
            'access_token' => [$secret, 'string', 'regex:/\A[A-Za-z0-9_\-]{20,1000}\z/'],
            'pin' => ['nullable', 'string', 'regex:/\A\d{6}\z/'],
        ], [
            'app_id.regex' => 'Enter the App ID. It has digits only.', 'waba_id.regex' => 'Enter the account ID. It has digits only.',
            'phone_number_id.regex' => 'Enter the phone number ID. It has digits only and is not the phone number.',
            'app_secret.regex' => 'This does not look like an app secret. Copy it again from Meta.',
            'access_token.regex' => 'This does not look like an access token. Copy it again from Meta.',
            'pin.regex' => 'The PIN has 6 digits.',
        ]);
    }

    /**
     * The callback address and verify token are shown because someone has to paste them into Meta.
     * The app secret, access token and PIN never leave the server again.
     */
    private function answer(object $row, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $this->channels->detail($row) + ($row->type === LinkedNumbers::TYPE ? [] : [
            'callback_url' => route('public.whatsapp.webhook', ['channel' => $row->public_id]),
            'verify_token' => $this->channels->secrets($row)['verify_token'] ?? null,
            'webhook_verified' => $row->webhook_verified_at !== null,
        ])], $status);
    }
}
