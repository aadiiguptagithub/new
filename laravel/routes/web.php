<?php

use App\Http\Controllers\BrandAssetController;
use App\Http\Controllers\LocationLookupController;
use App\Http\Controllers\Website\LeadIntegrationWebhookController;
use App\Http\Controllers\Website\PublicInvoiceController;
use App\Http\Controllers\Website\PublicQuestionnaireController;
use App\Http\Controllers\Website\PublicQuotationController;
use App\Http\Controllers\Website\PublicWidgetController;
use App\Http\Controllers\Website\StorefrontController;
use App\Http\Controllers\Website\WebsiteContactController;
use App\Http\Controllers\Website\WhatsAppLinkWebhookController;
use App\Http\Controllers\Website\WhatsAppWebhookController;
use App\Support\FriendlyUrl;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

$singleHost = config('tenancy.single_host');
if (! $singleHost && in_array(config('tenancy.website_host'), [config('tenancy.platform_host'), config('tenancy.workspace_host'), config('tenancy.forms_host')], true)) {
    throw new LogicException('The public website must have its own host.');
}

Route::domain($singleHost ?: config('tenancy.website_host'))->name('website.')->group(function () {
    Route::get('/brand-asset/{kind}', BrandAssetController::class)->whereIn('kind', ['logo', 'favicon'])->name('brand.asset');
    // Four fixed pages plus the software list, whose pages come from SaaS Admin.
    // Sign in and Register hand over to the user panel.
    Route::get('/', [StorefrontController::class, 'home'])->name('home');
    Route::get('/features', [StorefrontController::class, 'features'])->name('features');
    Route::get('/integrations', [StorefrontController::class, 'integrations'])->name('integrations');
    Route::get('/pricing', [StorefrontController::class, 'pricing'])->name('pricing');
    Route::get('/software', [StorefrontController::class, 'software'])->name('software');
    Route::get('/software/{software}', [StorefrontController::class, 'softwareShow'])->where('software', '[a-z0-9]+(?:-[a-z0-9]+)*')->name('software.show');
    Route::get('/software-image/{file}', [StorefrontController::class, 'softwareImage'])->where('file', '[a-z0-9-]+\.(?:png|jpe?g|webp)')->name('software.image');
    Route::get('/plans', [StorefrontController::class, 'plans'])->name('plans');
    Route::get('/sign-in', [StorefrontController::class, 'signIn'])->name('sign-in');
    Route::get('/sign-up', [StorefrontController::class, 'signUp'])->name('sign-up');
    Route::get('/get-started', [StorefrontController::class, 'register'])->name('get-started');
    Route::get('/register', [StorefrontController::class, 'register'])->name('register');
    // The form is a pop-up on every page; somebody who types the address gets it open on the home page.
    Route::get('/contact', [StorefrontController::class, 'contact'])->name('contact.open');
    Route::post('/contact', WebsiteContactController::class)->middleware('throttle:website-contact')->name('contact');
    Route::get('/checkout/{order}/pay', [StorefrontController::class, 'start'])->where('order', FriendlyUrl::PATTERN)->middleware('signed')->name('checkout.pay');
    Route::get('/checkout/{order}/start', [StorefrontController::class, 'start'])->where('order', FriendlyUrl::PATTERN)->middleware('signed')->name('checkout.start');
    Route::get('/checkout/{order}', [StorefrontController::class, 'show'])->where('order', FriendlyUrl::PATTERN)->name('checkout.show');
    Route::post('/checkout/{order}/verify', [StorefrontController::class, 'verify'])->where('order', FriendlyUrl::PATTERN)->middleware('throttle:billing-verify')->name('checkout.verify');
});

Route::domain($singleHost ?: config('tenancy.forms_host'))->prefix($singleHost ? 'forms' : '')->name('public.')
    ->withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, PreventRequestForgery::class])->group(function () {
        // Canonical public routes (accepting `{studio}-{client}-{short12}` AND raw ULID)
        Route::get('/q/{share}', [PublicQuestionnaireController::class, 'show'])->where('share', FriendlyUrl::PATTERN)->name('questionnaire.show');
        Route::get('/brief/{studio}/{share}', [PublicQuestionnaireController::class, 'showStudio'])->where(['studio' => FriendlyUrl::STUDIO_PATTERN, 'share' => FriendlyUrl::PATTERN])->name('questionnaire.brief');

        Route::get('/quotation/{share}', [PublicQuotationController::class, 'show'])->where('share', FriendlyUrl::PATTERN)->name('quotation.show');
        Route::get('/quotation/{share}/pdf', [PublicQuotationController::class, 'downloadDirect'])->where('share', FriendlyUrl::PATTERN)->middleware(['signed', 'throttle:public-crm'])->name('quotation.pdf');
        // PDF-only quotations: the signed page where the client writes the change they want.
        Route::get('/quotation-note/{quote}', [PublicQuotationController::class, 'note'])->whereUlid('quote')->middleware(['signed', 'throttle:public-crm'])->name('quotation.note');
        Route::post('/quotation-note/{quote}', [PublicQuotationController::class, 'noteStore'])->whereUlid('quote')->middleware(['signed', 'throttle:quotation-remark'])->name('quotation.note.store');
        Route::get('/proposal/{studio}/{share}', [PublicQuotationController::class, 'showStudio'])->where(['studio' => FriendlyUrl::STUDIO_PATTERN, 'share' => FriendlyUrl::PATTERN])->name('quotation.proposal');

        // The subscription invoice behind the link in its email. The controller checks the signature, so that an old link says so.
        Route::middleware('throttle:public-crm')->where(['number' => 'ABQ-(?:MN|RZ|RC)-[A-Z0-9]{1,26}'])->group(function () {
            Route::get('/invoice/{number}', [PublicInvoiceController::class, 'show'])->name('invoice.show');
            Route::get('/invoice/{number}/pdf', [PublicInvoiceController::class, 'pdf'])->name('invoice.pdf');
        });

        Route::middleware('throttle:120,1')->group(function () {
            Route::get('/widget/{form}/popup.js', [PublicWidgetController::class, 'popupScript'])->where('form', FriendlyUrl::PATTERN)->name('widget.popup-js');
            Route::get('/widget/{form}/palette.css', [PublicWidgetController::class, 'paletteCss'])->where('form', FriendlyUrl::PATTERN)->name('widget.palette-css');
            Route::get('/widget/{form}', [PublicWidgetController::class, 'show'])->where('form', FriendlyUrl::PATTERN)->name('widget.show');
            Route::options('/widget/{form}', [PublicWidgetController::class, 'preflight'])->where('form', FriendlyUrl::PATTERN)->name('widget.preflight');
            Route::get('/enquiry/{studio}/{form}', [PublicWidgetController::class, 'showStudio'])->where(['studio' => FriendlyUrl::STUDIO_PATTERN, 'form' => FriendlyUrl::PATTERN])->name('widget.enquiry');

            Route::get('/capture/{siteKey}/forms.js', [LeadIntegrationWebhookController::class, 'captureScript'])
                ->where('siteKey', 'ssk_[a-z0-9]{16,40}')->name('integrations.capture-js');
            Route::options('/lead-capture/{siteKey}', [LeadIntegrationWebhookController::class, 'siteCapturePreflight'])
                ->where('siteKey', 'ssk_[a-z0-9]{16,40}')->name('integrations.site-capture.preflight');
        });
        // Messages, delivery reports and template reviews from the WhatsApp Cloud API.
        Route::middleware('throttle:whatsapp-webhook')->controller(WhatsAppWebhookController::class)->group(function () {
            Route::get('/webhooks/whatsapp/{channel}', 'verify')->whereUlid('channel')->name('whatsapp.webhook');
            Route::post('/webhooks/whatsapp/{channel}', 'receive')->whereUlid('channel')->name('whatsapp.webhook.receive');
        });
        // The same news for numbers linked with a QR code, from the program in whatsapp-bridge/.
        Route::post('/webhooks/whatsapp-link/{channel}', WhatsAppLinkWebhookController::class)->whereUlid('channel')->middleware('throttle:whatsapp-webhook')->name('whatsapp.link-webhook');

        Route::get('/webhooks/lead-intake/meta/{connection}', [LeadIntegrationWebhookController::class, 'metaVerify'])
            ->whereUlid('connection')->middleware('throttle:public-crm')->name('integrations.meta.verify');

        Route::middleware('throttle:public-crm')->group(function () {
            Route::post('/quotation/{share}/document', [PublicQuotationController::class, 'document'])->where('share', FriendlyUrl::PATTERN)->name('quotation.document');
            Route::post('/quotation/{share}/download', [PublicQuotationController::class, 'download'])->where('share', FriendlyUrl::PATTERN)->name('quotation.download');
            Route::post('/quotation/{share}/remark', [PublicQuotationController::class, 'remark'])->where('share', FriendlyUrl::PATTERN)->middleware('throttle:quotation-remark')->name('quotation.remark');
            Route::post('/proposal/{studio}/{share}/document', [PublicQuotationController::class, 'documentStudio'])->where(['studio' => FriendlyUrl::STUDIO_PATTERN, 'share' => FriendlyUrl::PATTERN])->name('quotation.proposal.document');
            Route::post('/proposal/{studio}/{share}/download', [PublicQuotationController::class, 'downloadStudio'])->where(['studio' => FriendlyUrl::STUDIO_PATTERN, 'share' => FriendlyUrl::PATTERN])->name('quotation.proposal.download');

            Route::post('/widget/{form}', [PublicWidgetController::class, 'submit'])->where('form', FriendlyUrl::PATTERN)->name('widget.submit');
            Route::post('/enquiry/{studio}/{form}', [PublicWidgetController::class, 'submitStudio'])->where(['studio' => FriendlyUrl::STUDIO_PATTERN, 'form' => FriendlyUrl::PATTERN])->name('widget.enquiry.submit');

            Route::middleware('throttle:20,1')->group(function () {
                Route::get('/location/search', [LocationLookupController::class, 'search'])->name('location.search');
                Route::get('/location/reverse', [LocationLookupController::class, 'reverse'])->name('location.reverse');
            });
            Route::post('/q/{share}/fields', [PublicQuestionnaireController::class, 'fields'])->where('share', FriendlyUrl::PATTERN)->name('questionnaire.fields');
            Route::post('/q/{share}/answers', [PublicQuestionnaireController::class, 'submit'])->where('share', FriendlyUrl::PATTERN)->name('questionnaire.submit');
            Route::post('/brief/{studio}/{share}/fields', [PublicQuestionnaireController::class, 'fieldsStudio'])->where(['studio' => FriendlyUrl::STUDIO_PATTERN, 'share' => FriendlyUrl::PATTERN])->name('questionnaire.brief.fields');
            Route::post('/brief/{studio}/{share}/answers', [PublicQuestionnaireController::class, 'submitStudio'])->where(['studio' => FriendlyUrl::STUDIO_PATTERN, 'share' => FriendlyUrl::PATTERN])->name('questionnaire.brief.submit');

            Route::post('/lead-capture/{siteKey}', [LeadIntegrationWebhookController::class, 'siteCaptureSubmit'])
                ->where('siteKey', 'ssk_[a-z0-9]{16,40}')->name('integrations.site-capture');
            Route::post('/webhooks/lead-intake/meta/{connection}', [LeadIntegrationWebhookController::class, 'metaWebhook'])
                ->whereUlid('connection')->name('integrations.meta.webhook');
            Route::post('/webhooks/lead-intake/google-ads/{connection}', [LeadIntegrationWebhookController::class, 'googleLeadWebhook'])
                ->whereUlid('connection')->name('integrations.google.webhook');
            Route::post('/webhooks/lead-intake/{provider}/{connection}', [LeadIntegrationWebhookController::class, 'serverWebhook'])
                ->whereIn('provider', ['website', 'wordpress'])
                ->whereUlid('connection')
                ->name('integrations.server-webhook');
        });
    });

Route::domain($singleHost ?: config('tenancy.platform_host'))->prefix($singleHost ? 'saas-admin' : '')->name('platform.')->group(function () {
    Route::get('/brand-asset/{kind}', BrandAssetController::class)->whereIn('kind', ['logo', 'favicon'])->name('brand.asset');
    $withAccountSecurity = true;
    require __DIR__.'/auth.php';
    require __DIR__.'/platform.php';
});
Route::domain($singleHost ?: config('tenancy.workspace_host'))->prefix($singleHost ? 'app' : '')->name('workspace.')->group(function () {
    Route::get('/brand-asset/{kind}', BrandAssetController::class)->whereIn('kind', ['logo', 'favicon'])->name('brand.asset');
    // The workspace has no Account Security page; only SaaS Admin keeps it.
    $withAccountSecurity = false;
    require __DIR__.'/auth.php';
    require __DIR__.'/workspace.php';
});
