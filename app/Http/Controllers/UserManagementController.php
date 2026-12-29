<?php

namespace App\Http\Controllers;

use App\Enums\Permission;
use App\Enums\UserRole;
use App\Models\AccessRequest;
use App\Models\LoginAuditLog;
use App\Models\PasswordHelpRequest;
use App\Models\User;
use App\Models\UserPermission;
use App\Services\Not\NotGroupService;
use App\Support\PasswordPolicy;
use Illuminate\Auth\SessionGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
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
        $sessionCounts = [];
        $sessionTable = config('session.table', 'sessions');
        if (config('session.driver') === 'database' && Schema::hasTable($sessionTable)) {
            $sessionCounts = DB::table($sessionTable)
                ->whereNotNull('user_id')
                ->selectRaw('user_id, COUNT(*) as cnt')
                ->groupBy('user_id')
                ->pluck('cnt', 'user_id')
                ->map(fn ($v): int => (int) $v)
                ->all();
        }

        $unrotatedCount = 0;
        $agingCount = 0;
        $adminCount = 0;

        $users = User::query()
            ->orderByRaw("CASE role WHEN 'administrator' THEN 1 WHEN 'owner' THEN 2 ELSE 3 END")
            ->orderBy('name')
            ->get()
            ->map(function (User $u) use ($sessionCounts, &$unrotatedCount, &$agingCount, &$adminCount): array {
                $health = PasswordPolicy::analyzeAccountMetadata($u);
                if ($u->userRole() === UserRole::Administrator) {
                    $adminCount++;
                }
                if ($u->password_changed_at === null) {
                    $unrotatedCount++;
                } elseif ($health['needs_rotation']) {
                    $agingCount++;
                }

                return [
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
                    'password_health' => $health,
                    'active_sessions_count' => $sessionCounts[$u->id] ?? 0,
                    'created_at' => $u->created_at?->toIso8601String(),
                ];
            })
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

        $since24h = now()->subDay();
        $failed24h = LoginAuditLog::query()
            ->where('created_at', '>=', $since24h)
            ->whereIn('event', ['login_failed', 'locked_out', 'captcha_failed', 'inactive_blocked'])
            ->count();
        $adminFailed24h = LoginAuditLog::query()
            ->where('created_at', '>=', $since24h)
            ->where('role', UserRole::Administrator->value)
            ->whereIn('event', ['login_failed', 'locked_out', 'inactive_blocked'])
            ->count();

        return [
            'users' => $users,
            'auditLogs' => $auditLogs,
            'securitySummary' => [
                'bcrypt_rounds' => (int) config('hashing.bcrypt.rounds', 12),
                'admin_count' => $adminCount,
                'unrotated_count' => $unrotatedCount,
                'aging_count' => $agingCount,
                'failed_logins_24h' => $failed24h,
                'admin_failed_24h' => $adminFailed24h,
                'session_lifetime_minutes' => (int) config('session.lifetime', 120),
                'session_encrypt' => (bool) config('session.encrypt', false),
                'admin_min_password' => PasswordPolicy::ADMIN_MIN_LENGTH,
                'staff_min_password' => PasswordPolicy::STAFF_MIN_LENGTH,
            ],
            'roleOptions' => array_map(fn (UserRole $r): array => [
                'value' => $r->value,
                'label' => $r->label(),
            ], UserRole::cases()),
            'currentUserId' => $request->user()?->id,
        ];
    }

    public function store(Request $request): RedirectResponse
    {
        $base = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'string', 'email', 'max:150', 'unique:users,email'],
            'role' => ['required', Rule::enum(UserRole::class)],
        ]);

        $targetRole = UserRole::from($base['role']);
        if ($targetRole === UserRole::Administrator) {
            $this->verifyCurrentAdminPassword($request, 'Membuat akun Administrator memerlukan konfirmasi kata sandi Admin Anda saat ini.');
        }

        $validated = $request->validate([
            'password' => PasswordPolicy::rulesFor($targetRole, $base['name'], $base['email']),
        ]);

        $created = User::query()->create([
            'name' => trim($base['name']),
            'email' => strtolower(trim($base['email'])),
            'role' => $targetRole,
            'is_active' => true,
            'password' => $validated['password'],
            'email_verified_at' => now(),
            'password_changed_at' => now(),
        ]);

        app(NotGroupService::class)->enrollUser($created);

        $this->recordSecurityAudit(
            $request,
            $created,
            'admin_user_created',
            "Akun {$created->name} ({$targetRole->label()}) dibuat oleh ".($request->user()?->name ?? 'Admin'),
        );

        return back()->with('success', "Akun {$base['name']} ({$targetRole->label()}) berhasil dibuat.");
    }

    public function update(Request $request, User $user): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'role' => ['required', Rule::enum(UserRole::class)],
            'is_active' => ['required', 'boolean'],
        ]);

        $prevRole = $user->userRole();
        $prevActive = (bool) $user->is_active;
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

        if ($prevRole === UserRole::Administrator && ($nextRole !== UserRole::Administrator || ! $nextActive)) {
            $otherAdmins = User::query()
                ->where('role', UserRole::Administrator->value)
                ->where('is_active', true)
                ->where('id', '!=', $user->id)
                ->count();

            if ($otherAdmins === 0) {
                return back()->with('error', 'Minimal harus ada 1 akun Administrator aktif.');
            }
        }

        $needsConfirm = $prevRole !== $nextRole && ($nextRole === UserRole::Administrator || $prevRole === UserRole::Administrator)
            || (! $nextActive && $prevActive && in_array($prevRole, [UserRole::Administrator, UserRole::Owner], true));

        if ($needsConfirm) {
            $this->verifyCurrentAdminPassword($request, 'Perubahan role Administrator/Owner atau penonaktifan akun istimewa wajib dikonfirmasi dengan kata sandi Admin Anda.');
        }

        $user->update([
            'name' => trim($validated['name']),
            'role' => $nextRole,
            'is_active' => $nextActive,
        ]);

        if (! $nextActive || $prevRole !== $nextRole) {
            $this->signOutSessions($user, $user->id === $request->user()?->id ? $request->session()->getId() : null);
        }

        if ($prevRole !== $nextRole || $prevActive !== $nextActive) {
            $this->recordSecurityAudit(
                $request,
                $user,
                'admin_role_changed',
                "Role: {$prevRole->label()} -> {$nextRole->label()}, Status: ".($nextActive ? 'Aktif' : 'Nonaktif'),
            );
        }

        return back()->with('success', "Data dan role akun {$user->name} berhasil diperbarui.");
    }

    public function resetPassword(Request $request, User $user): RedirectResponse
    {
        if (in_array($user->userRole(), [UserRole::Administrator, UserRole::Owner], true)) {
            $this->verifyCurrentAdminPassword($request, 'Reset kata sandi akun Administrator atau Owner wajib dikonfirmasi dengan kata sandi Admin Anda.');
        }

        $validated = $request->validate([
            'password' => PasswordPolicy::rulesFor($user->userRole(), $user->name, $user->email, $user),
        ]);

        $user->forceFill([
            'password' => $validated['password'],
            'password_changed_at' => now(),
        ])->save();
        $isSelf = $user->id === $request->user()?->id;
        // Sandi direset Admin: perangkat lain akun ini wajib login ulang (sesi Admin yang sedang aktif tetap dipertahankan).
        $this->signOutSessions($user, $isSelf ? $request->session()->getId() : null);
        if ($isSelf) {
            $this->keepThisDeviceRemembered($request, $user);
        }

        $this->recordSecurityAudit(
            $request,
            $user,
            'admin_password_reset',
            "Kata sandi {$user->name} direset oleh Administrator ".($request->user()?->name ?? ''),
        );

        // Permintaan "lupa sandi" akun ini otomatis selesai.
        if (Schema::hasTable('password_help_requests')) {
            PasswordHelpRequest::resolveFor($user, $request->user());
        }

        return back()->with('success', "Kata sandi untuk {$user->name} berhasil direset dan semua sesi perangkatnya dikeluarkan.");
    }

    /**
     * Khusus Administrator: cek status kekuatan, apakah akun masih memakai sandi lemah/umum,
     * serta uji kecocokan kandidat kata sandi tanpa pernah menyimpan atau membocorkan sandi asli.
     */
    public function checkUserPassword(Request $request, User $user): JsonResponse
    {
        $this->verifyCurrentAdminPassword($request, 'Konfirmasi kata sandi Administrator Anda wajib diisi untuk mengecek sandi akun.');

        $validated = $request->validate([
            'candidate_password' => ['nullable', 'string', 'max:200'],
        ]);

        $candidate = isset($validated['candidate_password']) ? (string) $validated['candidate_password'] : '';
        $matches = $candidate !== '' ? Hash::check($candidate, (string) $user->password) : null;
        $usesWeak = PasswordPolicy::usesWeakCommonPassword($user);
        $health = PasswordPolicy::analyzeAccountMetadata($user);

        $this->recordSecurityAudit(
            $request,
            $user,
            'admin_password_checked',
            "Pengecekan keamanan/kecocokan kata sandi {$user->name} ({$user->userRole()->label()}) oleh Admin ".($request->user()?->name ?? ''),
        );

        return response()->json([
            'ok' => true,
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'role_label' => $user->userRole()->label(),
            ],
            'hash_algorithm' => PasswordPolicy::hashAlgorithmLabel($user),
            'uses_weak_common' => $usesWeak,
            'matches' => $matches,
            'password_health' => $health,
            'password_changed_at' => $user->password_changed_at?->toIso8601String(),
        ]);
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

        $this->verifyCurrentAdminPassword($request, 'Menghapus akun pengguna memerlukan konfirmasi kata sandi Administrator Anda.');

        $this->signOutSessions($user, null);
        $this->recordSecurityAudit(
            $request,
            $user,
            'admin_user_deleted',
            "Akun {$user->name} ({$user->userRole()->label()}) dihapus oleh Admin ".($request->user()?->name ?? ''),
        );

        $name = $user->name;
        $user->delete();

        return back()->with('success', "Akun {$name} telah dihapus.");
    }

    public function revokeUserSessions(Request $request, User $user): RedirectResponse
    {
        if (in_array($user->userRole(), [UserRole::Administrator, UserRole::Owner], true)
            && $user->id !== $request->user()?->id) {
            $this->verifyCurrentAdminPassword($request, 'Memutus paksa sesi Administrator/Owner lain memerlukan konfirmasi kata sandi Anda.');
        }

        $keep = $user->id === $request->user()?->id ? $request->session()->getId() : null;
        $this->signOutSessions($user, $keep);
        $this->recordSecurityAudit($request, $user, 'sessions_revoked', 'Seluruh sesi perangkat dikeluarkan oleh Administrator');

        return back()->with('success', "Semua sesi login untuk {$user->name} telah dikeluarkan.");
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

        $sessionTable = config('session.table', 'sessions');
        $currentSessionId = $request->session()->getId();
        $activeSessions = [];
        if (config('session.driver') === 'database' && Schema::hasTable($sessionTable)) {
            $activeSessions = DB::table($sessionTable)
                ->where('user_id', $user->id)
                ->orderByDesc('last_activity')
                ->limit(20)
                ->get(['id', 'ip_address', 'user_agent', 'last_activity'])
                ->map(fn (object $s): array => [
                    'id' => substr((string) $s->id, 0, 12),
                    'ip_address' => $s->ip_address,
                    'user_agent' => Str::limit((string) $s->user_agent, 120),
                    'last_activity_at' => now()->setTimestamp((int) $s->last_activity)->toIso8601String(),
                    'is_current' => (string) $s->id === $currentSessionId,
                ])
                ->values()
                ->all();
        }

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
            'passwordPolicy' => [
                'min_length' => $user->userRole() === UserRole::Administrator
                    ? PasswordPolicy::ADMIN_MIN_LENGTH
                    : PasswordPolicy::STAFF_MIN_LENGTH,
                'requires_symbols' => $user->userRole() === UserRole::Administrator,
                'requires_mixed_case' => $user->userRole() === UserRole::Administrator,
            ],
            'passwordHealth' => PasswordPolicy::analyzeAccountMetadata($user),
            'activeSessions' => $activeSessions,
            'myLogs' => $myLogs,
        ]);
    }

    public function revokeOwnOtherSessions(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $this->signOutSessions($user, $request->session()->getId());
        $this->keepThisDeviceRemembered($request, $user);
        $this->recordSecurityAudit($request, $user, 'sessions_revoked', 'Pengguna mengeluarkan semua perangkat lain');

        return back()->with('success', 'Semua perangkat lain berhasil dikeluarkan. Hanya perangkat ini yang tetap aktif.');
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
        } elseif ($user->avatar_path !== null && ! Storage::disk('local')->exists($user->avatar_path)) {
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
        /** @var User $user */
        $user = $request->user();

        $validated = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => PasswordPolicy::rulesFor($user->userRole(), $user->name, $user->email, $user),
        ]);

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
        $this->keepThisDeviceRemembered($request, $user);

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

    private function verifyCurrentAdminPassword(Request $request, string $message): void
    {
        /** @var User|null $actor */
        $actor = $request->user();
        $pwd = (string) $request->input('current_admin_password', '');

        if ($actor === null || $pwd === '' || ! Hash::check($pwd, (string) $actor->password)) {
            throw ValidationException::withMessages([
                'current_admin_password' => $message,
            ]);
        }
    }

    private function recordSecurityAudit(Request $request, ?User $target, string $event, string $note): void
    {
        LoginAuditLog::query()->create([
            'user_id' => $target?->id,
            'email' => Str::limit((string) ($target?->email ?? $request->user()?->email ?? '-'), 150, ''),
            'role' => $target?->userRole()->value,
            'event' => $event,
            'ip_address' => $request->ip(),
            'user_agent' => Str::limit((string) $request->userAgent(), 250, ''),
            'note' => Str::limit($note, 250, ''),
            'created_at' => now(),
        ]);
    }

    /**
     * Setelah remember-token diganti, perangkat ini tetap diingat bila tadinya memilih "Tetap masuk di perangkat ini".
     */
    private function keepThisDeviceRemembered(Request $request, User $user): void
    {
        $guard = Auth::guard('web');
        if ($guard instanceof SessionGuard && $request->cookies->has($guard->getRecallerName())) {
            $guard->login($user, remember: true);
        }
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
