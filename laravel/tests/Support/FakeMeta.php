<?php

namespace Tests\Support;

use App\Domain\Integrations\IntegrationCredentialVault;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/** Meta's Graph API in memory: pages, Instant Forms, leads and every way it can refuse. Nothing leaves the machine. */
final class FakeMeta
{
    /** @var array<string, array{name: string, status: string, questions: array<string, string>, page: string}> */
    public array $forms = [];

    /** @var array<string, list<array<string, mixed>>> */
    public array $leads = [];

    /** @var array<string, int|null> a total that differs from the real number of leads; null leaves it out */
    public array $totals = [];

    /** @var array<string, array{int, array<string, mixed>}|'away'> what goes wrong, by a part of the path */
    public array $broken = [];

    /** What the connection says when $broken is 'away'. */
    public string $awayBecause = 'Connection timed out';

    /** @var array<string, string> the pages the token sees */
    public array $pages = ['500' => 'Studio page'];

    /** @var list<string> tokens Meta accepts; empty for any */
    public array $tokens = [];

    /** @var list<string> paths asked for, in order */
    public array $asked = [];

    /** @var list<array<string, mixed>> conversion events received */
    public array $events = [];

    public bool $subscribed = false;

    /** @var list<string> */
    public array $denied = [];

    public int $expiresAt = 0;

    private int $next = 100000000000000;

    public function __construct()
    {
        Http::preventStrayRequests();
        Http::fake(fn (Request $request) => $this->answer($request));
    }

    /** @param  array<string, string>  $questions */
    public function form(string $id, string $status = 'ACTIVE', string $page = '500', array $questions = ['full_name' => 'Full name', 'phone_number' => 'Phone number']): self
    {
        $this->forms[$id] = ['name' => 'Form '.$id, 'status' => $status, 'questions' => $questions, 'page' => $page];

        return $this;
    }

    /**
     * Somebody fills in the form now.
     *
     * @param  array<string, string|list<string>>  $answers
     * @param  array<string, mixed>  $more
     */
    public function lead(string $form, string $name, array $answers = [], array $more = []): string
    {
        $id = (string) ++$this->next;
        $answers += ['full_name' => $name, 'phone_number' => '+9198'.substr($id, -8)];
        $this->leads[$form][] = $more + ['id' => $id, 'form_id' => $form, 'created_time' => now()->toIso8601String(),
            'field_data' => collect($answers)->filter(fn ($value) => $value !== '')->map(fn ($value, $key) => ['name' => (string) $key, 'values' => (array) $value])->values()->all()];

        return $id;
    }

    /** What was asked since the last call. */
    public function askedNow(): array
    {
        [$asked, $this->asked] = [$this->asked, []];
        sort($asked);

        return $asked;
    }

    /**
     * A connected studio page, as it is saved after "Save & check".
     *
     * @param  array<string, mixed>  $row
     * @param  array<string, mixed>  $page
     */
    public function connect(int $tenantId, array $row = [], array $page = [], array $secrets = []): object
    {
        $forms = collect($this->forms)->where('page', '500')->map(fn ($form, $id) => ['id' => (string) $id, 'capture' => true] + $form)->all();
        $id = DB::table('integration_connections')->insertGetId($row + [
            'public_id' => (string) Str::ulid(), 'tenant_id' => $tenantId, 'provider' => 'meta_ads', 'name' => 'Meta Lead Ads', 'status' => 'connected',
            'settings' => json_encode(['page_id' => '500', 'pages' => ['500' => $page + ['id' => '500', 'name' => 'Studio page', 'enabled' => true, 'subscribed' => false, 'forms' => $forms]],
                'health' => ['token_ok' => true, 'token_owner' => 'CRM user', 'missing_permissions' => []]]),
            'credentials_encrypted' => app(IntegrationCredentialVault::class)->mergeAndEncrypt([], $secrets + ['access_token' => 'good-token', 'verify_token' => 'verify-me']),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return DB::table('integration_connections')->where('id', $id)->first();
    }

    public static function error(int $code, string $message = 'Refused by Meta'): array
    {
        return ['error' => ['code' => $code, 'message' => $message, 'type' => 'OAuthException']];
    }

    private function answer(Request $request): PromiseInterface
    {
        $path = Str::after((string) parse_url($request->url(), PHP_URL_PATH), '/v25.0/');
        $this->asked[] = $path;
        foreach ($this->broken as $part => $trouble) {
            if (str_contains('/'.$path.'/', '/'.$part.'/')) {
                if ($trouble === 'away') {
                    throw new ConnectionException($this->awayBecause);
                }

                return Http::response($trouble[1], $trouble[0]);
            }
        }
        $token = Str::after($request->header('Authorization')[0] ?? '', 'Bearer ');
        if ($this->tokens !== [] && ! in_array($token, $this->tokens, true)) {
            return Http::response(self::error(190, 'Session has expired'), 400);
        }

        return match (true) {
            $path === 'me' => Http::response(['id' => '7001', 'name' => 'CRM user']),
            $path === 'me/permissions' => Http::response(['data' => collect(['leads_retrieval', 'pages_show_list', 'pages_read_engagement', 'pages_manage_metadata', 'ads_read'])
                ->map(fn ($name) => ['permission' => $name, 'status' => in_array($name, $this->denied, true) ? 'declined' : 'granted'])->all()]),
            $path === 'debug_token' => Http::response(['data' => ['app_id' => '9001', 'application' => 'Studio CRM', 'expires_at' => $this->expiresAt]]),
            $path === 'me/accounts' => Http::response(['data' => collect($this->pages)
                ->map(fn ($name, $id) => ['id' => (string) $id, 'name' => $name, 'access_token' => $token, 'is_webhooks_subscribed' => $this->subscribed])->values()->all()]),
            $path === 'me/adaccounts' => Http::response(['data' => [['id' => 'act_77', 'name' => 'Studio ads', 'account_status' => 1]]]),
            str_ends_with($path, '/subscribed_apps') => Http::response(['success' => true]),
            str_ends_with($path, '/leadgen_forms') && isset($this->pages[Str::before($path, '/')]) => Http::response(['data' => $this->formList(Str::before($path, '/'), (string) $request['fields'])]),
            str_ends_with($path, '/leads') => $this->leadList(Str::before($path, '/'), $request),
            str_ends_with($path, '/events') => $this->event($request),
            isset($this->pages[$path]) => Http::response(['id' => $path, 'name' => $this->pages[$path], 'access_token' => $token]),
            default => $this->single($path),
        };
    }

    private function formList(string $page, string $fields): array
    {
        return collect($this->forms)->where('page', $page)->map(function (array $form, int|string $id) use ($fields): array {
            $total = array_key_exists((string) $id, $this->totals) ? $this->totals[(string) $id] : count($this->leads[$id] ?? []);

            return ['id' => (string) $id, 'name' => $form['name'], 'status' => $form['status']]
                + ($total === null ? [] : ['leads_count' => $total])
                + (str_contains($fields, 'questions') ? ['questions' => collect($form['questions'])->map(fn ($label, $key) => ['key' => $key, 'label' => $label])->values()->all()] : []);
        })->values()->all();
    }

    private function leadList(string $form, Request $request): PromiseInterface
    {
        $since = json_decode((string) $request['filtering'], true)[0]['value'];
        $found = collect($this->leads[$form] ?? [])->filter(fn (array $lead) => strtotime($lead['created_time']) > $since)->reverse()->values();
        $from = (int) ($request['after'] ?? 0);
        $limit = (int) $request['limit'];
        $more = $found->count() > $from + $limit;

        return Http::response(['data' => $found->slice($from, $limit)->values()->all()]
            + ($more ? ['paging' => ['cursors' => ['after' => (string) ($from + $limit)], 'next' => 'https://graph.facebook.com/next']] : []));
    }

    private function single(string $id): PromiseInterface
    {
        $lead = collect($this->leads)->flatten(1)->firstWhere('id', $id);

        return $lead ? Http::response($lead) : Http::response(self::error(100, 'Unsupported get request'), 400);
    }

    private function event(Request $request): PromiseInterface
    {
        $this->events[] = $request->data();

        return Http::response(['events_received' => 1, 'fbtrace_id' => 'TRACE']);
    }
}
