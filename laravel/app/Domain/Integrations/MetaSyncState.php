<?php

namespace App\Domain\Integrations;

use Illuminate\Support\Facades\DB;

/**
 * What the automatic check of a Meta connection remembers. It is kept in the database, so clearing the cache on a
 * deploy does not forget which leads were already looked for.
 *
 * pages: { page: { at, trouble: null|{kind, message} } }
 * forms: { form: { count, at, moved, queued, since, tried, tried_count, fails } }   "at": every lead up to then is in
 * hook:  { verified, received, refused, why }                   Meta's own notifications
 */
final class MetaSyncState
{
    /** @return array{pages: array<int|string, array<string, mixed>>, forms: array<int|string, array<string, mixed>>, hook: array<string, mixed>, wait_until: int, ok_at: int} */
    public static function of(object $connection): array
    {
        $state = json_decode((string) ($connection->sync_state ?? ''), true);

        return (is_array($state) ? $state : []) + ['pages' => [], 'forms' => [], 'hook' => [], 'wait_until' => 0, 'ok_at' => 0];
    }

    /** @param  callable(array<string, mixed>): array<string, mixed>  $edit */
    public static function change(int $connectionId, callable $edit): void
    {
        DB::transaction(static function () use ($connectionId, $edit): void {
            $row = DB::table('integration_connections')->where('id', $connectionId)->lockForUpdate()->first(['sync_state']);
            if ($row !== null) {
                DB::table('integration_connections')->where('id', $connectionId)
                    ->update(['sync_state' => json_encode($edit(self::of($row)), JSON_THROW_ON_ERROR)]);
            }
        }, 3);
    }

    /** @param  callable(array<string, mixed>): ?array<string, mixed>  $edit  gives null to forget the form */
    public static function changeForm(int $connectionId, string $formId, callable $edit): void
    {
        self::change($connectionId, static function (array $state) use ($formId, $edit): array {
            $form = $edit($state['forms'][$formId] ?? []);
            unset($state['forms'][$formId]);
            if ($form !== null) {
                $state['forms'][$formId] = $form;
            }

            return $state;
        });
    }

    /** After a token was checked: old trouble is forgotten and the next check comes right away. Which leads are in stays known. */
    public static function fresh(int $connectionId): void
    {
        self::change($connectionId, static fn (array $state): array => [
            'pages' => [],
            'forms' => array_map(static fn (array $form): array => array_diff_key($form, ['queued' => 1, 'tried' => 1, 'tried_count' => 1, 'fails' => 1]), $state['forms']),
            'wait_until' => 0,
        ] + $state);
        DB::table('integration_connections')->where('id', $connectionId)->update(['synced_at' => null]);
    }

    /** @param  array<string, mixed>  $change */
    public static function hook(int $connectionId, array $change): void
    {
        self::change($connectionId, static fn (array $state): array => ['hook' => $change + $state['hook']] + $state);
    }
}
