<?php

use App\Domain\Crm\WidgetDesigns;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

test('widget design is published to the public form without changing its fields or earlier versions', function () {
    $owner = $this->entitlementFixture();
    $other = $this->entitlementFixture();
    $this->withCredentials();
    $this->signIntoPanel($owner['user']);
    $base = 'http://app.atelier.test';
    $definition = ['kind' => 'lead', 'title' => 'Interior enquiry', 'definition' => 'Project scope | textarea | required',
        'revision' => 0, 'theme' => 'orange', 'origins' => 'https://studio.example'];
    $form = $this->postJson($base.'/lead-forms', $definition)->assertOk()->json('data.id');
    $studio = $base.'/settings/widget-studio';
    $design = ['accent' => 'navy', 'theme' => 'light', 'layout' => 'split', 'font' => 'system',
        'intro' => 'Tell us about your rooms', 'button' => 'Send your brief', 'success' => 'Your brief is on its way', 'revision' => 1];
    $this->post($studio.'/'.$form, $design)->assertRedirect($studio.'?form='.$form);
    $this->get($studio.'?form='.$form)->assertOk()->assertSee('Send your brief');
    $public = 'http://forms.atelier.test/widget/'.$form;
    $this->get($public)->assertOk()->assertSee('Project scope')->assertSee('Send your brief')->assertSee('data-widget-accent="navy"', false);
    $this->get($public.'?submitted=1')->assertSee('Your brief is on its way');
    $this->resumeWorkspaceRequests();
    $this->postJson($studio.'/'.$form, $design)->assertConflict();

    $this->postJson($base.'/lead-forms/'.$form, array_replace($definition, ['revision' => 2, 'title' => 'Updated interior enquiry']))->assertOk();
    $this->get($public)->assertOk()->assertSee('Updated interior enquiry')->assertSee('Send your brief');
    $versions = DB::table('lead_form_versions')->where('tenant_id', $owner['tenant']->id)->orderBy('revision')->get();
    expect($versions)->toHaveCount(3)->and($versions[0]->appearance)->toBeNull()->and($versions[2]->appearance)->toBe($versions[1]->appearance);

    $this->resumeWorkspaceRequests();
    $this->signIntoPanel($other['user']);
    $this->get($studio.'?form='.$form)->assertNotFound();
    $this->postJson($studio.'/'.$form, $design)->assertNotFound();
});

test('all 10 website popup designs publish cleanly and serve the embeddable website header popup script with strict CORS origin checks', function () {
    $owner = $this->entitlementFixture();
    $this->withCredentials();
    $this->signIntoPanel($owner['user']);
    $base = 'http://app.atelier.test';

    $formId = $this->postJson($base.'/lead-forms', [
        'kind' => 'lead',
        'title' => 'Modular Kitchen Consultation',
        'definition' => 'Kitchen Layout | select | required | L-Shape, Parallel',
        'revision' => 0,
        'theme' => 'orange',
        'origins' => 'https://studio.example',
    ])->assertOk()->json('data.id');

    // Popup designer page is a pure 10-design preview gallery without form selection/publishing controls
    $this->get($base.'/lead-forms/popup-designer')
        ->assertOk()
        ->assertSee('Popup Form Designs')
        ->assertSee('10 Popup Designs')
        ->assertDontSee('data-ws-form-switcher', false)
        ->assertDontSee('Publish Popup Design');

    // Lead Forms page omits Questionnaires tab and allows selecting any of the 10 designs directly on form create/edit
    $this->get($base.'/lead-forms')
        ->assertOk()
        ->assertSee('Header Popup Code')
        ->assertSee('Select popup design (10 styles)')
        ->assertDontSee('Website domain & confirmation')
        ->assertDontSee('Allowed website domain(s)')
        ->assertDontSee('Meta Pixel ID')
        ->assertDontSee('>Questionnaires<', false);

    $createdWithDesign = $this->postJson($base.'/lead-forms', [
        'kind' => 'lead',
        'title' => 'Penthouse Design Enquiry',
        'definition' => 'Property Area | text | required',
        'revision' => 0,
        'theme' => 'orange',
        'design' => 'nordic-sage',
        'trigger_mode' => 'button',
        'font' => 'outfit',
        'origins' => 'https://studio.example',
    ])->assertOk()->json('data.id');

    $this->get('http://forms.atelier.test/widget/'.$createdWithDesign)
        ->assertOk()
        ->assertSee('data-widget-design="nordic-sage"', false)
        ->assertSee('data-widget-theme="light"', false);

    $this->resumeWorkspaceRequests();
    // Customizing per-design colors (including badge, heading, subtitle, label, input text, button & button text) saves cleanly
    $this->postJson($base.'/lead-forms/popup-designer/colors', [
        'design' => 'nordic-sage',
        'colors' => [
            'head_bg' => '#cffafe',
            'badge_ink' => '#0369a1',
            'head_ink' => '#a95151',
            'head_muted' => '#475569',
            'surface' => '#ecfeff',
            'label_ink' => '#1e3a8a',
            'ink' => '#083344',
            'accent' => '#0e7490',
            'btn_ink' => '#fef9c3',
            'border' => '#67e8f9',
        ],
    ])->assertOk()->assertJsonPath('saved', true);

    $this->get($base.'/lead-forms/popup-designer/palettes.css')
        ->assertOk()
        ->assertSee('--pw-accent: #0e7490;', false)
        ->assertSee('--pw-head-bg: #cffafe;', false)
        ->assertSee('--pw-head-ink: #a95151;', false)
        ->assertSee('--pw-head-muted: #475569;', false)
        ->assertSee('--pw-label-ink: #1e3a8a;', false)
        ->assertSee('--pw-ink: #083344;', false)
        ->assertSee('--pw-btn-ink: #fef9c3;', false);

    $this->get('http://forms.atelier.test/widget/'.$createdWithDesign)
        ->assertOk()
        ->assertSee('/palette.css', false);

    $this->get('http://forms.atelier.test/widget/'.$createdWithDesign.'/palette.css')
        ->assertOk()
        ->assertSee('--pw-accent: #0e7490;', false)
        ->assertSee('--pw-head-ink: #a95151;', false)
        ->assertSee('--pw-label-ink: #1e3a8a;', false);

    $customPopupJs = $this->get('http://forms.atelier.test/widget/'.$createdWithDesign.'/popup.js')->assertOk();
    expect($customPopupJs->getContent())->toContain('#0e7490')->toContain('#cffafe')->toContain('#a95151')->toContain('#1e3a8a')->toContain('#fef9c3');

    $this->resumeWorkspaceRequests();
    // Resetting restores factory default colors
    $this->postJson($base.'/lead-forms/popup-designer/colors', [
        'design' => 'nordic-sage',
        'reset' => true,
    ])->assertOk()->assertJsonPath('reset', true)->assertJsonPath('colors.accent', '#23534e');

    $rev = 1;
    foreach (WidgetDesigns::keys() as $designKey) {
        $this->resumeWorkspaceRequests();
        $this->post($base.'/lead-forms/popup-designer/'.$formId, [
            'revision' => $rev,
            'design' => $designKey,
            'font' => 'outfit',
            'trigger_mode' => 'button',
            'intro' => 'Book your free 3D design session',
            'button' => 'Book Free Consultation',
            'success' => 'Thank you! Our designer will call you.',
            'origins' => 'https://studio.example',
        ])->assertRedirect();
        $rev++;

        $this->get('http://forms.atelier.test/widget/'.$formId)
            ->assertOk()
            ->assertSee('data-widget-design="'.$designKey.'"', false);
    }

    // Website <head> popup.js script serves cleanly with cross-origin resource policy
    $popupJs = $this->get('http://forms.atelier.test/widget/'.$formId.'/popup.js')
        ->assertOk()
        ->assertHeader('Cross-Origin-Resource-Policy', 'cross-origin');
    expect($popupJs->getContent())
        ->toContain('attachShadow')
        ->toContain('data-atelier-popup')
        ->toContain('Modular Kitchen Consultation');

    // CORS preflight allows configured website origin and rejects unknown origins
    $this->call('OPTIONS', 'http://forms.atelier.test/widget/'.$formId, [], [], [], [
        'HTTP_ORIGIN' => 'https://studio.example',
    ])->assertNoContent()->assertHeader('Access-Control-Allow-Origin', 'https://studio.example');

    $this->call('OPTIONS', 'http://forms.atelier.test/widget/'.$formId, [], [], [], [
        'HTTP_ORIGIN' => 'https://unlisted.example',
    ])->assertForbidden();
});
