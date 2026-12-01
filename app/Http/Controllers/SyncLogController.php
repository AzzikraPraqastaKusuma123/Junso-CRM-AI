<?php

namespace App\Http\Controllers;

use App\Models\Channel;
use App\Models\SyncLog;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class SyncLogController extends Controller
{
    public function index(Request $request): Response
    {
        $channelId = $request->query('channel_id', 'all');
        $status = (string) $request->query('status', 'all');
        $direction = (string) $request->query('direction', 'all');

        $logs = SyncLog::query()
            ->with('channel:id,code,name')
            ->when($channelId !== 'all', fn ($q) => $q->where('channel_id', (int) $channelId))
            ->when($status !== 'all', fn ($q) => $q->where('status', $status))
            ->when($direction !== 'all', fn ($q) => $q->where('direction', $direction))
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

        return Inertia::render('sync-logs/index', [
            'logs' => $logs,
            'channels' => Channel::query()->get(['id', 'name']),
            'filters' => [
                'channel_id' => $channelId,
                'status' => $status,
                'direction' => $direction,
            ],
        ]);
    }
}
