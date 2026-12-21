<?php

namespace App\Http\Controllers\Agents;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\CrmSetting;
use App\Models\LiveSession;
use App\Models\MasterSku;
use App\Models\QcComplaint;
use App\Models\QcPackage;
use App\Models\User;
use App\Services\Agents\QcService;
use App\Support\CsvSafe;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Sub-menu QC Pesanan dan Komplain. */
class QcAgentController extends Controller
{
    public function __construct(private readonly QcService $qc) {}

    public function index(Request $request): Response
    {
        $view = (string) $request->input('view', 'aktif');
        $user = $request->user();

        return Inertia::render('agents/qc', [
            'view' => $view,
            'sources' => QcService::SOURCES,
            'statusLabels' => QcService::STATUS_LABELS,
            'categories' => QcComplaint::CATEGORIES,
            'canConfigure' => $user->hasAnyRole(UserRole::Owner, UserRole::Administrator),
            'canAssign' => $this->canAssign($user),
            'cutoffTime' => $this->qc->cutoffTime(),
            'defaultCheckerId' => (int) CrmSetting::get('qc_default_checker_id', 0) ?: null,
            'leadMinutes' => $this->qc->leadMinutes(),
            'recipients' => fn () => $this->qc->recipients()->map(fn (User $u): array => ['id' => $u->id, 'name' => $u->name])->values(),
            'team' => fn () => User::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'products' => fn () => MasterSku::query()->where('is_active', true)->orderBy('name')->get(['id', 'sku', 'name']),
            'liveSessions' => fn () => LiveSession::query()->latest('started_at')->limit(15)->get(['id', 'host_name', 'title', 'started_at'])
                ->map(fn (LiveSession $s): array => ['id' => $s->id, 'label' => $s->started_at?->timezone('Asia/Jakarta')->format('d-m H:i').' '.$s->host_name]),
            'alerts' => fn () => $this->qc->alerts(),
            'late' => fn () => $this->qc->lateBuckets(),
            'testReport' => fn () => $this->qc->testReport(),
            'packages' => fn () => QcPackage::query()
                ->with(['packer:id,name', 'checker:id,name', 'logs' => fn ($q) => $q->with('user:id,name')->latest('id')->limit(6)])
                ->when($view === 'aktif', fn ($q) => $q->where('status', '!=', 'diserahkan'))
                ->when($view === 'selesai', fn ($q) => $q->where('status', 'diserahkan'))
                ->when($view === 'uji', fn ($q) => $q->where('is_dummy', true))
                ->orderByRaw('courier_cutoff_at IS NULL')
                ->orderBy('courier_cutoff_at')
                ->limit(150)
                ->get()
                ->map(fn (QcPackage $p): array => $this->present($p, $user)),
            'complaints' => fn () => QcComplaint::query()->with('pic:id,name')->latest('reported_on')->latest('id')->limit(100)->get()
                ->map(fn (QcComplaint $c): array => [
                    'id' => $c->id,
                    'sku' => $c->sku,
                    'product_name' => $c->product_name,
                    'batch_code' => $c->batch_code,
                    'channel' => $c->channel,
                    'category' => $c->category,
                    'description' => $c->description,
                    'reported_on' => $c->reported_on?->toDateString(),
                    'status' => $c->status,
                    'pic' => $c->pic?->name,
                    'follow_up' => $c->follow_up,
                    'is_dummy' => $c->is_dummy,
                ]),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'source' => ['required', Rule::in(array_keys(QcService::SOURCES))],
            'live_session_id' => ['nullable', 'integer', 'exists:live_sessions,id'],
            'order_ref' => ['nullable', 'string', 'max:64'],
            'awb_expected' => ['nullable', 'string', 'max:64'],
            'entered_at' => ['nullable', 'date'],
            'ship_deadline_at' => ['nullable', 'date'],
            'courier_cutoff_at' => ['required', 'date'],
            'items' => ['required', 'array', 'min:1', 'max:20'],
            'items.*.sku' => ['required', 'string', 'max:80'],
            'items.*.name' => ['nullable', 'string', 'max:200'],
            'items.*.qty' => ['required', 'integer', 'min:1', 'max:999'],
            'items.*.batch_code' => ['nullable', 'string', 'max:80'],
            'items.*.expired_at' => ['nullable', 'date'],
            'packer_user_id' => ['nullable', 'integer', 'exists:users,id'],
            'checker_user_id' => ['required', 'integer', 'exists:users,id', 'different:packer_user_id'],
        ], ['checker_user_id.different' => 'Packer dan checker harus orang yang berbeda.']);

        return $this->attempt(fn () => $this->qc->create($data, $request->user()), 'Paket masuk antrean QC.');
    }

    public function start(Request $request, QcPackage $package): RedirectResponse
    {
        return $this->attempt(fn () => $this->qc->startPacking($package, $request->user()), 'Packing dimulai.');
    }

    public function check(Request $request, QcPackage $package): RedirectResponse
    {
        $data = $request->validate([
            'awb_scanned' => ['nullable', 'string', 'max:64'],
            'physical_check' => ['nullable', Rule::in(['belum', 'lolos', 'gagal'])],
            'items' => ['nullable', 'array'],
            'items.*.batch_code' => ['nullable', 'string', 'max:80'],
            'items.*.expired_at' => ['nullable', 'date'],
            'proof' => ['nullable', 'image', 'max:4096'],
        ]);

        $path = $request->hasFile('proof') ? $request->file('proof')->store('qc-proofs', 'local') : null;
        unset($data['proof']);

        return $this->attempt(function () use ($package, $request, $data, $path): void {
            $this->qc->recordCheck($package, $request->user(), array_filter($data, fn ($v) => $v !== null), $path);
        }, 'Hasil cek tersimpan.', fn () => $package->refresh()->status === 'tahan_qc' ? 'Paket ditahan QC: '.$package->hold_reason : null);
    }

    public function pass(Request $request, QcPackage $package): RedirectResponse
    {
        try {
            $result = $this->qc->pass($package, $request->user());
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return $result['passed']
            ? back()->with('success', $package->internal_code.' lolos QC.')
            : back()->with('error', 'Belum bisa diloloskan, paket ditahan: '.implode('; ', $result['reasons']).'.');
    }

    public function importOrders(): RedirectResponse
    {
        $r = $this->qc->importPlatformOrders();

        return back()->with('success', "{$r['created']} pesanan TikTok masuk antrean QC.".($r['held'] > 0 ? " {$r['held']} paket ditahan karena pesanannya dibatalkan." : ''));
    }

    public function assign(Request $request, QcPackage $package): RedirectResponse
    {
        abort_unless($this->canAssign($request->user()), 403);
        $data = $request->validate([
            'packer_user_id' => ['nullable', 'integer', 'exists:users,id'],
            'checker_user_id' => ['required', 'integer', 'exists:users,id'],
        ]);

        return $this->attempt(fn () => $this->qc->assign($package, $request->user(), isset($data['packer_user_id']) ? (int) $data['packer_user_id'] : null, (int) $data['checker_user_id']), 'Packer dan checker ditetapkan.');
    }

    public function hold(Request $request, QcPackage $package): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:300']]);

        return $this->attempt(fn () => $this->qc->hold($package, $request->user(), $data['reason']), 'Paket ditahan QC.');
    }

    public function label(Request $request, QcPackage $package): RedirectResponse
    {
        return $this->attempt(fn () => $this->qc->markLabelPrinted($package, $request->user()), 'Resi tercetak dicatat. Ingat, ini belum serah-terima.');
    }

    public function handover(Request $request, QcPackage $package): RedirectResponse
    {
        $data = $request->validate(['awb' => ['required', 'string', 'max:64']]);

        return $this->attempt(fn () => $this->qc->handover($package, $request->user(), $data['awb']), 'Serah-terima ke kurir tercatat.');
    }

    public function proof(QcPackage $package): StreamedResponse
    {
        abort_unless($package->proof_path && ! str_starts_with($package->proof_path, 'uji/') && Storage::disk('local')->exists($package->proof_path), 404);

        return Storage::disk('local')->response($package->proof_path);
    }

    public function storeComplaint(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'sku' => ['required', 'string', 'max:80'],
            'product_name' => ['nullable', 'string', 'max:200'],
            'batch_code' => ['nullable', 'string', 'max:80'],
            'channel' => ['required', Rule::in(['tiktok', 'shopee', 'website', 'offline', 'lainnya'])],
            'category' => ['required', Rule::in(QcComplaint::CATEGORIES)],
            'description' => ['required', 'string', 'max:1000'],
            'reported_on' => ['required', 'date'],
            'pic_user_id' => ['nullable', 'integer', 'exists:users,id'],
            'qc_package_id' => ['nullable', 'integer', 'exists:qc_packages,id'],
        ]);

        QcComplaint::query()->create([...$data, 'created_by' => $request->user()->id]);

        return back()->with('success', 'Komplain tercatat.');
    }

    public function updateComplaint(Request $request, QcComplaint $complaint): RedirectResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(['baru', 'ditangani', 'selesai'])],
            'follow_up' => ['nullable', 'string', 'max:500'],
        ]);
        $complaint->update($data);

        return back()->with('success', 'Komplain diperbarui.');
    }

    public function seedDemo(Request $request): RedirectResponse
    {
        $data = $request->validate(['sku_id' => ['nullable', 'integer', 'exists:master_skus,id']]);
        $count = $this->qc->seedDemo($request->user(), $data['sku_id'] ?? null);
        $this->qc->notify();

        return redirect('/agen/qc?view=uji')->with('success', "{$count} paket uji TikTok Live dan 2 komplain uji dibuat. Anda menjadi checker paket uji.");
    }

    public function clearDemo(): RedirectResponse
    {
        $this->qc->clearDemo();

        return redirect('/agen/qc')->with('success', 'Semua data uji dihapus.');
    }

    public function settings(Request $request): RedirectResponse
    {
        abort_unless($request->user()->hasAnyRole(UserRole::Owner, UserRole::Administrator), 403);
        $data = $request->validate([
            'recipient_ids' => ['array', 'max:10'],
            'recipient_ids.*' => ['integer', 'exists:users,id'],
            'lead_minutes' => ['required', 'integer', 'min:15', 'max:240'],
            'cutoff_time' => ['required', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'default_checker_id' => ['nullable', 'integer', 'exists:users,id'],
        ]);
        CrmSetting::set('qc_courier_cutoff_time', $data['cutoff_time']);
        CrmSetting::set('qc_default_checker_id', isset($data['default_checker_id']) ? (string) $data['default_checker_id'] : null);

        CrmSetting::set('qc_alert_user_ids', json_encode(array_values(array_map('intval', $data['recipient_ids'] ?? []))));
        CrmSetting::set('qc_alert_lead_minutes', (string) $data['lead_minutes']);

        return back()->with('success', 'Setelan peringatan QC tersimpan.');
    }

    public function report(): StreamedResponse
    {
        $packages = QcPackage::query()->with(['packer:id,name', 'checker:id,name'])->latest('entered_at')->limit(1000)->get();
        $fmt = fn ($t): string => $t ? CarbonImmutable::instance($t)->timezone('Asia/Jakarta')->format('Y-m-d H:i') : '';

        return response()->streamDownload(function () use ($packages, $fmt): void {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['ID internal', 'Sumber', 'Jam masuk', 'Batas kirim platform', 'Cutoff kurir', 'SKU dan jumlah', 'Batch dan exp', 'Packer', 'Checker', 'Bukti cek fisik', 'Status', 'Alasan tahan', 'Resi tercetak', 'Serah-terima', 'Scan serah-terima', 'Data uji']);
            foreach ($packages as $p) {
                $items = collect((array) $p->items);
                fputcsv($out, CsvSafe::row([
                    $p->internal_code,
                    QcService::SOURCES[$p->source] ?? $p->source,
                    $fmt($p->entered_at),
                    $fmt($p->ship_deadline_at),
                    $fmt($p->courier_cutoff_at),
                    $items->map(fn ($i): string => ($i['sku'] ?? '').' x'.($i['qty'] ?? 1))->implode(', '),
                    $items->map(fn ($i): string => ($i['batch_code'] ?: '-').' exp '.($i['expired_at'] ?: '-'))->implode(', '),
                    $p->packer?->name,
                    $p->checker?->name,
                    $p->proof_path ? 'ada' : 'kosong',
                    QcService::STATUS_LABELS[$p->status] ?? $p->status,
                    $p->hold_reason,
                    $fmt($p->label_printed_at),
                    $fmt($p->handover_at),
                    $fmt($p->handover_scan_at),
                    $p->is_dummy ? 'ya' : 'tidak',
                ]));
            }
            fclose($out);
        }, 'qc-pesanan-'.now()->timezone('Asia/Jakarta')->format('Ymd-Hi').'.csv', ['Content-Type' => 'text/csv']);
    }

    /** Owner, Administrator, dan penerima peringatan QC boleh menetapkan packer dan checker. */
    private function canAssign(User $user): bool
    {
        return $user->hasAnyRole(UserRole::Owner, UserRole::Administrator) || $this->qc->recipients()->contains('id', $user->id);
    }

    /** @return array<string, mixed> */
    private function present(QcPackage $p, User $user): array
    {
        return [
            'id' => $p->id,
            'code' => $p->internal_code,
            'source' => $p->source,
            'order_ref' => $p->order_ref,
            'awb_expected' => $p->awb_expected,
            'awb_scanned' => $p->awb_scanned,
            'entered_at' => $p->entered_at?->toIso8601String(),
            'ship_deadline_at' => $p->ship_deadline_at?->toIso8601String(),
            'courier_cutoff_at' => $p->courier_cutoff_at?->toIso8601String(),
            'items' => $p->items,
            'packer' => $p->packer?->name,
            'packer_id' => $p->packer_user_id,
            'checker_id' => $p->checker_user_id,
            'from_platform' => $p->omnichannel_order_id !== null,
            'checker' => $p->checker?->name,
            'is_checker' => (int) $p->checker_user_id === $user->id,
            'has_proof' => (bool) $p->proof_path,
            'proof_viewable' => $p->proof_path !== null && ! str_starts_with($p->proof_path, 'uji/'),
            'physical_check' => $p->physical_check,
            'status' => $p->status,
            'hold_reason' => $p->hold_reason,
            'pending' => $p->status === 'diserahkan' ? [] : $this->qc->holdReasons($p),
            'label_printed_at' => $p->label_printed_at?->toIso8601String(),
            'handover_at' => $p->handover_at?->toIso8601String(),
            'is_dummy' => $p->is_dummy,
            'logs' => $p->logs->map(fn ($l): array => [
                'action' => $l->action,
                'note' => $l->note,
                'user' => $l->user?->name,
                'at' => $l->created_at?->toIso8601String(),
            ]),
        ];
    }

    private function attempt(callable $fn, string $success, ?callable $override = null): RedirectResponse
    {
        try {
            $fn();
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        $warning = $override ? $override() : null;

        return $warning ? back()->with('error', $warning) : back()->with('success', $success);
    }
}
