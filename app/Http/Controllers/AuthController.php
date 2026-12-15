<?php

namespace App\Http\Controllers;

use App\Models\LoginAuditLog;
use App\Models\User;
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

        if (RateLimiter::tooManyAttempts($throttleKey, self::MAX_ATTEMPTS)) {
            $seconds = RateLimiter::availableIn($throttleKey);
            $this->recordAudit($request, null, $email, null, 'locked_out', "Terkunci {$seconds} detik");

            return back()->withErrors([
                'email' => "Terlalu banyak percobaan login gagal. Coba lagi dalam {$seconds} detik.",
            ])->onlyInput('email');
        }

        if (! $captcha->verifyAndConsume($request->session(), $validated['captcha'], $validated['captcha_id'] ?? null)) {
            RateLimiter::hit($throttleKey, self::LOCKOUT_SECONDS);
            $this->recordAudit($request, null, $email, null, 'captcha_failed', 'Kode CAPTCHA salah atau kedaluwarsa');

            return back()->withErrors([
                'captcha' => 'Kode CAPTCHA salah atau sudah kedaluwarsa. Gambar sudah diganti otomatis, ketik kode yang baru.',
            ])->onlyInput('email');
        }

        $existingUser = User::query()->where('email', $email)->first();

        if ($existingUser === null) {
            RateLimiter::hit($throttleKey, self::LOCKOUT_SECONDS);
            $remaining = RateLimiter::retriesLeft($throttleKey, self::MAX_ATTEMPTS);
            $this->recordAudit($request, null, $email, null, 'login_failed', 'Email tidak terdaftar');

            $suffix = $remaining > 0 && $remaining <= 2
                ? " (Sisa {$remaining} percobaan sebelum akun dikunci sementara.)"
                : '';

            return back()->withErrors([
                'email' => 'Email belum terdaftar di sistem. Periksa kembali penulisan email Anda.'.$suffix,
            ])->onlyInput('email');
        }

        if (! Hash::check($validated['password'], (string) $existingUser->password)) {
            RateLimiter::hit($throttleKey, self::LOCKOUT_SECONDS);
            $remaining = RateLimiter::retriesLeft($throttleKey, self::MAX_ATTEMPTS);
            $this->recordAudit($request, $existingUser->id, $email, $existingUser->userRole()->value, 'login_failed', 'Kata sandi salah');

            $suffix = $remaining > 0 && $remaining <= 2
                ? " (Sisa {$remaining} percobaan sebelum akun dikunci sementara.)"
                : '';

            return back()->withErrors([
                'password' => 'Kata sandi salah. Silakan cek kembali kata sandi Anda.'.$suffix,
            ])->onlyInput('email');
        }

        $credentials = [
            'email' => $email,
            'password' => $validated['password'],
        ];

        if (! Auth::attempt($credentials, $request->boolean('remember'))) {
            RateLimiter::hit($throttleKey, self::LOCKOUT_SECONDS);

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
            $this->recordAudit($request, $user->id, $email, $role, 'inactive_blocked', 'Login ditolak karena akun nonaktif');

            return back()->withErrors([
                'email' => 'Akun ini sedang dinonaktifkan. Hubungi Administrator.',
            ])->onlyInput('email');
        }

        RateLimiter::clear($throttleKey);
        $request->session()->regenerate();

        $user->forceFill([
            'last_login_at' => now(),
            'last_login_ip' => $request->ip(),
        ])->save();

        $this->recordAudit($request, $user->id, $user->email, $user->userRole()->value, 'login_success', 'Login terverifikasi CAPTCHA');

        return redirect($user->userRole()->homePath());
    }

    public function logout(Request $request): RedirectResponse
    {
        /** @var User|null $user */
        $user = Auth::user();
        if ($user !== null) {
            $this->recordAudit($request, $user->id, $user->email, $user->userRole()->value, 'logout', 'Logout manual');
        }

        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }

    private function throttleKey(string $email, string $ip): string
    {
        return 'login:'.Str::transliterate($email).'|'.$ip;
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
