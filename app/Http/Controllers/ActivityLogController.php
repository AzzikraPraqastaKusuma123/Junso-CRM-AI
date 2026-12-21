<?php

namespace App\Http\Controllers;

use App\Services\ActivityService;
use App\Services\RecordHistoryService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Halaman Riwayat Aktivitas: siapa input data baru, siapa yang mengedit, dan siapa yang menghapus. */
class ActivityLogController extends Controller
{
    public function __construct(
        private ActivityService $activity,
        private RecordHistoryService $history,
    ) {}

    public function index(Request $request): Response
    {
        $user = $request->user();
        $tab = $request->query('tab') === 'data' ? 'data' : 'aktivitas';
        $str = fn (string $key): string => is_scalar($request->query($key)) ? (string) $request->query($key) : '';

        $filters = [
            'q' => $str('q'),
            'module' => $str('module'),
            'actor_id' => $str('actor_id'),
            'kind' => $str('kind'),
            'type' => $str('type'),
            'event' => $str('event'),
            'from' => $str('from'),
            'to' => $str('to'),
        ];

        // Daftar orang dipakai di kedua tab.
        $activityData = $this->activity->paginatedLog($user, $tab === 'aktivitas' ? $filters : [], $tab === 'aktivitas' ? 30 : 1);

        $props = [
            'tab' => $tab,
            'filters' => $filters,
            'modules' => $activityData['modules'],
            'actors' => $activityData['actors'],
            'events' => $tab === 'aktivitas' ? $activityData['events'] : null,
            'records' => null,
            'recordTypes' => [],
        ];

        if ($tab === 'data') {
            $recordData = $this->history->paginated($user, $filters);
            $props['records'] = $recordData['records'];
            $props['recordTypes'] = $recordData['types'];
        }

        return Inertia::render('activity/index', $props);
    }
}
