<?php

namespace App\Services\AiMarketing;

use App\Enums\Permission;
use App\Enums\UserRole;
use App\Models\AiMarketingJob;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Pembagian peran Tim AI Marketing.
 *
 * Administrator: kendali penuh, termasuk setelan model, kuota, dan Mode Presentasi.
 * Owner: menjalankan, melihat semua, mengisi profil brand dan klaim.
 * Karyawan dengan izin "Jalankan Tim AI Marketing": menjalankan dan melihat miliknya.
 * Penerima di NOT: melihat hasil yang dikirim untuknya, termasuk yang untuk Semua Staf.
 */
final class AiMarketingAccess
{
    public static function isLead(User $user): bool
    {
        return in_array($user->userRole(), [UserRole::Owner, UserRole::Administrator], true);
    }

    public static function canRun(User $user): bool
    {
        return self::isLead($user) || $user->hasPermission(Permission::AiMarketingRun);
    }

    public static function seesAll(User $user): bool
    {
        return self::isLead($user);
    }

    public static function canView(User $user, AiMarketingJob $job): bool
    {
        return self::seesAll($user)
            || $job->created_by === $user->id
            || ($job->recipient_id !== null && $job->recipient_id === $user->id)
            || ($job->recipient_id === null && $job->status === AiMarketingJob::SENT && $user->userRole() === UserRole::Karyawan);
    }

    /**
     * Daftar pekerjaan yang terlihat oleh pengguna bukan pimpinan.
     *
     * @param  Builder<AiMarketingJob>  $query
     * @return Builder<AiMarketingJob>
     */
    public static function scopeVisible(Builder $query, User $user): Builder
    {
        if (self::seesAll($user)) {
            return $query;
        }

        return $query->where(function (Builder $q) use ($user): void {
            $q->where('created_by', $user->id)->orWhere('recipient_id', $user->id);
            if ($user->userRole() === UserRole::Karyawan) {
                $q->orWhere(fn (Builder $s) => $s->whereNull('recipient_id')->where('status', AiMarketingJob::SENT));
            }
        });
    }

    /** Lanjutkan, coba lagi, atau hentikan pekerjaan. */
    public static function canControl(User $user, AiMarketingJob $job): bool
    {
        return self::seesAll($user) || ($job->created_by === $user->id && self::canRun($user));
    }

    public static function canManageBrand(User $user): bool
    {
        return self::isLead($user);
    }

    public static function canManageSettings(User $user): bool
    {
        return $user->userRole() === UserRole::Administrator;
    }

    /** @return array<string, bool> */
    public static function forFrontend(User $user): array
    {
        return [
            'run' => self::canRun($user),
            'seeAll' => self::seesAll($user),
            'brand' => self::canManageBrand($user),
            'settings' => self::canManageSettings($user),
            'demo' => self::isLead($user),
        ];
    }
}
