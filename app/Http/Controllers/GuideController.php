<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Pusat Panduan: mencatat bahwa penjelasan otomatis sudah tampil untuk akun ini,
 * supaya login berikutnya tidak membukanya lagi. Panduan tetap bisa dibuka manual kapan saja.
 */
class GuideController extends Controller
{
    public function seen(Request $request): JsonResponse
    {
        $data = $request->validate([
            'welcome' => ['nullable', 'boolean'],
            'release' => ['nullable', 'string', 'max:40', 'regex:/^[0-9A-Za-z.\-]+$/'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $changes = [];
        if (($data['welcome'] ?? false) && $user->guide_welcome_at === null) {
            $changes['guide_welcome_at'] = now();
        }
        if (! empty($data['release'])) {
            $changes['guide_release_seen'] = $data['release'];
        }
        if ($changes !== []) {
            $user->forceFill($changes)->save();
        }

        return response()->json([
            'welcome' => $user->guide_welcome_at === null,
            'release_seen' => $user->guide_release_seen,
        ]);
    }
}
