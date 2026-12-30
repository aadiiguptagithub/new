<?php

use App\Domain\Entitlements\Models\Plan;
use App\Domain\Entitlements\Models\PlanVersion;
use App\Domain\Identity\Models\PlatformUser;
use App\Domain\Platform\Actions\PlatformSettings;
use App\Domain\Platform\Actions\RecordPlatformAudit;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\PlanCatalogue;

uses(DatabaseTransactions::class, PlanCatalogue::class);

function publishWebsitePlan(string $name, int $monthlyMinor, int $annualMinor, int $seats = 5): PlanVersion
{
    $owner = PlatformUser::factory()->create(['role' => 'owner']);

    $plan = new Plan;
    $plan->code = 'web-'.Str::lower((string) Str::ulid());
    $plan->name = $name;
    $plan->status = 'draft';
    $plan->created_by = $owner->id;
    $plan->save();

    $version = new PlanVersion;
    $version->plan_id = $plan->id;
    $version->version = 1;
    $version->name = $name;
    $version->description = $name.' description';
    $version->currency = 'INR';
    $version->monthly_amount_minor = $monthlyMinor;
    $version->annual_amount_minor = $annualMinor;
    $version->seat_limit = $seats;
    $version->project_limit = 10;
    $version->storage_limit_bytes = 1073741824;
    $version->meta_integration = true;
    $version->created_by = $owner->id;
    $version->save();

    $plan->latest_version_id = $version->id;
    $plan->published_version_id = $version->id;
    $plan->status = 'published';
    $plan->save();

    return $version->refresh();
}

test('the public website has four fixed pages and the software list, and hands accounts to the user panel', function () {
    $site = 'http://www.atelier.test';

    foreach (['/' => 'Home', '/features' => 'Features', '/integrations' => 'Integrations', '/pricing' => 'Pricing', '/software' => 'Software'] as $path => $label) {
        $this->get($site.$path)
            ->assertOk()
            ->assertSee($label)
            ->assertSee(' | SmoothSales</title>', false)
            ->assertSee('site/images/branding/logo.jpg', false)
            ->assertSee($site.'/software/interior-design-crm#sign-in', false)
            ->assertSee($site.'/sign-up', false)
            ->assertSee('data-ws-lead-form', false)
            ->assertHeader('Referrer-Policy', 'same-origin')
            ->assertDontSee('__next', false)
            ->assertDontSee('data-reactroot', false)
            ->assertDontSee(' style="', false);
    }

    // Pages of the original design that were not asked for do not exist.
    foreach (['/about', '/blog', '/contact-us', '/partners', '/careers', '/privacy', '/terms', '/login', '/dashboard'] as $path) {
        $this->get($site.$path)->assertNotFound();
    }

    $this->get($site.'/plans')->assertRedirect($site.'/pricing')->assertStatus(301);
    $this->get($site.'/sign-in')->assertRedirect('http://app.atelier.test/login');
    $this->get($site.'/register')->assertRedirect('http://app.atelier.test/register');
    // Without a chosen plan the visitor first picks the software.
    $this->get($site.'/sign-up')->assertRedirect($site.'/software');
    $this->get($site.'/sign-up?plan=abc&cycle=annual')->assertRedirect('http://app.atelier.test/register?plan=abc&cycle=annual');
});

test('the website keeps its own brand while contact details come from SaaS Admin', function () {
    $owner = PlatformUser::factory()->create(['role' => 'owner']);
    $settings = app(PlatformSettings::class);
    $audit = app(RecordPlatformAudit::class);

    $settings->update('branding', $settings->display('branding')['revision'], [
        'brand_name' => 'Nimbus Studio CRM',
        'title_suffix' => 'Nimbus Studio CRM',
        'privacy_url' => 'https://nimbus.example.test/privacy',
        'legal_url' => 'http://insecure.example.test/terms',
    ], $owner->id, $audit);
    $settings->update('website', $settings->display('website')['revision'], [
        'site_title' => 'Lead Desk For Design Studios',
        'meta_description' => 'One place for every enquiry.',
        'footer_note' => 'Made for busy design teams.',
        'company_name' => 'Nimbus Studio Private Limited',
        'address' => "14 Canal Road\nPune 411001",
        'contact_email' => 'hello@nimbus.example.test',
        'contact_phone' => '98200 11223',
        'whatsapp_number' => '+91 98200 44556',
    ], $owner->id, $audit);

    foreach (['website.home', 'website.features', 'website.integrations', 'website.pricing', 'website.software'] as $name) {
        $this->get(route($name))
            ->assertOk()
            ->assertSee(' | SmoothSales</title>', false)
            ->assertDontSee('Nimbus Studio CRM')
            ->assertSee('Made for busy design teams.')
            ->assertSee('Nimbus Studio Private Limited')
            ->assertSee('14 Canal Road')
            ->assertSee('Pune 411001')
            ->assertSee('mailto:hello@nimbus.example.test', false)
            ->assertSee('tel:+919820011223', false)
            ->assertSee('https://wa.me/919820044556?text=', false)
            ->assertSee('https://nimbus.example.test/privacy', false)
            ->assertDontSee('insecure.example.test');
    }

    $this->get(route('website.home'))
        ->assertSee('<title>Lead Desk For Design Studios | SmoothSales</title>', false)
        ->assertSee('content="One place for every enquiry."', false);

    // Nothing saved: the design's own texts and contact details are shown.
    DB::table('platform_settings')->whereIn('section', ['website', 'general', 'branding'])->delete();
    $this->get(route('website.home'))
        ->assertOk()
        ->assertSee('<title>Sales CRM &amp; WhatsApp Lead Management | SmoothSales</title>', false)
        ->assertSee('SmoothSales Technologies Pvt Ltd')
        ->assertSee('href="tel:+919711298017"', false)
        ->assertSee('https://wa.me/919711298017?text=', false);

    // Emptied on purpose: no dead Call, WhatsApp or email buttons.
    $settings->update('website', $settings->display('website')['revision'], [
        'site_title' => '', 'contact_email' => '', 'contact_phone' => '', 'whatsapp_number' => '', 'address' => '',
    ], $owner->id, $audit);
    $this->get(route('website.home'))
        ->assertOk()
        ->assertSee('Sales CRM &amp; WhatsApp Lead Management', false)
        ->assertDontSee('wa.me/', false)
        ->assertDontSee('href="tel:', false)
        ->assertDontSee('href="mailto:', false)
        ->assertDontSee('Dwarka Mor');
});

test('the interior page shows the plans published in SaaS Admin, the home page none and the pricing page its own', function () {
    $free = publishWebsitePlan('Zeta Free Desk', 0, 0, 2);
    $paid = publishWebsitePlan('Zeta Growth Desk', 123400, 1234500, 7);

    $draft = new Plan;
    $draft->code = 'web-'.Str::lower((string) Str::ulid());
    $draft->name = 'Zeta Hidden Draft';
    $draft->status = 'draft';
    $draft->created_by = PlatformUser::factory()->create(['role' => 'owner'])->id;
    $draft->save();

    $this->get(route('website.software.show', 'interior-design-crm'))
        ->assertOk()
        ->assertSee('Zeta Free Desk')
        ->assertSee('Start Free')
        ->assertSee('Zeta Growth Desk')
        ->assertSee('7 Users')
        ->assertSee('₹1,234')
        ->assertSee('12,345')
        ->assertSee('per month')
        ->assertSee('data-ws-cycle="annual"', false)
        ->assertSee(e(route('website.sign-up', ['plan' => $paid->public_id, 'cycle' => 'monthly'])), false)
        ->assertSee(e(route('website.sign-up', ['plan' => $free->public_id, 'cycle' => 'monthly'])), false)
        ->assertDontSee('Zeta Hidden Draft');

    $this->get(route('website.home'))->assertOk()->assertDontSee('Zeta Growth Desk')->assertDontSee('₹7,999')->assertDontSee('₹22,999');
    $this->get(route('website.pricing'))->assertOk()->assertDontSee('Zeta Growth Desk')->assertSee('₹7,999')->assertSee('₹22,999');

    // The plan link carries the choice through to registration on the user panel.
    $this->get(route('website.sign-up', ['plan' => $paid->public_id, 'cycle' => 'annual']))
        ->assertRedirect(route('workspace.register', ['plan' => $paid->public_id, 'cycle' => 'annual']));
});

test('the website contact form saves a lead for SaaS Admin', function () {
    $url = route('website.contact');
    $phone = '98'.random_int(10000000, 99999999);

    $this->postJson($url, [
        'name' => 'Riya Kapoor',
        'phone' => $phone,
        'email' => 'Riya.Kapoor@Example.test',
        'industry' => 'Healthcare & Clinics',
        'team_size' => '11 - 50 Reps (500 - 3,000 leads/mo)',
        'source' => 'quote',
        'page' => 'pricing',
    ])->assertCreated()->assertJsonPath('message', 'Thank you. Our team will contact you shortly.');

    $lead = DB::table('website_leads')->where('phone', '+91 '.$phone)->first();
    expect($lead)->not->toBeNull()
        ->and($lead->name)->toBe('Riya Kapoor')
        ->and($lead->email)->toBe('riya.kapoor@example.test')
        ->and($lead->industry)->toBe('Healthcare & Clinics')
        ->and($lead->source)->toBe('quote')
        ->and($lead->page)->toBe('pricing')
        ->and($lead->status)->toBe('new')
        ->and(Str::isUlid($lead->public_id))->toBeTrue();

    // The same number again within a few minutes stays one enquiry.
    $this->postJson($url, ['name' => 'Riya Kapoor', 'phone' => $phone])->assertCreated();
    expect(DB::table('website_leads')->where('phone', '+91 '.$phone)->count())->toBe(1);

    // After the window it is a new enquiry.
    $this->travel(11)->minutes();
    $this->postJson($url, ['name' => 'Riya Kapoor', 'phone' => $phone])->assertCreated();
    expect(DB::table('website_leads')->where('phone', '+91 '.$phone)->count())->toBe(2);
    $this->travelBack();

    // Another software from the same number is a new enquiry, the same one again is not.
    foreach (['School & Admissions CRM', 'School & Admissions CRM', 'Real Estate Sales CRM'] as $interest) {
        $this->postJson($url, ['name' => 'Riya Kapoor', 'phone' => $phone, 'interest' => $interest, 'page' => 'software'])->assertCreated();
    }
    expect(DB::table('website_leads')->where('phone', '+91 '.$phone)->whereNotNull('interest')->orderBy('id')->pluck('interest')->all())
        ->toBe(['School & Admissions CRM', 'Real Estate Sales CRM']);

    // A browser without JavaScript is sent back to the page it came from with a thank-you note.
    $plainPhone = '97'.random_int(10000000, 99999999);
    $plain = $this->post($url, ['name' => 'Arjun Nair', 'phone' => $plainPhone, 'page' => 'features']);
    $plain->assertRedirect(route('website.features'));
    $this->withCookie('atelier_website_session', $plain->getCookie('atelier_website_session')->getValue())
        ->get(route('website.features'))
        ->assertOk()
        ->assertSee('Thank you. Our team will contact you shortly.');
    expect(DB::table('website_leads')->where('phone', '+91 '.$plainPhone)->value('source'))->toBe('demo');
});

test('the website contact form rejects bad input and ignores scripted submissions', function () {
    $url = route('website.contact');
    $before = DB::table('website_leads')->count();

    $this->postJson($url, ['name' => '', 'phone' => '9820011223'])->assertUnprocessable()->assertJsonValidationErrors('name');
    $this->postJson($url, ['name' => 'Short Phone', 'phone' => '12345'])->assertUnprocessable()->assertJsonValidationErrors('phone');
    $this->postJson($url, ['name' => 'Spaced Phone', 'phone' => '1 2 3 4 5 6 7 8'])->assertUnprocessable()->assertJsonValidationErrors('phone');
    $this->postJson($url, ['name' => 'Letters', 'phone' => 'call me maybe'])->assertUnprocessable()->assertJsonValidationErrors('phone');
    $this->postJson($url, ['name' => '<script>alert(1)</script>', 'phone' => '9820011223'])->assertUnprocessable()->assertJsonValidationErrors('name');
    $this->postJson($url, ['name' => 'Bad Email', 'phone' => '9820011223', 'email' => 'not-an-email'])->assertUnprocessable()->assertJsonValidationErrors('email');
    $this->postJson($url, ['name' => 'Bad Industry', 'phone' => '9820011223', 'industry' => 'Made Up'])->assertUnprocessable()->assertJsonValidationErrors('industry');
    $this->postJson($url, ['name' => 'Bad Page', 'phone' => '9820011223', 'page' => 'admin'])->assertUnprocessable()->assertJsonValidationErrors('page');

    // The hidden field is filled only by scripts: they get the usual answer and nothing is kept.
    $this->postJson($url, ['name' => 'Spam Bot', 'phone' => '9820011223', 'website' => 'https://spam.example.test'])->assertCreated();

    expect(DB::table('website_leads')->count())->toBe($before);
    // Typing the address opens the form on the home page.
    $this->get($url)->assertRedirectContains('#contact');
});

test('SaaS Admin owner sees website leads, filters them and marks them contacted', function () {
    $this->planActor();
    $this->withCredentials();
    $admin = 'http://admin.atelier.test';

    $make = fn (string $name, string $phone, string $status): string => tap((string) Str::ulid(), fn (string $id) => DB::table('website_leads')->insert([
        'public_id' => $id, 'name' => $name, 'phone' => $phone, 'email' => Str::slug($name).'@example.test',
        'industry' => 'Education & EdTech', 'team_size' => '1 - 10 Reps (< 500 leads/mo)',
        'source' => 'demo', 'page' => 'home', 'status' => $status, 'created_at' => now(), 'updated_at' => now(),
    ]));
    $fresh = $make('Zoya Fresh Lead', '+91 9000011111', 'new');
    $make('Zubin Closed Lead', '+91 9000022222', 'closed');

    $this->get($admin.'/')->assertOk()->assertSee('Website leads');

    $this->get($admin.'/website-leads')
        ->assertOk()
        ->assertSee('Website leads')
        ->assertSee('Zoya Fresh Lead')
        ->assertSee('+91 9000011111')
        ->assertSee('Education &amp; EdTech', false)
        ->assertSee('Zubin Closed Lead');

    $this->get($admin.'/website-leads?status=closed')->assertOk()->assertSee('Zubin Closed Lead')->assertDontSee('Zoya Fresh Lead');
    $this->get($admin.'/website-leads?q=9000011111')->assertOk()->assertSee('Zoya Fresh Lead')->assertDontSee('Zubin Closed Lead');
    $this->get($admin.'/website-leads?status=lost')->assertStatus(302);

    // Saving returns to the leads list itself, never to whatever page the browser loaded last.
    $this->patch($admin.'/website-leads/'.$fresh, ['status' => 'contacted'])
        ->assertRedirect($admin.'/website-leads');
    expect(DB::table('website_leads')->where('public_id', $fresh)->value('status'))->toBe('contacted');
    $this->assertDatabaseHas('platform_audit_events', ['action' => 'website-lead.status', 'subject' => $fresh]);

    $this->patch($admin.'/website-leads/'.$fresh, ['status' => 'closed', 'return_q' => 'Zoya', 'return_status' => 'contacted', 'return_page' => 2])
        ->assertRedirect($admin.'/website-leads?q=Zoya&status=contacted&page=2');
    expect(DB::table('website_leads')->where('public_id', $fresh)->value('status'))->toBe('closed');

    $this->patchJson($admin.'/website-leads/'.$fresh, ['status' => 'deleted'])->assertUnprocessable();
    $this->patchJson($admin.'/website-leads/'.Str::ulid(), ['status' => 'closed'])->assertNotFound();
    $this->patchJson($admin.'/website-leads/not-a-ulid', ['status' => 'closed'])->assertNotFound();

    // Leads are not reachable from the user panel or the public website.
    $this->get('http://app.atelier.test/website-leads')->assertNotFound();
    $this->get('http://www.atelier.test/website-leads')->assertNotFound();
});

test('website leads are for the SaaS Admin owner only', function (string $role) {
    $this->planActor($role);
    $this->withCredentials();
    $id = (string) Str::ulid();
    DB::table('website_leads')->insert(['public_id' => $id, 'name' => 'Private Lead', 'phone' => '+91 9000033333',
        'source' => 'demo', 'status' => 'new', 'created_at' => now(), 'updated_at' => now()]);

    $this->get('http://admin.atelier.test/website-leads')->assertForbidden();
    $this->patchJson('http://admin.atelier.test/website-leads/'.$id, ['status' => 'closed'])->assertForbidden();
    $this->get('http://admin.atelier.test/')->assertOk()->assertDontSee('Website leads');
    expect(DB::table('website_leads')->where('public_id', $id)->value('status'))->toBe('new');
})->with(['finance', 'support', 'operations']);

test('website leads need a signed-in SaaS Admin', function () {
    $this->get('http://admin.atelier.test/website-leads')->assertRedirect('http://admin.atelier.test/login');
});

test('website settings keep only the fields SaaS Admin can edit', function () {
    $actor = $this->planActor();
    $this->withCredentials();
    $admin = 'http://admin.atelier.test/settings/website';
    $settings = app(PlatformSettings::class);

    // Values left over from the old landing page editor.
    $settings->update('website', $settings->display('website')['revision'], [
        'website_theme' => 'emerald', 'hero_title' => 'Old hero', 'footer_note' => 'Old footer',
    ], $actor->id, app(RecordPlatformAudit::class));

    $this->get($admin)
        ->assertOk()
        ->assertSee('name="site_title"', false)
        ->assertSee('name="whatsapp_number"', false)
        ->assertSee('name="admin_password"', false)
        ->assertDontSee('name="hero_title"', false)
        ->assertDontSee('name="website_theme"', false);

    $this->patch($admin, [
        'request_key' => (string) Str::uuid(),
        'revision' => (int) DB::table('platform_settings')->where('section', 'website')->value('revision'),
        'site_title' => 'Studio Lead Desk',
        'contact_phone' => '+91 98200 11223',
        'whatsapp_number' => '9820011223',
        'hero_title' => 'Should be ignored',
    ])->assertRedirect($admin);

    $saved = $settings->read('website');
    expect($saved['site_title'])->toBe('Studio Lead Desk')
        ->and($saved['contact_phone'])->toBe('+91 98200 11223')
        ->and($saved)->not->toHaveKey('hero_title')
        ->and($saved)->not->toHaveKey('website_theme')
        ->and(array_diff(array_keys($saved), array_keys(PlatformSettings::WEBSITE_FIELDS)))->toBe([]);

    $this->patchJson($admin, [
        'request_key' => (string) Str::uuid(),
        'revision' => (int) DB::table('platform_settings')->where('section', 'website')->value('revision'),
        'whatsapp_number' => 'whatsapp me',
        'contact_email' => 'nope',
    ])->assertUnprocessable()->assertJsonValidationErrors(['whatsapp_number', 'contact_email']);
});
