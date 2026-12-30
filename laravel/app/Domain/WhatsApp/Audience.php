<?php

namespace App\Domain\WhatsApp;

use App\Domain\Tenancy\TenantContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Builds the contact list of a campaign from a file, from leads and clients, or from typed numbers. */
class Audience
{
    public function __construct(private TenantContext $context) {}

    /**
     * Reads a file and counts what can be used. Without chosen columns the likely ones are picked.
     *
     * @return array{columns: list<string>, name_column: int|null, phone_column: int, ready: int, duplicates: int, invalid: int, contacts: array<int|string, string|null>}
     */
    public function file(UploadedFile $file, ?int $nameColumn = null, ?int $phoneColumn = null): array
    {
        $limit = (int) config('whatsapp.campaign_contacts');
        $rows = ContactSheet::rows($file, $limit + 2);
        $width = 1;
        foreach (array_slice($rows, 0, 50) as $row) {
            $width = max($width, count($row));
        }
        $hasTitles = collect($rows[0])->every(fn (string $cell): bool => WhatsAppModule::phone($cell) === null);
        $titles = $hasTitles ? array_shift($rows) : [];
        if (count($rows) > $limit) {
            throw ValidationException::withMessages(['file' => 'One campaign can have up to '.number_format($limit).' contacts. Split this file.']);
        }
        $columns = array_map(static fn (int $at): string => Str::limit(($titles[$at] ?? '') !== '' ? $titles[$at] : 'Column '.($at + 1), 60), range(0, $width - 1));
        $phoneColumn ??= $this->likely($columns, '/whats\s*app|mobile|phone|cell|number|contact\s*no/i') ?? $this->mostPhones($rows, $width);
        $nameColumn ??= $this->likely($columns, '/name|customer|client/i', $phoneColumn);
        if ($phoneColumn >= $width || ($nameColumn !== null && $nameColumn >= $width)) {
            throw ValidationException::withMessages(['phone_column' => 'Choose a column of this file.']);
        }

        return ['columns' => $columns, 'name_column' => $nameColumn, 'phone_column' => $phoneColumn,
            ...$this->collect(array_map(static fn (array $row): array => [$row[$phoneColumn] ?? '', $nameColumn === null ? null : ($row[$nameColumn] ?? null)], $rows))];
    }

    /** @return array{ready: int, duplicates: int, invalid: int, contacts: array<int|string, string|null>} */
    public function typed(string $text): array
    {
        $lines = array_filter(preg_split('/[\r\n,;]+/', $text) ?: [], static fn (string $line): bool => trim($line) !== '');

        return $this->collect(array_map(static fn (string $line): array => [$line, null], array_values($lines)));
    }

    /**
     * Leads and clients with a phone number, newest first.
     *
     * @return list<array{id: string, name: string, phone: string, kind: string}>
     */
    public function people(Viewer $viewer, string $search = '', int $limit = 200): array
    {
        $rows = $this->crm($viewer);
        if ($search !== '') {
            $like = '%'.addcslashes($search, '%_\\').'%';
            $digits = (string) preg_replace('/\D+/', '', $search);
            $rows->where(fn (Builder $match) => $match->where('name', 'like', $like)
                ->when(strlen($digits) >= 3, fn (Builder $phone) => $phone->orWhere('phone', 'like', '%'.$digits.'%')));
        }
        $people = [];
        foreach ($rows->orderByDesc('created_at')->limit($limit)->get() as $row) {
            $phone = WhatsAppModule::phone($row->phone);
            if ($phone !== null) {
                // Someone who is both a lead and a client is listed once.
                $people[$phone] ??= ['id' => $row->kind.':'.$row->public_id, 'name' => $row->name, 'phone' => (string) WhatsAppModule::display($phone), 'kind' => $row->kind === 'lead' ? 'Lead' : 'Client'];
            }
        }

        return array_values($people);
    }

    /**
     * @param  list<string>  $ids  "lead:ULID" or "client:ULID"
     * @return array{ready: int, duplicates: int, invalid: int, contacts: array<int|string, string|null>}
     */
    public function chosen(array $ids, Viewer $viewer): array
    {
        $rows = [];
        foreach (array_chunk(array_values(array_unique($ids)), 500) as $part) {
            foreach ($this->crm($viewer)->whereIn(DB::raw("CONCAT(kind, ':', public_id)"), $part)->get() as $row) {
                $rows[] = [(string) $row->phone, (string) $row->name];
            }
        }

        return $this->collect($rows);
    }

    private function crm(Viewer $viewer): Builder
    {
        $tenantId = $this->context->id();
        $leads = DB::table('leads')->where('tenant_id', $tenantId)->whereNull('archived_at')->whereNotNull('phone')
            ->when(! $viewer->seesAllLeads, fn (Builder $own) => $own->where('assignee_id', $viewer->membershipId))
            ->selectRaw("'lead' as kind, public_id, name, phone, created_at");
        $clients = DB::table('clients')->where('tenant_id', $tenantId)->whereNotNull('phone')->selectRaw("'client' as kind, public_id, name, phone, created_at")
            ->when(! $viewer->seesAllLeads, fn (Builder $none) => $none->whereRaw('1 = 0'));

        return DB::query()->fromSub($leads->unionAll($clients), 'person');
    }

    /**
     * @param  list<array{string, string|null}>  $rows  phone and name
     * @return array{ready: int, duplicates: int, invalid: int, contacts: array<int|string, string|null>}
     */
    private function collect(array $rows): array
    {
        $contacts = [];
        $duplicates = $invalid = 0;
        foreach ($rows as [$typed, $name]) {
            $phone = WhatsAppModule::phone($typed);
            if ($phone === null) {
                $invalid++;
            } elseif (array_key_exists($phone, $contacts)) {
                $duplicates++;
            } else {
                $contacts[$phone] = filled($name) ? Str::limit(trim((string) $name), 116, '') : null;
            }
        }

        return ['ready' => count($contacts), 'duplicates' => $duplicates, 'invalid' => $invalid, 'contacts' => $contacts];
    }

    /** @param  list<string>  $columns */
    private function likely(array $columns, string $pattern, ?int $except = null): ?int
    {
        foreach ($columns as $at => $title) {
            if ($at !== $except && preg_match($pattern, $title) === 1) {
                return $at;
            }
        }

        return null;
    }

    /** @param  list<list<string>>  $rows */
    private function mostPhones(array $rows, int $width): int
    {
        $best = 0;
        $most = -1;
        for ($at = 0; $at < $width; $at++) {
            $phones = count(array_filter(array_slice($rows, 0, 50), static fn (array $row): bool => WhatsAppModule::phone($row[$at] ?? '') !== null));
            if ($phones > $most) {
                [$best, $most] = [$at, $phones];
            }
        }

        return $best;
    }
}
