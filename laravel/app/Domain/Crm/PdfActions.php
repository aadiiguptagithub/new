<?php

namespace App\Domain\Crm;

/**
 * Whether a PDF carries something that runs: a script, a program to start, a file or media inside it.
 *
 * Only the document's own objects are read. Pictures and fonts are compressed bytes in which any few letters turn up
 * by chance, so a search of the whole file refuses ordinary scans.
 */
final class PdfActions
{
    private const RUNS = '~/(?:JavaScript|JS|Launch|RichMedia|EmbeddedFiles?|SubmitForm|ImportData)(?![A-Za-z0-9_.-])~i';

    /** What a page may do when it opens: going to a page is ordinary, anything else is not. */
    private const ON_OPEN = '~/(?:OpenAction|AA)\s*<<(?!\s*/(?:S\s*/GoTo|D\s*\[|Type\s*/Action\s*/S\s*/GoTo))~i';

    /** Objects packed together are unpacked up to this size. */
    private const UNPACKED_BYTES = 8 * 1024 * 1024;

    public static function found(string $bytes): bool
    {
        [$objects, $packed] = self::read($bytes);
        foreach ([$objects, ...$packed] as $part) {
            // "/J#61vaScript" is the same name as "/JavaScript".
            $part = (string) preg_replace_callback('/#([0-9a-f]{2})/i', static fn (array $code): string => chr((int) hexdec($code[1])), $part);
            if (preg_match(self::RUNS, $part) === 1 || preg_match(self::ON_OPEN, $part) === 1) {
                return true;
            }
        }

        return false;
    }

    /** @return array{0:string,1:list<string>} the text around the streams, and what packed object streams hold */
    private static function read(string $bytes): array
    {
        $objects = '';
        $packed = [];
        $at = 0;
        while (preg_match('/(?<!end)stream\r?\n/', $bytes, $start, PREG_OFFSET_CAPTURE, $at) === 1) {
            $begin = $start[0][1] + strlen($start[0][0]);
            $end = strpos($bytes, 'endstream', $begin);
            if ($end === false) {
                break;
            }
            $before = substr($bytes, $at, $start[0][1] - $at);
            $objects .= $before."\n";
            $head = substr($before, (int) strrpos($before, ' obj'));
            $body = substr($bytes, $begin, $end - $begin);
            if (preg_match('/\d\s+\d+\s+obj\b/', $body) === 1) {
                // Objects hidden inside what only looks like a stream.
                $packed[] = $body;
            }
            if (preg_match('~/Type\s*/ObjStm~', $head) === 1) {
                $open = @gzuncompress($body, self::UNPACKED_BYTES);
                $packed[] = is_string($open) ? $open : (str_contains($head, '/Filter') ? '' : $body);
            }
            $at = $end + 9;
        }

        return [$objects.substr($bytes, $at), $packed];
    }
}
