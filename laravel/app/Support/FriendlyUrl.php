<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

final class FriendlyUrl
{
    /**
     * What may stand in an address: a readable reference (`sonal-mehta`, `q-2026-000005`), the older
     * `{slug}-{12char_short_id}` or a raw 26-char ULID. All three keep working.
     */
    public const PATTERN = '(?:[0-9A-HJKMNP-TV-Z]{26}|[a-z0-9]+(?:-[a-z0-9]+)*)';

    public const STUDIO_PATTERN = '[a-z0-9]+(?:-[a-z0-9]+)*';

    /**
     * Tables whose records carry their own readable address in `url_reference`, with the paths they open under.
     * An address is unique inside its studio; the ones SaaS Admin lists across studios are unique everywhere.
     */
    private const REFERENCED = [
        'leads' => ['leads'],
        'clients' => ['clients'],
        'projects' => ['projects'],
        'boq_templates' => ['boqs', 'boq-templates'],
        'support_tickets' => ['support/tickets', 'support-tickets', 'tickets'],
        'tenants' => ['companies'],
    ];

    private const GLOBAL_REFERENCES = ['support_tickets', 'tenants'];

    /**
     * Build a clean, deduplicated `{slug}-{short12}` identifier from a record's ULID and one or more readable labels.
     */
    public static function id(string $publicId, ?string ...$labels): string
    {
        $short = strtolower(substr(trim($publicId), -12));
        $slug = self::slug(...$labels);

        return $slug.'-'.$short;
    }

    /** The record's own readable address, or the longer form for a record that has none yet. */
    public static function ref(?string $reference, string $publicId, ?string ...$labels): string
    {
        return $reference !== null && $reference !== '' ? $reference : self::id($publicId, ...$labels);
    }

    /** The readable address of a record known only by its id, for redirects. */
    public static function of(string $table, string $publicId, ?string ...$labels): string
    {
        return self::ref(DB::table($table)->where('public_id', $publicId)->value('url_reference'), $publicId, ...$labels);
    }

    /** A quotation is known by its number. */
    public static function quote(string $publicId, ?string $number): string
    {
        $reference = strtolower(trim((string) $number));

        return self::isQuoteNumber($reference) ? $reference : self::id($publicId, $number);
    }

    /**
     * Gives a new record its readable address: `sonal-mehta`, then `sonal-mehta-2` when that is taken.
     * It never changes afterwards, so links in messages and bookmarks stay good when a record is renamed.
     */
    public static function claim(string $table, int $id, ?string ...$labels): string
    {
        $row = DB::table($table)->where('id', $id)->first($table === 'tenants' ? ['public_id'] : ['public_id', 'tenant_id']);
        abort_if($row === null, 404);
        $base = self::slug(...$labels);
        $siblings = DB::table($table)->when(! in_array($table, self::GLOBAL_REFERENCES, true), static fn ($query) => $query->where('tenant_id', $row->tenant_id));

        if (! in_array($base, self::reserved($table), true) && ! (clone $siblings)->where('url_reference', $base)->exists()
            && self::store($table, $id, $base)) {
            return $base;
        }
        for ($try = 0; $try < 3; $try++) {
            $last = (int) (clone $siblings)->where('url_reference', 'like', $base.'-%')
                ->whereRaw('url_reference REGEXP ?', ['^'.$base.'-[0-9]{1,6}$'])
                ->selectRaw('MAX(CAST(SUBSTRING(url_reference, ?) AS UNSIGNED)) AS last_number', [strlen($base) + 2])->value('last_number');
            $next = $base.'-'.(max($last, 1) + 1);
            if (self::store($table, $id, $next)) {
                return $next;
            }
        }
        $long = self::id($row->public_id, ...$labels);
        self::store($table, $id, $long);

        return $long;
    }

    /** False when another record took the address at the same moment. */
    private static function store(string $table, int $id, string $reference): bool
    {
        try {
            DB::table($table)->where('id', $id)->update(['url_reference' => $reference]);

            return true;
        } catch (UniqueConstraintViolationException) {
            return false;
        }
    }

    /**
     * Words that already are a page of their own, such as /leads/create.
     *
     * @return list<string>
     */
    public static function reserved(string $table): array
    {
        $words = ['record'];
        foreach (Route::getRoutes()->getRoutes() as $route) {
            foreach (self::REFERENCED[$table] as $prefix) {
                // On a single domain every panel has a path of its own in front: app/leads/create.
                if (preg_match('#(?:\A|/)'.$prefix.'/([^/{}]+)#', $route->uri(), $match) === 1) {
                    $words[] = $match[1];
                }
            }
        }

        return array_values(array_unique($words));
    }

    private static function isQuoteNumber(string $reference): bool
    {
        return preg_match('/\Aq-\d{4}-\d{1,9}\z/', $reference) === 1;
    }

    /**
     * Build a clean SEO/human-readable slug from one or more labels (e.g. client name + project/BOQ title).
     */
    public static function slug(?string ...$labels): string
    {
        $segments = [];
        foreach ($labels as $raw) {
            if ($raw === null) {
                continue;
            }
            $part = Str::slug(trim($raw));
            if ($part === '') {
                continue;
            }
            // Avoid repeating prefixes when BOQ/project name already includes client name
            $duplicate = false;
            foreach ($segments as $index => $existing) {
                if ($part === $existing || str_starts_with($existing, $part.'-')) {
                    $duplicate = true;
                    break;
                }
                if (str_starts_with($part, $existing.'-')) {
                    $segments[$index] = $part;
                    $duplicate = true;
                    break;
                }
            }
            if (! $duplicate) {
                $segments[] = $part;
            }
        }

        $joined = implode('-', $segments);
        if ($joined === '') {
            return 'record';
        }
        if (strlen($joined) > 72) {
            $trimmed = substr($joined, 0, 72);
            $lastDash = strrpos($trimmed, '-');
            $joined = $lastDash !== false && $lastDash >= 16 ? substr($trimmed, 0, $lastDash) : rtrim($trimmed, '-');
        }

        return $joined !== '' ? $joined : 'record';
    }

    /**
     * Constrain an Eloquent or Query Builder to the record an address names, in any of the forms of PATTERN.
     *
     * @template TBuilder of QueryBuilder|EloquentBuilder
     *
     * @param  TBuilder  $query
     * @return TBuilder
     */
    public static function where(QueryBuilder|EloquentBuilder $query, string $identifier, string $tablePrefix = ''): QueryBuilder|EloquentBuilder
    {
        $prefix = $tablePrefix !== '' ? rtrim($tablePrefix, '.').'.' : '';
        $trimmed = trim($identifier);

        if (preg_match('/\A[0-9A-HJKMNP-TV-Z]{26}\z/i', $trimmed) === 1) {
            /** @var TBuilder $matched */
            $matched = $query->where($prefix.'public_id', strtoupper($trimmed));

            return $matched;
        }

        $table = self::table($query);
        $slug = strtolower($trimmed);
        if ($table === 'boq_quotations' && preg_match('/\A(q-\d{4}-\d{1,9})(?:-|\z)/', $slug, $number) === 1) {
            /** @var TBuilder $matched */
            $matched = $query->where($prefix.'number', strtoupper($number[1]));

            return $matched;
        }

        $short = self::extractShortId($slug);
        $named = match (true) {
            preg_match('/\A'.self::STUDIO_PATTERN.'\z/', $slug) !== 1 => null,
            isset(self::REFERENCED[$table]) => 'url_reference',
            $table === 'plans' => 'code',
            default => null,
        };
        if ($short === null && $named !== null) {
            /** @var TBuilder $matched */
            $matched = $query->where($prefix.$named, $slug);

            return $matched;
        }
        if ($short !== null) {
            /** @var TBuilder $matched */
            $matched = $query->where(static function ($q) use ($prefix, $short, $named, $slug): void {
                // The LIKE branch is needed on MariaDB, where short_id is a plain column that new rows leave empty.
                $q->where($prefix.'short_id', $short)
                    ->orWhere($prefix.'public_id', 'like', '%'.strtoupper($short));
                if ($named !== null) {
                    $q->orWhere($prefix.$named, $slug);
                }
            });

            return $matched;
        }

        abort(404);
    }

    private static function table(QueryBuilder|EloquentBuilder $query): string
    {
        $from = $query instanceof EloquentBuilder ? $query->getModel()->getTable() : $query->from;

        return is_string($from) ? strtolower(explode(' ', trim($from))[0]) : '';
    }

    public static function isRawUlid(string $identifier): bool
    {
        return preg_match('/\A[0-9A-HJKMNP-TV-Z]{26}\z/', $identifier) === 1;
    }

    public static function extractShortId(string $identifier): ?string
    {
        if (preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*-([0-9a-hjkmnp-tv-z]{12})\z/', strtolower(trim($identifier)), $matches) === 1) {
            return $matches[1];
        }

        return null;
    }
}
