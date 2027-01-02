<?php

namespace App\Http\Controllers;

use App\Models\Channel;
use App\Models\SyncLog;
use App\Services\OmnichannelSyncService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class SyncLogController extends Controller
{
    public function index(Request $request, OmnichannelSyncService $sync): Response
    {
        $channelId = $request->query('channel_id', 'all');
        $status = (string) $request->query('status', 'all');
        $direction = (string) $request->query('direction', 'all');
        $search = trim((string) $request->query('search', ''));

        $logs = SyncLog::query()
            ->with('channel:id,code,name')
            ->when($channelId !== 'all', fn ($q) => $q->where('channel_id', (int) $channelId))
            ->when($status !== 'all', fn ($q) => $q->where('status', $status))
            ->when($direction !== 'all', fn ($q) => $q->where('direction', $direction))
            ->when($search !== '', function ($q) use ($search): void {
                $q->where(function ($sub) use ($search): void {
                    $sub->where('topic', 'like', "%{$search}%")
                        ->orWhere('external_id', 'like', "%{$search}%")
                        ->orWhere('message', 'like', "%{$search}%")
                        ->orWhereHas('channel', fn ($ch) => $ch->where('name', 'like', "%{$search}%"));
                });
            })
            ->latest('id')
            ->paginate(25)
            ->withQueryString()
            ->through(fn (SyncLog $log): array => [
                'id' => $log->id,
                'channel_name' => $log->channel?->name ?? 'System',
                'direction' => $log->direction,
                'topic' => $log->topic,
                'external_id' => $log->external_id,
                'status' => $log->status,
                'message' => $log->message,
                'payload' => $log->payload,
                'created_at' => $log->created_at?->toIso8601String(),
            ]);

        $since24h = now()->subDay();
        $since48h = now()->subHours(48);
        $webOverview = $sync->getWebBridgeOverview();

        // Ringkasan error berulang 48 jam terakhir agar 1 gangguan yang terjadi ratusan kali
        // langsung terbaca dalam satu baris ringkas. Pakai SUBSTR agar kompatibel MySQL dan SQLite.
        $repeatedFailures = SyncLog::query()
            ->selectRaw("channel_id, topic, SUBSTR(COALESCE(message, ''), 1, 180) as short_msg, COUNT(*) as total, MAX(created_at) as last_at")
            ->where('status', 'failed')
            ->where('created_at', '>=', $since48h)
            ->groupByRaw("channel_id, topic, SUBSTR(COALESCE(message, ''), 1, 180)")
            ->orderByDesc('total')
            ->limit(5)
            ->get();

        $channelNames = Channel::query()->pluck('name', 'id');
        $groupedFailures = $repeatedFailures->map(fn ($row): array => [
            'channel_id' => $row->channel_id ? (int) $row->channel_id : null,
            'channel_name' => $row->channel_id ? (string) ($channelNames[$row->channel_id] ?? 'System') : 'System',
            'topic' => (string) $row->topic,
            'message' => (string) $row->short_msg,
            'count' => (int) $row->total,
            'last_at' => $row->last_at ? (string) $row->last_at : null,
        ])->values()->all();

        return Inertia::render('sync-logs/index', [
            'logs' => $logs,
            'channels' => Channel::query()->get(['id', 'code', 'name']),
            'syncSummary' => [
                'success_24h' => SyncLog::query()->where('created_at', '>=', $since24h)->where('status', 'success')->count(),
                'failed_24h' => SyncLog::query()->where('created_at', '>=', $since24h)->where('status', 'failed')->count(),
                'web_source_url' => $webOverview['source_url'],
                'web_last_synced_at' => $webOverview['last_synced_at'],
            ],
            'repeatedFailures' => $groupedFailures,
            'filters' => [
                'channel_id' => $channelId,
                'status' => $status,
                'direction' => $direction,
                'search' => $search,
            ],
        ]);
    }
}
