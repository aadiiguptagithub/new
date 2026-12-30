<?php

use App\Domain\Crm\LeadDirectory;
use App\Domain\Tenancy\TenantContext;
use App\Domain\WhatsApp\BackgroundWork;
use App\Domain\WhatsApp\Campaigns;
use App\Domain\WhatsApp\Jobs\SendCampaignBatch;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;
use Tests\Support\WhatsAppFixture;

uses(DatabaseTransactions::class, PanelSession::class, EntitlementFixture::class, WhatsAppFixture::class);

beforeEach(function () {
    Queue::fake();
    Storage::fake('local');
    $this->withCredentials();
    $this->company = $this->whatsAppCompany();
    $this->channel = $this->whatsAppChannel($this->company);
    $this->signIntoPanel($this->company['user']);
    $this->form = fn (object $template, array $more = []): array => $more + ['name' => 'January visits', 'channel' => $this->channel->public_id, 'template' => $template->public_id,
        'values' => ['1' => '[name]', '2' => 'Friday'], 'audience' => 'paste', 'numbers' => "9812345601\n9812345602", 'consent' => true, 'when' => 'now', 'request_key' => (string) Str::uuid()];
    $this->batch = function (): ?int {
        app(TenantContext::class)->set((int) $this->company['tenant']->id);

        return app(Campaigns::class)->sendBatch((int) DB::table('whatsapp_campaigns')->where('tenant_id', $this->company['tenant']->id)->orderByDesc('id')->value('id'));
    };
});

function metaNumbersMessages(): void
{
    $sent = 0;
    Http::fake(['*/messages' => function () use (&$sent) {
        return Http::response(['messages' => [['id' => 'wamid.campaign-'.++$sent]]]);
    }, '*' => Http::response(['id' => 'media-5'])]);
}

function contactWorkbook(array $rows): UploadedFile
{
    $path = tempnam(sys_get_temp_dir(), 'xlsx');
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::OVERWRITE);
    $zip->addFromString('[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/></Types>');
    $zip->addFromString('xl/workbook.xml', '<?xml version="1.0"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="A" sheetId="1" r:id="rId1"/></sheets></workbook>');
    $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/></Relationships>');
    $xml = '';
    foreach ($rows as $r => $cells) {
        $xml .= '<row r="'.($r + 1).'">';
        foreach ($cells as $c => $cell) {
            $ref = chr(65 + $c).($r + 1);
            $xml .= is_float($cell) || is_int($cell) ? '<c r="'.$ref.'"><v>'.$cell.'</v></c>' : '<c r="'.$ref.'" t="inlineStr"><is><t>'.htmlspecialchars($cell).'</t></is></c>';
        }
        $xml .= '</row>';
    }
    $zip->addFromString('xl/worksheets/sheet1.xml', '<?xml version="1.0"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'.$xml.'</sheetData></worksheet>');
    $zip->close();

    return new UploadedFile($path, 'contacts.xlsx', null, null, true);
}

test('a campaign sends each contact one personal message and counts reports and replies', function () {
    metaNumbersMessages();
    $template = $this->whatsAppTemplate($this->channel);
    $csv = UploadedFile::fake()->createWithContent('list.csv', "Customer,Mobile\nAsha Verma,98123 45601\nRohit,+91 9812345602\nAsha again,09812345601\nBad,12\n");
    $form = ($this->form)($template, ['audience' => 'file', 'file' => $csv]);
    $id = $this->post($this->wa.'/campaigns', $form, ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('data.recipients', 2)->assertJsonPath('data.status', 'running')->json('data.public_id');
    // The same request again gives the same campaign.
    $this->post($this->wa.'/campaigns', ['file' => UploadedFile::fake()->createWithContent('list.csv', "Mobile\n9812345699")] + $form, ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('data.public_id', $id);
    Queue::assertPushedOn('campaigns', SendCampaignBatch::class);

    ($this->batch)();
    ($this->batch)();
    $sent = Http::recorded(fn ($request) => str_ends_with($request->url(), '/messages'));
    expect($sent)->toHaveCount(2)
        ->and($sent->map(fn ($pair) => $pair[0]['template']['components'][0]['parameters'][0]['text'])->all())->toBe(['Asha Verma', 'Rohit']);
    // Contacts who did not answer do not fill the inbox.
    $this->getJson($this->wa.'/conversations')->assertJsonCount(0, 'items');

    $this->metaCalls($this->channel, ['statuses' => [['id' => 'wamid.campaign-1', 'status' => 'read', 'timestamp' => (string) now()->timestamp], ['id' => 'wamid.campaign-2', 'status' => 'failed', 'errors' => [['code' => 131026, 'title' => 'x']]]]]);
    $this->customerWrites($this->channel, ['text' => ['body' => 'Friday is fine']], '919812345601');
    $this->getJson($this->wa.'/campaigns/'.$id)->assertOk()->assertJsonPath('data.status', 'completed')->assertJsonPath('data.sent', 2)
        ->assertJsonPath('data.delivered', 1)->assertJsonPath('data.read', 1)->assertJsonPath('data.replied', 1)->assertJsonPath('data.failed', 1)->assertJsonPath('data.statuses.replied', 1);
    $this->getJson($this->wa.'/conversations')->assertJsonCount(1, 'items');
});

test('consent, contacts, values and a sensible time are required', function () {
    $template = $this->whatsAppTemplate($this->channel);
    foreach ([[['consent' => false], 'consent'], [['numbers' => 'abc'], 'audience'], [['numbers' => ''], 'numbers'], [['values' => ['1' => 'x']], 'values.2'], [['when' => 'later'], 'scheduled_at'],
        [['when' => 'later', 'scheduled_at' => now('Asia/Kolkata')->subHour()->format('Y-m-d\TH:i')], 'scheduled_at']] as [$change, $field]) {
        $this->postJson($this->wa.'/campaigns', ($this->form)($template, $change))->assertUnprocessable()->assertJsonValidationErrors($field);
    }
    $draft = $this->whatsAppTemplate($this->channel, ['status' => 'pending']);
    $this->postJson($this->wa.'/campaigns', ($this->form)($draft))->assertConflict();
    expect(DB::table('whatsapp_campaigns')->where('tenant_id', $this->company['tenant']->id)->exists())->toBeFalse();
});

test('a scheduled campaign keeps India time, waits, and starts by itself', function () {
    metaNumbersMessages();
    $template = $this->whatsAppTemplate($this->channel);
    $at = now('Asia/Kolkata')->addHours(3)->startOfMinute();
    $this->postJson($this->wa.'/campaigns', ($this->form)($template, ['when' => 'later', 'scheduled_at' => $at->format('Y-m-d\TH:i')]))->assertCreated()->assertJsonPath('data.status', 'scheduled')->assertJsonPath('data.send_at', $at->copy()->utc()->toIso8601ZuluString());
    Queue::assertNothingPushed();
    expect(($this->batch)())->toBeNull();
    $this->travel(181)->minutes();
    expect(BackgroundWork::due())->toBeTrue();
    app(BackgroundWork::class)->run();
    Queue::assertPushed(SendCampaignBatch::class);
    ($this->batch)();
    expect(Http::recorded(fn ($request) => str_ends_with($request->url(), '/messages')))->toHaveCount(2);
});

test('pausing stops the next message and opted-out contacts are skipped', function () {
    metaNumbersMessages();
    $template = $this->whatsAppTemplate($this->channel);
    DB::table('whatsapp_contacts')->insert(['public_id' => (string) Str::ulid(), 'tenant_id' => $this->company['tenant']->id, 'phone' => '919812345601', 'name' => 'Asha', 'opted_out_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    $id = $this->postJson($this->wa.'/campaigns', ($this->form)($template))->json('data.public_id');
    $this->postJson($this->wa.'/campaigns/'.$id.'/pause')->assertOk()->assertJsonPath('data.status', 'paused');
    ($this->batch)();
    Http::assertNothingSent();
    $this->postJson($this->wa.'/campaigns/'.$id.'/resume')->assertOk()->assertJsonPath('data.status', 'running');
    ($this->batch)();
    Http::assertSentCount(1);
    $this->getJson($this->wa.'/campaigns/'.$id)->assertJsonPath('data.failed', 1)->assertJsonPath('data.sent', 1);
    $this->postJson($this->wa.'/campaigns/'.$id.'/pause')->assertConflict();
});

test('the daily limit of the number is kept and the rest waits', function () {
    metaNumbersMessages();
    DB::table('whatsapp_channels')->where('id', $this->channel->id)->update(['daily_limit' => 1]);
    $this->postJson($this->wa.'/campaigns', ($this->form)($this->whatsAppTemplate($this->channel)))->assertCreated();
    ($this->batch)();
    expect(($this->batch)())->toBe(3600);
    Http::assertSentCount(1);
    expect(DB::table('whatsapp_campaigns')->where('tenant_id', $this->company['tenant']->id)->value('note'))->toContain('daily limit');
});

test('a problem of the whole account pauses the campaign and nobody is lost', function () {
    Http::fake(['*' => Http::response(['error' => ['code' => 131042, 'message' => 'payment']], 400)]);
    $id = $this->postJson($this->wa.'/campaigns', ($this->form)($this->whatsAppTemplate($this->channel)))->json('data.public_id');
    ($this->batch)();
    Http::assertSentCount(1);
    $this->getJson($this->wa.'/campaigns/'.$id)->assertJsonPath('data.status', 'paused')->assertJsonPath('data.waiting', 2)->assertJsonPath('data.failed', 0);

    Http::swap(new Factory);
    metaNumbersMessages();
    $this->postJson($this->wa.'/campaigns/'.$id.'/resume')->assertOk();
    ($this->batch)();
    $this->getJson($this->wa.'/campaigns/'.$id)->assertJsonPath('data.status', 'completed')->assertJsonPath('data.sent', 2);
});

test('an unanswered send is never repeated', function () {
    Http::fake(['*' => Http::failedConnection()]);
    $id = $this->postJson($this->wa.'/campaigns', ($this->form)($this->whatsAppTemplate($this->channel), ['numbers' => '9812345601']))->json('data.public_id');
    expect(($this->batch)())->toBe(120);
    $this->travel(3)->minutes();
    ($this->batch)();
    Http::assertSentCount(1);
    $this->getJson($this->wa.'/campaigns/'.$id)->assertJsonPath('data.failed', 1)->assertJsonPath('data.status', 'failed');
});

test('an Excel list is read, its columns can be changed, and only counts and examples come back', function () {
    $book = fn () => contactWorkbook([['Client', 'City', 'WhatsApp no'], ['Asha', 'Pune', 9812345601.0], ['Rohit', 'Kochi', '+91 98123 45602'], ['Same', 'Pune', '9812345601'], ['None', 'Pune', 'n/a']]);
    $ask = fn (array $more = []) => $this->post($this->wa.'/campaigns/audience', $more + ['audience' => 'file', 'file' => $book()], ['Accept' => 'application/json']);
    $ask()->assertOk()->assertJsonPath('data.columns', ['Client', 'City', 'WhatsApp no'])->assertJsonPath('data.name_column', 0)->assertJsonPath('data.phone_column', 2)
        ->assertJsonPath('data.ready', 2)->assertJsonPath('data.duplicates', 1)->assertJsonPath('data.invalid', 1)->assertJsonPath('data.examples.0', ['name' => 'Asha', 'phone' => '+91 98123 45601'])->assertJsonMissingPath('data.contacts');
    $ask(['name_column' => 1, 'phone_column' => 2])->assertJsonPath('data.examples.0.name', 'Pune');
    $ask(['name_column' => -1, 'phone_column' => 2])->assertJsonPath('data.examples.0.name', null)->assertJsonPath('data.name_column', null);
    $ask(['file' => UploadedFile::fake()->create('list.pdf', 5, 'application/pdf')])->assertUnprocessable()->assertJsonValidationErrors('file');
    $this->postJson($this->wa.'/campaigns/audience', ['audience' => 'paste', 'numbers' => "9812345601\n9812345601\nabc"])->assertJsonPath('data.ready', 1)->assertJsonPath('data.duplicates', 1)->assertJsonPath('data.invalid', 1);
});

test('leads and clients can be searched and chosen, and other companies cannot', function () {
    app(TenantContext::class)->set((int) $this->company['tenant']->id);
    $lead = app(LeadDirectory::class)->record(['name' => 'Meera Lead', 'phone' => '+919812345610', 'source' => 'manual'], (string) Str::uuid(), $this->company['user']->id);
    $id = $this->getJson($this->wa.'/campaigns/audience/contacts?search=meera')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.phone', '+91 98123 45610')->json('data.0.id');
    expect($id)->toBe('lead:'.$lead->public_id);
    $this->postJson($this->wa.'/campaigns/audience', ['audience' => 'crm', 'people' => $id])->assertJsonPath('data.ready', 1);
    $other = $this->whatsAppCompany();
    $this->whatsAppChannel($other);
    $this->signIntoPanel($other['user']);
    $this->postJson($this->wa.'/campaigns/audience', ['audience' => 'crm', 'people' => $id])->assertJsonPath('data.ready', 0);
});

test('a test message goes to the typed number only', function () {
    metaNumbersMessages();
    $template = $this->whatsAppTemplate($this->channel);
    $body = ['channel' => $this->channel->public_id, 'template' => $template->public_id, 'values' => ['1' => '[name]', '2' => 'Friday']];
    $this->postJson($this->wa.'/campaigns/test', $body + ['phone' => 'x'])->assertUnprocessable()->assertJsonValidationErrors('phone');
    $this->postJson($this->wa.'/campaigns/test', $body + ['phone' => '9812345678'])->assertOk()->assertJsonPath('sent', true);
    Http::assertSentCount(1);
    Http::assertSent(fn ($request) => $request['to'] === '919812345678');
    expect(DB::table('whatsapp_campaigns')->where('tenant_id', $this->company['tenant']->id)->exists())->toBeFalse();
});

test('a template is drafted, checked, sent for review and approved by Meta', function () {
    Http::fake(['*/message_templates' => Http::response(['id' => '5550001', 'status' => 'PENDING', 'category' => 'UTILITY'])]);
    $form = ['channel' => $this->channel->public_id, 'name' => 'visit_reminder', 'language' => 'en', 'category' => 'utility', 'body' => '{{1}} hello', 'samples' => ['1' => 'Asha'], 'buttons' => [['type' => 'url', 'label' => 'Open', 'value' => 'http://x']]];
    $id = $this->postJson($this->wa.'/templates', $form)->assertCreated()->assertJsonPath('data.status', 'draft')->json('data.public_id');
    Http::assertNothingSent();
    $this->postJson($this->wa.'/templates', $form)->assertUnprocessable()->assertJsonValidationErrors('name');
    $this->postJson($this->wa.'/templates/'.$id, $form + ['submit' => true])->assertUnprocessable()->assertJsonValidationErrors(['body', 'buttons.0.value']);
    $good = ['body' => 'Hello {{1}}, see you soon.', 'buttons' => [['type' => 'url', 'label' => 'Open', 'value' => 'https://example.test/visit']], 'submit' => true] + $form;
    $this->postJson($this->wa.'/templates/'.$id, $good)->assertOk()->assertJsonPath('data.status', 'pending');
    Http::assertSent(fn ($request) => $request['name'] === 'visit_reminder' && $request['components'][0]['example']['body_text'] === [['Asha']] && $request['components'][1]['buttons'][0]['url'] === 'https://example.test/visit');
    $this->postJson($this->wa.'/templates/'.$id, $good)->assertConflict();

    $review = fn (string $event, string $reason) => $this->metaCalls($this->channel, ['event' => $event, 'message_template_id' => 5550001, 'message_template_name' => 'visit_reminder', 'message_template_language' => 'en', 'reason' => $reason], 'message_template_status_update');
    $review('REJECTED', 'INCORRECT_CATEGORY');
    $this->getJson($this->wa.'/templates')->assertJsonPath('data.0.status', 'rejected')->assertJsonPath('data.0.editable', true);
    expect(DB::table('whatsapp_templates')->where('public_id', $id)->value('rejected_reason'))->toContain('category');
    $review('APPROVED', 'NONE');
    $this->getJson($this->wa.'/templates')->assertJsonPath('data.0.status', 'approved')->assertJsonPath('data.0.rejected_reason', null);
});

test('templates sync from Meta, copy, and are deleted there too', function () {
    $gone = $this->whatsAppTemplate($this->channel, ['name' => 'gone_in_meta']);
    Http::fake(['*/message_templates*' => Http::response(['data' => [
        ['id' => '1', 'name' => 'offer', 'language' => 'en', 'status' => 'APPROVED', 'category' => 'MARKETING', 'components' => [['type' => 'BODY', 'text' => 'Hi {{1}}, an offer for you.', 'example' => ['body_text' => [['Asha']]]]]],
        ['id' => '2', 'name' => 'dynamic', 'language' => 'en', 'status' => 'APPROVED', 'category' => 'MARKETING', 'components' => [['type' => 'BODY', 'text' => 'Hi'], ['type' => 'BUTTONS', 'buttons' => [['type' => 'URL', 'text' => 'Go', 'url' => 'https://x.test/{{1}}']]]]],
    ]])]);
    $this->postJson($this->wa.'/templates/sync')->assertOk()->assertJsonPath('templates', 2);
    $rows = collect($this->getJson($this->wa.'/templates')->json('data'))->keyBy('name');
    expect($rows->keys()->sort()->values()->all())->toBe(['dynamic', 'offer'])->and($rows['offer']['samples'])->toBe(['1' => 'Asha'])->and($rows['dynamic']['unsupported'])->not->toBeNull()
        ->and(DB::table('whatsapp_templates')->where('id', $gone->id)->exists())->toBeFalse();
    $this->postJson($this->wa.'/templates/'.$rows['offer']['public_id'].'/duplicate')->assertCreated()->assertJsonPath('data.name', 'offer_copy')->assertJsonPath('data.status', 'draft');
    $this->deleteJson($this->wa.'/templates/'.$rows['offer']['public_id'])->assertOk();
    Http::assertSent(fn ($request) => $request->method() === 'DELETE' && str_contains($request->url(), 'hsm_id=1'));
});

test('a template with an image keeps its sample and needs a file to send', function () {
    metaNumbersMessages();
    Http::fake(['*/uploads' => Http::response(['id' => 'upload:1']), '*/upload:1' => Http::response(['h' => 'handle-1'])]);
    $template = $this->whatsAppTemplate($this->channel, ['header_type' => 'image']);
    $this->postJson($this->wa.'/campaigns', ($this->form)($template))->assertUnprocessable()->assertJsonValidationErrors('header_file');
    $this->post($this->wa.'/campaigns', ($this->form)($template, ['header_file' => UploadedFile::fake()->image('room.png', 30, 30)]), ['Accept' => 'application/json'])->assertCreated();
    ($this->batch)();
    Http::assertSent(fn ($request) => ($request['template']['components'][0]['parameters'][0]['image']['id'] ?? null) === 'media-5');
    Http::assertSentCount(3);
});
