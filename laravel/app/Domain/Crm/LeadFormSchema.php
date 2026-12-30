<?php

namespace App\Domain\Crm;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class LeadFormSchema
{
    public const BRIEF = "Project scope | textarea | required\nProperty type | text\nEstimated budget | text\nSite address & map pin | location";

    public const V61_HIGH_INTEREST = "Project type | select | required | Residential|Commercial|Hospitality|Other\nProperty location | location | required\nSpaces to design | textarea | required\nProject area (sq.ft) | number | required\nPreferred design style | select | required | Modern|Minimalist|Contemporary|Traditional|Luxury|Other\nInterior design requirements | textarea | required\nEstimated project budget (INR) | number | required\nExpected project start | select | required | Within one month|One to three months|Three to six months|Over six months|Undecided\nRequired completion date | date | required\nDecision maker | text | required";

    public const V61_MEDIUM_INTEREST = "What details do you need? | textarea | required\nPreferred follow-up time | text\nBudget or timeline concerns | textarea";

    public const V61_REJECTION_FEEDBACK = "Reason for rejection | textarea | required\nAdditional feedback | textarea";

    /** Names for steps nobody has named yet; the field builder offers the same ones. */
    public const STEP_NAMES = ['Your space', 'What you need', 'Budget & timeline', 'Style & finishes', 'Site details', 'A few more details', 'Anything else', 'Final touches'];

    /** The last step of every wizard: name, phone, email and consent. */
    public const CONTACT_STEP = 'Your details';

    private const STEP_LINE = '/\A={2,}\s*(.*?)\s*={2,}\z/u';

    public function fields(string $definition): array
    {
        $lines = array_values(preg_grep(self::STEP_LINE, $this->lines($definition), PREG_GREP_INVERT) ?: []);
        if ($lines === [] || count($lines) > 30) {
            throw ValidationException::withMessages(['definition' => 'Add between one and thirty fields.']);
        }
        $fields = [];
        foreach ($lines as $index => $line) {
            [$label, $type, $requirement, $choices] = array_pad(array_map('trim', explode('|', $line, 4)), 4, '');
            $type = $type === '' ? 'text' : $type;
            $separator = str_contains($choices, '|') ? '|' : ',';
            $options = $type === 'select' ? array_values(array_unique(array_filter(array_map('trim', explode($separator, $choices))))) : [];
            if ($label === '' || mb_strlen($label) > 100 || ! in_array($type, ['text', 'textarea', 'number', 'date', 'select', 'location'], true)
                || ! in_array($requirement, ['', 'required'], true) || ($type === 'select' && (count($options) < 2 || count($options) > 20))
                || ($type !== 'select' && $choices !== '') || collect($options)->contains(fn (string $option) => mb_strlen($option) > 100)) {
                throw ValidationException::withMessages(['definition' => 'Check the label, type, requirement and choices on line '.($index + 1).'.']);
            }
            $fields[] = ['key' => 'field_'.($index + 1), 'label' => $label, 'type' => $type, 'required' => $requirement === 'required', 'options' => $options];
        }

        return $fields;
    }

    /**
     * The steps named in a definition ("== Step name ==" above the fields of the step), with the keys of their fields.
     *
     * @return list<array{title: string, fields: list<string>}>
     */
    public function steps(string $definition): array
    {
        $lines = $this->lines($definition);
        if (preg_grep(self::STEP_LINE, $lines) === []) {
            return [];
        }
        $steps = [];
        $count = 0;
        foreach ($lines as $line) {
            if (preg_match(self::STEP_LINE, $line, $name) === 1) {
                $steps[] = ['title' => $name[1], 'fields' => []];

                continue;
            }
            if ($steps === []) {
                $steps[] = ['title' => self::STEP_NAMES[0], 'fields' => []];
            }
            $steps[array_key_last($steps)]['fields'][] = 'field_'.(++$count);
        }
        if (count($steps) > count(self::STEP_NAMES)) {
            throw ValidationException::withMessages(['definition' => 'Use at most '.count(self::STEP_NAMES).' steps.']);
        }
        foreach ($steps as $index => $step) {
            if ($step['title'] === '' || mb_strlen($step['title']) > 60) {
                throw ValidationException::withMessages(['definition' => 'Give step '.($index + 1).' a name of up to 60 characters.']);
            }
            if ($step['fields'] === []) {
                throw ValidationException::withMessages(['definition' => 'Step "'.$step['title'].'" has no fields. Add a field to it or remove the step.']);
            }
        }

        return $steps;
    }

    /**
     * Steps for a wizard whose owner has not made any: about three questions each.
     *
     * @param  list<array<string, mixed>>  $fields
     * @return list<array{title: string, fields: list<string>}>
     */
    public static function automaticSteps(array $fields): array
    {
        $keys = array_column($fields, 'key');
        $steps = [];
        foreach (array_chunk($keys, max(3, (int) ceil(count($keys) / count(self::STEP_NAMES)))) as $index => $chunk) {
            $steps[] = ['title' => self::STEP_NAMES[$index], 'fields' => $chunk];
        }

        return $steps;
    }

    /**
     * What a visitor goes through: the steps of a wizard with their fields, or nothing for a single page. A form
     * published before there were wizards is a single page. No field is ever left out.
     *
     * @param  list<array<string, mixed>>  $fields
     * @param  array<string, mixed>  $appearance
     * @return list<array{title: string, fields: list<array<string, mixed>>}>
     */
    public static function wizard(array $fields, array $appearance): array
    {
        return ($appearance['type'] ?? null) === 'wizard' ? self::grouped($fields, $appearance['steps'] ?? []) : [];
    }

    /**
     * The definition text of published fields, as the field builder edits it.
     *
     * @param  list<array<string, mixed>>  $fields
     * @param  array<string, mixed>  $appearance
     */
    public static function definition(array $fields, array $appearance = []): string
    {
        $line = static function (array $field): string {
            $options = $field['options'] ?? [];
            $separator = str_contains(implode('', $options), ',') ? ' | ' : ', ';

            return rtrim(implode(' | ', [$field['label'], $field['type'], $field['required'] ? 'required' : '', implode($separator, $options)]), ' |');
        };
        if (($appearance['steps'] ?? []) === []) {
            return implode("\n", array_map($line, $fields));
        }

        return implode("\n", array_map(
            static fn (array $step): string => implode("\n", ["== {$step['title']} ==", ...array_map($line, $step['fields'])]),
            self::grouped($fields, $appearance['steps']),
        ));
    }

    /**
     * @param  list<array<string, mixed>>  $fields
     * @return list<array{title: string, fields: list<array<string, mixed>>}>
     */
    private static function grouped(array $fields, mixed $steps): array
    {
        $left = array_column($fields, null, 'key');
        $grouped = [];
        foreach (is_array($steps) && $steps !== [] ? $steps : self::automaticSteps($fields) as $step) {
            $own = [];
            foreach ($step['fields'] ?? [] as $key) {
                if (isset($left[$key])) {
                    $own[] = $left[$key];
                    unset($left[$key]);
                }
            }
            if ($own !== []) {
                $grouped[] = ['title' => (string) ($step['title'] ?? ''), 'fields' => $own];
            }
        }
        if ($left !== []) {
            $grouped === []
                ? $grouped[] = ['title' => self::STEP_NAMES[0], 'fields' => array_values($left)]
                : array_push($grouped[array_key_last($grouped)]['fields'], ...array_values($left));
        }

        return $grouped;
    }

    /** @return list<string> */
    private function lines(string $definition): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/\R/u', $definition) ?: [])));
    }

    public function answers(array $fields, mixed $answers): array
    {
        $rules = ['answers' => ['nullable', 'array:'.implode(',', array_column($fields, 'key'))]];
        // A refusal names the question as the person sees it ("Area (sq ft)"), not its key ("answers.field 2").
        $names = [];
        foreach ($fields as $field) {
            $names['answers.'.$field['key']] = '"'.$field['label'].'"';
            $fieldRules = [$field['required'] ? 'required' : 'nullable', 'string', 'max:'.($field['type'] === 'textarea' ? 4000 : 250)];
            if ($field['type'] === 'select') {
                $fieldRules[] = Rule::in($field['options']);
            } elseif ($field['type'] === 'number') {
                $fieldRules = [$field['required'] ? 'required' : 'nullable', 'string'];
                $fieldRules[] = 'numeric';
                $fieldRules[] = 'min:0';
            } elseif ($field['type'] === 'date') {
                $fieldRules[] = 'date_format:Y-m-d';
            }
            $rules['answers.'.$field['key']] = $fieldRules;
        }
        $result = Validator::make(['answers' => $answers], $rules, [], $names)->validate()['answers'] ?? [];
        ksort($result);

        return $result;
    }

    public function origins(?string $value): array
    {
        $origins = array_values(array_unique(array_filter(array_map('trim', explode("\n", $value ?? '')))));
        if (count($origins) > 10) {
            throw ValidationException::withMessages(['origins' => 'Add at most ten allowed website origins.']);
        }
        foreach ($origins as $origin) {
            $https = preg_match('/\Ahttps:\/\/[a-z0-9]+(?:[.-][a-z0-9]+)*(?::[1-9][0-9]{0,4})?\z/', $origin);
            $local = app()->environment(['local', 'testing'])
                && preg_match('/\Ahttp:\/\/(?:localhost|127\.0\.0\.1|[a-z0-9.-]+\.test)(?::[1-9][0-9]{0,4})?\z/', $origin);
            if (! $https && ! $local) {
                throw ValidationException::withMessages(['origins' => 'Use complete HTTPS origins without paths or wildcards.']);
            }
        }

        return $origins;
    }
}
