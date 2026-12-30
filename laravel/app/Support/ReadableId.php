<?php

namespace App\Support;

use Illuminate\Support\Carbon;

final class ReadableId
{
    public static function make(string $prefix, string $publicId): string
    {
        $cleanPrefix = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $prefix) ?: 'REF');

        return $cleanPrefix.'-'.strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', $publicId) ?: $publicId, -6));
    }

    public static function company(string $publicId): string
    {
        return self::make('CMP', $publicId);
    }

    public static function subscription(string $publicId): string
    {
        return self::make('SUB', $publicId);
    }

    public static function order(string $publicId): string
    {
        return self::make('ORD', $publicId);
    }

    public static function payment(string $publicId): string
    {
        return self::make('MPY', $publicId);
    }

    public static function project(string $publicId): string
    {
        return self::make('PRJ', $publicId);
    }

    public static function invoice(string $number, mixed $issuedAt = null, ?int $id = null): string
    {
        $year = date('Y');
        if ($issuedAt !== null && $issuedAt !== '') {
            try {
                $year = Carbon::parse($issuedAt)->format('Y');
            } catch (\Throwable) {
                $year = date('Y');
            }
        }

        if ($id !== null && $id > 0) {
            return 'INV-'.$year.'-'.str_pad((string) $id, 4, '0', STR_PAD_LEFT);
        }

        $clean = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $number) ?: $number);

        return 'INV-'.$year.'-'.substr($clean, -6);
    }
}
