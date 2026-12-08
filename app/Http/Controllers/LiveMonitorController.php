<?php

namespace App\Http\Controllers;

use App\Models\LiveSchedule;
use App\Models\User;
use App\Services\LiveMonitorService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * Pantauan LIVE: data terbaru dari sinkron otomatis TikTok (polling semua peran)
 * dan jadwal LIVE sebagai rencana + pengingat. Tidak ada input angka manual.
 */
class LiveMonitorController extends Controller
{
    private const URL_RULE = ['nullable', 'string', 'max:500', 'url:http,https'];

    public function show(Request $request, LiveMonitorService $monitor): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return response()->json($monitor->dashboard($user->canViewFinancialReports()));
    }

    public function storeSchedule(Request $request, LiveMonitorService $monitor): RedirectResponse
    {
        $data = $request->validate([
            'host_name' => ['required', 'string', 'max:120'],
            'title' => ['nullable', 'string', 'max:180'],
            'live_url' => self::URL_RULE,
            'platform' => ['nullable', Rule::in(['tiktok', 'shopee', 'instagram'])],
            'scheduled_at' => ['required', 'date'],
            'planned_minutes' => ['nullable', 'integer', 'min:10', 'max:720'],
        ]);

        // Input jam dari form = WIB.
        $at = Carbon::parse((string) $data['scheduled_at'], LiveMonitorService::TZ);
        if ($at->lt(now()->subMinutes(5))) {
            return back()->withErrors(['scheduled_at' => 'Jam LIVE sudah lewat. Pilih jam yang akan datang.']);
        }

        $schedule = $monitor->schedule($this->user($request), [...$data, 'scheduled_at' => $at]);
        $request->attributes->set('activity_skip', true);

        return back()->with('success', "LIVE {$schedule->host_name} dijadwalkan pukul ".$at->format('H.i').' WIB. Tim sudah diberi tahu.');
    }

    public function cancelSchedule(Request $request, LiveSchedule $liveSchedule, LiveMonitorService $monitor): RedirectResponse
    {
        abort_unless($liveSchedule->status === 'scheduled', 422, 'Jadwal ini sudah tidak bisa dibatalkan.');

        $monitor->cancelSchedule($liveSchedule, $this->user($request));
        $request->attributes->set('activity_skip', true);

        return back()->with('success', 'Jadwal LIVE dibatalkan.');
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
