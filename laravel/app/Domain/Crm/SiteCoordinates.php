<?php

namespace App\Domain\Crm;

/**
 * The site pin of a visit, read from the address text. A client's location shared on WhatsApp, or a
 * Google Maps link pasted into the address, carries the coordinates; a plain "28.6139, 77.2090" works
 * too. A short link (maps.app.goo.gl) carries none, and an address in words is not looked up anywhere.
 */
final class SiteCoordinates
{
    private const NUMBER = '(-?\d{1,3}\.\d{3,})';

    /** @return array{0:float,1:float}|null latitude and longitude, or null when the text has none */
    public static function fromText(?string $text): ?array
    {
        $text = trim((string) $text);
        if ($text === '') {
            return null;
        }
        $patterns = [
            // The pinned place of a Google Maps link, which is more exact than the centre of the map.
            '/!3d'.self::NUMBER.'!4d'.self::NUMBER.'/',
            '/[?&](?:q|query|ll|destination|daddr|center)=(?:loc:)?'.self::NUMBER.'(?:,|%2C)\s*\+?'.self::NUMBER.'/i',
            '/@'.self::NUMBER.','.self::NUMBER.'/',
            '/(?<![\d.])'.self::NUMBER.'\s*,\s*'.self::NUMBER.'(?![\d.])/',
        ];
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $text, $found) !== 1) {
                continue;
            }
            $lat = (float) $found[1];
            $lng = (float) $found[2];
            if ($lat >= -90 && $lat <= 90 && $lng >= -180 && $lng <= 180 && ($lat !== 0.0 || $lng !== 0.0)) {
                return [round($lat, 7), round($lng, 7)];
            }
        }

        return null;
    }
}
