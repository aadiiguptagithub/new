<?php

namespace App\Domain\WhatsApp;

use App\Domain\Crm\VisitMedia;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use XMLReader;
use ZipArchive;

/** Reads the first sheet of an Excel file, or a CSV file, as rows of text. Formulas are never run. */
final class ContactSheet
{
    private const COLUMNS = 50;

    /** @return list<list<string>> */
    public static function rows(UploadedFile $file, int $limit): array
    {
        $path = (string) $file->getRealPath();
        if (! $file->isValid() || ! is_file($path) || filesize($path) < 1 || filesize($path) > config('whatsapp.upload_kilobytes') * 1024) {
            self::reject('Choose a file up to 5 MB that is not empty.');
        }
        $excel = file_get_contents($path, length: 4) === "PK\x03\x04";
        if ($excel) {
            try {
                VisitMedia::inspect(new UploadedFile($path, 'contacts.xlsx', null, null, true));
            } catch (ValidationException $exception) {
                self::reject((string) collect($exception->errors())->flatten()->first());
            }
        }
        $rows = $excel ? self::excel($path, $limit) : self::csv($path, $limit);
        $rows = array_values(array_filter($rows, static fn (array $row): bool => implode('', $row) !== ''));
        if ($rows === []) {
            self::reject('This file has no rows. Choose another file.');
        }

        return $rows;
    }

    /** @return list<list<string>> */
    private static function csv(string $path, int $limit): array
    {
        $text = (string) file_get_contents($path);
        $text = match (true) {
            str_starts_with($text, "\xFF\xFE") => mb_convert_encoding(substr($text, 2), 'UTF-8', 'UTF-16LE'),
            str_starts_with($text, "\xFE\xFF") => mb_convert_encoding(substr($text, 2), 'UTF-8', 'UTF-16BE'),
            str_starts_with($text, "\xEF\xBB\xBF") => substr($text, 3),
            mb_check_encoding($text, 'UTF-8') => $text,
            default => mb_convert_encoding($text, 'UTF-8', 'Windows-1252'),
        };
        if (str_contains($text, "\0")) {
            self::reject('This is not an Excel or CSV file. Choose another file.');
        }
        $first = strtok($text, "\r\n") ?: '';
        $separators = [',' => substr_count($first, ','), ';' => substr_count($first, ';'), "\t" => substr_count($first, "\t")];
        arsort($separators);
        $stream = fopen('php://temp', 'r+b');
        if ($stream === false) {
            self::reject('The file could not be read. Try again.');
        }
        fwrite($stream, str_replace("\r", "\n", str_replace("\r\n", "\n", $text)));
        rewind($stream);
        $rows = [];
        while (count($rows) < $limit && ($row = fgetcsv($stream, null, (string) array_key_first($separators), '"', '')) !== false) {
            $rows[] = array_map(static fn (?string $cell): string => trim((string) $cell), array_slice($row, 0, self::COLUMNS));
        }
        fclose($stream);

        return $rows;
    }

    /** @return list<list<string>> */
    private static function excel(string $path, int $limit): array
    {
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            self::reject('The Excel file could not be read.');
        }
        $sheet = self::firstSheet($zip);
        $hasTexts = $zip->locateName('xl/sharedStrings.xml') !== false;
        $zip->close();

        /** @var list<string> $texts */
        $texts = [];
        if ($hasTexts) {
            self::walk($path, 'xl/sharedStrings.xml', static function (XMLReader $xml) use (&$texts): bool {
                if ($xml->localName === 'si') {
                    $texts[] = '';
                } elseif ($xml->localName === 't' && $texts !== []) {
                    // One cell can be split into several formatted pieces.
                    $texts[count($texts) - 1] .= $xml->readString();
                }

                return count($texts) <= 600000;
            });
        }

        /** @var array<int, array<int, string>> $rows */
        $rows = [];
        $column = -1;
        $type = '';
        self::walk($path, $sheet, static function (XMLReader $xml) use (&$rows, &$column, &$type, $texts, $limit): bool {
            if ($xml->localName === 'row') {
                if (count($rows) >= $limit) {
                    return false;
                }
                $rows[] = [];
                $column = -1;
            } elseif ($xml->localName === 'c') {
                $column = preg_match('/\A([A-Z]{1,3})\d/', (string) $xml->getAttribute('r'), $match) === 1 ? self::column($match[1]) : $column + 1;
                $type = (string) $xml->getAttribute('t');
            } elseif (in_array($xml->localName, ['v', 't'], true) && $rows !== [] && $column >= 0 && $column < self::COLUMNS) {
                $value = $xml->readString();
                $at = count($rows) - 1;
                $rows[$at][$column] = match (true) {
                    $xml->localName === 't' => ($rows[$at][$column] ?? '').$value,
                    $type === 's' => $texts[(int) $value] ?? '',
                    $type === '' || $type === 'n' => self::number($value),
                    default => $value,
                };
            }

            return true;
        });

        return array_values(array_map(static function (array $row): array {
            $filled = [];
            for ($at = 0, $width = $row === [] ? 0 : max(array_keys($row)) + 1; $at < $width; $at++) {
                $filled[] = trim($row[$at] ?? '');
            }

            return $filled;
        }, $rows));
    }

    private static function firstSheet(ZipArchive $zip): string
    {
        $workbook = (string) $zip->getFromName('xl/workbook.xml', 1048576);
        $links = (string) $zip->getFromName('xl/_rels/workbook.xml.rels', 1048576);
        if (preg_match('/<(?:\w+:)?sheet\b[^>]*\br:id="([^"]+)"/', $workbook, $sheet) === 1
            && preg_match('/<Relationship\b(?=[^>]*\bId="'.preg_quote($sheet[1], '/').'")[^>]*\bTarget="([^"]+)"/', $links, $target) === 1) {
            $name = str_starts_with($target[1], '/') ? ltrim($target[1], '/') : 'xl/'.$target[1];
            if (! str_contains($name, '..') && $zip->locateName($name) !== false) {
                return $name;
            }
        }
        if ($zip->locateName('xl/worksheets/sheet1.xml') === false) {
            self::reject('This Excel file has no sheet with rows.');
        }

        return 'xl/worksheets/sheet1.xml';
    }

    /** @param  callable(XMLReader): bool  $visit  gets each opening tag, returns false to stop */
    private static function walk(string $path, string $entry, callable $visit): void
    {
        $quiet = libxml_use_internal_errors(true);
        try {
            $xml = XMLReader::open('zip://'.$path.'#'.$entry, null, LIBXML_NONET | LIBXML_COMPACT);
            if (! $xml instanceof XMLReader) {
                self::reject('The Excel file could not be read.');
            }
            while ($xml->read()) {
                // A real workbook has no document type. One that does may try to pull in other files.
                if ($xml->nodeType === XMLReader::DOC_TYPE) {
                    self::reject('The Excel file could not be read.');
                }
                if ($xml->nodeType === XMLReader::ELEMENT && ! $visit($xml)) {
                    break;
                }
            }
            $xml->close();
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($quiet);
        }
    }

    private static function column(string $letters): int
    {
        return array_reduce(str_split($letters), static fn (int $sum, string $letter): int => $sum * 26 + ord($letter) - 64, 0) - 1;
    }

    /** Excel can keep a phone number as 9.87654321E9. */
    private static function number(string $value): string
    {
        return preg_match('/\A-?\d+(?:\.\d+)?E\+?\d+\z/i', $value) === 1 ? rtrim(rtrim(sprintf('%.4F', (float) $value), '0'), '.') : $value;
    }

    private static function reject(string $message): never
    {
        throw ValidationException::withMessages(['file' => $message]);
    }
}
