<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use SimpleXMLElement;
use ZipArchive;

/**
 * Membaca file unggahan Excel (.xlsx) atau CSV menjadi baris-baris teks.
 *
 * Dipakai fitur impor supaya pengguna bisa mengunduh file Excel, mengubah
 * isinya di Excel, lalu mengunggahnya kembali. File CSV lama tetap didukung.
 */
class SpreadsheetReader
{
    /** Batas aman isi XML sheet yang dibaca, sekitar 40 MB setelah diekstrak. */
    private const MAX_SHEET_BYTES = 40 * 1024 * 1024;

    /**
     * @return list<list<string>> baris tidak kosong, baris pertama = kepala kolom
     */
    public static function rows(UploadedFile $file): array
    {
        $path = (string) $file->getRealPath();
        $ext = strtolower($file->getClientOriginalExtension());

        if ($ext === 'xlsx' || self::looksLikeZip($path)) {
            return self::xlsxRows($path);
        }

        return self::csvRows((string) file_get_contents($path));
    }

    /**
     * @return list<list<string>>
     */
    public static function csvRows(string $raw): array
    {
        $raw = preg_replace('/^\xEF\xBB\xBF/', '', $raw) ?? $raw;
        $lines = preg_split("/\r\n|\n|\r/", $raw) ?: [];
        $lines = array_values(array_filter($lines, fn (string $line): bool => trim($line) !== ''));
        if ($lines === []) {
            return [];
        }

        $delimiter = substr_count($lines[0], ';') > substr_count($lines[0], ',') ? ';' : ',';

        return array_map(
            fn (string $line): array => array_map(
                fn ($v): string => (string) $v,
                str_getcsv($line, $delimiter, '"', '')
            ),
            $lines
        );
    }

    /**
     * @return list<list<string>>
     */
    public static function xlsxRows(string $path): array
    {
        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            return [];
        }

        try {
            $sheetFile = self::firstSheetPath($zip);
            $stat = $sheetFile !== null ? $zip->statName($sheetFile) : false;
            if ($stat === false || $stat['size'] > self::MAX_SHEET_BYTES) {
                return [];
            }

            $shared = self::sharedStrings($zip);
            $sheet = self::xml((string) $zip->getFromName($sheetFile));
            if ($sheet === null) {
                return [];
            }

            $rows = [];
            foreach ($sheet->sheetData->row ?? [] as $row) {
                $cells = [];
                $next = 0;
                foreach ($row->c as $c) {
                    $ref = (string) $c['r'];
                    $index = $ref !== '' ? self::columnIndex($ref) : $next;
                    while ($next < $index) {
                        $cells[] = '';
                        $next++;
                    }
                    $cells[] = self::cellValue($c, $shared);
                    $next++;
                }

                while ($cells !== [] && trim(end($cells)) === '') {
                    array_pop($cells);
                }
                if ($cells !== []) {
                    $rows[] = $cells;
                }
            }

            return $rows;
        } finally {
            $zip->close();
        }
    }

    // ---------------------------------------------------------------------

    private static function looksLikeZip(string $path): bool
    {
        $fh = @fopen($path, 'rb');
        if ($fh === false) {
            return false;
        }
        $magic = (string) fread($fh, 4);
        fclose($fh);

        return $magic === "PK\x03\x04";
    }

    private static function firstSheetPath(ZipArchive $zip): ?string
    {
        $workbook = self::xml((string) $zip->getFromName('xl/workbook.xml'));
        $rels = self::xml((string) $zip->getFromName('xl/_rels/workbook.xml.rels'));

        if ($workbook !== null && $rels !== null && isset($workbook->sheets->sheet[0])) {
            $rid = (string) $workbook->sheets->sheet[0]->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'];
            foreach ($rels->Relationship as $rel) {
                if ((string) $rel['Id'] === $rid) {
                    $target = ltrim((string) $rel['Target'], '/');

                    return str_starts_with($target, 'xl/') ? $target : 'xl/'.$target;
                }
            }
        }

        return $zip->locateName('xl/worksheets/sheet1.xml') !== false ? 'xl/worksheets/sheet1.xml' : null;
    }

    /**
     * @return list<string>
     */
    private static function sharedStrings(ZipArchive $zip): array
    {
        $raw = $zip->getFromName('xl/sharedStrings.xml');
        $xml = $raw !== false ? self::xml($raw) : null;
        if ($xml === null) {
            return [];
        }

        $out = [];
        foreach ($xml->si as $si) {
            $out[] = self::richText($si);
        }

        return $out;
    }

    /**
     * @param  list<string>  $shared
     */
    private static function cellValue(SimpleXMLElement $c, array $shared): string
    {
        $type = (string) $c['t'];

        $value = match ($type) {
            's' => $shared[(int) $c->v] ?? '',
            'inlineStr' => self::richText($c->is),
            'b' => ((string) $c->v) === '1' ? 'YA' : 'TIDAK',
            default => (string) $c->v,
        };

        // Angka bulat yang tersimpan sebagai 12.0 atau 1.2E+5 dikembalikan rapi.
        if ($type === '' || $type === 'n') {
            if (is_numeric($value) && (float) $value == (int) round((float) $value) && abs((float) $value) < 1e15) {
                $value = (string) (int) round((float) $value);
            }
        }

        return trim($value);
    }

    private static function richText(?SimpleXMLElement $node): string
    {
        if ($node === null) {
            return '';
        }
        if (isset($node->t)) {
            return (string) $node->t;
        }
        $text = '';
        foreach ($node->r as $run) {
            $text .= (string) $run->t;
        }

        return $text;
    }

    private static function columnIndex(string $ref): int
    {
        $letters = strtoupper((string) preg_replace('/\d+/', '', $ref));
        $n = 0;
        for ($i = 0, $len = strlen($letters); $i < $len; $i++) {
            $n = $n * 26 + (ord($letters[$i]) - 64);
        }

        return max(0, $n - 1);
    }

    private static function xml(string $raw): ?SimpleXMLElement
    {
        if ($raw === '' || str_contains($raw, '<!DOCTYPE')) {
            return null;
        }
        $prev = libxml_use_internal_errors(true);
        $xml = simplexml_load_string($raw, SimpleXMLElement::class, LIBXML_NONET | LIBXML_COMPACT);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        return $xml === false ? null : $xml;
    }
}
