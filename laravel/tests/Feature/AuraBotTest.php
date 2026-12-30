<?php

// The floating Aura button: one on every panel page of whoever can use the assistant, none where there is no assistant.

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Support\BoqDeskFixture as Desk;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

const AURA_BOT = 'data-aura-bot data-dialog-open="atelier-ai-drawer"';

test('every role finds the floating Aura once, and it opens a drawer that is there', function (string $who, string $page) {
    Desk::as($this, Desk::studio($this), $who);
    config(['ai.enabled' => true]);
    $html = (string) $this->get('http://app.atelier.test/'.$page)->assertOk()->getContent();
    expect(substr_count($html, AURA_BOT))->toBe(1)
        ->and(substr_count($html, 'id="atelier-ai-drawer"'))->toBe(1)
        ->and($html)->toContain('aria-label="Ask Aura"');
})->with([
    'Owner, dashboard' => ['owner', ''], 'Owner, leads' => ['owner', 'leads'], 'Owner, worked leads' => ['owner', 'worked-leads'],
    'Manager' => ['mona', 'leads'], 'Sales' => ['sara', 'leads'], 'BOQ Lead' => ['bela', 'boqs'],
]);

test('without the assistant there is no floating Aura', function (string $who) {
    Desk::as($this, Desk::studio($this), $who);
    config(['ai.enabled' => false]);
    $this->get('http://app.atelier.test/leads')->assertOk()->assertDontSee('data-aura-bot', false);
})->with(['Owner' => ['owner'], 'Sales' => ['sara']]);

test('sign-in pages have no floating Aura', function (string $host) {
    config(['ai.enabled' => true]);
    $this->get("http://{$host}.atelier.test/login")->assertOk()->assertDontSee('data-aura-bot', false);
})->with(['app', 'admin']);
