<?php

namespace App\Domain\Boq;

class CostingEngine
{
    /** v2: the unit rate is rounded to paise first, so the amount is exactly the shown rate × the billed quantity. */
    public const POLICY = 'boq-line-v2:quantity4-half-up;cost-components-paise;unit-rate-paise;discount-tax-half-up';

    public function __construct(private MeasurementEngine $measurements) {}

    public function calculate(array $input, array $unit, array $rates): array
    {
        $measurement = $this->measurements->measure($input['rows'], $input['method'], $unit, $input['dimension_unit'] ?? 'ft',
            $input['formula'] ?? null, $input['custom_unit_to_si'] ?? null, $input['multiplier'] ?? '1');
        $quantity = $measurement['quantity'];
        $waste = DecimalMath::field($input['waste_percent'] ?? '0', '50', 'Material wastage (%)', 'waste_percent');
        $markup = DecimalMath::field($input['markup_percent'] ?? '0', '1000', 'Markup (%)', 'markup_percent');
        $discount = DecimalMath::field($input['discount_percent'] ?? '0', '100', 'Discount (%)', 'discount_percent');
        $tax = DecimalMath::field($input['tax_percent'] ?? '0', '100', 'GST (%)', 'tax_percent');
        $materialRate = DecimalMath::input((string) $rates['material_rate_minor'], '99999999999999', 0);
        $labourRate = DecimalMath::input((string) $rates['labour_rate_minor'], '99999999999999', 0);
        $consumption = DecimalMath::round(DecimalMath::multiply($quantity, bcadd('1', DecimalMath::divide($waste, '100'), DecimalMath::SCALE)), 4);
        DecimalMath::bounded($consumption, '999999999');
        $billableWaste = in_array($input['billable_waste'] ?? false, [true, 1, '1'], true);
        $billable = $billableWaste ? $consumption : $quantity;
        $materialCost = $this->minor(DecimalMath::multiply($consumption, $materialRate));
        $labourCost = $this->minor(DecimalMath::multiply($quantity, $labourRate));
        $cost = $this->minor(bcadd((string) $materialCost, (string) $labourCost, DecimalMath::SCALE));
        $unitRate = $this->minor(DecimalMath::multiply(bcadd($materialRate, $labourRate, DecimalMath::SCALE), bcadd('1', DecimalMath::divide($markup, '100'), DecimalMath::SCALE)));
        $subtotal = $this->minor(DecimalMath::multiply($billable, (string) $unitRate));
        $discountMinor = $this->minor(DecimalMath::divide(DecimalMath::multiply((string) $subtotal, $discount), '100'));
        $taxable = $subtotal - $discountMinor;
        $taxMinor = $this->minor(DecimalMath::divide(DecimalMath::multiply((string) $taxable, $tax), '100'));
        $total = $this->minor(bcadd((string) $taxable, (string) $taxMinor));

        return ['policy' => self::POLICY, 'measurement' => $measurement, 'unit_snapshot' => $unit,
            'rates' => ['material_rate_minor' => (int) $materialRate, 'labour_rate_minor' => (int) $labourRate],
            'measured_quantity' => $quantity, 'consumption_quantity' => $consumption, 'billable_quantity' => $billable,
            'waste_percent' => $waste, 'billable_waste' => $billableWaste, 'markup_percent' => $markup, 'discount_percent' => $discount, 'tax_percent' => $tax,
            'material_cost_minor' => $materialCost, 'labour_cost_minor' => $labourCost, 'cost_minor' => $cost,
            'unit_selling_rate_minor' => $unitRate,
            'subtotal_minor' => $subtotal, 'discount_minor' => $discountMinor, 'taxable_minor' => $taxable,
            'tax_minor' => $taxMinor, 'total_minor' => $total, 'margin_minor' => $taxable - $cost];
    }

    /**
     * The rate the client reads for one billed unit, before discount and tax. Lines costed before the
     * rate was kept have it worked back from their amount.
     *
     * @param  array<string, mixed>  $amounts  a saved result, or the amounts kept on a quotation line
     */
    public static function unitRate(array $amounts, string $billedQuantity): ?int
    {
        if (isset($amounts['unit_selling_rate_minor'])) {
            return (int) $amounts['unit_selling_rate_minor'];
        }

        return bccomp($billedQuantity, '0', 4) > 0
            ? (int) bcadd(bcdiv((string) $amounts['subtotal_minor'], $billedQuantity, 4), '0.5', 0) : null;
    }

    private function minor(string $value): int
    {
        return (int) DecimalMath::round(DecimalMath::bounded($value, '99999999999999'), 0);
    }
}
