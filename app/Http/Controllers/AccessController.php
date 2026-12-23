<?php

namespace App\Http\Controllers;

use App\Enums\Permission;
use App\Models\AccessRequest;
use App\Models\ActivityEvent;
use App\Models\User;
use App\Services\AccessRequestService;
use App\Services\ActivityService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

/** Izin ubah data, permintaan akses, dan lonceng notifikasi perubahan. */
class AccessController extends Controller
{
    public function __construct(
        private AccessRequestService $access,
        private ActivityService $activity,
    ) {}

    /** Pengguna meminta izin ke Administrator. */
    public function store(Request $request): JsonResponse|RedirectResponse
    {
        $validated = $request->validate([
            'permission' => ['required', Rule::enum(Permission::class)],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $this->access->submit($request->user(), Permission::from($validated['permission']), $validated['reason'] ?? null);
        } catch (InvalidArgumentException $e) {
            return $request->expectsJson() && ! $request->header('X-Inertia')
                ? response()->json(['message' => $e->getMessage()], 422)
                : back()->with('error', $e->getMessage());
        }

        $message = 'Permintaan akses terkirim ke Administrator. Anda akan mendapat notifikasi saat diputuskan.';

        return $request->expectsJson() && ! $request->header('X-Inertia')
            ? response()->json(['ok' => true, 'message' => $message])
            : back()->with('success', $message);
    }

    // ---- Administrator ------------------------------------------------------

    public function updatePermissions(Request $request, User $user): RedirectResponse
    {
        $validated = $request->validate([
            'permissions' => ['present', 'array'],
            'permissions.*' => [Rule::enum(Permission::class)],
        ]);

        $this->access->setPermissions(
            $request->user(),
            $user,
            array_map(fn (string $p) => Permission::from($p), $validated['permissions']),
        );
        $request->attributes->set('activity_skip', true);

        return back()->with('success', "Izin {$user->name} diperbarui.");
    }

    public function decide(Request $request, AccessRequest $accessRequest): RedirectResponse
    {
        $validated = $request->validate([
            'decision' => ['required', 'in:approve,reject'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $this->access->decide($request->user(), $accessRequest, $validated['decision'] === 'approve', $validated['note'] ?? null);
        } catch (InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', $validated['decision'] === 'approve'
            ? "Akses \"{$accessRequest->permission->label()}\" untuk {$accessRequest->user?->name} disetujui."
            : 'Permintaan akses ditolak.');
    }

    // ---- Notifikasi perubahan ------------------------------------------------

    public function feed(Request $request): JsonResponse
    {
        // Aplikasi Android meminta lebih banyak kabar sekaligus karena hanya mengecek tiap beberapa menit.
        $limit = max(1, min(50, $request->integer('limit', 15)));

        return response()->json($this->activity->feedFor($request->user(), $limit));
    }

    public function markRead(Request $request): JsonResponse
    {
        $user = $request->user();
        $latest = (int) ActivityEvent::query()->visibleTo($user)->max('id');
        if ($latest > (int) $user->activity_seen_id) {
            $user->forceFill(['activity_seen_id' => $latest])->save();
        }

        return response()->json(['ok' => true]);
    }
}
