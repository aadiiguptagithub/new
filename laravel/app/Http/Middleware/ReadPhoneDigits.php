<?php

namespace App\Http\Middleware;

use App\Support\PhoneDigits;
use Illuminate\Foundation\Http\Middleware\TransformsRequest;

/** Every phone field of every form accepts a number typed in Hindi digits or with 0091. */
final class ReadPhoneDigits extends TransformsRequest
{
    protected function transform($key, $value)
    {
        return is_string($value) && $value !== '' && preg_match('/(?:\A|[._])(?:phone|whatsapp|mobile|whatsapp_number)\z/', (string) $key) === 1
            ? PhoneDigits::typed($value) : $value;
    }
}
