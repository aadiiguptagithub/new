<?php

namespace Tests\Support;

use App\Domain\Boq\BoqCalculations;
use App\Domain\Boq\BoqCatalogueService;
use App\Domain\Boq\BoqDesk;
use App\Domain\Boq\BoqQuotations;
use App\Domain\Boq\BoqTemplateService;
use App\Domain\Boq\BoqWorkspace;
use App\Domain\Boq\Jobs\PrepareQuotation;
use App\Domain\Boq\Jobs\SendDirectQuotationEmail;
use App\Domain\Boq\QuotationPdf;
use App\Domain\Crm\BoqRequests;
use App\Domain\Crm\LeadDirectory;
use App\Domain\Crm\LeadWork;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use App\Support\DisplayTime;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

/**
 * A studio with one member of every role, and the steps of the BOQ desk as one-line calls:
 * a lead handed over for a BOQ, its maker, a priced working BOQ, and a quotation in any state.
 *
 * Members: owner, mona (Manager), bela (BOQ Lead), esha + ekta (Estimators, the BOQ Makers), sara + sohan (Sales),
 * vera (Viewer), vik (Site Visitor), lila (Site Visitor Lead).
 */
final class BoqDeskFixture
{
    public const APP = 'http://app.atelier.test';

    public const GPS = ['gps_lat' => 25.4359, 'gps_lng' => 81.8464];

    /** What Vik writes on a visit and Lila on its review, so a test can look for each on a page. */
    public const VISIT_REMARK = 'Seepage on the north wall';

    public const VISIT_SUMMARY = 'Client wants a parallel kitchen';

    public const VISIT_ROOM = 'Modular Kitchen';

    public const REVIEW_REMARK = 'Checked the photos and the sizes';

    /** Every state visitAt() takes a visit to, in the order a visit lives them. */
    public const VISIT_STATES = ['scheduled', 'cancelled', 'started', 'submitted', 'needs_follow_up', 'approved'];

    /** @return array<string, mixed> */
    public static function studio(TestCase $test): array
    {
        $fixture = (fn () => $this->entitlementFixture())->call($test);
        $tenant = (int) $fixture['tenant']->id;
        DB::table('plan_versions')->where('id', $fixture['plan']->latest_version_id)->update(['site_visit' => true, 'storage_limit_bytes' => 10485760]);
        $ownerMember = DB::table('memberships')->where('tenant_id', $tenant)->where('user_id', $fixture['user']->id)->first(['id', 'public_id']);
        $test->withCredentials();
        $test->withoutMiddleware(ThrottleRequests::class);
        $studio = [
            'tenant' => $tenant, 'fixture' => $fixture,
            'owner' => (object) ['id' => $ownerMember->id, 'public_id' => $ownerMember->public_id, 'user' => $fixture['user'], 'role' => 'owner'],
        ];
        foreach ([
            'mona' => ['manager', 'Mona Manager'], 'bela' => ['boq_lead', 'Bela BoqLead'], 'esha' => ['estimator', 'Esha Estimator'],
            'ekta' => ['estimator', 'Ekta Estimator'], 'sara' => ['sales', 'Sara Sales'], 'sohan' => ['sales', 'Sohan Sales'],
            'vera' => ['viewer', 'Vera Viewer'], 'vik' => ['site_visitor', 'Vik Visitor'], 'lila' => ['site_visitor_lead', 'Lila Lead'],
        ] as $key => [$role, $name]) {
            $studio[$key] = self::member($tenant, $role, $name);
        }

        return $studio;
    }

    /** A member with a built-in role, or with a custom role when $permissions is given. */
    public static function member(int $tenant, string $role, string $name, ?array $permissions = null): object
    {
        $user = User::factory()->create(['name' => $name, 'password' => 'acceptance-test-passphrase']);
        $customRole = $permissions === null ? null : DB::table('workspace_roles')->insertGetId([
            'public_id' => (string) Str::ulid(), 'tenant_id' => $tenant, 'slug' => 'custom-'.Str::lower(Str::random(8)), 'name' => $name.' role',
            'permissions' => json_encode($permissions), 'is_system' => false, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $publicId = (string) Str::ulid();
        $id = DB::table('memberships')->insertGetId([
            'public_id' => $publicId, 'tenant_id' => $tenant, 'user_id' => $user->id, 'role' => $role, 'custom_role_id' => $customRole,
            'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);

        return (object) ['id' => $id, 'public_id' => $publicId, 'user' => $user, 'role' => $role];
    }

    public static function as(TestCase $test, array $studio, string $who): void
    {
        (fn () => $this->signIntoPanel($studio[$who]->user))->call($test);
    }

    /**
     * Runs domain code as the studio, outside any signed-in member's request, so nothing of the last
     * page request (its member, its limits) leaks into the setup.
     */
    public static function inStudio(array $studio, callable $work): mixed
    {
        app()->instance('request', Request::create(self::APP));
        app(TenantContext::class)->set($studio['tenant']);
        try {
            return $work();
        } finally {
            app(TenantContext::class)->clear();
        }
    }

    /**
     * A lead handled by Sara unless another handler is named ('nobody' leaves it without one).
     * $handOver: 'request' sends a BOQ request (client confirmed by call), 'switch' lists it directly, 'none' leaves it with Sales.
     */
    public static function lead(array $studio, string $name, string $handler = 'sara', string $handOver = 'request'): object
    {
        $lead = self::inStudio($studio, function () use ($studio, $name, $handler, $handOver): object {
            $lead = app(LeadDirectory::class)->record(
                ['name' => $name, 'source' => 'manual', 'phone' => '+9198'.random_int(10000000, 99999999), 'email' => Str::slug($name).'@client.test']
                    + ($handler === 'nobody' ? [] : ['assignee_id' => $studio[$handler]->id]),
                'manual:'.Str::uuid(), $studio['owner']->user->id,
            );
            if ($handler === 'nobody') {
                DB::table('leads')->where('id', $lead->id)->update(['assignee_id' => null]);
            }
            if ($handOver === 'request') {
                app(BoqRequests::class)->send($lead->public_id, $studio[$handler === 'nobody' ? 'owner' : $handler]->user->id,
                    ['confirmed_via' => 'call', 'remark' => 'Client said yes on the call'], 'lead_page');
            } elseif ($handOver === 'switch') {
                DB::table('leads')->where('id', $lead->id)->update(['boq_transferred_at' => now()]);
            }

            return $lead;
        });
        $lead->url_reference = DB::table('leads')->where('id', $lead->id)->value('url_reference');
        $lead->url = self::APP.'/leads/'.$lead->url_reference;
        $lead->boqUrl = self::APP.'/boqs/leads/'.$lead->url_reference;

        return $lead;
    }

    /**
     * Gives a lead's BOQ to an account straight in the table, for tests that build their own studio:
     * a BOQ Maker opens only the leads given to them.
     */
    public static function hand(int $tenantId, int $leadId, int $userId): void
    {
        $makerId = (int) DB::table('memberships')->where('tenant_id', $tenantId)->where('user_id', $userId)->value('id');
        DB::table('lead_boq_assignments')->updateOrInsert(
            ['tenant_id' => $tenantId, 'lead_id' => $leadId],
            ['maker_id' => $makerId, 'assigned_at' => now(), 'created_at' => now(), 'updated_at' => now()],
        );
    }

    /** Gives the lead's BOQ to a member (null takes it back), as the named desk member. */
    public static function give(array $studio, object $lead, ?string $maker, string $by = 'bela'): void
    {
        self::inStudio($studio, fn () => app(BoqDesk::class)->assign($lead->public_id, $maker === null ? null : $studio[$maker]->public_id, $studio[$by]->user->id));
    }

    /**
     * A working BOQ for the lead with one priced line: 10 sqft at the given material rate.
     *
     * @return array{scope: string, revision: int, line: string, room: string}
     */
    public static function boq(array $studio, object $lead, string $by = 'owner', string $rate = '100'): array
    {
        return self::inStudio($studio, function () use ($studio, $lead, $by, $rate): array {
            $actor = $studio[$by]->user;
            $catalogue = app(BoqCatalogueService::class);
            $suffix = Str::lower(Str::random(6));
            $category = $catalogue->createCategory(['name' => 'Interior work '.$suffix]);
            $unit = $catalogue->createUnit(['code' => 'sf'.$suffix, 'name' => 'Square feet '.$suffix, 'measurement_type' => 'area']);
            $item = $catalogue->createItem($actor, ['name' => 'Wardrobe '.$suffix, 'code' => 'W'.Str::upper($suffix), 'category' => $category->public_id,
                'unit' => $unit->public_id, 'material_rate' => $rate, 'labour_rate' => '0']);
            $service = app(BoqTemplateService::class);
            $scope = $service->mutate('create', ['name' => $lead->name.' BOQ', 'kind' => 'scope', 'type' => 'project', 'lead' => $lead->public_id, 'request_key' => (string) Str::uuid()]);
            $room = $service->mutate('group', ['name' => 'Living room', 'type' => 'room', 'revision' => 1, 'request_key' => (string) Str::uuid()], $scope['document']);
            $line = $service->mutate('line', ['group' => $room['group'], 'catalogue_version' => $item->currentVersion->public_id, 'quantity' => '10', 'revision' => 2, 'request_key' => (string) Str::uuid()], $scope['document']);
            app(BoqCalculations::class)->save($actor, $scope['document'], $line['line'], ['request_key' => (string) Str::uuid(), 'revision' => 3,
                'method' => 'manual', 'rows' => [['Q' => '10']], 'waste_percent' => '0', 'markup_percent' => '0', 'discount_percent' => '0', 'tax_percent' => '18']);

            return ['scope' => $scope['document'], 'revision' => 4, 'line' => $line['line'], 'room' => $room['group']];
        });
    }

    /** Changes the working BOQ (one more room), so every quotation made before is older than the BOQ. */
    public static function editBoq(array $studio, array $boq): int
    {
        return self::inStudio($studio, function () use ($boq): int {
            $revision = (int) DB::table('boq_templates')->where('public_id', $boq['scope'])->value('revision');
            app(BoqTemplateService::class)->mutate('group', ['name' => 'Room '.Str::random(4), 'type' => 'room', 'revision' => $revision, 'request_key' => (string) Str::uuid()], $boq['scope']);

            return (int) DB::table('boq_templates')->where('public_id', $boq['scope'])->value('revision');
        });
    }

    /** Saves the working BOQ as a version and prepares its quotation draft, as the named member. */
    public static function quote(array $studio, array $boq, string $by = 'owner'): object
    {
        $public = self::inStudio($studio, function () use ($studio, $boq, $by): string {
            $revision = (int) DB::table('boq_templates')->where('public_id', $boq['scope'])->value('revision');

            return app(BoqWorkspace::class)->mutate($studio[$by]->user, $boq['scope'], 'prepare-quotation', ['revision' => $revision, 'request_key' => (string) Str::uuid()])['quotation'];
        });

        return self::quoteRow($public);
    }

    /** Puts a quotation in a later state without walking every step: reviewed, sent, final or rejected. */
    public static function setQuote(array $studio, object $quote, string $state): object
    {
        $now = now();
        $reviewed = ['review_state' => 'approved', 'review_requested_by' => $studio['esha']->user->id, 'review_requested_at' => $now,
            'reviewed_by' => $studio['bela']->user->id, 'reviewed_at' => $now];
        $sent = $reviewed + ['status' => 'sent', 'sent_at' => $now];
        $changes = match ($state) {
            'pending' => ['review_state' => 'pending', 'review_requested_by' => $studio['esha']->user->id, 'review_requested_at' => $now],
            'returned' => ['review_state' => 'returned', 'review_requested_by' => $studio['esha']->user->id, 'review_requested_at' => $now,
                'reviewed_by' => $studio['bela']->user->id, 'reviewed_at' => $now, 'review_remark' => 'Wardrobe rate is too low'],
            'approved' => $reviewed,
            'sent' => $sent,
            'accepted' => ['status' => 'accepted', 'is_final' => true, 'finalized_at' => $now, 'decided_by' => $studio['sara']->user->id] + $sent,
            'rejected' => ['status' => 'rejected', 'rejection_reason' => 'Too costly', 'decided_by' => $studio['sara']->user->id] + $sent,
            'superseded' => ['status' => 'superseded'] + $sent,
        };
        DB::table('boq_quotations')->where('id', $quote->id)->update($changes + ['revision' => DB::raw('revision + 1'), 'updated_at' => $now]);

        return self::quoteRow($quote->public_id);
    }

    /** Changes what the studio's plan allows, e.g. ['boq_pdf_only' => true] or ['personal_whatsapp' => true]. */
    public static function plan(array $studio, array $features): void
    {
        DB::table('plan_versions')->where('id', $studio['fixture']['plan']->latest_version_id)->update($features);
    }

    /**
     * No mail job runs and no real PDF is rendered: the sending rules are what is under test.
     * $pdf: 'works' writes a small stand-in file, 'missing' is a server that cannot make PDFs, 'fails' breaks while writing.
     */
    public static function fakeSending(string $pdf = 'works'): void
    {
        Bus::fake([PrepareQuotation::class, SendDirectQuotationEmail::class]);
        app()->instance(QuotationPdf::class, new class($pdf) extends QuotationPdf
        {
            /** @var list<string> */
            private array $written = [];

            public function __construct(private string $mode) {}

            public function hasRenderer(): bool
            {
                return $this->mode !== 'missing';
            }

            public function render(object $delivery, array $snapshot): string
            {
                if ($this->mode !== 'works') {
                    throw new RuntimeException('PDF generation failed.');
                }
                File::ensureDirectoryExists(dirname($this->path($delivery)));
                File::put($this->path($delivery), '%PDF-1.4 stand-in for quotation '.$snapshot['number']);
                $this->written[] = $this->path($delivery);

                return hash_file('sha256', $this->path($delivery));
            }

            public function __destruct()
            {
                foreach ($this->written as $file) {
                    @unlink($file);
                }
            }
        });
    }

    /**
     * A lead on the desk given to Esha, her priced BOQ and its quotation in the named state
     * (null is a fresh draft nobody has reviewed).
     *
     * @return array{0: array<string, mixed>, 1: object, 2: array<string, mixed>, 3: object}
     */
    public static function quoted(TestCase $test, ?string $state = null, string $leadName = 'Alpha Client'): array
    {
        $studio = self::studio($test);
        self::plan($studio, ['boq_pdf_only' => false, 'personal_whatsapp' => true, 'storage_limit_bytes' => 1_073_741_824]);
        $lead = self::lead($studio, $leadName);
        self::give($studio, $lead, 'esha');
        $boq = self::boq($studio, $lead, 'esha');
        $quote = self::quote($studio, $boq, 'esha');

        return [$studio, $lead, $boq, $state === null ? $quote : self::setQuote($studio, $quote, $state)];
    }

    /** Sends a draft to the client the way the page button does, so an earlier version is replaced by it. */
    public static function send(array $studio, object $quote, string $by = 'bela'): object
    {
        self::inStudio($studio, fn () => app(BoqQuotations::class)->markSent($studio[$by]->user, $quote->public_id, ['request_key' => (string) Str::uuid(), 'channel' => 'manual']));

        return self::quoteRow($quote->public_id);
    }

    /** Rewrites what the saved quotation says (its snapshot stays verifiable), e.g. a validity date or a total. */
    public static function rewrite(object $quote, callable $change): object
    {
        $snapshot = $change(json_decode(DB::table('boq_quotations')->where('id', $quote->id)->value('snapshot'), true, flags: JSON_THROW_ON_ERROR));
        DB::table('boq_quotations')->where('id', $quote->id)->update([
            'snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR), 'snapshot_hash' => app(BoqQuotations::class)->fingerprint($snapshot),
        ]);

        return self::quoteRow($quote->public_id);
    }

    /** The quotation's validity date passed yesterday. */
    public static function expire(object $quote): object
    {
        return self::rewrite($quote, fn (array $snapshot): array => ['quote_valid_until' => DisplayTime::now()->subDay()->toDateString()] + $snapshot);
    }

    /** The quotation totals ₹0, as one prepared before rates were filled in. */
    public static function zero(object $quote): object
    {
        return self::rewrite($quote, function (array $snapshot): array {
            $snapshot['totals']['grand_total_minor'] = 0;

            return $snapshot;
        });
    }

    /** Books a site visit of the lead for Vik, the way the Owner does from the lead's Site visits card. */
    public static function visit(array $studio, object $lead, array $fields = []): object
    {
        $visit = self::inStudio($studio, fn () => app(LeadWork::class)->schedule($lead->public_id, $fields + [
            'kind' => 'site_visit', 'starts_at' => now()->addDay()->toDateTimeString(), 'assignee' => $studio['vik']->public_id,
            'location' => 'Flat 4B, Civil Lines', 'notes' => 'Measure the kitchen', 'request_key' => (string) Str::uuid(),
        ], $studio['owner']->user->id));
        $visit->url = self::APP.'/site-visits/'.$lead->public_id.'/'.$visit->public_id;

        return $visit;
    }

    /**
     * A visit of the lead taken to $state (one of VISIT_STATES) through the visit's own buttons: Vik visits and
     * writes a remark and a measurement, then Lila reviews with a remark. $answer is what the client said about the BOQ.
     */
    public static function visitAt(TestCase $test, array $studio, object $lead, string $state, array $answer = ['boq_answer' => 'yes']): object
    {
        $visit = self::visit($studio, $lead);
        if ($state === 'scheduled') {
            return $visit;
        }
        if ($state === 'cancelled') {
            self::inStudio($studio, fn () => app(LeadWork::class)->finish($lead->public_id, $visit->public_id, 'cancelled', $studio['owner']->user->id));

            return $visit;
        }
        self::as($test, $studio, 'vik');
        $test->postJson($visit->url.'/workflow/confirm', ['confirm_status' => 'confirmed', 'confirm_method' => 'call'])->assertOk();
        $test->postJson($visit->url.'/workflow/start', self::GPS)->assertOk();
        $test->postJson($visit->url.'/notes/remark', ['body' => self::VISIT_REMARK, 'request_key' => (string) Str::uuid()])->assertOk();
        $test->postJson($visit->url.'/measurements', ['room_title' => self::VISIT_ROOM, 'request_key' => (string) Str::uuid(),
            'items' => [['label' => 'Counter wall', 'formula' => 'area_lh', 'unit' => 'ft', 'length' => 12, 'height' => 10, 'qty' => 1]]])->assertSuccessful();
        if ($state === 'started') {
            return $visit;
        }
        $test->postJson($visit->url.'/workflow/reach', self::GPS)->assertOk();
        $test->postJson($visit->url.'/workflow/submit', self::GPS + ['remarks' => self::VISIT_SUMMARY] + $answer)->assertOk();
        if ($state === 'submitted') {
            return $visit;
        }
        self::as($test, $studio, 'lila');
        $test->postJson($visit->url.'/workflow/review', ['decision' => $state, 'remarks' => self::REVIEW_REMARK])->assertOk();

        return $visit;
    }

    /** Records "No visit required" on the lead, as the named member. */
    public static function noVisit(array $studio, object $lead, string $by = 'sara'): void
    {
        self::inStudio($studio, fn () => app(LeadWork::class)->skipSiteVisit($lead->public_id, $studio[$by]->user->id));
    }

    /**
     * Turns the lead's final quotation into a client and project, as the named member, through the page's own form.
     * Returns the project row.
     */
    public static function convert(TestCase $test, array $studio, object $lead, object $quote, string $by = 'mona', string $project = 'Confirmed project'): object
    {
        self::as($test, $studio, $by);
        $final = self::quoteRow($quote->public_id);
        $test->postJson(self::APP.'/quotations/'.$final->public_id.'/convert-to-project', [
            'request_key' => (string) Str::uuid(), 'revision' => (int) $final->revision,
            'lead_revision' => (int) DB::table('leads')->where('id', $lead->id)->value('revision'), 'project_name' => $project,
        ])->assertCreated();

        return DB::table('projects')->where('tenant_id', $studio['tenant'])->where('lead_id', $lead->id)->firstOrFail();
    }

    /** Every story story() can tell, in the order a lead usually lives them. */
    public const STORIES = ['V1 with the client', 'V1 final', 'V1 refused', 'V1 final, BOQ changed afterwards', 'V2 waiting for review',
        'V2 sent back', 'V2 approved, not sent', 'V2 with the client', 'V2 refused', 'V2 final', 'V2 refused, V1 open again',
        'V2 refused, V1 taken after all', 'V1 refused, V2 being reviewed'];

    /**
     * One lead whose quotations went through $story (one of STORIES), with Sales recording the client's answers
     * on the lead's own quotation page. Returns the studio, the lead and the quotation that speaks for the lead today.
     *
     * @return array{0: array<string, mixed>, 1: object, 2: object}
     */
    public static function story(TestCase $test, string $story): array
    {
        [$studio, $lead, $boq, $v1] = self::quoted($test, 'sent');
        $next = function () use ($studio, $boq): object {
            self::editBoq($studio, $boq);

            return self::quote($studio, $boq, 'esha');
        };
        $answer = function (object $quote, string $operation) use ($test, $studio, $lead): object {
            self::as($test, $studio, 'sara');
            $test->postJson(self::leadQuoteUrl($lead, $quote).'/'.$operation, ['request_key' => (string) Str::uuid(),
                'revision' => (int) self::quoteRow($quote->public_id)->revision] + ($operation === 'reject' ? ['reason' => 'Budget is too high'] : []))->assertOk();

            return self::quoteRow($quote->public_id);
        };
        $current = match ($story) {
            'V1 with the client' => $v1,
            'V1 final' => $answer($v1, 'accept'),
            'V1 refused' => $answer($v1, 'reject'),
            'V1 final, BOQ changed afterwards' => [$answer($v1, 'accept'), $next()][0],
            'V2 waiting for review' => self::setQuote($studio, $next(), 'pending'),
            'V2 sent back' => self::setQuote($studio, $next(), 'returned'),
            'V2 approved, not sent' => self::setQuote($studio, $next(), 'approved'),
            'V2 with the client' => self::send($studio, $next()),
            'V2 refused' => $answer(self::send($studio, $next()), 'reject'),
            'V2 final' => $answer(self::send($studio, $next()), 'accept'),
            'V2 refused, V1 open again' => [$answer(self::send($studio, $next()), 'reject'), $answer($v1, 'reopen')][1],
            'V2 refused, V1 taken after all' => [$answer(self::send($studio, $next()), 'reject'), $answer($v1, 'reopen'), $answer($v1, 'accept')][2],
            'V1 refused, V2 being reviewed' => [$answer($v1, 'reject'), self::setQuote($studio, $next(), 'pending')][1],
        };

        return [$studio, $lead, $current];
    }

    /** The page of a quotation as whoever handles the lead opens it. */
    public static function leadQuoteUrl(object $lead, object $quote): string
    {
        return self::APP.'/leads/'.$lead->url_reference.'/quotations/'.$quote->public_id;
    }

    /** @return list<string> the kinds of everything recorded on the quotation, oldest first */
    public static function events(object $quote): array
    {
        return DB::table('boq_quotation_events')->where('quotation_id', $quote->id)->orderBy('id')->pluck('kind')->all();
    }

    public static function quoteRow(string $public): object
    {
        $row = DB::table('boq_quotations')->where('public_id', $public)->firstOrFail();
        $row->url = self::APP.'/quotations/'.$public;

        return $row;
    }
}
