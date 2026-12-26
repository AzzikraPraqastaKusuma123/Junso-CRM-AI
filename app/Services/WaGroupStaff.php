<?php

namespace App\Services;

use App\Enums\UserRole;
use App\Models\CrmSetting;
use App\Models\User;
use App\Models\WaGroupSession;

/**
 * Siapa yang ikut menangani bot grup WA:
 * Owner dan Administrator selalu, ditambah Karyawan yang ditunjuk sebagai CS grup oleh Administrator.
 * CS hanya boleh melihat percakapan, membalas, dan menandai pertanyaan selesai.
 */
class WaGroupStaff
{
    public const CS_SETTING = 'wa_group_cs_user_ids';

    public function __construct(
        private readonly ActivityService $activity,
    ) {}

    /** @return list<int> */
    public static function csUserIds(): array
    {
        $raw = json_decode((string) (CrmSetting::get(self::CS_SETTING) ?? ''), true);

        return is_array($raw) ? array_values(array_unique(array_map('intval', array_filter($raw, 'is_numeric')))) : [];
    }

    public static function isCs(?User $user): bool
    {
        return $user !== null
            && $user->role === UserRole::Karyawan
            && $user->is_active
            && in_array((int) $user->id, self::csUserIds(), true);
    }

    /** Boleh membuka halaman Bot Grup WA, membalas, dan menandai selesai. */
    public static function canHandle(?User $user): bool
    {
        return $user !== null && (in_array($user->role, [UserRole::Owner, UserRole::Administrator], true) || self::isCs($user));
    }

    /** Boleh menyetujui grup, mengganti mode, dan membuat pengumuman. */
    public static function canManage(?User $user): bool
    {
        return $user !== null && in_array($user->role, [UserRole::Owner, UserRole::Administrator], true);
    }

    /** Karyawan aktif yang bisa dipilih sebagai CS grup. @return list<array{id: int, name: string}> */
    public static function csOptions(): array
    {
        return User::query()
            ->where('role', UserRole::Karyawan->value)
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (User $u): array => ['id' => (int) $u->id, 'name' => (string) $u->name])
            ->values()
            ->all();
    }

    /** Kabari Owner, Administrator, dan CS grup lewat lonceng. */
    public function notify(string $message, WaGroupSession $session, string $action): void
    {
        $link = '/admin/wa-groups?session='.$session->id;
        foreach ([UserRole::Owner, UserRole::Administrator] as $role) {
            $this->activity->record(null, 'Grup WA', $message, null, $link, null, $role, $action);
        }

        $cs = self::csUserIds();
        if ($cs === []) {
            return;
        }
        User::query()->whereIn('id', $cs)->where('role', UserRole::Karyawan->value)->where('is_active', true)->get()
            ->each(fn (User $u) => $this->activity->record(null, 'Grup WA', $message, null, $link, $u, null, $action));
    }
}
