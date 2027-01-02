<?php

namespace App\Services\Agents;

use App\Models\CrmSetting;
use App\Models\LiveSession;
use App\Models\MasterSku;
use App\Models\OmnichannelOrder;
use App\Models\QcComplaint;
use App\Models\QcPackage;
use App\Models\QcPackageLog;
use App\Models\User;
use App\Services\ActivityService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * QC Pesanan dan Komplain. Aturan SOP:
 * resi tidak cocok, bukti fisik kurang, atau produk gagal cek berarti Tahan QC;
 * hanya checker yang ditunjuk boleh meloloskan; resi tercetak bukan bukti serah-terima;
 * pesanan lewat cutoff yang sudah dipacking dipisah dari yang belum dikerjakan.
 * Agen hanya memberi peringatan, tidak pernah meloloskan QC.
 */
class QcService
{
    public const SOURCES = ['tiktok_live' => 'TikTok Live', 'tiktok' => 'TikTok Shop', 'shopee' => 'Shopee', 'website' => 'Website', 'lainnya' => 'Lainnya'];

    public const STATUS_LABELS = [
        'baru' => 'Belum mulai',
        'dipacking' => 'Dipacking',
        'tahan_qc' => 'Tahan QC',
        'lolos_qc' => 'Lolos QC',
        'diserahkan' => 'Diserahkan ke kurir',
    ];

    public function __construct(private readonly ActivityService $activity) {}

    /** @param array<string, mixed> $data */
    public function create(array $data, ?User $user, bool $dummy = false, ?string $scenario = null): QcPackage
    {
        $packer = $data['packer_user_id'] ?? null;
        $checker = $data['checker_user_id'] ?? null;
        if ($packer && $checker && (int) $packer === (int) $checker) {
            throw new RuntimeException('Packer dan checker harus orang yang berbeda.');
        }

        return DB::transaction(function () use ($data, $user, $dummy, $scenario): QcPackage {
            $package = QcPackage::query()->create([
                'internal_code' => $this->nextCode(),
                'source' => $data['source'] ?? 'tiktok_live',
                'live_session_id' => $data['live_session_id'] ?? null,
                'omnichannel_order_id' => $data['omnichannel_order_id'] ?? null,
                'order_ref' => $data['order_ref'] ?? null,
                'awb_expected' => $this->cleanAwb($data['awb_expected'] ?? null),
                'entered_at' => $this->time($data['entered_at'] ?? null) ?? now(),
                'ship_deadline_at' => $this->time($data['ship_deadline_at'] ?? null),
                'courier_cutoff_at' => $this->time($data['courier_cutoff_at'] ?? null),
                'items' => $this->cleanItems((array) ($data['items'] ?? [])),
                'packer_user_id' => $data['packer_user_id'] ?? null,
                'checker_user_id' => $data['checker_user_id'] ?? null,
                'is_dummy' => $dummy,
                'dummy_scenario' => $scenario,
                'created_by' => $user?->id,
            ]);
            $this->log($package, $user, 'dibuat', $user ? 'Paket masuk antrean QC.' : 'Pesanan platform masuk antrean QC otomatis.');

            return $package;
        });
    }

    public function startPacking(QcPackage $package, User $user): void
    {
        $this->assertNotHandedOver($package);
        if ($package->status !== 'baru') {
            throw new RuntimeException('Paket ini sudah mulai dikerjakan.');
        }
        if ((int) $package->checker_user_id === $user->id && ! $package->packer_user_id) {
            throw new RuntimeException('Checker paket ini tidak boleh sekaligus menjadi packer.');
        }

        $package->update([
            'status' => 'dipacking',
            'packing_started_at' => now(),
            'packer_user_id' => $package->packer_user_id ?? $user->id,
        ]);
        $this->log($package, $user, 'mulai_packing');
    }

    /**
     * Simpan hasil cek: scan resi, batch dan exp, hasil cek fisik, dan foto bukti.
     * Resi tidak cocok atau produk gagal cek langsung membuat paket Tahan QC.
     *
     * @param  array<string, mixed>  $data
     */
    public function recordCheck(QcPackage $package, User $user, array $data, ?string $proofPath = null): void
    {
        $this->assertNotHandedOver($package);

        $updates = [];
        if (array_key_exists('awb_scanned', $data)) {
            $updates['awb_scanned'] = $this->cleanAwb($data['awb_scanned']);
        }
        if (array_key_exists('physical_check', $data) && in_array($data['physical_check'], ['belum', 'lolos', 'gagal'], true)) {
            $updates['physical_check'] = $data['physical_check'];
        }
        if (isset($data['items']) && is_array($data['items'])) {
            $updates['items'] = $this->mergeBatch((array) $package->items, $data['items']);
        }
        if ($proofPath !== null) {
            $updates['proof_path'] = $proofPath;
        }
        if ($package->status === 'baru') {
            $updates['status'] = 'dipacking';
            $updates['packing_started_at'] = now();
            $updates['packer_user_id'] = $package->packer_user_id ?? ((int) $package->checker_user_id === $user->id ? null : $user->id);
        }
        if (! $package->packed_at && ($proofPath !== null || isset($updates['awb_scanned']))) {
            $updates['packed_at'] = now();
        }

        $package->fill($updates);

        $hard = $this->hardFailures($package);
        if ($hard !== []) {
            $package->status = 'tahan_qc';
            $package->hold_reason = implode('; ', $hard);
            $package->passed_at = null;
            $package->passed_by = null;
        }
        $package->save();

        $this->log($package, $user, 'cek', $hard !== [] ? 'Tahan QC: '.implode('; ', $hard) : 'Data cek diperbarui.');
    }

    /**
     * Hanya checker yang ditunjuk yang boleh meloloskan. Bila masih ada masalah, paket ditahan.
     *
     * @return array{passed: bool, reasons: list<string>}
     */
    public function pass(QcPackage $package, User $user): array
    {
        $this->assertNotHandedOver($package);
        if (! $package->checker_user_id || (int) $package->checker_user_id !== $user->id) {
            throw new RuntimeException('Hanya checker yang ditunjuk untuk paket ini yang boleh meloloskan QC.');
        }
        if ((int) $package->packer_user_id === $user->id) {
            throw new RuntimeException('Checker tidak boleh meloloskan paket yang ia packing sendiri.');
        }

        $reasons = $this->holdReasons($package);
        if ($reasons !== []) {
            $package->update(['status' => 'tahan_qc', 'hold_reason' => implode('; ', $reasons), 'passed_at' => null, 'passed_by' => null]);
            $this->log($package, $user, 'tahan', implode('; ', $reasons));

            return ['passed' => false, 'reasons' => $reasons];
        }

        $package->update(['status' => 'lolos_qc', 'hold_reason' => null, 'passed_at' => now(), 'passed_by' => $user->id]);
        $this->log($package, $user, 'lolos', 'Diloloskan checker.');

        return ['passed' => true, 'reasons' => []];
    }

    public function hold(QcPackage $package, ?User $user, string $reason): void
    {
        $this->assertNotHandedOver($package);
        $package->update(['status' => 'tahan_qc', 'hold_reason' => mb_substr($reason, 0, 300), 'passed_at' => null, 'passed_by' => null]);
        $this->log($package, $user, 'tahan', $reason);
    }

    /** Resi tercetak dicatat terpisah. Status tidak berubah menjadi diserahkan. */
    public function markLabelPrinted(QcPackage $package, User $user): void
    {
        $package->update(['label_printed_at' => $package->label_printed_at ?? now()]);
        $this->log($package, $user, 'resi_dicetak', 'Resi tercetak, belum berarti diserahkan.');
    }

    /** Serah-terima hanya untuk paket lolos QC dan resi yang discan harus sama. */
    public function handover(QcPackage $package, User $user, string $scannedAwb): void
    {
        if ($package->status !== 'lolos_qc') {
            throw new RuntimeException('Serah-terima hanya untuk paket yang sudah lolos QC.');
        }
        $scan = $this->cleanAwb($scannedAwb);
        $expected = $package->awb_expected ?: $package->awb_scanned;
        if (! $scan || ($expected && $scan !== $expected)) {
            $this->hold($package, $user, 'Resi saat serah-terima tidak cocok dengan resi pesanan');

            throw new RuntimeException('Resi saat serah-terima tidak cocok. Paket ditahan QC.');
        }

        $package->update(['status' => 'diserahkan', 'handover_at' => now(), 'handover_scan_at' => now(), 'handover_by' => $user->id]);
        $this->log($package, $user, 'diserahkan', 'Serah-terima ke kurir tercatat dengan scan resi.');
    }

    /** Masalah yang langsung membuat paket ditahan begitu tercatat. @return list<string> */
    public function hardFailures(QcPackage $package): array
    {
        $out = [];
        if ($package->awb_scanned && $package->awb_expected && $package->awb_scanned !== $package->awb_expected) {
            $out[] = 'Resi tidak cocok';
        }
        if ($package->physical_check === 'gagal') {
            $out[] = 'Produk gagal cek fisik';
        }

        return $out;
    }

    /** Semua syarat lolos QC. Kosong berarti boleh diloloskan. @return list<string> */
    public function holdReasons(QcPackage $package): array
    {
        $out = $this->hardFailures($package);
        if (! $package->awb_scanned) {
            $out[] = 'Resi belum discan';
        }
        if (! $package->proof_path) {
            $out[] = 'Bukti foto cek fisik kosong';
        }
        if ($package->physical_check !== 'lolos' && $package->physical_check !== 'gagal') {
            $out[] = 'Cek fisik belum dilakukan';
        }
        foreach ((array) $package->items as $item) {
            if (trim((string) ($item['batch_code'] ?? '')) === '' || trim((string) ($item['expired_at'] ?? '')) === '') {
                $out[] = 'Batch atau tanggal exp '.($item['sku'] ?? 'produk').' belum diisi';
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * Peringatan untuk Elisya dan Neneng: menjelang cutoff, serah-terima belum tercatat,
     * dan komplain berulang pada SKU dan batch yang sama.
     *
     * @return list<array<string, mixed>>
     */
    public function alerts(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $lead = $this->leadMinutes();
        $alerts = [];

        // Batas terdekat antara cutoff kurir dan batas kirim platform yang memicu peringatan.
        $limit = $now->addMinutes($lead);
        $packages = QcPackage::query()
            ->with(['packer:id,name', 'checker:id,name'])
            ->where(fn ($q) => $q->where('courier_cutoff_at', '<=', $limit)->orWhere('ship_deadline_at', '<=', $limit))
            ->whereIn('status', [...QcPackage::OPEN_STATUSES, 'lolos_qc'])
            ->get()
            ->sortBy(fn (QcPackage $p) => $this->nearestDeadline($p)[0]->getTimestamp());

        foreach ($packages as $p) {
            [$deadline, $deadlineLabel] = $this->nearestDeadline($p);
            $late = $deadline->lte($now);
            $when = $deadlineLabel.' '.$deadline->timezone('Asia/Jakarta')->format('d-m-Y H:i').' WIB';
            $pic = $p->checker?->name ?? $p->packer?->name ?? 'Belum ada PIC';

            if ($p->status === 'lolos_qc') {
                $alerts[] = $this->alert('serah_terima', $p, $late ? 'kritis' : 'peringatan',
                    ($p->label_printed_at ? 'Resi sudah tercetak tetapi serah-terima belum tercatat' : 'Sudah lolos QC tetapi serah-terima belum tercatat').", {$when}.",
                    $p->packer?->name ?? $pic,
                    'Serahkan ke kurir dan scan resinya di menu QC. Resi tercetak saja tidak dihitung.');

                continue;
            }

            $reason = match ($p->status) {
                'baru' => $late ? "Lewat {$when} dan belum dikerjakan." : "Belum mulai dipacking, {$when}.",
                'tahan_qc' => ($late ? "Lewat {$when}, masih Tahan QC" : "Masih Tahan QC menjelang {$when}").': '.($p->hold_reason ?: 'alasan belum diisi').'.',
                default => $late ? "Lewat {$when}, sudah dipacking tetapi belum lolos QC." : "Belum lolos QC, {$when}.",
            };
            $action = match ($p->status) {
                'baru' => $late ? 'Kerjakan sekarang dan kabari CS soal keterlambatan kirim.' : 'Mulai packing sekarang.',
                'tahan_qc' => 'Perbaiki penyebab tahan lalu minta checker cek ulang.',
                default => 'Lengkapi scan resi, foto bukti, dan batch lalu minta checker meloloskan.',
            };
            $alerts[] = $this->alert('cutoff', $p, $late ? 'kritis' : 'peringatan', $reason, $pic, $action);
        }

        $since = $now->timezone('Asia/Jakarta')->subDays(30)->toDateString();
        $repeats = QcComplaint::query()
            ->whereDate('reported_on', '>=', $since)
            ->whereNotNull('batch_code')->where('batch_code', '!=', '')
            ->groupBy('sku', 'batch_code')
            ->havingRaw('COUNT(*) >= 2')
            ->selectRaw('sku, batch_code, COUNT(*) as total, MAX(is_dummy) as dummy, MAX(product_name) as product_name, MAX(pic_user_id) as pic_id')
            ->get();

        foreach ($repeats as $r) {
            $pic = $r->pic_id ? User::query()->whereKey($r->pic_id)->value('name') : null;
            $alerts[] = [
                'key' => 'komplain|'.$r->sku.'|'.$r->batch_code.'|'.$r->total,
                'type' => 'komplain',
                'level' => 'kritis',
                'package_id' => null,
                'code' => $r->sku.' batch '.$r->batch_code,
                'reason' => sprintf('%d komplain dalam 30 hari pada %s batch %s.', $r->total, $r->product_name ?: $r->sku, $r->batch_code),
                'pic' => $pic ?? 'Belum ada PIC',
                'action' => 'Tahan sisa stok batch ini untuk dicek dan periksa pola keluhannya sebelum dikirim lagi.',
                'is_dummy' => (bool) $r->dummy,
            ];
        }

        return $alerts;
    }

    /** Kirim peringatan baru ke lonceng penerima. Satu peringatan tidak dikirim ulang dalam 3 jam. */
    public function notify(?CarbonImmutable $now = null): int
    {
        $recipients = $this->recipients();
        if ($recipients->isEmpty()) {
            return 0;
        }

        $sent = 0;
        foreach ($this->alerts($now) as $a) {
            if (! Cache::add('qc-alert:'.md5($a['key']), 1, now()->addHours(3))) {
                continue;
            }
            $label = match ($a['type']) {
                'serah_terima' => 'Serah-terima belum tercatat',
                'komplain' => 'Komplain berulang',
                default => 'Menjelang cutoff',
            };
            $message = ($a['is_dummy'] ? '[DATA UJI] ' : '')."QC {$label}, {$a['code']}. Alasan: {$a['reason']} PIC: {$a['pic']}. Tindak lanjut: {$a['action']}";
            foreach ($recipients as $user) {
                $this->activity->record(null, 'QC Pesanan', $message, null, '/agen/qc', $user, null, 'qc.alert.'.$a['type']);
            }
            $sent++;
        }

        return $sent;
    }

    /** Penerima peringatan. Bawaan SOP: Elisya dan Neneng. @return Collection<int, User> */
    public function recipients(): Collection
    {
        $ids = json_decode((string) CrmSetting::get('qc_alert_user_ids', '[]'), true);
        if (is_array($ids) && $ids !== []) {
            return User::query()->whereIn('id', array_map('intval', $ids))->where('is_active', true)->get();
        }

        return User::query()
            ->where('is_active', true)
            ->where(fn ($q) => $q->where('name', 'like', '%elisya%')->orWhere('name', 'like', '%neneng%'))
            ->get();
    }

    public function leadMinutes(): int
    {
        return max(15, min(240, (int) CrmSetting::get('qc_alert_lead_minutes', 60)));
    }

    /**
     * Pesanan lewat cutoff dipisah: sudah dipacking dan belum dikerjakan.
     *
     * @return array{packed: list<int>, not_started: list<int>}
     */
    public function lateBuckets(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $late = QcPackage::query()->whereNotNull('courier_cutoff_at')->where('courier_cutoff_at', '<', $now)
            ->whereIn('status', [...QcPackage::OPEN_STATUSES, 'lolos_qc'])->get(['id', 'status', 'packed_at']);

        return [
            'packed' => $late->filter(fn (QcPackage $p): bool => $p->status !== 'baru' && ($p->packed_at !== null || in_array($p->status, ['lolos_qc', 'tahan_qc'], true)))->pluck('id')->values()->all(),
            'not_started' => $late->filter(fn (QcPackage $p): bool => $p->status === 'baru' || ($p->status === 'dipacking' && $p->packed_at === null))->pluck('id')->values()->all(),
        ];
    }

    /**
     * Data uji SOP: satu produk, 10 paket TikTok Live, termasuk resi salah,
     * bukti foto kosong, resi tanpa serah-terima, dan pesanan lewat cutoff.
     */
    public function seedDemo(User $user, ?int $skuId = null): int
    {
        $this->clearDemo();

        $sku = $skuId ? MasterSku::query()->find($skuId) : MasterSku::query()->where('is_active', true)->where('is_bundle', false)->orderBy('id')->first();
        $item = ['sku' => $sku?->sku ?? 'UJI-001', 'name' => $sku?->name ?? 'Produk uji', 'qty' => 1, 'batch_code' => 'UJI-B01', 'expired_at' => now()->addYear()->toDateString()];
        $packer = User::query()->where('is_active', true)->where('id', '!=', $user->id)->orderBy('id')->value('id');
        $now = CarbonImmutable::now();

        $plan = [
            ['normal_diserahkan', 'diserahkan', -120],
            ['normal_diserahkan', 'diserahkan', -90],
            ['normal_lolos', 'lolos_qc', 180],
            ['normal_dipacking', 'dipacking', 150],
            ['normal_baru', 'baru', 240],
            ['resi_salah', 'cek_resi_salah', 120],
            ['foto_kosong', 'cek_foto_kosong', 120],
            ['resi_tanpa_serah_terima', 'resi_tanpa_serah', -30],
            ['lewat_cutoff_belum', 'baru', -45],
            ['lewat_cutoff_sudah_packing', 'dipacking_packed', -45],
        ];

        foreach ($plan as $i => [$scenario, $state, $cutoffMinutes]) {
            $awb = 'UJI'.str_pad((string) ($i + 1), 8, '0', STR_PAD_LEFT);
            $package = $this->create([
                'source' => 'tiktok_live',
                'order_ref' => 'UJI-LIVE-'.($i + 1),
                'awb_expected' => $awb,
                'entered_at' => $now->subHours(3)->toIso8601String(),
                'ship_deadline_at' => $now->addMinutes($cutoffMinutes + 600)->toIso8601String(),
                'courier_cutoff_at' => $now->addMinutes($cutoffMinutes)->toIso8601String(),
                'items' => [$item],
                'packer_user_id' => $packer,
                'checker_user_id' => $user->id,
            ], $user, true, $scenario);

            $ready = ['awb_scanned' => $awb, 'physical_check' => 'lolos', 'proof_path' => 'uji/bukti-'.($i + 1).'.jpg', 'packed_at' => $now->subHour(), 'packing_started_at' => $now->subHours(2)];
            match ($state) {
                'diserahkan' => $package->update([...$ready, 'status' => 'diserahkan', 'passed_at' => $now->subMinutes(150), 'passed_by' => $user->id, 'label_printed_at' => $now->subMinutes(140), 'handover_at' => $now->subMinutes(130), 'handover_scan_at' => $now->subMinutes(130), 'handover_by' => $packer]),
                'lolos_qc' => $package->update([...$ready, 'status' => 'lolos_qc', 'passed_at' => $now->subMinutes(20), 'passed_by' => $user->id]),
                'dipacking' => $package->update(['status' => 'dipacking', 'packing_started_at' => $now->subMinutes(10)]),
                'dipacking_packed' => $package->update([...$ready, 'status' => 'dipacking', 'proof_path' => null]),
                'cek_resi_salah' => $this->recordCheck($package, $user, ['awb_scanned' => 'SALAH'.$awb, 'physical_check' => 'lolos'], 'uji/bukti-'.($i + 1).'.jpg'),
                'cek_foto_kosong' => $package->update(['status' => 'dipacking', 'awb_scanned' => $awb, 'physical_check' => 'lolos', 'packed_at' => $now->subMinutes(30), 'packing_started_at' => $now->subHour()]),
                'resi_tanpa_serah' => $package->update([...$ready, 'status' => 'lolos_qc', 'passed_at' => $now->subHour(), 'passed_by' => $user->id, 'label_printed_at' => $now->subMinutes(50)]),
                default => null,
            };
        }

        // Dua komplain pada SKU dan batch yang sama untuk menguji peringatan komplain berulang.
        foreach (['Kemasan penyok saat diterima.', 'Segel tutup rusak saat diterima.'] as $desc) {
            QcComplaint::query()->create([
                'sku' => $item['sku'], 'product_name' => $item['name'], 'batch_code' => 'UJI-B01', 'channel' => 'tiktok',
                'category' => 'rusak', 'description' => $desc, 'reported_on' => $now->timezone('Asia/Jakarta')->toDateString(),
                'pic_user_id' => $user->id, 'is_dummy' => true, 'created_by' => $user->id,
            ]);
        }

        return count($plan);
    }

    public function clearDemo(): void
    {
        QcComplaint::query()->where('is_dummy', true)->delete();
        QcPackage::query()->where('is_dummy', true)->delete();
    }

    /**
     * Hasil uji skenario SOP pada data dummy: yang diharapkan dan yang terjadi.
     *
     * @return list<array{scenario: string, expected: string, actual: string, ok: bool}>
     */
    public function testReport(): array
    {
        $packages = QcPackage::query()->where('is_dummy', true)->get()->keyBy('dummy_scenario');
        if ($packages->isEmpty()) {
            return [];
        }

        $alerts = collect($this->alerts());
        $late = $this->lateBuckets();
        $alertFor = fn (?QcPackage $p, string $type): bool => $p !== null && $alerts->contains(fn (array $a): bool => $a['package_id'] === $p->id && $a['type'] === $type);

        $wrong = $packages->get('resi_salah');
        $photo = $packages->get('foto_kosong');
        $noHandover = $packages->get('resi_tanpa_serah_terima');
        $lateNew = $packages->get('lewat_cutoff_belum');
        $latePacked = $packages->get('lewat_cutoff_sudah_packing');
        $photoReasons = $photo ? $this->holdReasons($photo) : [];

        return [
            [
                'scenario' => 'Resi salah',
                'expected' => 'Langsung Tahan QC dengan alasan resi tidak cocok',
                'actual' => $wrong ? (self::STATUS_LABELS[$wrong->status] ?? $wrong->status).': '.($wrong->hold_reason ?: '-') : 'Tidak ada data',
                'ok' => $wrong?->status === 'tahan_qc' && str_contains((string) $wrong->hold_reason, 'Resi tidak cocok'),
            ],
            [
                'scenario' => 'Bukti foto kosong',
                'expected' => 'Tidak bisa diloloskan, alasan bukti foto kosong',
                'actual' => $photoReasons === [] ? 'Bisa diloloskan' : implode('; ', $photoReasons),
                'ok' => in_array('Bukti foto cek fisik kosong', $photoReasons, true),
            ],
            [
                'scenario' => 'Resi tercetak tanpa serah-terima',
                'expected' => 'Status tetap Lolos QC, bukan Diserahkan, dan muncul peringatan serah-terima',
                'actual' => $noHandover ? (self::STATUS_LABELS[$noHandover->status] ?? $noHandover->status).($alertFor($noHandover, 'serah_terima') ? ', peringatan muncul' : ', tanpa peringatan') : 'Tidak ada data',
                'ok' => $noHandover?->status === 'lolos_qc' && $alertFor($noHandover, 'serah_terima'),
            ],
            [
                'scenario' => 'Pesanan lewat cutoff',
                'expected' => 'Dipisah antara belum dikerjakan dan sudah dipacking, keduanya diberi peringatan',
                'actual' => sprintf(
                    'Belum dikerjakan: %s, sudah dipacking: %s',
                    $lateNew && in_array($lateNew->id, $late['not_started'], true) ? 'terpisah' : 'tidak terpisah',
                    $latePacked && in_array($latePacked->id, $late['packed'], true) ? 'terpisah' : 'tidak terpisah',
                ),
                'ok' => $lateNew && $latePacked
                    && in_array($lateNew->id, $late['not_started'], true)
                    && in_array($latePacked->id, $late['packed'], true)
                    && $alertFor($lateNew, 'cutoff') && $alertFor($latePacked, 'cutoff'),
            ],
            [
                'scenario' => 'Komplain berulang SKU dan batch sama',
                'expected' => 'Muncul peringatan komplain berulang',
                'actual' => $alerts->contains(fn (array $a): bool => $a['type'] === 'komplain' && $a['is_dummy']) ? 'Peringatan muncul' : 'Tidak ada peringatan',
                'ok' => $alerts->contains(fn (array $a): bool => $a['type'] === 'komplain' && $a['is_dummy']),
            ],
        ];
    }

    /**
     * Batas paling dekat: cutoff kurir atau batas kirim platform.
     *
     * @return array{0: CarbonImmutable, 1: string}
     */
    private function nearestDeadline(QcPackage $p): array
    {
        $options = [];
        if ($p->courier_cutoff_at) {
            $options[] = [CarbonImmutable::instance($p->courier_cutoff_at), 'cutoff kurir'];
        }
        if ($p->ship_deadline_at) {
            $options[] = [CarbonImmutable::instance($p->ship_deadline_at), 'batas kirim platform'];
        }
        usort($options, fn (array $a, array $b): int => $a[0] <=> $b[0]);

        return $options[0] ?? [CarbonImmutable::now()->addYears(10), 'tanpa batas'];
    }

    /**
     * Tarik pesanan TikTok Shop yang siap dikirim ke antrean QC. Batas kirim platform
     * diambil dari rts_sla_time TikTok. Pesanan yang dibuat saat sesi Live berlangsung
     * ditandai TikTok Live. Pesanan yang dibatalkan di platform langsung ditahan.
     *
     * @return array{created: int, held: int}
     */
    public function importPlatformOrders(): array
    {
        $created = 0;
        $orders = OmnichannelOrder::query()
            ->with('items')
            ->whereHas('channel', fn ($q) => $q->where('code', 'tiktok'))
            ->whereIn('status_unified', ['ready_to_ship', 'processing'])
            ->where('ordered_at', '>=', now()->subDays(7))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('qc_packages')->whereColumn('qc_packages.omnichannel_order_id', 'omnichannel_orders.id'))
            ->orderBy('ordered_at')
            ->limit(200)
            ->get();

        $checker = (int) CrmSetting::get('qc_default_checker_id', 0) ?: null;
        foreach ($orders as $order) {
            $items = $order->items->map(fn ($i): array => ['sku' => $i->sku, 'name' => $i->product_name, 'qty' => $i->qty])->all();
            if ($items === []) {
                continue;
            }

            $raw = (array) ($order->raw_payload ?? []);
            $deadline = $this->unixTime($raw['rts_sla_time'] ?? null) ?? $this->unixTime($raw['shipping_due_time'] ?? null);
            $entered = CarbonImmutable::instance($order->ordered_at);
            $live = LiveSession::query()
                ->where('started_at', '<=', $entered)
                ->where(fn ($q) => $q->whereNull('ended_at')->orWhere('ended_at', '>=', $entered))
                ->orderByDesc('started_at')
                ->value('id');

            $this->create([
                'source' => $live ? 'tiktok_live' : 'tiktok',
                'live_session_id' => $live,
                'omnichannel_order_id' => $order->id,
                'order_ref' => $order->order_number,
                'awb_expected' => $order->airwaybill_number,
                'entered_at' => $entered->toIso8601String(),
                'ship_deadline_at' => $deadline?->toIso8601String(),
                'courier_cutoff_at' => $this->courierCutoff($entered, $deadline)->toIso8601String(),
                'items' => $items,
                'checker_user_id' => $checker,
            ], null);
            $created++;
        }

        // Pesanan yang dibatalkan setelah masuk antrean: tahan supaya tidak terkirim.
        $held = 0;
        $cancelled = QcPackage::query()
            ->whereIn('status', [...QcPackage::OPEN_STATUSES, 'lolos_qc'])
            ->whereHas('order', fn ($q) => $q->where('status_unified', 'cancelled'))
            ->where(fn ($q) => $q->whereNull('hold_reason')->orWhere('hold_reason', 'not like', 'Pesanan dibatalkan%'))
            ->get();
        foreach ($cancelled as $package) {
            $this->hold($package, null, 'Pesanan dibatalkan di platform, jangan dikirim');
            $held++;
        }

        // Resi yang baru keluar setelah paket masuk antrean ikut diperbarui.
        QcPackage::query()->whereNull('awb_expected')->whereNotNull('omnichannel_order_id')
            ->whereIn('status', QcPackage::OPEN_STATUSES)->with('order')->get()
            ->each(function (QcPackage $p): void {
                if ($p->order?->airwaybill_number) {
                    $p->update(['awb_expected' => $this->cleanAwb($p->order->airwaybill_number)]);
                }
            });

        return ['created' => $created, 'held' => $held];
    }

    /** Jam cutoff kurir harian dari setelan, paling lambat sama dengan batas kirim platform. */
    public function courierCutoff(CarbonImmutable $entered, ?CarbonImmutable $deadline): CarbonImmutable
    {
        [$h, $m] = array_map('intval', explode(':', $this->cutoffTime()) + [1 => 0]);
        $base = CarbonImmutable::now('Asia/Jakarta')->max($entered->timezone('Asia/Jakarta'));
        $cutoff = $base->setTime($h, $m);
        if ($cutoff->lte($base)) {
            $cutoff = $cutoff->addDay();
        }
        $cutoff = $cutoff->utc();

        return $deadline && $deadline->lt($cutoff) ? $deadline : $cutoff;
    }

    public function cutoffTime(): string
    {
        $v = (string) CrmSetting::get('qc_courier_cutoff_time', '16:00');

        return preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $v) === 1 ? $v : '16:00';
    }

    /** Tetapkan packer dan checker. Tidak bisa setelah paket lolos atau diserahkan. */
    public function assign(QcPackage $package, User $by, ?int $packerId, ?int $checkerId): void
    {
        if (in_array($package->status, ['lolos_qc', 'diserahkan'], true)) {
            throw new RuntimeException('Packer dan checker tidak bisa diganti setelah paket lolos QC.');
        }
        if ($packerId && $checkerId && $packerId === $checkerId) {
            throw new RuntimeException('Packer dan checker harus orang yang berbeda.');
        }
        $package->update(['packer_user_id' => $packerId, 'checker_user_id' => $checkerId]);
        $this->log($package, $by, 'tetapkan_pic', 'Packer dan checker ditetapkan.');
    }

    private function unixTime(mixed $value): ?CarbonImmutable
    {
        return is_numeric($value) && (int) $value > 1_000_000_000 ? CarbonImmutable::createFromTimestampUTC((int) $value) : null;
    }

    /** @return array<string, mixed> */
    private function alert(string $type, QcPackage $p, string $level, string $reason, string $pic, string $action): array
    {
        return [
            'key' => $type.'|'.$p->id.'|'.$p->status,
            'type' => $type,
            'level' => $level,
            'package_id' => $p->id,
            'code' => $p->internal_code,
            'reason' => $reason,
            'pic' => $pic,
            'action' => $action,
            'is_dummy' => (bool) $p->is_dummy,
        ];
    }

    private function assertNotHandedOver(QcPackage $package): void
    {
        if ($package->status === 'diserahkan') {
            throw new RuntimeException('Paket sudah diserahkan ke kurir dan tidak bisa diubah lagi.');
        }
    }

    private function log(QcPackage $package, ?User $user, string $action, ?string $note = null): void
    {
        QcPackageLog::query()->create([
            'qc_package_id' => $package->id,
            'user_id' => $user?->id,
            'action' => $action,
            'note' => $note !== null ? mb_substr($note, 0, 300) : null,
        ]);
    }

    private function nextCode(): string
    {
        $prefix = 'QC-'.CarbonImmutable::now('Asia/Jakarta')->format('ymd').'-';
        $last = QcPackage::query()
            ->where('internal_code', 'like', $prefix.'%')
            ->orderByDesc('id')
            ->lockForUpdate()
            ->value('internal_code');
        $n = $last ? ((int) substr((string) $last, strlen($prefix))) + 1 : 1;

        return $prefix.str_pad((string) $n, 3, '0', STR_PAD_LEFT);
    }

    private function cleanAwb(mixed $value): ?string
    {
        $v = strtoupper(preg_replace('/\s+/', '', (string) $value) ?? '');

        return $v === '' ? null : mb_substr($v, 0, 64);
    }

    private function time(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        // Input form tanpa zona waktu dibaca sebagai WIB.
        return CarbonImmutable::parse($value, 'Asia/Jakarta')->utc();
    }

    /** @return list<array<string, mixed>> */
    private function cleanItems(array $items): array
    {
        $out = [];
        foreach ($items as $item) {
            $sku = trim((string) ($item['sku'] ?? ''));
            if ($sku === '') {
                continue;
            }
            $out[] = [
                'sku' => mb_substr($sku, 0, 80),
                'name' => mb_substr(trim((string) ($item['name'] ?? '')), 0, 200),
                'qty' => max(1, (int) ($item['qty'] ?? 1)),
                'batch_code' => mb_substr(trim((string) ($item['batch_code'] ?? '')), 0, 80),
                'expired_at' => trim((string) ($item['expired_at'] ?? '')),
            ];
        }
        if ($out === []) {
            throw new RuntimeException('Isi minimal satu SKU dan jumlahnya.');
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    private function mergeBatch(array $current, array $incoming): array
    {
        foreach ($current as $i => $item) {
            $in = $incoming[$i] ?? null;
            if (is_array($in)) {
                $current[$i]['batch_code'] = mb_substr(trim((string) ($in['batch_code'] ?? $item['batch_code'] ?? '')), 0, 80);
                $current[$i]['expired_at'] = trim((string) ($in['expired_at'] ?? $item['expired_at'] ?? ''));
            }
        }

        return array_values($current);
    }
}
