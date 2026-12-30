<?php

use App\Domain\Boq\QuotationPdf;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\Support\BoqWorkspaceFixture;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

test('after a design change the client link still gives a PDF, made once in the new design', function () {
    $fixture = $this->entitlementFixture();
    DB::table('plan_versions')->where('id', $fixture['plan']->latest_version_id)->update(['storage_limit_bytes' => 104_857_600]);
    $state = BoqWorkspaceFixture::make($fixture);
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    $made = [];
    $this->partialMock(QuotationPdf::class, function ($pdf) use (&$made): void {
        $pdf->shouldReceive('hasRenderer')->andReturnTrue();
        $pdf->shouldReceive('render')->andReturnUsing(function (object $delivery) use ($pdf, &$made): string {
            $made[] = DB::table('boq_quotations')->where('id', $delivery->quotation_id)->value('template');
            File::ensureDirectoryExists(dirname($pdf->path($delivery)));
            File::put($pdf->path($delivery), '%PDF-1.4 '.end($made).str_repeat(' ', 600));

            return hash_file('sha256', $pdf->path($delivery));
        });
    });
    $saved = $this->postJson("http://app.atelier.test/api/v1/boqs/{$state['scope']['document']}/snapshot", ['revision' => 4, 'reason' => 'Quote', 'request_key' => (string) Str::uuid()])->assertOk()->json('version');
    $quote = $this->postJson('http://app.atelier.test/api/v1/quotations', ['version' => $saved, 'request_key' => (string) Str::uuid()])->assertCreated()->json('quotation');
    $share = $this->postJson("http://app.atelier.test/api/v1/quotations/{$quote}/delivery/link", ['revision' => 1, 'request_key' => (string) Str::uuid()])->assertCreated()->json('url');
    $public = 'http://forms.atelier.test/quotation/'.basename(parse_url($share, PHP_URL_PATH));
    $key = ['Authorization' => 'Bearer '.parse_url($share, PHP_URL_FRAGMENT)];

    try {
        $this->post($public.'/document', [], $key)->assertOk()->assertHeader('X-Pdf-Available', '1');
        $first = $this->post($public.'/download', [], $key)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        expect(file_get_contents($first->baseResponse->getFile()->getPathname()))->toContain($made[0]);
        $this->post($public.'/download', [], $key)->assertOk();
        expect($made)->toHaveCount(1);

        $revision = DB::table('boq_quotations')->where('public_id', $quote)->value('revision');
        $this->travel(5)->seconds();
        $this->patchJson("http://app.atelier.test/api/v1/quotations/{$quote}/template", ['template' => 'executive', 'revision' => $revision])->assertOk();
        $this->post($public.'/document', [], $key)->assertOk()->assertHeader('X-Pdf-Available', '1')->assertSee('data-quote-template="executive"', false);
        $second = $this->post($public.'/download', [], $key)->assertOk();
        expect(file_get_contents($second->baseResponse->getFile()->getPathname()))->toContain('executive');
        $this->post($public.'/download', [], $key)->assertOk();
        expect($made)->toHaveCount(2)->and(end($made))->toBe('executive');

        $this->post($public.'/download', [], ['Authorization' => 'Bearer '.str_repeat('a', 64)])->assertNotFound();
        expect($made)->toHaveCount(2);
    } finally {
        File::deleteDirectory(storage_path('app/private/quotations/'.$fixture['tenant']->id));
    }
});

test('a server without a PDF renderer still offers the browser\'s own Save as PDF', function () {
    $fixture = $this->entitlementFixture();
    $state = BoqWorkspaceFixture::make($fixture);
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    $this->partialMock(QuotationPdf::class, fn ($pdf) => $pdf->shouldReceive('hasRenderer')->andReturnFalse());
    $saved = $this->postJson("http://app.atelier.test/api/v1/boqs/{$state['scope']['document']}/snapshot", ['revision' => 4, 'reason' => 'Quote', 'request_key' => (string) Str::uuid()])->assertOk()->json('version');
    $quote = $this->postJson('http://app.atelier.test/api/v1/quotations', ['version' => $saved, 'request_key' => (string) Str::uuid()])->assertCreated()->json('quotation');
    $share = $this->postJson("http://app.atelier.test/api/v1/quotations/{$quote}/delivery/link", ['revision' => 1, 'request_key' => (string) Str::uuid()])->assertCreated()->json('url');
    $public = 'http://forms.atelier.test/quotation/'.basename(parse_url($share, PHP_URL_PATH));
    $key = ['Authorization' => 'Bearer '.parse_url($share, PHP_URL_FRAGMENT)];

    $this->post($public.'/document', [], $key)->assertOk()->assertHeader('X-Pdf-Available', '0');
    $this->post($public.'/download', [], $key)->assertNotFound();
});
