<?php

namespace App\Services\Assistant;

use App\Models\AssistantFile;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * File di chat asisten.
 *  - Unggahan pengguna (foto/dokumen) untuk dikirim bersama NOT atau dibaca AI.
 *  - File buatan asisten (Excel/Word/CSV) dari data jawaban; isinya selalu
 *    berasal dari jawaban yang sudah dibatasi peran pengguna.
 */
class FileService
{
    public const UPLOAD_MIMES = 'jpg,jpeg,png,webp,pdf,doc,docx,xls,xlsx,csv,txt';

    public const UPLOAD_MAX_KB = 10240;

    private const FORMATS = [
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'csv' => 'text/csv',
    ];

    public function __construct(private readonly DocumentWriter $writer) {}

    public function storeUpload(User $user, UploadedFile $file): AssistantFile
    {
        $name = preg_replace('/[^\pL\pN._ -]+/u', '-', $file->getClientOriginalName()) ?: 'lampiran';
        $path = Storage::disk('local')->putFile("assistant-files/{$user->id}", $file);

        return AssistantFile::query()->create([
            'user_id' => $user->id,
            'kind' => 'upload',
            'path' => (string) $path,
            'name' => Str::limit(trim($name), 180, ''),
            'mime' => $file->getMimeType() ?: $file->getClientMimeType(),
            'size' => (int) $file->getSize(),
        ]);
    }

    /**
     * File milik pengguna ini saja (tidak bisa memakai file orang lain).
     *
     * @param  list<string>  $ids
     * @return Collection<int, AssistantFile>
     */
    public function owned(User $user, array $ids): Collection
    {
        if ($ids === []) {
            return collect();
        }

        return AssistantFile::query()->where('user_id', $user->id)->whereIn('id', array_slice($ids, 0, 5))->get();
    }

    /**
     * Buat file dari blok jawaban asisten (tabel, diagram, angka).
     *
     * @param  list<array<string, mixed>>  $blocks
     */
    public function fromBlocks(User $user, string $format, string $title, string $summary, array $blocks): AssistantFile
    {
        return $this->make($user, $format, $title, $summary, $this->sections($blocks));
    }

    /**
     * Buat file dari tabel yang disusun model AI.
     *
     * @param  list<string>  $columns
     * @param  list<list<mixed>>  $rows
     */
    public function fromTable(User $user, string $format, string $title, string $summary, array $columns, array $rows): AssistantFile
    {
        $rows = array_map(fn ($r): array => array_map(fn ($v) => $this->cell($v), array_values((array) $r)), array_slice($rows, 0, 2000));

        return $this->make($user, $format, $title, $summary, [[
            'title' => $title,
            'columns' => array_map('strval', array_slice($columns, 0, 30)),
            'rows' => $rows,
        ]]);
    }

    /**
     * @return array{type: string, id: string, name: string, mime: string|null, size: int, url: string, kind: string}
     */
    public function present(AssistantFile $file): array
    {
        return [
            'type' => 'file',
            'id' => $file->id,
            'name' => $file->name,
            'mime' => $file->mime,
            'size' => (int) $file->size,
            'url' => route('assistant.files.show', $file),
            'kind' => $file->kind,
        ];
    }

    /**
     * Salin file ke lampiran NOT (struktur sama dengan DailyTaskController).
     *
     * @return array{attachment_path: string, attachment_name: string, attachment_mime: string|null, attachment_size: int}
     */
    public function copyToTask(AssistantFile $file, int $taskId): array
    {
        $ext = pathinfo($file->path, PATHINFO_EXTENSION) ?: pathinfo($file->name, PATHINFO_EXTENSION);
        $target = "task-attachments/{$taskId}/".Str::random(40).($ext !== '' ? ".{$ext}" : '');
        Storage::disk('local')->copy($file->path, $target);

        return [
            'attachment_path' => $target,
            'attachment_name' => $file->name,
            'attachment_mime' => $file->mime,
            'attachment_size' => (int) $file->size,
        ];
    }

    // ---------------------------------------------------------------------

    /**
     * @param  list<array{title: string, columns: list<string>, rows: list<list<mixed>>}>  $sections
     */
    private function make(User $user, string $format, string $title, string $summary, array $sections): AssistantFile
    {
        $format = strtolower($format);
        if (! isset(self::FORMATS[$format])) {
            throw new InvalidArgumentException("Format '{$format}' tidak didukung (xlsx, docx, csv).");
        }

        $title = trim($title) !== '' ? Str::limit(trim($title), 80, '') : 'Laporan Junso';
        $fileName = Str::slug($title, '-').'-'.now('Asia/Jakarta')->format('Ymd-Hi').'.'.$format;
        $path = "assistant-files/{$user->id}/".Str::uuid().'.'.$format;

        Storage::disk('local')->makeDirectory("assistant-files/{$user->id}");
        $abs = Storage::disk('local')->path($path);

        match ($format) {
            'xlsx' => $this->writer->xlsx($abs, $sections),
            'docx' => $this->writer->docx($abs, $title, $summary !== '' ? [$summary] : [], $sections),
            'csv' => $this->writer->csv($abs, $sections),
        };

        return AssistantFile::query()->create([
            'user_id' => $user->id,
            'kind' => 'generated',
            'path' => $path,
            'name' => $fileName,
            'mime' => self::FORMATS[$format],
            'size' => (int) filesize($abs),
        ]);
    }

    /**
     * @param  list<array<string, mixed>>  $blocks
     * @return list<array{title: string, columns: list<string>, rows: list<list<mixed>>}>
     */
    private function sections(array $blocks): array
    {
        $out = [];
        foreach ($blocks as $b) {
            $unit = (string) ($b['unit'] ?? '');
            $valueCol = $unit === 'rp' ? 'Nilai (Rp)' : ($unit !== '' ? "Nilai ({$unit})" : 'Nilai');

            $section = match ($b['type'] ?? null) {
                'stats' => ['title' => 'Ringkasan', 'columns' => ['Keterangan', 'Nilai'],
                    'rows' => array_map(fn ($i) => [$i['label'] ?? '', $i['value'] ?? ''], $b['items'] ?? [])],
                'bar' => ['title' => (string) ($b['title'] ?? 'Perbandingan'), 'columns' => ['Nama', $valueCol],
                    'rows' => array_map(fn ($i) => [$i['label'] ?? '', $this->cell($i['value'] ?? null)], $b['items'] ?? [])],
                'line' => ['title' => (string) ($b['title'] ?? 'Tren'), 'columns' => ['Periode', $valueCol],
                    'rows' => array_map(fn ($p) => [$p['label'] ?? '', $this->cell($p['value'] ?? null)], $b['points'] ?? [])],
                'table' => ['title' => (string) ($b['title'] ?? 'Tabel'), 'columns' => array_map('strval', $b['columns'] ?? []),
                    'rows' => array_map(fn ($r) => array_map(fn ($v) => $this->cell($v), (array) $r), $b['rows'] ?? [])],
                'list' => ['title' => (string) ($b['title'] ?? 'Catatan'), 'columns' => ['Catatan'],
                    'rows' => array_map(fn ($i) => [$i['text'] ?? ''], $b['items'] ?? [])],
                default => null,
            };

            if ($section !== null) {
                $out[] = $section;
            }
        }

        return $out;
    }

    private function cell(mixed $v): string|int|float|null
    {
        if (is_int($v) || is_float($v) || $v === null) {
            return $v;
        }
        if (is_bool($v)) {
            return $v ? 'Ya' : 'Tidak';
        }
        if (is_array($v)) {
            return json_encode($v, JSON_UNESCAPED_UNICODE) ?: '';
        }

        return mb_substr((string) $v, 0, 1000);
    }
}
