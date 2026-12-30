<?php

use App\Domain\Boq\BoqConflict;
use App\Domain\Entitlements\EntitlementDenied;
use App\Domain\Entitlements\PlanConflict;
use App\Domain\Tenancy\Models\Membership;
use App\Http\Middleware\HostBoundary;
use App\Http\Middleware\KeepLastPageForBack;
use App\Http\Middleware\LookForMetaLeads;
use App\Http\Middleware\MobileTokenAuth;
use App\Http\Middleware\PanelAuthenticate;
use App\Http\Middleware\PanelVerified;
use App\Http\Middleware\ReadPhoneDigits;
use App\Http\Middleware\RequireRecentConfirmation;
use App\Http\Middleware\ResolveTenant;
use App\Http\Middleware\VersionedApi;
use App\Support\DevelopmentSentryEvent;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Sentry\Laravel\Integration;
use Symfony\Component\HttpFoundation\Response;

// Scripts and the API get errors as JSON. A form that is sent as a page but shows its own errors asks for them
// with the X-Panel-Errors header, so what was typed stays on the screen.
$wantsJsonErrors = fn (Request $request): bool => $request->is('api/*') || $request->expectsJson() || $request->headers->get('X-Panel-Errors') === 'json';

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend([VersionedApi::class, HostBoundary::class, KeepLastPageForBack::class]);
        $middleware->append([ReadPhoneDigits::class, LookForMetaLeads::class]);
        $middleware->trimStrings(except: ['smtp_password']);
        $middleware->alias([
            'panel.auth' => PanelAuthenticate::class,
            'panel.verified' => PanelVerified::class,
            'panel.recent' => RequireRecentConfirmation::class,
            'tenant' => ResolveTenant::class,
            'mobile.auth' => MobileTokenAuth::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) use ($wantsJsonErrors): void {
        $exceptions->respond(fn (Response $response) => VersionedApi::matches(request()) ? VersionedApi::response($response) : $response);
        $exceptions->report(function (Throwable $exception): void {
            if (class_exists(Integration::class) && DevelopmentSentryEvent::enabled()) {
                Integration::captureUnhandledException($exception);
            }
        });
        // A refusal the person is shown with its reason (HTTP 409) is not a server fault, so a web request keeps it out of
        // the error log. Cron and queue work still report it: nobody is there to read the message.
        $exceptions->dontReportWhen(fn (Throwable $exception): bool => $exception instanceof PlanConflict && ! app()->runningInConsole());
        $exceptions->dontFlash([
            '_token', 'code', 'token', 'invitation_token', 'admin_password', 'initial_password', 'owner_password', 'smtp_password',
            'captcha_secret', 'g-recaptcha-response', 'cf-turnstile-response', 'gateway_secret',
            'webhook_secret', 'razorpay_signature', 'transaction_id', 'refund_reference',
            'app_secret', 'api_key', 'access_token', 'refresh_token', 'client_secret',
            'oauth_client_secret', 'oauth_access_token', 'oauth_refresh_token', 'google_key', 'verify_token',
        ]);
        // "Go back" stays inside the panel the person is on: an address from another site (the Referer) is never offered.
        $backUrl = static function (Request $request): string {
            $previous = url()->previous();

            return parse_url($previous, PHP_URL_HOST) === $request->getHost() ? $previous : url('/');
        };
        // A person who opened a page in the browser gets a readable page, not raw JSON. Scripts and
        // the API keep the JSON answer. The status stays 403 either way.
        $exceptions->render(function (EntitlementDenied $exception, Request $request) use ($wantsJsonErrors, $backUrl) {
            if ($wantsJsonErrors($request)) {
                return response()->json(['message' => $exception->getMessage(), 'code' => 'ENTITLEMENT_DENIED'], 403);
            }

            return response()->view('errors.plan-limit', [
                'message' => $exception->getMessage(),
                // Only the owner can open Plan & Billing; everyone else would meet a refusal there.
                'billingUrl' => $request->routeIs('workspace.*') && Gate::allows('purchaseSubscription', Membership::class) ? route('workspace.account.billing') : null,
                'backUrl' => $backUrl($request),
            ], 403);
        });
        $exceptions->render(function (PlanConflict $exception, Request $request) use ($wantsJsonErrors, $backUrl) {
            return $wantsJsonErrors($request)
                ? response()->json(['message' => $exception->getMessage(), 'code' => 'PLAN_CONFLICT']
                    + ($exception instanceof BoqConflict ? ['conflict' => ['reason' => $exception->reason] + $exception->current] : []), 409)
                : response()->view('errors.plan-conflict', [
                    'message' => $exception->getMessage(),
                    // Only the SaaS Admin's plan pages offer the plans list. Everyone else (a studio member, or the SaaS
                    // Admin on a company, staff or billing page) goes back to the page they came from.
                    'plansUrl' => $request->routeIs('platform.plans.*') ? route('platform.plans.index') : null,
                    'backUrl' => $backUrl($request),
                ], 409);
        });
        // A value the costing or measurement rules refuse is the user's to correct, not a server fault.
        $exceptions->render(function (DomainException $exception, Request $request) use ($wantsJsonErrors) {
            return $wantsJsonErrors($request)
                ? response()->json(['message' => $exception->getMessage(), 'code' => 'INVALID_VALUE'], 422)
                : back()->withInput()->withErrors(['value' => $exception->getMessage()]);
        });
        $exceptions->shouldRenderJsonWhen($wantsJsonErrors);
    })->create();
