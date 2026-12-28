<?php

namespace App\Http\Controllers;

use App\Enums\UserRole;
use App\Models\ActivityEvent;
use App\Models\AssistantBriefing;
use App\Models\DailyTask;
use App\Models\DailyTaskMessage;
use App\Models\LiveSession;
use App\Models\SystemAlert;
use App\Models\User;
use App\Models\WaGroupMessage;
use App\Services\AndroidApp\AndroidAppReleaseService;
use App\Services\WaGroupStaff;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Satu titik detak real-time super ringan untuk seluruh browser dan aplikasi Android:
 * - build_version: deteksi deploy baru seketika agar tampilan langsung ikut terbarui.
 * - latest_not_msg_id / latest_task_id: chat NOT, Grup Junso, Asisten Junso (LIVE dan konten), Masalah Teknis.
 * - latest_activity_id: kabar lonceng semua modul (pesanan, CS pembeli, stok, affiliate, AI).
 * - latest_alert_id / latest_wa_msg_id / latest_briefing_at: alert sistem, Bot Grup WA, dan briefing AI.
 * - apk_version_code: deteksi versi APK baru agar HP tim langsung menawarkan update.
 */
class LivePulseController extends Controller
{
    public function __invoke(Request $request, AndroidAppReleaseService $androidReleases): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $role = $user->userRole();
        $canSeeAlerts = in_array($role, [UserRole::Owner, UserRole::Administrator], true);
        $canSeeWa = $canSeeAlerts || WaGroupStaff::isCs($user);

        $latestNotMsgId = 0;
        $latestTaskId = 0;
        $latestActivityId = 0;
        $latestAlertId = 0;
        $latestWaMsgId = 0;
        $latestBriefingAt = null;
        $activeLiveCount = 0;
        $apkVersionCode = 0;

        // Gabungkan 4 agregat utama dalam 1 query agar tidak membebani koneksi database.
        try {
            $row = DB::selectOne(
                'SELECT
                    (SELECT MAX(id) FROM daily_task_messages) AS max_not_msg_id,
                    (SELECT MAX(id) FROM daily_tasks) AS max_task_id,
                    (SELECT MAX(id) FROM activity_events) AS max_activity_id,
                    (SELECT COUNT(*) FROM live_sessions WHERE is_live = 1) AS active_live_count'
            );
            $latestNotMsgId = (int) ($row->max_not_msg_id ?? 0);
            $latestTaskId = (int) ($row->max_task_id ?? 0);
            $latestActivityId = (int) ($row->max_activity_id ?? 0);
            $activeLiveCount = (int) ($row->active_live_count ?? 0);
        } catch (Throwable) {
            try {
                $latestNotMsgId = (int) DailyTaskMessage::query()->max('id');
                $latestTaskId = (int) DailyTask::query()->max('id');
            } catch (Throwable) {
            }
            try {
                $latestActivityId = (int) ActivityEvent::query()->max('id');
            } catch (Throwable) {
            }
            try {
                $activeLiveCount = (int) LiveSession::query()->where('is_live', true)->count();
            } catch (Throwable) {
            }
        }

        if ($canSeeAlerts) {
            try {
                $latestAlertId = (int) SystemAlert::query()->where('status', SystemAlert::STATUS_OPEN)->max('id');
            } catch (Throwable) {
            }
        }

        if ($canSeeWa) {
            try {
                $latestWaMsgId = (int) WaGroupMessage::query()->max('id');
            } catch (Throwable) {
            }
        }

        try {
            $briefing = AssistantBriefing::query()
                ->where('role', $role->value)
                ->orderByDesc('updated_at')
                ->first(['updated_at']);
            $latestBriefingAt = $briefing?->updated_at?->toIso8601String();
        } catch (Throwable) {
        }

        try {
            $meta = $androidReleases->latest(AndroidAppReleaseService::DEFAULT_PACKAGE);
            $apkVersionCode = (int) ($meta['version_code'] ?? 0);
        } catch (Throwable) {
        }

        return response()->json([
            'build_version' => self::buildVersion(),
            'latest_not_msg_id' => $latestNotMsgId,
            'latest_task_id' => $latestTaskId,
            'latest_activity_id' => $latestActivityId,
            'latest_alert_id' => $latestAlertId,
            'latest_wa_msg_id' => $latestWaMsgId,
            'latest_briefing_at' => $latestBriefingAt,
            'active_live_count' => $activeLiveCount,
            'apk_version_code' => $apkVersionCode,
        ])->header('Cache-Control', 'no-store, private');
    }

    public static function buildVersion(): string
    {
        $parts = [];
        foreach ([public_path('build/manifest.json'), public_path('sw.js')] as $path) {
            if (is_file($path)) {
                $parts[] = (string) @filemtime($path).':'.(string) @filesize($path);
            }
        }

        return substr(md5(implode('|', $parts) ?: 'dev'), 0, 12);
    }
}
