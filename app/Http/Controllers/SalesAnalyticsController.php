<?php

namespace App\Http\Controllers;

use App\Enums\TaskPriority;
use App\Enums\TaskStatus;
use App\Enums\UserRole;
use App\Models\ContentPost;
use App\Models\DailyTask;
use App\Models\LiveSession;
use App\Models\MasterSku;
use App\Models\User;
use App\Services\MarketingImportService;
use App\Services\SalesAnalyticsService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Analisis Penjualan: pcs per produk & kanal, tren, proyeksi stok, serta
 * pencatatan sesi Live & konten video.
 *
 * Hak akses (route group owner,karyawan; Administrator tidak punya akses):
 * - Owner   : lihat semua termasuk rupiah (omzet, laba kotor, GMV, iklan, ROAS),
 *             kelola semua catatan, jadikan evaluasi sebagai Tugas (NOT).
 * - Karyawan: lihat pcs/order/penonton/stok tanpa rupiah, input & ubah catatan
 *             miliknya sendiri; nilai rupiah yang dikirim Karyawan diabaikan.
 */
class SalesAnalyticsController extends Controller
{
    private const PERIODS = ['7d' => 7, '30d' => 30, '90d' => 90];

    public function index(Request $request, SalesAnalyticsService $analytics): Response
    {
        /** @var User $user */
        $user = $request->user();
        $isOwner = $user->canViewFinancialReports();
        [$period, $start, $end] = $this->resolveRange($request);

        $data = $analytics->build($start, $end, $isOwner, $user->id, $isOwner);

        return Inertia::render('sales-analytics/index', [
            ...$data,
            'filters' => [
                'period' => $period,
                'from' => $data['range']['start'],
                'to' => $data['range']['end'],
                'tab' => in_array($request->query('tab'), ['produk', 'live', 'konten', 'evaluasi'], true) ? $request->query('tab') : 'produk',
            ],
            'canViewFinancials' => $isOwner,
            'canCreateTask' => $isOwner,
            'skuOptions' => MasterSku::query()
                ->where('is_sellable', true)
                ->where('is_active', true)
                ->orderBy('name')
                ->get(['id', 'sku', 'name'])
                ->map(fn (MasterSku $s): array => ['id' => $s->id, 'sku' => $s->sku, 'name' => $s->name])
                ->all(),
            'pillars' => ContentPost::PILLARS,
            'assignees' => $isOwner
                ? User::query()->where('role', UserRole::Karyawan->value)->orderBy('name')->get(['id', 'name'])->map(fn (User $u): array => ['id' => $u->id, 'name' => $u->name])->all()
                : [],
            'feeRatePct' => SalesAnalyticsService::PLATFORM_FEE_RATE * 100,
        ]);
    }

    public function storeLive(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $data = $this->validateLive($request);

        DB::transaction(function () use ($data, $user): void {
            $session = LiveSession::query()->create([
                ...$this->liveAttributes($data, $user, null),
                'created_by' => $user->id,
                'source' => 'manual',
            ]);
            $session->products()->sync($this->productSync($data));
        });

        return back()->with('success', 'Sesi Live tersimpan.');
    }

    public function updateLive(Request $request, LiveSession $liveSession): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $this->authorizeRecord($user, $liveSession->created_by);
        $data = $this->validateLive($request);

        DB::transaction(function () use ($data, $user, $liveSession): void {
            $liveSession->update($this->liveAttributes($data, $user, $liveSession));
            $liveSession->products()->sync($this->productSync($data));
        });

        return back()->with('success', 'Sesi Live diperbarui.');
    }

    public function destroyLive(Request $request, LiveSession $liveSession): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $this->authorizeRecord($user, $liveSession->created_by);
        $liveSession->delete();

        return back()->with('success', 'Sesi Live dihapus.');
    }

    public function storeContent(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $data = $this->validateContent($request);

        DB::transaction(function () use ($data, $user): void {
            $post = ContentPost::query()->create([
                ...$this->contentAttributes($data, $user, null),
                'created_by' => $user->id,
                'source' => 'manual',
            ]);
            $post->products()->sync($this->productSync($data));
        });

        return back()->with('success', 'Konten tersimpan.');
    }

    public function updateContent(Request $request, ContentPost $contentPost): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $this->authorizeRecord($user, $contentPost->created_by);
        $data = $this->validateContent($request);

        DB::transaction(function () use ($data, $user, $contentPost): void {
            $contentPost->update($this->contentAttributes($data, $user, $contentPost));
            $contentPost->products()->sync($this->productSync($data));
        });

        return back()->with('success', 'Konten diperbarui.');
    }

    public function destroyContent(Request $request, ContentPost $contentPost): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $this->authorizeRecord($user, $contentPost->created_by);
        $contentPost->delete();

        return back()->with('success', 'Konten dihapus.');
    }

    public function import(Request $request, MarketingImportService $importer): RedirectResponse
    {
        $validated = $request->validate([
            'type' => ['required', Rule::in(['live', 'content'])],
            'file' => ['required', 'file', 'max:5120', 'mimes:csv,txt'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $result = $importer->import($validated['type'], $request->file('file'), $user);

        $label = $validated['type'] === 'live' ? 'sesi Live' : 'konten';
        $message = "Impor {$label}: {$result['imported']} baris masuk, {$result['skipped']} dilewati (sudah ada).";

        if ($result['errors'] !== []) {
            return back()->with('error', $message.' Masalah: '.implode(' | ', array_slice($result['errors'], 0, 5)));
        }

        return back()->with('success', $message);
    }

    public function template(Request $request, string $type, MarketingImportService $importer): StreamedResponse
    {
        abort_unless(in_array($type, ['live', 'content'], true), 404);

        /** @var User $user */
        $user = $request->user();
        $rows = $importer->template($type, $user->canViewFinancialReports());

        return response()->streamDownload(function () use ($rows): void {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }
            fwrite($out, "\xEF\xBB\xBF");
            foreach ($rows as $row) {
                fputcsv($out, $row, ',', '"', '\\');
            }
            fclose($out);
        }, "template-{$type}-junso.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * Owner menjadikan satu poin evaluasi sebagai Tugas (NOT) untuk tim.
     */
    public function createTask(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:180'],
            'description' => ['nullable', 'string', 'max:2000'],
            'assigned_to' => ['nullable', 'integer', Rule::exists('users', 'id')->where('role', UserRole::Karyawan->value)],
            'area' => ['nullable', Rule::in(['produk', 'stok', 'live', 'konten'])],
        ]);

        /** @var User $user */
        $user = $request->user();

        DailyTask::query()->create([
            'created_by' => $user->id,
            'assigned_to' => $validated['assigned_to'] ?? null,
            'title' => $validated['title'],
            'description' => $validated['description'] ?? null,
            'category' => ($validated['area'] ?? null) === 'stok' ? 'cek_stok' : 'konten_live',
            'priority' => TaskPriority::High->value,
            'status' => TaskStatus::Pending->value,
            'task_date' => now(SalesAnalyticsService::TZ)->toDateString(),
            'source_path' => '/sales-analytics?tab=evaluasi',
            'source_label' => 'Analisis Penjualan',
        ]);

        return back()->with('success', 'Evaluasi dijadikan Tugas di menu NOT.');
    }

    /**
     * @return array{0: string, 1: Carbon, 2: Carbon}
     */
    private function resolveRange(Request $request): array
    {
        $period = (string) $request->query('period', '30d');
        $today = now(SalesAnalyticsService::TZ)->startOfDay();

        if ($period === 'custom') {
            try {
                $from = Carbon::parse((string) $request->query('from'), SalesAnalyticsService::TZ)->startOfDay();
                $to = Carbon::parse((string) $request->query('to'), SalesAnalyticsService::TZ)->startOfDay();
                if ($to->lessThan($from)) {
                    [$from, $to] = [$to, $from];
                }
                if ($from->diffInDays($to) > 366) {
                    $from = $to->copy()->subDays(366);
                }

                return ['custom', $from->utc(), $to->addDay()->utc()];
            } catch (\Throwable) {
                $period = '30d';
            }
        }

        if ($period === 'month') {
            return ['month', $today->copy()->startOfMonth()->utc(), $today->copy()->addDay()->utc()];
        }

        $days = self::PERIODS[$period] ?? 30;
        $period = array_search($days, self::PERIODS, true) ?: '30d';

        return [$period, $today->copy()->subDays($days - 1)->utc(), $today->copy()->addDay()->utc()];
    }

    private function authorizeRecord(User $user, ?int $createdBy): void
    {
        if ($user->canViewFinancialReports()) {
            return;
        }

        abort_unless($createdBy !== null && $createdBy === $user->id, 403, 'Anda hanya dapat mengubah catatan yang Anda buat sendiri.');
    }

    /**
     * @return array<string, mixed>
     */
    private function validateLive(Request $request): array
    {
        return $request->validate([
            'host_name' => ['required', 'string', 'max:120'],
            'title' => ['nullable', 'string', 'max:180'],
            'platform' => ['nullable', Rule::in(['tiktok', 'shopee', 'instagram'])],
            'started_at' => ['required', 'date'],
            'ended_at' => ['required', 'date', 'after:started_at'],
            'viewers_total' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'peak_viewers' => ['nullable', 'integer', 'min:0', 'max:10000000'],
            'avg_watch_seconds' => ['nullable', 'integer', 'min:0', 'max:86400'],
            'product_clicks' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'orders_count' => ['nullable', 'integer', 'min:0', 'max:10000000'],
            'units_sold' => ['nullable', 'integer', 'min:0', 'max:10000000'],
            'gmv' => ['nullable', 'integer', 'min:0', 'max:100000000000'],
            'ad_spend' => ['nullable', 'integer', 'min:0', 'max:100000000000'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'products' => ['nullable', 'array', 'max:30'],
            'products.*.id' => ['required', 'integer', 'exists:master_skus,id'],
            'products.*.units' => ['nullable', 'integer', 'min:0', 'max:10000000'],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function validateContent(Request $request): array
    {
        return $request->validate([
            'title' => ['required', 'string', 'max:180'],
            'url' => ['nullable', 'url', 'max:500'],
            'platform' => ['nullable', Rule::in(['tiktok', 'instagram', 'shopee', 'youtube'])],
            'pillar' => ['required', Rule::in(array_column(ContentPost::PILLARS, 'value'))],
            'posted_at' => ['required', 'date'],
            'views' => ['nullable', 'integer', 'min:0', 'max:10000000000'],
            'likes' => ['nullable', 'integer', 'min:0', 'max:1000000000'],
            'comments' => ['nullable', 'integer', 'min:0', 'max:1000000000'],
            'shares' => ['nullable', 'integer', 'min:0', 'max:1000000000'],
            'product_clicks' => ['nullable', 'integer', 'min:0', 'max:1000000000'],
            'orders_count' => ['nullable', 'integer', 'min:0', 'max:10000000'],
            'units_sold' => ['nullable', 'integer', 'min:0', 'max:10000000'],
            'gmv' => ['nullable', 'integer', 'min:0', 'max:100000000000'],
            'ad_spend' => ['nullable', 'integer', 'min:0', 'max:100000000000'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'products' => ['nullable', 'array', 'max:30'],
            'products.*.id' => ['required', 'integer', 'exists:master_skus,id'],
            'products.*.units' => ['nullable', 'integer', 'min:0', 'max:10000000'],
        ]);
    }

    /**
     * Nilai rupiah hanya diterima dari Owner; untuk Karyawan nilai lama dipertahankan.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function moneyFields(array $data, User $user, LiveSession|ContentPost|null $existing): array
    {
        if ($user->canViewFinancialReports()) {
            return ['gmv' => (int) ($data['gmv'] ?? 0), 'ad_spend' => (int) ($data['ad_spend'] ?? 0)];
        }

        return $existing === null ? ['gmv' => 0, 'ad_spend' => 0] : [];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function liveAttributes(array $data, User $user, ?LiveSession $existing): array
    {
        $productUnits = (int) collect($data['products'] ?? [])->sum(fn (array $p): int => (int) ($p['units'] ?? 0));

        return [
            'platform' => $data['platform'] ?? 'tiktok',
            'host_name' => trim((string) $data['host_name']),
            'title' => $data['title'] ?? null,
            'started_at' => Carbon::parse((string) $data['started_at'], SalesAnalyticsService::TZ)->utc(),
            'ended_at' => Carbon::parse((string) $data['ended_at'], SalesAnalyticsService::TZ)->utc(),
            'viewers_total' => (int) ($data['viewers_total'] ?? 0),
            'peak_viewers' => (int) ($data['peak_viewers'] ?? 0),
            'avg_watch_seconds' => (int) ($data['avg_watch_seconds'] ?? 0),
            'product_clicks' => (int) ($data['product_clicks'] ?? 0),
            'orders_count' => (int) ($data['orders_count'] ?? 0),
            'units_sold' => (int) ($data['units_sold'] ?? 0) ?: $productUnits,
            'notes' => $data['notes'] ?? null,
            ...$this->moneyFields($data, $user, $existing),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function contentAttributes(array $data, User $user, ?ContentPost $existing): array
    {
        $productUnits = (int) collect($data['products'] ?? [])->sum(fn (array $p): int => (int) ($p['units'] ?? 0));

        return [
            'platform' => $data['platform'] ?? 'tiktok',
            'title' => trim((string) $data['title']),
            'url' => $data['url'] ?? null,
            'pillar' => $data['pillar'],
            'posted_at' => Carbon::parse((string) $data['posted_at'], SalesAnalyticsService::TZ)->utc(),
            'views' => (int) ($data['views'] ?? 0),
            'likes' => (int) ($data['likes'] ?? 0),
            'comments' => (int) ($data['comments'] ?? 0),
            'shares' => (int) ($data['shares'] ?? 0),
            'product_clicks' => (int) ($data['product_clicks'] ?? 0),
            'orders_count' => (int) ($data['orders_count'] ?? 0),
            'units_sold' => (int) ($data['units_sold'] ?? 0) ?: $productUnits,
            'notes' => $data['notes'] ?? null,
            ...$this->moneyFields($data, $user, $existing),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<int, array{units_sold: int}>
     */
    private function productSync(array $data): array
    {
        $sync = [];
        foreach ($data['products'] ?? [] as $p) {
            $id = (int) $p['id'];
            $sync[$id] = ['units_sold' => ($sync[$id]['units_sold'] ?? 0) + (int) ($p['units'] ?? 0)];
        }

        return $sync;
    }
}
