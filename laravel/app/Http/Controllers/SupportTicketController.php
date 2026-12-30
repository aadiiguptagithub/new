<?php

namespace App\Http\Controllers;

use App\Domain\Billing\ManualSubscriptionPayments;
use App\Domain\Billing\PaymentMethods;
use App\Domain\Identity\Models\PlatformUser;
use App\Domain\Identity\Panel;
use App\Domain\Identity\Permission;
use App\Domain\Support\SupportAttachments;
use App\Domain\Support\SupportTickets;
use App\Support\DisplayTime;
use App\Support\FriendlyUrl;
use App\Support\PerPage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SupportTicketController extends Controller
{
    public function __construct(private SupportTickets $tickets, private SupportAttachments $attachments) {}

    public function index(Request $request): View
    {
        $panel = $this->authorizePanel($request);

        return view('support.index', [
            'panel' => $panel,
            'account' => $request->user(),
        ] + $this->sidebarData($request, $panel, 'page'));
    }

    public function show(Request $request, string $ticket): View
    {
        $panel = $this->authorizePanel($request);
        $request->validate(['page' => ['nullable', 'integer', 'between:1,10000']]);
        $thread = FriendlyUrl::where(
            $this->tickets->listing($panel)->join('tenants', 'tenants.id', '=', 'support_tickets.tenant_id'),
            $ticket,
            'support_tickets'
        )->firstOrFail([
            'support_tickets.id',
            'support_tickets.tenant_id',
            'support_tickets.public_id',
            'support_tickets.url_reference',
            'support_tickets.subject',
            'support_tickets.state',
            'support_tickets.revision',
            'support_tickets.priority',
            'support_tickets.assigned_to',
            'support_tickets.created_at',
            'support_tickets.updated_at',
            'tenants.name as company',
        ]);

        $messages = $this->tickets->messages($thread)
            ->leftJoin('users', 'users.id', '=', 'support_messages.user_id')
            ->leftJoin('platform_users', 'platform_users.id', '=', 'support_messages.platform_user_id')
            ->latest('support_messages.id')
            ->paginate(PerPage::resolve(40, $request), [
                'support_messages.id',
                'support_messages.body',
                'support_messages.attachment_name',
                'support_messages.attachment_mime',
                'support_messages.attachment_bytes',
                'support_messages.created_at',
                'support_messages.platform_user_id',
                'support_messages.user_id',
                'users.name as customer_name',
                'platform_users.name as support_name',
            ]);

        $actorId = (int) $request->user()->id;

        return view('support.show', [
            'panel' => $panel,
            'account' => $request->user(),
            'thread' => $thread,
            'messages' => $messages,
            'notifications' => DB::table('support_notification_outbox')
                ->where('tenant_id', $thread->tenant_id)
                ->where('ticket_id', $thread->id)
                ->where('panel', $panel->value)
                ->where('actor_id', $actorId)
                ->latest('id')
                ->limit(20)
                ->get(['public_id', 'state', 'attempts', 'error_code']),
            'unread' => $this->tickets->unread($thread, $panel, $actorId),
            'payment' => $this->payment($thread, withChange: true),
            'canReviewPayment' => $panel === Panel::Platform && Gate::allows(Permission::ManageFinance->value),
            'assignees' => $panel === Panel::Platform
                ? PlatformUser::query()->where('status', 'active')->whereIn('role', ['owner', 'support'])->orderBy('name')->limit(100)->get(['id', 'public_id', 'name'])
                : collect(),
        ] + $this->sidebarData($request, $panel, 'threads_page'));
    }

    public function store(Request $request): RedirectResponse
    {
        $panel = $this->authorizePanel($request);
        if ($panel === Panel::Platform) {
            $data = $request->validate([
                'company' => ['required', 'ulid'],
                'priority' => ['nullable', 'in:low,normal,high,urgent'],
                'subject' => ['required', 'string', 'max:160'],
                'body' => ['required', 'string', 'max:6000'],
                'request_key' => ['required', 'uuid'],
            ]);
            $ticket = $this->tickets->createFromPlatform(
                (int) $request->user()->id,
                (string) $data['company'],
                strtolower($data['request_key']),
                $data['subject'],
                $data['body'],
                (string) ($data['priority'] ?? 'normal'),
            );

            return redirect()->route(
                $this->showRouteName($request, Panel::Platform),
                FriendlyUrl::of('support_tickets', $ticket, $data['subject'])
            )->with('status', 'Support conversation created for company.');
        }

        $data = $request->validate([
            'subject' => ['required', 'string', 'max:160'],
            'body' => ['required', 'string', 'max:6000'],
            'request_key' => ['required', 'uuid'],
            'attachment' => SupportAttachments::RULES,
        ]);
        $attachment = $request->hasFile('attachment') ? $this->attachments->store($request->file('attachment')) : null;
        try {
            $ticket = $this->tickets->create((int) $request->user()->id, strtolower($data['request_key']), $data['subject'], $data['body'], $attachment);
        } finally {
            $this->discardUnused($attachment);
        }
        $isLegacy = $request->routeIs('*.legacy.*');
        $showRoute = match (true) {
            $isLegacy => 'workspace.tickets.legacy.show',
            $request->routeIs('*.chat.*') => 'workspace.tickets.chat.show',
            default => 'workspace.tickets.show',
        };

        return redirect()->route(
            $showRoute,
            $isLegacy ? $ticket : FriendlyUrl::of('support_tickets', $ticket, $data['subject'])
        )->with('status', 'Ticket created.');
    }

    public function reply(Request $request, string $ticket): JsonResponse|RedirectResponse
    {
        $panel = $this->authorizePanel($request);
        $data = $request->validate([
            'body' => ['required_without:attachment', 'nullable', 'string', 'max:6000'],
            'request_key' => ['required', 'uuid'],
            'attachment' => SupportAttachments::RULES,
        ]);
        $actorId = (int) $request->user()->id;
        $key = strtolower($data['request_key']);
        $attachment = $request->hasFile('attachment') ? $this->attachments->store($request->file('attachment')) : null;
        try {
            $this->tickets->reply($panel, $ticket, $actorId, $key, (string) ($data['body'] ?? ''), $attachment);
        } finally {
            $this->discardUnused($attachment);
        }
        $row = FriendlyUrl::where($this->tickets->listing($panel), $ticket, 'support_tickets')
            ->firstOrFail(['id', 'tenant_id', 'public_id', 'url_reference', 'subject', 'state', 'revision']);

        if ($request->expectsJson()) {
            $replayKey = hash('sha256', $panel->value.'|'.$actorId.'|'.$key);
            $saved = $this->tickets->messages($row)->where('replay_key', $replayKey)->first()
                ?? $this->tickets->messages($row)->latest('id')->firstOrFail();

            return response()->json([
                'sent' => true,
                'state' => (string) $row->state,
                'revision' => (int) $row->revision,
                'unread' => $this->tickets->unread($row, $panel, $actorId),
                'message' => [
                    'id' => (int) $saved->id,
                    'body' => (string) $saved->body,
                    'attachment' => $this->attachmentPayload($request, $panel, $ticket, $saved),
                    'created_at' => (string) $saved->created_at,
                    'time_label' => DisplayTime::format((string) $saved->created_at, 'd M, h:i a'),
                    'from_support' => $saved->platform_user_id !== null,
                    'sender_name' => (string) ($request->user()->name ?? ($panel === Panel::Platform ? 'Platform support' : 'Customer workspace')),
                ],
            ]);
        }

        return redirect()->route($this->showRouteName($request, $panel), $this->targetParam($request, $row))->with('status', 'Reply sent.');
    }

    public function status(Request $request, string $ticket): RedirectResponse
    {
        $panel = $this->authorizePanel($request);
        $data = $request->validate(['state' => ['required', 'in:open,closed'], 'revision' => ['required', 'integer', 'min:1']]);
        $this->tickets->changeState($ticket, $data['state'], (int) $data['revision'], $panel, (int) $request->user()->id);
        $row = FriendlyUrl::where($this->tickets->listing($panel), $ticket, 'support_tickets')->firstOrFail(['public_id', 'url_reference', 'subject']);

        return redirect()->route($this->showRouteName($request, $panel), $this->targetParam($request, $row))->with('status', 'Ticket status updated.');
    }

    public function metadata(Request $request, string $ticket): RedirectResponse
    {
        abort_unless($this->authorizePanel($request) === Panel::Platform, 403);
        $data = $request->validate(['revision' => ['required', 'integer', 'min:1'], 'priority' => ['required', 'in:low,normal,high,urgent'], 'assignee' => ['nullable', 'ulid']]);
        $this->tickets->metadata($ticket, (int) $request->user()->id, (int) $data['revision'], $data['priority'], $data['assignee'] ?? null);
        $row = FriendlyUrl::where($this->tickets->listing(Panel::Platform), $ticket, 'support_tickets')->firstOrFail(['public_id', 'url_reference', 'subject']);

        return redirect()->route($this->showRouteName($request, Panel::Platform), $this->targetParam($request, $row))->with('status', 'Ticket assignment updated.');
    }

    public function updates(Request $request, string $ticket): JsonResponse
    {
        $panel = $this->authorizePanel($request);
        $input = $request->validate(['after' => ['nullable', 'integer', 'min:0']]);
        $row = FriendlyUrl::where($this->tickets->listing($panel), $ticket, 'support_tickets')->firstOrFail();
        $messages = $this->tickets->messages($row)
            ->leftJoin('users', 'users.id', '=', 'support_messages.user_id')
            ->leftJoin('platform_users', 'platform_users.id', '=', 'support_messages.platform_user_id')
            ->where('support_messages.id', '>', $input['after'] ?? 0)
            ->orderBy('support_messages.id')
            ->limit(25)
            ->get([
                'support_messages.id',
                'support_messages.body',
                'support_messages.attachment_name',
                'support_messages.attachment_mime',
                'support_messages.attachment_bytes',
                'support_messages.created_at',
                'support_messages.platform_user_id',
                'users.name as customer_name',
                'platform_users.name as support_name',
            ]);

        return response()->json([
            'state' => $row->state,
            'revision' => $row->revision,
            'unread' => $this->tickets->unread($row, $panel, (int) $request->user()->id),
            'payment' => $this->payment($row)?->state,
            'messages' => $messages->map(fn ($message) => [
                'id' => (int) $message->id,
                'body' => (string) $message->body,
                'attachment' => $this->attachmentPayload($request, $panel, $ticket, $message),
                'created_at' => (string) $message->created_at,
                'time_label' => DisplayTime::format((string) $message->created_at, 'd M, h:i a'),
                'from_support' => $message->platform_user_id !== null,
                'sender_name' => $message->platform_user_id !== null
                    ? (string) ($message->support_name ?: 'Platform support')
                    : (string) ($message->customer_name ?: 'Customer workspace'),
            ]),
        ]);
    }

    /** The image or PDF of one message, for the two sides of this chat only. */
    public function file(Request $request, string $ticket, int $message): StreamedResponse
    {
        $panel = $this->authorizePanel($request);
        $row = FriendlyUrl::where($this->tickets->listing($panel), $ticket, 'support_tickets')->firstOrFail(['id', 'tenant_id']);

        return $this->attachments->respond($this->tickets->messages($row)->where('id', $message)->whereNotNull('attachment_path')->firstOrFail());
    }

    public function read(Request $request, string $ticket): JsonResponse|RedirectResponse
    {
        $panel = $this->authorizePanel($request);
        $data = $request->validate(['message' => ['required', 'integer', 'min:1']]);
        $this->tickets->acknowledge($panel, $ticket, (int) $request->user()->id, (int) $data['message']);
        if ($request->expectsJson()) {
            return response()->json(['read' => true]);
        }
        $row = FriendlyUrl::where($this->tickets->listing($panel), $ticket, 'support_tickets')->firstOrFail(['public_id', 'url_reference', 'subject']);

        return redirect()->route($this->showRouteName($request, $panel), $this->targetParam($request, $row));
    }

    public function retryNotification(Request $request, string $ticket, string $notification): RedirectResponse
    {
        $panel = $this->authorizePanel($request);
        $thread = FriendlyUrl::where($this->tickets->listing($panel), $ticket, 'support_tickets')->firstOrFail();
        DB::table('support_notification_outbox')->where('tenant_id', $thread->tenant_id)->where('ticket_id', $thread->id)
            ->where('public_id', $notification)->where('panel', $panel->value)->where('actor_id', $request->user()->id)->where('state', 'failed')
            ->update(['state' => 'pending', 'error_code' => null, 'queued_at' => null, 'updated_at' => now()]);

        return redirect()->route($this->showRouteName($request, $panel), $this->targetParam($request, $thread))
            ->with('status', 'Eligible failed notification queued for retry. Uncertain handoffs require provider reconciliation.');
    }

    /**
     * @return array<string, mixed>
     */
    private function sidebarData(Request $request, Panel $panel, string $pageName): array
    {
        $filters = $request->validate([
            'state' => ['nullable', 'in:open,closed'],
            'q' => ['nullable', 'string', 'max:120'],
            $pageName => ['nullable', 'integer', 'between:1,10000'],
        ]);
        $search = trim((string) ($filters['q'] ?? ''));

        $countsRow = $this->tickets->listing($panel)
            ->selectRaw("COUNT(*) as total_count, SUM(CASE WHEN support_tickets.state = 'open' THEN 1 ELSE 0 END) as open_count, SUM(CASE WHEN support_tickets.state = 'closed' THEN 1 ELSE 0 END) as closed_count")
            ->first();

        $rows = $this->tickets->listing($panel)
            ->join('tenants', 'tenants.id', '=', 'support_tickets.tenant_id')
            ->when($filters['state'] ?? null, fn ($query, $state) => $query->where('support_tickets.state', $state))
            ->when($search !== '', function ($query) use ($search, $panel): void {
                $escaped = '%'.addcslashes($search, '%_\\').'%';
                $query->where(function ($inner) use ($escaped, $panel): void {
                    $inner->where('support_tickets.subject', 'like', $escaped);
                    if ($panel === Panel::Platform) {
                        $inner->orWhere('tenants.name', 'like', $escaped);
                    }
                });
            })
            ->latest('support_tickets.updated_at')
            ->latest('support_tickets.id')
            ->paginate(
                PerPage::resolve(25, $request),
                [
                    'support_tickets.id',
                    'support_tickets.tenant_id',
                    'support_tickets.public_id',
                    'support_tickets.url_reference',
                    'support_tickets.subject',
                    'support_tickets.state',
                    'support_tickets.priority',
                    'support_tickets.assigned_to',
                    'support_tickets.updated_at',
                    'tenants.name as company',
                ],
                $pageName
            )
            ->withQueryString();

        $ticketIds = collect($rows->items())->pluck('id')->map(fn ($id) => (int) $id)->all();
        $tenantIds = collect($rows->items())->pluck('tenant_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
        $latestPreviews = [];
        $unreadByTicket = [];

        if ($ticketIds !== []) {
            $maxSub = DB::table('support_messages')
                ->whereIn('tenant_id', $tenantIds)
                ->whereIn('ticket_id', $ticketIds)
                ->groupBy('ticket_id')
                ->selectRaw('ticket_id, MAX(id) as max_id');

            $latestRows = DB::table('support_messages as m')
                ->joinSub($maxSub, 'latest', fn ($join) => $join->on('m.id', '=', 'latest.max_id'))
                ->whereIn('m.tenant_id', $tenantIds)
                ->get(['m.ticket_id', 'm.body', 'm.attachment_name', 'm.created_at', 'm.platform_user_id']);

            foreach ($latestRows as $msg) {
                $latestPreviews[(int) $msg->ticket_id] = [
                    'body' => (string) $msg->body !== '' ? (string) $msg->body : (string) $msg->attachment_name,
                    'created_at' => (string) $msg->created_at,
                    'from_support' => $msg->platform_user_id !== null,
                ];
            }

            $actorId = (int) $request->user()->id;
            $incomingCol = $panel === Panel::Workspace ? 'm.platform_user_id' : 'm.user_id';
            $unreadRows = DB::table('support_messages as m')
                ->leftJoin('support_reads as r', function ($join) use ($panel, $actorId): void {
                    $join->on('r.ticket_id', '=', 'm.ticket_id')
                        ->where('r.panel', '=', $panel->value)
                        ->where('r.actor_id', '=', $actorId);
                })
                ->whereIn('m.tenant_id', $tenantIds)
                ->whereIn('m.ticket_id', $ticketIds)
                ->whereNotNull($incomingCol)
                ->whereRaw('m.id > COALESCE(r.last_message_id, 0)')
                ->groupBy('m.ticket_id')
                ->selectRaw('m.ticket_id, COUNT(*) as unread_count')
                ->get();

            foreach ($unreadRows as $u) {
                $unreadByTicket[(int) $u->ticket_id] = (int) $u->unread_count;
            }
        }

        return [
            'rows' => $rows,
            'filters' => $filters,
            'latestPreviews' => $latestPreviews,
            'unreadByTicket' => $unreadByTicket,
            'stateCounts' => [
                'all' => (int) ($countsRow->total_count ?? 0),
                'open' => (int) ($countsRow->open_count ?? 0),
                'closed' => (int) ($countsRow->closed_count ?? 0),
            ],
            'ticketCompanies' => $panel === Panel::Platform
                ? DB::table('tenants')->where('status', 'active')->orderBy('name')->limit(50)->get(['public_id', 'name'])
                : collect(),
        ];
    }

    /** A file whose message was not saved (a failed or repeated request) must not stay on disk. */
    private function discardUnused(?array $attachment): void
    {
        if ($attachment !== null && ! DB::table('support_messages')->where('attachment_path', $attachment['path'])->exists()) {
            $this->attachments->discard($attachment);
        }
    }

    /** @return array{url: string, name: string, image: bool, size: string}|null */
    private function attachmentPayload(Request $request, Panel $panel, string $ticket, object $message): ?array
    {
        return $message->attachment_name === null ? null : [
            'url' => route(str_replace('.show', '.file', $this->showRouteName($request, $panel)), [$ticket, (int) $message->id]),
            'name' => (string) $message->attachment_name,
            'image' => str_starts_with((string) $message->attachment_mime, 'image/'),
            'size' => number_format(max(1, (int) ceil($message->attachment_bytes / 1024))).' KB',
        ];
    }

    /** The bank transfer this chat was opened for, if any. */
    private function payment(object $ticket, bool $withChange = false): ?object
    {
        $payment = DB::table('manual_subscription_payments as payments')
            ->join('plan_versions', 'plan_versions.id', '=', 'payments.plan_version_id')
            ->where('payments.tenant_id', $ticket->tenant_id)->where('payments.support_ticket_id', $ticket->id)
            ->first(['payments.tenant_id', 'payments.subscription_id', 'payments.plan_version_id', 'payments.submitted_by', 'payments.public_id', 'payments.state', 'payments.method', 'payments.cycle', 'payments.amount_minor', 'payments.currency',
                'payments.transaction_reference', 'payments.review_note', 'payments.reviewed_at', 'payments.created_at', 'plan_versions.name as plan_name']);
        if ($payment !== null) {
            $payment->transaction_reference = $payment->transaction_reference === null ? null : Crypt::decryptString($payment->transaction_reference);
            $payment->plan_change = $withChange ? ManualSubscriptionPayments::planChange($payment) : null;
            $payment->verify_by = DisplayTime::parse($payment->created_at)?->addHours(PaymentMethods::VERIFY_WITHIN_HOURS)->format('d M, g:i a');
        }

        return $payment;
    }

    private function showRouteName(Request $request, Panel $panel): string
    {
        return match (true) {
            $request->routeIs('*.legacy.*') => $panel->value.'.tickets.legacy.show',
            $request->routeIs('*.chat.*') => $panel->value.'.tickets.chat.show',
            $request->routeIs('*.friendly.*') => $panel->value.'.tickets.friendly.show',
            default => $panel->value.'.tickets.show',
        };
    }

    private function targetParam(Request $request, object $row): string
    {
        if ($request->routeIs('*.legacy.*')) {
            return (string) $row->public_id;
        }

        return FriendlyUrl::ref($row->url_reference ?? null, (string) $row->public_id, (string) ($row->subject ?? ''));
    }

    private function authorizePanel(Request $request): Panel
    {
        $panel = $request->routeIs('platform.tickets.*') ? Panel::Platform : Panel::Workspace;
        Gate::authorize(($panel === Panel::Platform ? Permission::ManageSupport : Permission::ManageCompany)->value);

        return $panel;
    }
}
