<?php

namespace App\Domain\Crm;

use Illuminate\Database\Query\Builder;

/**
 * The questionnaires that come with the app. A studio gets its own copy the first time one is sent (or, for site visits,
 * when the studio is set up); the copy counts as ready-made until somebody changes its title or its questions.
 */
final class ReadyQuestionnaires
{
    /**
     * The ones a client can be sent from a lead, under the key that stands for them until the studio has a copy.
     *
     * @return array<string, array{title: string, fields: list<array<string, mixed>>}>
     */
    public static function forLeads(): array
    {
        $schema = new LeadFormSchema;

        return [
            'ready-design-requirements' => ['title' => 'Interior design requirements', 'fields' => $schema->fields(LeadFormSchema::V61_HIGH_INTEREST)],
            'ready-requirements-brief' => ['title' => 'Project requirements brief', 'fields' => $schema->fields(LeadFormSchema::BRIEF)],
            'ready-follow-up' => ['title' => 'Follow-up qualification', 'fields' => $schema->fields(LeadFormSchema::V61_MEDIUM_INTEREST)],
        ];
    }

    /** @param  list<array<string, mixed>>  $fields */
    public static function matches(array $ready, string $title, array $fields): bool
    {
        // Loose on purpose: MySQL gives the keys of a JSON object back in its own order.
        return $ready['title'] === $title && $ready['fields'] == $fields;
    }

    /**
     * Puts the forms that are still as they came with the app first and marks them (is_ready); needs "version" in the query.
     * Compared here, not in SQL: MariaDB keeps JSON as plain text and cannot compare it with a value.
     */
    public static function first(Builder $forms): Builder
    {
        $ready = array_column([...array_values(self::forLeads()), ...LeadForms::defaultSiteVisitTemplates()], null, 'title');
        $same = $forms->cloneWithout(['columns'])->cloneWithoutBindings(['select'])->whereIn('version.title', array_keys($ready))
            ->get(['version.id', 'version.title', 'version.fields'])
            ->filter(static fn (object $form): bool => self::matches($ready[$form->title] ?? ['title' => null, 'fields' => []], $form->title, json_decode($form->fields, true)))
            ->map(static fn (object $form): int => (int) $form->id);

        return $forms->selectRaw(($same->isEmpty() ? '0' : 'version.id IN ('.$same->implode(', ').')').' AS is_ready')->orderByDesc('is_ready');
    }
}
