<?php

namespace App\Support;

use Symfony\Component\HttpFoundation\StreamedResponse;

/** A CSV download that Excel opens with the right characters (UTF-8 with a BOM). */
class Csv
{
    /** @param  iterable<array<int, scalar|null>>  $lines */
    public static function download(iterable $lines, string $filename): StreamedResponse
    {
        return response()->streamDownload(function () use ($lines) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            foreach ($lines as $line) {
                // A cell starting with = + - @ would run as a formula in Excel: keep it text.
                fputcsv($out, array_map(fn ($v) => is_string($v) && $v !== '' && ! is_numeric($v) && in_array($v[0], ['=', '+', '-', '@'], true) ? "'".$v : $v, $line), escape: '');
            }
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
