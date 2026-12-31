<?php

use App\Domain\Integrations\IntegrationCatalog;
use App\Http\Controllers\AiConnectController;
use App\Http\Controllers\Auth\EmailOtpController;
use App\Http\Controllers\Auth\WorkspaceTokenController;
use App\Http\Controllers\LocationLookupController;
use App\Http\Controllers\SupportTicketController;
use App\Http\Controllers\Ui\NotificationsController;
use App\Http\Controllers\Ui\PreviewController;
use App\Http\Controllers\Workspace\ActivityLogController;
use App\Http\Controllers\Workspace\AnalyticsController;
use App\Http\Controllers\Workspace\AppearanceController;
use App\Http\Controllers\Workspace\BankTransferController;
use App\Http\Controllers\Workspace\BillingOrderController;
use App\Http\Controllers\Workspace\BoqCalculationController;
use App\Http\Controllers\Workspace\BoqDeskController;
use App\Http\Controllers\Workspace\BoqQuotationController;
use App\Http\Controllers\Workspace\BoqRequestController;
use App\Http\Controllers\Workspace\BoqTemplateController;
use App\Http\Controllers\Workspace\BoqWorkspaceController;
use App\Http\Controllers\Workspace\CallLogSyncController;
use App\Http\Controllers\Workspace\CatalogueController;
use App\Http\Controllers\Workspace\ClientDocumentController;
use App\Http\Controllers\Workspace\ClientProjectController;
use App\Http\Controllers\Workspace\CrmDashboardController;
use App\Http\Controllers\Workspace\DashboardController;
use App\Http\Controllers\Workspace\DashboardDetailController;
use App\Http\Controllers\Workspace\FoundationController;
use App\Http\Controllers\Workspace\LeadActivityController;
use App\Http\Controllers\Workspace\LeadController;
use App\Http\Controllers\Workspace\LeadConversionController;
use App\Http\Controllers\Workspace\LeadDistributionController;
use App\Http\Controllers\Workspace\LeadFormController;
use App\Http\Controllers\Workspace\LeadIntegrationsController;
use App\Http\Controllers\Workspace\LeadQuotationController;
use App\Http\Controllers\Workspace\LiveWorkspaceController;
use App\Http\Controllers\Workspace\MobileDeviceTokenController;
use App\Http\Controllers\Workspace\ProfileController;
use App\Http\Controllers\Workspace\QuotationDeliveryController;
use App\Http\Controllers\Workspace\RegistrationController;
use App\Http\Controllers\Workspace\SiteVisitClientNotesController;
use App\Http\Controllers\Workspace\SiteVisitLocationController;
use App\Http\Controllers\Workspace\SiteVisitWorkflowController;
use App\Http\Controllers\Workspace\StudioDataController;
use App\Http\Controllers\Workspace\TaxonomyController;
use App\Http\Controllers\Workspace\TeamCallController;
use App\Http\Controllers\Workspace\TeamRoleController;
use App\Http\Controllers\Workspace\TenantSwitchController;
use App\Http\Controllers\Workspace\TenantTokenController;
use App\Http\Controllers\Workspace\WhatsApp\CampaignController as WhatsAppCampaignController;
use App\Http\Controllers\Workspace\WhatsApp\ConnectionController as WhatsAppConnectionController;
use App\Http\Controllers\Workspace\WhatsApp\ConversationController as WhatsAppConversationController;
use App\Http\Controllers\Workspace\WhatsApp\TemplateController as WhatsAppTemplateController;
use App\Http\Controllers\Workspace\WhatsApp\WhatsAppPageController;
use App\Http\Controllers\Workspace\WidgetStudioController;
use App\Http\Controllers\Workspace\WorkedLeadsController;
use App\Http\Controllers\Workspace\WorkspaceSearchController;
use App\Http\Controllers\Workspace\WorkspaceSettingsController;
use App\Http\Middleware\AuthorizeCrmWrite;
use App\Support\FriendlyUrl;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

Route::get('/register', [RegistrationController::class, 'create'])->name('register');
Route::post('/register', [RegistrationController::class, 'store'])->middleware('throttle:register')->name('register.store');
Route::get('/register/verify-otp', [EmailOtpController::class, 'showRegister'])->name('register.otp');
Route::post('/register/verify-otp', [EmailOtpController::class, 'verifyRegister'])->middleware('throttle:otp')->name('register.otp.verify');
Route::post('/register/verify-otp/resend', [EmailOtpController::class, 'resendRegister'])->middleware('throttle:otp-resend')->name('register.otp.resend');
Route::get('/login/workspace-token', [WorkspaceTokenController::class, 'show'])->name('login.token');
Route::post('/login/workspace-token', [WorkspaceTokenController::class, 'verify'])->middleware('throttle:otp')->name('login.token.verify');

Route::post('/tenants/switch', TenantSwitchController::class)->middleware(['panel.auth', 'panel.verified'])->name('tenants.switch');
Route::middleware(['panel.auth', 'panel.verified'])->group(function () {
    Route::get('/workspace-token', [TenantTokenController::class, 'show'])->name('tenant-token.show');
    Route::post('/workspace-token', [TenantTokenController::class, 'verify'])->middleware('throttle:confirm-access')->name('tenant-token.verify');
});
Route::get('/team/invitations/{membership}/accept', [TeamRoleController::class, 'showInvitation'])
    ->where('membership', FriendlyUrl::PATTERN)
    ->middleware(['panel.auth', 'panel.verified', 'signed', 'throttle:30,1'])
    ->name('team.invitations.accept');
Route::post('/team/invitations/{membership}/accept', [TeamRoleController::class, 'acceptInvitation'])
    ->where('membership', FriendlyUrl::PATTERN)
    ->middleware(['panel.auth', 'panel.verified', 'signed', 'throttle:crm-write'])
    ->name('team.invitations.accept.store');

Route::middleware(['panel.auth', 'panel.verified', 'tenant', 'throttle:versioned-api', AuthorizeCrmWrite::class])->group(function () {
    // Workspace settings & appearance
    Route::get('/settings/workspace', [WorkspaceSettingsController::class, 'edit'])->name('settings.edit');
    Route::patch('/settings/workspace', [WorkspaceSettingsController::class, 'update'])->middleware('throttle:crm-write')->name('settings.update');
    Route::get('/settings/workspace/export', [WorkspaceSettingsController::class, 'export'])->name('settings.export');
    Route::get('/settings/appearance', [AppearanceController::class, 'edit'])->name('appearance.edit');
    Route::patch('/settings/appearance', [AppearanceController::class, 'update'])->middleware('throttle:crm-write')->name('appearance.update');
    Route::post('/settings/appearance/logo', [AppearanceController::class, 'uploadLogo'])->middleware('throttle:crm-write')->name('appearance.logo.upload');
    Route::delete('/settings/appearance/logo', [AppearanceController::class, 'removeLogo'])->middleware('throttle:crm-write')->name('appearance.logo.remove');
    Route::post('/settings/appearance/document/{kind}', [AppearanceController::class, 'uploadDocumentImage'])->middleware('throttle:crm-write')->name('appearance.document.upload');
    Route::delete('/settings/appearance/document/{kind}', [AppearanceController::class, 'removeDocumentImage'])->middleware('throttle:crm-write')->name('appearance.document.remove');
    Route::get('/workspace-brand/logo', [AppearanceController::class, 'serveLogo'])->name('appearance.logo');
    Route::get('/workspace-brand/theme-{hex}.css', [AppearanceController::class, 'themeCss'])->where('hex', '[0-9a-f]{6}')->name('appearance.theme-css');
    Route::post('/settings/appearance/favicon', [AppearanceController::class, 'uploadFavicon'])->middleware('throttle:crm-write')->name('appearance.favicon.upload');
    Route::delete('/settings/appearance/favicon', [AppearanceController::class, 'removeFavicon'])->middleware('throttle:crm-write')->name('appearance.favicon.remove');
    Route::patch('/settings/appearance/browser-title', [AppearanceController::class, 'updateBrowserTitle'])->middleware('throttle:crm-write')->name('appearance.title.update');
    Route::get('/workspace-brand/favicon', [AppearanceController::class, 'serveFavicon'])->name('appearance.favicon');

    // Private documents vault
    Route::get('/documents', [ClientDocumentController::class, 'index'])->name('documents.index');
    Route::post('/documents', [ClientDocumentController::class, 'store'])->middleware('throttle:crm-write')->name('documents.store');
    Route::get('/documents/{document}/download', [ClientDocumentController::class, 'download'])->where('document', FriendlyUrl::PATTERN)->middleware('signed')->name('documents.download');
    Route::post('/documents/{document}/archive', [ClientDocumentController::class, 'archive'])->where('document', FriendlyUrl::PATTERN)->middleware('throttle:crm-write')->name('documents.archive');

    // WhatsApp pages. Every controller answers 404 unless config('whatsapp.enabled') is on.
    Route::prefix('whatsapp')->name('whatsapp.')->controller(WhatsAppPageController::class)->group(function () {
        Route::get('/connections', 'connections')->name('connections');
        Route::get('/chats', 'chats')->name('chats');
        Route::get('/media/{message}', [WhatsAppConversationController::class, 'media'])->whereUlid('message')->name('media');
        Route::get('/templates', 'templates')->name('templates');
        Route::get('/templates/create', 'createTemplate')->name('templates.create');
        Route::get('/templates/{template}/edit', 'editTemplate')->whereUlid('template')->name('templates.edit');
        Route::get('/campaigns', 'campaigns')->name('campaigns');
        Route::get('/campaigns/create', 'createCampaign')->name('campaigns.create');
        Route::get('/campaigns/{campaign}', 'campaign')->whereUlid('campaign')->name('campaigns.show');
    });
    // The API behind those pages.
    Route::prefix('api/v1/whatsapp')->name('api.whatsapp.')->group(function () {
        Route::prefix('connections')->name('connections.')->controller(WhatsAppConnectionController::class)->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('/{channel}', 'show')->whereUlid('channel')->name('show');
            Route::get('/{channel}/link', 'linkState')->whereUlid('channel')->name('link-state');
            Route::middleware('throttle:crm-write')->group(function () {
                Route::post('/', 'store')->name('store');
                Route::patch('/defaults', 'defaults')->name('defaults');
                Route::patch('/{channel}', 'update')->whereUlid('channel')->name('update');
                Route::put('/{channel}/credentials', 'reconnect')->whereUlid('channel')->name('reconnect');
                Route::post('/link', 'link')->name('link');
                Route::post('/{channel}/link', 'relink')->whereUlid('channel')->name('relink');
                Route::post('/{channel}/test', 'test')->whereUlid('channel')->name('test');
                Route::post('/{channel}/{action}', 'act')->whereUlid('channel')->whereIn('action', ['default', 'pause', 'resume', 'disconnect'])->name('act');
            });
        });
        Route::prefix('conversations')->name('conversations.')->controller(WhatsAppConversationController::class)->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('/feed', 'feed')->name('feed');
            Route::get('/{conversation}', 'show')->whereUlid('conversation')->name('show');
            Route::post('/{conversation}/read', 'read')->whereUlid('conversation')->name('read');
            Route::middleware('throttle:whatsapp-send')->group(function () {
                Route::patch('/{conversation}', 'update')->whereUlid('conversation')->name('update');
                Route::post('/{conversation}/messages', 'send')->whereUlid('conversation')->name('send');
                Route::post('/{conversation}/messages/{message}/retry', 'retry')->whereUlid(['conversation', 'message'])->name('retry');
                Route::post('/{conversation}/messages/{message}/fetch', 'fetch')->whereUlid(['conversation', 'message'])->name('fetch');
                Route::post('/{conversation}/template', 'template')->whereUlid('conversation')->name('template');
                Route::post('/{conversation}/lead', 'lead')->whereUlid('conversation')->name('lead');
                Route::post('/lead/{lead}', 'start')->whereUlid('lead')->name('start');
            });
        });
        Route::prefix('templates')->name('templates.')->controller(WhatsAppTemplateController::class)->group(function () {
            Route::get('/', 'index')->name('index');
            Route::middleware('throttle:crm-write')->group(function () {
                Route::post('/', 'store')->name('store');
                Route::post('/sync', 'sync')->name('sync');
                Route::post('/{template}', 'update')->whereUlid('template')->name('update');
                Route::delete('/{template}', 'destroy')->whereUlid('template')->name('destroy');
                Route::post('/{template}/duplicate', 'duplicate')->whereUlid('template')->name('duplicate');
            });
        });
        Route::prefix('campaigns')->name('campaigns.')->controller(WhatsAppCampaignController::class)->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('/audience/contacts', 'people')->name('people');
            Route::get('/{campaign}', 'show')->whereUlid('campaign')->name('show');
            Route::middleware('throttle:crm-write')->group(function () {
                Route::post('/', 'store')->name('store');
                Route::post('/audience', 'audience')->name('audience');
                Route::post('/test', 'test')->name('test');
                Route::post('/{campaign}/{action}', 'act')->whereUlid('campaign')->whereIn('action', ['pause', 'resume'])->name('act');
            });
        });
    });

    // Calls of the BOQ team and the site visit team with their own clients. Sales, Manager and Owner log theirs on the lead.
    Route::get('/team-calls/{lead}', [TeamCallController::class, 'show'])->where('lead', FriendlyUrl::PATTERN)->name('team-calls.show');
    Route::post('/team-calls/{lead}', [TeamCallController::class, 'store'])->where('lead', FriendlyUrl::PATTERN)->middleware('throttle:crm-write')->name('team-calls.store');

    // Context switcher
    Route::get('/context/projects', [ClientProjectController::class, 'choices'])->name('project-context.choices');
    Route::get('/context/project', [ClientProjectController::class, 'choices'])->name('project-context.choices.legacy');
    Route::post('/context/project', [ClientProjectController::class, 'select'])->middleware('throttle:crm-write')->name('project-context.select');

    // Clients & Projects (with friendly `{client-slug}-{uid}` and `/edit` sub-pages)
    foreach (['clients', 'projects'] as $kind) {
        Route::get('/'.$kind, [ClientProjectController::class, 'index'])->defaults('kind', $kind)->name($kind.'.index');
        Route::get('/'.$kind.'/{record}/edit', [ClientProjectController::class, 'edit'])->defaults('kind', $kind)->where('record', FriendlyUrl::PATTERN)->name($kind.'.edit');
        Route::get('/'.$kind.'/{record}', [ClientProjectController::class, 'show'])->defaults('kind', $kind)->where('record', FriendlyUrl::PATTERN)->name($kind.'.show');
        Route::patch('/'.$kind.'/{record}', [ClientProjectController::class, 'update'])->defaults('kind', $kind)->where('record', FriendlyUrl::PATTERN)->middleware('throttle:crm-write')->name($kind.'.update');
    }
    Route::post('/clients/{record}/enquiries', [ClientProjectController::class, 'storeEnquiry'])->where('record', FriendlyUrl::PATTERN)->middleware('throttle:crm-write')->name('clients.enquiries.store');

    // Quotation-to-Client/Project conversion (friendly + legacy paths)
    Route::get('/quotations/{quote}/convert-to-project', [LeadConversionController::class, 'create'])->where('quote', FriendlyUrl::PATTERN)->name('conversions.create.friendly');
    Route::get('/quotations/{quote}/conversion', [LeadConversionController::class, 'create'])->where('quote', FriendlyUrl::PATTERN)->name('conversions.create');
    Route::post('/quotations/{quote}/convert-to-project', [LeadConversionController::class, 'store'])->where('quote', FriendlyUrl::PATTERN)->middleware('throttle:crm-write')->name('conversions.store.friendly');
    Route::get('/conversions/{conversion}', [LeadConversionController::class, 'show'])->where('conversion', FriendlyUrl::PATTERN)->name('conversions.show');
    Route::get('/api/v1/conversions/{conversion}', [LeadConversionController::class, 'show'])->where('conversion', FriendlyUrl::PATTERN)->name('api.conversions.show');
    foreach (['quotations' => 'conversions.', 'api/v1/quotations' => 'api.conversions.'] as $prefix => $name) {
        Route::post('/'.$prefix.'/{quote}/conversion', [LeadConversionController::class, 'store'])->where('quote', FriendlyUrl::PATTERN)->middleware('throttle:crm-write')->name($name.'store');
    }

    // Quotations & nested decision / PDF sub-pages
    foreach (['quotations' => 'quotations.', 'api/v1/quotations' => 'api.quotations.'] as $prefix => $name) {
        Route::prefix($prefix)->name($name)->group(function () use ($name) {
            Route::post('/{quote}/delivery/{mode}', [QuotationDeliveryController::class, 'store'])->where('quote', FriendlyUrl::PATTERN)->whereIn('mode', ['pdf', 'email', 'link'])->middleware('throttle:crm-write')->name('delivery');
            if ($name === 'quotations.') {
                Route::get('/{quote}/decision/{decision}', [BoqQuotationController::class, 'showDecision'])->where('quote', FriendlyUrl::PATTERN)->whereIn('decision', ['accept', 'reject'])->name('decision');
                Route::get('/{quote}/download.pdf', [QuotationDeliveryController::class, 'downloadDirectPdf'])->where('quote', FriendlyUrl::PATTERN)->middleware('throttle:crm-write')->name('pdf-direct');
                Route::post('/{quote}/share', [QuotationDeliveryController::class, 'share'])->where('quote', FriendlyUrl::PATTERN)->middleware('throttle:crm-write')->name('share');
                Route::post('/{quote}/mark-sent', [BoqQuotationController::class, 'markSent'])->where('quote', FriendlyUrl::PATTERN)->middleware('throttle:crm-write')->name('mark-sent');
                Route::get('/{quote}/pdf/{delivery}.pdf', [QuotationDeliveryController::class, 'download'])->where(['quote' => FriendlyUrl::PATTERN, 'delivery' => FriendlyUrl::PATTERN])->name('download');
                Route::get('/{quote}/documents/{delivery}', [QuotationDeliveryController::class, 'download'])->where(['quote' => FriendlyUrl::PATTERN, 'delivery' => FriendlyUrl::PATTERN])->name('download.legacy');
            } else {
                Route::get('/{quote}/documents/{delivery}', [QuotationDeliveryController::class, 'download'])->where(['quote' => FriendlyUrl::PATTERN, 'delivery' => FriendlyUrl::PATTERN])->name('download');
            }
            Route::post('/{quote}/documents/{delivery}/revoke', [QuotationDeliveryController::class, 'revoke'])->where(['quote' => FriendlyUrl::PATTERN, 'delivery' => FriendlyUrl::PATTERN])->middleware('throttle:crm-write')->name('revoke');
            Route::get('/', [BoqQuotationController::class, 'index'])->name('index');
            Route::get('/{quote}', [BoqQuotationController::class, 'show'])->where('quote', FriendlyUrl::PATTERN)->name('show');
            Route::post('/', [BoqQuotationController::class, 'store'])->middleware('throttle:crm-write')->name('store');
            Route::post('/{quote}/review/{step}', [BoqQuotationController::class, 'review'])->where('quote', FriendlyUrl::PATTERN)->whereIn('step', ['request', 'approve', 'return'])->middleware('throttle:crm-write')->name('review');
            Route::post('/{quote}/{operation}', [BoqQuotationController::class, 'mutate'])->where('quote', FriendlyUrl::PATTERN)->whereIn('operation', ['accept', 'reject', 'revise', 'reopen'])->middleware('throttle:crm-write')->name('mutate');
            Route::patch('/{quote}/template', [BoqQuotationController::class, 'updateTemplate'])->where('quote', FriendlyUrl::PATTERN)->middleware('throttle:crm-write')->name('template');
        });
    }

    // BOQ Builder & nested Trades / Saved Versions / Item Edit / Item Calculation / CSV Export
    Route::get('/boq-builder', [BoqWorkspaceController::class, 'builder'])->name('boq.builder');
    // A lead's page in the BOQ module: its BOQs, the hand-over, the handler's requirements and remarks, and the site report.
    Route::get('/boqs/leads/{lead}/{section?}', [BoqWorkspaceController::class, 'lead'])->where('lead', FriendlyUrl::PATTERN)
        ->whereIn('section', ['hand-over', 'requirements', 'remarks', 'site-report'])->name('boq.lead');
    Route::post('/boqs/leads/{lead}', [BoqWorkspaceController::class, 'storeQueued'])->where('lead', FriendlyUrl::PATTERN)->middleware('throttle:crm-write')->name('boq.lead.store');
    // Its old addresses under Leads.
    Route::get('/leads/{lead}/boqs', [BoqWorkspaceController::class, 'leadMoved'])->where('lead', FriendlyUrl::PATTERN)->name('boq.lead.legacy');
    Route::get('/leads/{lead}/boqs/site-visit', [BoqWorkspaceController::class, 'leadMoved'])->where('lead', FriendlyUrl::PATTERN)->defaults('section', 'site-report')->name('boq.lead.site-visit.legacy');
    Route::post('/leads/{lead}/boqs', [BoqWorkspaceController::class, 'storeQueued'])->where('lead', FriendlyUrl::PATTERN)->middleware('throttle:crm-write')->name('boq.lead.legacy.store');
    Route::post('/leads/{lead}/boq-transfer', [LeadController::class, 'transferToBoq'])->where('lead', FriendlyUrl::PATTERN)->middleware('throttle:crm-write')->name('leads.boq.transfer');
    Route::post('/boqs/open-lead', [BoqWorkspaceController::class, 'openLead'])->middleware('throttle:crm-write')->name('boq.open-lead');
    Route::get('/leads/{lead}/quotations/{quote}', [LeadQuotationController::class, 'show'])->where(['lead' => FriendlyUrl::PATTERN, 'quote' => FriendlyUrl::PATTERN])->name('leads.quotation');
    Route::post('/leads/{lead}/quotations/{quote}/{operation}', [LeadQuotationController::class, 'decide'])->where(['lead' => FriendlyUrl::PATTERN, 'quote' => FriendlyUrl::PATTERN])->whereIn('operation', ['accept', 'reject', 'reopen'])->middleware('throttle:crm-write')->name('leads.quotation.decide');
    Route::post('/boqs/leads/{lead}/maker', [BoqDeskController::class, 'assign'])->where('lead', FriendlyUrl::PATTERN)->middleware('throttle:crm-write')->name('boq.lead.maker');
    Route::post('/leads/{lead}/boqs/maker', [BoqDeskController::class, 'assign'])->where('lead', FriendlyUrl::PATTERN)->middleware('throttle:crm-write')->name('boq.lead.maker.legacy');
    Route::post('/leads/{lead}/boq', [BoqWorkspaceController::class, 'store'])->where('lead', FriendlyUrl::PATTERN)->middleware('throttle:crm-write')->name('leads.boq.store');
    foreach (['boqs' => 'boq.', 'api/v1/boqs' => 'api.boq.'] as $prefix => $name) {
        Route::prefix($prefix)->name($name)->group(function () use ($name) {
            Route::get('/', [BoqWorkspaceController::class, 'index'])->name('index');
            if ($name === 'boq.') {
                Route::get('/{scope}/trades', [BoqWorkspaceController::class, 'showTrades'])->where('scope', FriendlyUrl::PATTERN)->name('trades');
                Route::get('/{scope}/versions/{version}', [BoqWorkspaceController::class, 'showVersion'])->where(['scope' => FriendlyUrl::PATTERN, 'version' => FriendlyUrl::PATTERN])->name('version');
                Route::get('/{scope}/items/{line}/edit', [BoqWorkspaceController::class, 'showEditItem'])->where(['scope' => FriendlyUrl::PATTERN, 'line' => FriendlyUrl::PATTERN])->name('item.edit');
                Route::get('/{scope}/item-drawer', [BoqWorkspaceController::class, 'itemDrawer'])->where('scope', FriendlyUrl::PATTERN)->name('item.drawer');
                Route::get('/{scope}/item-catalogue', [BoqWorkspaceController::class, 'itemCatalogue'])->where('scope', FriendlyUrl::PATTERN)->middleware('throttle:boq-preview')->name('item.catalogue');
                Route::get('/{scope}/items/{line}/duplicate', [BoqWorkspaceController::class, 'showCopyItem'])->where(['scope' => FriendlyUrl::PATTERN, 'line' => FriendlyUrl::PATTERN])->name('item.copy');
                Route::get('/{scope}/items/{line}/calculation', [BoqCalculationController::class, 'show'])->where(['scope' => FriendlyUrl::PATTERN, 'line' => FriendlyUrl::PATTERN])->name('calculations.show');
                Route::post('/{scope}/items/{line}/calculation', [BoqCalculationController::class, 'save'])->where(['scope' => FriendlyUrl::PATTERN, 'line' => FriendlyUrl::PATTERN])->middleware('throttle:crm-write')->name('calculations.save');
                Route::get('/{scope}/export.csv', [BoqWorkspaceController::class, 'export'])->where('scope', FriendlyUrl::PATTERN)->name('export');
                Route::get('/{scope}/export', [BoqWorkspaceController::class, 'export'])->where('scope', FriendlyUrl::PATTERN)->name('export.legacy');
            } else {
                Route::get('/{scope}/export', [BoqWorkspaceController::class, 'export'])->where('scope', FriendlyUrl::PATTERN)->name('export');
            }
            Route::get('/{scope}', [BoqWorkspaceController::class, 'show'])->where('scope', FriendlyUrl::PATTERN)->name('show');
            Route::post('/{scope}/item-preview', [BoqWorkspaceController::class, 'previewItem'])->defaults('operation', 'item')->where('scope', FriendlyUrl::PATTERN)->middleware('throttle:boq-preview')->name('item-preview');
            Route::post('/{scope}/{operation}', [BoqWorkspaceController::class, 'mutate'])->where('scope', FriendlyUrl::PATTERN)->whereIn('operation', ['line', 'item', 'price-line', 'calculate-pending', 'remove-item', 'settings', 'snapshot', 'prepare-quotation'])->middleware('throttle:boq-write')->name('mutate');
        });
    }

    // Master BOQ Templates & Template Line Calculations
    foreach (['boq-templates' => 'calculations.', 'api/v1/boq-templates' => 'api.calculations.'] as $prefix => $name) {
        Route::prefix($prefix)->name($name)->group(function () use ($name) {
            if ($name === 'calculations.') {
                Route::get('/{template}/items/{line}/calculation', [BoqCalculationController::class, 'show'])->where(['template' => FriendlyUrl::PATTERN, 'line' => FriendlyUrl::PATTERN])->name('show');
                Route::post('/{template}/items/{line}/calculation', [BoqCalculationController::class, 'save'])->where(['template' => FriendlyUrl::PATTERN, 'line' => FriendlyUrl::PATTERN])->middleware('throttle:crm-write')->name('save');
                Route::get('/{template}/lines/{line}/calculation', [BoqCalculationController::class, 'show'])->where(['template' => FriendlyUrl::PATTERN, 'line' => FriendlyUrl::PATTERN])->name('show.legacy');
                Route::post('/{template}/lines/{line}/calculation', [BoqCalculationController::class, 'save'])->where(['template' => FriendlyUrl::PATTERN, 'line' => FriendlyUrl::PATTERN])->middleware('throttle:crm-write')->name('save.legacy');
            } else {
                Route::get('/{template}/lines/{line}/calculation', [BoqCalculationController::class, 'show'])->where(['template' => FriendlyUrl::PATTERN, 'line' => FriendlyUrl::PATTERN])->name('show');
                Route::post('/{template}/lines/{line}/calculation', [BoqCalculationController::class, 'save'])->where(['template' => FriendlyUrl::PATTERN, 'line' => FriendlyUrl::PATTERN])->middleware('throttle:crm-write')->name('save');
            }
        });
    }
    foreach (['boq-templates' => 'boq-templates.', 'api/v1/boq-templates' => 'api.boq-templates.'] as $prefix => $name) {
        Route::prefix($prefix)->name($name)->group(function () {
            Route::get('/', [BoqTemplateController::class, 'index'])->name('index');
            Route::get('/{template}', [BoqTemplateController::class, 'show'])->where('template', FriendlyUrl::PATTERN)->name('show');
            Route::post('/', [BoqTemplateController::class, 'store'])->middleware('throttle:crm-write')->name('store');
            Route::post('/{template}/{operation}', [BoqTemplateController::class, 'store'])
                ->where('template', FriendlyUrl::PATTERN)->whereIn('operation', ['update', 'group', 'move', 'remove-group', 'clone-group', 'line', 'edit-line', 'remove-line', 'order', 'clone', 'apply'])
                ->middleware('throttle:crm-write')->name('mutate');
        });
    }

    // Company Profile (friendly `/settings/company-profile` + legacy `/profile`)
    Route::get('/settings/company-profile', [ProfileController::class, 'show'])->name('profile.show');
    Route::patch('/settings/company-profile', [ProfileController::class, 'update'])->middleware('throttle:crm-write')->name('profile.update');
    Route::get('/profile', [ProfileController::class, 'show'])->name('profile.show.legacy');
    Route::patch('/profile', [ProfileController::class, 'update'])->middleware('throttle:crm-write')->name('profile.update.legacy');

    // Categories & Subcategories (friendly `/catalogue/categories` + legacy `/taxonomy`)
    Route::get('/catalogue/categories', [TaxonomyController::class, 'index'])->name('taxonomy.index');
    foreach (['taxonomy' => 'taxonomy.legacy.', 'api/v1/taxonomy' => 'api.taxonomy.'] as $prefix => $name) {
        Route::prefix($prefix)->name($name)->group(function () use ($name) {
            Route::get('/', [TaxonomyController::class, 'index'])->name('index');
            Route::middleware('throttle:crm-write')->group(function () use ($name) {
                Route::post('/categories', [TaxonomyController::class, 'storeCategory'])->name('categories.store');
                Route::patch('/categories/{category}', [TaxonomyController::class, 'updateCategory'])->where('category', FriendlyUrl::PATTERN)->name('categories.update');
                Route::post('/subcategories', [TaxonomyController::class, 'storeSubcategory'])->name('subcategories.store');
                Route::patch('/subcategories/{subcategory}', [TaxonomyController::class, 'updateSubcategory'])->where('subcategory', FriendlyUrl::PATTERN)->name('subcategories.update');
                if ($name === 'taxonomy.legacy.') {
                    Route::post('/defaults', [TaxonomyController::class, 'seedDefaults'])->name('defaults');
                    Route::delete('/categories/{category}', [TaxonomyController::class, 'destroyCategory'])->where('category', FriendlyUrl::PATTERN)->name('categories.destroy');
                    Route::delete('/subcategories/{subcategory}', [TaxonomyController::class, 'destroySubcategory'])->where('subcategory', FriendlyUrl::PATTERN)->name('subcategories.destroy');
                }
            });
        });
    }
    Route::prefix('catalogue/categories')->middleware('throttle:crm-write')->name('taxonomy.')->group(function () {
        Route::post('/defaults', [TaxonomyController::class, 'seedDefaults'])->name('defaults');
        Route::post('/categories', [TaxonomyController::class, 'storeCategory'])->name('categories.store');
        Route::patch('/categories/{category}', [TaxonomyController::class, 'updateCategory'])->where('category', FriendlyUrl::PATTERN)->name('categories.update');
        Route::delete('/categories/{category}', [TaxonomyController::class, 'destroyCategory'])->where('category', FriendlyUrl::PATTERN)->name('categories.destroy');
        Route::post('/subcategories', [TaxonomyController::class, 'storeSubcategory'])->name('subcategories.store');
        Route::patch('/subcategories/{subcategory}', [TaxonomyController::class, 'updateSubcategory'])->where('subcategory', FriendlyUrl::PATTERN)->name('subcategories.update');
        Route::delete('/subcategories/{subcategory}', [TaxonomyController::class, 'destroySubcategory'])->where('subcategory', FriendlyUrl::PATTERN)->name('subcategories.destroy');
    });

    // Rate Catalogue (friendly `/rate-catalogue` + legacy `/catalogue`)
    Route::prefix('rate-catalogue')->name('catalogue.')->group(function () {
        Route::get('/', [CatalogueController::class, 'index'])->name('index');
        Route::get('/sample.csv', [CatalogueController::class, 'sampleCsv'])->name('sample');
        Route::get('/items/{item}', [CatalogueController::class, 'detail'])->where('item', FriendlyUrl::PATTERN)->name('items.detail');
        Route::middleware('throttle:crm-write')->group(function () {
            Route::post('/import', [CatalogueController::class, 'importCsv'])->name('import');
            Route::post('/units', [CatalogueController::class, 'storeUnit'])->name('units.store');
            Route::post('/units/defaults', [CatalogueController::class, 'seedUnits'])->name('units.seed');
            Route::patch('/units/{unit}', [CatalogueController::class, 'updateUnit'])->where('unit', FriendlyUrl::PATTERN)->name('units.update');
            Route::post('/items', [CatalogueController::class, 'storeItem'])->name('items.store');
            Route::patch('/items/{item}', [CatalogueController::class, 'updateItem'])->where('item', FriendlyUrl::PATTERN)->name('items.update');
        });
    });
    foreach (['catalogue' => 'catalogue.legacy.', 'api/v1/catalogue' => 'api.catalogue.'] as $prefix => $name) {
        Route::prefix($prefix)->name($name)->group(function () use ($name) {
            Route::get('/', [CatalogueController::class, 'index'])->name('index');
            if ($name === 'catalogue.legacy.') {
                Route::get('/sample.csv', [CatalogueController::class, 'sampleCsv'])->name('sample');
            }
            Route::get('/items/{item}', [CatalogueController::class, 'detail'])->where('item', FriendlyUrl::PATTERN)->name('items.detail');
            Route::middleware('throttle:crm-write')->group(function () use ($name) {
                if ($name === 'catalogue.legacy.') {
                    Route::post('/import', [CatalogueController::class, 'importCsv'])->name('import');
                }
                Route::post('/units', [CatalogueController::class, 'storeUnit'])->name('units.store');
                Route::post('/units/defaults', [CatalogueController::class, 'seedUnits'])->name('units.seed');
                Route::patch('/units/{unit}', [CatalogueController::class, 'updateUnit'])->where('unit', FriendlyUrl::PATTERN)->name('units.update');
                Route::post('/items', [CatalogueController::class, 'storeItem'])->name('items.store');
                Route::patch('/items/{item}', [CatalogueController::class, 'updateItem'])->where('item', FriendlyUrl::PATTERN)->name('items.update');
            });
        });
    }

    // Support Tickets (friendly `/support/tickets`, `/support-tickets` + legacy `/tickets`)
    foreach (['support/tickets' => 'tickets.chat.', 'support-tickets' => 'tickets.', 'tickets' => 'tickets.legacy.'] as $prefix => $name) {
        Route::prefix($prefix)->name($name)->group(function () use ($prefix) {
            Route::post('/{ticket}/notifications/{notification}/retry', [SupportTicketController::class, 'retryNotification'])->where(['ticket' => FriendlyUrl::PATTERN, 'notification' => FriendlyUrl::PATTERN])->middleware('throttle:crm-write')->name('notification-retry');
            Route::get('/{ticket}/files/{message}', [SupportTicketController::class, 'file'])->where('ticket', FriendlyUrl::PATTERN)->whereNumber('message')->middleware('throttle:support-file')->name('file');
            Route::get('/{ticket}/updates', [SupportTicketController::class, 'updates'])->where('ticket', FriendlyUrl::PATTERN)->middleware('throttle:support-poll')->name('updates');
            Route::post('/{ticket}/read', [SupportTicketController::class, 'read'])->where('ticket', FriendlyUrl::PATTERN)->middleware('throttle:crm-write')->name('read');
            Route::patch('/{ticket}', [SupportTicketController::class, 'status'])->where('ticket', FriendlyUrl::PATTERN)->middleware('throttle:crm-write')->name('status');
            if ($prefix !== 'support/tickets') {
                Route::get('/', [SupportTicketController::class, 'index'])->name('index');
            }
            Route::get('/{ticket}', [SupportTicketController::class, 'show'])->where('ticket', FriendlyUrl::PATTERN)->name('show');
            Route::post('/', [SupportTicketController::class, 'store'])->middleware('throttle:crm-write')->name('store');
            Route::post('/{ticket}/reply', [SupportTicketController::class, 'reply'])->where('ticket', FriendlyUrl::PATTERN)->middleware('throttle:crm-write')->name('reply');
        });
    }

    // Overview, Today's Work, Reports, Settings & Integrations
    Route::get('/crm-overview', CrmDashboardController::class)->name('crm.overview');
    Route::get('/dashboard', CrmDashboardController::class)->name('crm.dashboard');
    Route::get('/follow-ups', [LiveWorkspaceController::class, 'work'])->name('follow-ups.index');
    Route::get('/calls', \App\Http\Controllers\Workspace\CallsController::class)->name('calls.index');
    Route::post('/follow-ups', [LeadActivityController::class, 'scheduleFromWork'])->middleware('throttle:crm-write')->name('follow-ups.store');
    Route::patch('/follow-ups/{lead}/{task}/snooze', [LeadActivityController::class, 'snooze'])->where(['lead' => FriendlyUrl::PATTERN, 'task' => FriendlyUrl::PATTERN])->middleware('throttle:crm-write')->name('follow-ups.snooze');
    Route::get('/todays-work', [LiveWorkspaceController::class, 'work'])->name('work.friendly');
    Route::get('/todays-work/schedule/{lead}', [LiveWorkspaceController::class, 'workForLead'])->where('lead', FriendlyUrl::PATTERN)->name('work.schedule-lead');
    Route::post('/todays-work', [LeadActivityController::class, 'scheduleFromWork'])->middleware('throttle:crm-write')->name('work.friendly.store');
    Route::get('/work', [LiveWorkspaceController::class, 'work'])->name('work.index');
    Route::post('/work', [LeadActivityController::class, 'scheduleFromWork'])->middleware('throttle:crm-write')->name('work.store');

    Route::get('/settings/lead-statuses', [LiveWorkspaceController::class, 'statuses'])->name('lead-statuses.index');
    Route::post('/settings/site-visit-statuses', [LiveWorkspaceController::class, 'storeVisitStatus'])
        ->middleware('throttle:crm-write')->name('site-visit-statuses.store');
    Route::delete('/settings/site-visit-statuses/{status}', [LiveWorkspaceController::class, 'destroyVisitStatus'])
        ->whereUlid('status')->middleware('throttle:crm-write')->name('site-visit-statuses.destroy');
    Route::get('/settings/integrations/{section}', [LiveWorkspaceController::class, 'integrations'])
        ->whereIn('section', ['marketing', 'email-settings', 'captcha-settings', 'widgets', 'smtp-email', 'captcha-security'])->name('integrations.show');

    // Lead Integrations Hub, Setup Lab & Connector Detail Screens
    Route::prefix('integrations')->name('integrations.')->group(function () {
        Route::get('/', [LeadIntegrationsController::class, 'index'])->name('index');
        Route::get('/setup-lab', [LeadIntegrationsController::class, 'setupLab'])->name('setup-lab');
        Route::get('/oauth/google-ads-conversions/callback', [LeadIntegrationsController::class, 'handleGoogleOAuthCallback'])->name('google.oauth.callback');

        Route::get('/{provider}', [LeadIntegrationsController::class, 'show'])
            ->whereIn('provider', IntegrationCatalog::PROVIDERS)->name('provider');
        Route::post('/{provider}/sites', [LeadIntegrationsController::class, 'storeSite'])
            ->whereIn('provider', IntegrationCatalog::SITE_PROVIDERS)->middleware('throttle:crm-write')->name('sites.store');
        Route::post('/google_ads/accounts', [LeadIntegrationsController::class, 'storeGoogleAdsAccount'])
            ->middleware('throttle:crm-write')->name('google.accounts.store');
        Route::post('/{provider}/save', [LeadIntegrationsController::class, 'saveConnection'])
            ->whereIn('provider', IntegrationCatalog::PROVIDERS)->middleware('throttle:crm-write')->name('save');
        Route::post('/{provider}/{connection}/toggle', [LeadIntegrationsController::class, 'toggleStatus'])
            ->whereIn('provider', IntegrationCatalog::PROVIDERS)->whereUlid('connection')->middleware('throttle:crm-write')->name('toggle');
        Route::post('/{provider}/{connection}/forms/{mapping}', [LeadIntegrationsController::class, 'saveFormMapping'])
            ->whereIn('provider', IntegrationCatalog::PROVIDERS)->whereUlid('connection')->whereUlid('mapping')->middleware('throttle:crm-write')->name('forms.save');
        Route::patch('/{provider}/{connection}/forms/{mapping}/status', [LeadIntegrationsController::class, 'quickFormStatus'])
            ->whereIn('provider', IntegrationCatalog::PROVIDERS)->whereUlid('connection')->whereUlid('mapping')->middleware('throttle:crm-write')->name('forms.status');
        Route::delete('/{provider}/{connection}/forms/{mapping}', [LeadIntegrationsController::class, 'destroyFormMapping'])
            ->whereIn('provider', IntegrationCatalog::PROVIDERS)->whereUlid('connection')->whereUlid('mapping')->middleware('throttle:crm-write')->name('forms.destroy');
        Route::post('/{provider}/{connection}/regenerate-secret', [LeadIntegrationsController::class, 'regenerateSecret'])
            ->whereIn('provider', IntegrationCatalog::PROVIDERS)->whereUlid('connection')->middleware('throttle:crm-write')->name('secret.regenerate');
        Route::post('/{provider}/{connection}/test', [LeadIntegrationsController::class, 'runTest'])
            ->whereIn('provider', IntegrationCatalog::PROVIDERS)->whereUlid('connection')->middleware('throttle:crm-write')->name('test');
        Route::post('/meta_ads/{connection}/check', [LeadIntegrationsController::class, 'checkMetaConnection'])
            ->whereUlid('connection')->middleware('throttle:crm-write')->name('meta.check');
        Route::post('/meta_ads/{connection}/discover', [LeadIntegrationsController::class, 'discoverMetaAssets'])
            ->whereUlid('connection')->middleware('throttle:crm-write')->name('meta.discover');
        Route::post('/meta_ads/{connection}/pages/{pageId}/subscribe', [LeadIntegrationsController::class, 'subscribeMetaPage'])
            ->whereUlid('connection')->where('pageId', '\d{1,25}')->middleware('throttle:crm-write')->name('meta.pages.subscribe');
        Route::post('/meta_ads/{connection}/pages/{pageId}/toggle', [LeadIntegrationsController::class, 'toggleMetaPage'])
            ->whereUlid('connection')->where('pageId', '\d{1,25}')->middleware('throttle:crm-write')->name('meta.pages.toggle');
        Route::post('/meta_ads/{connection}/pages/{pageId}/forms/toggle', [LeadIntegrationsController::class, 'toggleMetaForm'])
            ->whereUlid('connection')->where('pageId', '\d{1,25}')->middleware('throttle:crm-write')->name('meta.forms.toggle');
        Route::post('/meta_ads/{connection}/pages/{pageId}/backfill', [LeadIntegrationsController::class, 'backfillMetaLeads'])
            ->whereUlid('connection')->where('pageId', '\d{1,25}')->middleware('throttle:crm-write')->name('meta.pages.backfill');
        Route::delete('/meta_ads/{connection}/pages/{pageId}', [LeadIntegrationsController::class, 'destroyMetaPage'])
            ->whereUlid('connection')->where('pageId', '\d{1,25}')->middleware('throttle:crm-write')->name('meta.pages.destroy');
        Route::post('/meta_ads/{connection}/ad-accounts/{accountId}/toggle', [LeadIntegrationsController::class, 'toggleMetaAdAccount'])
            ->whereUlid('connection')->where('accountId', '(?:act_)?\d{1,25}')->middleware('throttle:crm-write')->name('meta.ad-accounts.toggle');
        Route::delete('/meta_ads/{connection}/ad-accounts/{accountId}', [LeadIntegrationsController::class, 'destroyMetaAdAccount'])
            ->whereUlid('connection')->where('accountId', '(?:act_)?\d{1,25}')->middleware('throttle:crm-write')->name('meta.ad-accounts.destroy');
        Route::post('/conversions/retry', [LeadIntegrationsController::class, 'retryFailedConversions'])
            ->middleware('throttle:crm-write')->name('conversions.retry');
        Route::post('/google_oci/{connection}/oauth/start', [LeadIntegrationsController::class, 'startGoogleOAuth'])
            ->whereUlid('connection')->middleware('throttle:crm-write')->name('google.oauth.start');
        Route::delete('/{provider}/{connection}', [LeadIntegrationsController::class, 'destroyConnection'])
            ->whereIn('provider', IntegrationCatalog::PROVIDERS)->whereUlid('connection')->middleware('throttle:crm-write')->name('destroy');
    });

    Route::get('/reports', [AnalyticsController::class, 'index'])->name('analytics.index');
    Route::post('/reports/default', [AnalyticsController::class, 'saveDefault'])->name('analytics.default');
    Route::get('/reports/cost-margins', [LiveWorkspaceController::class, 'reports'])->name('cost-reports.index');
    Route::get('/cost-reports', [LiveWorkspaceController::class, 'reports'])->name('cost-reports.legacy');

    Route::get('/api/v1/search', WorkspaceSearchController::class)->name('api.search');
    Route::get('/support/help', [LiveWorkspaceController::class, 'help'])->name('help.support');
    Route::get('/support/tickets', [SupportTicketController::class, 'index'])->name('tickets.support');
    Route::get('/support/announcements', [FoundationController::class, 'announcements'])->name('announcements.support');
    Route::get('/help', [LiveWorkspaceController::class, 'help'])->name('help.index');

    // Popup Designer (friendly `/lead-forms/popup-designer` + legacy `/settings/widget-studio`)
    Route::get('/lead-forms/popup-designer', [WidgetStudioController::class, 'index'])->name('widget-studio.index');
    Route::get('/lead-forms/popup-designer/palettes.css', [WidgetStudioController::class, 'palettesCss'])->name('widget-studio.palettes-css');
    Route::post('/lead-forms/popup-designer/colors', [WidgetStudioController::class, 'saveColors'])
        ->middleware('throttle:crm-write')->name('widget-studio.colors');
    Route::post('/lead-forms/popup-designer/{form}', [WidgetStudioController::class, 'publish'])
        ->where('form', FriendlyUrl::PATTERN)->middleware('throttle:crm-write')->name('widget-studio.publish');
    Route::get('/settings/widget-studio', [WidgetStudioController::class, 'index'])->name('widget-studio.legacy');
    Route::post('/settings/widget-studio/{form}', [WidgetStudioController::class, 'publish'])
        ->where('form', FriendlyUrl::PATTERN)->middleware('throttle:crm-write')->name('widget-studio.publish.legacy');

    // Site Visits & Visit Files (WebP/PDF) & Location Geocoding
    Route::get('/location/search', [LocationLookupController::class, 'search'])->middleware('throttle:60,1')->name('location.search');
    Route::get('/location/reverse', [LocationLookupController::class, 'reverse'])->middleware('throttle:60,1')->name('location.reverse');
    Route::get('/activity-log', ActivityLogController::class)->name('activity.index');
    Route::get('/worked-leads', WorkedLeadsController::class)->name('worked-leads.index');
    Route::get('/api/v1/leads/attribution', [LeadController::class, 'attribution'])->name('api.leads.attribution');
    Route::get('/site-visits', [LeadActivityController::class, 'visits'])->name('site-visits.index');
    Route::get('/site-visits/active', [LeadActivityController::class, 'visits'])->name('site-visits.active');
    Route::get('/site-visits/completed', [LeadActivityController::class, 'visits'])->name('site-visits.completed');
    Route::get('/site-visits/reviews', [LeadActivityController::class, 'visits'])->name('site-visits.reviews');
    Route::get('/site-visits/clients/{lead}', [LeadActivityController::class, 'visitDetails'])
        ->where('lead', FriendlyUrl::PATTERN)->name('site-visits.client');
    Route::get('/site-visits/{lead}/{task}', [LeadActivityController::class, 'visitDetails'])
        ->where(['lead' => FriendlyUrl::PATTERN, 'task' => FriendlyUrl::PATTERN])->name('site-visits.show');
    Route::get('/site-visits/live', [SiteVisitLocationController::class, 'live'])->name('site-visits.live');
    Route::post('/site-visits/{lead}/{task}/location', [SiteVisitLocationController::class, 'store'])
        ->where(['lead' => FriendlyUrl::PATTERN, 'task' => FriendlyUrl::PATTERN])->middleware('throttle:crm-write')->name('site-visits.location.store');
    Route::get('/site-visits/{lead}/{task}/track', [SiteVisitLocationController::class, 'path'])
        ->where(['lead' => FriendlyUrl::PATTERN, 'task' => FriendlyUrl::PATTERN])->name('site-visits.track');
    Route::get('/site-visits/settings', [SiteVisitWorkflowController::class, 'settings'])->name('site-visits.settings');
    Route::patch('/site-visits/settings', [SiteVisitWorkflowController::class, 'saveSettings'])
        ->middleware('throttle:crm-write')->name('site-visits.settings.update');
    Route::post('/site-visits/{lead}/{task}/workflow/{operation}', [SiteVisitWorkflowController::class, 'act'])
        ->where(['lead' => FriendlyUrl::PATTERN, 'task' => FriendlyUrl::PATTERN])->whereIn('operation', ['confirm', 'start', 'reach', 'checkin', 'submit', 'review', 'schedule'])
        ->middleware('throttle:crm-write')->name('site-visits.workflow');
    Route::post('/site-visits/{lead}/{task}/notes/{operation}', [SiteVisitClientNotesController::class, 'store'])
        ->where(['lead' => FriendlyUrl::PATTERN, 'task' => FriendlyUrl::PATTERN])->whereIn('operation', ['questionnaire', 'template', 'answers', 'remark'])
        ->middleware('throttle:crm-write')->name('site-visits.notes.store');
    Route::delete('/site-visits/{lead}/{task}/remarks/{remark}', [SiteVisitClientNotesController::class, 'destroyRemark'])
        ->where(['lead' => FriendlyUrl::PATTERN, 'task' => FriendlyUrl::PATTERN])->whereUlid('remark')
        ->middleware('throttle:crm-write')->name('site-visits.remarks.destroy');
    Route::delete('/site-visits/{lead}/{task}/questionnaires/{questionnaire}', [SiteVisitClientNotesController::class, 'destroyQuestionnaire'])
        ->where(['lead' => FriendlyUrl::PATTERN, 'task' => FriendlyUrl::PATTERN])->whereUlid('questionnaire')
        ->middleware('throttle:crm-write')->name('site-visits.questionnaires.destroy');
    Route::post('/site-visits/{lead}/{task}/measurements', [SiteVisitClientNotesController::class, 'storeMeasurement'])
        ->where(['lead' => FriendlyUrl::PATTERN, 'task' => FriendlyUrl::PATTERN])
        ->middleware('throttle:crm-write')->name('site-visits.measurements.store');
    Route::delete('/site-visits/{lead}/{task}/measurements/{measurement}', [SiteVisitClientNotesController::class, 'destroyMeasurement'])
        ->where(['lead' => FriendlyUrl::PATTERN, 'task' => FriendlyUrl::PATTERN])->whereUlid('measurement')
        ->middleware('throttle:crm-write')->name('site-visits.measurements.destroy');
    Route::post('/site-visits/{lead}/{task}/ai-command', [SiteVisitClientNotesController::class, 'aiCommand'])
        ->where(['lead' => FriendlyUrl::PATTERN, 'task' => FriendlyUrl::PATTERN])
        ->middleware('throttle:ai-ask')->name('site-visits.ai-command');
    Route::post('/site-visits', [LeadActivityController::class, 'storeVisit'])
        ->middleware('throttle:crm-write')->name('site-visits.store');
    Route::patch('/site-visits/{lead}/{task}', [LeadActivityController::class, 'editVisit'])
        ->where(['lead' => FriendlyUrl::PATTERN, 'task' => FriendlyUrl::PATTERN])->middleware('throttle:crm-write')->name('site-visits.update');
    Route::post('/site-visits/{lead}/{task}/reassign-request', [LeadActivityController::class, 'requestVisitReassign'])
        ->where(['lead' => FriendlyUrl::PATTERN, 'task' => FriendlyUrl::PATTERN])->middleware('throttle:crm-write')->name('site-visits.reassign.request');
    Route::post('/site-visits/{lead}/{task}/reassign-review', [LeadActivityController::class, 'reviewVisitReassign'])
        ->where(['lead' => FriendlyUrl::PATTERN, 'task' => FriendlyUrl::PATTERN])->middleware('throttle:crm-write')->name('site-visits.reassign.review');
    Route::get('/site-visits/{lead}/{task}/drawer', [LeadActivityController::class, 'visitDrawer'])
        ->where(['lead' => FriendlyUrl::PATTERN, 'task' => FriendlyUrl::PATTERN])->name('site-visits.drawer');
    Route::get('/site-visits/{lead}/{task}/files/{attachment}', [LeadActivityController::class, 'showVisitAttachment'])
        ->where(['lead' => FriendlyUrl::PATTERN, 'task' => FriendlyUrl::PATTERN, 'attachment' => FriendlyUrl::PATTERN])->name('site-visits.attachments.show');
    Route::get('/site-visits/{lead}/{task}/attachments/{attachment}', [LeadActivityController::class, 'showVisitAttachment'])
        ->where(['lead' => FriendlyUrl::PATTERN, 'task' => FriendlyUrl::PATTERN, 'attachment' => FriendlyUrl::PATTERN])->name('site-visits.attachments.show.legacy');
    Route::middleware('throttle:crm-write')->group(function () {
        Route::post('/site-visits/{lead}/{task}/folders', [LeadActivityController::class, 'visitFolder'])
            ->where(['lead' => FriendlyUrl::PATTERN, 'task' => FriendlyUrl::PATTERN])->name('site-visits.folders.store');
        Route::match(['patch', 'delete'], '/site-visits/{lead}/{task}/folders/{folder}', [LeadActivityController::class, 'visitFolder'])
            ->where(['lead' => FriendlyUrl::PATTERN, 'task' => FriendlyUrl::PATTERN])->whereUlid('folder')->name('site-visits.folders.manage');
        Route::post('/site-visits/{lead}/{task}/attachments', [LeadActivityController::class, 'storeVisitAttachment'])
            ->where(['lead' => FriendlyUrl::PATTERN, 'task' => FriendlyUrl::PATTERN])->name('site-visits.attachments.store');
        Route::delete('/site-visits/{lead}/{task}/attachments/{attachment}', [LeadActivityController::class, 'destroyVisitAttachment'])
            ->where(['lead' => FriendlyUrl::PATTERN, 'task' => FriendlyUrl::PATTERN, 'attachment' => FriendlyUrl::PATTERN])->name('site-visits.attachments.destroy');
    });

    // Lead Forms & Dedicated Call Questionnaires routes
    Route::get('/lead-forms', [LeadFormController::class, 'index'])->name('lead-forms.index');
    Route::get('/lead-forms/archived', [LeadFormController::class, 'archivedLeads'])->name('lead-forms.archived');
    Route::get('/lead-forms/{form}/drawer', [LeadFormController::class, 'editDrawer'])->where('form', FriendlyUrl::PATTERN)->name('lead-forms.drawer');
    Route::get('/lead-forms/{form}/edit', [LeadFormController::class, 'edit'])->where('form', FriendlyUrl::PATTERN)->name('lead-forms.edit');
    Route::get('/lead-forms/{form}', [LeadFormController::class, 'edit'])->where('form', FriendlyUrl::PATTERN)->name('lead-forms.edit.legacy');

    Route::get('/call-questionnaires', [LeadFormController::class, 'questionnaires'])->name('questionnaires.index');
    Route::get('/call-questionnaires/archived', [LeadFormController::class, 'archivedQuestionnaires'])->name('questionnaires.archived');
    Route::get('/call-questionnaires/{form}/edit', [LeadFormController::class, 'edit'])->where('form', FriendlyUrl::PATTERN)->name('questionnaires.edit');

    Route::middleware('throttle:crm-write')->group(function () {
        Route::post('/lead-forms/bulk', [LeadFormController::class, 'bulk'])->name('lead-forms.bulk');
        Route::post('/lead-forms/{form?}', [LeadFormController::class, 'publish'])->where('form', FriendlyUrl::PATTERN)->name('lead-forms.publish');
        Route::post('/lead-forms/{form}/duplicate', [LeadFormController::class, 'duplicate'])->where('form', FriendlyUrl::PATTERN)->name('lead-forms.duplicate');
        Route::patch('/lead-forms/{form}/archive', [LeadFormController::class, 'archive'])->where('form', FriendlyUrl::PATTERN)->name('lead-forms.archive');
        Route::patch('/lead-forms/{form}/restore', [LeadFormController::class, 'restore'])->where('form', FriendlyUrl::PATTERN)->name('lead-forms.restore');
        Route::post('/leads/{lead}/questionnaires', [LeadFormController::class, 'share'])->where('lead', FriendlyUrl::PATTERN)->name('leads.questionnaires.store');
        Route::delete('/leads/{lead}/questionnaires/{share}', [LeadFormController::class, 'revoke'])->where(['lead' => FriendlyUrl::PATTERN, 'share' => FriendlyUrl::PATTERN])->name('leads.questionnaires.revoke');
    });

    // Leads & All Nested Inner Sub-Pages (Tabs, Client/Project Inline Edit, Call Outcome, CSV Export)
    Route::get('/archive', [LeadController::class, 'archived'])->name('archive.index');
    Route::prefix('lead-distribution')->name('distribution.')->group(function () {
        Route::get('/', [LeadDistributionController::class, 'index'])->name('index');
        Route::middleware('throttle:crm-write')->group(function () {
            Route::post('/rules', [LeadDistributionController::class, 'store'])->name('rules.store');
            Route::patch('/rules/{rule}', [LeadDistributionController::class, 'update'])->where('rule', FriendlyUrl::PATTERN)->name('rules.update');
            Route::patch('/rules/{rule}/toggle', [LeadDistributionController::class, 'toggle'])->where('rule', FriendlyUrl::PATTERN)->name('rules.toggle');
            Route::post('/rules/{rule}/duplicate', [LeadDistributionController::class, 'duplicate'])->where('rule', FriendlyUrl::PATTERN)->name('rules.duplicate');
            Route::delete('/rules/{rule}', [LeadDistributionController::class, 'destroy'])->where('rule', FriendlyUrl::PATTERN)->name('rules.destroy');
            Route::post('/simulate', [LeadDistributionController::class, 'simulate'])->name('simulate');
        });
    });
    foreach (['leads' => 'leads.', 'api/v1/leads' => 'api.leads.'] as $prefix => $name) {
        Route::prefix($prefix)->name($name)->group(function () use ($name) {
            Route::get('/', [LeadController::class, 'index'])->name('index');
            if ($name === 'leads.') {
                Route::get('/export.csv', [LeadController::class, 'exportCsv'])->name('export');
                Route::get('/create', [LeadController::class, 'createDrawer'])->name('create');
                Route::get('/{lead}/call-outcome', [LeadActivityController::class, 'callDrawer'])->where('lead', FriendlyUrl::PATTERN)->name('call.drawer');
                Route::get('/{lead}/follow-ups', [LeadActivityController::class, 'followUpDrawer'])->where('lead', FriendlyUrl::PATTERN)->name('follow-ups.drawer');
                Route::get('/{lead}/call-drawer', [LeadActivityController::class, 'callDrawer'])->where('lead', FriendlyUrl::PATTERN)->name('call.drawer.legacy');
                Route::get('/{lead}/conversations', [LeadController::class, 'showTab'])->defaults('tabKey', 'conversation')->where('lead', FriendlyUrl::PATTERN)->name('conversations');
                Route::get('/{lead}/whatsapp', [LeadController::class, 'showTab'])->defaults('tabKey', 'whatsapp')->where('lead', FriendlyUrl::PATTERN)->name('whatsapp');
                Route::get('/{lead}/requirements', [LeadController::class, 'showTab'])->defaults('tabKey', 'requirements')->where('lead', FriendlyUrl::PATTERN)->name('requirements');
                Route::get('/{lead}/site-visit', [LeadController::class, 'showTab'])->defaults('tabKey', 'site_visit')->where('lead', FriendlyUrl::PATTERN)->name('site-visit');
                Route::get('/{lead}/commercial', [LeadController::class, 'showTab'])->defaults('tabKey', 'commercial')->where('lead', FriendlyUrl::PATTERN)->name('commercial');
                Route::get('/{lead}/client', [LeadController::class, 'showTab'])->defaults('tabKey', 'client')->where('lead', FriendlyUrl::PATTERN)->name('client');
                Route::get('/{lead}/client/edit', [LeadController::class, 'showRecordEdit'])->defaults('recordKind', 'client')->where('lead', FriendlyUrl::PATTERN)->name('client.edit');
                Route::get('/{lead}/project', [LeadController::class, 'showTab'])->defaults('tabKey', 'project')->where('lead', FriendlyUrl::PATTERN)->name('project');
                Route::get('/{lead}/project/edit', [LeadController::class, 'showRecordEdit'])->defaults('recordKind', 'project')->where('lead', FriendlyUrl::PATTERN)->name('project.edit');
                Route::get('/{lead}/schedule-visit', [LeadController::class, 'showScheduleVisit'])->where('lead', FriendlyUrl::PATTERN)->name('schedule-visit');
            }
            Route::get('/{lead}', [LeadController::class, 'show'])->where('lead', FriendlyUrl::PATTERN)->name('show');
            Route::middleware('throttle:crm-write')->group(function () use ($name) {
                Route::post('/', [LeadController::class, 'store'])->name('store');
                if ($name === 'leads.') {
                    Route::post('/bulk-archive', [LeadController::class, 'bulkArchive'])->name('bulk-archive');
                    Route::post('/bulk-restore', [LeadController::class, 'bulkRestore'])->name('bulk-restore');
                    Route::post('/bulk-delete', [LeadController::class, 'bulkDelete'])->name('bulk-delete');
                }
                Route::post('/statuses', [LeadController::class, 'status'])->name('statuses.store');
                Route::delete('/statuses/{status}', [LeadController::class, 'destroyStatus'])->where('status', FriendlyUrl::PATTERN)->name('statuses.destroy');
                Route::patch('/{lead}', [LeadController::class, 'update'])->where('lead', FriendlyUrl::PATTERN)->name('update');
                Route::patch('/{lead}/assign', [LeadController::class, 'assign'])->where('lead', FriendlyUrl::PATTERN)->name('assign');
                Route::post('/{lead}/complete', [LeadController::class, 'complete'])->where('lead', FriendlyUrl::PATTERN)->name('complete');
                Route::patch('/{lead}/archive', [LeadController::class, 'archive'])->where('lead', FriendlyUrl::PATTERN)->name('archive');
                Route::patch('/{lead}/restore', [LeadController::class, 'restore'])->where('lead', FriendlyUrl::PATTERN)->name('restore');
                Route::delete('/{lead}', [LeadController::class, 'destroy'])->where('lead', FriendlyUrl::PATTERN)->name('destroy');
                if ($name === 'leads.') {
                    Route::patch('/{lead}/quick-status', [LeadController::class, 'quickStatus'])->where('lead', FriendlyUrl::PATTERN)->name('quick-status');
                    Route::post('/{lead}/client/{operation}', [LeadController::class, 'clientLink'])->where('lead', FriendlyUrl::PATTERN)->whereIn('operation', ['unlink', 'relink'])->name('client.link');
                }
                Route::patch('/{lead}/profile', [LeadActivityController::class, 'profile'])->where('lead', FriendlyUrl::PATTERN)->name('profile');
                Route::post('/{lead}/conversations', [LeadActivityController::class, 'conversation'])->where('lead', FriendlyUrl::PATTERN)->name('conversations.store');
                Route::post('/{lead}/call-outcome', [LeadActivityController::class, 'call'])->where('lead', FriendlyUrl::PATTERN)->name('call.store');
                Route::post('/{lead}/tasks', [LeadActivityController::class, 'schedule'])->where('lead', FriendlyUrl::PATTERN)->name('tasks.store');
                Route::post('/{lead}/no-site-visit', [LeadActivityController::class, 'skipSiteVisit'])->where('lead', FriendlyUrl::PATTERN)->name('visits.skip');
                Route::post('/{lead}/boq-request', [BoqRequestController::class, 'store'])->where('lead', FriendlyUrl::PATTERN)->name('boq-request.store');
                Route::post('/{lead}/boq-request/cancel', [BoqRequestController::class, 'cancel'])->where('lead', FriendlyUrl::PATTERN)->name('boq-request.cancel');
                Route::patch('/{lead}/tasks/{task}', [LeadActivityController::class, 'finish'])->where(['lead' => FriendlyUrl::PATTERN, 'task' => FriendlyUrl::PATTERN])->name('tasks.update');
                Route::patch('/{lead}/tasks/{task}/reschedule', [LeadActivityController::class, 'reschedule'])->where(['lead' => FriendlyUrl::PATTERN, 'task' => FriendlyUrl::PATTERN])->name('tasks.reschedule');
            });
        });
    }

    // Billing & Orders
    Route::post('/billing/reminder', [BillingOrderController::class, 'reminder'])->name('billing.reminder');
    Route::get('/account/billing', [BillingOrderController::class, 'index'])->name('account.billing');
    Route::get('/billing', [BillingOrderController::class, 'index'])->name('billing.index');
    Route::get('/billing/data', [StudioDataController::class, 'index'])->name('billing.data');
    Route::post('/billing/data', [StudioDataController::class, 'download'])->middleware(['panel.recent:password', 'throttle:billing-write'])->name('billing.data.download');
    Route::post('/billing/over-limit', [StudioDataController::class, 'notice'])->name('billing.over-limit');
    Route::post('/billing/bank-transfer', [BankTransferController::class, 'store'])->middleware('throttle:billing-write')->name('billing.bank-transfer');
    Route::get('/billing/invoices/{number}/pdf', [BillingOrderController::class, 'invoice'])->where('number', 'ABQ-(?:MN|RZ|RC)-[A-Z0-9]{1,26}')->name('billing.invoices.pdf');
    Route::post('/billing/switch-to-free', [BillingOrderController::class, 'switchToFree'])->middleware(['panel.recent:password', 'throttle:billing-write'])->name('billing.free');
    Route::post('/billing/orders/{order}/website', [BillingOrderController::class, 'website'])
        ->where('order', FriendlyUrl::PATTERN)->middleware('throttle:billing-verify')->name('billing.orders.website');
    foreach (['billing/orders' => 'billing.orders.', 'api/v1/billing/orders' => 'api.billing.orders.'] as $prefix => $name) {
        Route::prefix($prefix)->name($name)->group(function () {
            Route::get('/{order}', [BillingOrderController::class, 'show'])->where('order', FriendlyUrl::PATTERN)->name('show');
            Route::middleware(['panel.recent:password', 'throttle:billing-write'])->group(function () {
                Route::post('/', [BillingOrderController::class, 'store'])->name('store');
                Route::post('/{order}/reconcile', [BillingOrderController::class, 'reconcile'])->where('order', FriendlyUrl::PATTERN)->name('reconcile');
                Route::post('/{order}/cancel', [BillingOrderController::class, 'cancel'])->where('order', FriendlyUrl::PATTERN)->name('cancel');
            });
            Route::post('/{order}/verify', [BillingOrderController::class, 'verify'])
                ->middleware('throttle:billing-verify')->where('order', FriendlyUrl::PATTERN)->name('verify');
        });
    }

    // Announcements, Entitlements, UI Redirects, Notifications & Home (all controller-backed so `route:cache` succeeds)
    Route::get('/announcements', [FoundationController::class, 'announcements'])->name('announcements');
    Route::get('/api/v1/entitlements', [FoundationController::class, 'entitlements'])->name('entitlements');
    Route::get('/ui/{screen}', PreviewController::class)->where('screen', '[a-z-]+')->name('ui.show');
    Route::get('/notifications', NotificationsController::class)->name('notifications');
    Route::get('/notifications/feed', [NotificationsController::class, 'feed'])->middleware('throttle:support-poll')->name('notifications.feed');
    Route::post('/notifications/read', [NotificationsController::class, 'markRead'])->middleware('throttle:crm-write')->name('notifications.read');
    Route::get('/', DashboardController::class)->name('home');
    Route::get('/dashboard/alerts/{alert}', [DashboardDetailController::class, 'alert'])->where('alert', '[a-z-]+')->name('dashboard.alert');
    Route::get('/dashboard/members/{member}', [DashboardDetailController::class, 'member'])->whereUlid('member')->name('dashboard.member');
    Route::get('/dashboard/site-visits', [DashboardDetailController::class, 'siteVisits'])->name('dashboard.site-visits');

    // Team & Roles (friendly `/settings/team-and-roles` + legacy `/team`)
    Route::get('/settings/team-and-roles', [TeamRoleController::class, 'index'])->name('team.index');
    Route::get('/team', [TeamRoleController::class, 'index'])->name('team.legacy');
    Route::middleware('throttle:crm-write')->group(function () {
        Route::post('/team/members', [TeamRoleController::class, 'storeMember'])->name('team.members.store');
        Route::patch('/team/members/{member}', [TeamRoleController::class, 'updateMember'])->where('member', FriendlyUrl::PATTERN)->name('team.members.update');
        Route::post('/team/members/{member}/send-credentials', [TeamRoleController::class, 'sendCredentials'])->where('member', FriendlyUrl::PATTERN)->middleware('panel.recent:password')->name('team.members.send-credentials');
        Route::post('/team/roles', [TeamRoleController::class, 'storeRole'])->name('team.roles.store');
        Route::patch('/team/roles/{role}', [TeamRoleController::class, 'updateRole'])->where('role', FriendlyUrl::PATTERN)->name('team.roles.update');
        Route::delete('/team/roles/{role}', [TeamRoleController::class, 'destroyRole'])->where('role', FriendlyUrl::PATTERN)->name('team.roles.destroy');
    });

    // Modular AI Connect & Panel-Scoped AI Assistant
    Route::get('/settings/ai-connect', [AiConnectController::class, 'show'])->name('ai.show');
    Route::post('/settings/ai-connect', [AiConnectController::class, 'update'])->middleware(['throttle:crm-write', 'panel.recent:password'])->name('ai.update');
    Route::post('/settings/ai-connect/test', [AiConnectController::class, 'test'])->middleware('throttle:crm-write')->name('ai.test');
    Route::post('/api/v1/ai/ask', [AiConnectController::class, 'ask'])->middleware('throttle:ai-ask')->name('ai.ask');
    Route::post('/api/v1/ai/autofill', [AiConnectController::class, 'autofill'])->middleware('throttle:ai-ask')->name('ai.autofill');
    Route::post('/api/v1/ai/transcribe', [AiConnectController::class, 'transcribe'])->middleware('throttle:ai-ask')->name('ai.transcribe');
    Route::post('/api/v1/ai/apply', [AiConnectController::class, 'apply'])->middleware('throttle:crm-write')->name('ai.apply');

    // Account Workspaces & Context
    Route::get('/account/workspaces', [FoundationController::class, 'index'])->name('memberships.index');
    Route::get('/company-access', [FoundationController::class, 'index'])->name('memberships.legacy');
    Route::get('/api/v1/memberships/{publicId}', [FoundationController::class, 'show'])->name('memberships.show');
    Route::get('/api/v1/context', [FoundationController::class, 'context'])->name('context');

    // Mobile device token issuance (session + CSRF only) & web revocation UI
    Route::post('/api/v1/mobile/device-token', [MobileDeviceTokenController::class, 'issue'])->middleware('throttle:crm-write')->name('api.mobile.device-token.issue');
    Route::get('/settings/mobile-devices', [MobileDeviceTokenController::class, 'index'])->name('mobile-devices.index');
    Route::delete('/settings/mobile-devices/{token}', [MobileDeviceTokenController::class, 'destroy'])->whereNumber('token')->middleware('throttle:crm-write')->name('mobile-devices.destroy');
});

// Mobile API routes authenticated exclusively via Sanctum bearer token (no session cookie / CSRF).
Route::prefix('api/v1/mobile')->name('api.mobile.')
    ->withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, PreventRequestForgery::class])
    ->middleware(['mobile.auth', 'throttle:mobile-sync'])
    ->group(function () {
        Route::post('/device-token/revoke', [MobileDeviceTokenController::class, 'revokeCurrent'])->name('device-token.revoke');
        Route::post('/call-logs/sync', [CallLogSyncController::class, 'sync'])->name('call-logs.sync');
    });
