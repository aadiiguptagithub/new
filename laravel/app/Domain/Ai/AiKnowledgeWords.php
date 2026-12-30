<?php

namespace App\Domain\Ai;

/** Cuts names, remarks and questions into the words by which a record is found. The same way for both, so they meet. */
final class AiKnowledgeWords
{
    public const LONGEST = 32;

    /** Words of one record: a long report is found by its first ones. */
    private const PER_RECORD = 90;

    private const PER_QUESTION = 8;

    /** Words that stand in every sentence, in English, Hinglish and Hindi. */
    private const COMMON = 'a able about above after again all also am an and any are as ask at back be because been before being below best between both but by can could did do does doing done down each few for from further get give given go going good had has have having he her here hers him his how i if in into is it its just know last let like list make many may me mean might more most much must my need new next no nor not now of off ok okay on once one only or other our out over own please put said same say see she should show so some such take tell than that the their them then there these they this those through to today tomorrow too under until up us use very want was way we were what when where which while who whom whose why will with would write yes yesterday yet you your '
        .'aaj ab abhi agar aur aise aisa ap apna apne apni aap aapka aapke baad bana banao banado bare baare batana batao bata bhi bhai chahiye cheez dekh dekho dena de denge dijiye diya diye do dono ek gaya gayi gaye ha haan hai hain han hi ho hoga hogi hona hone hota hoti hu hua hue hui hum humara humare humko in is isi iska iske iski isko itna jab jaise jaisa jo ji ka kab kaha kahan kahi kaise kaisa kal kar karo karna karne karta karte karti kaun ke keliye ki kis kisi kiska kiske kiski kisko kitna kitne kitni ko koi kon konsa konsi kripya kuch kya kyon kyu liye lo mai main me mein mera mere meri mujhe na nahi nahin naya naye nayi ne nhi par pe pehle phir raha rahe rahi sab sabhi sakta sakte sath se sirf tak tha the thi to toh tum tumhara un unka unke unki unko us usi uska uske uski usko wala wale wali wo woh ya yaha yahan ye yeh '
        .'और का की के को है हैं था थे थी में से पर यह ये वह वो जो भी ही तो ने एक क्या कब कहाँ कहां कौन कैसे कितना कितने कितनी कर करो करना करने दो दे दिया हो होगा हुआ नहीं मेरा मेरे मेरी आप आपका हम हमारा मुझे बताओ बताइए दिखाओ लिए साथ तक अब आज कल सब कोई कुछ';

    /** Words of the work itself: nearly every record has them, so they find nothing. Some of them say what is looked for. */
    private const WORK = 'lead leads client clients customer customers enquiry enquiries inquiry quotation quotations quote quotes boq boqs estimate project projects visit visits site rate rates catalogue catalog item items status detail details info information number phone mobile email mail address contact name naam remark remarks note notes task tasks follow followup pending work working update updates report reports total amount price cost paisa rupee rupees rs inr sq sqft ft draft message whatsapp reply summary summarize studio company team sales manager owner call called calling '
        .'लीड ग्राहक क्लाइंट कोटेशन बीओक्यू प्रोजेक्ट विजिट रेट नाम नंबर फोन पता';

    /** What kind of record a word asks for. */
    private const ASKS_FOR = ['quotation' => 'quote', 'quote' => 'quote', 'boq' => 'boq', 'estimate' => 'boq', 'visit' => 'visit', 'measurement' => 'visit', 'naap' => 'visit', 'rate' => 'item', 'item' => 'item', 'catalogue' => 'item',
        'catalog' => 'item', 'project' => 'project', 'client' => 'client', 'customer' => 'client', 'lead' => 'lead', 'enquiry' => 'lead', 'inquiry' => 'lead', 'कोटेशन' => 'quote', 'विजिट' => 'visit', 'रेट' => 'item', 'प्रोजेक्ट' => 'project', 'लीड' => 'lead', 'ग्राहक' => 'client'];

    /** @var array<string, true>|null */
    private static ?array $skipped = null;

    /** @return list<string> the words of a record, each once */
    public static function of(string $text, int $most = self::PER_RECORD): array
    {
        self::$skipped ??= array_fill_keys(explode(' ', self::COMMON.' '.self::WORK), true);
        $words = [];
        foreach (self::cut($text) as $word) {
            if (isset(self::$skipped[$word]) || preg_match('/\A\p{N}\z/u', $word) === 1 || mb_strlen($word) < 2) {
                continue;
            }
            $words[self::root($word)] = true;
            if (count($words) >= $most) {
                break;
            }
        }

        return array_map(strval(...), array_keys($words));
    }

    /** @return list<string> */
    public static function ofQuestion(string $question): array
    {
        return self::of($question, self::PER_QUESTION);
    }

    /** @return list<string> the kinds of record this question names */
    public static function kindsAskedFor(string $question): array
    {
        $kinds = [];
        foreach (self::cut($question) as $word) {
            $kind = self::ASKS_FOR[$word] ?? self::ASKS_FOR[self::root($word)] ?? null;
            if ($kind !== null) {
                $kinds[$kind] = true;
            }
        }

        return array_keys($kinds);
    }

    /** @return list<string> */
    private static function cut(string $text): array
    {
        $text = mb_strtolower(mb_scrub(mb_substr($text, 0, 12000), 'UTF-8'));
        // Hindi letters with a dot have two spellings that look the same.
        $text = class_exists(\Normalizer::class) ? (\Normalizer::normalize($text, \Normalizer::FORM_C) ?: $text) : $text;
        $text = strtr($text, ['०' => '0', '१' => '1', '२' => '2', '३' => '3', '४' => '4', '५' => '5', '६' => '6', '७' => '7', '८' => '8', '९' => '9']);
        // 3,50,000 is one number, and a phone number is one word however it is written.
        $text = (string) preg_replace('/(?<=\d),(?=\d)/', '', $text);
        $text = (string) preg_replace_callback('/(?<!\d)(?:\+?91[\s-]?|0)?([6-9](?:[\s-]?\d){9})(?!\d)/', fn (array $found): string => ' '.preg_replace('/\D/', '', $found[1]).' ', $text);
        preg_match_all('/[\p{L}\p{M}\p{N}]+/u', $text, $found);

        return array_map(fn (string $word): string => mb_substr($word, 0, self::LONGEST), $found[0]);
    }

    /** Kitchens and kitchen are one word, and so are Sharmaji and Sharma. */
    private static function root(string $word): string
    {
        $word = preg_match('/\A[a-z]{4,}ji\z/', $word) === 1 ? substr($word, 0, -2) : $word;

        return preg_match('/\A[a-z]{4,}s\z/', $word) === 1 && ! str_ends_with($word, 'ss') ? substr($word, 0, -1) : $word;
    }
}
