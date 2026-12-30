<?php

namespace App\Http\Controllers\Workspace\WhatsApp;

use App\Domain\Crm\LeadDirectory;
use App\Domain\Crm\LeadWork;
use App\Domain\Identity\Panel;
use App\Domain\Identity\Permission;
use App\Domain\Tenancy\TenantContext;
use App\Domain\WhatsApp\BridgeClient;
use App\Domain\WhatsApp\Campaigns;
use App\Domain\WhatsApp\Channels;
use App\Domain\WhatsApp\ChatAccess;
use App\Domain\WhatsApp\Inbox;
use App\Domain\WhatsApp\LeadChat;
use App\Domain\WhatsApp\Templates;
use App\Domain\WhatsApp\WhatsAppModule;
use App\Support\FriendlyUrl;
use App\Support\PerPage;
use App\Support\WorkScheduleClock;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** The pages of the module. They show what the API of the same section returns; every change goes through that API. */
final class WhatsAppPageController extends WhatsAppController
{
    public function __construct(private readonly Channels $channels, private readonly TenantContext $context) {}

    public function connections(Request $request, LeadWork $work): View
    {
        $this->enter($request, Permission::ManageCompany);
        // A sheet with every shared component in every state, for reviewing the design.
        if ($request->query('state') === 'components' && ! app()->isProduction()) {
            return $this->page($request, 'components');
        }

        $allowance = $this->channels->allowance();

        return $this->page($request, 'connections', [
            'allowance' => $allowance, 'inPlan' => $allowance['official']['included'] || $allowance['qr']['included'], 'bridge' => BridgeClient::configured(),
            'defaultLeadMode' => $this->channels->defaultLeadMode(),
            'channels' => $this->channels->overview(), 'staff' => $this->people($work),
            'today' => $this->channels->today(WorkScheduleClock::current()->today->toDateTimeString()),
        ]);
    }

    public function chats(Request $request, Inbox $inbox, Templates $templates, LeadDirectory $leads, ChatAccess $access, LeadChat $chats): View
    {
        $viewer = $this->enterChats($request);
        $asked = $request->validate(['lead' => ['nullable', 'string', 'regex:/\A'.FriendlyUrl::PATTERN.'\z/']])['lead'] ?? null;
        $lead = $asked === null ? null : (FriendlyUrl::isRawUlid($asked) ? $leads->find($asked) : $leads->findByUrlReference($asked));
        abort_unless($lead === null || $access->covers($viewer, $lead), 404);
        $channels = $access->numbers($viewer)->orderByDesc('channel.is_default')->orderBy('channel.id')->get();

        $plans = WhatsAppModule::plans($this->context->id());

        return $this->page($request, 'chats', [
            'plans' => $plans, 'inPlan' => in_array(true, $plans, true),
            'channels' => $channels->map(static fn (object $row): array => Channels::badge($row) + ['waba_id' => $row->waba_id])->values()->all(),
            'anyChannel' => $channels->isNotEmpty() || $this->channels->rows()->where('channel.status', '<>', 'disconnected')->exists(),
            'staff' => $inbox->staff($viewer)->map(static fn (object $person): array => ['public_id' => $person->public_id, 'name' => $person->name])->all(),
            'stages' => $leads->statuses()->get()->map(static fn (object $stage): array => ['public_id' => $stage->public_id, 'name' => $stage->name])->all(),
            'templates' => $templates->sendable(array_values($channels->pluck('waba_id')->map(strval(...))->unique()->all())),
            // The WhatsApp icon of a client in the BOQ and Site Visit lists opens the chat of exactly that client.
            'client' => $lead === null ? null : ['lead' => $lead->public_id, 'name' => $lead->name, 'chat' => $chats->find($lead, $viewer)?->public_id],
            'limited' => $viewer->worker !== null,
        ]);
    }

    public function templates(Request $request, Templates $templates): View
    {
        $this->enter($request, Permission::ManageCompany);

        return $this->page($request, 'templates', ['templates' => $templates->all(), 'channels' => $this->usable()]);
    }

    public function createTemplate(Request $request): View
    {
        $this->enter($request, Permission::ManageCompany);

        return $this->page($request, 'template-create', ['channels' => $this->usable(), 'template' => null]);
    }

    public function editTemplate(Request $request, Templates $templates, string $template): View
    {
        $this->enter($request, Permission::ManageCompany);
        $found = $templates->present($templates->find($template));
        abort_unless($found['editable'], 404);

        return $this->page($request, 'template-create', ['channels' => $this->usable(), 'template' => $found]);
    }

    public function campaigns(Request $request, Campaigns $campaigns): View
    {
        $this->enter($request, Permission::ManageCompany);

        return $this->page($request, 'campaigns', ['campaigns' => $campaigns->all()]);
    }

    public function createCampaign(Request $request, Campaigns $campaigns, Templates $templates): View
    {
        $this->enter($request, Permission::ManageCompany);
        $from = $request->validate(['from' => ['nullable', 'ulid']])['from'] ?? null;
        $copy = null;
        if ($from !== null) {
            $row = $campaigns->find($from);
            $copy = ['public_id' => $row->public_id, 'name' => mb_substr($row->name, 0, 75).' copy', 'channel' => $row->channel_public_id,
                'template' => $templates->rows()->where('template.id', $row->template_id)->first()?->public_id,
                'values' => (array) json_decode($row->variables, true), 'file' => $row->header_name];
        }

        return $this->page($request, 'campaign-create', ['channels' => array_values(array_filter($this->usable(), static fn (array $channel): bool => $channel['status'] === 'connected')),
            'templates' => $templates->sendable(), 'copy' => $copy, 'limit' => (int) config('whatsapp.campaign_contacts')]);
    }

    public function campaign(Request $request, Campaigns $campaigns, string $campaign): View
    {
        $this->enter($request, Permission::ManageCompany);
        $filter = $request->validate([
            'status' => ['nullable', Rule::in(['queued', 'sent', 'delivered', 'read', 'replied', 'failed'])],
            'search' => ['nullable', 'string', 'max:80'], 'page' => ['nullable', 'integer', 'between:1,10000'], 'per_page' => PerPage::VALIDATION_RULE,
        ]);
        $row = $campaigns->find($campaign);

        return $this->page($request, 'campaign-show', [
            'campaign' => $campaigns->present($row), 'statuses' => $campaigns->statusCounts($row), 'filter' => $filter,
            'recipients' => $campaigns->report($row, $filter['status'] ?? null, trim((string) ($filter['search'] ?? '')), PerPage::resolve(25, $request))->withQueryString(),
        ]);
    }

    /** @return list<array<string, mixed>> numbers for templates and campaigns, so official ones only */
    private function usable(): array
    {
        return array_values($this->channels->official()->where('channel.status', '<>', 'disconnected')->orderByDesc('channel.is_default')->orderBy('channel.id')->get()
            ->map(static fn (object $row): array => Channels::badge($row) + ['is_default' => (bool) $row->is_default, 'waba_id' => $row->waba_id])->all());
    }

    /** @return list<array{public_id: string, name: string}> */
    private function people(LeadWork $work): array
    {
        $people = [];
        foreach ($work->members()->orderBy('user.name')->get() as $person) {
            $people[] = ['public_id' => (string) $person->public_id, 'name' => (string) $person->name];
        }

        return $people;
    }

    /** @param  array<string, mixed>  $data */
    private function page(Request $request, string $view, array $data = []): View
    {
        return view('whatsapp.'.$view, [
            'panel' => Panel::Workspace, 'account' => $request->user(), 'inPlan' => WhatsAppModule::inPlan($this->context->id()), ...$data,
        ]);
    }
}
