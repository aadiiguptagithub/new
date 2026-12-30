<?php

use App\Domain\Identity\Models\PlatformUser;
use App\Domain\Tenancy\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, PanelSession::class);

function makeMinimalPngBytes(): string
{
    return (string) base64_decode(
        'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==',
        true
    );
}

test('workspace admin can upload and remove favicon, set browser tab title, and render both in layout', function () {
    $tenant = Tenant::create([
        'public_id' => (string) Str::ulid(),
        'name' => 'Studio Alpha',
        'slug' => 'studio-alpha-'.Str::lower(Str::random(5)),
        'status' => 'active',
    ]);
    $owner = User::factory()->create([
        'email_verified_at' => now(),
        'password' => Hash::make('acceptance-test-passphrase'),
    ]);
    DB::table('memberships')->insert([
        'public_id' => (string) Str::ulid(),
        'tenant_id' => $tenant->id,
        'user_id' => $owner->id,
        'role' => 'owner',
        'status' => 'active',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $host = 'http://'.config('tenancy.workspace_host');
    $this->signIntoPanel($owner);

    // 1. Upload valid PNG favicon
    $favicon = UploadedFile::fake()->createWithContent('favicon.png', makeMinimalPngBytes());
    $this->post($host.'/settings/appearance/favicon', ['favicon' => $favicon])
        ->assertRedirect();

    // 2. Update browser tab title
    $this->patch($host.'/settings/appearance/browser-title', ['browser_title' => 'Alpha Interiors Studio'])
        ->assertRedirect();

    // 3. Rendered workspace page shows custom title suffix and workspace favicon link
    $page = $this->get($host.'/settings/appearance')->assertOk();
    $page->assertSee('<title>Theme &amp; Appearance · Alpha Interiors Studio</title>', false);
    $page->assertSee('/workspace-brand/favicon?v=', false);

    // 4. Favicon serves with correct MIME and nosniff header
    $served = $this->get($host.'/workspace-brand/favicon')->assertOk();
    expect($served->headers->get('Content-Type'))->toContain('image/png');
    expect($served->headers->get('X-Content-Type-Options'))->toBe('nosniff');

    // 5. Fake non-image file is rejected (HTML disguised as .png)
    $beforeFaviconPath = json_decode((string) DB::table('workspace_settings')->where('tenant_id', $tenant->id)->value('preferences'), true)['brand_favicon_path'] ?? '';
    $fake = UploadedFile::fake()->createWithContent('evil.png', '<html><script>alert(1)</script></html>');
    $this->from($host.'/settings/appearance')
        ->post($host.'/settings/appearance/favicon', ['favicon' => $fake])
        ->assertRedirect($host.'/settings/appearance');
    $afterFaviconPath = json_decode((string) DB::table('workspace_settings')->where('tenant_id', $tenant->id)->value('preferences'), true)['brand_favicon_path'] ?? '';
    expect($afterFaviconPath)->toBe($beforeFaviconPath);

    // 6. Owner can remove custom favicon and clean up storage
    $this->delete($host.'/settings/appearance/favicon')->assertRedirect();
    $this->get($host.'/workspace-brand/favicon')->assertNotFound();

    Storage::disk('local')->deleteDirectory('workspace-favicons/'.$tenant->id);
});

test('non-admin workspace viewer cannot upload favicon or change browser tab title', function () {
    $tenant = Tenant::create([
        'public_id' => (string) Str::ulid(),
        'name' => 'Studio Beta',
        'slug' => 'studio-beta-'.Str::lower(Str::random(5)),
        'status' => 'active',
    ]);
    $viewer = User::factory()->create([
        'email_verified_at' => now(),
        'password' => Hash::make('acceptance-test-passphrase'),
    ]);
    DB::table('memberships')->insert([
        'public_id' => (string) Str::ulid(),
        'tenant_id' => $tenant->id,
        'user_id' => $viewer->id,
        'role' => 'viewer',
        'status' => 'active',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $host = 'http://'.config('tenancy.workspace_host');
    $this->signIntoPanel($viewer);

    $this->post($host.'/settings/appearance/favicon', [
        'favicon' => UploadedFile::fake()->createWithContent('bad.png', makeMinimalPngBytes()),
    ])->assertForbidden();

    $this->patch($host.'/settings/appearance/browser-title', ['browser_title' => 'Hijacked'])
        ->assertForbidden();
});

test('saas admin branding allows uploading favicon and setting browser title suffix', function () {
    $admin = PlatformUser::factory()->create([
        'role' => 'owner',
        'status' => 'active',
        'email_verified_at' => now(),
        'password' => Hash::make('acceptance-test-passphrase'),
    ]);

    $host = 'http://'.config('tenancy.platform_host');
    $this->signIntoPanel($admin);

    $page = $this->get($host.'/settings/branding')->assertOk();
    $page->assertSee('Favicon (PNG/ICO/JPG/WEBP, max 512 KB)');
    $page->assertSee('Browser title suffix');
});
