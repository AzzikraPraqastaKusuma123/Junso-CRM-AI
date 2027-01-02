<?php

namespace App\Http\Controllers;

use App\Enums\UserRole;
use App\Models\LoginAuditLog;
use App\Models\SystemAlert;
use App\Models\User;
use App\Services\ActivityService;
use App\Services\CaptchaService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class AuthController extends Controller
{
    private const MAX_ATTEMPTS = 5;

    private const LOCKOUT_SECONDS = 120;

    private const MAX_EMAIL_ATTEMPTS = 8;

    private const MAX_ADMIN_EMAIL_ATTEMPTS = 6;

    private const EMAIL_LOCKOUT_SECONDS = 900;

    /** Hash bcrypt dummy untuk menjaga waktu respons seragam saat email tidak terdaftar (anti-enumeration). */
    private const DUMMY_PASSWORD_HASH = '$2y$12$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi';

    public function showLogin(): Response
    {
        return Inertia::render('auth/login', [
            'captchaUrl' => route('auth.captcha', ['t' => (int) (microtime(true) * 1000)]),
        ]);
    }

    public function captcha(Request $request, CaptchaService $captcha): HttpResponse
    {
        $id = (string) $request->query('id', '');
        $code = $captcha->issue($request->session(), 5, preg_match(CaptchaService::ID_PATTERN, $id) === 1 ? $id : null);
        $png = $captcha->renderPng($code);

        return response($png, 200, [
            'Content-Type' => 'image/png',
            'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
            'Pragma' => 'no-cache',
            'Expires' => '0',
        ]);
    }

    public function login(Request $request, CaptchaService $captcha): RedirectResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'string', 'email'],
            'password' => ['required', 'string'],
            'captcha' => ['required', 'string', 'max:16'],
            'captcha_id' => ['nullable', 'string', 'regex:'.CaptchaService::ID_PATTERN],
        ], [
            'captcha.required' => 'Kode keamanan CAPTCHA wajib diisi.',
        ]);

        $email = Str::lower(trim($validated['email']));
        $throttleKey = $this->throttleKey($email, (string) $request->ip());
        $emailKey = $this->emailThrottleKey($email);
        $existingForLimit = User::query()->where('email', $email)->first();
        $maxGlobal = $existingForLimit?->userRole() === UserRole::Administrator
            ? self::MAX_ADMIN_EMAIL_ATTEMPTS
            : self::MAX_EMAIL_ATTEMPTS;

        if (RateLimiter::tooManyAttempts($throttleKey, self::MAX_ATTEMPTS)
            || RateLimiter::tooManyAttempts($emailKey, $maxGlobal)) {
            $seconds = max(
                RateLimiter::availableIn($throttleKey),
                RateLimiter::availableIn($emailKey),
            );
            $this->recordAudit($request, $existingForLimit?->id, $email, $existingForLimit?->userRole()->value, 'locked_out', "Terkunci {$seconds} detik");
            if ($existingForLimit?->userRole() === UserRole::Administrator) {
                $this->raiseAdminLoginAlert($request, $existingForLimit, "Akun Administrator terkunci sementara karena percobaan login berulang dari IP {$request->ip()}.");
            }

            return back()->withErrors([
                'email' => "Terlalu banyak percobaan login gagal. Coba lagi dalam {$seconds} detik.",
            ])->onlyInput('email');
        }

        if (! $captcha->verifyAndConsume($request->session(), $validated['captcha'], $validated['captcha_id'] ?? null)) {
            RateLimiter::hit($throttleKey, self::LOCKOUT_SECONDS);
            RateLimiter::hit($emailKey, self::EMAIL_LOCKOUT_SECONDS);
            $this->recordAudit($request, null, $email, null, 'captcha_failed', 'Kode CAPTCHA salah atau kedaluwarsa');

            return back()->withErrors([
                'captcha' => 'Kode CAPTCHA salah atau sudah kedaluwarsa. Gambar sudah diganti otomatis, ketik kode yang baru.',
            ])->onlyInput('email');
        }

        $existingUser = $existingForLimit;

        if ($existingUser === null) {
            // Jalankan verifikasi bcrypt dummy agar waktu respons tidak membedakan email terdaftar vs tidak.
            Hash::check($validated['password'], self::DUMMY_PASSWORD_HASH);
            RateLimiter::hit($throttleKey, self::LOCKOUT_SECONDS);
            RateLimiter::hit($emailKey, self::EMAIL_LOCKOUT_SECONDS);
            $remaining = RateLimiter::retriesLeft($throttleKey, self::MAX_ATTEMPTS);
            $this->recordAudit($request, null, $email, null, 'login_failed', 'Email tidak terdaftar');

            $suffix = $remaining > 0 && $remaining <= 2
                ? " (Sisa {$remaining} percobaan sebelum akses dikunci sementara.)"
                : '';

            return back()->withErrors([
                'email' => 'Email atau kata sandi salah. Periksa kembali data masuk Anda.'.$suffix,
            ])->onlyInput('email');
        }

        if (! Hash::check($validated['password'], (string) $existingUser->password)) {
            RateLimiter::hit($throttleKey, self::LOCKOUT_SECONDS);
            RateLimiter::hit($emailKey, self::EMAIL_LOCKOUT_SECONDS);
            $remaining = min(
                RateLimiter::retriesLeft($throttleKey, self::MAX_ATTEMPTS),
                RateLimiter::retriesLeft($emailKey, $maxGlobal),
            );
            $this->recordAudit($request, $existingUser->id, $email, $existingUser->userRole()->value, 'login_failed', 'Kata sandi salah');

            if ($existingUser->userRole() === UserRole::Administrator
                && RateLimiter::attempts($emailKey) >= 3) {
                $this->raiseAdminLoginAlert($request, $existingUser, 'Terdeteksi '.RateLimiter::attempts($emailKey)."x percobaan sandi salah ke akun Administrator ({$existingUser->email}) dari IP {$request->ip()}.");
            }

            $suffix = $remaining > 0 && $remaining <= 2
                ? " (Sisa {$remaining} percobaan sebelum akses dikunci sementara.)"
                : '';

            return back()->withErrors([
                'email' => 'Email atau kata sandi salah. Periksa kembali data masuk Anda.'.$suffix,
            ])->onlyInput('email');
        }

        $credentials = [
            'email' => $email,
            'password' => $validated['password'],
        ];

        if (! Auth::attempt($credentials, $request->boolean('remember'))) {
            RateLimiter::hit($throttleKey, self::LOCKOUT_SECONDS);
            RateLimiter::hit($emailKey, self::EMAIL_LOCKOUT_SECONDS);

            return back()->withErrors([
                'password' => 'Gagal memverifikasi kata sandi akun.',
            ])->onlyInput('email');
        }

        /** @var User $user */
        $user = Auth::user();
        if (! $user->is_active) {
            $role = $user->userRole()->value;
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            RateLimiter::hit($throttleKey, self::LOCKOUT_SECONDS);
            RateLimiter::hit($emailKey, self::EMAIL_LOCKOUT_SECONDS);
            $this->recordAudit($request, $user->id, $email, $role, 'inactive_blocked', 'Login ditolak karena akun nonaktif');

            return back()->withErrors([
                'email' => 'Akun ini sedang dinonaktifkan. Hubungi Administrator.',
            ])->onlyInput('email');
        }

        // Mode aplikasi NOT di APK lama hanya untuk Owner dan Karyawan. Administrator yang datang dari
        // alamat itu tidak dimasukkan, agar tidak tertahan di halaman "Akses ditolak".
        // APK baru membuka website utuh mulai dari Beranda, jadi Administrator masuk seperti di website.
        $intendedUrl = $request->session()->get('url.intended');
        $fromNotApp = is_string($intendedUrl) && $this->isNotAppUrl($request, $intendedUrl);
        if ($fromNotApp && ! $user->hasAnyRole(UserRole::Owner, UserRole::Karyawan)) {
            $role = $user->userRole()->value;
            // Hanya perangkat ini; sesi Administrator di perangkat lain tetap berjalan.
            Auth::logoutCurrentDevice();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            // Kata sandinya benar, jadi tidak dihitung sebagai percobaan gagal.
            RateLimiter::clear($throttleKey);
            RateLimiter::clear($emailKey);
            // Login berikutnya di HP ini, misalnya oleh Owner atau Karyawan, tetap kembali ke aplikasi.
            $request->session()->put('url.intended', url('/not-app'));
            $this->recordAudit($request, $user->id, $email, $role, 'not_app_blocked', 'Administrator mencoba masuk lewat aplikasi HP NOT Junso');

            return back()->withErrors([
                'email' => 'Aplikasi NOT Junso versi lama hanya untuk Owner dan Karyawan. Pasang versi terbaru aplikasi atau buka lewat website.',
            ])->onlyInput('email');
        }

        RateLimiter::clear($throttleKey);
        RateLimiter::clear($emailKey);
        $request->session()->regenerate();
        // Riwayat halaman akun sebelumnya di HP atau browser ini tidak boleh terbuka lagi lewat tombol Kembali.
        Inertia::clearHistory();

        $user->forceFill([
            'last_login_at' => now(),
            'last_login_ip' => $request->ip(),
        ])->save();

        $this->recordAudit($request, $user->id, $user->email, $user->userRole()->value, 'login_success', 'Login terverifikasi CAPTCHA');

        // Login dari aplikasi HP NOT Junso: kembali ke halaman NOT, bukan ke beranda CRM.
        $intended = $request->session()->pull('url.intended');
        if (is_string($intended) && $user->hasAnyRole(UserRole::Owner, UserRole::Karyawan) && $this->isNotAppUrl($request, $intended)) {
            return redirect($intended);
        }
        // Dari halaman Izinkan connector Claude: kembali ke sana supaya Claude bisa tersambung.
        if (is_string($intended) && $this->isStudioOauthUrl($request, $intended)) {
            return redirect($intended);
        }
        // Dari halaman unduh aplikasi: kembali ke halaman itu untuk semua peran.
        if (is_string($intended) && $this->isAppDownloadUrl($request, $intended)) {
            return redirect('/unduh-aplikasi');
        }

        return redirect($user->userRole()->homePath());
    }

    private function isStudioOauthUrl(Request $request, string $url): bool
    {
        $parts = parse_url($url);
        if ($parts === false || (isset($parts['host']) && $parts['host'] !== $request->getHost())) {
            return false;
        }

        return ($parts['path'] ?? '') === '/studio/oauth/authorize';
    }

    private function isAppDownloadUrl(Request $request, string $url): bool
    {
        $parts = parse_url($url);
        if ($parts === false || (isset($parts['host']) && $parts['host'] !== $request->getHost())) {
            return false;
        }

        return ($parts['path'] ?? '') === '/unduh-aplikasi';
    }

    /** Alamat aplikasi HP NOT Junso di situs ini sendiri: /not-app atau /tasks?app=not. */
    private function isNotAppUrl(Request $request, string $url): bool
    {
        $parts = parse_url($url);
        if ($parts === false || (isset($parts['host']) && $parts['host'] !== $request->getHost())) {
            return false;
        }
        parse_str($parts['query'] ?? '', $query);
        $path = $parts['path'] ?? '';

        return $path === '/not-app' || ($path === '/tasks' && ($query['app'] ?? null) === 'not');
    }

    public function logout(Request $request): RedirectResponse
    {
        /** @var User|null $user */
        $user = Auth::user();
        if ($user !== null) {
            $this->recordAudit($request, $user->id, $user->email, $user->userRole()->value, 'logout', 'Logout manual');
        }

        // Hanya perangkat ini yang keluar. Perangkat lain tetap masuk, jadi tidak perlu login ulang di sana.
        // Mengeluarkan semua perangkat tersedia di Profil Akun.
        Auth::logoutCurrentDevice();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        Inertia::clearHistory();
        if ($request->boolean('not_app')) {
            // Keluar dari aplikasi HP NOT Junso: login berikutnya kembali ke aplikasi.
            $request->session()->put('url.intended', url('/not-app'));
        }

        return redirect()->route('login');
    }

    private function throttleKey(string $email, string $ip): string
    {
        return 'login:'.Str::transliterate($email).'|'.$ip;
    }

    private function emailThrottleKey(string $email): string
    {
        return 'login-email:'.Str::transliterate($email);
    }

    private function raiseAdminLoginAlert(Request $request, User $adminUser, string $detail): void
    {
        $now = now();
        $alert = SystemAlert::query()->firstOrNew([
            'code' => 'admin_login_bruteforce',
            'status' => SystemAlert::STATUS_OPEN,
        ]);

        $alert->fill([
            'severity' => SystemAlert::SEVERITY_CRITICAL,
            'title' => 'Percobaan Login Mencurigakan ke Akun Administrator',
            'message' => $detail,
            'action_hint' => 'Periksa tab Audit Login di menu Akun Tim dan segera ganti kata sandi Admin jika bukan aktivitas Anda.',
            'action_url' => '/users',
            'occurrences' => ($alert->exists ? (int) $alert->occurrences : 0) + 1,
            'context' => [
                'email' => $adminUser->email,
                'ip' => $request->ip(),
            ],
            'first_occurred_at' => $alert->first_occurred_at ?? $now,
            'last_occurred_at' => $now,
        ]);
        $alert->save();

        app(ActivityService::class)->record(
            actor: null,
            module: 'Keamanan Admin',
            message: $detail,
            link: '/users',
            targetRole: UserRole::Administrator,
            action: 'admin.login.alert',
        );
    }

    private function recordAudit(
        Request $request,
        ?int $userId,
        string $email,
        ?string $role,
        string $event,
        string $note,
    ): void {
        LoginAuditLog::query()->create([
            'user_id' => $userId,
            'email' => Str::limit($email, 150, ''),
            'role' => $role,
            'event' => $event,
            'ip_address' => $request->ip(),
            'user_agent' => Str::limit((string) $request->userAgent(), 250, ''),
            'note' => $note,
            'created_at' => now(),
        ]);
    }
}
