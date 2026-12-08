<?php

namespace App\Services;

use App\Enums\Permission;
use App\Enums\UserRole;
use App\Models\AccessRequest;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Alur minta akses: pengguna meminta → Administrator menyetujui/menolak. */
class AccessRequestService
{
    public function __construct(private ActivityService $activity) {}

    public function submit(User $user, Permission $permission, ?string $reason = null): AccessRequest
    {
        if (! $permission->eligibleFor($user->userRole())) {
            throw new InvalidArgumentException("Izin \"{$permission->label()}\" tidak tersedia untuk peran {$user->userRole()->label()}.");
        }
        if ($user->hasPermission($permission)) {
            throw new InvalidArgumentException("Anda sudah punya izin \"{$permission->label()}\".");
        }

        $existing = AccessRequest::query()
            ->where('user_id', $user->id)
            ->where('permission', $permission->value)
            ->where('status', 'pending')
            ->first();
        if ($existing !== null) {
            return $existing;
        }

        $request = AccessRequest::query()->create([
            'user_id' => $user->id,
            'permission' => $permission->value,
            'reason' => $reason !== null && trim($reason) !== '' ? mb_substr(trim($reason), 0, 500) : null,
        ]);

        $this->activity->record(
            $user,
            'Akses',
            "Meminta akses \"{$permission->label()}\"".($request->reason ? ": {$request->reason}" : '.'),
            link: '/users#akses',
            targetRole: UserRole::Administrator,
            action: 'access.requested',
        );

        return $request;
    }

    public function decide(User $admin, AccessRequest $request, bool $approve, ?string $note = null): AccessRequest
    {
        if ($request->status !== 'pending') {
            throw new InvalidArgumentException('Permintaan ini sudah diputuskan.');
        }

        DB::transaction(function () use ($admin, $request, $approve, $note): void {
            $request->update([
                'status' => $approve ? 'approved' : 'rejected',
                'admin_note' => $note !== null && trim($note) !== '' ? mb_substr(trim($note), 0, 500) : null,
                'decided_by' => $admin->id,
                'decided_at' => now(),
            ]);

            if ($approve) {
                $request->user?->grantPermission($request->permission, $admin);
            }
        });

        $label = $request->permission->label();
        $this->activity->record(
            $admin,
            'Akses',
            ($approve ? "Menyetujui akses \"{$label}\"" : "Menolak akses \"{$label}\"")
                .($request->admin_note ? ". Catatan: {$request->admin_note}" : '.'),
            targetUser: $request->user,
            action: $approve ? 'access.approved' : 'access.rejected',
        );

        return $request;
    }

    /**
     * Admin mengatur izin seseorang langsung; pengguna diberi tahu perubahannya.
     *
     * @param  list<Permission>  $permissions
     */
    public function setPermissions(User $admin, User $user, array $permissions): void
    {
        $before = $user->grantedPermissions();
        $user->syncPermissions($permissions, $admin);
        $after = $user->grantedPermissions();

        $added = array_udiff($after, $before, fn ($a, $b) => strcmp($a->value, $b->value));
        $removed = array_udiff($before, $after, fn ($a, $b) => strcmp($a->value, $b->value));
        if ($added === [] && $removed === []) {
            return;
        }

        // Permintaan yang tertunda untuk izin yang baru diberikan dianggap disetujui.
        AccessRequest::query()
            ->where('user_id', $user->id)
            ->where('status', 'pending')
            ->whereIn('permission', array_map(fn (Permission $p) => $p->value, $added))
            ->update(['status' => 'approved', 'decided_by' => $admin->id, 'decided_at' => now()]);

        $parts = [];
        if ($added !== []) {
            $parts[] = 'memberi izin '.implode(', ', array_map(fn (Permission $p) => "\"{$p->label()}\"", $added));
        }
        if ($removed !== []) {
            $parts[] = 'mencabut izin '.implode(', ', array_map(fn (Permission $p) => "\"{$p->label()}\"", $removed));
        }
        $summary = ucfirst(implode(' dan ', $parts));

        $this->activity->record($admin, 'Akses', "{$summary}.", targetUser: $user, action: 'access.updated');
        $this->activity->record($admin, 'Akses', "{$summary} untuk {$user->name}.", link: '/users', targetRole: UserRole::Administrator, action: 'access.updated');
    }
}
