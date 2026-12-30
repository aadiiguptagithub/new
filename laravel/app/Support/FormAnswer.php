<?php

namespace App\Support;

use Illuminate\Support\Str;

/**
 * An answer as a person reads it. Meta and website forms send the stored key of a choice ("to_start_online_selling",
 * "amazon,_flipkart,_meesho"); only the page changes, never the saved answer.
 */
final class FormAnswer
{
    public static function readable(mixed $value, string $question = ''): string
    {
        $text = trim(is_array($value) ? implode(', ', array_filter($value, 'is_scalar')) : (is_scalar($value) ? (string) $value : ''));
        // A key has underscores and no spaces or capitals. A file, an address of a page or a person's user name stays as it is.
        if (! str_contains($text, '_')
            || preg_match('/[\s\p{Lu}@]|:\/\/|\.[a-z0-9]{2,5}\z/u', $text) === 1
            || preg_match('/\b(user ?name|user id|handle|instagram|insta|url|link|website|id)\b/i', str_replace('_', ' ', $question)) === 1) {
            return $text;
        }
        $words = trim((string) preg_replace('/[_\s]+/u', ' ', $text));

        return $words === '' ? $text : mb_strtoupper(mb_substr($words, 0, 1)).mb_substr($words, 1);
    }

    /** The question as a person reads it: "quote[city_name]" is "City Name". */
    public static function question(string $key): string
    {
        $clean = trim($key);
        if (preg_match('/\[([^\[\]]+)\]\s*\z/', $clean, $inner) === 1) {
            $clean = trim($inner[1]);
        }
        $clean = preg_replace('/^(quote|lead|contact|form|enquiry|inquiry|client|cust)_+/i', '', $clean) ?? $clean;
        $clean = trim((string) preg_replace('/\s+/', ' ', str_replace(['_', '-', '[', ']'], ' ', $clean)));

        return Str::headline($clean !== '' ? $clean : $key);
    }

    /**
     * The answers kept as text on a lead, one "question: answer" per line. A line without a question is a note; what an
     * earlier enquiry said follows under its date.
     *
     * @return list<array{question: ?string, answer: string}>
     */
    public static function lines(?string $text): array
    {
        $lines = [];
        foreach (preg_split('/\R/u', (string) $text) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $lines[] = match (true) {
                preg_match('/\A--- Previous \((.+)\) ---\z/u', $line, $part) === 1 => ['question' => null, 'answer' => 'Earlier enquiry · '.$part[1]],
                // The stored key of a question may be long; a sentence with a colon far inside is a note.
                preg_match('/\A([^:]{1,64}|[^:\s]{65,200}):(?!\/\/)\s*(.+)\z/u', $line, $part) === 1 => ['question' => self::question($part[1]), 'answer' => self::readable($part[2], $part[1])],
                default => ['question' => null, 'answer' => $line],
            };
        }

        return $lines;
    }
}
