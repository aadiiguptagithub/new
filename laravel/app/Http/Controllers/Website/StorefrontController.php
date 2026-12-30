<?php

namespace App\Http\Controllers\Website;

use App\Domain\Billing\BillingOrder;
use App\Domain\Billing\PaymentMethods;
use App\Domain\Billing\SettleBillingCapture;
use App\Domain\Platform\Actions\SoftwareCatalog;
use App\Domain\Platform\Actions\WebsiteSite;
use App\Domain\Platform\Models\SoftwareProduct;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use App\Http\Requests\VerifyBillingCheckoutRequest;
use App\Infrastructure\Billing\RazorpayGateway;
use App\Support\FriendlyUrl;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class StorefrontController extends Controller
{
    private const FAQS = [
        ['q' => 'Can I change plans later?', 'a' => 'Yes. You can move from the free plan to a paid plan online at any time. To change from one paid plan to another, open Plan & Billing or write to our support. Everything you saved stays.'],
        ['q' => 'Is there a setup fee or hidden onboarding charge?', 'a' => 'No. All plans include zero setup fee and you can cancel anytime. You only pay the annual plan price plus applicable GST.'],
        ['q' => 'Can I try it before I pay?', 'a' => 'Yes. Sign up without a card and start working right away. When you need more users, storage or features, choose a paid plan in Plan & Billing.'],
    ];

    public function home(WebsiteSite $site): View
    {
        $details = $site->details();

        return $this->page('home', $site, $details, $details['title'], $details['description'], ['software' => $this->cards($site)]);
    }

    public function features(WebsiteSite $site): View
    {
        return $this->page('features', $site, $site->details(), 'CRM Features & Sales Automation',
            'Explore multi-channel lead capture, WhatsApp integration, sales pipelines, follow-up automation and team management features.');
    }

    public function integrations(WebsiteSite $site): View
    {
        $directory = require resource_path('data/website-integrations.php');

        return $this->page('integrations', $site, $site->details(), 'CRM Integrations & Lead Sources',
            'Explore the tools and lead sources that connect with SmoothSales CRM, including messaging, advertising and business platforms.',
            ['integrations' => $directory['items'], 'filters' => $directory['filters']]);
    }

    public function pricing(WebsiteSite $site): View
    {
        return $this->page('pricing', $site, $site->details(), 'CRM Pricing & Plans',
            'Compare SmoothSales CRM plans and choose a subscription for your sales team.',
            ['plans' => $plans = $site->software()->mainPlans(), 'faqs' => [...self::FAQS, ['q' => 'How many users are included in each plan?', 'a' => $this->planUsers($plans)]]]);
    }

    /**
     * The user counts and prices in one sentence, read from the same cards the page shows.
     *
     * @param  list<array<string, mixed>>  $plans
     */
    private function planUsers(array $plans): string
    {
        $parts = [];
        foreach ($plans as $plan) {
            if (preg_match('/\A(\d+) Users?\z/', $plan['users'], $users) !== 1 || ! str_starts_with($plan['price'], '₹') || $plan['period'] !== 'per year') {
                return 'Each plan card shows its user logins. School CRM is separate — contact us for School CRM pricing.';
            }
            $parts[] = $plan['name'].' includes '.$users[1].($parts === [] ? ' user logins' : '').' ('.$plan['price'].' '.$plan['gst'].'/year)';
        }
        if ($parts === []) {
            return 'Talk to our team and we will share the right plan for you.';
        }
        $last = array_pop($parts);

        return ($parts === [] ? $last : implode(', ', $parts).', and '.$last).'. School CRM is separate — contact us for School CRM pricing.';
    }

    /** Every software SaaS Admin has put on the website, the ones coming soon included. */
    public function software(WebsiteSite $site): View
    {
        return $this->page('software', $site, $site->details(), 'Business Software',
            'Compare the software '.WebsiteSite::BRAND.' offers: features, prices and demos on one page.',
            ['software' => $this->cards($site)]);
    }

    public function softwareShow(WebsiteSite $site, string $software): View|RedirectResponse
    {
        $product = $site->software()->find($software);
        if ($product === null && isset(SoftwareCatalog::MOVED[$software])) {
            return redirect()->route('website.software.show', SoftwareCatalog::MOVED[$software], 301);
        }
        abort_if($product === null, 404);

        if ($product->isComingSoon()) {
            return $this->page('software-soon', $site, $site->details(), $product->name.' – Coming Soon', $product->summary, [
                'product' => $product,
                'ready' => array_values(array_filter($this->cards($site), fn (array $card): bool => ! $card['soon'])),
            ]);
        }

        return $this->page('software-show', $site, $site->details(), $product->name, $product->summary, [
            'product' => $product,
            'plans' => $site->software()->plans($product),
            'others' => array_values(array_filter($this->cards($site), fn (array $card): bool => $card['slug'] !== $product->slug)),
        ]);
    }

    /** A picture uploaded in SaaS Admin. The names are random, so an address never shows a changed picture. */
    public function softwareImage(string $file): BinaryFileResponse
    {
        $path = storage_path('app/software/'.$file);
        abort_unless(is_file($path), 404);

        return response()->file($path, ['Cache-Control' => 'public, max-age=604800', 'X-Content-Type-Options' => 'nosniff']);
    }

    /** The old address of the pricing page. */
    public function plans(): RedirectResponse
    {
        return redirect()->route('website.pricing', [], 301);
    }

    /** /contact typed by hand: the home page opens its contact form for this address. */
    public function contact(): RedirectResponse
    {
        return redirect(route('website.home').'#contact');
    }

    public function signIn(): RedirectResponse
    {
        return redirect()->route('workspace.login');
    }

    /** @return list<array<string, string|bool|null>> */
    private function cards(WebsiteSite $site): array
    {
        return $site->software()->listed()->map(fn (SoftwareProduct $product): array => [
            'slug' => $product->slug,
            'name' => $product->name,
            'category' => $product->category,
            'icon' => $product->icon,
            'summary' => $product->summary,
            'url' => $product->url(),
            'soon' => $product->isComingSoon(),
            'image' => $product->tourImageUrl(),
            'price' => $site->software()->startingPrice($product),
            'sign_in' => ! $product->isComingSoon() && $product->signInUrl() !== null ? $product->url().'#sign-in' : null,
        ])->values()->all();
    }

    /**
     * @param  array<string, mixed>  $details
     * @param  array<string, mixed>  $extra
     */
    private function page(string $page, WebsiteSite $site, array $details, string $title, string $description, array $extra = []): View
    {
        return view('website.'.$page, ['page' => str_starts_with($page, 'software-') ? 'software' : $page, 'site' => $details, 'brand' => WebsiteSite::BRAND, 'title' => $title, 'description' => $description] + $extra);
    }

    /** A chosen plan goes on to registration. Without one, the visitor first picks the software. */
    public function signUp(Request $request): RedirectResponse
    {
        return is_string($request->query('plan')) ? $this->register($request) : redirect()->route('website.software');
    }

    public function register(Request $request): RedirectResponse
    {
        return redirect()->route('workspace.register', $request->query());
    }

    public function start(Request $request, string $order): RedirectResponse
    {
        $record = FriendlyUrl::where(DB::table('billing_orders'), $order)->whereNotNull('upgrade_from_subscription_id')->first(['public_id']);
        abort_unless($record !== null, 404);
        $request->session()->regenerate();
        $request->session()->put('website.checkout', ['order' => $record->public_id, 'expires_at' => now()->addMinutes(20)->timestamp]);

        return redirect()->route('website.checkout.show', $order);
    }

    public function show(Request $request, string $order, TenantContext $context, RazorpayGateway $gateway, PaymentMethods $methods): View
    {
        $publicId = $this->selectOrderTenant($request, $order, $context);
        try {
            $billingOrder = BillingOrder::query()->where('public_id', $publicId)->firstOrFail();
            $account = $gateway->account();
            $keyId = $billingOrder->status === 'ready' && $methods->razorpayEnabled() && $account?->canReceiveWebhooks() === true
                && $account->ownsFingerprint($billingOrder->provider_account) ? $account->keyId : null;
            if ($keyId !== null) {
                $request->attributes->set('allow_razorpay_checkout', true);
            }

            return view('website.checkout', ['order' => $billingOrder, 'keyId' => $keyId]);
        } finally {
            $context->clear();
        }
    }

    public function verify(VerifyBillingCheckoutRequest $request, string $order, TenantContext $context, RazorpayGateway $gateway, SettleBillingCapture $settle): RedirectResponse
    {
        $publicId = $this->selectOrderTenant($request, $order, $context);
        try {
            $billingOrder = BillingOrder::query()->where('public_id', $publicId)->firstOrFail();
            $account = $gateway->account() ?? abort(503);
            $settle->handle($account, $billingOrder, $request->paymentId($billingOrder, $account));

            return redirect()->route('website.checkout.show', $order);
        } finally {
            $context->clear();
        }
    }

    private function selectOrderTenant(Request $request, string $id, TenantContext $context): string
    {
        $order = FriendlyUrl::where(DB::table('billing_orders'), $id)->whereNotNull('upgrade_from_subscription_id')->firstOrFail(['public_id', 'tenant_id']);
        $selection = $request->session()->get('website.checkout');
        abort_unless(is_array($selection) && ($selection['order'] ?? null) === $order->public_id && ($selection['expires_at'] ?? 0) >= now()->timestamp, 404);
        $context->set((int) $order->tenant_id);

        return (string) $order->public_id;
    }
}
