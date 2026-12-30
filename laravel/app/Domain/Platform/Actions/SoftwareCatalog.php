<?php

namespace App\Domain\Platform\Actions;

use App\Domain\Platform\Models\SoftwareProduct;
use Illuminate\Support\Collection;

/** What the public website shows about the software SaaS Admin has published. */
class SoftwareCatalog
{
    /** The CRM the four main pages describe. Its price cards are the ones on the Pricing page. */
    public const MAIN_CRM = 'sales-crm';

    /** This application itself: the CRM for interior studios. */
    public const INTERIOR_CRM = 'interior-design-crm';

    /** Other pages of the website link to these two, so they can be hidden but not deleted or moved. */
    public const BUILT_IN = [self::MAIN_CRM, self::INTERIOR_CRM];

    /** Old page addresses and where each page lives now. */
    public const MOVED = ['boq-software' => self::INTERIOR_CRM];

    /** @var Collection<int, SoftwareProduct>|null */
    private ?Collection $listed = null;

    public function __construct(private WorkspacePlanCards $workspacePlans) {}

    /**
     * Every software visitors can see: the ones for sale and the ones coming soon.
     *
     * @return Collection<int, SoftwareProduct>
     */
    public function listed(): Collection
    {
        return $this->listed ??= SoftwareProduct::query()->whereIn('status', ['published', 'coming_soon'])->listed()->get();
    }

    /**
     * The software people can sign up for today.
     *
     * @return Collection<int, SoftwareProduct>
     */
    public function published(): Collection
    {
        return $this->listed()->where('status', 'published')->values();
    }

    public function find(string $slug): ?SoftwareProduct
    {
        return $this->listed()->firstWhere('slug', $slug);
    }

    /**
     * Price cards of one software, ready for the plan-cards partial.
     *
     * @return list<array<string, mixed>>
     */
    public function plans(SoftwareProduct $product): array
    {
        return $product->pricing_source === 'workspace' ? $this->workspacePlans->all() : $this->custom($product->plans, $product->signUpUrl());
    }

    /**
     * The cards of the Pricing page. They stay on the page even when the CRM itself is hidden from the list.
     *
     * @return list<array<string, mixed>>
     */
    public function mainPlans(): array
    {
        $product = SoftwareProduct::query()->where('slug', self::MAIN_CRM)->first();
        if ($product === null) {
            foreach (require resource_path('data/website-software.php') as $default) {
                if ($default['slug'] === self::MAIN_CRM) {
                    return $this->custom($default['plans'], null);
                }
            }

            return [];
        }

        return $this->plans($product);
    }

    /** "From ₹999 per month", or null when there is no price to show. */
    public function startingPrice(SoftwareProduct $product): ?string
    {
        if ($product->isComingSoon()) {
            return null;
        }
        foreach ($this->plans($product) as $plan) {
            if (! $plan['free'] && str_starts_with($plan['price'], '₹')) {
                return 'From '.$plan['price'].' '.$plan['period'];
            }
        }

        return null;
    }

    /** Where the BOQ app's plans are shown to visitors. */
    public function workspacePricingPage(): string
    {
        $product = $this->published()->firstWhere('pricing_source', 'workspace');

        return $product !== null ? $product->url().'#pricing' : route('website.software');
    }

    /** The page with the sign-in button: the header link of the website leads there. */
    public function signInPage(): string
    {
        $product = $this->published()->first(fn (SoftwareProduct $product): bool => $product->signInUrl() !== null);

        return $product !== null ? $product->url().'#sign-in' : route('website.sign-in');
    }

    /**
     * @param  list<array<string, mixed>>  $plans
     * @return list<array<string, mixed>>
     */
    private function custom(array $plans, ?string $signUp): array
    {
        return array_map(static fn (array $plan): array => [
            'name' => (string) ($plan['name'] ?? ''),
            'users' => (string) ($plan['users'] ?? ''),
            'popular' => (bool) ($plan['popular'] ?? false),
            'free' => false,
            'price' => (string) ($plan['price'] ?? ''),
            'gst' => (string) ($plan['tax'] ?? ''),
            'period' => (string) ($plan['period'] ?? ''),
            'features' => array_values((array) ($plan['features'] ?? [])),
            'href' => $signUp,
            'cycles' => null,
        ], $plans);
    }
}
