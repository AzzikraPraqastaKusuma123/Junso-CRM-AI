<?php

namespace App\Http\Controllers\Agents;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Services\DataReminderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Pengingat isi data untuk Beranda Owner dan Karyawan. */
class DataReminderController extends Controller
{
    public function __invoke(Request $request, DataReminderService $reminders): JsonResponse
    {
        $user = $request->user();
        abort_unless($user !== null && $user->is_active && in_array($user->userRole(), [UserRole::Owner, UserRole::Karyawan], true), 403);

        return response()->json(['items' => $reminders->items()]);
    }
}
