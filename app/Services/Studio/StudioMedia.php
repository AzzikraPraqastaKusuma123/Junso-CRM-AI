<?php

namespace App\Services\Studio;

use App\Models\StudioProject;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Media proyek Studio yang disimpan di server, supaya terlihat dari browser dan laptop mana pun,
 * termasuk panel browser Claude. File asli tetap juga disimpan di browser untuk pratinjau cepat.
 */
class StudioMedia
{
    public const MAX_FILE_MB = 200;

    public const MAX_PROJECT_MB = 1024;

    public const ID_PATTERN = '/^[a-z0-9]{4,40}$/';

    /** Jenis file yang diterima, menurut isi file, bukan nama file. */
    private const MIMES = [
        'video/mp4' => 'video', 'video/quicktime' => 'video', 'video/webm' => 'video', 'video/x-m4v' => 'video',
        'image/jpeg' => 'image', 'image/png' => 'image', 'image/webp' => 'image', 'image/gif' => 'image',
        'audio/mpeg' => 'audio', 'audio/mp4' => 'audio', 'audio/x-m4a' => 'audio', 'audio/wav' => 'audio',
        'audio/x-wav' => 'audio', 'audio/ogg' => 'audio', 'audio/webm' => 'audio', 'audio/aac' => 'audio',
    ];

    public function dir(StudioProject $project): string
    {
        return 'studio-media/'.$project->id;
    }

    public function path(StudioProject $project, string $assetId): ?string
    {
        if (! preg_match(self::ID_PATTERN, $assetId)) {
            return null;
        }
        $path = $this->dir($project).'/'.$assetId;

        return Storage::disk('local')->exists($path) ? $path : null;
    }

    public function src(StudioProject $project, string $assetId): string
    {
        return '/studio/media/'.$project->id.'/'.$assetId;
    }

    /** Jenis file di server menurut isinya. */
    public function mime(string $path): string
    {
        return (string) (Storage::disk('local')->mimeType($path) ?: 'application/octet-stream');
    }

    public function usage(StudioProject $project): int
    {
        $disk = Storage::disk('local');

        return (int) array_sum(array_map(fn (string $f): int => (int) $disk->size($f), $disk->files($this->dir($project))));
    }

    /**
     * Simpan satu potongan file. Potongan yang dikirim ulang karena internet putus tidak merusak file.
     * Saat potongan terakhir masuk, isi file diperiksa dan file dipindah ke folder media proyek.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function storeChunk(User $user, StudioProject $project, array $data, UploadedFile $chunk): array
    {
        $assetId = (string) $data['asset_id'];
        $size = (int) $data['size'];
        if ($size > self::MAX_FILE_MB * 1024 * 1024) {
            throw new HttpException(422, 'File lebih dari '.self::MAX_FILE_MB.' MB. File ini tetap bisa dipakai di laptop ini, tapi tidak disimpan di server.');
        }

        $key = "studio_media:{$project->id}:{$assetId}";
        $doneKey = "studio_media_done:{$project->id}:{$assetId}";
        $part = "upload-tmp/{$user->id}/media-{$project->id}-{$assetId}.part";
        $index = (int) $data['index'];
        $last = (int) $data['total'] - 1;
        $disk = Storage::disk('local');

        $finished = Cache::get($doneKey);
        if (is_array($finished) && $index === $last) {
            return $finished;
        }
        if ($index === 0 && $this->usage($project) + $size > self::MAX_PROJECT_MB * 1024 * 1024) {
            throw new HttpException(422, 'Ruang media proyek ini sudah penuh, batasnya '.self::MAX_PROJECT_MB.' MB. Hapus media yang tidak dipakai atau buat proyek baru.');
        }

        $bytes = (string) file_get_contents($chunk->getRealPath());
        $expected = (int) Cache::get($key, 0);

        if ($index === $expected - 1 && $index < $last && $disk->exists($part)) {
            $handle = fopen($disk->path($part), 'r+b');
            if ($handle === false) {
                throw new HttpException(409, 'File sementara tidak ditemukan. Unggah ulang.');
            }
            ftruncate($handle, $index * strlen($bytes));
            fseek($handle, 0, SEEK_END);
            fwrite($handle, $bytes);
            fclose($handle);

            return ['ok' => true, 'done' => false];
        }
        if ($index !== $expected) {
            throw new HttpException(409, 'Urutan unggahan terputus. Unggah ulang.');
        }

        if ($index === 0) {
            $disk->put($part, $bytes);
        } else {
            file_put_contents($disk->path($part), $bytes, FILE_APPEND);
        }
        clearstatcache();
        $written = (int) filesize($disk->path($part));
        if ($written > $size) {
            $disk->delete($part);
            Cache::forget($key);
            throw new HttpException(422, 'Ukuran file tidak cocok. Unggah ulang.');
        }
        if ($index < $last) {
            Cache::put($key, $expected + 1, now()->addHours(3));

            return ['ok' => true, 'done' => false];
        }

        Cache::forget($key);
        $mime = $this->mime($part);
        $kind = self::MIMES[$mime] ?? null;
        // Audio m4a dan webm sering terbaca sebagai video karena wadah filenya sama.
        if ($kind === 'video' && ($data['kind'] ?? null) === 'audio' && in_array($mime, ['video/mp4', 'video/webm'], true)) {
            $kind = 'audio';
        }
        if ($written !== $size || $kind === null) {
            $disk->delete($part);
            throw new HttpException(422, 'File ini bukan video, foto, atau audio yang dikenali.');
        }
        $final = $this->dir($project).'/'.$assetId;
        $disk->delete($final);
        $disk->move($part, $final);

        $asset = [
            'id' => $assetId,
            'name' => mb_substr(trim((string) ($data['name'] ?? '')) ?: 'media', 0, 150),
            'kind' => $kind,
            'duration' => $kind === 'image' ? 3 : round(max(0, (float) ($data['duration'] ?? 0)), 3),
            'size' => $size,
            'src' => $this->src($project, $assetId),
        ];
        foreach (['width', 'height'] as $dim) {
            if (! empty($data[$dim])) {
                $asset[$dim] = (int) $data[$dim];
            }
        }
        if (! empty($data['attach'])) {
            $this->attach($user, $project, $asset, 'Mengunggah media '.$asset['name'].' lewat tautan unggah');
        }

        $result = ['ok' => true, 'done' => true, 'asset' => $asset];
        Cache::put($doneKey, $result, now()->addMinutes(30));

        return $result;
    }

    /**
     * Tambah aset ke Media proyek di server. Editor yang sedang terbuka memuatnya otomatis.
     *
     * @param  array<string, mixed>  $asset
     */
    public function attach(User $actor, StudioProject $project, array $asset, string $summary): void
    {
        $this->mutate($actor, $project, 'media_ditambah', $summary, function (array $data) use ($asset): array {
            $data['assets'] = array_values(array_filter($data['assets'], fn (array $a): bool => ($a['id'] ?? null) !== $asset['id']));
            $data['assets'][] = $asset;

            return $data;
        });
    }

    /**
     * Pasang media ke timeline. Video dan foto masuk lapisan Video, audio masuk lapisan Musik.
     * Bila waktunya bertabrakan dengan klip lain, dibuat lapisan baru supaya tidak ada yang tertimpa.
     *
     * @return array<string, mixed>
     */
    public function place(User $actor, StudioProject $project, string $assetId, float $start, ?float $length): array
    {
        $placed = [];
        $this->mutate($actor, $project, 'claude_ai', 'Memasang media ke timeline lewat Claude AI', function (array $data) use ($assetId, $start, $length, &$placed): array {
            $asset = collect($data['assets'])->first(fn (array $a): bool => ($a['id'] ?? null) === $assetId);
            if ($asset === null) {
                throw new HttpException(404, 'Media '.$assetId.' tidak ada di proyek ini. Lihat daftar media dengan lihat_proyek.');
            }
            $kind = (string) $asset['kind'];
            $known = (float) ($asset['duration'] ?? 0);
            $duration = $length ?? ($kind === 'image' ? 3.0 : $known);
            if ($kind !== 'image' && $known > 0) {
                $duration = min($duration, $known);
            }
            if ($duration <= 0) {
                throw new HttpException(422, 'Durasi media ini belum diketahui. Isi durasi_detik, atau buka proyek di browser sekali supaya durasinya terbaca.');
            }

            $trackKind = $kind === 'audio' ? 'audio' : 'visual';
            $baseName = $kind === 'audio' ? 'Musik' : 'Video';
            $end = $start + $duration;
            $free = fn (string $trackId): bool => ! collect($data['clips'])->contains(fn (array $c): bool => ($c['trackId'] ?? null) === $trackId
                && (float) $c['start'] < $end - 0.01 && (float) $c['start'] + (float) $c['duration'] > $start + 0.01);

            $candidates = array_values(array_filter($data['tracks'], fn (array $t): bool => $t['kind'] === $trackKind && str_starts_with((string) $t['name'], $baseName)));
            $track = collect($candidates)->first(fn (array $t): bool => $free($t['id']));
            if ($track === null) {
                $track = ['id' => Str::lower(Str::random(10)), 'kind' => $trackKind, 'name' => $baseName.($candidates === [] ? '' : ' '.(count($candidates) + 1)), 'muted' => false, 'hidden' => false];
                // Lapisan visual baru ditaruh tepat di atas lapisan Video yang ada, jadi tetap di bawah teks dan subtitle.
                $ids = array_column($data['tracks'], 'id');
                $at = match (true) {
                    $candidates !== [] => array_search($candidates[0]['id'], $ids, true),
                    $trackKind === 'audio' => count($data['tracks']),
                    default => array_search('Latar', array_column($data['tracks'], 'name'), true),
                };
                array_splice($data['tracks'], $at === false ? $this->firstAudioIndex($data['tracks']) : (int) $at, 0, [$track]);
            }

            $clip = [
                'id' => Str::lower(Str::random(10)),
                'trackId' => $track['id'],
                'kind' => $kind,
                'assetId' => $assetId,
                'start' => round($start, 2),
                'duration' => round($duration, 2),
                'offset' => 0,
                'x' => 0.5, 'y' => 0.5, 'scale' => 1, 'rotation' => 0, 'opacity' => 1,
                'fit' => $kind === 'image' ? 'contain' : 'cover',
                'volume' => 1,
                'animIn' => 'none',
                'animOut' => 'none',
            ];
            $data['clips'][] = $clip;
            $placed = ['klip_id' => $clip['id'], 'lapisan' => $track['name'], 'mulai_detik' => $clip['start'], 'durasi_detik' => $clip['duration']];

            return $data;
        });

        return $placed;
    }

    /** Hapus semua media proyek dan cadangannya, misalnya saat proyek dihapus. */
    public function purge(StudioProject $project): void
    {
        Storage::disk('local')->deleteDirectory($this->dir($project));
        Storage::disk('local')->delete($this->backupPath($project));
    }

    /**
     * Simpan susunan timeline sebelum ditimpa, supaya bisa dipulihkan walau tab sudah ditutup.
     *
     * @param  array<string, mixed>  $data
     */
    public function saveBackup(StudioProject $project, array $data): string
    {
        $at = now('Asia/Jakarta')->format('d M Y H.i');
        Storage::disk('local')->put($this->backupPath($project), (string) json_encode(['at' => $at, 'data' => $data]));

        return $at;
    }

    /** @return array{at: string, data: array<string, mixed>}|null */
    public function backup(StudioProject $project): ?array
    {
        $raw = Storage::disk('local')->get($this->backupPath($project));
        $json = is_string($raw) ? json_decode($raw, true) : null;

        return is_array($json) && is_array($json['data'] ?? null) ? ['at' => (string) ($json['at'] ?? ''), 'data' => $json['data']] : null;
    }

    public function backupAt(StudioProject $project): ?string
    {
        return $this->backup($project)['at'] ?? null;
    }

    private function backupPath(StudioProject $project): string
    {
        return 'studio-backup/'.$project->id.'.json';
    }

    /** @param  list<array<string, mixed>>  $tracks */
    private function firstAudioIndex(array $tracks): int
    {
        $i = array_search('audio', array_column($tracks, 'kind'), true);

        return $i === false ? count($tracks) : (int) $i;
    }

    /**
     * Ubah susunan proyek di server dengan aman: baris dikunci, revisi naik, riwayat dicatat.
     * Editor yang terbuka melihat revisi baru dan memuat perubahannya.
     */
    private function mutate(User $actor, StudioProject $project, string $action, string $summary, callable $fn): void
    {
        DB::transaction(function () use ($actor, $project, $action, $summary, $fn): void {
            $row = StudioProject::query()->whereKey($project->getKey())->lockForUpdate()->firstOrFail();
            $data = is_array($row->data) ? $row->data : [];
            $data += ['version' => 1, 'tracks' => [], 'clips' => [], 'assets' => []];
            if ($data['tracks'] === []) {
                $data['tracks'] = [
                    ['id' => Str::lower(Str::random(10)), 'kind' => 'visual', 'name' => 'Teks', 'muted' => false, 'hidden' => false],
                    ['id' => Str::lower(Str::random(10)), 'kind' => 'visual', 'name' => 'Video', 'muted' => false, 'hidden' => false],
                    ['id' => Str::lower(Str::random(10)), 'kind' => 'audio', 'name' => 'Musik', 'muted' => false, 'hidden' => false],
                ];
            }
            $data = $fn($data);
            $duration = (float) collect($data['clips'])->max(fn (array $c): float => (float) $c['start'] + (float) $c['duration']);
            $nextRev = (int) $row->revision + 1;

            $row->forceFill([
                'data' => $data,
                'duration' => round($duration, 2),
                'meta' => $row->buildAuditMetaForEvent($actor, $action, $summary, $nextRev),
                'revision' => $nextRev,
            ])->save();
            $project->setRawAttributes($row->getAttributes(), true);
        });
    }
}
