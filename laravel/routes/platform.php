<?php

use App\Http\Controllers\AiConnectController;
use App\Http\Controllers\Auth\PlatformDeviceController;
use App\Http\Controllers\Platform\CompanyController;
use App\Http\Controllers\Platform\CompanyDocumentController;
use App\Http\Controllers\Platform\ManualSubscriptionPaymentController;
use App\Http\Controllers\Platform\OverLimitCompanyController;
use App\Http\Controllers\Platform\PlanController;
use App\Http\Controllers\Platform\PlatformBackupController;
use App\Http\Controllers\Platform\PlatformCompanyPickerController;
use App\Http\Controllers\Platform\PlatformDashboardController;
use App\Http\Controllers\Platform\PlatformOperationsController;
use App\Http\Controllers\Platform\PlatformSearchController;
use App\Http\Controllers\Platform\PlatformSettingsController;
use App\Http\Controllers\Platform\RazorpayWebhookController;
use App\Http\Controllers\Platform\SaasFinanceReportController;
use App\Http\Controllers\Platform\SaasInvoiceController;
use App\Http\Controllers\Platform\SoftwareController;
use App\Http\Controllers\Platform\SubscriptionController;
use App\Http\Controllers\Platform\WebsiteLeadController;
use App\Http\Controllers\SupportTicketController;
use App\Http\Controllers\Ui\NotificationsController;
use App\Http\Controllers\Ui\PreviewController;
use App\Support\FriendlyUrl;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

Route::middleware(['panel.auth', 'panel.verified', 'throttle:30,1'])->group(function () {
    Route::get('/login/devices', [PlatformDeviceController::class, 'choose'])->name('devices.choose');
    Route::post('/login/devices', [PlatformDeviceController::class, 'replace'])->block(10, 5)->name('devices.replace');
    Route::delete('/security/device', [PlatformDeviceController::class, 'destroy'])->name('device.destroy');
});

Route::post('/api/v1/billing/webhooks/razorpay', RazorpayWebhookController::class)
    ->withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, PreventRequestForgery::class])
    ->middleware('throttle:razorpay-webhook')->name('api.billing.webhook');

Route::middleware(['panel.auth', 'panel.verified', 'throttle:versioned-api'])->group(function () {
    foreach (['tickets' => 'tickets.', 'support-tickets' => 'tickets.friendly.', 'support/tickets' => 'tickets.chat.'] as $prefix => $name) {
        Route::prefix($prefix)->name($name)->group(function () {
            Route::post('/{ticket}/notifications/{notification}/retry', [SupportTicketController::class, 'retryNotification'])->where(['ticket' => FriendlyUrl::PATTERN, 'notification' => FriendlyUrl::PATTERN])->middleware('throttle:plan-write')->name('notification-retry');
            Route::get('/{ticket}/files/{message}', [SupportTicketController::class, 'file'])->where('ticket', FriendlyUrl::PATTERN)->whereNumber('message')->middleware('throttle:support-file')->name('file');
            Route::get('/{ticket}/updates', [SupportTicketController::class, 'updates'])->where('ticket', FriendlyUrl::PATTERN)->middleware('throttle:plan-write')->name('updates');
            Route::post('/{ticket}/read', [SupportTicketController::class, 'read'])->where('ticket', FriendlyUrl::PATTERN)->middleware('throttle:plan-write')->name('read');
            Route::patch('/{ticket}/metadata', [SupportTicketController::class, 'metadata'])->where('ticket', FriendlyUrl::PATTERN)->middleware('throttle:plan-write')->name('metadata');
            Route::get('/', [SupportTicketController::class, 'index'])->name('index');
            Route::post('/', [SupportTicketController::class, 'store'])->middleware('throttle:plan-write')->name('store');
            Route::get('/{ticket}', [SupportTicketController::class, 'show'])->where('ticket', FriendlyUrl::PATTERN)->name('show');
            Route::post('/{ticket}/reply', [SupportTicketController::class, 'reply'])->where('ticket', FriendlyUrl::PATTERN)->middleware('throttle:plan-write')->name('reply');
            Route::patch('/{ticket}', [SupportTicketController::class, 'status'])->where('ticket', FriendlyUrl::PATTERN)->middleware('throttle:plan-write')->name('status');
        });
    }

    // Finance routes (canonical + `/finance/*` SEO-friendly aliases)
    Route::get('/reports', [SaasFinanceReportController::class, 'index'])->name('saas-reports.index');
    Route::get('/finance/reports', [SaasFinanceReportController::class, 'index'])->name('saas-reports.friendly');
    Route::get('/reports/export', [SaasFinanceReportController::class, 'export'])->middleware('throttle:plan-write')->name('saas-reports.export');
    Route::get('/finance/reports/export.csv', [SaasFinanceReportController::class, 'export'])->middleware('throttle:plan-write')->name('saas-reports.export.friendly');

    Route::get('/invoices', [SaasInvoiceController::class, 'index'])->name('saas-invoices.index');
    Route::get('/finance/invoices', [SaasInvoiceController::class, 'index'])->name('saas-invoices.friendly');
    Route::get('/invoices/export', [SaasInvoiceController::class, 'export'])->middleware('throttle:plan-write')->name('saas-invoices.export');
    Route::get('/finance/invoices/export.csv', [SaasInvoiceController::class, 'export'])->middleware('throttle:plan-write')->name('saas-invoices.export.friendly');

    Route::get('/companies/export.csv', [CompanyController::class, 'export'])->middleware('throttle:plan-write')->name('companies.export.friendly');
    Route::get('/companies/export', [CompanyController::class, 'export'])->middleware('throttle:plan-write')->name('companies.export');

    Route::get('/payments', [SaasInvoiceController::class, 'index'])->name('saas-payments.index');
    Route::get('/finance/payments', [SaasInvoiceController::class, 'index'])->name('saas-payments.friendly');
    Route::get('/refunds', [SaasInvoiceController::class, 'refunds'])->name('saas-refunds.index');
    Route::get('/finance/refunds', [SaasInvoiceController::class, 'refunds'])->name('saas-refunds.friendly');

    foreach (['invoices/{number}' => 'saas-invoices.', 'finance/invoices/{number}' => 'saas-invoices.friendly.'] as $invPrefix => $invName) {
        Route::prefix($invPrefix)->where(['number' => 'ABQ-(?:MN|RZ|RC)-[A-Z0-9]{1,26}(?:-[a-z0-9-]+)?'])->name($invName)->group(function () {
            Route::get('/', [SaasInvoiceController::class, 'show'])->name('show');
            Route::get('/pdf', [SaasInvoiceController::class, 'pdf'])->name('pdf');
            Route::post('/email', [SaasInvoiceController::class, 'email'])->middleware('throttle:plan-write')->name('email');
            Route::middleware(['panel.recent:password', 'throttle:plan-write'])->group(function () {
                Route::post('/cancel', [SaasInvoiceController::class, 'cancel'])->name('cancel');
                Route::post('/refunds', [SaasInvoiceController::class, 'recordRefund'])->name('refunds.store');
                Route::post('/refunds/{refund}/review', [SaasInvoiceController::class, 'reviewRefund'])->where('refund', FriendlyUrl::PATTERN)->name('refunds.review');
            });
        });
    }

    foreach (['payments/manual' => 'manual-payments.', 'finance/manual-payments' => 'manual-payments.friendly.'] as $mpPrefix => $mpName) {
        Route::prefix($mpPrefix)->name($mpName)->group(function () {
            Route::get('/', [ManualSubscriptionPaymentController::class, 'index'])->name('index');
            Route::get('/{payment}/proof', [ManualSubscriptionPaymentController::class, 'proof'])->where('payment', FriendlyUrl::PATTERN)->middleware('throttle:plan-write')->name('proof');
            Route::post('/captures/{order}/retry', [ManualSubscriptionPaymentController::class, 'retryCapture'])->whereUlid('order')->middleware('throttle:plan-write')->name('captures.retry');
            Route::middleware(['panel.recent:password', 'throttle:plan-write'])->group(function () {
                Route::post('/', [ManualSubscriptionPaymentController::class, 'store'])->name('store');
                Route::post('/{payment}/review', [ManualSubscriptionPaymentController::class, 'review'])->where('payment', FriendlyUrl::PATTERN)->name('review');
            });
        });
    }

    // Customer Studios / Companies (friendly `{company-slug}-{short12}` + raw ULID)
    foreach (['companies' => 'companies.', 'api/v1/platform/companies' => 'api.companies.'] as $prefix => $name) {
        Route::prefix($prefix)->name($name)->group(function () {
            Route::get('/', [CompanyController::class, 'index'])->name('index');
            Route::get('/{company}', [CompanyController::class, 'show'])->where('company', FriendlyUrl::PATTERN)->name('show');
            Route::middleware(['panel.recent:password', 'throttle:plan-write'])->group(function () {
                Route::post('/', [CompanyController::class, 'store'])->name('store');
                Route::patch('/{company}', [CompanyController::class, 'update'])->where('company', FriendlyUrl::PATTERN)->name('update');
                Route::post('/{company}/status', [CompanyController::class, 'status'])->where('company', FriendlyUrl::PATTERN)->name('status');
                Route::post('/{company}/invitation', [CompanyController::class, 'invite'])->where('company', FriendlyUrl::PATTERN)->name('invite');
                Route::patch('/{company}/members/{member}', [CompanyController::class, 'member'])->where(['company' => FriendlyUrl::PATTERN, 'member' => FriendlyUrl::PATTERN])->name('member');
                Route::delete('/{company}', [CompanyController::class, 'destroy'])->where('company', FriendlyUrl::PATTERN)->name('destroy');
            });
        });
    }
    Route::post('/companies/{company}/reveal-access', [CompanyController::class, 'revealAccess'])->where('company', FriendlyUrl::PATTERN)->middleware(['panel.recent:password', 'throttle:plan-write'])->name('companies.reveal-access');
    Route::post('/companies/{company}/workspace-pin', [CompanyController::class, 'rotatePin'])->where('company', FriendlyUrl::PATTERN)->middleware(['panel.recent:password', 'throttle:plan-write'])->name('companies.pin.rotate');
    Route::post('/companies/{company}/plan', [SubscriptionController::class, 'own'])->where('company', FriendlyUrl::PATTERN)->middleware(['panel.recent:password', 'throttle:plan-write'])->name('companies.plan');
    Route::post('/companies/{company}/ai', [CompanyController::class, 'switchAi'])->where('company', FriendlyUrl::PATTERN)->middleware(['panel.recent:password', 'throttle:plan-write'])->name('companies.ai');
    Route::post('/companies/{company}/workspace-pin/email', [CompanyController::class, 'emailPin'])->where('company', FriendlyUrl::PATTERN)->middleware(['panel.recent:password', 'throttle:plan-write'])->name('companies.pin.email');
    Route::get('/companies/{company}/documents/{document}', [CompanyDocumentController::class, 'download'])->where(['company' => FriendlyUrl::PATTERN, 'document' => FriendlyUrl::PATTERN])->name('companies.documents.download');
    Route::post('/companies/{company}/documents', [CompanyDocumentController::class, 'store'])->where('company', FriendlyUrl::PATTERN)->middleware(['panel.recent:password', 'throttle:plan-write'])->name('companies.documents.store');

    // Operations & Settings
    Route::get('/staff', [PlatformOperationsController::class, 'staff'])->name('staff.index');
    Route::get('/operations/staff', [PlatformOperationsController::class, 'staff'])->name('staff.friendly');
    Route::get('/announcements', [PlatformOperationsController::class, 'announcements'])->name('announcements.index');
    Route::get('/operations/announcements', [PlatformOperationsController::class, 'announcements'])->name('announcements.friendly');
    Route::get('/audit', [PlatformOperationsController::class, 'audit'])->name('audit.index');
    Route::get('/operations/audit-logs', [PlatformOperationsController::class, 'audit'])->name('audit.friendly');
    Route::get('/email-outbox', [PlatformOperationsController::class, 'emailOutbox'])->name('email-outbox.index');
    Route::get('/operations/email-outbox', [PlatformOperationsController::class, 'emailOutbox'])->name('email-outbox.friendly');
    Route::get('/website-leads', [WebsiteLeadController::class, 'index'])->name('website-leads.index');
    Route::patch('/website-leads/{lead}', [WebsiteLeadController::class, 'update'])->whereUlid('lead')->middleware('throttle:plan-write')->name('website-leads.update');

    // Software for sale on the public website
    Route::prefix('software')->name('software.')->group(function () {
        Route::get('/', [SoftwareController::class, 'index'])->name('index');
        Route::get('/new', [SoftwareController::class, 'create'])->name('create');
        Route::get('/image/{file}', [SoftwareController::class, 'image'])->where('file', 'software-[a-z0-9]+\.(?:png|jpe?g|webp)')->name('image');
        Route::get('/{software}', [SoftwareController::class, 'edit'])->where('software', '[a-z0-9]+(?:-[a-z0-9]+)*')->name('edit');
        Route::middleware(['panel.recent:password', 'throttle:plan-write'])->where(['software' => '[a-z0-9]+(?:-[a-z0-9]+)*'])->group(function () {
            Route::post('/', [SoftwareController::class, 'store'])->name('store');
            Route::patch('/{software}', [SoftwareController::class, 'update'])->name('update');
            Route::delete('/{software}', [SoftwareController::class, 'destroy'])->name('destroy');
        });
        Route::patch('/{software}/status', [SoftwareController::class, 'status'])->where('software', '[a-z0-9]+(?:-[a-z0-9]+)*')->middleware('throttle:plan-write')->name('status');
    });

    Route::get('/settings/{section}', [PlatformSettingsController::class, 'show'])->whereIn('section', array_keys(PlatformSettingsController::TITLES))->name('settings.show');
    Route::middleware(['panel.recent:password', 'throttle:plan-write'])->group(function () {
        Route::post('/settings/backup/{archive}/download', [PlatformBackupController::class, 'download'])->whereUlid('archive')->name('settings.backup.download');
        Route::patch('/settings/{section}', [PlatformSettingsController::class, 'update'])->whereIn('section', array_keys(PlatformSettingsController::TITLES))->name('settings.update');
        Route::post('/settings/smtp/test', [PlatformSettingsController::class, 'testMail'])->name('settings.smtp-test');
        Route::post('/settings/gateway/check', [PlatformSettingsController::class, 'checkGateway'])->name('settings.gateway-check');
        Route::post('/settings/backup/create', [PlatformBackupController::class, 'create'])->name('settings.backup.create');
        Route::post('/settings/backup/{archive}/restore', [PlatformBackupController::class, 'restore'])->whereUlid('archive')->name('settings.backup.restore');
    });
    Route::middleware('throttle:plan-write')->whereUlid('company')->prefix('settings/over-limit/{company}')->name('over-limit.')->group(function () {
        Route::post('/exempt', [OverLimitCompanyController::class, 'exempt'])->name('exempt');
        Route::post('/extend', [OverLimitCompanyController::class, 'extend'])->name('extend');
    });
    Route::get('/audit/export', [PlatformOperationsController::class, 'export'])->middleware('throttle:plan-write')->name('audit.export');
    Route::get('/operations/audit-logs/export.csv', [PlatformOperationsController::class, 'export'])->middleware('throttle:plan-write')->name('audit.export.friendly');
    Route::middleware(['panel.recent:password', 'throttle:plan-write'])->group(function () {
        Route::post('/staff', [PlatformOperationsController::class, 'invite'])->name('staff.invite');
        Route::post('/staff/invitations/{invitation}/resend', [PlatformOperationsController::class, 'resendInvitation'])->where('invitation', FriendlyUrl::PATTERN)->name('staff.invitations.resend');
        Route::post('/staff/invitations/{invitation}/revoke', [PlatformOperationsController::class, 'revokeInvitation'])->where('invitation', FriendlyUrl::PATTERN)->name('staff.invitations.revoke');
        Route::patch('/staff/{staff}', [PlatformOperationsController::class, 'updateStaff'])->where('staff', FriendlyUrl::PATTERN)->name('staff.update');
        Route::post('/announcements', [PlatformOperationsController::class, 'createAnnouncement'])->name('announcements.store');
        Route::patch('/announcements/{announcement}', [PlatformOperationsController::class, 'updateAnnouncement'])->where('announcement', FriendlyUrl::PATTERN)->name('announcements.update');
        Route::delete('/announcements/{announcement}', [PlatformOperationsController::class, 'deleteAnnouncement'])->where('announcement', FriendlyUrl::PATTERN)->name('announcements.destroy');
        Route::post('/announcements/{announcement}', [PlatformOperationsController::class, 'changeAnnouncement'])->where('announcement', FriendlyUrl::PATTERN)->name('announcements.change');
        Route::post('/email-outbox/{outbox}/retry', [PlatformOperationsController::class, 'retryEmailOutbox'])->whereNumber('outbox')->name('email-outbox.retry');
    });

    foreach (['subscriptions' => 'subscriptions.', 'api/v1/platform/subscriptions' => 'api.subscriptions.'] as $prefix => $name) {
        Route::prefix($prefix)->name($name)->group(function () {
            Route::get('/', [SubscriptionController::class, 'index'])->name('index');
            Route::middleware(['panel.recent:password', 'throttle:plan-write'])->group(function () {
                Route::post('/', [SubscriptionController::class, 'store'])->name('store');
                Route::post('/{publicId}/status', [SubscriptionController::class, 'change'])->where('publicId', FriendlyUrl::PATTERN)->name('change');
            });
        });
    }
    Route::get('/ui/{screen}', PreviewController::class)->where('screen', '[a-z-]+')->name('ui.show');
    Route::get('/notifications', NotificationsController::class)->name('notifications');
    Route::get('/notifications/feed', [NotificationsController::class, 'feed'])->middleware('throttle:support-poll')->name('notifications.feed');
    Route::post('/notifications/read', [NotificationsController::class, 'markRead'])->middleware('throttle:plan-write')->name('notifications.read');
    Route::get('/api/v1/platform/search', PlatformSearchController::class)->name('api.search');
    Route::get('/api/v1/platform/companies-picker', PlatformCompanyPickerController::class)->name('api.companies.picker');

    // Modular AI Connect & SaaS Super Admin Scoped AI Assistant
    Route::get('/settings/ai-connect', [AiConnectController::class, 'show'])->name('ai.show');
    Route::post('/settings/ai-connect', [AiConnectController::class, 'update'])->middleware(['panel.recent:password', 'throttle:plan-write'])->name('ai.update');
    Route::post('/settings/ai-connect/test', [AiConnectController::class, 'test'])->middleware('throttle:plan-write')->name('ai.test');
    Route::post('/api/v1/platform/ai/ask', [AiConnectController::class, 'ask'])->middleware('throttle:ai-ask')->name('ai.ask');
    Route::get('/', [PlatformDashboardController::class, 'index'])->name('home');
    Route::get('/dashboard', [PlatformDashboardController::class, 'index'])->name('dashboard');
    Route::get('/renewals', [PlatformDashboardController::class, 'work'])->name('renewals.index');
    Route::post('/renewals/sync', [PlatformDashboardController::class, 'syncRenewals'])->middleware('throttle:renewals-sync')->name('renewals.sync');
    Route::post('/renewals/tasks', [PlatformDashboardController::class, 'storeTask'])->middleware('throttle:plan-write')->name('renewals.tasks.store');
    Route::patch('/renewals/tasks/{task}', [PlatformDashboardController::class, 'toggleTask'])->where('task', FriendlyUrl::PATTERN)->middleware('throttle:plan-write')->name('renewals.tasks.toggle');
    Route::delete('/renewals/tasks/{task}', [PlatformDashboardController::class, 'destroyTask'])->where('task', FriendlyUrl::PATTERN)->middleware('throttle:plan-write')->name('renewals.tasks.destroy');
    Route::get('/api/v1/platform/dashboard', [PlatformDashboardController::class, 'index'])->name('api.dashboard');
    Route::get('/api/v1/platform/renewals', [PlatformDashboardController::class, 'work'])->name('api.renewals.index');

    foreach (['plans' => 'plans.', 'api/v1/platform/plans' => 'api.plans.'] as $prefix => $name) {
        Route::prefix($prefix)->name($name)->group(function () {
            Route::get('/', [PlanController::class, 'index'])->name('index');
            Route::get('/{publicId}', [PlanController::class, 'show'])->where('publicId', FriendlyUrl::PATTERN)->name('show');
            Route::get('/{publicId}/versions', [PlanController::class, 'versions'])->where('publicId', FriendlyUrl::PATTERN)->name('versions.index');
            Route::middleware(['panel.recent:password', 'throttle:plan-write'])->group(function () {
                Route::post('/', [PlanController::class, 'store'])->name('store');
                Route::patch('/{publicId}', [PlanController::class, 'update'])->where('publicId', FriendlyUrl::PATTERN)->name('update');
                Route::delete('/{publicId}', [PlanController::class, 'destroy'])->where('publicId', FriendlyUrl::PATTERN)->name('destroy');
                Route::post('/{publicId}/versions', [PlanController::class, 'version'])->where('publicId', FriendlyUrl::PATTERN)->name('versions.store');
                Route::post('/{publicId}/publish', [PlanController::class, 'publish'])->where('publicId', FriendlyUrl::PATTERN)->name('publish');
                Route::post('/{publicId}/archive', [PlanController::class, 'archive'])->where('publicId', FriendlyUrl::PATTERN)->name('archive');
                Route::post('/{publicId}/reopen', [PlanController::class, 'reopen'])->where('publicId', FriendlyUrl::PATTERN)->name('reopen');
                Route::post('/{publicId}/visibility', [PlanController::class, 'visibility'])->where('publicId', FriendlyUrl::PATTERN)->name('visibility');
                Route::post('/{publicId}/move-customers', [PlanController::class, 'moveCustomers'])->where('publicId', FriendlyUrl::PATTERN)->name('customers.move');
            });
        });
    }
});
