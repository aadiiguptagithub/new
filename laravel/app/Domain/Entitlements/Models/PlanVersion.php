<?php

namespace App\Domain\Entitlements\Models;

use App\Domain\Entitlements\BillingCycle;
use App\Domain\Entitlements\PlanExtras;
use App\Domain\Entitlements\PlanPrice;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use LogicException;

/**
 * @property int $id
 * @property int $plan_id
 * @property string $public_id
 * @property int $version
 * @property string $name
 * @property ?string $description
 * @property string $currency
 * @property int $monthly_amount_minor
 * @property int $quarterly_amount_minor
 * @property int $half_yearly_amount_minor
 * @property int $annual_amount_minor
 * @property int $seat_limit
 * @property int $project_limit
 * @property int $boq_limit
 * @property int $quotation_limit
 * @property int $widget_limit
 * @property int $whatsapp_qr_limit
 * @property int $whatsapp_api_limit
 * @property int $storage_limit_bytes
 * @property bool $meta_integration
 * @property bool $google_integration
 * @property bool $unlimited_leads
 * @property bool $boq_pdf_only
 * @property bool $conversion_api
 * @property bool $personal_whatsapp
 * @property bool $whatsapp_business_api
 * @property string $automation_level
 * @property bool $site_visit
 * @property bool $mobile_app
 * @property bool $web_access
 * @property bool $custom_seats
 * @property bool $custom_storage
 */
class PlanVersion extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [];

    protected $hidden = ['id', 'plan_id', 'created_by'];

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'monthly_amount_minor' => 'integer',
            'quarterly_amount_minor' => 'integer',
            'half_yearly_amount_minor' => 'integer',
            'annual_amount_minor' => 'integer',
            'seat_limit' => 'integer',
            'project_limit' => 'integer',
            'boq_limit' => 'integer',
            'quotation_limit' => 'integer',
            'widget_limit' => 'integer',
            'whatsapp_qr_limit' => 'integer',
            'whatsapp_api_limit' => 'integer',
            'storage_limit_bytes' => 'integer',
            'meta_integration' => 'boolean',
            'google_integration' => 'boolean',
            'unlimited_leads' => 'boolean',
            'boq_pdf_only' => 'boolean',
            'conversion_api' => 'boolean',
            'personal_whatsapp' => 'boolean',
            'whatsapp_business_api' => 'boolean',
            'site_visit' => 'boolean',
            'mobile_app' => 'boolean',
            'web_access' => 'boolean',
            'custom_seats' => 'boolean',
            'custom_storage' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::creating(fn (self $version) => $version->public_id ??= (string) Str::ulid());
        static::updating(fn () => throw new LogicException('Plan versions are immutable. Create a new version.'));
        static::deleting(fn () => throw new LogicException('Plan versions must be retained. Archive the plan instead.'));
    }

    public function monthlyPrice(): string
    {
        return PlanPrice::format($this->monthly_amount_minor);
    }

    /**
     * What a plan card says next to "Unlimited BOQ": "Yes", "PDF" (sent as PDF only), or the
     * limit when the plan has one, so a limited plan is never advertised as unlimited.
     */
    public static function boqAllowanceLabel(object $version): string
    {
        $pdfOnly = (bool) ($version->boq_pdf_only ?? false);
        $limit = (int) ($version->boq_limit ?? 0);
        if ($limit > 0) {
            return 'No · up to '.number_format($limit).($pdfOnly ? ' (PDF)' : '');
        }

        return $pdfOnly ? 'PDF' : 'Yes';
    }

    /** What a plan says about leads: "Unlimited", or the monthly number once the SaaS Admin has set one. */
    public static function leadAllowanceLabel(object $version): string
    {
        $limit = PlanExtras::leadsPerMonth($version);

        return $limit === 0 ? 'Unlimited' : 'Up to '.number_format($limit).' a month';
    }

    public function amountForCycle(string $cycle): int
    {
        if (! in_array($cycle, BillingCycle::VALUES, true)) {
            throw new LogicException('Invalid subscription billing cycle.');
        }

        return BillingCycle::amountFromVersion($this, $cycle);
    }

    public function quarterlyPrice(): string
    {
        return PlanPrice::format($this->amountForCycle(BillingCycle::QUARTERLY));
    }

    public function halfYearlyPrice(): string
    {
        return PlanPrice::format($this->amountForCycle(BillingCycle::HALF_YEARLY));
    }

    public function annualPrice(): string
    {
        return PlanPrice::format($this->annual_amount_minor);
    }

    public function isFree(): bool
    {
        return $this->monthly_amount_minor === 0 && $this->annual_amount_minor === 0;
    }

    /** What a plan says about one kind of WhatsApp number: "No", "Yes" or "Up to 3 numbers". */
    public static function whatsAppLabel(object $version, string $type): string
    {
        [$flag, $column] = $type === 'qr' ? ['personal_whatsapp', 'whatsapp_qr_limit'] : ['whatsapp_business_api', 'whatsapp_api_limit'];
        $limit = (int) ($version->{$column} ?? 0);

        return match (true) {
            ! ($version->{$flag} ?? false) => 'No',
            $limit === 0 => 'Yes',
            default => 'Up to '.number_format($limit).' '.($limit === 1 ? 'number' : 'numbers'),
        };
    }
}
