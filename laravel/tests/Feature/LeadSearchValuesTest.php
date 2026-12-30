<?php

// The leads search looks at what was captured about a lead, never at the technical field names of its intake record.
//  1. A lead is found by its name, phone, e-mail and by any captured intake value (city, company, WhatsApp, campaign...).
//  2. A field name of the intake record ("source_platform", "city", "utm_campaign"...) finds nothing by itself.
//  3. The wildcard characters % and _ are searched as plain text.
// Every rule is checked with several cases.

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Str;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

const LEAD_SEARCH_APP = 'http://app.atelier.test';
const LEAD_SEARCH_NAME = 'Zebra Quartz Enquiry';

beforeEach(function () {
    $this->withCredentials();
    $this->withoutMiddleware(ThrottleRequests::class);
    $this->signIntoPanel($this->entitlementFixture()['user']);
    $this->post(LEAD_SEARCH_APP.'/leads', [
        'name' => LEAD_SEARCH_NAME, 'phone' => '9811200777', 'email' => 'zebra.quartz@example.test', 'source' => 'referral',
        'request_key' => (string) Str::uuid(),
        'intake' => [
            'whatsapp' => '9822300888', 'city' => 'Jaipur', 'company' => 'Verma Sons', 'service' => 'Modular kitchen',
            'property_type' => 'Penthouse', 'budget' => '2500000', 'source_platform' => 'WEBSITE', 'utm_campaign' => 'diwali_offer',
            'form_name' => 'Kitchen form', 'page_name' => 'Studio page', 'traffic' => 'paid',
        ],
    ])->assertRedirect();
});

/** True when the leads list, searched for $term, shows the lead of the test. */
function leadSearchFinds(object $test, string $term): bool
{
    $page = $test->get(LEAD_SEARCH_APP.'/leads?'.http_build_query(['search' => $term]), ['X-Lead-Table-Ajax' => '1'])->assertOk()->getContent();

    return str_contains($page, LEAD_SEARCH_NAME);
}

test('a lead is found by what was captured about it', function (string $term) {
    expect(leadSearchFinds($this, $term))->toBeTrue();
})->with([
    'name' => ['Zebra Quartz'],
    'part of the name' => ['Quartz'],
    'phone start' => ['98112007'],
    'e-mail' => ['zebra.quartz@'],
    'WhatsApp number' => ['9822300888'],
    'city' => ['Jaipur'],
    'part of the city' => ['aipu'],
    'company' => ['Verma Sons'],
    'service' => ['Modular kitchen'],
    'property type' => ['Penthouse'],
    'budget' => ['2500000'],
    'campaign' => ['diwali_offer'],
    'form name' => ['Kitchen form'],
    'platform value' => ['WEBSITE'],
]);

test('a field name of the intake record finds nothing by itself', function (string $term) {
    expect(leadSearchFinds($this, $term))->toBeFalse();
})->with([
    'source_platform', 'utm_campaign', 'property_type', 'form_name', 'page_name', 'whatsapp', 'city', 'company', 'service', 'budget', 'traffic',
]);

test('wildcard characters and unknown words find nothing', function (string $term) {
    expect(leadSearchFinds($this, $term))->toBeFalse();
})->with([
    'percent sign' => ['%'],
    'percent inside' => ['Jai%pur'],
    'underscore as a wildcard' => ['Jaip_r'],
    'unknown word' => ['Udaipur'],
    'script tag' => ['<script>alert(1)</script>'],
    'backslash' => ['Jaipur\\'],
]);
