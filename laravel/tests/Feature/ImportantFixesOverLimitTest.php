<?php

// Companies without a paid plan that keep more than the Free plan allows: who is followed, how the days are counted,
// what is deleted and what always stays. The rule is off until SaaS Admin switches it on.

use App\Domain\Billing\ManualSubscriptionPayments;
use App\Domain\Crm\BoqRequests;
use App\Domain\Crm\ClientDocuments;
use App\Domain\Crm\LeadDirectory;
use App\Domain\Entitlements\PlanExtras;
use App\Domain\Identity\Models\PlatformUser;
use App\Domain\Platform\Actions\PlatformSettings;
use App\Domain\Retention\FreeLimitCountdown;
use App\Domain\Retention\FreeLimitExcess;
use App\Domain\Retention\FreeLimitRules;
use App\Domain\Retention\OldDataCleanup;
use App\Domain\Retention\StudioFiles;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\BoqDeskFixture as Desk;
use Tests\Support\OverLimitStudio;
use Tests\Support\WhatsAppFixture;

uses(DatabaseTransactions::class, OverLimitStudio::class, WhatsAppFixture::class);

beforeEach(function () {
    $this->overLimitStudio();
    $this->travelTo(now()->startOfSecond());
    $this->ownStorage();
});

afterEach(function () {
    app(TenantContext::class)->clear();
    File::deleteDirectory($this->root);
});

/** A lead with a priced BOQ, a quotation and, for the first $projects of them, a confirmed project. */
function limitWork(object $test, int $leads, int $projects): array
{
    $made = [];
    for ($i = 1; $i <= $leads; $i++) {
        $lead = Desk::lead($test->studio, 'Client '.$i);
        $boq = Desk::boq($test->studio, $lead);
        $quote = Desk::quote($test->studio, $boq);
        $project = null;
        if ($i <= $projects) {
            $quote = Desk::setQuote($test->studio, $quote, 'accepted');
            $project = Desk::convert($test, $test->studio, $lead, $quote, 'mona', 'Project '.$i);
        }
        $made[] = (object) ['lead' => $lead, 'boq' => DB::table('boq_templates')->where('public_id', $boq['scope'])->firstOrFail(), 'quote' => $quote, 'project' => $project];
    }

    return $made;
}

function limitCount(object $test, string $table, array $where = []): int
{
    return DB::table($table)->where('tenant_id', $test->tenant)->where($where)->count();
}

describe('who is followed', function () {
    it('is only a company without a running paid plan, and only while the rule is on', function (string $state, bool $unpaid) {
        $this->plainBoqs(3);
        if ($state === 'free plan') {
            $this->planState($this->tenant, 'paid');
            $this->moveToPlan($this->tenant, $this->free);
        } else {
            $this->planState($this->tenant, $state);
        }
        // Off: nothing is written, whatever the state.
        expect($this->followOverLimit())->toBe(['following' => 0, 'stopped' => 0, 'cleaned' => 0])->and($this->overLimitNotice())->toBeNull();

        foreach ([FreeLimitRules::REMIND, FreeLimitRules::DELETE] as $mode) {
            DB::table(FreeLimitRules::TABLE)->delete();
            DB::table('saas_email_outbox')->where('template', 'like', 'over-limit%')->delete();
            $this->overLimitRule($mode);
            expect($this->followOverLimit()['following'])->toBe((int) $unpaid);
            $notice = $this->overLimitNotice();
            if (! $unpaid) {
                expect($notice)->toBeNull()->and($this->overLimitMails())->toBe([]);

                continue;
            }
            expect($notice->started_at)->toBe(now()->toDateTimeString())->and($notice->told_at)->toBeNull()
                ->and($notice->delete_after)->toBe($mode === FreeLimitRules::DELETE ? now()->addDays(14)->toDateTimeString() : null)
                ->and($this->overLimitMails('pending'))->toBe([$mode === FreeLimitRules::DELETE ? 'over-limit-deletion' : 'over-limit']);
        }
        expect(limitCount($this, 'boq_templates', ['kind' => 'scope']))->toBe(3);
    })->with([
        'trial' => ['trial', false],
        'trial about to end' => ['trial, 2 days left', false],
        'trial over' => ['trial over', true],
        'trial over long ago' => ['trial over long ago', true],
        'paid' => ['paid', false],
        'paid, in the extra days' => ['paid, extra days', false],
        'extra days' => ['extra days', false],
        'paid period over' => ['paid, over', true],
        'over long ago' => ['over long ago', true],
        'on hold' => ['on hold', false],
        'free plan' => ['free plan', true],
    ]);

    it('counts each kind against the Free plan, and never a limit of 0', function (array $limits, int $boqs, array $expected) {
        $this->plainBoqs($boqs);
        $this->planState($this->tenant, 'over long ago');
        DB::table('plan_versions')->where('id', $this->free->published_version_id)->update($limits + ['boq_limit' => 2]);
        expect(app(FreeLimitExcess::class)->of($this->tenant))->toBe($expected);
    })->with([
        'below' => [[], 1, []],
        'exactly at the limit' => [[], 2, []],
        'one above' => [[], 3, ['boqs' => ['used' => 3, 'limit' => 2, 'over' => 1]]],
        'three above' => [['boq_limit' => 1], 4, ['boqs' => ['used' => 4, 'limit' => 1, 'over' => 3]]],
        'a limit of 0' => [['boq_limit' => 0], 3, []],
    ]);

    it('is put into words, projects first and files last, whatever the order it was saved in', function () {
        $row = fn (int $used, int $limit): array => ['used' => $used, 'limit' => $limit, 'over' => $used - $limit];
        $excess = ['storage' => $row(3_000_000, 2_000_000), 'quotations' => $row(5, 4), 'boqs' => $row(1200, 1000), 'projects' => $row(2, 1)];
        expect(FreeLimitExcess::inWords($excess))->toBe('2 confirmed projects (Free allows 1), 1,200 BOQs (Free allows 1,000), 5 quotations (Free allows 4) and 3 MB of files (Free allows 2 MB)')
            ->and(FreeLimitExcess::toDelete($excess))->toBe('the oldest project with its BOQ and quotations, the 200 oldest BOQs with their quotations, the oldest quotation and about 1 MB of the oldest files')
            ->and(FreeLimitExcess::inWords([]))->toBe('')->and(FreeLimitExcess::deletedInWords(['files' => 1, 'bytes' => 2_000_000, 'boqs' => 2]))->toBe('2 BOQs and 1 file (2 MB)')->and(FreeLimitExcess::deletedInWords([]))->toBe('');
    });

    it('leaves a company alone while its payment is on its way', function (string $payment, bool $followed) {
        $this->plainBoqs(3);
        $row = $this->planState($this->tenant, 'over long ago');
        $order = fn (string $status) => DB::table('billing_orders')->insert(['public_id' => (string) Str::ulid(), 'tenant_id' => $this->tenant, 'plan_version_id' => $row->plan_version_id, 'request_key_hash' => hash('sha256', $status),
            'cycle' => 'monthly', 'amount_minor' => 10000, 'currency' => 'INR', 'provider_account' => hash('sha256', 'account'), 'provider_mode' => 'test', 'provider_order_id' => $status === 'ready' ? 'order_openFixture' : null, 'status' => $status, 'created_at' => now(), 'updated_at' => now()]);
        $mandate = fn (string $state) => DB::table('billing_mandates')->insert(['tenant_id' => $this->tenant, 'subscription_id' => $row->id, 'plan_version_id' => $row->plan_version_id, 'provider_account' => hash('sha256', 'account'),
            'provider_subscription_id' => 'sub_'.$state, 'provider_plan_id' => 'plan_fixture', 'state' => $state, 'cycle' => 'monthly', 'currency' => 'INR', 'amount_minor' => 10000]);
        [$kind, $state] = explode(' ', $payment);
        match ($kind) {
            'transfer' => [app(ManualSubscriptionPayments::class)->record($this->admin, (string) Str::ulid(), $this->studio['fixture']['tenant']->public_id, 'cash', (string) Str::uuid(), null, null, null),
                $state === 'pending' || DB::table('manual_subscription_payments')->where('tenant_id', $this->tenant)->update(['state' => $state, 'reviewed_by' => PlatformUser::factory()->create()->id, 'reviewed_at' => now(), 'review_note' => 'Not received'])],
            'order' => $order($state),
            'mandate' => $mandate($state),
        };
        $this->overLimitRule(FreeLimitRules::DELETE);
        expect($this->followOverLimit()['following'])->toBe((int) $followed);
    })->with([
        'a transfer to be checked' => ['transfer pending', false],
        'a transfer refused' => ['transfer rejected', true],
        'an order being made' => ['order creating', false],
        'an order open' => ['order ready', false],
        'an order being looked up' => ['order reconciling', false],
        'an automatic payment on' => ['mandate active', false],
        'an automatic payment waiting' => ['mandate pending', false],
        'an automatic payment cancelled' => ['mandate cancelled', true],
        'an automatic payment finished' => ['mandate completed', true],
    ]);

    it('measures a company on a free plan by its own plan', function (int $limit, bool $followed) {
        $this->plainBoqs(3);
        $old = $this->planOnSale('Old Free', 0, ['boq_limit' => $limit, 'project_limit' => 9, 'quotation_limit' => 9]);
        $this->sellOnly($this->free, $this->paid);
        $this->moveToPlan($this->tenant, $old);
        expect(app(FreeLimitExcess::class)->of($this->tenant) !== [])->toBe($followed);
    })->with(['more than the plan on sale' => [5, false], 'less than the plan on sale' => [1, true]]);

    it('has nothing to measure an ended plan by when no free plan is on sale', function (string $case) {
        $this->plainBoqs(3);
        $this->planState($this->tenant, 'over long ago');
        $case === 'archived' ? $this->sellOnly($this->paid) : PlanExtras::hide((int) $this->free->id, true);
        $this->overLimitRule(FreeLimitRules::DELETE);
        expect($this->followOverLimit()['following'])->toBe(0);
    })->with(['archived', 'hidden']);

    it('never trusts the storage counter alone', function (int $counted, int $files, int $company, ?array $expected) {
        if ($files > 0) {
            $this->savedFile('document', $files, 3, $this->studioClient());
        }
        if ($company > 0) {
            DB::table('company_documents')->insert(limitCompanyDocument($this, $company));
        }
        DB::table('entitlement_usage')->updateOrInsert(['tenant_id' => $this->tenant, 'resource' => 'storage'], ['used' => $counted]);
        $this->planState($this->tenant, 'over long ago');
        expect(app(FreeLimitExcess::class)->of($this->tenant)['storage'] ?? null)->toBe($expected);
    })->with([
        'counter and files agree' => [1_500_000, 1_500_000, 0, ['used' => 1_500_000, 'limit' => 1_000_000, 'over' => 500_000]],
        'counter too high, no files' => [5_000_000, 0, 0, null],
        'counter too high, few files' => [5_000_000, 1_200_000, 0, ['used' => 1_200_000, 'limit' => 1_000_000, 'over' => 200_000]],
        'counter below the limit' => [900_000, 1_500_000, 0, null],
        'company papers count, but only files can go' => [1_900_000, 300_000, 1_600_000, ['used' => 1_900_000, 'limit' => 1_000_000, 'over' => 300_000]],
        'only company papers' => [1_600_000, 0, 1_600_000, null],
    ]);
});

function limitCompanyDocument(object $test, int $bytes): array
{
    $columns = collect(DB::select('SHOW COLUMNS FROM company_documents'))->keyBy('Field');

    return array_intersect_key(['public_id' => (string) Str::ulid(), 'tenant_id' => $test->tenant, 'kind' => 'gst', 'type' => 'gst', 'label' => 'GST paper', 'original_name' => 'gst.pdf', 'name' => 'gst.pdf', 'path' => 'x/gst.pdf', 'extension' => 'pdf',
        'mime' => 'application/pdf', 'size_bytes' => $bytes, 'digest' => str_repeat('d', 64), 'state' => 'clean', 'uploaded_by' => $test->admin->id, 'created_at' => now(), 'updated_at' => now()], $columns->all());
}

describe('the days', function () {
    beforeEach(function () {
        $this->boqs = $this->plainBoqs(3);
        $this->planState($this->tenant, 'over long ago');
        $this->overLimitRule(FreeLimitRules::DELETE);
        $this->start = now()->toImmutable();
        $this->sent = [];
        Event::listen(MessageSending::class, function (MessageSending $event) {
            $this->sent[] = $event->message->getSubject()."\n".$event->message->getTextBody();
        });
        $this->boqsLeft = fn (): array => DB::table('boq_templates')->where('tenant_id', $this->tenant)->where('kind', 'scope')->orderBy('id')->pluck('id')->all();
    });

    it('run from the first email to the deletion with a reminder 7, 3 and 1 days before', function () {
        $this->followOverLimit();
        $this->sendOverLimitMails();
        $this->followOverLimit();
        expect($this->overLimitNotice()->told_at)->toBe($this->start->toDateTimeString())->and($this->overLimitMails('sent'))->toHaveCount(1)
            ->and($this->sent[0])->toContain('Entitlement fixture')->toContain($this->start->addDays(14)->setTimezone('Asia/Kolkata')->format('d F Y'))->toContain('3 BOQs (Free allows 2)')->toContain('the oldest BOQ with its quotations')->not->toContain('{{');
        foreach ([1 => 1, 6 => 1, 7 => 2, 8 => 2, 11 => 3, 12 => 3, 13 => 4] as $day => $mails) {
            // Every check of a day is safe to repeat.
            foreach ([0, 1, 5] as $hours) {
                $this->travelTo($this->start->addDays($day)->addHours($hours));
                $this->followOverLimit();
                $this->sendOverLimitMails();
            }
            expect($this->overLimitMails('sent'))->toHaveCount($mails, 'day '.$day)->and(($this->boqsLeft)())->toBe($this->boqs)
                ->and($this->overLimitNotice()->delete_after)->toBe($this->start->addDays(14)->toDateTimeString());
        }
        $this->travelTo($this->start->addDays(14)->subSecond());
        expect($this->followOverLimit()['cleaned'])->toBe(0)->and(($this->boqsLeft)())->toBe($this->boqs);

        $this->travelTo($this->start->addDays(14));
        expect($this->followOverLimit()['cleaned'])->toBe(1)->and(($this->boqsLeft)())->toBe(array_slice($this->boqs, 1));
        $this->sendOverLimitMails();
        $notice = $this->overLimitNotice();
        $audit = DB::table('platform_audit_events')->where('tenant_id', $this->tenant)->where('action', 'company.old-data-deleted')->sole();
        expect($this->overLimitMails('sent'))->toHaveCount(5)->and(last($this->overLimitMails()))->toBe('over-limit-deleted')->and(last($this->sent))->toContain('was deleted')->toContain('1 BOQ.')
            ->and($notice->started_at)->toBeNull()->and($notice->delete_after)->toBeNull()->and($notice->deleted_at)->not->toBeNull()->and(json_decode($notice->deleted, true))->toBe(['boqs' => 1])
            ->and($audit->actor_id)->toBeNull()->and(json_decode($audit->changes, true))->toBe(['boqs' => 1]);

        // Within the limit now: nothing more happens.
        $this->travel(2)->days();
        expect($this->followOverLimit())->toBe(['following' => 0, 'stopped' => 0, 'cleaned' => 0])->and(($this->boqsLeft)())->toHaveCount(2)->and($this->overLimitMails())->toHaveCount(5);
    });

    it('only remind when nothing is to be deleted', function () {
        $this->overLimitRule(FreeLimitRules::REMIND);
        foreach ([0, 1, 7, 14, 60, 200] as $day) {
            $this->travelTo($this->start->addDays($day));
            $this->followOverLimit();
            $this->sendOverLimitMails();
        }
        expect(($this->boqsLeft)())->toBe($this->boqs)->and($this->overLimitMails())->toBe(['over-limit'])->and($this->sent[0])->not->toContain('deleted');
    });

    it('follow the number SaaS Admin chose', function (int $days, array $reminded) {
        $this->overLimitRule(FreeLimitRules::DELETE, $days);
        $mailed = [];
        for ($day = 0; $day <= $days; $day++) {
            $this->travelTo($this->start->addDays($day));
            $before = count($this->overLimitMails());
            $this->followOverLimit();
            $this->sendOverLimitMails();
            if (count($this->overLimitMails()) > $before) {
                $mailed[] = $days - $day;
            }
            expect(($this->boqsLeft)())->toHaveCount($day < $days ? 3 : 2);
        }
        expect($mailed)->toBe($reminded);
    })->with(['7 days' => [7, [7, 3, 1, 0]], '10 days' => [10, [10, 7, 3, 1, 0]], '20 days' => [20, [20, 7, 3, 1, 0]]]);

    it('do not end before the owner was told', function (string $why) {
        match ($why) {
            'the email address was never confirmed' => DB::table('users')->where('id', $this->studio['owner']->user->id)->update(['email_verified_at' => null]),
            'no email leaves the server', 'the pop-up told them late' => null,
        };
        foreach ([0, 7, 14, 30, 45] as $day) {
            $this->travelTo($this->start->addDays($day));
            $this->followOverLimit();
            if ($why === 'the email address was never confirmed') {
                $this->sendOverLimitMails();
            }
        }
        expect(($this->boqsLeft)())->toBe($this->boqs)->and($this->overLimitNotice()->told_at)->toBeNull()->and($this->overLimitMails('sent'))->toBe([]);

        // The owner comes back: all the days start now, with every reminder.
        app(TenantContext::class)->set($this->tenant);
        expect(app(FreeLimitCountdown::class)->show($this->studio['owner']->user->id))->toBeTrue();
        app(TenantContext::class)->clear();
        $back = now()->toImmutable();
        expect($this->overLimitNotice()->delete_after)->toBe($back->addDays(14)->toDateTimeString());
        foreach ([1, 7, 11, 13] as $day) {
            $this->travelTo($back->addDays($day));
            $this->followOverLimit();
        }
        $this->travelTo($back->addDays(14)->subSecond());
        $this->followOverLimit();
        expect(($this->boqsLeft)())->toBe($this->boqs);
        $this->travelTo($back->addDays(14));
        expect($this->followOverLimit()['cleaned'])->toBe(1)->and(($this->boqsLeft)())->toHaveCount(2);
    })->with(['the email address was never confirmed', 'no email leaves the server', 'the pop-up told them late']);

    it('start again in full when the first email leaves late', function (int $late, int $date) {
        $this->followOverLimit();
        $this->travelTo($this->start->addDays($late));
        $this->sendOverLimitMails();
        $this->followOverLimit();
        expect($this->overLimitNotice()->told_at)->toBe(now()->toDateTimeString())->and($this->overLimitNotice()->delete_after)->toBe($this->start->addDays($date)->toDateTimeString());
    })->with(['the same day' => [0, 14], 'one day late' => [1, 14], 'five days late' => [5, 19], 'after the date' => [20, 34]]);

    it('always leave one whole day after the last warning, also when the server was off', function () {
        $this->followOverLimit();
        $this->sendOverLimitMails();
        $this->followOverLimit();
        $this->travelTo($this->start->addDays(20));
        expect($this->followOverLimit()['cleaned'])->toBe(0)->and(($this->boqsLeft)())->toBe($this->boqs)
            ->and($this->overLimitNotice()->delete_after)->toBe(now()->addDay()->toDateTimeString())->and($this->overLimitMails())->toHaveCount(2);
        $this->travelTo($this->start->addDays(21)->subMinute());
        expect($this->followOverLimit()['cleaned'])->toBe(0);
        $this->travelTo($this->start->addDays(21));
        expect($this->followOverLimit()['cleaned'])->toBe(1);
    });

    it('stop at once when it is no longer true', function (string $change, bool $rowStays) {
        $this->followOverLimit();
        $this->sendOverLimitMails();
        foreach ([1, 13] as $day) {
            $this->travelTo($this->start->addDays($day));
            $this->followOverLimit();
        }
        $this->travelTo($this->start->addDays(14)->addHour());
        match ($change) {
            'paid' => $this->planState($this->tenant, 'paid'),
            'deleted some data itself' => DB::table('boq_templates')->where('id', $this->boqs[2])->delete(),
            'the free limit was raised' => DB::table('plan_versions')->where('id', $this->free->published_version_id)->update(['boq_limit' => 10]),
            'put on hold' => DB::table('tenants')->where('id', $this->tenant)->update(['status' => 'suspended']),
            'transfer sent' => app(ManualSubscriptionPayments::class)->record($this->admin, (string) Str::ulid(), $this->studio['fixture']['tenant']->public_id, 'cash', (string) Str::uuid(), null, null, null),
            'left alone' => app(FreeLimitCountdown::class)->exempt($this->tenant, true),
            'rule switched off' => $this->overLimitRule(FreeLimitRules::OFF),
            'only reminding now' => [$this->overLimitRule(FreeLimitRules::REMIND), app(FreeLimitCountdown::class)->restart()],
        };
        $left = ($this->boqsLeft)();
        expect($this->followOverLimit()['cleaned'])->toBe(0)->and(($this->boqsLeft)())->toBe($left);
        $notice = $this->overLimitNotice();
        expect($notice->started_at !== null)->toBe($rowStays)->and($notice->deleted)->toBeNull();
        // The warning still waiting in the outbox is no longer true, so it does not leave.
        $before = count($this->sent);
        DB::table('saas_email_outbox')->where('template', 'over-limit')->delete();
        $this->sendOverLimitMails();
        if ($change !== 'rule switched off') {
            expect(count($this->sent))->toBe($before);
        }
    })->with([
        ['paid', false], ['deleted some data itself', false], ['the free limit was raised', false], ['put on hold', false], ['transfer sent', false], ['left alone', false], ['rule switched off', true], ['only reminding now', true],
    ]);

    it('start from the first one after a payment that ended again', function () {
        $this->followOverLimit();
        $this->sendOverLimitMails();
        $this->travelTo($this->start->addDays(10));
        $this->planState($this->tenant, 'paid');
        expect($this->followOverLimit()['stopped'])->toBe(1);
        $this->travelTo($this->start->addDays(60));
        $this->planState($this->tenant, 'paid, over');
        $this->followOverLimit();
        expect($this->overLimitNotice()->delete_after)->toBe($this->start->addDays(74)->toDateTimeString())->and($this->overLimitNotice()->told_at)->toBeNull()->and($this->overLimitMails('pending'))->toHaveCount(1);
    });

    it('can be made longer, with the reminders sent again', function () {
        $countdown = app(FreeLimitCountdown::class);
        expect($countdown->extend($this->tenant, 14))->toBeNull();
        $this->followOverLimit();
        $this->sendOverLimitMails();
        $this->travelTo($this->start->addDays(13));
        $this->followOverLimit();
        $this->sendOverLimitMails();
        $countdown->extend($this->tenant, 14);
        expect($this->overLimitNotice()->delete_after)->toBe($this->start->addDays(28)->toDateTimeString());
        $mails = [];
        foreach ([14, 20, 21, 25, 27, 28] as $day) {
            $this->travelTo($this->start->addDays($day));
            $this->followOverLimit();
            $this->sendOverLimitMails();
            $mails[$day] = [count($this->overLimitMails('sent')), count(($this->boqsLeft)())];
        }
        expect($mails)->toBe([14 => [2, 3], 20 => [2, 3], 21 => [3, 3], 25 => [4, 3], 27 => [5, 3], 28 => [6, 2]]);
    });

    it('put a date that has passed off from today', function () {
        $this->followOverLimit();
        $this->travelTo($this->start->addDays(40));
        app(FreeLimitCountdown::class)->extend($this->tenant, 5);
        expect($this->overLimitNotice()->delete_after)->toBe(now()->addDays(5)->toDateTimeString());
    });

    it('do not run for a company left alone until it is counted again', function () {
        $countdown = app(FreeLimitCountdown::class);
        $countdown->exempt($this->tenant, true);
        foreach ([0, 15, 40] as $day) {
            $this->travelTo($this->start->addDays($day));
            expect($this->followOverLimit()['following'])->toBe(0);
        }
        expect($this->overLimitMails())->toBe([])->and($countdown->extend($this->tenant, 5))->toBeNull();
        $countdown->exempt($this->tenant, false);
        $this->followOverLimit();
        expect($this->overLimitNotice()->delete_after)->toBe(now()->addDays(14)->toDateTimeString())->and(($this->boqsLeft)())->toHaveCount(3);
    });
});

describe('what is deleted', function () {
    beforeEach(function () {
        // A countdown that has reached its date.
        $this->reachDate = function (?int $tenant = null): void {
            DB::table(FreeLimitRules::TABLE)->updateOrInsert(['tenant_id' => $tenant ?? $this->tenant], ['started_at' => now()->subDays(14), 'told_at' => now()->subDays(14), 'warned_days' => 1, 'delete_after' => now()->subMinute(), 'excess' => '{"boqs":{"used":3,"limit":2,"over":1}}']);
        };
        $this->overLimitRule(FreeLimitRules::DELETE);
    });

    it('is the oldest project with its BOQ and quotations, never the lead, the client or its documents', function () {
        [$first, $second] = limitWork($this, 2, 2);
        $client = DB::table('clients')->where('id', $first->project->client_id)->firstOrFail();
        $document = $this->savedFile('document', 1000, 5, $client);
        DB::table('client_documents')->where('id', $document->id)->update(['project_id' => $first->project->id]);
        $pdf = $this->savedFile('quotation', 1000, 5, $first->quote);
        $otherPdf = $this->savedFile('quotation', 1000, 5, $second->quote);
        $this->planState($this->tenant, 'over long ago');
        $leads = limitCount($this, 'leads');
        $secondBefore = fn (): array => [DB::table('projects')->where('id', $second->project->id)->first(), DB::table('boq_templates')->where('id', $second->boq->id)->first(), DB::table('boq_quotations')->where('id', $second->quote->id)->first(),
            DB::table('boq_template_lines')->where('template_id', $second->boq->id)->get()->all(), DB::table('boq_line_calculations')->where('template_id', $second->boq->id)->get()->all(), DB::table('lead_conversions')->where('project_id', $second->project->id)->first()];
        $kept = $secondBefore();
        expect(app(FreeLimitExcess::class)->of($this->tenant))->toBe(['projects' => ['used' => 2, 'limit' => 1, 'over' => 1]]);

        ($this->reachDate)();
        expect($this->followOverLimit()['cleaned'])->toBe(1);

        foreach (['boq_template_lines' => 'template_id', 'boq_template_groups' => 'template_id', 'boq_line_calculations' => 'template_id', 'boq_workspace_versions' => 'template_id', 'boq_quotations' => 'template_id'] as $table => $column) {
            expect(DB::table($table)->where($column, $first->boq->id)->count())->toBe(0, $table);
        }
        foreach (['boq_quotation_deliveries', 'boq_quotation_events', 'boq_quotation_remarks', 'lead_conversions'] as $table) {
            expect(DB::table($table)->where('quotation_id', $first->quote->id)->count())->toBe(0, $table);
        }
        $lead = DB::table('leads')->where('id', $first->lead->id)->firstOrFail();
        $kind = DB::table('lead_activity')->where('lead_id', $lead->id)->where('kind', 'lead.old_work_deleted')->sole();
        expect(DB::table('projects')->where('id', $first->project->id)->exists())->toBeFalse()->and(DB::table('boq_templates')->where('id', $first->boq->id)->exists())->toBeFalse()
            ->and(limitCount($this, 'leads'))->toBe($leads)->and($lead->boq_transferred_at)->toBeNull()->and($lead->client_id)->toBe($client->id)
            ->and(DB::table('lead_boq_requests')->where('lead_id', $lead->id)->where('state', 'open')->exists())->toBeFalse()
            ->and(DB::table('clients')->where('id', $client->id)->first())->toEqual($client)
            ->and(DB::table('client_documents')->where('id', $document->id)->value('project_id'))->toBeNull()->and(DB::table('client_documents')->where('id', $document->id)->value('state'))->toBe('clean')->and(is_file($document->path))->toBeTrue()
            ->and(is_file($pdf->path))->toBeFalse()->and(is_file($otherPdf->path))->toBeTrue()
            ->and($secondBefore())->toEqual($kept)
            ->and($kind->user_id)->toBeNull()->and($kind->body)->toBe(OldDataCleanup::REASON)
            ->and((int) DB::table('entitlement_usage')->where('tenant_id', $this->tenant)->where('resource', 'projects')->value('used'))->toBe(1)
            ->and($this->usedStorage())->toBe(2000)
            ->and(json_decode($this->overLimitNotice()->deleted, true))->toEqual(['projects' => 1, 'boqs' => 1, 'quotations' => 1]);

        // Every page that showed the deleted work still opens, for the lead and for the one that stayed.
        $this->planState($this->tenant, 'paid');
        Desk::as($this, $this->studio, 'owner');
        foreach (['/leads/'.$first->lead->url_reference, '/leads/'.$second->lead->url_reference, '/clients', '/clients/'.$client->url_reference, '/projects', '/boqs', '/quotations', '/activity-log', '/dashboard', '/reports'] as $page) {
            $answer = $this->followingRedirects()->get(Desk::APP.$page);
            expect($answer->getStatusCode())->toBe(200, $page);
        }
        $this->get($first->lead->url)->assertSee('Old BOQ, quotations or project deleted');
        // The same client asking again is a new enquiry of that client.
        $repeat = Desk::inStudio($this->studio, fn () => app(LeadDirectory::class)->record(['name' => 'Client 1', 'source' => 'manual', 'phone' => $lead->phone], 'manual:'.Str::uuid(), $this->studio['owner']->user->id, deduplicate: true));
        expect($repeat->id)->not->toBe($lead->id)->and((int) DB::table('leads')->where('id', $repeat->id)->value('client_id'))->toBe((int) $client->id);
        // And the lead can have a new BOQ, once it is opened and asked for again.
        Desk::inStudio($this->studio, fn () => [DB::table('leads')->where('id', $lead->id)->update(['status_id' => DB::table('lead_statuses')->where('tenant_id', $this->tenant)->where('stage', 'active')->value('id')]), app(BoqRequests::class)->send($first->lead->public_id, $this->studio['sara']->user->id, ['confirmed_via' => 'call', 'remark' => 'Wants it again'], 'lead_page')]);
        $again = Desk::boq($this->studio, $first->lead);
        expect(Desk::quote($this->studio, $again)->status)->toBe('draft');
    });

    it('is only what is above the limit, the oldest first', function (array $limits, int $boqs, array $expected) {
        DB::table('plan_versions')->where('id', $this->free->published_version_id)->update($limits + ['project_limit' => 9]);
        $made = limitWork($this, $boqs, 0);
        $this->planState($this->tenant, 'over long ago');
        ($this->reachDate)();
        $this->followOverLimit();
        $left = fn (string $table, string $column): array => DB::table($table)->where('tenant_id', $this->tenant)->when($table === 'boq_templates', fn ($rows) => $rows->where('kind', 'scope'))->orderBy('id')->pluck($column)->all();
        $ids = array_map(fn (object $work): int => (int) $work->boq->id, $made);
        expect($left('boq_templates', 'id'))->toBe(array_slice($ids, $expected['boqs gone']))->and($left('boq_quotations', 'template_id'))->toBe(array_slice($ids, $expected['quotations gone']));
    })->with([
        'one BOQ too many' => [['boq_limit' => 2, 'quotation_limit' => 9], 3, ['boqs gone' => 1, 'quotations gone' => 1]],
        'two BOQs too many' => [['boq_limit' => 1, 'quotation_limit' => 9], 3, ['boqs gone' => 2, 'quotations gone' => 2]],
        'one quotation too many, its BOQ stays' => [['boq_limit' => 9, 'quotation_limit' => 2], 3, ['boqs gone' => 0, 'quotations gone' => 1]],
        'both: the BOQ takes its quotation along' => [['boq_limit' => 2, 'quotation_limit' => 1], 3, ['boqs gone' => 1, 'quotations gone' => 2]],
    ]);

    it('takes all versions of a quotation together', function () {
        DB::table('plan_versions')->where('id', $this->free->published_version_id)->update(['boq_limit' => 9, 'quotation_limit' => 1]);
        [$studio, $lead] = [$this->studio, Desk::lead($this->studio, 'Versions')];
        $boq = Desk::boq($studio, $lead);
        Desk::send($studio, Desk::setQuote($studio, Desk::quote($studio, $boq), 'approved'));
        Desk::editBoq($studio, $boq);
        Desk::quote($studio, $boq);
        limitWork($this, 1, 0);
        expect(limitCount($this, 'boq_quotations'))->toBe(3);
        $this->planState($this->tenant, 'over long ago');
        ($this->reachDate)();
        $this->followOverLimit();
        expect(limitCount($this, 'boq_quotations'))->toBe(1)->and(limitCount($this, 'boq_templates', ['kind' => 'scope']))->toBe(2)->and(json_decode($this->overLimitNotice()->deleted, true))->toBe(['quotations' => 1]);
    });

    it('is the oldest files of every kind until it fits, and their storage is given back', function () {
        config(['whatsapp.enabled' => true]);
        DB::table('plan_versions')->where('id', $this->paid->latest_version_id)->update(['whatsapp_business_api' => true]);
        $channel = $this->whatsAppChannel(['tenant' => $this->studio['fixture']['tenant'], 'user' => $this->studio['owner']->user, 'membership' => $this->studio['owner']]);
        $this->customerWrites($channel)->assertSuccessful();
        $chat = $this->chatOf($channel);
        [$work] = limitWork($this, 1, 0);
        $visit = Desk::visit($this->studio, $work->lead);
        $visit = DB::table('lead_tasks')->where('public_id', $visit->public_id)->firstOrFail();
        $before = $this->usedStorage();
        $files = [
            $this->savedFile('whatsapp', 400_000, 50, $chat), $this->savedFile('visit', 400_000, 40, $visit), $this->savedFile('quotation', 400_000, 30, $work->quote),
            $this->savedFile('document', 400_000, 20, $this->studioClient()), $this->savedFile('document', 400_000, 10, $this->studioClient('Second client')), $this->savedFile('visit', 100_000, 1, $visit),
        ];
        $this->planState($this->tenant, 'over long ago');
        expect(app(FreeLimitExcess::class)->of($this->tenant)['storage'])->toBe(['used' => 2_100_000, 'limit' => 1_000_000, 'over' => 1_100_000]);
        ($this->reachDate)();
        expect($this->followOverLimit()['cleaned'])->toBe(1);

        expect(array_map(fn (object $file): bool => is_file($file->path), $files))->toBe([false, false, false, true, true, true])
            ->and($this->usedStorage())->toBe($before + 900_000)->and(StudioFiles::bytes($this->tenant))->toBe(900_000)
            ->and(json_decode($this->overLimitNotice()->deleted, true))->toEqual(['files' => 3, 'bytes' => 1_200_000]);
        $message = DB::table('whatsapp_messages')->where('id', $files[0]->id)->firstOrFail();
        expect($message->media_state)->toBe('failed')->and($message->media_id)->toBeNull()->and($message->media_path)->toBeNull()->and($message->error)->toBe(StudioFiles::REMOVED)
            ->and(limitCount($this, 'lead_task_attachments'))->toBe(1)->and(DB::table('boq_quotations')->where('id', $work->quote->id)->exists())->toBeTrue()
            ->and(limitCount($this, 'lead_tasks', ['kind' => 'site_visit']))->toBe(1)->and(limitCount($this, 'whatsapp_conversations'))->toBe(1);
    });

    it('goes on when a file is missing or cannot be deleted', function () {
        $client = $this->studioClient();
        $files = [$this->savedFile('document', 600_000, 30, $client), $this->savedFile('document', 600_000, 20, $client), $this->savedFile('document', 600_000, 10, $client), $this->savedFile('document', 600_000, 1, $client)];
        // The oldest cannot be deleted, the next one is not on the server any more.
        $documents = Mockery::mock(ClientDocuments::class, [app(TenantContext::class)])->makePartial();
        $documents->shouldReceive('discard')->with($files[0]->id)->andThrow(new RuntimeException('The disk said no.'));
        app()->instance(ClientDocuments::class, $documents);
        unlink($files[1]->path);
        $this->planState($this->tenant, 'over long ago');
        ($this->reachDate)();
        $this->followOverLimit();
        $states = fn (): array => array_map(fn (object $file): string => DB::table('client_documents')->where('id', $file->id)->value('state'), $files);
        expect($states())->toBe(['clean', 'removed', 'removed', 'removed'])->and($this->usedStorage())->toBe(600_000);
    });

    it('ends without going round for ever when nothing can be deleted', function () {
        $file = $this->savedFile('document', 1_600_000, 30, $this->studioClient());
        $documents = Mockery::mock(ClientDocuments::class, [app(TenantContext::class)])->makePartial();
        $documents->shouldReceive('discard')->once()->andThrow(new RuntimeException('The disk said no.'));
        app()->instance(ClientDocuments::class, $documents);
        $this->planState($this->tenant, 'over long ago');
        ($this->reachDate)();
        expect($this->followOverLimit()['cleaned'])->toBe(0)->and(is_file($file->path))->toBeTrue()->and($this->overLimitNotice()->started_at)->not->toBeNull()->and($this->overLimitMails())->not->toContain('over-limit-deleted');
    });

    it('stops in the middle when the studio pays, and tells what was deleted until then', function (string $change) {
        DB::table('plan_versions')->where('id', $this->free->published_version_id)->update(['boq_limit' => 1]);
        $boqs = $this->plainBoqs(4);
        $this->planState($this->tenant, 'over long ago');
        ($this->reachDate)();
        // One step only, as when the time of a run is up.
        (fn () => $this->clean($GLOBALS['over_limit_tenant'], 0.0))->call(tap(app(FreeLimitCountdown::class), fn () => $GLOBALS['over_limit_tenant'] = $this->tenant));
        expect(limitCount($this, 'boq_templates', ['kind' => 'scope']))->toBe(3)->and(json_decode($this->overLimitNotice()->deleted, true))->toBe(['boqs' => 1]);
        match ($change) {
            'paid' => $this->planState($this->tenant, 'paid'),
            'left alone' => app(FreeLimitCountdown::class)->exempt($this->tenant, true),
            'longer' => app(FreeLimitCountdown::class)->extend($this->tenant, 10),
            'off' => $this->overLimitRule(FreeLimitRules::OFF),
            'goes on' => null,
        };
        expect(app(OldDataCleanup::class)->run($this->tenant, 0.0)['deleted'])->toBe($change === 'goes on' ? ['boqs' => 1] : []);
        $this->followOverLimit();
        $left = DB::table('boq_templates')->where('tenant_id', $this->tenant)->where('kind', 'scope')->orderBy('id')->pluck('id')->all();
        expect($left)->toBe(array_slice($boqs, $change === 'goes on' ? 3 : 1));
        if ($change === 'paid') {
            expect($this->overLimitMails('pending'))->toBe(['over-limit-deleted'])->and(json_decode((string) DB::table('saas_email_outbox')->where('tenant_id', $this->tenant)->where('template', 'over-limit-deleted')->value('bindings'), true)['deleted'])->toBe('1 BOQ')
                ->and($this->overLimitNotice()->started_at)->toBeNull();
        }
    })->with(['paid', 'left alone', 'longer', 'off', 'goes on']);

    it('is never anything of another company', function () {
        $this->plainBoqs(3);
        $other = Desk::studio($this);
        $this->sellOnly($this->free, $this->paid, $other['fixture']['plan']);
        $theirs = $this->plainBoqs(5, $other);
        $this->planState($this->tenant, 'over long ago');
        $this->planState($other['tenant'], 'over long ago');
        ($this->reachDate)();
        expect($this->followOverLimit())->toBe(['following' => 2, 'stopped' => 0, 'cleaned' => 1]);
        expect(DB::table('boq_templates')->where('tenant_id', $other['tenant'])->where('kind', 'scope')->orderBy('id')->pluck('id')->all())->toBe($theirs)
            ->and($this->overLimitNotice($other['tenant'])->told_at)->toBeNull()->and($this->overLimitMails('pending', $other['tenant']))->toBe(['over-limit-deletion'])->and(fn () => app(TenantContext::class)->id())->toThrow(LogicException::class);
    });
});

describe('around it', function () {
    it('is in the hourly plan only while it is on, and shows on the page of the background jobs', function () {
        $event = collect(app(Schedule::class)->events())->first(fn ($event): bool => str_contains((string) $event->command, 'plans:over-limit'));
        expect($event)->not->toBeNull()->and($event->expression)->toBe('47 * * * *')->and($event->filtersPass(app()))->toBeFalse();
        $this->overLimitRule(FreeLimitRules::REMIND);
        expect($event->filtersPass(app()))->toBeTrue();
        $this->artisan('plans:over-limit')->assertSuccessful()->expectsOutputToContain('Above the Free limit: 0');
    });

    it('does nothing on a database without the update', function () {
        $this->plainBoqs(3);
        $this->planState($this->tenant, 'over long ago');
        Schema::partialMock()->shouldReceive('hasTable')->with(FreeLimitRules::TABLE)->andReturnFalse();
        expect(FreeLimitRules::available())->toBeFalse()->and($this->followOverLimit()['following'])->toBe(0);
        app(FreeLimitCountdown::class)->restart();
        app(TenantContext::class)->set($this->tenant);
        expect(app(FreeLimitCountdown::class)->current())->toBeNull();
    });

    it('reads damaged settings as off, and keeps the days within reason', function (array $saved, string $mode, int $days) {
        app(PlatformSettings::class)->change(FreeLimitRules::SECTION, fn (): array => $saved);
        expect(app(FreeLimitRules::class)->mode())->toBe($mode)->and(app(FreeLimitRules::class)->days())->toBe($days);
    })->with([
        'nothing saved' => [[], 'off', 14], 'an unknown word' => [['limit_mode' => 'wipe', 'limit_days' => 'soon'], 'off', 14], 'too short' => [['limit_mode' => 'delete', 'limit_days' => 0], 'delete', 7], 'too long' => [['limit_mode' => 'delete', 'limit_days' => 900], 'delete', 90],
    ]);

    it('goes with the company when it is deleted', function () {
        $this->plainBoqs(3);
        $this->planState($this->tenant, 'over long ago');
        $this->overLimitRule(FreeLimitRules::DELETE);
        $this->followOverLimit();
        expect($this->overLimitNotice())->not->toBeNull();
        $this->signIntoPanel($this->admin);
        $tenant = DB::table('tenants')->where('id', $this->tenant)->first();
        $this->deleteJson('http://admin.atelier.test/companies/'.$tenant->public_id, ['request_key' => (string) Str::uuid(), 'revision' => $tenant->revision, 'admin_password' => 'acceptance-test-passphrase'])->assertSuccessful();
        expect(DB::table('tenants')->where('id', $this->tenant)->exists())->toBeFalse()->and($this->overLimitNotice())->toBeNull();
    });
});
