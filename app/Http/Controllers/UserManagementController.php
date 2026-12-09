<?php

namespace App\Http\Controllers;

use App\Enums\Permission;
use App\Enums\UserRole;
use App\Models\AccessRequest;
use App\Models\LoginAuditLog;
use App\Models\PasswordHelpRequest;
use App\Models\User;
use App\Models\UserPermission;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class UserManagementController extends Controller
{
    public function index(Request $request): Response
    {
        $props = $this->buildSecurityOverviewProps($request);

        // Izin ubah data per orang + permintaan akses yang menunggu.
        $granted = UserPermission::query()->get(['user_id', 'permission'])->groupBy('user_id');
        $props['users'] = array_map(function (array $u) use ($granted): array {
            $role = UserRole::from($u['role']);
            $u['permissions'] = collect($granted->get($u['id'], []))
                ->pluck('permission')
                ->filter(fn (string $p): bool => Permission::tryFrom($p)?->eligibleFor($role) ?? false)
                ->values()
                ->all();
            $u['eligible_permissions'] = array_map(fn (Permission $p): string => $p->value, Permission::forRole($role));

            return $u;
        }, $props['users']);

        $props['permissionOptions'] = array_map(fn (Permission $p): array => [
            'value' => $p->value,
            'label' => $p->label(),
            'description' => $p->description(),
        ], Permission::cases());

        $props['accessRequests'] = AccessRequest::query()
            ->with(['user:id,name,role', 'decider:id,name'])
            ->where(fn ($q) => $q->where('status', 'pending')->orWhere('decided_at', '>=', now()->subDays(7)))
            ->latest('id')
            ->limit(50)
            ->get()
            ->map(fn (AccessRequest $r): array => [
                'id' => $r->id,
                'user_id' => $r->user_id,
                'user' => $r->user?->name,
                'role' => $r->user?->userRole()->label(),
                'permission' => $r->permission->value,
                'permission_label' => $r->permission->label(),
                'reason' => $r->reason,
                'status' => $r->status,
                'admin_note' => $r->admin_note,
                'decider' => $r->decider?->name,
                'created_at' => $r->created_at?->toIso8601String(),
                'decided_at' => $r->decided_at?->toIso8601String(),
            ])
            ->all();

        $props['passwordHelp'] = Schema::hasTable('password_help_requests')
            ? PasswordHelpRequest::query()
                ->with(['user:id,name,role,is_active', 'resolver:id,name'])
                ->where(fn ($q) => $q->where('status', 'pending')->orWhere('resolved_at', '>=', now()->subDays(7)))
                ->latest('updated_at')
                ->limit(30)
                ->get()
                ->map(fn (PasswordHelpRequest $r): array => [
                    'id' => $r->id,
                    'email' => $r->email,
                    'user_id' => $r->user_id,
                    'user' => $r->user?->name,
                    'role' => $r->user?->userRole()->label(),
                    'contact' => $r->contact,
                    'message' => $r->message,
                    'ip_address' => $r->ip_address,
                    'status' => $r->status,
                    'resolver' => $r->resolver?->name,
                    'created_at' => $r->updated_at?->toIso8601String(),
                    'resolved_at' => $r->resolved_at?->toIso8601String(),
                ])
                ->all()
            : [];

        return Inertia::render('users/index', $props);
    }

    public function ownerAudit(Request $request): Response
    {
        return Inertia::render('owner/audit', $this->buildSecurityOverviewProps($request));
    }

    /**
     * @return array<string, mixed>
     */
    private function buildSecurityOverviewProps(Request $request): array
    {
        $users = User::query()
            ->orderByRaw("CASE role WHEN 'administrator' THEN 1 WHEN 'owner' THEN 2 ELSE 3 END")
            ->orderBy('name')
            ->get()
            ->map(fn (User $u): array => [
                'id' => $u->id,
                'name' => $u->name,
                'email' => $u->email,
                'role' => $u->userRole()->value,
                'role_label' => $u->userRole()->label(),
                'avatar_url' => $u->avatarUrl(),
                'avatar_preset' => $u->resolvedAvatarPreset(),
                'is_active' => $u->is_active,
                'last_login_at' => $u->last_login_at?->toIso8601String(),
                'last_login_ip' => $u->last_login_ip,
                'password_changed_at' => $u->password_changed_at?->toIso8601String(),
                'created_at' => $u->created_at?->toIso8601String(),
            ])
            ->all();

        $auditLogs = LoginAuditLog::query()
            ->latest('id')
            ->limit(40)
            ->get()
            ->map(fn (LoginAuditLog $log): array => [
                'id' => $log->id,
                'email' => $log->email,
                'role' => $log->role,
                'event' => $log->event,
                'ip_address' => $log->ip_address,
                'user_agent' => $log->user_agent,
                'note' => $log->note,
                'created_at' => $log->created_at?->toIso8601String(),
            ])
            ->all();

        return [
            'users' => $users,
            'auditLogs' => $auditLogs,
            'roleOptions' => array_map(fn (UserRole $r): array => [
                'value' => $r->value,
                'label' => $r->label(),
            ], UserRole::cases()),
            'currentUserId' => $request->user()?->id,
        ];
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'string', 'email', 'max:150', 'unique:users,email'],
            'role' => ['required', Rule::enum(UserRole::class)],
            'password' => ['required', 'string', Password::min(8)->letters()->numbers(), 'confirmed'],
        ]);

        User::query()->create([
            'name' => trim($validated['name']),
            'email' => strtolower(trim($validated['email'])),
            'role' => $validated['role'],
            'is_active' => true,
            'password' => $validated['password'],
            'email_verified_at' => now(),
            'password_changed_at' => now(),
        ]);

        return back()->with('success', "Akun {$validated['name']} ({$validated['role']}) berhasil dibuat.");
    }

    public function update(Request $request, User $user): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'role' => ['required', Rule::enum(UserRole::class)],
            'is_active' => ['required', 'boolean'],
        ]);

        $nextRole = UserRole::from($validated['role']);
        $nextActive = (bool) $validated['is_active'];

        if ($user->id === $request->user()?->id) {
            if (! $nextActive) {
                return back()->with('error', 'Tidak dapat menonaktifkan akun Anda sendiri.');
            }
            if ($nextRole !== UserRole::Administrator) {
                return back()->with('error', 'Tidak dapat menurunkan role akun Anda sendiri.');
            }
        }

        if ($user->userRole() === UserRole::Administrator && ($nextRole !== UserRole::Administrator || ! $nextActive)) {
            $otherAdmins = User::query()
                ->where('role', UserRole::Administrator->value)
                ->where('is_active', true)
                ->where('id', '!=', $user->id)
                ->count();

            if ($otherAdmins === 0) {
                return back()->with('error', 'Minimal harus ada 1 akun Administrator aktif.');
            }
        }

        $user->update([
            'name' => trim($validated['name']),
            'role' => $nextRole,
            'is_active' => $nextActive,
        ]);

        return back()->with('success', "Data dan role akun {$user->name} berhasil diperbarui.");
    }

    public function resetPassword(Request $request, User $user): RedirectResponse
    {
        $validated = $request->validate([
            'password' => ['required', 'string', Password::min(8)->letters()->numbers(), 'confirmed'],
        ]);

        $user->forceFill([
            'password' => $validated['password'],
            'password_changed_at' => now(),
        ])->save();
        // Sandi direset Admin: semua perangkat akun ini wajib login ulang.
        $this->signOutSessions($user, null);

        // Permintaan "lupa sandi" akun ini otomatis selesai.
        if (Schema::hasTable('password_help_requests')) {
            PasswordHelpRequest::resolveFor($user, $request->user());
        }

        return back()->with('success', "Kata sandi untuk {$user->name} berhasil direset.");
    }

    public function destroy(Request $request, User $user): RedirectResponse
    {
        if ($user->id === $request->user()?->id) {
            return back()->with('error', 'Tidak dapat menghapus akun Anda sendiri.');
        }

        if ($user->userRole() === UserRole::Administrator) {
            $otherAdmins = User::query()
                ->where('role', UserRole::Administrator->value)
                ->where('id', '!=', $user->id)
                ->count();

            if ($otherAdmins === 0) {
                return back()->with('error', 'Administrator terakhir tidak boleh dihapus.');
            }
        }

        $name = $user->name;
        $user->delete();

        return back()->with('success', "Akun {$name} telah dihapus.");
    }

    public function security(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();

        $myLogs = LoginAuditLog::query()
            ->where(function ($q) use ($user): void {
                $q->where('user_id', $user->id)
                    ->orWhere('email', $user->email);
            })
            ->latest('id')
            ->limit(15)
            ->get()
            ->map(fn (LoginAuditLog $log): array => [
                'id' => $log->id,
                'event' => $log->event,
                'ip_address' => $log->ip_address,
                'note' => $log->note,
                'created_at' => $log->created_at?->toIso8601String(),
            ])
            ->all();

        return Inertia::render('account/security', [
            'profile' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'role' => $user->userRole()->value,
                'role_label' => $user->userRole()->label(),
                'avatar_url' => $user->avatarUrl(),
                'avatar_preset' => $user->resolvedAvatarPreset(),
                'last_login_at' => $user->last_login_at?->toIso8601String(),
                'last_login_ip' => $user->last_login_ip,
                'password_changed_at' => $user->password_changed_at?->toIso8601String(),
            ],
            'myLogs' => $myLogs,
        ]);
    }

    public function updateOwnProfile(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'avatar_preset' => [
                'nullable',
                Rule::in(['owner_female', 'owner_hijab', 'staff_casual', 'staff_cap', 'staff_female', 'admin_ops']),
            ],
            'avatar' => ['nullable', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:4096'],
            'remove_avatar' => ['nullable', 'boolean'],
        ], [
            'avatar.image' => 'Foto profil harus berupa gambar JPG, PNG, atau WEBP.',
            'avatar.mimes' => 'Format foto harus JPG, PNG, atau WEBP.',
            'avatar.max' => 'Ukuran foto profil maksimal 4 MB.',
        ]);

        /** @var User $user */
        $user = $request->user();

        $payload = [
            'name' => trim($validated['name']),
        ];

        if (! empty($validated['avatar_preset'])) {
            $payload['avatar_preset'] = (string) $validated['avatar_preset'];
        }

        if (! empty($validated['remove_avatar']) && $user->avatar_path !== null) {
            Storage::disk('local')->delete($user->avatar_path);
            $payload['avatar_path'] = null;
        }

        $uploaded = $request->file('avatar');
        if ($uploaded !== null) {
            if ($user->avatar_path !== null) {
                Storage::disk('local')->delete($user->avatar_path);
            }
            $ext = strtolower($uploaded->getClientOriginalExtension() ?: 'png');
            $filename = Str::uuid()->toString().'.'.$ext;
            $storedPath = $uploaded->storeAs('avatars/'.$user->id, $filename, 'local');
            if ($storedPath !== false) {
                $payload['avatar_path'] = $storedPath;
            }
        }

        $user->forceFill($payload)->save();

        return back()->with('success', 'Profil dan avatar Anda berhasil diperbarui.');
    }

    public function showAvatar(User $user): BinaryFileResponse
    {
        if ($user->avatar_path === null || ! Storage::disk('local')->exists($user->avatar_path)) {
            abort(404);
        }

        return response()->file(Storage::disk('local')->path($user->avatar_path), [
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, max-age=86400',
        ]);
    }

    public function updateOwnPassword(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'string', Password::min(8)->letters()->numbers(), 'confirmed'],
        ]);

        /** @var User $user */
        $user = $request->user();

        if (! Hash::check($validated['current_password'], $user->password)) {
            return back()->withErrors([
                'current_password' => 'Kata sandi saat ini tidak cocok.',
            ]);
        }

        $user->forceFill([
            'password' => $validated['password'],
            'password_changed_at' => now(),
        ])->save();
        // Perangkat lain (mis. yang mungkin dipakai penyusup) langsung keluar; perangkat ini tetap login.
        $this->signOutSessions($user, $request->session()->getId());

        LoginAuditLog::query()->create([
            'user_id' => $user->id,
            'email' => $user->email,
            'role' => $user->userRole()->value,
            'event' => 'password_changed',
            'ip_address' => $request->ip(),
            'user_agent' => substr((string) $request->userAgent(), 0, 250),
            'note' => 'Kata sandi diperbarui oleh pengguna',
            'created_at' => now(),
        ]);

        return back()->with('success', 'Kata sandi Anda berhasil diperbarui.');
    }

    /**
     * Putus semua sesi login akun (kecuali sesi yang dipertahankan) dan ganti remember-token.
     */
    private function signOutSessions(User $user, ?string $keepSessionId): void
    {
        $user->forceFill(['remember_token' => Str::random(60)])->save();

        if (config('session.driver') === 'database' && Schema::hasTable(config('session.table', 'sessions'))) {
            DB::table(config('session.table', 'sessions'))
                ->where('user_id', $user->id)
                ->when($keepSessionId !== null, fn ($q) => $q->where('id', '!=', $keepSessionId))
                ->delete();
        }
    }
}
