<?php

use App\Domain\Identity\Panel;
use App\Domain\Tenancy\ClientTheme;
use App\Domain\Tenancy\Models\Tenant;
use App\Models\User;
use App\Support\ThemeColor;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, PanelSession::class);

/** @return array{tenant: Tenant, user: User} */
function appearanceStudio(string $role = 'owner'): array
{
    $tenant = Tenant::create(['name' => 'Appearance fixture', 'slug' => 'appearance-'.Str::ulid()]);
    $user = User::factory()->create(['password' => 'acceptance-test-passphrase']);
    DB::table('memberships')->insert(['public_id' => (string) Str::ulid(), 'tenant_id' => $tenant->id, 'user_id' => $user->id, 'role' => $role, 'status' => 'active']);

    return compact('tenant', 'user');
}

test('company owner can save a preset and the workspace reloads the persisted theme', function (string $value) {
    $fixture = appearanceStudio();
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    $response = $this->get('http://app.atelier.test/settings/appearance')->assertOk()->assertSee('Save theme');
    $document = new DOMDocument;
    @$document->loadHTML($response->getContent());
    expect((new DOMXPath($document))->query('//input[@name="theme"]'))->toHaveCount(count(ClientTheme::cases()))
        ->and((new DOMXPath($document))->query('//input[@name="pattern"]'))->toHaveCount(0);

    $this->patch('http://app.atelier.test/settings/appearance', ['theme' => $value])
        ->assertRedirect('http://app.atelier.test/settings/appearance');
    expect($fixture['tenant']->fresh()->ui_theme)->toBe($value);
    $this->get('http://app.atelier.test/')->assertOk()->assertSee('data-client-theme="'.$value.'"', false);
})->with(array_map(fn (ClientTheme $theme) => $theme->value, ClientTheme::presets()));

test('staff cannot read or change company appearance', function (string $role) {
    $fixture = appearanceStudio($role);
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    $this->get('http://app.atelier.test/settings/appearance')->assertForbidden();
    $this->patch('http://app.atelier.test/settings/appearance', ['theme' => 'plum'])->assertForbidden();
    expect($fixture['tenant']->fresh()->ui_theme)->toBe('ivory');
})->with(['manager', 'estimator', 'sales', 'viewer']);

test('theme selection follows selected membership and cannot target another company', function () {
    $fixture = appearanceStudio();
    $other = Tenant::create(['name' => 'Another studio', 'slug' => 'appearance-other-'.Str::ulid()]);
    DB::table('memberships')->insert(['public_id' => (string) Str::ulid(), 'tenant_id' => $other->id, 'user_id' => $fixture['user']->id, 'role' => 'owner', 'status' => 'active']);
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    $this->patchJson('http://app.atelier.test/settings/appearance', ['theme' => 'plum', 'tenant_id' => $other->id])->assertUnprocessable()->assertJsonValidationErrors('tenant_id');
    $this->patch('http://app.atelier.test/settings/appearance', ['theme' => 'emerald'])->assertRedirect();
    expect($other->fresh()->ui_theme)->toBe('ivory');
    $switched = $this->post('http://app.atelier.test/tenants/switch', ['tenant' => $other->public_id])->assertRedirect('/');
    $this->withCookie(Panel::Workspace->cookie(), $switched->getCookie(Panel::Workspace->cookie())->getValue());
    $this->get('http://app.atelier.test/')->assertOk()->assertSee('data-client-theme="ivory"', false);
    $this->patch('http://app.atelier.test/settings/appearance', ['theme' => 'slate'])->assertRedirect();
    expect($fixture['tenant']->fresh()->ui_theme)->toBe('emerald')->and($other->fresh()->ui_theme)->toBe('slate');
});

test('arbitrary theme values are rejected without changing the saved palette', function (string $theme) {
    $fixture = appearanceStudio();
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    $this->patchJson('http://app.atelier.test/settings/appearance', ['theme' => $theme])->assertUnprocessable()->assertJsonValidationErrors('theme');
    expect($fixture['tenant']->fresh()->ui_theme)->toBe('ivory');
})->with(['orange', 'navy', 'obsidian', '<style>body{display:none}</style>', '#123456']);

test('appearance fails closed without an active membership and stays off the platform host', function () {
    $fixture = appearanceStudio();
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    DB::table('memberships')->where('tenant_id', $fixture['tenant']->id)->update(['status' => 'inactive']);
    $this->patch('http://app.atelier.test/settings/appearance', ['theme' => 'indigo'])->assertForbidden();
    $this->get('http://admin.atelier.test/settings/appearance')->assertNotFound();
    expect($fixture['tenant']->fresh()->ui_theme)->toBe('ivory');
});

test('the first six themes keep their names, every theme has its colours, and no glass theme is left', function () {
    $css = file_get_contents(resource_path('css/themes.css'));
    $labels = ClientTheme::labels();
    expect(array_slice($labels, 0, 6))->toBe(['ivory' => 'Indigo', 'cobalt' => 'Sky Blue', 'emerald' => 'Emerald', 'amber' => 'Sunset Orange', 'crimson' => 'Rose', 'slate' => 'Graphite'])
        ->and($labels)->toHaveCount(20)->not->toHaveKey('custom')
        ->and(array_unique($labels))->toHaveCount(20);
    foreach (array_keys($labels) as $key) {
        // The column holds 16 characters, and an old name would be read as another theme.
        expect(strlen($key))->toBeLessThanOrEqual(16)->and(ClientTheme::legacyMap())->not->toHaveKey($key)
            ->and(ClientTheme::fromStored($key)->value)->toBe($key);
        if ($key !== 'ivory') {
            expect($css)->toContain("body[data-panel][data-client-theme='{$key}']")->toContain(".theme-choice[data-theme-preset='{$key}']");
        }
    }

    $fixture = appearanceStudio();
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    $this->get('http://app.atelier.test/settings/appearance')->assertOk()
        ->assertSee('Custom colour')->assertSee('name="custom_color"', false)->assertSee('type="color"', false)
        ->assertDontSee('15 combinations')->assertDontSee('Luxury')->assertDontSee('Obsidian');

    expect($css)->not->toContain('Glassmorphic')->not->toContain("data-client-theme='obsidian'")
        ->toContain("data-client-theme='custom'");
});

test('a studio on a theme that no longer exists is shown the closest colour kept', function (string $old, string $new) {
    $fixture = appearanceStudio();
    DB::table('tenants')->where('id', $fixture['tenant']->id)->update(['ui_theme' => $old]);
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    $this->get('http://app.atelier.test/')->assertOk()->assertSee('data-client-theme="'.$new.'"', false);
    expect(ClientTheme::fromStored($old)->value)->toBe($new);
})->with([['navy', 'ivory'], ['obsidian', 'slate'], ['espresso', 'amber'], ['sapphire', 'cobalt'], ['teal', 'emerald'], ['something-else', 'ivory']]);

test('owner saves a custom colour and every page of the studio loads it', function () {
    $fixture = appearanceStudio();
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    $base = 'http://app.atelier.test';

    $this->patch($base.'/settings/appearance', ['theme' => 'custom', 'custom_color' => '#9333EA'])
        ->assertRedirect($base.'/settings/appearance');
    $this->get($base.'/settings/appearance')->assertOk()->assertSee('Workspace theme saved.')->assertDontSee('Your colour was darkened');
    $tenant = $fixture['tenant']->fresh();
    expect($tenant->ui_theme)->toBe('custom')->and($tenant->ui_theme_color)->toBe('#9333ea');

    $this->get($base.'/')->assertOk()
        ->assertSee('data-client-theme="custom"', false)
        ->assertSee('href="'.$base.'/workspace-brand/theme-9333ea.css"', false);
    $css = $this->get($base.'/workspace-brand/theme-9333ea.css')->assertOk();
    expect($css->getContent())->toBe('body[data-panel]{--theme-custom:#9333ea}')
        ->and((string) $css->headers->get('Content-Type'))->toStartWith('text/css');
    // Only a plain 6-digit hex colour is a valid address.
    $this->get($base.'/workspace-brand/theme-9333EA.css')->assertNotFound();
    $this->get($base.'/workspace-brand/theme-93.css')->assertNotFound();

    // Going back to a ready-made colour keeps the picked colour for next time.
    $this->patch($base.'/settings/appearance', ['theme' => 'emerald', 'custom_color' => '#9333ea'])->assertRedirect();
    expect($fixture['tenant']->fresh()->ui_theme)->toBe('emerald')->and($fixture['tenant']->fresh()->ui_theme_color)->toBe('#9333ea');
    $this->get($base.'/settings/appearance')->assertOk()->assertSee('value="#9333ea"', false);
});

test('a very light custom colour is darkened so white button text stays readable', function () {
    $fixture = appearanceStudio();
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    $this->patch('http://app.atelier.test/settings/appearance', ['theme' => 'custom', 'custom_color' => '#fde047'])
        ->assertRedirect();
    $this->get('http://app.atelier.test/settings/appearance')->assertOk()->assertSee('Your colour was darkened a little');
    $saved = (string) $fixture['tenant']->fresh()->ui_theme_color;
    expect($saved)->toMatch('/^#[0-9a-f]{6}$/')->not->toBe('#fde047')
        ->and(ThemeColor::readable($saved))->toBe($saved)
        ->and(ThemeColor::readable('#4f46e5'))->toBe('#4f46e5')
        ->and(ThemeColor::readable('#ffffff'))->not->toBe('#ffffff');
});

test('custom needs a real colour and nothing else can be put into the stylesheet', function (mixed $color) {
    $fixture = appearanceStudio();
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    $this->patchJson('http://app.atelier.test/settings/appearance', ['theme' => 'custom', 'custom_color' => $color])
        ->assertUnprocessable()->assertJsonValidationErrors('custom_color');
    expect($fixture['tenant']->fresh()->ui_theme)->toBe('ivory')->and($fixture['tenant']->fresh()->ui_theme_color)->toBeNull();
})->with([null, '', 'red', '#12345', '#1234567', '#12345g', '#fff}body{display:none', 'url(javascript:alert(1))']);
