<?php

namespace App\Models;

use App\Enums\Permission;
use App\Enums\UserRole;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ActivityEvent extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['actor_id', 'module', 'action', 'message', 'public_message', 'link', 'target_user_id', 'target_role'];

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    /** Modul teknis khusus Administrator (tidak pernah muncul di lonceng Owner/Karyawan). */
    public const ADMIN_ONLY_MODULES = [
        'Koneksi API',
        'Setelan',
        'Akun Tim',
        'Sistem',
        'Aplikasi Android',
    ];

    /** Modul khusus Owner/Admin yang tidak boleh muncul di lonceng Karyawan biasa. */
    public const OWNER_ONLY_MODULES = [
        'Keuangan',
        'Website junso.id',
        'Toko Online',
    ];

    /** Modul broadcast yang relevan untuk lonceng Administrator (menghindari spam operasional harian). */
    public const ADMIN_BELL_MODULES = [
        'Koneksi API',
        'Setelan',
        'Sistem',
        'Akun Tim',
        'Akses',
        'Toko Online',
        'Grup WA',
        'Chat Website',
        'Update Tim',
        'Asisten AI',
        'Aplikasi Android',
        'Peringatan',
    ];

    /** Notifikasi yang boleh dilihat pengguna ini (bukan perubahannya sendiri, tersaring sesuai peran). */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        $role = $user->userRole();

        $query
            ->where(fn (Builder $q) => $q->whereNull('actor_id')->orWhere('actor_id', '!=', $user->id))
            ->where(fn (Builder $q) => $q->whereNull('target_user_id')->orWhere('target_user_id', $user->id))
            ->where(fn (Builder $q) => $q->whereNull('target_role')->orWhere('target_role', $role->value))
            ->where(function (Builder $q) use ($user, $role): void {
                // Pesan yang ditujukan langsung ke pengguna atau perannya selalu tampil.
                $q->where('target_user_id', $user->id)
                    ->orWhere('target_role', $role->value);

                // Pesan siaran umum (tanpa target) disaring sesuai ruang kerja tiap peran.
                if ($role === UserRole::Administrator) {
                    $q->orWhere(fn (Builder $b) => $b
                        ->whereNull('target_user_id')
                        ->whereNull('target_role')
                        ->whereIn('module', self::ADMIN_BELL_MODULES));
                } elseif ($role === UserRole::Owner) {
                    $q->orWhere(fn (Builder $b) => $b
                        ->whereNull('target_user_id')
                        ->whereNull('target_role')
                        ->whereNotIn('module', self::ADMIN_ONLY_MODULES));
                } else {
                    $q->orWhere(fn (Builder $b) => $b
                        ->whereNull('target_user_id')
                        ->whereNull('target_role')
                        ->whereNotIn('module', [...self::ADMIN_ONLY_MODULES, ...self::OWNER_ONLY_MODULES]));
                }
            });
    }

    /**
     * Cakupan untuk halaman Riwayat Aktivitas: Admin melihat semua, Owner melihat aktivitas bisnis
     * (tanpa modul teknis khusus Admin seperti Koneksi API), dan karyawan melihat yang relevan.
     */
    public function scopeAuditFor(Builder $query, User $user): void
    {
        if ($user->userRole() === UserRole::Administrator) {
            return;
        }
        if ($user->userRole() === UserRole::Owner) {
            $query->whereNotIn('module', ['Koneksi API']);

            return;
        }
        // Karyawan yang diberi izin Admin melihat aktivitas semua orang, kecuali kabar khusus Administrator.
        if ($user->userRole() === UserRole::Karyawan && $user->hasPermission(Permission::ActivityViewAll)) {
            $query
                ->where(fn (Builder $q) => $q->whereNull('target_role')->orWhere('target_role', '!=', UserRole::Administrator->value))
                ->whereNotIn('module', [...self::ADMIN_ONLY_MODULES, 'Keuangan']);

            return;
        }

        $query
            ->where(fn (Builder $q) => $q->whereNull('target_user_id')->orWhere('target_user_id', $user->id))
            ->where(fn (Builder $q) => $q->whereNull('target_role')->orWhere('target_role', $user->userRole()->value))
            ->whereNotIn('module', [...self::ADMIN_ONLY_MODULES, ...self::OWNER_ONLY_MODULES]);
    }

    public static function sanitizeForNonAdmin(string $text): string
    {
        $clean = preg_replace(
            [
                '/\bSetelan API\b/u',
                '/\bPengaturan API\b/u',
                '/\bKoneksi API\b/u',
                '/\bAPI Key\b/iu',
                '/\bkunci API\b/iu',
                '/\bvia API\b/iu',
                '/\bdari API\b/iu',
                '/\bAPI\b/u',
            ],
            [
                'Pengaturan Sistem',
                'Pengaturan Sistem',
                'Koneksi Toko',
                'kunci akses',
                'kunci akses',
                'secara otomatis',
                'secara otomatis',
                'sistem',
            ],
            $text,
        );

        return is_string($clean) ? $clean : $text;
    }

    public function moduleFor(User $user): string
    {
        if ($user->userRole() === UserRole::Administrator) {
            return (string) $this->module;
        }

        return self::sanitizeForNonAdmin((string) $this->module);
    }

    public function messageFor(User $user): string
    {
        $raw = $user->canViewFinancialReports() || $this->public_message === null
            ? (string) $this->message
            : (string) $this->public_message;

        if ($user->userRole() === UserRole::Administrator) {
            return $raw;
        }

        return self::sanitizeForNonAdmin($raw);
    }
}
