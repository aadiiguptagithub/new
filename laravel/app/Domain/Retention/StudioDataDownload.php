<?php

namespace App\Domain\Retention;

use App\Domain\Crm\LeadIntake;
use App\Domain\Crm\LeadSource;
use App\Support\DisplayTime;
use App\Support\SpreadsheetText;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use ZipArchive;

/**
 * Everything a studio saved, for its owner to keep: the records as spreadsheets in one ZIP, and the private files in
 * ZIPs of a size any connection can finish. The oldest files come first, because they are the first to go.
 */
class StudioDataDownload
{
    /** Bytes and files in one ZIP. A larger file has a ZIP of its own. */
    private const PART_BYTES = 100_000_000;

    private const PART_FILES = 500;

    private const ROWS = 1000;

    public function __construct(private StudioFiles $files) {}

    /** @return list<array{number: int, files: int, bytes: int, from: ?string, to: ?string}> */
    public function parts(int $tenantId): array
    {
        $parts = [];
        $part = null;
        foreach (StudioFiles::oldestFirst($tenantId)->select(['bytes', 'created_at'])->cursor() as $file) {
            if ($part === null || $part['files'] >= self::PART_FILES || ($part['bytes'] + (int) $file->bytes) > self::PART_BYTES) {
                if ($part !== null) {
                    $parts[] = $part;
                }
                $part = ['number' => count($parts) + 1, 'files' => 0, 'bytes' => 0, 'from' => $file->created_at, 'to' => null];
            }
            $part['files']++;
            $part['bytes'] += (int) $file->bytes;
            $part['to'] = $file->created_at;
        }

        return $part === null ? [] : [...$parts, $part];
    }

    /** The path of a new ZIP with the files of this part, or null when there is no such part. The caller deletes it. */
    public function filesZip(int $tenantId, int $number): ?string
    {
        $parts = $this->parts($tenantId);
        $part = $parts[$number - 1] ?? null;
        if ($part === null) {
            return null;
        }
        $before = array_sum(array_column(array_slice($parts, 0, $number - 1), 'files'));
        $files = StudioFiles::oldestFirst($tenantId)->offset($before)->limit($part['files'])->get();

        return $this->zip(function (ZipArchive $zip) use ($tenantId, $files, $before): void {
            $missing = [];
            foreach ($files as $place => $file) {
                $name = sprintf('%05d %s %s', $before + $place + 1, substr((string) $file->created_at, 0, 10), $this->fileName((string) $file->name));
                $path = $this->files->path($tenantId, (string) $file->kind, (int) $file->id);
                if ($path === null) {
                    $missing[] = $name;

                    continue;
                }
                $zip->addFile($path, StudioFiles::FOLDERS[$file->kind].'/'.$name);
                // Photos, PDFs and videos are packed already.
                $zip->setCompressionIndex($zip->count() - 1, ZipArchive::CM_STORE);
            }
            if ($missing !== []) {
                $zip->addFromString('Files not found.txt', "These files are in your list, but not on the server any more:\r\n\r\n".implode("\r\n", $missing)."\r\n");
            }
        });
    }

    /** The path of a new ZIP with one spreadsheet for every kind of record. The caller deletes it. */
    public function recordsZip(int $tenantId): string
    {
        $made = [];
        try {
            return $this->zip(function (ZipArchive $zip) use ($tenantId, &$made): void {
                foreach ($this->sheets($tenantId) as $name => [$heading, $rows, $line]) {
                    $made[] = $path = $this->temporary();
                    $this->sheet($path, $heading, $rows, $line);
                    $zip->addFile($path, $name.'.csv');
                }
            });
        } finally {
            foreach ($made as $path) {
                @unlink($path);
            }
        }
    }

    /**
     * Name of the sheet => its heading, its rows, and how a row becomes one or more lines.
     *
     * @return array<string, array{list<string>, Builder, \Closure(object): list<list<string|int|null>>}>
     */
    private function sheets(int $tenantId): array
    {
        $of = static fn (string $table, string $as): Builder => DB::table($table.' as '.$as)->where($as.'.tenant_id', $tenantId);
        $on = static fn (string $theirs, string $ours): \Closure => static fn ($join) => $join->on($theirs.'.id', '=', $ours);
        $day = static fn (?string $time): string => $time === null ? '' : DisplayTime::format($time, 'Y-m-d H:i');
        $rupees = static fn (int|string|null $minor): string => $minor === null ? '' : bcdiv((string) $minor, '100', 2);
        $list = static fn (?string $json): string => implode(', ', array_filter((array) json_decode((string) $json, true), 'is_scalar'));
        $person = static fn (Builder $rows, string $member): Builder => $rows->leftJoin('memberships as member', 'member.id', '=', $member)->leftJoin('users as person', 'person.id', '=', 'member.user_id');

        return [
            'Leads' => [
                ['Name', 'Phone', 'Email', 'More phones', 'More emails', 'Source', 'Status', 'Handled by', 'Requirements', 'More details', 'Closing note', 'Received', 'Archived'],
                $person($of('leads', 'row')->leftJoin('lead_statuses as status', 'status.id', '=', 'row.status_id'), 'row.assignee_id')->select(['row.*', 'status.name as status_name', 'person.name as handler']),
                fn (object $row): array => [[$row->name, $row->phone, $row->email, $list($row->alternate_phones), $list($row->alternate_emails), LeadSource::tryFrom((string) $row->source)?->label() ?? $row->source,
                    $row->status_name, $row->handler, $row->requirements, $this->details($row->intake), $row->closing_notes, $day($row->created_at), $day($row->archived_at)]],
            ],
            'Lead history' => [
                ['Lead', 'When', 'Who', 'What', 'Text'],
                $of('lead_activity', 'row')->join('leads as lead', $on('lead', 'row.lead_id'))->leftJoin('users as person', 'person.id', '=', 'row.user_id')->select(['row.id', 'row.kind', 'row.body', 'row.created_at', 'lead.name as lead', 'person.name as person']),
                fn (object $row): array => [[$row->lead, $day($row->created_at), $row->person ?? 'System', Str::headline(str_replace('.', ' ', (string) $row->kind)), $row->body]],
            ],
            'Follow-ups and site visits' => [
                ['Lead', 'Kind', 'Title', 'When', 'State', 'Given to', 'Place', 'Notes', 'Review of the visit', 'Finished'],
                $person($of('lead_tasks', 'row')->join('leads as lead', $on('lead', 'row.lead_id')), 'row.assignee_id')->select(['row.id', 'row.kind', 'row.title', 'row.starts_at', 'row.state', 'row.location', 'row.notes', 'row.visit_review_state', 'row.finished_at', 'lead.name as lead', 'person.name as handler']),
                fn (object $row): array => [[$row->lead, $row->kind === 'site_visit' ? 'Site visit' : 'Follow-up', $row->title, $day($row->starts_at), Str::headline((string) $row->state), $row->handler, $row->location, $row->notes, Str::headline((string) $row->visit_review_state), $day($row->finished_at)]],
            ],
            'Clients' => [
                ['Name', 'Phone', 'Email', 'Address', 'City', 'Added'],
                $of('clients', 'row')->select('row.*'),
                fn (object $row): array => [[$row->name, $row->phone, $row->email, $row->address, $row->city, $day($row->created_at)]],
            ],
            'Projects' => [
                ['Project', 'Client', 'Lead', 'Status', 'Quotation', 'Value (INR)', 'Address', 'City', 'Confirmed'],
                $of('projects', 'row')->join('clients as client', $on('client', 'row.client_id'))->join('leads as lead', $on('lead', 'row.lead_id'))->join('boq_quotations as quote', $on('quote', 'row.quotation_id'))
                    ->select(['row.id', 'row.name', 'row.status', 'row.address', 'row.city', 'row.created_at', 'client.name as client', 'lead.name as lead', 'quote.number', 'quote.grand_total_minor']),
                fn (object $row): array => [[$row->name, $row->client, $row->lead, Str::headline((string) $row->status), $row->number, $rupees($row->grand_total_minor), $row->address, $row->city, $day($row->created_at)]],
            ],
            'BOQ items' => [
                ['BOQ', 'Lead', 'Room / work', 'Item', 'Specification', 'Included', 'Quantity', 'Unit', 'Amount (INR)', 'Discount (INR)', 'Tax (INR)', 'Total (INR)', 'BOQ made'],
                $of('boq_template_lines', 'row')->join('boq_templates as boq', $on('boq', 'row.template_id'))->join('leads as lead', $on('lead', 'boq.lead_id'))->join('boq_template_groups as room', $on('room', 'row.group_id'))
                    ->join('boq_catalogue_item_versions as item', $on('item', 'row.catalogue_version_id'))->leftJoin('boq_line_calculations as sum', $on('sum', 'row.current_calculation_id'))
                    ->where('boq.kind', 'scope')->whereNull('row.archived_at')
                    ->select(['row.id', 'row.included', 'row.quantity', 'boq.name as boq', 'boq.created_at', 'lead.name as lead', 'room.name as room', 'item.name as item', 'item.specification', 'sum.result']),
                function (object $row) use ($day, $rupees): array {
                    $sum = json_decode((string) $row->result, true) ?: [];

                    return [[$row->boq, $row->lead, $row->room, $row->item, $row->specification, $row->included ? 'Yes' : 'No', $sum['billable_quantity'] ?? $row->quantity, $sum['unit_snapshot']['code'] ?? '',
                        $rupees($sum['subtotal_minor'] ?? null), $rupees($sum['discount_minor'] ?? null), $rupees($sum['tax_minor'] ?? null), $rupees($sum['total_minor'] ?? null), $day($row->created_at)]];
                },
            ],
            'Quotations' => [
                ['Number', 'Version', 'Lead', 'BOQ', 'Status', 'Final', 'Total (INR)', 'Made', 'Sent', 'Reason of rejection'],
                $of('boq_quotations', 'row')->join('leads as lead', $on('lead', 'row.lead_id'))->join('boq_templates as boq', $on('boq', 'row.template_id'))
                    ->select(['row.id', 'row.number', 'row.edition', 'row.status', 'row.is_final', 'row.grand_total_minor', 'row.created_at', 'row.sent_at', 'row.rejection_reason', 'lead.name as lead', 'boq.name as boq']),
                fn (object $row): array => [[$row->number, 'V'.$row->edition, $row->lead, $row->boq, Str::headline((string) $row->status), $row->is_final ? 'Yes' : 'No', $rupees($row->grand_total_minor), $day($row->created_at), $day($row->sent_at), $row->rejection_reason]],
            ],
            'Quotation items' => [
                ['Number', 'Version', 'Room / work', 'Item', 'Quantity', 'Unit', 'Total (INR)'],
                $of('boq_quotations', 'row')->select(['row.id', 'row.number', 'row.edition', 'row.snapshot']),
                fn (object $row): array => array_map(static fn (array $item): array => [$row->number, 'V'.$row->edition, $item['room'] ?? '', $item['name'] ?? '', $item['quantity'] ?? '', $item['unit'] ?? '', $rupees($item['amounts']['total_minor'] ?? null)],
                    array_values(array_filter((array) ((json_decode((string) $row->snapshot, true) ?: [])['lines'] ?? []), 'is_array'))),
            ],
        ];
    }

    /**
     * @param  list<string>  $heading
     * @param  \Closure(object): list<list<string|int|null>>  $line
     */
    private function sheet(string $path, array $heading, Builder $rows, \Closure $line): void
    {
        $output = fopen($path, 'wb') ?: throw new RuntimeException('The download could not be written.');
        try {
            fwrite($output, "\xEF\xBB\xBF");
            fputcsv($output, $heading, escape: '');
            $rows->chunkById(self::ROWS, function ($some) use ($output, $line): void {
                foreach ($some as $row) {
                    foreach ($line($row) as $cells) {
                        fputcsv($output, array_map(static fn (string|int|null $cell): string => is_numeric($cell) ? (string) $cell : SpreadsheetText::safe((string) $cell), $cells), escape: '');
                    }
                }
            }, 'row.id', 'id');
        } finally {
            fclose($output);
        }
    }

    /** What was asked at the first contact, as "Budget: 10 lakh". */
    private function details(?string $intake): string
    {
        $details = [];
        foreach ((array) json_decode((string) $intake, true) as $key => $value) {
            if (is_scalar($value) && trim((string) $value) !== '') {
                $details[] = (LeadIntake::LABELS[$key] ?? Str::headline((string) $key)).': '.$value;
            }
        }

        return implode(' | ', $details);
    }

    /** @param \Closure(ZipArchive): void $fill */
    private function zip(\Closure $fill): string
    {
        $path = $this->temporary();
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('The download could not be made.');
        }
        try {
            $fill($zip);
        } catch (\Throwable $exception) {
            $zip->close();
            @unlink($path);
            throw $exception;
        }
        if ($zip->count() === 0) {
            $zip->addFromString('Empty.txt', "Nothing is saved here yet.\r\n");
        }
        if (! $zip->close()) {
            @unlink($path);
            throw new RuntimeException('The download could not be saved.');
        }

        return $path;
    }

    private function temporary(): string
    {
        return tempnam(sys_get_temp_dir(), 'studio-data-') ?: throw new RuntimeException('No room for the download.');
    }

    /** A name every computer accepts, with its ending. */
    private function fileName(string $name): string
    {
        $extension = Str::of(pathinfo($name, PATHINFO_EXTENSION))->replaceMatches('/[^A-Za-z0-9]/', '')->limit(8, '')->lower()->value();
        $base = Str::of(pathinfo($name, PATHINFO_FILENAME))->replaceMatches('/[^\p{L}\p{N}_ ()-]+/u', ' ')->squish()->limit(80, '')->value();

        return ($base === '' ? 'File' : $base).($extension === '' ? '' : '.'.$extension);
    }
}
