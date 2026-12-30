<?php

namespace App\Domain\Ai;

use Illuminate\Support\Facades\DB;

/**
 * Puts stand-ins such as [CLIENT_1], [PHONE_1] and [EMAIL_1] in the place of clients' names, numbers and addresses
 * before a text leaves for the AI service, and puts the real ones back in its answer. The AI can still talk about
 * "client 1", and staff read the name.
 *
 * With $shared (the studio's own switch) everything goes as it is, except a name that reads like an order to the AI.
 */
final class AiPrivacy
{
    /** Words that are part of many clients' names and also of everyday questions: never taken for a client alone. */
    private const EVERYDAY = [
        'kitchen', 'modular', 'wardrobe', 'interior', 'interiors', 'design', 'designs', 'designer', 'studio', 'office', 'villa', 'house', 'home', 'homes', 'flat', 'room', 'rooms',
        'bedroom', 'living', 'dining', 'bathroom', 'balcony', 'ceiling', 'floor', 'flooring', 'wall', 'door', 'window', 'furniture', 'project', 'projects', 'client', 'customer', 'lead', 'leads',
        'quotation', 'quote', 'rate', 'rates', 'item', 'items', 'catalogue', 'visit', 'site', 'task', 'tasks', 'today', 'status', 'pending', 'follow', 'message', 'whatsapp', 'final', 'draft',
        'school', 'hotel', 'cafe', 'restaurant', 'clinic', 'hospital', 'shop', 'store', 'showroom', 'apartment', 'apartments', 'tower', 'residency', 'heights', 'enterprises', 'company', 'private',
        'limited', 'group', 'the', 'and', 'new', 'test', 'demo', 'budget', 'total', 'price', 'wood', 'glass', 'marble', 'plywood', 'material', 'labour', 'work', 'team', 'sales', 'manager', 'owner',
        'please', 'show', 'list', 'give', 'create', 'add', 'make', 'with', 'from', 'this', 'that', 'have', 'what', 'when', 'where', 'which', 'more', 'last', 'next', 'best', 'good', 'home', 'north', 'south', 'east', 'west', 'central',
    ];

    /** Questions whose answer is contact data of the client. */
    private const CONTACT_QUESTION = '/\bname\b|phone|mobile|whats\s?app|e-?mail|address|location|contact|naam|pata\b|नाम|पता|फोन|मोबाइल/iu';

    /** Stands for an answer the AI may not read. */
    public const FILLED_IN = '[filled in]';

    private const EMAIL = '/[\p{L}\p{N}._%+\-]+@[\p{L}\p{N}\-]+(?:\.[\p{L}\p{N}\-]+)+/u';

    /** Indian mobiles in their usual spellings, numbers with a country code, and landlines with their area code. */
    private const PHONE = '/(?<![\p{L}\p{N}.,])(?:(?:\+?91[\s-]?|0)?[6-9]\d{4}[\s-]?\d{5}|(?:\+?91[\s-]?|0)?[6-9]\d{2}-\d{3}-\d{4}|(?:\+?91[\s-]?|0)?[6-9]\d{3}-\d{3}-\d{3}|\+\d{1,3}[\s-]?\d[\d\s-]{6,13}\d|\(?0\d{2,4}\)?[\s-]?\d{6,8})(?![\p{L}\p{N}])/u';

    /** @var array<string, string> stand-in without brackets => the real text */
    private array $real = [];

    /** @var array<string, string> lower-case real text => stand-in */
    private array $standIn = [];

    /** @param  array<string, string>  $known  the stand-ins of this conversation so far */
    public function __construct(public readonly bool $shared = false, array $known = [])
    {
        foreach ($known as $token => $text) {
            if (preg_match('/\A(?:CLIENT|PHONE|EMAIL)_\d{1,3}\z/', (string) $token) === 1) {
                $this->real[$token] = (string) $text;
                $this->standIn[mb_strtolower((string) $text)] = $token;
            }
        }
    }

    /** The name of a client as the AI may read it. */
    public function name(string $name): string
    {
        $clean = AiText::clean($name, 120);
        if ($clean === '' || ($this->shared && ! AiText::looksLikeOrder($name))) {
            return $clean;
        }

        return '['.$this->token('CLIENT', $clean).']';
    }

    /** A saved answer to a question of a form: contact data of the client only when the studio shares it. */
    public function answer(string $question, string $answer, string $type = ''): string
    {
        return ! $this->shared && $answer !== '' && ($type === 'location' || preg_match(self::CONTACT_QUESTION, $question) === 1) ? self::FILLED_IN : $answer;
    }

    /** One choice of a list of leads, clients or projects: "Lead · Rohit Sharma (Kanpur)" keeps only the stand-in. */
    public function choice(string $text): string
    {
        if ($this->shared) {
            return AiText::clean($text, 110);
        }
        $parts = preg_split('/\s+[·—|]\s+|\s+\(/u', (string) preg_replace('/\A\s*Lead\s+·\s+/u', '', $text), 2) ?: [''];

        return $this->name($parts[0]);
    }

    /**
     * Learns which clients of this studio are named in these texts, so that their names are recognised in them.
     * One question to the database for all texts together.
     *
     * @param  list<string>  $texts
     */
    public function learn(int $tenantId, array $texts): void
    {
        if ($this->shared || $tenantId <= 0) {
            return;
        }
        $parts = [];
        foreach ($texts as $text) {
            preg_match_all('/[\p{L}\p{M}\p{N}.\'’&]+/u', mb_substr($text, 0, 12000), $found);
            $words = $found[0];
            $count = count($words);
            for ($start = 0; $start < $count; $start++) {
                for ($length = 2; $length <= 4 && $start + $length <= $count; $length++) {
                    $part = implode(' ', array_slice($words, $start, $length));
                    $parts[mb_strtolower($part)] = $part;
                    $parts[mb_strtolower(rtrim($part, '.'))] = rtrim($part, '.');
                }
            }
        }
        foreach (array_chunk(array_values($parts), 1500) as $chunk) {
            foreach (['leads', 'clients'] as $table) {
                foreach (DB::table($table)->where('tenant_id', $tenantId)->whereIn('name', $chunk)->distinct()->limit(60)->pluck('name') as $name) {
                    $this->name((string) $name);
                }
            }
        }
    }

    /** A text for the AI. $byPerson: written by staff, where the first name alone also means the client. */
    public function mask(string $text, bool $byPerson = false): string
    {
        if ($this->shared || $text === '') {
            return $text;
        }
        $text = strtr($text, ['०' => '0', '१' => '1', '२' => '2', '३' => '3', '४' => '4', '५' => '5', '६' => '6', '७' => '7', '८' => '8', '९' => '9']);
        $text = (string) preg_replace_callback(self::EMAIL, fn (array $found): string => '['.$this->token('EMAIL', $found[0]).']', $text);
        $text = (string) preg_replace_callback(self::PHONE, fn (array $found): string => '['.$this->token('PHONE', $found[0]).']', $text);

        $names = [];
        foreach ($this->real as $token => $name) {
            if (! str_starts_with($token, 'CLIENT_') || mb_strlen($name) < 3) {
                continue;
            }
            $names[mb_strtolower($name)] = $token;
            if ($byPerson && str_contains($name, ' ')) {
                foreach (preg_split('/\s+/', $name) ?: [] as $word) {
                    $word = mb_strtolower(trim($word, '.,'));
                    if (mb_strlen($word) >= 4 && ! in_array($word, self::EVERYDAY, true)) {
                        // The same first name of two clients: the first one met, which is the most recent client.
                        $names += [$word => $token];
                    }
                }
            }
        }
        if ($names === []) {
            return $text;
        }
        uksort($names, fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));
        foreach (array_chunk($names, 80, true) as $some) {
            $pattern = '/(?<![\p{L}\p{M}\p{N}_\[])(?:'.implode('|', array_map(fn (string|int $name): string => preg_quote((string) $name, '/'), array_keys($some))).')(?![\p{L}\p{M}\p{N}_\]])/iu';
            $text = (string) preg_replace_callback($pattern, fn (array $found): string => isset($names[mb_strtolower($found[0])]) ? '['.$names[mb_strtolower($found[0])].']' : $found[0], $text);
        }

        return $text;
    }

    /**
     * The same for a whole structure; keys stay as they are.
     *
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    public function maskAll(array $data): array
    {
        array_walk_recursive($data, function (mixed &$value): void {
            if (is_string($value)) {
                $value = $this->mask($value);
            }
        });

        return $data;
    }

    /** The answer of the AI with the real names, numbers and addresses back in place. */
    public function restore(string $text): string
    {
        if ($this->real === []) {
            return $text;
        }

        return (string) preg_replace_callback('/\[(CLIENT|PHONE|EMAIL)[_ ](\d{1,3})\]|\b(CLIENT|PHONE|EMAIL)_(\d{1,3})\b/i',
            fn (array $found): string => $this->real[strtoupper($found[3] ?? $found[1]).'_'.(int) ($found[4] ?? $found[2])] ?? $found[0], $text);
    }

    /** Whether every stand-in of $sent is still in $answer: a tidied text must not lose a phone number. */
    public function keptAll(string $sent, string $answer): bool
    {
        preg_match_all('/\b(?:CLIENT|PHONE|EMAIL)_\d{1,3}\b/', $sent, $found);
        foreach (array_unique($found[0]) as $token) {
            if (preg_match('/\b'.$token.'\b/', $answer) !== 1) {
                return false;
            }
        }

        return true;
    }

    /** @return array<string, string> the stand-ins used in these texts, for the memory of the conversation */
    public function used(string $texts): array
    {
        return array_filter($this->real, fn (string $token): bool => preg_match('/\b'.$token.'\b/', $texts) === 1, ARRAY_FILTER_USE_KEY);
    }

    /** What the AI is told about the stand-ins; nothing when there are none. */
    public function rule(): string
    {
        return $this->real === [] ? '' : "\nSTAND-INS: [CLIENT_1], [PHONE_1], [EMAIL_1] and the like stand for real names, phone numbers and emails that are kept from you. "
            .'Copy them exactly, brackets included, wherever you mean that person, number or address (also inside JSON values). Never guess what is behind them, and never explain or mention that they are stand-ins.';
    }

    private function token(string $kind, string $text): string
    {
        $key = mb_strtolower($text);
        if (isset($this->standIn[$key])) {
            return $this->standIn[$key];
        }
        $number = 1;
        while (isset($this->real[$kind.'_'.$number])) {
            $number++;
        }
        $token = $kind.'_'.$number;
        $this->real[$token] = $text;
        $this->standIn[$key] = $token;

        return $token;
    }
}
