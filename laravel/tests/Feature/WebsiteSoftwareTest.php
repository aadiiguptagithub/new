<?php

use App\Domain\Platform\Models\SoftwareProduct;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\PlanCatalogue;

uses(DatabaseTransactions::class, PlanCatalogue::class);

const SOFTWARE_ADMIN = 'http://admin.atelier.test/software';

/** @param array<string, mixed> $overrides */
function softwarePayload(array $overrides = []): array
{
    return array_replace([
        'request_key' => (string) Str::uuid(),
        'name' => 'Clinic Desk',
        'slug' => '',
        'category' => 'Clinics',
        'icon' => 'group',
        'summary' => 'Appointments and follow-ups for clinics.',
        'hero_title' => 'Every appointment in one place.',
        'hero_accent' => 'No missed calls.',
        'hero_text' => 'Book, remind and follow up without a register.',
        'status' => 'published',
        'position' => 60,
        'pricing_source' => 'custom',
        'pricing_note' => 'Prices are without GST.',
        'login_mode' => 'link',
        'login_url' => 'https://clinic.example.test/login',
        'register_url' => '',
        'highlights' => [['value' => '24x7', 'label' => 'Online booking'], ['value' => '', 'label' => '']],
        'features' => [['icon' => 'group', 'title' => 'Appointment book', 'text' => 'Day and week view.', 'points' => "Reminders\n\nNo double booking"]],
        'plans' => [
            ['name' => 'Clinic Basic', 'users' => '2 Users', 'price' => '4999', 'tax' => '+ GST', 'period' => 'per year', 'features' => "Booking page\nReminders"],
            ['name' => 'Clinic Chain', 'users' => '', 'price' => 'Contact us', 'tax' => '', 'period' => '', 'popular' => '1', 'features' => ''],
        ],
        'faqs' => [['q' => 'Is there an app?', 'a' => 'It works in the phone browser.']],
    ], $overrides);
}

function softwareRecord(string $slug): ?SoftwareProduct
{
    return SoftwareProduct::query()->where('slug', $slug)->first();
}

const SOFTWARE_SITE = 'http://www.atelier.test';
const COMING_SOON_SLUGS = ['real-estate-crm', 'sales-crm', 'school-crm', 'whatsapp-automation'];

test('the website lists the ready software with prices and the others as coming soon', function (string $path) {
    $page = $this->get(SOFTWARE_SITE.$path)->assertOk()
        ->assertSee('Interior Design CRM')
        ->assertSee('/software/interior-design-crm', false)
        ->assertDontSee('/software/boq-software', false)
        ->assertDontSee('BOQ &amp; Quotation Software', false);
    foreach (COMING_SOON_SLUGS as $slug) {
        $page->assertSee(softwareRecord($slug)->name)->assertSee('/software/'.$slug, false);
    }
    expect(substr_count($page->getContent(), '<article class="sw-card is-soon">'))->toBe(4)
        ->and(substr_count($page->getContent(), 'class="sw-price"'))->toBeLessThanOrEqual(1)
        ->and(substr_count($page->getContent(), 'class="sw-foot-soon"'))->toBe(4);
})->with(['/', '/software']);

/** @return list<array{title: string, description: string, src: string, alt: string}> the slides of the product tour on the home page */
function tourSlides(string $html): array
{
    return preg_match('/data-showcase-slides="([^"]*)"/', $html, $match) === 1 ? json_decode(html_entity_decode($match[1], ENT_QUOTES), true, 512, JSON_THROW_ON_ERROR) : [];
}

test('the product tour has one picture for each software: the real screen or coming soon', function () {
    $html = $this->get(SOFTWARE_SITE.'/')->assertOk()->getContent();
    $pictures = ['interior-design-crm' => 'interior-boq', 'real-estate-crm' => 'soon-building', 'sales-crm' => 'soon-chart', 'school-crm' => 'soon-school', 'whatsapp-automation' => 'soon-message'];
    $slides = tourSlides($html);
    expect($slides)->toHaveCount(5);
    foreach (array_keys($pictures) as $i => $slug) {
        $product = softwareRecord($slug);
        $picture = 'site/images/software/'.$pictures[$slug].'.webp';
        expect($slides[$i]['title'])->toBe($product->name)
            ->and($slides[$i]['description'])->toBe($product->category)
            ->and($slides[$i]['src'])->toEndWith($picture)
            ->and($slides[$i]['alt'])->toBe($product->name.($product->isComingSoon() ? ' – coming soon' : ' screen'))
            ->and(is_file(public_path($picture)))->toBeTrue($picture.' is missing')
            ->and($html)->toContain('id="showcase-tab-'.$i.'"')->toContain('id="showcase-panel-'.$i.'"');
    }
    // The old pictures showed a CRM that is not for sale yet.
    expect($html)->not->toContain('site/images/showcase/');
});

test('the coming-soon picture follows the icon and gives way to the real screen', function (string $icon, string $picture) {
    $product = softwareRecord('sales-crm');
    $product->forceFill(['icon' => $icon, 'image_path' => 'site/images/dashboard/crm-dashboard-hero-v2.webp'])->save();
    $slide = fn (): ?array => collect(tourSlides($this->get(SOFTWARE_SITE.'/')->assertOk()->getContent()))->firstWhere('title', $product->name);

    expect($slide()['src'])->toEndWith('site/images/software/'.$picture.'.webp')
        ->and(is_file(public_path('site/images/software/'.$picture.'.webp')))->toBeTrue();
    $product->forceFill(['status' => 'published'])->save();
    expect($slide()['src'])->toEndWith('site/images/dashboard/crm-dashboard-hero-v2.webp')
        ->and($slide()['alt'])->toBe('Sales CRM screen');
    // Ready, but no picture uploaded yet: left out instead of an empty laptop.
    $product->forceFill(['image_path' => null])->save();
    expect($slide())->toBeNull();
    $product->forceFill(['status' => 'hidden'])->save();
    expect($slide())->toBeNull();
})->with([['building', 'soon-building'], ['chart', 'soon-chart'], ['school', 'soon-school'], ['message', 'soon-message'], ['home', 'soon-general'], ['package', 'soon-general']]);

test('the product tour works with any number of software', function (array $shown, bool $section, bool $controls) {
    SoftwareProduct::query()->whereNotIn('slug', $shown)->update(['status' => 'hidden']);
    $html = $this->get(SOFTWARE_SITE.'/')->assertOk()->getContent();
    expect(tourSlides($html))->toHaveCount(count($shown))
        ->and(str_contains($html, 'id="product-showcase"'))->toBe($section)
        ->and(str_contains($html, 'data-showcase-tab='))->toBe($controls)
        ->and(substr_count($html, 'data-showcase-preview='))->toBe($controls ? 2 : 0);
})->with([
    'none' => [[], false, false],
    'only the ready one' => [['interior-design-crm'], true, false],
    'only one coming soon' => [['school-crm'], true, false],
    'two' => [['interior-design-crm', 'school-crm'], true, true],
    'three' => [['interior-design-crm', 'school-crm', 'sales-crm'], true, true],
]);

test('the home page has no plan prices, each software keeps its own', function () {
    $home = $this->get(SOFTWARE_SITE.'/')->assertOk()
        ->assertDontSee('Choose the plan')
        ->assertDontSee('Get a Custom Quote')
        ->assertDontSee('pricing-split-section', false);
    foreach (softwareRecord('sales-crm')->plans as $plan) {
        $home->assertDontSee($plan['price']);
    }
    $this->get(SOFTWARE_SITE.'/software/interior-design-crm')->assertOk()->assertSee('Choose the plan');
});

test('the interior page shows its features, app pictures, prices, sign-in and sign-up', function () {
    $product = softwareRecord('interior-design-crm');
    $page = $this->get(SOFTWARE_SITE.'/software/interior-design-crm')
        ->assertOk()
        ->assertSee($product->hero_title)
        ->assertSee('id="how-it-works"', false)
        ->assertSee('id="pricing"', false)
        ->assertSee('id="sign-in"', false)
        ->assertSee('http://app.atelier.test/login', false)
        ->assertSee('http://app.atelier.test/register', false)
        ->assertDontSee(' style="', false);
    foreach ($product->features as $feature) {
        $page->assertSee($feature['title']);
    }

    preg_match_all('~/(site/images/software/[a-z0-9-]+\.webp)"~', $page->getContent(), $pictures);
    expect(array_unique($pictures[1]))->toHaveCount(9);
    foreach ($pictures[1] as $picture) {
        expect(is_file(public_path($picture)))->toBeTrue($picture.' is missing');
    }
});

test('a coming-soon page has the name and the number form, but no prices, sign-in or sign-up', function (string $slug) {
    $product = softwareRecord($slug);
    // Even an address saved early in SaaS Admin does not show before the software is opened.
    $product->forceFill(['login_mode' => 'link', 'login_url' => 'https://early.example.test/login', 'register_url' => 'https://early.example.test/register'])->save();

    $page = $this->get(SOFTWARE_SITE.'/software/'.$slug)->assertOk()
        ->assertSee($product->name)
        ->assertSee('is coming soon.')
        ->assertSee('data-ws-interest="'.e($product->name).' – coming soon"', false)
        ->assertSee('/software/interior-design-crm', false)
        ->assertDontSee('early.example.test', false)
        ->assertDontSee('id="pricing"', false)
        ->assertDontSee('id="sign-in"', false)
        ->assertDontSee(' style="', false);
    foreach ($product->plans as $plan) {
        $page->assertDontSee($plan['price']);
    }
    $this->get(SOFTWARE_SITE.'/software')->assertDontSee('early.example.test', false);

    // Opened for sale: the whole page is there.
    $product->forceFill(['status' => 'published'])->save();
    $this->get(SOFTWARE_SITE.'/software/'.$slug)->assertOk()
        ->assertSee($product->hero_title)
        ->assertSee($product->plans[0]['price'])
        ->assertSee('https://early.example.test/login', false)
        ->assertSee('https://early.example.test/register', false)
        ->assertDontSee('is coming soon.');
})->with(COMING_SOON_SLUGS);

test('the old address of the interior page leads to the new one, an unknown one does not exist', function () {
    $this->get(SOFTWARE_SITE.'/software/boq-software')->assertStatus(301)->assertRedirect(SOFTWARE_SITE.'/software/interior-design-crm');
    $this->get(SOFTWARE_SITE.'/software/not-there')->assertNotFound();
    $this->get(SOFTWARE_SITE.'/software-image/software-missing.png')->assertNotFound();
});

test('the website works with no software ready, only coming-soon ones, or none at all', function (string $ready, string $others) {
    SoftwareProduct::query()->where('slug', 'interior-design-crm')->update(['status' => $ready]);
    SoftwareProduct::query()->whereIn('slug', COMING_SOON_SLUGS)->update(['status' => $others]);

    foreach (['/', '/software', '/features', '/integrations', '/pricing'] as $path) {
        $this->get(SOFTWARE_SITE.$path)->assertOk();
    }
    foreach (['interior-design-crm' => $ready, 'school-crm' => $others] as $slug => $status) {
        $page = $this->get(SOFTWARE_SITE.'/software/'.$slug);
        $status === 'hidden' ? $page->assertNotFound() : $page->assertOk();
        $status === 'coming_soon' ? $page->assertSee('is coming soon.') : $page->assertDontSee('is coming soon.');
    }
    // The header's sign-in always reaches the user panel, through the ready page or directly.
    $this->get(SOFTWARE_SITE.'/')->assertSee($ready === 'published' ? '/software/interior-design-crm#sign-in' : SOFTWARE_SITE.'/sign-in', false);
})->with([
    'all ready' => ['published', 'published'],
    'only the others soon' => ['published', 'coming_soon'],
    'interior soon too' => ['coming_soon', 'coming_soon'],
    'interior soon, others ready' => ['coming_soon', 'published'],
    'interior hidden' => ['hidden', 'coming_soon'],
    'others hidden' => ['published', 'hidden'],
    'nothing on the website' => ['hidden', 'hidden'],
]);

test('a hidden software leaves the website and nothing links to it', function () {
    softwareRecord('interior-design-crm')->forceFill(['status' => 'hidden'])->save();
    softwareRecord('school-crm')->forceFill(['status' => 'hidden'])->save();

    foreach (['/', '/software', '/software/sales-crm', '/pricing'] as $path) {
        $this->get('http://www.atelier.test'.$path)
            ->assertOk()
            ->assertDontSee('/software/interior-design-crm', false)
            ->assertDontSee('/software/school-crm', false);
    }
    $this->get('http://www.atelier.test/software/interior-design-crm')->assertNotFound();
    // The sign-in link of the header still reaches the user panel.
    $this->get('http://www.atelier.test/')->assertSee('http://www.atelier.test/sign-in', false);
});

test('SaaS Admin adds, edits, hides and deletes a software page', function () {
    $this->planActor();
    $this->withCredentials();

    $this->get(SOFTWARE_ADMIN)->assertOk()->assertSee('Website software')->assertSee('Interior Design CRM')->assertSee('Coming soon');
    $this->get(SOFTWARE_ADMIN.'/new')->assertOk()->assertSee('name="hero_title"', false);

    $payload = softwarePayload(['image_file' => UploadedFile::fake()->image('clinic.png', 900, 600)]);
    $this->post(SOFTWARE_ADMIN, $payload)->assertRedirect(SOFTWARE_ADMIN.'/clinic-desk');
    // Sending the same form twice does not add a second page.
    $this->post(SOFTWARE_ADMIN, ['image_file' => UploadedFile::fake()->image('clinic.png', 900, 600)] + $payload)->assertRedirect(SOFTWARE_ADMIN.'/new');
    expect(SoftwareProduct::query()->where('name', 'Clinic Desk')->count())->toBe(1);

    $product = softwareRecord('clinic-desk');
    expect($product->highlights)->toHaveCount(1)
        ->and($product->features[0]['points'])->toBe(['Reminders', 'No double booking'])
        ->and($product->plans[0]['price'])->toBe('₹4,999')
        ->and($product->plans[1]['popular'])->toBeTrue()
        ->and(is_file(storage_path('app/software/'.$product->image_path)))->toBeTrue();

    $this->get(SOFTWARE_ADMIN.'/clinic-desk')->assertOk()->assertSee('Appointment book');
    $this->get(SOFTWARE_ADMIN.'/image/'.$product->image_path)->assertOk();
    $this->get('http://www.atelier.test/software-image/'.$product->image_path)->assertOk();
    $this->get('http://www.atelier.test/software/clinic-desk')
        ->assertOk()
        ->assertSee('Every appointment in one place.')
        ->assertSee('₹4,999')
        ->assertSee('Is there an app?')
        ->assertSee('https://clinic.example.test/login', false)
        ->assertSee($product->image_path, false);
    $this->get('http://www.atelier.test/software')->assertSee('From ₹4,999 per year');

    $image = $product->image_path;
    $this->patch(SOFTWARE_ADMIN.'/clinic-desk', softwarePayload(['name' => 'Clinic Desk Pro', 'slug' => 'clinic-pro', 'revision' => $product->revision, 'remove_image' => '1']))
        ->assertRedirect(SOFTWARE_ADMIN.'/clinic-pro');
    expect(softwareRecord('clinic-desk'))->toBeNull()
        ->and(softwareRecord('clinic-pro')->name)->toBe('Clinic Desk Pro')
        ->and(softwareRecord('clinic-pro')->image_path)->toBeNull();

    // An old window cannot overwrite the newer text.
    $this->patchJson(SOFTWARE_ADMIN.'/clinic-pro', softwarePayload(['name' => 'Old Window', 'slug' => 'clinic-pro', 'revision' => $product->revision]))->assertStatus(409);
    expect(softwareRecord('clinic-pro')->name)->toBe('Clinic Desk Pro');

    $this->patch(SOFTWARE_ADMIN.'/clinic-pro/status', ['status' => 'hidden'])->assertRedirect(SOFTWARE_ADMIN);
    $this->get('http://www.atelier.test/software/clinic-pro')->assertNotFound();

    $this->delete(SOFTWARE_ADMIN.'/clinic-pro')->assertRedirect(SOFTWARE_ADMIN);
    expect(softwareRecord('clinic-pro'))->toBeNull();
    foreach (['software.created', 'software.updated', 'software.status', 'software.deleted'] as $action) {
        $this->assertDatabaseHas('platform_audit_events', ['action' => $action, 'subject' => $product->public_id]);
    }
    @unlink(storage_path('app/software/'.$image));
});

test('the software form points at the row that needs attention', function () {
    $this->planActor();
    $this->withCredentials();

    $this->postJson(SOFTWARE_ADMIN, softwarePayload([
        'name' => '', 'slug' => 'new', 'hero_text' => 'Text with <b>tags</b>', 'login_url' => '',
        'plans' => [['name' => '', 'price' => ''], ['name' => 'Only a name', 'price' => '']],
        'faqs' => [['q' => 'No answer?', 'a' => '']],
        'image_file' => UploadedFile::fake()->create('notes.pdf', 20, 'application/pdf'),
    ]))->assertUnprocessable()->assertJsonValidationErrors(['name', 'slug', 'hero_text', 'login_url', 'plans.0.price', 'faqs.0.a', 'image_file']);

    $this->postJson(SOFTWARE_ADMIN, softwarePayload(['name' => 'Another Interior CRM', 'slug' => 'interior-design-crm']))->assertUnprocessable()->assertJsonValidationErrors('slug');
    $this->postJson(SOFTWARE_ADMIN, softwarePayload(['login_url' => 'javascript:alert(1)']))->assertUnprocessable()->assertJsonValidationErrors('login_url');
    $this->postJson(SOFTWARE_ADMIN, softwarePayload(['features' => array_fill(0, 13, ['title' => 'Too many'])]))->assertUnprocessable()->assertJsonValidationErrors('features');
});

test('the two software pages the website depends on keep their address and cannot be deleted', function (string $slug) {
    $this->planActor();
    $this->withCredentials();
    $product = softwareRecord($slug);

    $this->deleteJson(SOFTWARE_ADMIN.'/'.$slug)->assertUnprocessable();
    $this->patch(SOFTWARE_ADMIN.'/'.$slug, softwarePayload(['name' => 'Renamed Software', 'slug' => 'moved-away', 'revision' => $product->revision]))
        ->assertRedirect(SOFTWARE_ADMIN.'/'.$slug);
    expect(softwareRecord($slug)->name)->toBe('Renamed Software')->and(softwareRecord('moved-away'))->toBeNull();
})->with(['interior-design-crm', 'sales-crm']);

test('the pricing page follows the Sales CRM prices saved in SaaS Admin', function () {
    $product = softwareRecord('sales-crm');
    $plans = $product->plans;
    $plans[0]['price'] = '₹8,499';
    $product->forceFill(['plans' => $plans])->save();

    $this->get(route('website.pricing'))->assertOk()->assertSee('₹8,499')->assertDontSee('₹7,999');
    $this->get(route('website.home'))->assertOk()->assertDontSee('₹8,499')->assertDontSee('₹7,999');

    // Hidden from the list, the Pricing page still has its prices.
    $product->forceFill(['status' => 'hidden'])->save();
    $this->get(route('website.pricing'))->assertOk()->assertSee('₹8,499');
});

test('website software is for the SaaS Admin owner only', function (string $role) {
    $this->planActor($role);
    $this->withCredentials();

    $this->get(SOFTWARE_ADMIN)->assertForbidden();
    $this->get(SOFTWARE_ADMIN.'/interior-design-crm')->assertForbidden();
    $this->postJson(SOFTWARE_ADMIN, softwarePayload())->assertForbidden();
    $this->patchJson(SOFTWARE_ADMIN.'/interior-design-crm/status', ['status' => 'hidden'])->assertForbidden();
    $this->patchJson(SOFTWARE_ADMIN.'/school-crm/status', ['status' => 'published'])->assertForbidden();
    $this->deleteJson(SOFTWARE_ADMIN.'/school-crm')->assertForbidden();
    expect(softwareRecord('interior-design-crm')->status)->toBe('published')->and(softwareRecord('school-crm')->status)->toBe('coming_soon');
    $this->get('http://admin.atelier.test/')->assertOk()->assertDontSee('Website software');
})->with(['finance', 'support', 'operations']);

test('an enquiry keeps the software it is about and SaaS Admin sees it', function () {
    $phone = '96'.random_int(10000000, 99999999);
    $this->postJson(route('website.contact'), ['name' => 'Meera Joshi', 'phone' => $phone, 'interest' => 'School & Admissions CRM – School CRM', 'page' => 'software'])->assertCreated();
    expect(DB::table('website_leads')->where('phone', '+91 '.$phone)->value('interest'))->toBe('School & Admissions CRM – School CRM');

    $this->planActor();
    $this->withCredentials();
    $this->get('http://admin.atelier.test/website-leads?q='.$phone)->assertOk()->assertSee('School &amp; Admissions CRM – School CRM', false);
});

test('SaaS Admin moves a software between live, coming soon and hidden', function (string $from, string $to, string $message, string $button) {
    $this->planActor();
    $this->withCredentials();
    softwareRecord('school-crm')->forceFill(['status' => $from])->save();
    $revision = softwareRecord('school-crm')->revision;

    $this->followingRedirects()->patch(SOFTWARE_ADMIN.'/school-crm/status', ['status' => $to])->assertOk()->assertSee($message);
    $product = softwareRecord('school-crm');
    expect($product->status)->toBe($to)->and($product->revision)->toBe($revision + ($from === $to ? 0 : 1));

    // The row's button always offers the next useful step, and the form knows the status.
    $row = Str::betweenFirst($this->get(SOFTWARE_ADMIN)->assertOk()->getContent(), '/software/school-crm</div>', '</tr>');
    expect($row)->toContain($button)->and(preg_match('~>\s*View\s*</a>~', $row))->toBe($to === 'hidden' ? 0 : 1);
    $this->get(SOFTWARE_ADMIN.'/school-crm')->assertOk()->assertSee('<option value="'.$to.'" selected>', false);
})->with([
    ['coming_soon', 'published', 'is on the website now.', 'Hide'],
    ['coming_soon', 'hidden', 'is hidden from the website.', 'Show'],
    ['published', 'coming_soon', 'is shown as coming soon now.', 'Open for sale'],
    ['published', 'hidden', 'is hidden from the website.', 'Show'],
    ['hidden', 'coming_soon', 'is shown as coming soon now.', 'Open for sale'],
    ['hidden', 'published', 'is on the website now.', 'Hide'],
    ['coming_soon', 'coming_soon', 'is shown as coming soon now.', 'Open for sale'],
]);

test('a status that does not exist is refused', function (mixed $status) {
    $this->planActor();
    $this->withCredentials();
    $this->patchJson(SOFTWARE_ADMIN.'/school-crm/status', ['status' => $status])->assertUnprocessable();
    $this->postJson(SOFTWARE_ADMIN, softwarePayload(['status' => $status]))->assertUnprocessable()->assertJsonValidationErrors('status');
    expect(softwareRecord('school-crm')->status)->toBe('coming_soon');
})->with([['draft'], [''], ['Published'], [['published']]]);

test('a software can be added as coming soon and shows no price on the list', function () {
    $this->planActor();
    $this->withCredentials();
    $this->post(SOFTWARE_ADMIN, softwarePayload(['status' => 'coming_soon']))->assertRedirect(SOFTWARE_ADMIN.'/clinic-desk');

    $this->get(SOFTWARE_SITE.'/software')->assertOk()->assertSee('Clinic Desk')->assertDontSee('4,999');
    $this->get(SOFTWARE_SITE.'/software/clinic-desk')->assertOk()->assertSee('is coming soon.')->assertDontSee('clinic.example.test', false);
});

test('the update names the interior software and keeps what SaaS Admin has written', function (array $before, array $after) {
    $page = softwareRecord('interior-design-crm');
    $page->forceFill($before + ['slug' => 'boq-software', 'name' => 'BOQ & Quotation Software', 'summary' => 'Old summary', 'hero_title' => 'Old title', 'image_path' => 'site/images/software/boq-software.webp', 'revision' => 1])->save();
    SoftwareProduct::query()->where('slug', 'school-crm')->update(['status' => 'hidden']);
    SoftwareProduct::query()->whereIn('slug', ['real-estate-crm', 'sales-crm'])->update(['status' => 'published']);
    $update = require database_path('migrations/2026_12_29_000001_name_the_interior_crm_and_mark_software_coming_soon.php');

    $update->up();
    $update->up();

    $page = softwareRecord('interior-design-crm');
    expect($page->only(array_keys($after)))->toBe($after)
        ->and($page->status)->toBe($before['status'] ?? 'published')
        ->and($page->revision)->toBe(($before['revision'] ?? 1) + 1)
        ->and(softwareRecord('boq-software'))->toBeNull()
        ->and(softwareRecord('real-estate-crm')->status)->toBe('coming_soon')
        ->and(softwareRecord('sales-crm')->status)->toBe('coming_soon')
        ->and(softwareRecord('school-crm')->status)->toBe('hidden');
})->with([
    'never edited' => [[], ['name' => 'Interior Design CRM', 'summary' => 'Enquiry, site visit, BOQ, quotation and project for interior studios. Your whole team works on the same lead, in one place.', 'image_path' => 'site/images/software/interior-boq.webp']],
    'text edited, old name' => [['revision' => 4], ['name' => 'Interior Design CRM', 'summary' => 'Old summary', 'image_path' => 'site/images/software/interior-boq.webp']],
    'own name and picture' => [['revision' => 3, 'name' => 'Studio Pro', 'image_path' => 'software-mine.png'], ['name' => 'Studio Pro', 'summary' => 'Old summary', 'image_path' => 'software-mine.png']],
    'hidden stays hidden' => [['status' => 'hidden'], ['name' => 'Interior Design CRM']],
]);
