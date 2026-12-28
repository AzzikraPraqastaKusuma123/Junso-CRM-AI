<?php

namespace App\Models;

use App\Enums\UserRole;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Proyek video Studio Editor AI. File mentahnya disimpan di browser, server hanya menyimpan susunannya. */
class StudioProject extends Model
{
    use HasUlids;

    public const ASPECTS = ['9:16' => [1080, 1920], '1:1' => [1080, 1080], '16:9' => [1920, 1080]];

    protected $fillable = ['user_id', 'title', 'aspect', 'data', 'duration', 'meta', 'crm_job_id', 'crm_konten'];

    protected function casts(): array
    {
        return [
            'data' => 'array',
            'meta' => 'array',
            'duration' => 'float',
            'revision' => 'integer',
            'crm_job_id' => 'integer',
            'crm_konten' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isOwnedBy(User $user): bool
    {
        return (int) $this->user_id === (int) $user->id;
    }

    /** Pemilik proyek, Owner, atau Administrator Junso yang boleh melihat semua proyek. */
    public function canBeOpenedBy(User $user): bool
    {
        return $this->isOwnedBy($user)
            || in_array($user->userRole(), [UserRole::Owner, UserRole::Administrator], true);
    }

    public static function roleLabel(UserRole|string|null $role): string
    {
        $val = $role instanceof UserRole ? $role->value : (string) $role;

        return match ($val) {
            'owner' => 'Owner',
            'administrator' => 'Administrator',
            default => 'Karyawan',
        };
    }

    /**
     * Siapkan blok meta.audit saat proyek pertama kali dibuat.
     *
     * @param  array<string, mixed>|null  $baseMeta
     * @return array<string, mixed>
     */
    public static function withInitialAudit(User $actor, string $action, string $summary, ?array $baseMeta = null): array
    {
        $meta = is_array($baseMeta) ? $baseMeta : [];
        $now = now('Asia/Jakarta')->format('d M Y H.i');
        $role = self::roleLabel($actor->userRole());

        $meta['audit'] = [
            'created_by_id' => $actor->id,
            'created_by_name' => $actor->name,
            'created_by_role' => $role,
            'created_at' => $now,
            'updated_by_id' => $actor->id,
            'updated_by_name' => $actor->name,
            'updated_by_role' => $role,
            'updated_at' => $now,
            'history' => [[
                'actor_id' => $actor->id,
                'actor_name' => $actor->name,
                'actor_role' => $role,
                'action' => $action,
                'summary' => $summary,
                'revision' => 0,
                'at' => $now,
                'ts' => now()->timestamp,
            ]],
        ];

        return $meta;
    }

    /**
     * Tambahkan entri riwayat baru ke meta.audit tanpa menimpa meta skrip/Claude.
     * Autosave berturut-turut dalam 3 menit oleh user yang sama digabung agar rapi.
     *
     * @return array<string, mixed>
     */
    public function buildAuditMetaForEvent(User $actor, string $action, string $summary, ?int $revision = null): array
    {
        $meta = is_array($this->meta) ? $this->meta : [];
        $audit = is_array($meta['audit'] ?? null) ? $meta['audit'] : [];
        $history = is_array($audit['history'] ?? null) ? array_values($audit['history']) : [];
        $now = now('Asia/Jakarta')->format('d M Y H.i');
        $nowTs = now()->timestamp;
        $role = self::roleLabel($actor->userRole());

        if (empty($audit['created_by_name'])) {
            $owner = $this->relationLoaded('user') ? $this->user : $this->user()->first(['id', 'name', 'role']);
            $audit['created_by_id'] = $owner?->id ?? $this->user_id;
            $audit['created_by_name'] = $owner?->name ?? $actor->name;
            $audit['created_by_role'] = self::roleLabel($owner?->role);
            $audit['created_at'] = $this->created_at?->timezone('Asia/Jakarta')->format('d M Y H.i') ?? $now;
        }

        $entry = [
            'actor_id' => $actor->id,
            'actor_name' => $actor->name,
            'actor_role' => $role,
            'action' => $action,
            'summary' => $summary,
            'revision' => $revision ?? (int) $this->revision,
            'at' => $now,
            'ts' => $nowTs,
        ];

        $latest = $history[0] ?? null;
        if (
            $action === 'diubah'
            && is_array($latest)
            && ($latest['action'] ?? null) === 'diubah'
            && (int) ($latest['actor_id'] ?? 0) === (int) $actor->id
            && ($nowTs - (int) ($latest['ts'] ?? 0)) < 180
        ) {
            $history[0] = $entry;
        } else {
            array_unshift($history, $entry);
        }

        $audit['updated_by_id'] = $actor->id;
        $audit['updated_by_name'] = $actor->name;
        $audit['updated_by_role'] = $role;
        $audit['updated_at'] = $now;
        $audit['history'] = array_slice($history, 0, 50);

        $meta['audit'] = $audit;

        return $meta;
    }

    /**
     * Ringkasan pembuat dan riwayat proyek siap kirim ke tampilan frontend.
     *
     * @return array{created_by_name: ?string, created_by_role: string, created_at: ?string, updated_by_name: ?string, updated_by_role: string, updated_at: ?string, history: list<array<string, mixed>>}
     */
    public function auditSummary(): array
    {
        $audit = is_array($this->meta['audit'] ?? null) ? $this->meta['audit'] : [];
        $owner = $this->relationLoaded('user') ? $this->user : null;
        $createdByName = is_string($audit['created_by_name'] ?? null) && $audit['created_by_name'] !== ''
            ? $audit['created_by_name']
            : $owner?->name;
        $createdByRole = is_string($audit['created_by_role'] ?? null) && $audit['created_by_role'] !== ''
            ? $audit['created_by_role']
            : self::roleLabel($owner?->role);
        $createdAt = is_string($audit['created_at'] ?? null) && $audit['created_at'] !== ''
            ? $audit['created_at']
            : $this->created_at?->timezone('Asia/Jakarta')->format('d M Y H.i');
        $updatedByName = is_string($audit['updated_by_name'] ?? null) && $audit['updated_by_name'] !== ''
            ? $audit['updated_by_name']
            : $createdByName;
        $updatedByRole = is_string($audit['updated_by_role'] ?? null) && $audit['updated_by_role'] !== ''
            ? $audit['updated_by_role']
            : $createdByRole;
        $updatedAt = $this->updated_at?->timezone('Asia/Jakarta')->format('d M Y H.i')
            ?? (is_string($audit['updated_at'] ?? null) ? $audit['updated_at'] : $createdAt);

        $rawHistory = is_array($audit['history'] ?? null) ? array_values($audit['history']) : [];
        $history = array_map(static fn (array $item): array => [
            'actor_name' => (string) ($item['actor_name'] ?? $createdByName ?? 'Tim'),
            'actor_role' => (string) ($item['actor_role'] ?? $createdByRole),
            'action' => (string) ($item['action'] ?? 'diubah'),
            'summary' => (string) ($item['summary'] ?? 'Memperbarui proyek'),
            'revision' => isset($item['revision']) ? (int) $item['revision'] : null,
            'at' => (string) ($item['at'] ?? $updatedAt ?? ''),
        ], array_values(array_filter($rawHistory, 'is_array')));

        if ($history === [] && $createdByName !== null) {
            $history[] = [
                'actor_name' => $createdByName,
                'actor_role' => $createdByRole,
                'action' => 'dibuat',
                'summary' => 'Membuat proyek video',
                'revision' => 0,
                'at' => (string) ($createdAt ?? ''),
            ];
        }

        return [
            'created_by_name' => $createdByName,
            'created_by_role' => $createdByRole,
            'created_at' => $createdAt,
            'updated_by_name' => $updatedByName,
            'updated_by_role' => $updatedByRole,
            'updated_at' => $updatedAt,
            'history' => $history,
        ];
    }
}
