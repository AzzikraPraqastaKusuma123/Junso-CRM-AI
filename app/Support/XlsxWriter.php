<?php

namespace App\Support;

use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use ZipArchive;

/**
 * Penulis file Excel .xlsx satu sheet tanpa library tambahan.
 *
 * Baris ditulis bertahap ke file sementara sehingga ekspor ribuan pesanan
 * tetap hemat memori. Hasilnya file Excel asli: baris judul tebal dan
 * dibekukan, filter otomatis di kepala kolom, angka tetap angka sehingga
 * bisa dijumlahkan, dan teks selalu disimpan sebagai teks (tidak pernah
 * dijalankan sebagai rumus).
 */
class XlsxWriter
{
    private const STYLE_TEXT = 0;

    private const STYLE_HEADER = 1;

    private const STYLE_NUMBER = 2;

    private const STYLE_DECIMAL = 3;

    /** @var resource */
    private $rows;

    private string $rowsPath;

    private int $rowNumber = 0;

    private int $columnCount = 0;

    /** @var array<int, int> */
    private array $widths = [];

    private bool $hasHeader = false;

    public function __construct(private readonly string $sheetName = 'Data')
    {
        $path = tempnam(sys_get_temp_dir(), 'xlsx');
        $handle = $path !== false ? fopen($path, 'w+b') : false;
        if ($path === false || $handle === false) {
            throw new RuntimeException('Tidak bisa menyiapkan file Excel.');
        }
        $this->rowsPath = $path;
        $this->rows = $handle;
    }

    public function __destruct()
    {
        if (is_resource($this->rows)) {
            fclose($this->rows);
        }
        if (is_file($this->rowsPath)) {
            @unlink($this->rowsPath);
        }
    }

    /**
     * @param  list<string>  $columns
     */
    public function header(array $columns): self
    {
        $this->hasHeader = $this->rowNumber === 0;
        $this->write($columns, true);

        return $this;
    }

    /**
     * @param  array<int|string, string|int|float|bool|null>  $cells
     */
    public function row(array $cells): self
    {
        $this->write(array_values($cells), false);

        return $this;
    }

    /** Simpan ke path tujuan. */
    public function save(string $target): void
    {
        fflush($this->rows);

        $zip = new ZipArchive;
        if ($zip->open($target, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Tidak bisa membuat file Excel.');
        }

        $sheetPath = $this->rowsPath.'.sheet';
        $this->buildSheet($sheetPath);

        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            .'<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            .'<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            .'</Types>');
        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            .'</Relationships>');

        $name = $this->safeSheetName($this->sheetName);
        $filter = $this->hasHeader && $this->columnCount > 0 && $this->rowNumber > 1
            ? '<definedNames><definedName name="_xlnm._FilterDatabase" localSheetId="0" hidden="1">'
                .$this->esc("'".str_replace("'", "''", $name)."'").'!$A$1:$'.$this->col($this->columnCount - 1).'$'.$this->rowNumber
                .'</definedName></definedNames>'
            : '';
        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            .'<sheets><sheet name="'.$this->esc($name).'" sheetId="1" r:id="rId1"/></sheets>'.$filter.'</workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            .'<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            .'</Relationships>');
        $zip->addFromString('xl/styles.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<numFmts count="2"><numFmt numFmtId="164" formatCode="#,##0"/><numFmt numFmtId="165" formatCode="#,##0.00"/></numFmts>'
            .'<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font></fonts>'
            .'<fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill>'
            .'<fill><patternFill patternType="solid"><fgColor rgb="FF1E2A5A"/><bgColor indexed="64"/></patternFill></fill></fills>'
            .'<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
            .'<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            .'<cellXfs count="4">'
            .'<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            .'<xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1"/>'
            .'<xf numFmtId="164" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
            .'<xf numFmtId="165" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
            .'</cellXfs></styleSheet>');
        $zip->addFile($sheetPath, 'xl/worksheets/sheet1.xml');
        $zip->close();

        @unlink($sheetPath);
    }

    /** Respons unduhan; file sementara dihapus setelah terkirim. */
    public function download(string $filename): BinaryFileResponse
    {
        $target = tempnam(sys_get_temp_dir(), 'xlsxout');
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

    // ---------------------------------------------------------------------

    /**
     * @param  list<string|int|float|bool|null>  $cells
     */
    private function write(array $cells, bool $isHeader): void
    {
        $this->rowNumber++;
        $r = $this->rowNumber;
        $xml = '';

        foreach ($cells as $c => $value) {
            $this->columnCount = max($this->columnCount, $c + 1);
            $ref = $this->col($c).$r;

            if (is_bool($value)) {
                $value = $value ? 'YA' : 'TIDAK';
            }

            $length = $value === null ? 0 : mb_strlen((string) $value);
            $this->widths[$c] = max($this->widths[$c] ?? 8, min(55, $length + ($isHeader ? 4 : 2)));

            if ($value === null || $value === '') {
                continue;
            }

            if (! $isHeader && (is_int($value) || is_float($value))) {
                $style = is_float($value) && floor($value) !== $value ? self::STYLE_DECIMAL : self::STYLE_NUMBER;
                $xml .= '<c r="'.$ref.'" s="'.$style.'"><v>'.$value.'</v></c>';

                continue;
            }

            $style = $isHeader ? self::STYLE_HEADER : self::STYLE_TEXT;
            $xml .= '<c r="'.$ref.'" t="inlineStr" s="'.$style.'"><is><t xml:space="preserve">'
                .$this->esc((string) $value).'</t></is></c>';
        }

        fwrite($this->rows, '<row r="'.$r.'"'.($isHeader ? ' ht="20" customHeight="1"' : '').'>'.$xml.'</row>');
    }

    private function buildSheet(string $path): void
    {
        $out = fopen($path, 'wb');
        if ($out === false) {
            throw new RuntimeException('Tidak bisa menulis file Excel.');
        }

        $views = $this->hasHeader
            ? '<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
            : '';
        $cols = '';
        foreach ($this->widths as $c => $w) {
            $cols .= '<col min="'.($c + 1).'" max="'.($c + 1).'" width="'.$w.'" customWidth="1"/>';
        }

        fwrite($out, '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .$views
            .($cols !== '' ? '<cols>'.$cols.'</cols>' : '')
            .'<sheetData>');

        rewind($this->rows);
        stream_copy_to_stream($this->rows, $out);

        $filter = $this->hasHeader && $this->columnCount > 0 && $this->rowNumber > 1
            ? '<autoFilter ref="A1:'.$this->col($this->columnCount - 1).$this->rowNumber.'"/>'
            : '';
        fwrite($out, '</sheetData>'.$filter.'</worksheet>');
        fclose($out);
    }

    private function col(int $i): string
    {
        $s = '';
        for ($n = $i + 1; $n > 0; $n = intdiv($n - 1, 26)) {
            $s = chr(65 + ($n - 1) % 26).$s;
        }

        return $s;
    }

    private function safeSheetName(string $name): string
    {
        $name = trim(preg_replace('/[\[\]:*?\/\\\\]/', ' ', $name) ?? '') ?: 'Data';

        return mb_substr($name, 0, 31);
    }

    private function esc(string $s): string
    {
        // Buang karakter kontrol yang tidak sah di XML agar file tidak rusak.
        $s = preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}]/u', '', $s) ?? '';

        return htmlspecialchars($s, ENT_QUOTES | ENT_XML1, 'UTF-8');
    }
}
