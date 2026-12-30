<?php

namespace App\Support;

use XMLWriter;
use ZipArchive;

final class AnalyticsSpreadsheet
{
    public static function download(array $rows, string $format, bool $complete = false)
    {
        $filename = $complete ? 'workspace-analytics-complete' : 'workspace-analytics';
        if ($format === 'csv') {
            return response()->streamDownload(function () use ($rows): void {
                $output = fopen('php://output', 'wb');
                fwrite($output, "\xEF\xBB\xBF");
                foreach ($rows as $row) {
                    fputcsv($output, array_map(fn ($cell) => is_string($cell) ? SpreadsheetText::safe($cell) : $cell, $row), escape: '');
                }
                fclose($output);
            }, $filename.'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
        }

        abort_unless(class_exists(ZipArchive::class) && class_exists(XMLWriter::class), 503, 'Excel export requires PHP Zip and XMLWriter.');
        $path = tempnam(sys_get_temp_dir(), 'analytics-');
        abort_unless(is_string($path), 503);
        $archive = new ZipArchive;
        try {
            abort_unless($archive->open($path, ZipArchive::OVERWRITE) === true, 503);
            $archive->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/></Types>');
            $office = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
            $relationships = 'http://schemas.openxmlformats.org/package/2006/relationships';
            $sheet = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
            $archive->addFromString('_rels/.rels', '<Relationships xmlns="'.$relationships.'"><Relationship Id="rId1" Type="'.$office.'/officeDocument" Target="xl/workbook.xml"/></Relationships>');
            $archive->addFromString('xl/_rels/workbook.xml.rels', '<Relationships xmlns="'.$relationships.'"><Relationship Id="rId1" Type="'.$office.'/worksheet" Target="worksheets/sheet1.xml"/></Relationships>');
            $archive->addFromString('xl/workbook.xml', '<workbook xmlns="'.$sheet.'" xmlns:r="'.$office.'"><sheets><sheet name="Analytics" sheetId="1" r:id="rId1"/></sheets></workbook>');
            $xml = new XMLWriter;
            $xml->openMemory();
            $xml->startDocument('1.0', 'UTF-8');
            $xml->startElementNS(null, 'worksheet', $sheet);
            $xml->startElement('sheetData');
            foreach ($rows as $row) {
                $xml->startElement('row');
                foreach ($row as $cell) {
                    $xml->startElement('c');
                    if (is_int($cell) || is_float($cell)) {
                        $xml->writeElement('v', (string) $cell);
                    } else {
                        $xml->writeAttribute('t', 'inlineStr');
                        $xml->startElement('is');
                        $xml->writeElement('t', preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', (string) $cell) ?? '');
                        $xml->endElement();
                    }
                    $xml->endElement();
                }
                $xml->endElement();
            }
            $xml->endElement();
            $xml->endElement();
            $xml->endDocument();
            $archive->addFromString('xl/worksheets/sheet1.xml', $xml->outputMemory());
            abort_unless($archive->close(), 503);
        } catch (\Throwable $error) {
            unlink($path);
            throw $error;
        }

        return response()->download($path, $filename.'.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend();
    }
}
