<?php

namespace App\Providers;

use App\Domain\Boq\Jobs\PrepareQuotation;
use App\Domain\Boq\Models\BoqCatalogueItem;
use App\Domain\Boq\Models\BoqCategory;
use App\Domain\Boq\Models\BoqSubcategory;
use App\Domain\Boq\Models\BoqUnit;
use App\Domain\Crm\Jobs\ScanClientDocument;
use App\Domain\Crm\Models\LeadConversion;
use App\Domain\Crm\SiteVisitStatuses;
use App\Domain\Entitlements\Models\Plan;
use App\Domain\Entitlements\Models\Subscription;
use App\Domain\Identity\Actions\KnownDevice;
use App\Domain\Identity\Models\Account;
use App\Domain\Identity\Models\PlatformUser;
use App\Domain\Identity\Panel;
use App\Domain\Identity\Permission;
use App\Domain\Platform\Actions\CronHealth;
use App\Domain\Platform\Actions\PlatformSettings;
use App\Domain\Support\Jobs\SendSupportNotification;
use App\Domain\Tenancy\Actions\AvailableMemberships;
use App\Domain\Tenancy\Models\Membership;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Http\Middleware\VersionedApi;
use App\Http\PanelResolver;
use App\Infrastructure\PanelDatabaseSessionHandler;
use App\Models\MobileAccessToken;
use App\Models\User;
use Laravel\Sanctum\Sanctum;
use App\Policies\BoqCataloguePolicy;
use App\Policies\CompanyPolicy;
use App\Policies\LeadConversionPolicy;
use App\Policies\MembershipPolicy;
use App\Policies\PlanPolicy;
use App\Policies\PlatformStaffPolicy;
use App\Policies\SubscriptionPolicy;
use App\Support\FriendlyUrl;
use App\Support\PanelNotifications;
use App\Support\WindowsViewFinder;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /** Shown until a studio uploads its own logo: the logo saved in SaaS Admin, or the picture that ships with the app. */
    public static function defaultStudioLogo(): string
    {
        $attributes = request()->attributes;
        if (! $attributes->has('platform_branding')) {
            $attributes->set('platform_branding', app(PlatformSettings::class)->read('branding'));
        }
        $branding = $attributes->get('platform_branding');

        return empty($branding['logo_path']) ? asset('images/atelier-brand-logo.jpg')
            : route('workspace.brand.asset', ['kind' => 'logo', 'v' => $branding['asset_v'] ?? 1,
                'transparent' => preg_match('/\.(png|webp)\z/i', (string) $branding['logo_path']) === 1 ? 1 : null]);
    }

    public function register(): void
    {
        config(['boost.browser_logs_watcher' => false]);
        $this->app->scoped(TenantContext::class);
        // Same view finder as the framework's, except that Windows gets real paths (see the class).
        $this->app->bind('view.finder', fn ($app) => new WindowsViewFinder($app['files'], $app['config']['view.paths']));
    }

    public function boot(): void
    {
        Password::defaults(fn () => app()->runningUnitTests()
            ? Password::min(12)->max(72)
            : Password::min(12)->max(72)->uncompromised());

        // The Cron page in SaaS Admin shows when the server last started the scheduler and each task.
        Event::listen(CommandStarting::class, static fn (CommandStarting $event) => $event->command === 'schedule:run' ? CronHealth::beat() : null);
        Event::listen(ScheduledTaskFinished::class, static fn (ScheduledTaskFinished $event) => CronHealth::ran($event->task, (int) $event->task->exitCode === 0));
        Event::listen(ScheduledTaskFailed::class, static fn (ScheduledTaskFailed $event) => CronHealth::ran($event->task, false));

        // Half the size of a long page was the indentation of its template. It is taken out once, when the view is
        // compiled, so no request spends time on it. Text from the database is not part of a template and stays as it is.
        Blade::prepareStringsForCompilationUsing(static fn (string $template): string => preg_replace('/^[ \t]+/m', '', $template) ?? $template);

        Paginator::defaultView('components.directory-pagination');
        Paginator::defaultSimpleView('components.directory-pagination');
        Sanctum::usePersonalAccessTokenModel(MobileAccessToken::class);

        Queue::createPayloadUsing(function ($connection, $queue, array $payload): array {
            $job = $payload['data']['command'] ?? null;

            return match (true) {
                $job instanceof PrepareQuotation => ['quotation_delivery_key' => $job->durableKey()],
                $job instanceof SendSupportNotification => ['support_notification_key' => $job->durableKey()],
                $job instanceof ScanClientDocument => ['client_document_scan_key' => $job->durableKey()],
                default => [],
            };
        });
        Gate::policy(Membership::class, MembershipPolicy::class);
        Gate::policy(Tenant::class, CompanyPolicy::class);
        Gate::policy(LeadConversion::class, LeadConversionPolicy::class);
        Gate::policy(PlatformUser::class, PlatformStaffPolicy::class);
        $trustedProxies = trim((string) config('app.trusted_proxies', ''));
        if ($trustedProxies !== '') {
            TrustProxies::at(
                $trustedProxies === '*'
                    ? '*'
                    : array_values(array_filter(array_map('trim', explode(',', $trustedProxies))))
            );
        }
        if (app()->isProduction() && str_starts_with((string) config('app.url'), 'https://')) {
            URL::forceScheme('https');
        }
        Gate::policy(Plan::class, PlanPolicy::class);
        Gate::policy(Subscription::class, SubscriptionPolicy::class);
        Gate::policy(BoqCategory::class, BoqCataloguePolicy::class);
        Gate::policy(BoqSubcategory::class, BoqCataloguePolicy::class);
        Gate::policy(BoqUnit::class, BoqCataloguePolicy::class);
        Gate::policy(BoqCatalogueItem::class, BoqCataloguePolicy::class);
        RateLimiter::for('plan-write', fn (Request $request) => Limit::perMinute(30)->by('atelier:'.config('app.env').':platform:plan-write:'.(string) $request->user()?->getAuthIdentifier()));
        RateLimiter::for('renewals-sync', fn (Request $request) => Limit::perMinute(1)->by('atelier:'.config('app.env').':platform:renewals-sync:'.(string) ($request->user()?->getAuthIdentifier() ?? $request->ip())));
        RateLimiter::for('crm-write', fn (Request $request) => Limit::perMinute(40)->by('atelier:'.config('app.env').':workspace:crm-write:'.(string) ($request->user()?->getAuthIdentifier() ?? $request->ip())));
        RateLimiter::for('mobile-sync', function (Request $request) {
            $token = $request->attributes->get('mobile_token');
            $device = $token instanceof MobileAccessToken ? $token->device_id : 'unknown';

            return Limit::perMinute(30)->by('atelier:'.config('app.env').':mobile:sync:'.hash('sha256', (string) ($request->user()?->getAuthIdentifier() ?? $request->ip()).'|'.$device));
        });
        // Building a BOQ means many small saves, and the item form asks for its price after every change. Each has
        // its own allowance, so typing never uses up the one that saving needs.
        RateLimiter::for('boq-write', fn (Request $request) => Limit::perMinute(90)->by('atelier:'.config('app.env').':workspace:boq-write:'.(string) ($request->user()?->getAuthIdentifier() ?? $request->ip())));
        RateLimiter::for('boq-preview', fn (Request $request) => Limit::perMinute(240)->by('atelier:'.config('app.env').':workspace:boq-preview:'.(string) ($request->user()?->getAuthIdentifier() ?? $request->ip())));
        RateLimiter::for('support-poll', fn (Request $request) => Limit::perMinute(120)->by('atelier:'.config('app.env').':workspace:support-poll:'.(string) ($request->user()?->getAuthIdentifier() ?? $request->ip())));
        RateLimiter::for('support-file', fn (Request $request) => Limit::perMinute(240)->by('atelier:'.config('app.env').':support-file:'.PanelResolver::area($request).':'.(string) ($request->user()?->getAuthIdentifier() ?? $request->ip())));
        RateLimiter::for('versioned-api', fn (Request $request) => VersionedApi::matches($request)
            ? Limit::perMinute(120)->by('atelier:'.config('app.env').':api-v1:'.hash('sha256', $request->getHost().'|'.PanelResolver::area($request).'|'.$request->user()?->getAuthIdentifier().'|'.($request->attributes->get('membership')->tenant_id ?? 'platform')))
            : Limit::none());
        RateLimiter::for('register', function (Request $request) {
            $ipHash = hash('sha256', (string) $request->ip());
            if (app()->runningUnitTests() || app()->environment('local')) {
                return Limit::perMinute(30)->by('atelier:'.config('app.env').':register:'.$ipHash);
            }

            return [
                Limit::perHour(10)->by('atelier:'.config('app.env').':register:ip:'.$ipHash),
                Limit::perMinute(3)->by('atelier:'.config('app.env').':register:burst:'.$ipHash),
            ];
        });
        // The website's contact form is open to everyone, so one address can only send a few enquiries.
        RateLimiter::for('website-contact', function (Request $request) {
            $ipHash = hash('sha256', (string) $request->ip());
            if (app()->runningUnitTests() || app()->environment('local')) {
                return Limit::perMinute(30)->by('atelier:'.config('app.env').':website-contact:'.$ipHash);
            }

            return [
                Limit::perHour(20)->by('atelier:'.config('app.env').':website-contact:ip:'.$ipHash),
                Limit::perMinute(5)->by('atelier:'.config('app.env').':website-contact:burst:'.$ipHash),
            ];
        });
        // A client's note on a quotation: a few a minute from one address is plenty.
        RateLimiter::for('quotation-remark', fn (Request $request) => Limit::perMinute(10)
            ->by('atelier:'.config('app.env').':quotation-remark:'.hash('sha256', (string) $request->ip())));
        RateLimiter::for('public-crm', function (Request $request) {
            $key = 'atelier:'.config('app.env').':crm-public:';
            $ipBucket = Limit::perMinute(120)->by($key.'ip:'.hash('sha256', (string) $request->ip()));
            $siteKey = $request->route('siteKey');
            if (is_string($siteKey) && $siteKey !== '') {
                return [
                    $ipBucket,
                    Limit::perMinute(60)->by($key.'site-ip:'.hash('sha256', $siteKey.'|'.$request->ip())),
                    Limit::perMinute(600)->by($key.'site:'.hash('sha256', $siteKey)),
                ];
            }
            $connection = $request->route('connection');
            if (is_string($connection) && $connection !== '') {
                return [
                    $ipBucket,
                    Limit::perMinute(300)->by($key.'conn:'.hash('sha256', $connection)),
                ];
            }
            $id = $request->route('share') ?? $request->route('form');
            if (! is_string($id) || $id === '') {
                return Limit::perMinute(30)->by($key.'ip:'.hash('sha256', (string) $request->ip()));
            }

            // "a-<id>" and "b-<id>" open the same form, so they must share one limit.
            $id = FriendlyUrl::extractShortId($id) ?? strtolower($id);

            return [Limit::perMinute(30)->by($key.hash('sha256', (string) $request->ip())), Limit::perMinute(120)->by($key.hash('sha256', $id))];
        });
        RateLimiter::for('razorpay-webhook', fn (Request $request) => Limit::perMinute(120)->by('atelier:'.config('app.env').':razorpay-webhook:'.hash('sha256', (string) $request->ip())));
        RateLimiter::for('whatsapp-send', fn (Request $request) => Limit::perMinute(80)->by('atelier:'.config('app.env').':workspace:whatsapp-send:'.(string) ($request->user()?->getAuthIdentifier() ?? $request->ip())));
        // Meta sends one call per message and per delivery report, so a campaign makes many of them from few addresses.
        RateLimiter::for('whatsapp-webhook', fn (Request $request) => [
            Limit::perMinute(3000)->by('atelier:'.config('app.env').':whatsapp-webhook:'.(string) $request->route('channel')),
            Limit::perMinute(3000)->by('atelier:'.config('app.env').':whatsapp-webhook-ip:'.hash('sha256', (string) $request->ip())),
        ]);
        RateLimiter::for('ai-ask', function (Request $request) {
            $panel = PanelResolver::forRequest($request)->value;
            $source = $request->user()?->getAuthIdentifier() ?? $request->ip();

            return Limit::perMinute(20)->by('atelier:'.config('app.env').':'.$panel.':ai-ask:'.hash('sha256', (string) $source));
        });
        foreach (['billing-write' => 8, 'billing-verify' => 12] as $operation => $limit) {
            RateLimiter::for($operation, function (Request $request) use ($operation, $limit) {
                $prefix = 'atelier:'.config('app.env').':workspace:'.$operation.':';
                $source = $request->user()?->getAuthIdentifier() ?? $request->ip();

                return Limit::perMinute($limit)->by($prefix.hash('sha256', (string) $source));
            });
        }
        foreach (Permission::cases() as $permission) {
            Gate::define($permission->value, function (Account $account) use ($permission): bool {
                if ($account->status !== 'active') {
                    return false;
                }
                if ($account instanceof PlatformUser) {
                    return $permission->allowed(Panel::Platform, $account->role);
                }
                if (! $account instanceof User) {
                    return false;
                }
                try {
                    $tenantId = app(TenantContext::class)->id();
                } catch (\LogicException) {
                    $tenantId = null;
                }
                if ($tenantId !== null) {
                    $reqMembership = request()->attributes->get('membership');
                    if (request()->isMethodSafe()
                        && DB::transactionLevel() === 0
                        && $reqMembership !== null
                        && isset($reqMembership->role, $reqMembership->user_id, $reqMembership->tenant_id)
                        && (int) $reqMembership->user_id === (int) $account->getAuthIdentifier()
                        && (int) $reqMembership->tenant_id === $tenantId) {
                        return $permission->allowedForMembership($reqMembership);
                    }
                    $memoKey = '_live_membership:'.$account->getAuthIdentifier().':'.$tenantId;
                    if (DB::transactionLevel() === 0 && request()->attributes->has($memoKey)) {
                        $liveMembership = request()->attributes->get($memoKey);
                    } else {
                        $liveMembership = app(AvailableMemberships::class)->query($account)
                            ->where('memberships.tenant_id', $tenantId)
                            ->first();
                        if (DB::transactionLevel() === 0) {
                            request()->attributes->set($memoKey, $liveMembership);
                        }
                    }

                    return $liveMembership !== null && $permission->allowedForMembership($liveMembership);
                }

                return false;
            });
        }
        // The studio's own site visit statuses, read once per request for every visit form on the page.
        View::composer(['workspace.leads.visit-editor-fragment', 'workspace.leads.visits'], function ($view): void {
            $request = request();
            if (! $request->attributes->has('custom_visit_statuses')) {
                $request->attributes->set('custom_visit_statuses', app(SiteVisitStatuses::class)->all());
            }
            $view->with('customVisitStatuses', $request->attributes->get('custom_visit_statuses'));
        });
        View::composer(['layouts.panel', 'ui.notifications'], function ($view) {
            $data = $view->getData();
            $choices = collect();
            $activeWorkspace = request()->attributes->get('membership');
            $memberships = app(AvailableMemberships::class);
            if (($data['account'] ?? null) instanceof User) {
                $choices = $memberships->listForRequest($data['account']);
                if ($activeWorkspace === null && (request()->routeIs('workspace.account.*'))) {
                    // Account pages still work without a tenant context; resolve the shell's display context.
                    $activeWorkspace = $memberships->selected($data['account'], request()->session()->get('tenant_id'));
                }
            }

            // The bell sits in the page frame, which a soft navigation does not send again.
            $onNotificationsPage = $view->name() === 'ui.notifications';
            $topbarNotifications = (! $onNotificationsPage && request()->header('X-Panel-Fragment')) || ! ($data['panel'] ?? null) instanceof Panel
                ? [] : app(PanelNotifications::class)->items($data['panel'], $data['account'] ?? null, $activeWorkspace, withEvents: $onNotificationsPage);

            $workspaceLogoUrl = null;
            $workspaceFaviconUrl = null;
            $workspaceBrowserTitle = '';
            if (($data['panel'] ?? null) === Panel::Workspace) {
                $workspaceLogoUrl = self::defaultStudioLogo();
                if ($activeWorkspace !== null && isset($activeWorkspace->tenant_id)) {
                    $tid = (int) $activeWorkspace->tenant_id;
                    $brandMemoKey = 'workspace_brand_meta_'.$tid;
                    if (request()->attributes->has($brandMemoKey)) {
                        $cachedBrand = (array) request()->attributes->get($brandMemoKey);
                        $workspaceLogoUrl = (string) ($cachedBrand['logo'] ?? $workspaceLogoUrl);
                        $workspaceFaviconUrl = is_string($cachedBrand['favicon'] ?? null) ? $cachedBrand['favicon'] : null;
                        $workspaceBrowserTitle = (string) ($cachedBrand['title'] ?? '');
                    } else {
                        $prefsRaw = DB::table('workspace_settings')->where('tenant_id', $tid)->value('preferences');
                        if (is_string($prefsRaw) && $prefsRaw !== '') {
                            $prefs = json_decode($prefsRaw, true);
                            if (is_array($prefs)) {
                                $lp = (string) ($prefs['brand_logo_path'] ?? '');
                                if ($lp !== '' && str_starts_with($lp, 'workspace-logos/'.$tid.'/')) {
                                    $workspaceLogoUrl = route('workspace.appearance.logo', ['v' => (int) ($prefs['brand_logo_v'] ?? 1), 'transparent' => str_starts_with(basename($lp), 'logo-alpha-') ? 1 : null]);
                                }
                                $fp = (string) ($prefs['brand_favicon_path'] ?? '');
                                if ($fp !== '' && str_starts_with($fp, 'workspace-favicons/'.$tid.'/')) {
                                    $workspaceFaviconUrl = route('workspace.appearance.favicon', ['v' => (int) ($prefs['brand_favicon_v'] ?? 1)]);
                                }
                                $workspaceBrowserTitle = trim((string) ($prefs['browser_title'] ?? ''));
                            }
                        }
                        request()->attributes->set($brandMemoKey, [
                            'logo' => $workspaceLogoUrl,
                            'favicon' => $workspaceFaviconUrl,
                            'title' => $workspaceBrowserTitle,
                        ]);
                    }
                }
            }

            $view->with('workspaceChoices', $choices)
                ->with('activeWorkspace', $activeWorkspace)
                ->with('workspaceLogoUrl', $workspaceLogoUrl)
                ->with('workspaceFaviconUrl', $workspaceFaviconUrl)
                ->with('workspaceBrowserTitle', $workspaceBrowserTitle)
                ->with('topbarNotifications', $topbarNotifications);
        });
        View::composer('components.context-bar', function ($view): void {
            $view->with('activeClient', request()->attributes->get('active_client'))
                ->with('activeProject', request()->attributes->get('active_project'));
        });
        View::composer(['components.brand', 'layouts.auth', 'layouts.panel', 'layouts.website', 'website.*', 'workspace.appearance'], function ($view) {
            $attributes = request()->attributes;
            if (! $attributes->has('platform_branding')) {
                $attributes->set('platform_branding', app(PlatformSettings::class)->read('branding'));
            }
            $branding = $attributes->get('platform_branding');
            $view->with(['platformBrand' => $branding['brand_name'] ?? 'Atelier BOQ', 'branding' => $branding]);
        });
        View::composer(['website.*', 'workspace.live.help', 'platform.companies.*', 'platform.subscriptions', 'platform.subscriptions.*'], function ($view) {
            $attributes = request()->attributes;
            if (! $attributes->has('platform_general')) {
                $attributes->set('platform_general', app(PlatformSettings::class)->read('general'));
            }
            $view->with('platformGeneral', $attributes->get('platform_general'));
        });
        Model::preventLazyLoading(! app()->isProduction());
        Session::extend('database', fn ($app) => new PanelDatabaseSessionHandler($app['db']->connection(config('session.connection')), config('session.table'), config('session.lifetime'), $app));
        // SEC-04: Unconditionally clear TenantContext across every queue job boundary
        Queue::before(static fn () => app(TenantContext::class)->clear());
        Queue::after(static fn () => app(TenantContext::class)->clear());
        Queue::failing(static fn () => app(TenantContext::class)->clear());

        foreach (['login' => 5, 'confirm-access' => 10, 'otp' => 10, 'otp-resend' => 3, 'reset' => 3, 'verification' => 3] as $operation => $maximum) {
            RateLimiter::for($operation, function (Request $request) use ($operation, $maximum) {
                $email = $request->input('email');
                $namedAccount = is_string($email) && trim($email) !== '' ? mb_strtolower(trim($email)) : 'guest';
                // Sign-in and password reset act on the account named in the request, so they are
                // counted on that account whoever is signed in. The other operations act on the
                // signed-in account, and an email added to the request cannot move them to a fresh counter.
                $identity = in_array($operation, ['login', 'reset'], true) || $request->user() === null
                    ? $namedAccount
                    : 'user:'.$request->user()->getAuthIdentifier();
                $prefix = 'atelier:'.config('app.env').':'.PanelResolver::forRequest($request)->value.':'.$operation.':';

                $limits = [Limit::perMinute($maximum)->by($prefix.hash('sha256', $identity.'|'.$request->ip())), Limit::perMinute(40)->by($prefix.'ip:'.hash('sha256', (string) $request->ip()))];
                // The buckets above are tied to the caller's IP address, which an attacker can
                // rotate. This one follows the account itself.
                // A browser that has signed in to this account before is not held back by strangers
                // using up the account's allowance; it still answers to the per-address limits above.
                $knownDevice = in_array($operation, ['login', 'reset'], true) && $request->user() === null && is_string($email)
                    && app(KnownDevice::class)->recognises($request, PanelResolver::forRequest($request), $email);
                if ($identity !== 'guest' && ! $knownDevice) {
                    $limits[] = Limit::perMinutes(15, $maximum * 6)->by($prefix.'account:'.hash('sha256', $identity));
                }

                return $limits;
            });
        }
    }
}
