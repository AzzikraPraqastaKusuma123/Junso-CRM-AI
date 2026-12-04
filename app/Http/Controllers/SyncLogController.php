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
        $webOverview = $sync->getWebBridgeOverview();

        return Inertia::render('sync-logs/index', [
            'logs' => $logs,
            'channels' => Channel::query()->get(['id', 'name']),
            'syncSummary' => [
                'success_24h' => SyncLog::query()->where('created_at', '>=', $since24h)->where('status', 'success')->count(),
                'failed_24h' => SyncLog::query()->where('created_at', '>=', $since24h)->where('status', 'failed')->count(),
                'web_source_url' => $webOverview['source_url'],
                'web_last_synced_at' => $webOverview['last_synced_at'],
            ],
            'filters' => [
                'channel_id' => $channelId,
                'status' => $status,
                'direction' => $direction,
                'search' => $search,
            ],
        ]);
    }
}
