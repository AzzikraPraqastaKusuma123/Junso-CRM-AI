<?php

namespace App\Http\Controllers;

use App\Enums\ChannelCode;
use App\Models\Channel;
use App\Models\SystemAlert;
use App\Services\Channels\ShopeeAdapter;
use App\Services\Channels\TikTokShopAdapter;
use App\Services\OmnichannelSyncService;
use App\Services\SystemAlertService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class SystemAlertController extends Controller
{
    public function index(Request $request, SystemAlertService $alerts): Response
    {
        $status = (string) $request->query('status', 'open');
        if (! in_array($status, ['open', 'resolved', 'all'], true)) {
            $status = 'open';
        }

        $severity = (string) $request->query('severity', 'all');
        if (! in_array($severity, ['all', 'critical', 'warning', 'info'], true)) {
            $severity = 'all';
        }

        $channelCode = (string) $request->query('channel', 'all');

        $query = SystemAlert::query()
            ->with(['channel:id,code,name', 'resolver:id,name'])
            ->when($status !== 'all', fn ($q) => $q->where('status', $status))
            ->when($severity !== 'all', fn ($q) => $q->where('severity', $severity))
            ->when($channelCode !== 'all', function ($q) use ($channelCode): void {
                if ($channelCode === 'system') {
                    $q->whereNull('channel_id');
                } else {
                    $q->whereHas('channel', fn ($cq) => $cq->where('code', $channelCode));
                }
            })
            ->orderByRaw("CASE status WHEN 'open' THEN 0 ELSE 1 END")
            ->orderByRaw("CASE severity WHEN 'critical' THEN 0 WHEN 'warning' THEN 1 ELSE 2 END")
            ->latest('last_occurred_at');

        $rows = $query->paginate(20)->withQueryString()->through(
            fn (SystemAlert $alert): array => $alerts->serializeAlert($alert)
        );

        $stats = [
            'open' => SystemAlert::query()->open()->count(),
            'critical' => SystemAlert::query()->open()->where('severity', SystemAlert::SEVERITY_CRITICAL)->count(),
            'warning' => SystemAlert::query()->open()->where('severity', SystemAlert::SEVERITY_WARNING)->count(),
            'resolved_7d' => SystemAlert::query()
                ->where('status', SystemAlert::STATUS_RESOLVED)
                ->where('resolved_at', '>=', now()->subDays(7))
                ->count(),
        ];

        $channels = Channel::query()->orderBy('id')->get(['id', 'code', 'name'])->map(fn (Channel $c): array => [
            'code' => $c->code->value,
            'name' => $c->name,
        ])->values()->all();

        return Inertia::render('admin/alerts', [
            'alerts' => $rows,
            'stats' => $stats,
            'channels' => $channels,
            'filters' => [
                'status' => $status,
                'severity' => $severity,
                'channel' => $channelCode,
            ],
        ]);
    }

    /**
     * Endpoint JSON ringan untuk polling real-time banner & lonceng Administrator (tiap 30 detik).
     */
    public function live(SystemAlertService $alerts): JsonResponse
    {
        return response()->json($alerts->summaryForAdmin(8));
    }

    public function resolve(Request $request, SystemAlert $systemAlert, SystemAlertService $alerts): RedirectResponse
    {
        $validated = $request->validate([
            'resolution_note' => ['nullable', 'string', 'max:255'],
        ]);

        $alerts->resolve($systemAlert, $request->user(), $validated['resolution_note'] ?? null);

        return back()->with('success', 'Alert gangguan ditandai selesai.');
    }

    public function resolveAll(Request $request, SystemAlertService $alerts): RedirectResponse
    {
        $count = $alerts->resolveAll($request->user());

        return back()->with('success', $count > 0 ? "{$count} alert aktif ditandai selesai." : 'Tidak ada alert aktif.');
    }

    /**
     * Uji kesehatan seluruh kanal aktif & token OAuth sekarang juga, lalu laporkan/pulihkan alert.
     */
    public function checkHealth(
        OmnichannelSyncService $sync,
        SystemAlertService $alerts,
        ShopeeAdapter $shopee,
        TikTokShopAdapter $tiktok,
    ): RedirectResponse {
        $sync->ensureDefaultChannels();
        $issues = 0;

        foreach (Channel::query()->where('is_active', true)->get() as $channel) {
            $alerts->checkTokenHealth($channel);

            $isLiveCandidate = match ($channel->code) {
                ChannelCode::WebJunso => true,
                ChannelCode::Shopee => $shopee->isConfigured($channel),
                ChannelCode::TikTok => $tiktok->isConfigured($channel),
            };

            if (! $isLiveCandidate) {
                continue;
            }

            $res = $sync->testConnection($channel);
            if (! $res['ok']) {
                $issues++;
            }
        }

        return back()->with(
            $issues === 0 ? 'success' : 'error',
            $issues === 0
                ? 'Pemeriksaan kesehatan API selesai: semua kanal aktif terhubung normal.'
                : "Pemeriksaan selesai: ditemukan {$issues} gangguan koneksi kanal. Lihat daftar alert di bawah."
        );
    }

    public function testNotification(Request $request, SystemAlertService $alerts): RedirectResponse
    {
        $res = $alerts->sendTestNotification($request->user());

        return back()->with($res['ok'] ? 'success' : 'error', $res['message']);
    }
}
