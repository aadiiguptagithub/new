<?php

// What SaaS Admin, the owner and the team see of the rule for data above the Free limit: the settings page with its
// list, the pop-up once a day, the notice on every page, and the owner's download of everything.

use App\Domain\Crm\LeadDirectory;
use App\Domain\Identity\Models\PlatformUser;
use App\Domain\Retention\FreeLimitCountdown;
use App\Domain\Retention\FreeLimitRules;
use App\Domain\Retention\StudioFiles;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\BoqDeskFixture as Desk;
use Tests\Support\OverLimitStudio;

uses(DatabaseTransactions::class, OverLimitStudio::class);

const LIMIT_ADMIN = 'http://admin.atelier.test';
const LIMIT_PAGE = LIMIT_ADMIN.'/settings/over-limit';
const LIMIT_POPUP = Desk::APP.'/billing/over-limit';
const LIMIT_DATA = Desk::APP.'/billing/data';

beforeEach(function () {
    $this->overLimitStudio();
    $this->travelTo(now()->startOfSecond());
    $this->ownStorage();
});

afterEach(function () {
    app(TenantContext::class)->clear();
    File::deleteDirectory($this->root);
});

function limitForm(array $more = []): array
{
    return $more + ['request_key' => (string) Str::uuid(), 'revision' => (int) DB::table('platform_settings')->where('section', FreeLimitRules::SECTION)->value('revision'),
        'limit_mode' => 'delete', 'limit_days' => '14', 'limit_understood' => '1', 'admin_password' => 'acceptance-test-passphrase'];
}

/** The studio has three BOQs, its plan is over and the first hourly check has found it. */
function limitRunning(object $test, string $mode = FreeLimitRules::DELETE): void
{
    (function () use ($mode): void {
        $this->plainBoqs(3);
        $this->planState($this->tenant, 'over long ago');
        $this->overLimitRule($mode);
        $this->followOverLimit();
    })->call($test);
}

/** The files inside the ZIP the owner just got, name => content. */
function limitZip(object $answer): array
{
    $copy = tempnam(sys_get_temp_dir(), 'limit-zip-');
    file_put_contents($copy, $answer->streamedContent());
    $zip = new ZipArchive;
    expect($zip->open($copy))->toBeTrue();
    $files = [];
    for ($i = 0; $i < $zip->count(); $i++) {
        $files[$zip->getNameIndex($i)] = $zip->getFromIndex($i);
    }
    $zip->close();
    unlink($copy);

    return $files;
}

/** @return list<array<string, string>> */
function limitSheet(string $csv): array
{
    $file = fopen('php://memory', 'w+b');
    fwrite($file, substr($csv, 3));
    rewind($file);
    $heading = fgetcsv($file, escape: '');
    $rows = [];
    while (($line = fgetcsv($file, escape: '')) !== false) {
        $rows[] = array_combine($heading, $line);
    }

    return $rows;
}

describe('the settings page', function () {
    it('shows who would lose what before the rule is switched on', function () {
        $this->plainBoqs(3);
        $this->planState($this->tenant, 'over long ago');
        $this->signIntoPanel($this->admin);
        $this->get(LIMIT_PAGE)->assertOk()->assertSee('Data without a plan')->assertSee('Entitlement fixture')->assertSee('3 BOQs (Free allows 2)')->assertSee('The oldest BOQ with its quotations')
            ->assertSee('Not told')->assertSee('No date')->assertDontSee('14 more days')->assertSee('Leave alone')->assertSee('limit_understood', false);
        expect($this->overLimitNotice())->toBeNull();
        $this->get(LIMIT_ADMIN.'/settings/general')->assertOk()->assertSee(LIMIT_PAGE, false);
        $this->get(LIMIT_ADMIN.'/settings/cron')->assertOk()->assertSee('Data above the Free limit');
    });

    it('is saved with a password, a tick and sensible days', function (array $input, ?string $field) {
        $this->signIntoPanel($this->admin);
        $answer = $this->patchJson(LIMIT_PAGE, limitForm($input));
        if ($field === null) {
            $answer->assertRedirect(LIMIT_PAGE);
            expect(app(FreeLimitRules::class)->mode())->toBe($input['limit_mode'] ?? 'delete')->and(app(FreeLimitRules::class)->days())->toBe((int) ($input['limit_days'] ?? 14));
        } else {
            $answer->assertUnprocessable()->assertJsonValidationErrors($field);
            expect(app(FreeLimitRules::class)->mode())->toBe('off');
        }
    })->with([
        'delete, ticked' => [[], null],
        'delete, not ticked' => [['limit_understood' => ''], 'limit_understood'],
        'remind needs no tick' => [['limit_mode' => 'remind', 'limit_understood' => ''], null],
        'off needs no tick' => [['limit_mode' => 'off', 'limit_understood' => ''], null],
        '7 days' => [['limit_days' => '7'], null], '90 days' => [['limit_days' => '90'], null],
        '6 days' => [['limit_days' => '6'], 'limit_days'], '91 days' => [['limit_days' => '91'], 'limit_days'], 'no days' => [['limit_days' => ''], 'limit_days'], 'half a day' => [['limit_days' => '7.5'], 'limit_days'],
        'an unknown rule' => [['limit_mode' => 'wipe'], 'limit_mode'], 'a wrong password' => [['admin_password' => 'not-the-password'], 'admin_password'],
    ]);

    it('asks for the tick only when deleting is switched on, and counts from the start then', function () {
        $this->signIntoPanel($this->admin);
        limitRunning($this, FreeLimitRules::REMIND);
        $this->travel(5)->days();
        $this->signIntoPanel($this->admin);
        $this->patchJson(LIMIT_PAGE, limitForm())->assertRedirect();
        expect($this->overLimitNotice()->started_at)->toBeNull();
        $this->followOverLimit();
        $date = now()->addDays(14)->toDateTimeString();
        expect($this->overLimitNotice()->delete_after)->toBe($date);
        $this->get(LIMIT_PAGE)->assertOk()->assertDontSee('limit_understood', false)->assertSee('Remind and delete')->assertSee($this->shownDate($date))->assertSee('Not seen yet')->assertSee('14 more days');
        // More days only: nobody starts again.
        $this->patchJson(LIMIT_PAGE, limitForm(['limit_days' => '30', 'limit_understood' => '']))->assertRedirect();
        expect($this->overLimitNotice()->delete_after)->toBe($date);
    });

    it('is for the platform owner only', function (string $role) {
        limitRunning($this);
        $this->signIntoPanel(PlatformUser::factory()->create(['role' => $role, 'password' => 'acceptance-test-passphrase']));
        $company = $this->studio['fixture']['tenant']->public_id;
        $this->get(LIMIT_PAGE)->assertForbidden();
        $this->patchJson(LIMIT_PAGE, limitForm(['limit_mode' => 'off']))->assertForbidden();
        foreach (['exempt' => ['exempt' => 1], 'extend' => ['days' => 14]] as $what => $input) {
            $this->postJson(LIMIT_PAGE.'/'.$company.'/'.$what, $input + ['request_key' => (string) Str::uuid()])->assertForbidden();
        }
        expect(app(FreeLimitRules::class)->mode())->toBe('delete')->and((bool) $this->overLimitNotice()->exempt)->toBeFalse();
    })->with(['finance', 'support', 'sales', 'operations']);

    it('leaves a company alone, counts it again and gives it more days', function () {
        limitRunning($this);
        $this->signIntoPanel($this->admin);
        $url = LIMIT_PAGE.'/'.$this->studio['fixture']['tenant']->public_id;
        $date = $this->overLimitNotice()->delete_after;
        $extend = ['request_key' => (string) Str::uuid(), 'days' => 14];
        // A second click of the same button changes nothing more.
        foreach ([1, 2] as $click) {
            $this->post($url.'/extend', $extend)->assertRedirect(LIMIT_PAGE);
            $this->get(LIMIT_PAGE)->assertSee('Entitlement fixture has 14 more days now.');
        }
        expect($this->overLimitNotice()->delete_after)->toBe(now()->parse($date)->addDays(14)->toDateTimeString());

        $this->post($url.'/exempt', ['request_key' => (string) Str::uuid(), 'exempt' => 1])->assertRedirect(LIMIT_PAGE);
        $this->get(LIMIT_PAGE)->assertOk()->assertSee('Nothing of Entitlement fixture will be deleted.')->assertSee('Left alone')->assertSee('Count again')->assertDontSee('14 more days');
        $this->postJson($url.'/extend', ['request_key' => (string) Str::uuid(), 'days' => 14])->assertConflict();

        $this->post($url.'/exempt', ['request_key' => (string) Str::uuid(), 'exempt' => 0])->assertRedirect(LIMIT_PAGE);
        $this->get(LIMIT_PAGE)->assertOk()->assertSee('Starts soon')->assertSee('Leave alone');
        expect(DB::table('platform_audit_events')->where('tenant_id', $this->tenant)->where('action', 'like', 'company.over-limit%')->orderBy('id')->pluck('action')->all())
            ->toBe(['company.over-limit.extended', 'company.over-limit.kept', 'company.over-limit.counted']);
        $this->get(LIMIT_ADMIN.'/audit')->assertOk()->assertSee('Company left out of data deletion')->assertSee('More days before data deletion');
    });

    it('refuses senseless days and unknown companies', function (string $what, array $input, int $status) {
        limitRunning($this);
        $this->signIntoPanel($this->admin);
        $this->postJson(LIMIT_PAGE.'/'.($status === 404 ? (string) Str::ulid() : $this->studio['fixture']['tenant']->public_id).'/'.$what, $input + ['request_key' => (string) Str::uuid()])->assertStatus($status);
    })->with([['extend', ['days' => 0], 422], ['extend', ['days' => 91], 422], ['extend', ['days' => 'two'], 422], ['extend', [], 422], ['exempt', [], 422], ['exempt', ['exempt' => 'maybe'], 422], ['exempt', ['exempt' => 1], 404], ['extend', ['days' => 5], 404]]);

    it('cannot be switched on before the database update, and says so', function () {
        $this->signIntoPanel($this->admin);
        Schema::partialMock()->shouldReceive('hasTable')->with(FreeLimitRules::TABLE)->andReturnFalse();
        $this->get(LIMIT_PAGE)->assertOk()->assertSee(FreeLimitRules::NOT_READY);
        foreach (['delete', 'remind'] as $mode) {
            $this->patchJson(LIMIT_PAGE, limitForm(['limit_mode' => $mode]))->assertUnprocessable()->assertJsonValidationErrors(['limit_mode' => FreeLimitRules::NOT_READY]);
        }
        $this->patchJson(LIMIT_PAGE, limitForm(['limit_mode' => 'off']))->assertRedirect();
        $this->postJson(LIMIT_PAGE.'/'.$this->studio['fixture']['tenant']->public_id.'/exempt', ['request_key' => (string) Str::uuid(), 'exempt' => 1])->assertUnprocessable();
    });

    it('lists many companies in pages, the next to lose data first', function () {
        $this->overLimitRule(FreeLimitRules::DELETE);
        $names = [];
        foreach (range(1, 12) as $number) {
            $studio = $this->entitlementFixture();
            $tenant = (int) $studio['tenant']->id;
            DB::table('tenants')->where('id', $tenant)->update(['name' => $names[$number] = sprintf('Limit studio %02d', $number)]);
            $this->moveToPlan($tenant, $this->free);
            $lead = Desk::inStudio(['tenant' => $tenant], fn () => app(LeadDirectory::class)->record(['name' => 'Lead', 'source' => 'manual'], 'manual:'.Str::uuid(), $studio['user']->id))->id;
            foreach (range(1, 3) as $boq) {
                DB::table('boq_templates')->insert(['public_id' => (string) Str::ulid(), 'tenant_id' => $tenant, 'lead_id' => $lead, 'name' => 'B'.$boq, 'kind' => 'scope', 'type' => 'project', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
            }
            DB::table(FreeLimitRules::TABLE)->insert(['tenant_id' => $tenant, 'started_at' => now(), 'told_at' => now(), 'delete_after' => now()->addDays(30 - $number), 'excess' => '{}']);
        }
        $this->signIntoPanel($this->admin);
        $this->get(LIMIT_PAGE)->assertOk()->assertSeeInOrder([$names[12], $names[11], $names[3]])->assertDontSee($names[2]);
        $this->get(LIMIT_PAGE.'?page=2')->assertOk()->assertSeeInOrder([$names[2], $names[1]])->assertDontSee($names[3]);
    });
});

describe('the pop-up', function () {
    it('opens once a day for the owner and counts as told', function () {
        limitRunning($this);
        Desk::as($this, $this->studio, 'owner');
        $date = $this->shownDate($this->overLimitNotice()->delete_after);
        $this->get(Desk::APP.'/leads')->assertOk()->assertSee('data-over-limit', false)->assertSee('Old data will be deleted on '.$date)->assertSee('3 BOQs (Free allows 2)')->assertSee(LIMIT_DATA, false);
        expect($this->overLimitNotice()->told_at)->toBeNull();
        $this->postJson(LIMIT_POPUP)->assertOk()->assertExactJson(['show' => true])->assertHeader('Cache-Control', 'no-store, private');
        expect($this->overLimitNotice()->told_at)->toBe(now()->toDateTimeString());
        $this->postJson(LIMIT_POPUP)->assertExactJson(['show' => false]);
        $told = $this->overLimitNotice()->told_at;

        $this->travel(1)->days();
        Desk::as($this, $this->studio, 'owner');
        $this->postJson(LIMIT_POPUP)->assertExactJson(['show' => true]);
        $this->postJson(LIMIT_POPUP)->assertExactJson(['show' => false]);
        expect($this->overLimitNotice()->told_at)->toBe($told);
    });

    it('opens for every owner, each once', function () {
        limitRunning($this);
        $this->studio['second'] = Desk::member($this->tenant, 'owner', 'Second Owner');
        foreach (['owner', 'second'] as $who) {
            Desk::as($this, $this->studio, $who);
            $this->postJson(LIMIT_POPUP)->assertExactJson(['show' => true]);
            $this->postJson(LIMIT_POPUP)->assertExactJson(['show' => false]);
        }
    });

    it('is never for the team', function (string $who) {
        limitRunning($this);
        Desk::as($this, $this->studio, $who);
        $page = $this->followingRedirects()->get(Desk::APP.'/')->assertOk();
        expect($page->getContent())->not->toContain('data-over-limit')->not->toContain('will be deleted')->not->toContain('Everything saved is safe');
        $this->postJson(LIMIT_POPUP)->assertForbidden();
        $this->get(LIMIT_DATA)->assertForbidden();
        $this->postJson(LIMIT_DATA, ['part' => 'records', 'admin_password' => 'acceptance-test-passphrase'])->assertForbidden();
        expect($this->overLimitNotice()->told_at)->toBeNull();
    })->with(['mona', 'bela', 'esha', 'sara', 'vera', 'vik', 'lila']);

    it('says what is true for the rule and the plan', function (string $case) {
        match ($case) {
            'deleting' => limitRunning($this),
            'reminding' => limitRunning($this, FreeLimitRules::REMIND),
            'free plan, deleting' => [limitRunning($this), $this->planState($this->tenant, 'paid'), $this->moveToPlan($this->tenant, $this->free), $this->followOverLimit()],
            'free plan, reminding' => [limitRunning($this, FreeLimitRules::REMIND), $this->planState($this->tenant, 'paid'), $this->moveToPlan($this->tenant, $this->free), $this->followOverLimit()],
            'paid meanwhile' => [limitRunning($this), $this->planState($this->tenant, 'paid')],
            'transfer meanwhile' => [limitRunning($this), DB::table('billing_orders')->insert(['public_id' => (string) Str::ulid(), 'tenant_id' => $this->tenant, 'plan_version_id' => $this->paid->latest_version_id, 'request_key_hash' => hash('sha256', 'x'), 'cycle' => 'monthly', 'amount_minor' => 100,
                'currency' => 'INR', 'provider_account' => hash('sha256', 'account'), 'provider_mode' => 'test', 'provider_order_id' => 'order_openFixture', 'status' => 'ready', 'created_at' => now(), 'updated_at' => now()])],
            'left alone' => [limitRunning($this), app(FreeLimitCountdown::class)->exempt($this->tenant, true)],
            'switched off' => [limitRunning($this), $this->overLimitRule(FreeLimitRules::OFF)],
            'never on' => [$this->plainBoqs(3), $this->planState($this->tenant, 'over long ago')],
        };
        Desk::as($this, $this->studio, 'owner');
        $page = $this->get(Desk::APP.'/leads')->assertOk();
        $has = fn (string $text): bool => str_contains(html_entity_decode($page->getContent()), $text);
        [$popup, $notice] = match ($case) {
            'deleting', 'free plan, deleting' => ['Old data will be deleted on', 'Old data of this studio will be deleted on'],
            'reminding' => ['Choose a plan to go on', 'Everything saved is safe'],
            'free plan, reminding' => ['Choose a plan to go on', 'This studio keeps more than the Free plan allows'],
            'paid meanwhile' => [null, null],
            default => [null, 'Everything saved is safe'],
        };
        expect($has('data-over-limit'))->toBe($popup !== null)->and($popup === null || $has($popup))->toBeTrue()->and($notice === null || $has($notice))->toBeTrue()
            ->and($has('will be deleted'))->toBe(str_contains($case, 'deleting'));
        $this->postJson(LIMIT_POPUP)->assertOk()->assertExactJson(['show' => $popup !== null]);
        $this->get(Desk::APP.'/billing')->assertOk()->assertSee('Download my data');
    })->with(['deleting', 'reminding', 'free plan, deleting', 'free plan, reminding', 'paid meanwhile', 'transfer meanwhile', 'left alone', 'switched off', 'never on']);

    it('needs a sign-in', function () {
        limitRunning($this);
        $this->postJson(LIMIT_POPUP)->assertUnauthorized();
        $this->get(LIMIT_DATA)->assertRedirect(Desk::APP.'/login');
    });
});

describe('the download', function () {
    it('has every record of the studio in sheets, and nothing of another one', function () {
        $lead = Desk::lead($this->studio, 'Asha Verma');
        $boq = Desk::boq($this->studio, $lead);
        $quote = Desk::setQuote($this->studio, Desk::quote($this->studio, $boq), 'accepted');
        $project = Desk::convert($this, $this->studio, $lead, $quote, 'mona', 'Verma villa');
        Desk::visit($this->studio, $lead);
        DB::table('leads')->where('id', $lead->id)->update(['requirements' => "=HYPERLINK(\"http://x\")\nSecond line, with a comma"]);
        $other = Desk::studio($this);
        Desk::lead($other, 'Somebody Else');
        $this->sellOnly($this->free, $this->paid, $other['fixture']['plan']);
        $this->planState($this->tenant, 'over long ago');

        Desk::as($this, $this->studio, 'owner');
        $this->get(LIMIT_DATA)->assertOk()->assertSee('Download records');
        $answer = $this->post(LIMIT_DATA, ['part' => 'records', 'admin_password' => 'acceptance-test-passphrase'])->assertOk()->assertHeader('Content-Type', 'application/zip');
        expect($answer->headers->get('Content-Disposition'))->toContain('studio-records-')->and($answer->headers->get('Cache-Control'))->toContain('no-store');
        $files = limitZip($answer);
        expect(array_keys($files))->toBe(['Leads.csv', 'Lead history.csv', 'Follow-ups and site visits.csv', 'Clients.csv', 'Projects.csv', 'BOQ items.csv', 'Quotations.csv', 'Quotation items.csv'])
            ->and(implode('', $files))->not->toContain('Somebody Else');
        $sheets = array_map(limitSheet(...), $files);
        $total = bcdiv((string) $quote->grand_total_minor, '100', 2);
        expect($sheets['Leads.csv'])->toHaveCount(1)->and($sheets['Leads.csv'][0]['Name'])->toBe('Asha Verma')->and($sheets['Leads.csv'][0]['Handled by'])->toBe('Sara Sales')->and($sheets['Leads.csv'][0]['Requirements'])->toBe("Text: =HYPERLINK(\"http://x\")\nSecond line, with a comma")
            ->and($sheets['Lead history.csv'])->not->toBeEmpty()
            ->and($sheets['Follow-ups and site visits.csv'][0])->toMatchArray(['Kind' => 'Site visit', 'Given to' => 'Vik Visitor', 'Place' => 'Flat 4B, Civil Lines', 'Notes' => 'Measure the kitchen'])
            ->and($sheets['Clients.csv'][0]['Name'])->toBe('Asha Verma')
            ->and($sheets['Projects.csv'][0])->toMatchArray(['Project' => 'Verma villa', 'Value (INR)' => $total, 'Quotation' => $quote->number])
            ->and($sheets['BOQ items.csv'][0])->toMatchArray(['Room / work' => 'Living room', 'Included' => 'Yes', 'Amount (INR)' => '1000.00', 'Tax (INR)' => '180.00', 'Total (INR)' => '1180.00'])
            ->and($sheets['Quotations.csv'][0])->toMatchArray(['Number' => $quote->number, 'Version' => 'V1', 'Final' => 'Yes', 'Total (INR)' => $total])
            ->and($sheets['Quotation items.csv'][0]['Total (INR)'])->toBe('1180.00');
    });

    it('works for a studio with nothing in it', function () {
        Desk::as($this, $this->studio, 'owner');
        $this->get(LIMIT_DATA)->assertOk()->assertSee('No files yet');
        $files = limitZip($this->post(LIMIT_DATA, ['part' => 'records', 'admin_password' => 'acceptance-test-passphrase'])->assertOk());
        expect($files)->toHaveCount(8)->and(limitSheet($files['Leads.csv']))->toBe([]);
        $this->post(LIMIT_DATA, ['part' => '1', 'admin_password' => 'acceptance-test-passphrase'])->assertNotFound();
    });

    it('has the files in parts, the oldest first, with a list of those that are gone', function () {
        $client = $this->studioClient();
        DB::table('plan_versions')->where('id', $this->paid->latest_version_id)->update(['storage_limit_bytes' => 1_000_000_000]);
        $files = [
            $this->savedFile('document', 60_000_000, 40, $client, 'oldest'), $this->savedFile('document', 30_000_000, 30, $client, 'second'),
            $this->savedFile('document', 20_000_000, 20, $client, 'third'), $this->savedFile('document', 150_000_000, 10, $client, 'huge'), $this->savedFile('document', 1000, 1, $client, 'last'),
        ];
        DB::table('client_documents')->where('id', $files[1]->id)->update(['label' => '../../etc/<passwd>']);
        unlink($files[2]->path);
        $outside = $this->root.'/secret.txt';
        file_put_contents($outside, 'secret');

        Desk::as($this, $this->studio, 'owner');
        $this->get(LIMIT_DATA)->assertOk()->assertSee('5 files')->assertSeeInOrder(['Part 1', 'Part 2', 'Part 3', 'Part 4'])->assertDontSee('Part 5');
        $get = fn (string $part): array => limitZip($this->post(LIMIT_DATA, ['part' => $part, 'admin_password' => 'acceptance-test-passphrase'])->assertOk());
        $one = $get('1');
        $names = array_keys($one);
        expect(array_values($one))->toBe(['oldest', 'second'])->and($names[0])->toMatch('~^Client documents/00001 \d{4}-\d\d-\d\d Drawing 40\.png$~')->and($names[1])->not->toContain('..')->not->toContain('<')
            ->and(array_keys($get('2')))->toBe(['Files not found.txt'])->and(array_values($get('3')))->toBe(['huge'])->and(array_values($get('4')))->toBe(['last']);
        $this->post(LIMIT_DATA, ['part' => '5', 'admin_password' => 'acceptance-test-passphrase'])->assertNotFound();
    });

    it('never follows a path out of the own folder', function (string $path) {
        $lead = Desk::lead($this->studio, 'Path');
        $visit = DB::table('lead_tasks')->where('public_id', Desk::visit($this->studio, $lead)->public_id)->firstOrFail();
        $file = $this->savedFile('visit', 1000, 1, $visit);
        Storage::disk('local')->put('tenants/0/visits/theirs.webp', 'theirs');
        DB::table('lead_task_attachments')->where('id', $file->id)->update(['stored_path' => str_replace('{own}', (string) $this->tenant, $path)]);
        expect(app(StudioFiles::class)->path($this->tenant, 'visit', $file->id))->toBeNull();
        Storage::disk('local')->deleteDirectory('tenants/0');
    })->with(['tenants/0/visits/theirs.webp', 'tenants/{own}/../0/visits/theirs.webp', '/etc/passwd', '']);

    it('asks for the password and a real part', function (array $input, int $status) {
        Desk::as($this, $this->studio, 'owner');
        $this->travel(6)->minutes();
        $this->postJson(LIMIT_DATA, $input)->assertStatus($status);
    })->with([
        'no password' => [['part' => 'records'], 403], 'a wrong password' => [['part' => 'records', 'admin_password' => 'nope'], 422], 'no part' => [['admin_password' => 'acceptance-test-passphrase'], 422],
        'part 0' => [['part' => '0', 'admin_password' => 'acceptance-test-passphrase'], 422], 'a path' => [['part' => '../1', 'admin_password' => 'acceptance-test-passphrase'], 422], 'a list' => [['part' => ['records'], 'admin_password' => 'acceptance-test-passphrase'], 422],
    ]);

    it('leaves no copy behind on the server', function () {
        $before = glob(sys_get_temp_dir().'/stu*') ?: [];
        Desk::as($this, $this->studio, 'owner');
        limitZip($this->post(LIMIT_DATA, ['part' => 'records', 'admin_password' => 'acceptance-test-passphrase'])->assertOk());
        expect(array_values(array_diff(glob(sys_get_temp_dir().'/stu*') ?: [], $before)))->toBe([]);
    });
});

it('the free plan switch says that old data goes only while the rule deletes', function (string $mode, bool $deletes) {
    $this->plainBoqs(3);
    $this->planState($this->tenant, 'over long ago');
    $this->overLimitRule($mode, 21);
    Desk::as($this, $this->studio, 'owner');
    $page = $this->get(Desk::APP.'/billing')->assertOk()->assertSee('id="switch-to-free"', false);
    $deletes ? $page->assertSee('are deleted 21 days after we tell you')->assertDontSee('All of it stays') : $page->assertSee('All of it stays')->assertDontSee('are deleted');
})->with([['off', false], ['remind', false], ['delete', true]]);
