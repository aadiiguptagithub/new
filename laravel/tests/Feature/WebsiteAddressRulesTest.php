<?php

// The address of a studio's website on Integrations -> Website / WordPress.
//  1. Only a real website address is saved, as its origin (scheme + host): "studio.example.com" becomes https://studio.example.com,
//     a pasted page address keeps only its origin.
//  2. Words that are not an address ("not a url", "my site") are refused with a message and nothing is saved. They used to be
//     saved as "https://not a url", a website no browser can ever send a lead from.
//  3. The same rule holds for the extra addresses (aliases) and when the address is changed later.
// Every rule is checked with several cases; the expected result of each case is written out in its dataset.

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;
use Tests\TestCase;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

const WAR_APP = 'http://app.atelier.test';

/** A studio whose owner is signed in; gives the tenant id. */
function websiteStudio(TestCase $test): int
{
    return (function (): int {
        $this->withCredentials();
        Http::preventStrayRequests();
        $fixture = $this->integrationFixture();
        $this->signIntoPanel($fixture['user']);

        return (int) $fixture['tenant']->id;
    })->call($test);
}

/** @return list<string> the saved website addresses of the studio */
function savedWebsites(int $tenant, string $provider): array
{
    return DB::table('integration_connections')->where('tenant_id', $tenant)->where('provider', $provider)->orderBy('id')->pluck('external_account_id')->all();
}

dataset('good addresses', [
    // case => [typed, saved as]
    'a full origin' => ['https://studio.example.com', 'https://studio.example.com'],
    'without https://' => ['studio.example.com', 'https://studio.example.com'],
    'with www' => ['https://www.studio.example.com', 'https://www.studio.example.com'],
    'capital letters and spaces around' => ['  HTTPS://Studio.Example.COM  ', 'https://studio.example.com'],
    'a pasted page address' => ['https://studio.example.com/kitchens/modular?utm_source=google#top', 'https://studio.example.com'],
    'a trailing slash' => ['https://studio.example.com/', 'https://studio.example.com'],
    'a name with a hyphen and digits' => ['https://my-studio24.co.in', 'https://my-studio24.co.in'],
    'an Indian domain' => ['vastustudio.in', 'https://vastustudio.in'],
    'a punycode name' => ['https://xn--studio-9za.example', 'https://xn--studio-9za.example'],
    'a local test site with a port' => ['http://studio.test:8080', 'http://studio.test:8080'],
    'localhost while developing' => ['http://localhost:3000', 'http://localhost:3000'],
]);

dataset('bad addresses', [
    'plain words' => ['not a url'],
    'two words' => ['my site'],
    'a name without a domain' => ['studio'],
    'https:// and nothing else' => ['https://'],
    'a space inside the name' => ['https://studio example.com'],
    'a name that starts with a hyphen' => ['https://-studio.example.com'],
    'a name that ends with a dot-less label' => ['https://studio.'],
    'an underscore in the name' => ['https://my_studio.example.com'],
    'a script' => ['<script>alert(1)</script>'],
    'javascript:' => ['javascript://alert(1)'],
    'another scheme' => ['ftp://studio.example.com'],
    'a user name in the address' => ['https://owner:secret@studio.example.com'],
    'an e-mail address' => ['owner@studio.example.com'],
    'a numeric ending' => ['https://studio.123'],
]);

it('saves a real website address as its origin', function (string $provider, string $typed, string $saved) {
    $tenant = websiteStudio($this);

    $this->post(WAR_APP.'/integrations/'.$provider.'/sites', ['origin' => $typed, 'name' => 'Studio site'])->assertRedirect();

    expect(savedWebsites($tenant, $provider))->toBe([$saved]);
})->with(['website', 'wordpress'])->with('good addresses');

it('refuses words that are not a website address and saves nothing', function (string $provider, string $typed) {
    $tenant = websiteStudio($this);

    $this->from(WAR_APP.'/integrations/'.$provider)->post(WAR_APP.'/integrations/'.$provider.'/sites', ['origin' => $typed, 'name' => 'Studio site'])
        ->assertRedirect(WAR_APP.'/integrations/'.$provider);
    $this->postJson(WAR_APP.'/integrations/'.$provider.'/sites', ['origin' => $typed, 'name' => 'Studio site'])
        ->assertStatus(422)->assertJsonValidationErrors(['origin']);

    expect(savedWebsites($tenant, $provider))->toBe([]);
})->with(['website', 'wordpress'])->with('bad addresses');

it('holds the extra addresses to the same rule', function (string $aliases, bool $accepted) {
    $tenant = websiteStudio($this);

    $answer = $this->postJson(WAR_APP.'/integrations/website/sites', ['origin' => 'https://studio.example.com', 'aliases' => $aliases]);

    $accepted ? $answer->assertRedirect() : $answer->assertStatus(422)->assertJsonValidationErrors(['origin']);
    expect(savedWebsites($tenant, 'website'))->toHaveCount($accepted ? 1 : 0);
})->with([
    'two good ones' => ["https://www.studio.example.com\nhttps://landing.studio.example.com", true],
    'separated by commas' => ['www.studio.example.com, landing.studio.example.com', true],
    'none' => ['', true],
    'plain words among them' => ["https://www.studio.example.com\nour old site", false],
    'a name without a domain' => ['staging', false],
]);

it('refuses a bad address when the website is changed later, and keeps the old one', function (string $typed, bool $accepted, string $kept) {
    $tenant = websiteStudio($this);
    $this->post(WAR_APP.'/integrations/website/sites', ['origin' => 'https://studio.example.com', 'name' => 'Studio site'])->assertRedirect();
    $connection = DB::table('integration_connections')->where('tenant_id', $tenant)->where('provider', 'website')->value('public_id');

    $answer = $this->postJson(WAR_APP.'/integrations/website/save', ['connection_id' => $connection, 'name' => 'Studio site', 'origin' => $typed, 'capture_forms' => '1']);

    $accepted ? $answer->assertRedirect() : $answer->assertStatus(422)->assertJsonValidationErrors(['origin']);
    expect(savedWebsites($tenant, 'website'))->toBe([$kept]);
})->with([
    'a new good address' => ['https://new.studio.example.com', true, 'https://new.studio.example.com'],
    'plain words' => ['not a url', false, 'https://studio.example.com'],
    'a name without a domain' => ['studio', false, 'https://studio.example.com'],
    'another scheme' => ['ftp://studio.example.com', false, 'https://studio.example.com'],
]);
