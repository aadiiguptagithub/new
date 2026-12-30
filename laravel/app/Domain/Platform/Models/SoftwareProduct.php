<?php

namespace App\Domain\Platform\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One software of the public website. SaaS Admin writes it, the website shows all but the hidden ones.
 *
 * @property int $id
 * @property string $public_id
 * @property string $slug
 * @property string $name
 * @property ?string $category
 * @property string $icon
 * @property string $summary
 * @property string $hero_title
 * @property ?string $hero_accent
 * @property string $hero_text
 * @property ?string $image_path
 * @property list<array{value: string, label: string}> $highlights
 * @property list<array{icon: string, title: string, text: string, points: list<string>}> $features
 * @property string $pricing_source
 * @property ?string $pricing_note
 * @property list<array{name: string, users: string, price: string, tax: string, period: string, popular: bool, features: list<string>}> $plans
 * @property list<array{q: string, a: string}> $faqs
 * @property string $login_mode
 * @property ?string $login_url
 * @property ?string $register_url
 * @property string $status
 * @property int $position
 * @property int $revision
 * @property ?Carbon $updated_at
 */
class SoftwareProduct extends Model
{
    /** "Coming soon" is listed on the website too, but its page has no prices, sign-in or sign-up yet. */
    public const STATUSES = ['published' => 'On the website', 'coming_soon' => 'Coming soon', 'hidden' => 'Hidden'];

    /** Where the price cards come from. */
    public const PRICING_SOURCES = [
        'custom' => 'Price cards written below',
        'workspace' => 'Published plans of this BOQ app',
    ];

    /** What the sign-in button of the software opens. */
    public const LOGIN_MODES = [
        'none' => 'No sign-in button',
        'workspace' => 'This BOQ app (user panel)',
        'link' => 'Another web address',
    ];

    public const ICONS = [
        'home' => 'Home', 'calculator' => 'Calculator', 'building' => 'Building', 'chart' => 'Chart', 'school' => 'School', 'message' => 'Chat',
        'group' => 'People', 'file' => 'Document', 'clipboard' => 'Checklist', 'layers' => 'Layers', 'calendar' => 'Calendar',
        'clock' => 'Clock', 'phone' => 'Phone', 'pin' => 'Location', 'globe' => 'Globe', 'bolt' => 'Lightning', 'card' => 'Payments',
        'receipt' => 'Invoice', 'shield' => 'Security', 'settings' => 'Settings', 'cloud' => 'Cloud', 'package' => 'Package', 'headset' => 'Support',
    ];

    /** Icons with a "Coming soon" picture of their own (site/images/software/soon-*.webp). The others share the general one. */
    private const SOON_PICTURES = ['building', 'chart', 'school', 'message'];

    protected $guarded = [];

    protected $hidden = ['id'];

    protected function casts(): array
    {
        return ['highlights' => 'array', 'features' => 'array', 'plans' => 'array', 'faqs' => 'array', 'position' => 'integer', 'revision' => 'integer'];
    }

    public function getRouteKeyName(): string
    {
        return 'slug';
    }

    /**
     * @param  Builder<SoftwareProduct>  $query
     * @return Builder<SoftwareProduct>
     */
    public function scopeListed(Builder $query): Builder
    {
        return $query->orderBy('position')->orderBy('id');
    }

    public function isComingSoon(): bool
    {
        return $this->status === 'coming_soon';
    }

    /** The address of the page on the website. */
    public function url(): string
    {
        return route('website.software.show', $this->slug);
    }

    public function imageUrl(): ?string
    {
        if ($this->image_path === null || $this->image_path === '') {
            return null;
        }

        return str_starts_with($this->image_path, 'site/') ? asset($this->image_path) : route('website.software.image', $this->image_path);
    }

    /** Its picture in the product tour of the home page: the real screen, or "Coming soon" until it is ready. */
    public function tourImageUrl(): ?string
    {
        if (! $this->isComingSoon()) {
            return $this->imageUrl();
        }

        return asset('site/images/software/soon-'.(in_array($this->icon, self::SOON_PICTURES, true) ? $this->icon : 'general').'.webp');
    }

    /** Null when the software has no sign-in of its own. */
    public function signInUrl(): ?string
    {
        return match ($this->login_mode) {
            'workspace' => route('workspace.login'),
            'link' => $this->login_url ?: null,
            default => null,
        };
    }

    public function signUpUrl(): ?string
    {
        return match ($this->login_mode) {
            'workspace' => route('workspace.register'),
            'link' => $this->register_url ?: null,
            default => null,
        };
    }
}
