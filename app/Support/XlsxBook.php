<?php

namespace App\Support;

use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use ZipArchive;

/**
 * File Excel .xlsx dengan beberapa tab, tanpa library tambahan. Untuk tabel kecil seperti jadwal konten.
 * Baris yang isinya sama dengan kepala kolom ditulis tebal berlatar biru tua, baris satu sel ditulis
 * sebagai judul bagian, angka tetap angka, dan teks selalu teks (tidak pernah dijalankan sebagai rumus).
 */
class XlsxBook
{
    private const STYLE_TEXT = 0;

    private const STYLE_HEADER = 1;

    private const STYLE_NUMBER = 2;

    private const STYLE_SECTION = 3;

    /** @var list<array{name: string, rows: list<list<string|int|float|null>>, header: list<string>}> */
    private array $sheets = [];

    /**
     * @param  list<list<string|int|float|null>>  $rows
     * @param  list<string>  $header  baris yang sama persis dengan ini ditulis sebagai kepala kolom
     */
    public function sheet(string $name, array $rows, array $header = []): self
    {
        $this->sheets[] = ['name' => $this->safeName($name), 'rows' => $rows, 'header' => $header];

        return $this;
    }

    public function save(string $target): void
    {
        if ($this->sheets === []) {
            throw new RuntimeException('File Excel belum punya tab.');
        }
        $zip = new ZipArchive;
        if ($zip->open($target, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Tidak bisa membuat file Excel.');
        }

        $overrides = '';
        $sheetsXml = '';
        $rels = '';
        foreach ($this->sheets as $i => $sheet) {
            $n = $i + 1;
            $overrides .= '<Override PartName="/xl/worksheets/sheet'.$n.'.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
            $sheetsXml .= '<sheet name="'.$this->esc($sheet['name']).'" sheetId="'.$n.'" r:id="rId'.$n.'"/>';
            $rels .= '<Relationship Id="rId'.$n.'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet'.$n.'.xml"/>';
            $zip->addFromString('xl/worksheets/sheet'.$n.'.xml', $this->sheetXml($sheet['rows'], $sheet['header']));
        }
        $stylesId = count($this->sheets) + 1;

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
            .'<sheets>'.$sheetsXml.'</sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'.$rels
            .'<Relationship Id="rId'.$stylesId.'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            .'</Relationships>');
        $zip->addFromString('xl/styles.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<numFmts count="1"><numFmt numFmtId="164" formatCode="#,##0"/></numFmts>'
            .'<fonts count="3"><font><sz val="11"/><name val="Calibri"/></font>'
            .'<font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font>'
            .'<font><b/><sz val="13"/><color rgb="FF1E2A5A"/><name val="Calibri"/></font></fonts>'
            .'<fills count="4"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill>'
            .'<fill><patternFill patternType="solid"><fgColor rgb="FF1E2A5A"/><bgColor indexed="64"/></patternFill></fill>'
            .'<fill><patternFill patternType="solid"><fgColor rgb="FFE8ECF7"/><bgColor indexed="64"/></patternFill></fill></fills>'
            .'<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
            .'<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            .'<cellXfs count="4">'
            .'<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0" applyAlignment="1"><alignment vertical="top" wrapText="1"/></xf>'
            .'<xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1"/>'
            .'<xf numFmtId="164" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1" applyAlignment="1"><alignment vertical="top"/></xf>'
            .'<xf numFmtId="0" fontId="2" fillId="3" borderId="0" xfId="0" applyFont="1" applyFill="1"/>'
            .'</cellXfs></styleSheet>');
        $zip->close();
    }

    public function download(string $filename): BinaryFileResponse
    {
        $target = tempnam(sys_get_temp_dir(), 'xlsxbook');
        if ($target === false) {
            throw new RuntimeException('Tidak bisa menyiapkan file Excel.');
        }
        $this->save($target);

        return response()
            ->download($target, $filename, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'X-Content-Type-Options' => 'nosniff',
            ])
            ->deleteFileAfterSend();
    }

    /**
     * @param  list<list<string|int|float|null>>  $rows
     * @param  list<string>  $header
     */
    private function sheetXml(array $rows, array $header): string
    {
        $widths = [];
        $data = '';
        $columns = max(1, count($header));
        foreach ($rows as $r => $cells) {
            $n = $r + 1;
            $isHeader = $header !== [] && $cells === $header;
            $isSection = ! $isHeader && count($cells) === 1 && ($rows[$r + 1] ?? null) === $header;
            $xml = '';
            foreach (array_values($cells) as $c => $value) {
                if ($value === null || $value === '') {
                    continue;
                }
                $ref = $this->col($c).$n;
                if (! $isSection) {
                    $widths[$c] = max($widths[$c] ?? 8, min(60, mb_strlen((string) $value) + ($isHeader ? 4 : 2)));
                }
                if (! $isHeader && (is_int($value) || is_float($value))) {
                    $xml .= '<c r="'.$ref.'" s="'.self::STYLE_NUMBER.'"><v>'.$value.'</v></c>';

                    continue;
                }
                $style = $isHeader ? self::STYLE_HEADER : ($isSection ? self::STYLE_SECTION : self::STYLE_TEXT);
                $xml .= '<c r="'.$ref.'" t="inlineStr" s="'.$style.'"><is><t xml:space="preserve">'.$this->esc((string) $value).'</t></is></c>';
            }
            $height = $isSection ? ' ht="22" customHeight="1"' : ($isHeader ? ' ht="20" customHeight="1"' : '');
            $data .= '<row r="'.$n.'"'.$height.'>'.$xml.'</row>';
        }

        $cols = '';
        for ($c = 0; $c < max($columns, count($widths)); $c++) {
            $cols .= '<col min="'.($c + 1).'" max="'.($c + 1).'" width="'.($widths[$c] ?? 12).'" customWidth="1"/>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<cols>'.$cols.'</cols><sheetData>'.$data.'</sheetData></worksheet>';
    }

    private function col(int $i): string
    {
        $s = '';
        for ($n = $i + 1; $n > 0; $n = intdiv($n - 1, 26)) {
            $s = chr(65 + ($n - 1) % 26).$s;
        }

        return $s;
    }

    private function safeName(string $name): string
    {
        $name = trim(preg_replace('/[\[\]:*?\/\\\\]/', ' ', $name) ?? '') ?: 'Data';

        return mb_substr($name, 0, 31);
    }

    private function esc(string $s): string
    {
        $s = preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}]/u', '', $s) ?? '';

        return htmlspecialchars($s, ENT_QUOTES | ENT_XML1, 'UTF-8');
    }
}
