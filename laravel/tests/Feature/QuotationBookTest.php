<?php

// The quotation as a small book: a cover with the studio's banner, the items, and the terms with the signature on the last page.
// It has one colour, that of the workspace theme, everywhere it is seen: in the workspace, behind the client's link and in both PDFs.

use App\Domain\Boq\QuotationBranding;
use App\Domain\Boq\QuotationTemplates;
use App\Domain\Tenancy\ClientTheme;
use App\Domain\Tenancy\PaperColors;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\BoqDeskFixture as Desk;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;
use Tests\TestCase;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

beforeEach(fn () => Storage::fake('local'));

function bookTheme(array $studio, string $theme, ?string $colour = null): void
{
    DB::table('tenants')->where('id', $studio['tenant'])->update(['ui_theme' => $theme, 'ui_theme_color' => $colour]);
}

/** The variables of the paper, as every way out gets them. */
function bookPaper(object $quote): array
{
    $row = DB::table('boq_quotations')->where('id', $quote->id)->first();

    return ['snapshot' => json_decode($row->snapshot, true), 'templateKey' => $row->template, 'statusLabel' => 'Sent', 'fontData' => ''] + app(QuotationBranding::class)->of($row);
}

/** What the client gets behind the web link. */
function bookOfClient(TestCase $test, object $quote): string
{
    $link = $test->postJson(Desk::APP.'/api/v1/quotations/'.$quote->public_id.'/delivery/link', ['revision' => DB::table('boq_quotations')->where('id', $quote->id)->value('revision'), 'request_key' => (string) Str::uuid()])->assertSuccessful()->json('url');

    return (string) $test->post('http://forms.atelier.test/quotation/'.basename((string) parse_url($link, PHP_URL_PATH)).'/document', [], ['Authorization' => 'Bearer '.parse_url($link, PHP_URL_FRAGMENT)])->assertOk()->getContent();
}

/** A photo of ink on white paper, or a picture for the cover. */
function bookPicture(string $kind, int $width = 1600, int $height = 900, bool $ink = true): UploadedFile
{
    $image = imagecreatetruecolor($width, $height);
    imagefill($image, 0, 0, (int) imagecolorallocate($image, 255, 255, 255));
    $ink && imagefilledellipse($image, intdiv($width, 2), intdiv($height, 2), intdiv($width, 2), intdiv($height, 3), (int) imagecolorallocate($image, 20, 30, 80));
    ob_start();
    imagepng($image);

    return UploadedFile::fake()->createWithContent($kind.'.png', (string) ob_get_clean());
}

test('the colours of paper are those of the themes, in PHP, in the paper sheet and in the panel', function () {
    $paper = file_get_contents(resource_path('css/paper-colors.css'));
    $panel = file_get_contents(resource_path('css/themes.css'));
    foreach (ClientTheme::cases() as $theme) {
        if ($theme === ClientTheme::Custom) {
            continue;
        }
        [$main, $deep] = PaperColors::THEMES[$theme->value];
        expect($paper)->toContain("[data-paper='{$theme->value}'] { --paper: {$main}; --paper-deep: {$deep}; }")
            ->and(preg_match('/'.($theme === ClientTheme::Ivory ? '--theme-primary: '.$deep.';.*?--theme-btn-end: '.$main : "data-client-theme='{$theme->value}'\\][^{]*\\{[^}]*--theme-primary: {$deep};[^}]*--theme-btn-end: {$main}").';/s', $panel))->toBe(1, $theme->value);
    }
    expect(array_keys(PaperColors::THEMES))->toEqualCanonicalizing(array_values(array_diff(array_column(ClientTheme::cases(), 'value'), ['custom'])));
});

test('one colour everywhere: that of the workspace theme, whatever the design', function (string $theme, ?string $colour) {
    [$studio, , , $quote] = Desk::quoted($this, 'sent');
    bookTheme($studio, $theme, $colour);
    $expected = PaperColors::of(ClientTheme::from($theme), $colour);
    Desk::as($this, $studio, 'owner');

    foreach ([array_key_first(QuotationTemplates::all()), array_key_last(QuotationTemplates::all())] as $design) {
        DB::table('boq_quotations')->where('id', $quote->id)->update(['template' => $design]);
        $chromium = view('workspace.quotations.print', bookPaper($quote))->render();
        $php = view('workspace.quotations.print-portable', bookPaper($quote))->render();
        $pages = ['workspace' => (string) $this->get(Desk::APP.'/quotations/'.$quote->public_id)->assertOk()->getContent(), 'link' => bookOfClient($this, $quote), 'Chromium' => $chromium];
        foreach ($pages as $where => $html) {
            expect(str_contains($html, 'data-quote-template="'.$design.'" data-paper="'.$theme.'"'))->toBeTrue($where.' '.$design)
                ->and(str_contains($html, 'data-paper-custom="'.$expected['custom'].'"'))->toBe($expected['custom'] !== null, $where);
        }
        expect($php)->toContain($expected['main'])->toContain($expected['deep']);
        // No other theme's colour is on the page PHP writes.
        foreach (array_diff_key(PaperColors::THEMES, [$theme => 1]) as $other) {
            $other[0] === $expected['main'] || expect($php)->not->toContain($other[0]);
        }
    }
})->with(['Indigo' => ['ivory', null], 'Emerald' => ['emerald', null], 'Amber' => ['amber', null], 'dark Carbon' => ['carbon', null], 'dark Ember' => ['ember', null], 'own colour' => ['custom', '#b45309'], 'own colour, too light' => ['custom', '#ffee88']]);

test('the cover, the last page and the footers say who the quotation is from', function (array $company, string $identity, bool $pictures) {
    [$studio, , , $quote] = Desk::quoted($this, 'sent');
    $quote = Desk::rewrite($quote, function (array $snapshot) use ($company): array {
        $snapshot['company'] = $company + $snapshot['company'];
        $snapshot['terms_conditions'] = "First own term\nSecond own term";

        return $snapshot;
    });
    Desk::as($this, $studio, 'owner');
    if ($pictures) {
        $this->post(Desk::APP.'/settings/appearance/document/quotation_banner', ['quotation_banner' => bookPicture('banner')])->assertSessionHasNoErrors()->assertRedirect();
        $this->post(Desk::APP.'/settings/appearance/document/signature', ['signature' => bookPicture('signature', 600, 200)])->assertSessionHasNoErrors()->assertRedirect();
    }
    $paper = bookPaper($quote);
    $by = DB::table('users')->where('id', DB::table('boq_quotations')->where('id', $quote->id)->value('created_by'))->value('name');
    expect($paper['banner'] !== null)->toBe($pictures)->and($paper['signature'] !== null)->toBe($pictures);

    foreach (['link' => bookOfClient($this, $quote), 'Chromium' => view('workspace.quotations.print', $paper)->render(), 'PHP' => view('workspace.quotations.print-portable', $paper)->render()] as $where => $html) {
        $words = html_entity_decode(preg_replace('/\s+/', ' ', strip_tags(preg_replace('#<style.*?</style>#s', '', $html))));
        $number = (string) $paper['snapshot']['number'];
        // First the cover: the studio, who prepared it and for whom. At the very end: the terms, then the signatures.
        expect(stripos($words, 'Prepared by'))->toBeLessThan(stripos($words, 'Grand total', stripos($words, 'Prepared by')) ?: PHP_INT_MAX, $where)
            ->and(str_contains($words, $by))->toBeTrue($where)->and(str_contains($words, 'Alpha Client'))->toBeTrue($where)
            ->and(substr_count($words, $identity))->toBeGreaterThanOrEqual($where === 'PHP' ? 1 : 2, $where) // PHP writes the footer of the inner pages itself, outside this page
            ->and(strrpos($words, 'First own term'))->toBeGreaterThan(strrpos($words, 'Amount in words'), $where)
            ->and(strrpos($words, 'Authorized Studio Signatory'))->toBeGreaterThan(strrpos($words, 'Second own term'), $where)
            ->and(str_contains($words, $number))->toBeTrue($where)
            ->and($paper['banner'] !== null && str_contains($html, $paper['banner']))->toBe($pictures, $where)
            ->and($paper['signature'] !== null && str_contains($html, $paper['signature']))->toBe($pictures, $where)
            ->and($html)->not->toContain('studio-documents/')->not->toContain('First own term</li>'.PHP_EOL.'<li>First own term');
    }
})->with([
    'with a GST number, banner and signature' => [['gstin' => '27ABCDE1234F1Z5'], 'GSTIN 27ABCDE1234F1Z5', true],
    'with a GST number only' => [['gstin' => '27ABCDE1234F1Z5'], 'GSTIN 27ABCDE1234F1Z5', false],
    'without a GST number' => [['gstin' => null], 'Quotation ID Q-', false],
    'without anything but a name' => [['gstin' => '', 'tagline' => null, 'address' => null, 'phone' => null, 'email' => null], 'Quotation ID Q-', true],
]);

test('a new theme colour, banner, signature or logo asks for a new PDF, a new text of the page does not', function () {
    [$studio] = Desk::quoted($this, 'sent');
    $brand = app(QuotationBranding::class);
    $looks = [$brand->look($studio['tenant'])];
    expect($brand->look($studio['tenant']))->toBe($looks[0]);

    bookTheme($studio, 'emerald');
    $looks[] = $brand->look($studio['tenant']);
    bookTheme($studio, 'custom', '#b45309');
    $looks[] = $brand->look($studio['tenant']);
    Desk::as($this, $studio, 'owner');
    foreach ([['quotation_banner', 1600, 900], ['quotation_banner', 1600, 900], ['signature', 600, 200]] as [$kind, $width, $height]) {
        $this->post(Desk::APP.'/settings/appearance/document/'.$kind, [$kind => bookPicture($kind, $width, $height)])->assertSessionHasNoErrors();
        $looks[] = $brand->look($studio['tenant']);
    }
    $this->delete(Desk::APP.'/settings/appearance/document/signature')->assertSessionHasNoErrors();
    $looks[] = $brand->look($studio['tenant']);
    // Taking the signature away gives back the paper of before it.
    expect(array_unique($looks))->toHaveCount(6)->and($looks[6])->toBe($looks[4]);
});

test('a banner or signature that does not fit is refused in plain words', function (string $kind, UploadedFile $file, string $says) {
    $studio = Desk::studio($this);
    Desk::as($this, $studio, 'owner');

    $this->postJson(Desk::APP.'/settings/appearance/document/'.$kind, [$kind => $file])->assertUnprocessable()->assertJsonValidationErrors([$kind => $says]);
    expect(Storage::disk('local')->allFiles('studio-documents'))->toBe([]);
})->with([
    'too small a banner' => ['quotation_banner', fn () => bookPicture('banner', 500, 280), 'too small'],
    'a page of text as banner' => ['quotation_banner', fn () => UploadedFile::fake()->createWithContent('banner.png', '<?php echo 1;'), 'Upload a'],
    'an empty signature' => ['signature', fn () => bookPicture('blank', 600, 200, false), 'No signature could be seen'],
]);

test('only who looks after the company changes the pictures', function (string $who, bool $may) {
    [$studio, , , $quote] = Desk::quoted($this, 'sent');
    Desk::as($this, $studio, $who);

    $page = $this->get(Desk::APP.'/quotations/'.$quote->public_id)->assertOk();
    expect(str_contains($page->getContent(), 'settings/appearance#quotation_banner'))->toBe($may);
    $answer = $this->post(Desk::APP.'/settings/appearance/document/signature', ['signature' => bookPicture('signature', 600, 200)]);
    $may ? $answer->assertSessionHasNoErrors()->assertRedirect() : $answer->assertForbidden();
    expect(count(Storage::disk('local')->allFiles('studio-documents')))->toBe($may ? 1 : 0);
})->with(['Owner' => ['owner', true], 'BOQ Lead' => ['bela', false], 'BOQ Maker' => ['esha', false], 'viewer' => ['vera', false]]);

test('a picture of another studio is never on the paper, whatever the settings say', function (string $path) {
    [$studio, , , $quote] = Desk::quoted($this, 'sent');
    [$own, $other] = [$studio['tenant'], $studio['tenant'] + 1];
    Storage::disk('local')->put('studio-documents/'.$other.'/signature-abc.png', bookPicture('signature', 60, 20)->getContent());
    Storage::disk('local')->put('studio-documents/'.$own.'/quotation_banner-abc.png', bookPicture('banner')->getContent());
    $file = strtr($path, ['{own}' => (string) $own, '{other}' => (string) $other]);
    DB::table('workspace_settings')->updateOrInsert(['tenant_id' => $own], ['preferences' => json_encode(['signature_path' => $file, 'quotation_banner_path' => $file]), 'updated_by' => $studio['owner']->user->id, 'updated_at' => now(), 'created_at' => now()]);

    expect(bookPaper($quote)['signature'])->toBeNull();
    str_contains($path, 'quotation_banner') || expect(bookPaper($quote)['banner'])->toBeNull();
})->with(['another studio' => ['studio-documents/{other}/signature-abc.png'], 'a way around' => ['studio-documents/{own}/../{other}/signature-abc.png'],
    'the banner as signature' => ['studio-documents/{own}/quotation_banner-abc.png'], 'a missing file' => ['studio-documents/{own}/signature-gone.png'], 'a secret file' => ['../../.env']]);
