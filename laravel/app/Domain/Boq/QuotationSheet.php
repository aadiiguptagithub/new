<?php

namespace App\Domain\Boq;

use Illuminate\Support\Str;

/**
 * What the client's quotation paper lists, worked out once from the saved snapshot: the rooms with their
 * numbered lines, and the notes printed under them. The amounts are the ones the web page shows.
 */
final class QuotationSheet
{
    /**
     * @param  array<string, mixed>  $snapshot
     * @return list<array{name: string, total_minor: int, lines: list<array{number: int, name: string, specification: ?string, image: ?string, unit: string, quantity: string, rate_minor: ?int, amount_minor: int}>}>
     */
    public static function rooms(array $snapshot): array
    {
        $rooms = [];
        foreach ($snapshot['lines'] as $line) {
            $room = filled($line['room'] ?? null) ? (string) $line['room'] : 'General interior works';
            $amounts = $line['amounts'] ?? [];
            // The amount before discount and tax; older snapshots only kept the total, so it is worked back.
            $amount = array_key_exists('subtotal_minor', $amounts)
                ? (int) $amounts['subtotal_minor']
                : max(0, (int) ($amounts['total_minor'] ?? 0) - (int) ($amounts['tax_minor'] ?? 0) + (int) ($amounts['discount_minor'] ?? 0));
            $quantity = (string) $line['quantity'];
            $rooms[$room] ??= ['name' => $room, 'total_minor' => 0, 'lines' => []];
            $rooms[$room]['total_minor'] += $amount;
            $rooms[$room]['lines'][] = [
                'number' => 0,
                'name' => (string) $line['name'],
                'specification' => filled($line['specification'] ?? null) ? (string) $line['specification'] : null,
                'image' => filled($line['image'] ?? null) ? (string) $line['image'] : null,
                'unit' => (string) $line['unit'],
                'quantity' => str_contains($quantity, '.') ? rtrim(rtrim($quantity, '0'), '.') : $quantity,
                'rate_minor' => CostingEngine::unitRate(['subtotal_minor' => $amount] + $amounts, $quantity),
                'amount_minor' => $amount,
            ];
        }
        // Lines are numbered in the order they are printed: room after room.
        $number = 0;
        foreach ($rooms as &$room) {
            foreach ($room['lines'] as &$line) {
                $line['number'] = ++$number;
            }
        }
        unset($room, $line);

        return array_values($rooms);
    }

    /**
     * "3 spaces · 9 line items"
     *
     * @param  array<string, mixed>  $snapshot
     */
    public static function size(array $snapshot): string
    {
        [$spaces, $lines] = [count(self::rooms($snapshot)), count($snapshot['lines'])];

        return $spaces.' '.Str::plural('space', $spaces).' · '.$lines.' line '.Str::plural('item', $lines);
    }

    /**
     * What identifies the paper in its footer: the studio's GSTIN, or the quotation number where it has none.
     *
     * @param  array<string, mixed>  $snapshot
     */
    public static function identity(array $snapshot): string
    {
        return filled($snapshot['company']['gstin'] ?? null) ? 'GSTIN '.$snapshot['company']['gstin'] : 'Quotation ID '.$snapshot['number'];
    }

    /**
     * The lines of the total, as label and amount; the grand total stands apart. Charges appear only when there are any.
     *
     * @param  array<string, mixed>  $snapshot
     * @return list<array{0: string, 1: string}>
     */
    public static function totals(array $snapshot, callable $money): array
    {
        $amounts = array_map(intval(...), $snapshot['totals']);
        $rows = [
            ['BOQ subtotal', $money($amounts['subtotal_minor'])],
            ['Discount', ($amounts['discount_minor'] > 0 ? '− ' : '').$money($amounts['discount_minor'])],
            ['Taxable amount', $money($amounts['taxable_minor'])],
            ['Applicable GST', $money($amounts['tax_minor'])],
        ];
        if ($amounts['additional_charge_minor'] > 0) {
            $rows[] = [$snapshot['charge_label'] ?: 'Additional charges', $money($amounts['additional_charge_minor'])];
        }
        if ($amounts['charge_tax_minor'] > 0) {
            $rows[] = ['Additional work tax', $money($amounts['charge_tax_minor'])];
        }

        return $rows;
    }

    /**
     * The terms on the last page: the studio's own terms, or the standard ones when it wrote none.
     * The validity date is always stated when there is one.
     *
     * @param  array<string, mixed>  $snapshot
     * @return list<string>
     */
    public static function terms(array $snapshot, callable $date): array
    {
        $own = filled($snapshot['terms_conditions'] ?? null)
            ? array_values(array_filter(array_map(
                fn (string $line): string => ltrim(trim($line), "•-* \t"),
                preg_split('/\R+/', (string) $snapshot['terms_conditions']) ?: []
            ), fn (string $line): bool => $line !== ''))
            : [];
        $validity = filled($snapshot['quote_valid_until'] ?? null) ? 'This quotation is valid until '.$date($snapshot['quote_valid_until']).'.' : null;
        if ($own !== []) {
            return $validity === null ? $own : [...$own, $validity];
        }

        return ['All rates are in Indian Rupees (INR) based on saved measurements and specifications.',
            $validity ?? 'Material rates and lead times are subject to confirmation at the time of final approval.',
            'Any scope revisions will be issued as a fresh quotation version for transparent sign-off.'];
    }
}
