<?php

namespace App\Http\Middleware;

use App\Models\StudioClaudeKey;
use Illuminate\Http\Request;
use Inertia\Middleware;

/**
 * Inertia khusus Studio Editor AI: tampilan dan file sendiri, dengan data bersama yang ringan.
 * Hitungan menu, notifikasi, dan asisten CRM tidak dihitung ulang di setiap simpan atau buka proyek.
 */
class HandleStudioInertia extends Middleware
{
    protected $rootView = 'studio';

    /**
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $user = $request->user();

        return [
            ...parent::share($request),
            'auth' => [
                'user' => $user === null ? null : [
                    'name' => (string) $user->name,
                    'role' => $user->userRole()->value,
                    'home' => $user->userRole()->homePath(),
                ],
            ],
            // Status sambungan Claude untuk pemberitahuan wajib sambung di semua halaman Studio.
            'claude' => fn () => $user === null ? null : [
                'status' => StudioClaudeKey::status($user),
                'required' => (bool) config('services.studio.require_claude'),
            ],
            // Upload Konten ada di aplikasi yang sama, jadi alamatnya cukup dari akar situs ini.
            'crmUrl' => '',
            'flash' => [
                'error' => fn () => $request->session()->get('error'),
            ],
        ];
    }
}
