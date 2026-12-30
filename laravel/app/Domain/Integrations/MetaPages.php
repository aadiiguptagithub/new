<?php

namespace App\Domain\Integrations;

use Illuminate\Support\Facades\DB;

/** The Facebook pages and Instant Forms saved in a Meta Lead Ads connection. */
final class MetaPages
{
    /** @return array<int|string, array<string, mixed>> */
    public static function of(object $connection): array
    {
        $pages = json_decode((string) ($connection->settings ?? ''), true)['pages'] ?? [];

        return is_array($pages) ? array_filter($pages, is_array(...)) : [];
    }

    /**
     * Whether new leads of this page are brought in by themselves: it was switched on, it is subscribed, or it is
     * the only page. A token that sees many pages does not start importing all of them.
     *
     * @param  array<int|string, array<string, mixed>>  $pages
     */
    public static function fetches(array $pages, int|string $pageId): bool
    {
        $page = $pages[$pageId] ?? null;

        return $page !== null && ($page['enabled'] ?? true)
            && ($page['auto'] ?? (! empty($page['subscribed']) || count($pages) === 1));
    }

    /**
     * Adds or renews pages. The pages that bring leads now go on doing so: a second page must not switch the first
     * one off just because it is no longer the only one. Pages that are found together are all new, so none of them
     * starts by itself.
     *
     * @param  array<int|string, array<string, mixed>>  $pages
     * @param  array<int|string, array<string, mixed>>  $found  what is known now, by page
     * @return array<int|string, array<string, mixed>>
     */
    public static function with(array $pages, array $found): array
    {
        if (array_diff_key($found, $pages) !== []) {
            foreach (array_filter(array_keys($pages), static fn (int|string $id): bool => self::fetches($pages, $id)) as $id) {
                $pages[$id]['auto'] = true;
            }
        }
        foreach ($found as $id => $facts) {
            $pages[$id] = $facts + ($pages[$id] ?? []) + ['id' => (string) $id, 'name' => 'Facebook Page '.$id, 'enabled' => true, 'subscribed' => false, 'forms' => []];
        }

        return $pages;
    }

    /** @param  array<string, string>  $secrets */
    public static function token(array $secrets, int|string $pageId): string
    {
        return ($secrets['page_token_'.$pageId] ?? '') ?: ($secrets['access_token'] ?? '');
    }

    /**
     * Changes the saved pages while the row is locked, so two changes at the same time never undo each other.
     *
     * @param  callable(array<int|string, array<string, mixed>>): array<int|string, array<string, mixed>>  $edit
     */
    public static function change(int $connectionId, callable $edit): void
    {
        self::changeSettings($connectionId, static function (array $settings) use ($edit): array {
            $pages = is_array($settings['pages'] ?? null) ? array_filter($settings['pages'], is_array(...)) : [];

            return ['pages' => $edit($pages)] + $settings;
        });
    }

    /**
     * The same for everything saved about the connection. Gives the settings as they are afterwards.
     *
     * @param  callable(array<string, mixed>): array<string, mixed>  $edit
     * @return array<string, mixed>
     */
    public static function changeSettings(int $connectionId, callable $edit): array
    {
        return DB::transaction(static function () use ($connectionId, $edit): array {
            $row = DB::table('integration_connections')->where('id', $connectionId)->lockForUpdate()->first(['settings']);
            $before = json_decode((string) ($row->settings ?? ''), true) ?: [];
            $after = $edit($before);
            if ($row !== null && $after !== $before) {
                DB::table('integration_connections')->where('id', $connectionId)
                    ->update(['settings' => json_encode($after, JSON_THROW_ON_ERROR), 'updated_at' => now()]);
            }

            return $after;
        }, 3);
    }
}
