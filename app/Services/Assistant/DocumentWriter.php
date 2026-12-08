<?php

namespace App\Services\Assistant;

use RuntimeException;
use ZipArchive;

/**
 * Penulis file Excel (.xlsx), Word (.docx), dan CSV sederhana tanpa
 * library tambahan (cukup ekstensi zip bawaan PHP).
 *
 * Masukan berupa "bagian": judul + kolom + baris. Excel: satu bagian satu
 * sheet. Word: judul dokumen, ringkasan, lalu tiap bagian sebagai tabel.
 *
 * @phpstan-type Section array{title: string, columns: list<string>, rows: list<list<string|int|float|null>>}
 */
class DocumentWriter
{
    /**
     * @param  list<Section>  $sections
     */
    public function xlsx(string $target, array $sections): void
    {
        $sections = $sections !== [] ? $sections : [['title' => 'Data', 'columns' => [], 'rows' => []]];
        $zip = $this->open($target);

        $names = [];
        $sheetEntries = '';
        $rels = '';
        $overrides = '';

        foreach ($sections as $i => $section) {
            $n = $i + 1;
            $name = $this->sheetName($section['title'], $names);
            $names[] = $name;

            $zip->addFromString("xl/worksheets/sheet{$n}.xml", $this->sheetXml($section));
            $sheetEntries .= '<sheet name="'.$this->esc($name).'" sheetId="'.$n.'" r:id="rId'.$n.'"/>';
            $rels .= '<Relationship Id="rId'.$n.'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet'.$n.'.xml"/>';
            $overrides .= '<Override PartName="/xl/worksheets/sheet'.$n.'.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
        }

        $styleRel = count($sections) + 1;

        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            .'<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            .$overrides.'</Types>');

        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            .'</Relationships>');

        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            .'<sheets>'.$sheetEntries.'</sheets></workbook>');

        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'.$rels
            .'<Relationship Id="rId'.$styleRel.'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            .'</Relationships>');

        // Gaya 0 = biasa, 1 = judul tebal, 2 = kepala kolom tebal + latar abu, 3 = angka ribuan.
        $zip->addFromString('xl/styles.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<numFmts count="1"><numFmt numFmtId="164" formatCode="#,##0"/></numFmts>'
            .'<fonts count="3"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="13"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts>'
            .'<fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill>'
            .'<fill><patternFill patternType="solid"><fgColor rgb="FFE4E8F3"/><bgColor indexed="64"/></patternFill></fill></fills>'
            .'<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
            .'<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            .'<cellXfs count="4"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            .'<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
            .'<xf numFmtId="0" fontId="2" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1"/>'
            .'<xf numFmtId="164" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/></cellXfs>'
            .'</styleSheet>');

        $zip->close();
    }

    /**
     * @param  list<Section>  $sections
     * @param  list<string>  $paragraphs
     */
    public function docx(string $target, string $title, array $paragraphs, array $sections): void
    {
        $body = $this->para($title, 32, true)
            .$this->para('Dibuat '.now('Asia/Jakarta')->locale('id')->translatedFormat('j F Y, H:i').' WIB oleh Asisten Junso CRM', 18, false, '6B7280');

        foreach ($paragraphs as $p) {
            foreach (preg_split('/\n+/', $p) ?: [] as $line) {
                if (trim($line) !== '') {
                    $body .= $this->para($line, 22);
                }
            }
        }

        foreach ($sections as $s) {
            $body .= $this->para($s['title'], 26, true);
            if ($s['columns'] !== [] || $s['rows'] !== []) {
                $body .= $this->table($s['columns'], $s['rows']);
            }
        }

        $zip = $this->open($target);
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'
            .'</Types>');
        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>'
            .'</Relationships>');
        $zip->addFromString('word/document.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>'
            .$body
            .'<w:sectPr><w:pgSz w:w="11906" w:h="16838"/><w:pgMar w:top="1134" w:right="1134" w:bottom="1134" w:left="1134" w:header="708" w:footer="708" w:gutter="0"/></w:sectPr>'
            .'</w:body></w:document>');
        $zip->close();
    }

    /**
     * @param  list<Section>  $sections
     */
    public function csv(string $target, array $sections): void
    {
        $fh = fopen($target, 'w');
        if ($fh === false) {
            throw new RuntimeException('Tidak bisa menulis file CSV.');
        }
        fwrite($fh, "\xEF\xBB\xBF"); // BOM agar Excel membaca UTF-8

        foreach ($sections as $i => $s) {
            if ($i > 0) {
                fputcsv($fh, [], ';', '"', '');
            }
            if (count($sections) > 1) {
                fputcsv($fh, [$s['title']], ';', '"', '');
            }
            if ($s['columns'] !== []) {
                fputcsv($fh, $s['columns'], ';', '"', '');
            }
            foreach ($s['rows'] as $row) {
                fputcsv($fh, array_map(fn ($v) => $this->csvSafe($v), $row), ';', '"', '');
            }
        }
        fclose($fh);
    }

    // ---------------------------------------------------------------------

    private function open(string $target): ZipArchive
    {
        $zip = new ZipArchive;
        if ($zip->open($target, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Tidak bisa membuat file.');
        }

        return $zip;
    }

    /**
     * @param  Section  $section
     */
    private function sheetXml(array $section): string
    {
        $rowsXml = '';
        $r = 1;
        $widths = [];

        $line = function (array $cells, int $style) use (&$rowsXml, &$r, &$widths): void {
            $xml = '';
            foreach (array_values($cells) as $c => $v) {
                $ref = $this->col($c).$r;
                $widths[$c] = max($widths[$c] ?? 8, min(60, mb_strlen((string) $v) + 2));
                if ((is_int($v) || is_float($v)) && $style === 0) {
                    $xml .= '<c r="'.$ref.'" s="3"><v>'.$v.'</v></c>';
                } elseif ($v !== null && $v !== '') {
                    $xml .= '<c r="'.$ref.'" t="inlineStr" s="'.$style.'"><is><t xml:space="preserve">'.$this->esc((string) $v).'</t></is></c>';
                }
            }
            $rowsXml .= '<row r="'.$r.'">'.$xml.'</row>';
            $r++;
        };

        $line([$section['title']], 1);
        $r++; // baris kosong
        if ($section['columns'] !== []) {
            $line($section['columns'], 2);
        }
        foreach ($section['rows'] as $row) {
            $line($row, 0);
        }

        $cols = '';
        foreach ($widths as $c => $w) {
            $cols .= '<col min="'.($c + 1).'" max="'.($c + 1).'" width="'.$w.'" customWidth="1"/>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .($cols !== '' ? '<cols>'.$cols.'</cols>' : '')
            .'<sheetData>'.$rowsXml.'</sheetData></worksheet>';
    }

    private function col(int $i): string
    {
        $s = '';
        for ($n = $i + 1; $n > 0; $n = intdiv($n - 1, 26)) {
            $s = chr(65 + ($n - 1) % 26).$s;
        }

        return $s;
    }

    /**
     * @param  list<string>  $used
     */
    private function sheetName(string $title, array $used): string
    {
        $name = trim(preg_replace('/[\[\]:*?\/\\\\]/', ' ', $title) ?? '') ?: 'Data';
        $name = mb_substr($name, 0, 28);
        $base = $name;
        for ($i = 2; in_array(mb_strtolower($name), array_map('mb_strtolower', $used), true); $i++) {
            $name = mb_substr($base, 0, 26).' '.$i;
        }

        return $name;
    }

    private function para(string $text, int $halfPoints, bool $bold = false, ?string $color = null): string
    {
        // **tebal** dari teks asisten dijadikan run tebal.
        $runs = '';
        foreach (preg_split('/(\*\*[^*]+\*\*)/', $text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [] as $part) {
            $isBold = $bold || (str_starts_with($part, '**') && str_ends_with($part, '**'));
            $t = $isBold && ! $bold ? substr($part, 2, -2) : $part;
            $runs .= '<w:r><w:rPr>'.($isBold ? '<w:b/>' : '').($color ? '<w:color w:val="'.$color.'"/>' : '')
                .'<w:sz w:val="'.$halfPoints.'"/></w:rPr><w:t xml:space="preserve">'.$this->esc($t).'</w:t></w:r>';
        }

        return '<w:p><w:pPr><w:spacing w:after="120"/></w:pPr>'.$runs.'</w:p>';
    }

    /**
     * @param  list<string>  $columns
     * @param  list<list<string|int|float|null>>  $rows
     */
    private function table(array $columns, array $rows): string
    {
        $cell = function ($v, bool $head): string {
            $text = is_int($v) ? number_format($v, 0, ',', '.') : (is_float($v) ? number_format($v, 2, ',', '.') : (string) $v);

            return '<w:tc><w:tcPr>'.($head ? '<w:shd w:val="clear" w:color="auto" w:fill="E4E8F3"/>' : '').'</w:tcPr>'
                .'<w:p><w:r><w:rPr>'.($head ? '<w:b/>' : '').'<w:sz w:val="20"/></w:rPr><w:t xml:space="preserve">'.$this->esc($text).'</w:t></w:r></w:p></w:tc>';
        };

        $xml = '<w:tbl><w:tblPr><w:tblW w:w="5000" w:type="pct"/><w:tblBorders>'
            .'<w:top w:val="single" w:sz="4" w:color="D0D5DD"/><w:left w:val="single" w:sz="4" w:color="D0D5DD"/>'
            .'<w:bottom w:val="single" w:sz="4" w:color="D0D5DD"/><w:right w:val="single" w:sz="4" w:color="D0D5DD"/>'
            .'<w:insideH w:val="single" w:sz="4" w:color="D0D5DD"/><w:insideV w:val="single" w:sz="4" w:color="D0D5DD"/>'
            .'</w:tblBorders><w:tblCellMar><w:left w:w="80" w:type="dxa"/><w:right w:w="80" w:type="dxa"/></w:tblCellMar></w:tblPr>';

        if ($columns !== []) {
            $xml .= '<w:tr>'.implode('', array_map(fn ($c) => $cell($c, true), $columns)).'</w:tr>';
        }
        foreach ($rows as $row) {
            $xml .= '<w:tr>'.implode('', array_map(fn ($c) => $cell($c, false), $row)).'</w:tr>';
        }

        return $xml.'</w:tbl><w:p/>';
    }

    private function esc(string $s): string
    {
        // Buang karakter kontrol yang membuat XML tidak valid.
        $s = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $s);

        return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    private function csvSafe(mixed $v): string
    {
        $s = (string) $v;

        // Cegah formula injection saat dibuka di Excel.
        return preg_match('/^[=+\-@\t\r]/', $s) && ! is_numeric($s) ? "'".$s : $s;
    }
}
