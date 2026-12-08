<?php

namespace App\Http\Controllers;

use App\Enums\UserRole;
use App\Models\LoginAuditLog;
use App\Models\PasswordHelpRequest;
use App\Models\User;
use App\Services\ActivityService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * "Lupa kata sandi? Hubungi Admin" dari halaman login.
 *
 * Tidak ada reset otomatis lewat email: permintaan masuk ke Administrator,
 * lalu Admin mereset sandi dari halaman Akun Tim. Jawaban ke pengunjung selalu
 * sama, sehingga halaman login tidak membocorkan email mana yang terdaftar.
 */
class PasswordHelpController extends Controller
{
    public const SENT_MESSAGE = 'Permintaan terkirim ke Administrator. Jika email terdaftar, Admin akan mereset kata sandi Anda dan memberi tahu sandi barunya.';

    public function store(Request $request, ActivityService $activity): RedirectResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email', 'max:150'],
            'contact' => ['nullable', 'string', 'max:120'],
            'message' => ['nullable', 'string', 'max:500'],
            // Kolom jebakan bot: manusia tidak melihat dan tidak mengisinya.
            'website' => ['nullable', 'max:0'],
        ], [
            'email.required' => 'Isi email akun Anda.',
            'email.email' => 'Format email tidak valid.',
            'website.max' => 'Permintaan ditolak.',
        ]);

        $email = mb_strtolower(trim($validated['email']));
        $user = User::query()->whereRaw('LOWER(email) = ?', [$email])->first();

        // Satu permintaan aktif per email: permintaan ulang hanya memperbarui pesannya.
        $existing = PasswordHelpRequest::query()->where('email', $email)->where('status', 'pending')->first();

        if ($existing !== null) {
            $existing->update(array_filter([
                'contact' => $validated['contact'] ?? null,
                'message' => $validated['message'] ?? null,
                'ip_address' => $request->ip(),
            ], fn ($v) => $v !== null && $v !== ''));
            $existing->touch();
        } else {
            PasswordHelpRequest::query()->create([
                'email' => $email,
                'user_id' => $user?->id,
                'contact' => $validated['contact'] ?? null,
                'message' => $validated['message'] ?? null,
                'ip_address' => $request->ip(),
            ]);

            $who = $user !== null ? "{$user->name} ({$email})" : "{$email} (email tidak terdaftar)";
            $activity->record(
                actor: null,
                module: 'Akun Tim',
                message: "Permintaan lupa kata sandi dari {$who}",
                link: '/users#lupa-sandi',
                targetRole: UserRole::Administrator,
                action: 'password_help.requested',
            );
        }

        LoginAuditLog::query()->create([
            'user_id' => $user?->id,
            'email' => Str::limit($email, 150, ''),
            'role' => $user?->userRole()->value,
            'event' => 'password_help_requested',
            'ip_address' => $request->ip(),
            'user_agent' => Str::limit((string) $request->userAgent(), 250, ''),
            'note' => 'Minta bantuan reset sandi ke Administrator',
            'created_at' => now(),
        ]);

        return back()->with('success', self::SENT_MESSAGE);
    }

    /** Admin menandai permintaan selesai (mis. sudah dihubungi lewat WhatsApp). */
    public function resolve(Request $request, PasswordHelpRequest $passwordHelpRequest): RedirectResponse
    {
        $passwordHelpRequest->update([
            'status' => 'resolved',
            'resolved_by' => $request->user()->id,
            'resolved_at' => now(),
        ]);

        return back()->with('success', 'Permintaan lupa sandi ditandai selesai.');
    }
}
