<?php

namespace App\Support;

final class SpreadsheetText
{
    public static function safe(string $text): string
    {
        return preg_match('/\A(?:[\x00-\x1f]|[\p{Z}\x00-\x20\x{FEFF}]*[=+@\-＝＋＠－])/u', $text) ? 'Text: '.$text : $text;
    }
}
