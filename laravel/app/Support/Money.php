<?php

namespace App\Support;

use App\Domain\Entitlements\PlanPrice;

final class Money
{
    public static function format(int $minor, string $currency = 'INR'): string
    {
        $code = strtoupper(trim($currency)) ?: 'INR';
        $sign = $minor < 0 ? '− ' : '';
        $abs = abs($minor);

        if ($code === 'INR') {
            return $sign.'₹'.PlanPrice::formatIndian($abs);
        }

        return $sign.$code.' '.PlanPrice::format($abs);
    }
}
