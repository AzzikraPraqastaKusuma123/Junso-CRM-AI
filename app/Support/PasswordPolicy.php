<?php

namespace App\Support;

use App\Enums\UserRole;
use App\Models\User;
use Closure;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;

/**
 * Standar kekuatan kata sandi per peran pengguna.
 * Administrator wajib memakai sandi lebih panjang dan kompleks (12+ karakter, huruf besar/kecil, angka, simbol)
 * serta bebas dari pola mudah ditebak, identitas akun, atau sandi sebelumnya.
 */
class PasswordPolicy
{
    public const ADMIN_MIN_LENGTH = 12;

    public const STAFF_MIN_LENGTH = 8;

    /** @var list<string> */
    private const BLOCKED_COMMON = [
        'password',
        'password1',
        'password123',
        'admin123',
        'admin1234',
        'admin12345',
        'administrator',
        'junso123',
        'junso1234',
        'junso2026',
        'qwerty123',
        'qwerty1234',
        '12345678',
        '123456789',
        '1234567890',
        'rahasia123',
        'welcome123',
        'letmein123',
        'abc12345',
    ];

    /**
     * Aturan validasi kata sandi lengkap sesuai peran akun target.
     *
     * @return list<mixed>
     */
    public static function rulesFor(
        UserRole $role,
        ?string $name = null,
        ?string $email = null,
        ?User $existingUser = null,
        bool $confirmed = true,
    ): array {
        $min = $role === UserRole::Administrator ? self::ADMIN_MIN_LENGTH : self::STAFF_MIN_LENGTH;

        $strength = $role === UserRole::Administrator
            ? Password::min($min)->letters()->mixedCase()->numbers()->symbols()
            : Password::min($min)->letters()->numbers();

        $rules = [
            'required',
            'string',
            $strength,
            static function (string $attribute, mixed $value, Closure $fail) use ($role, $name, $email, $existingUser): void {
                $plain = (string) $value;
                $lower = mb_strtolower($plain);

                if (in_array($lower, self::BLOCKED_COMMON, true)) {
                    $fail('Kata sandi terlalu umum dan mudah ditebak. Gunakan kombinasi yang lebih unik.');

                    return;
                }

                if ($role === UserRole::Administrator) {
                    $tokens = [];
                    if ($email !== null && $email !== '') {
                        $localPart = explode('@', mb_strtolower(trim($email)))[0] ?? '';
                        foreach (preg_split('/[^a-z0-9]+/i', $localPart) ?: [] as $part) {
                            if (mb_strlen($part) >= 4) {
                                $tokens[] = mb_strtolower($part);
                            }
                        }
                    }
                    if ($name !== null && $name !== '') {
                        foreach (preg_split('/\s+/u', trim($name)) ?: [] as $part) {
                            if (mb_strlen($part) >= 4) {
                                $tokens[] = mb_strtolower($part);
                            }
                        }
                    }

                    foreach (array_unique($tokens) as $token) {
                        if (str_contains($lower, $token)) {
                            $fail('Kata sandi Administrator tidak boleh mengandung nama atau bagian email akun.');

                            return;
                        }
                    }
                }

                if ($existingUser !== null && Hash::check($plain, (string) $existingUser->password)) {
                    $fail('Kata sandi baru harus berbeda dari kata sandi sebelumnya.');
                }
            },
        ];

        if ($confirmed) {
            $rules[] = 'confirmed';
        }

        return $rules;
    }

    /**
     * Penilaian kesehatan kata sandi & keamanan akun berdasarkan metadata (tanpa membuka hash).
     *
     * @return array{score: int, label: string, needs_rotation: bool, warnings: list<string>}
     */
    public static function analyzeAccountMetadata(User $user): array
    {
        $warnings = [];
        $score = 100;
        $role = $user->userRole();
        $rawHash = (string) $user->getRawOriginal('password');

        if (! str_starts_with($rawHash, '$2y$12$') && ! str_starts_with($rawHash, '$argon2')) {
            $warnings[] = 'Hash sandi belum memakai biaya bcrypt terbaru ($2y$12$).';
            $score -= 20;
        }

        if ($user->password_changed_at === null) {
            $warnings[] = 'Belum pernah mengganti sandi awal sejak akun dibuat.';
            $score -= ($role === UserRole::Administrator ? 35 : 25);
        } elseif ($user->password_changed_at->lt(now()->subDays(90))) {
            $warnings[] = 'Sandi berusia lebih dari 90 hari; disarankan rotasi berkala.';
            $score -= 15;
        }

        if ($role === UserRole::Administrator && $user->last_login_at === null) {
            $warnings[] = 'Akun Administrator belum pernah tercatat login.';
            $score -= 10;
        }

        $score = max(0, min(100, $score));
        $label = match (true) {
            $score >= 85 => 'Kuat',
            $score >= 65 => 'Perlu Perhatian',
            default => 'Berisiko',
        };

        return [
            'score' => $score,
            'label' => $label,
            'needs_rotation' => $user->password_changed_at === null || $user->password_changed_at->lt(now()->subDays(90)),
            'warnings' => $warnings,
        ];
    }

    /**
     * Cek apakah hash akun masih cocok dengan kata sandi lemah/umum bawaan (hanya dijalankan saat audit Admin).
     */
    public static function usesWeakCommonPassword(User $user): bool
    {
        $hash = (string) $user->getRawOriginal('password');
        if ($hash === '') {
            return false;
        }

        $candidates = array_unique(array_merge(self::BLOCKED_COMMON, [
            'Password',
            '123456',
            'junso',
        ]));

        foreach ($candidates as $weak) {
            if (Hash::check($weak, $hash)) {
                return true;
            }
        }

        return false;
    }

    public static function hashAlgorithmLabel(User $user): string
    {
        $hash = (string) $user->getRawOriginal('password');
        if (preg_match('/^\$2[aby]\$(\d{2})\$/', $hash, $m) === 1) {
            return 'Bcrypt (cost '.((int) $m[1]).')';
        }
        if (str_starts_with($hash, '$argon2id$')) {
            return 'Argon2id';
        }
        if (str_starts_with($hash, '$argon2i$')) {
            return 'Argon2i';
        }

        return 'Hash lain';
    }
}
