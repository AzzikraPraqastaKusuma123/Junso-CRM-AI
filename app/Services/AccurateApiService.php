<?php

namespace App\Services;

use App\Enums\UnifiedOrderStatus;
use App\Models\AccurateSyncRecord;
use App\Models\Channel;
use App\Models\OmnichannelOrder;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Integrasi API OAuth2 Accurate Online Langsung:
 * - OAuth2 Authorize & Token Exchange (`https://account.accurate.id/oauth/...`)
 * - Pembukaan Database Accurate (`db-list.do` dan `open-db.do`)
 * - Tarik Saldo Kas dan Bank (`glaccount/list.do`)
 * - Kirim Rekap Faktur Penjualan Harian (`sales-invoice/save.do`) dengan idempotency log
 */
class AccurateApiService
{
    private const AUTH_BASE = 'https://account.accurate.id';

    public function __construct(
        private readonly CrmSettingsService $settings,
        private readonly ActivityService $activity,
    ) {}

    /** @return array<string, mixed> */
    public function status(): array
    {
        $clientId = trim((string) $this->settings->get('accurate_client_id'));
        $token = trim((string) $this->settings->get('accurate_access_token'));
        $host = trim((string) $this->settings->get('accurate_host'));
        $session = trim((string) $this->settings->get('accurate_session_id'));

        $records = Schema::hasTable('accurate_sync_records')
            ? AccurateSyncRecord::query()->latest('synced_at')->limit(20)->get()->map(static fn (AccurateSyncRecord $r): array => [
                'id' => $r->id,
                'direction' => $r->direction,
                'reference_key' => $r->reference_key,
                'accurate_id' => $r->accurate_id,
                'summary_text' => $r->summary_text,
                'amount' => (int) $r->amount,
                'status' => $r->status,
                'error_message' => $r->error_message,
                'synced_at' => $r->synced_at?->toIso8601String(),
            ])->all()
            : [];

        return [
            'client_configured' => $clientId !== '',
            'connected' => $token !== '' && $host !== '' && $session !== '',
            'db_name' => (string) $this->settings->get('accurate_db_name'),
            'host' => $host,
            'records' => $records,
        ];
    }

    public function authorizationUrl(string $redirectUri): ?string
    {
        $clientId = trim((string) $this->settings->get('accurate_client_id'));
        if ($clientId === '') {
            return null;
        }

        return self::AUTH_BASE.'/oauth/authorize?'.http_build_query([
            'client_id' => $clientId,
            'response_type' => 'code',
            'redirect_uri' => $redirectUri,
            'scope' => 'item_view sales_invoice_save sales_invoice_view glaccount_view',
        ]);
    }

    /** @return array{ok: bool, message: string} */
    public function exchangeCode(string $code, string $redirectUri): array
    {
        $clientId = trim((string) $this->settings->get('accurate_client_id'));
        $clientSecret = trim((string) $this->settings->get('accurate_client_secret'));
        if ($clientId === '' || $clientSecret === '') {
            return ['ok' => false, 'message' => 'Client ID dan Client Secret Accurate Online belum diisi di Setelan API.'];
        }

        try {
            $tokenRes = Http::timeout(20)
                ->withBasicAuth($clientId, $clientSecret)
                ->asForm()
                ->post(self::AUTH_BASE.'/oauth/token', [
                    'code' => $code,
                    'grant_type' => 'authorization_code',
                    'redirect_uri' => $redirectUri,
                ])
                ->json();

            if (! is_array($tokenRes) || empty($tokenRes['access_token'])) {
                return ['ok' => false, 'message' => 'OAuth Accurate gagal: '.(string) ($tokenRes['error_description'] ?? $tokenRes['error'] ?? 'Token tidak dikembalikan.')];
            }

            $accessToken = (string) $tokenRes['access_token'];
            $refreshToken = (string) ($tokenRes['refresh_token'] ?? '');

            $dbList = Http::timeout(15)
                ->withToken($accessToken)
                ->get(self::AUTH_BASE.'/api/db-list.do')
                ->json();

            $firstDb = is_array($dbList['d'][0] ?? null) ? $dbList['d'][0] : null;
            $dbId = $firstDb ? (string) ($firstDb['id'] ?? '') : '';
            $dbName = $firstDb ? (string) ($firstDb['alias'] ?? $firstDb['name'] ?? 'Database Accurate') : '';

            $host = '';
            $sessionId = '';
            if ($dbId !== '') {
                $openRes = Http::timeout(15)
                    ->withToken($accessToken)
                    ->get(self::AUTH_BASE.'/api/open-db.do', ['id' => $dbId])
                    ->json();
                $host = rtrim((string) ($openRes['host'] ?? ''), '/');
                $sessionId = (string) ($openRes['session'] ?? '');
            }

            $this->settings->update([
                'accurate_access_token' => $accessToken,
                'accurate_refresh_token' => $refreshToken,
                'accurate_db_id' => $dbId,
                'accurate_db_name' => $dbName,
                'accurate_host' => $host,
                'accurate_session_id' => $sessionId,
            ]);

            return ['ok' => true, 'message' => "Accurate Online ({$dbName}) berhasil terhubung."];
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => 'Gagal menghubungi server OAuth Accurate: '.$e->getMessage()];
        }
    }

    /**
     * Tarik saldo kas dan bank terbaru langsung dari Accurate Online API.
     *
     * @return array{ok: bool, message: string, accounts: list<array<string, mixed>>, total_balance: int}
     */
    public function pullCashBankBalances(?User $actor = null): array
    {
        $token = trim((string) $this->settings->get('accurate_access_token'));
        $host = rtrim(trim((string) $this->settings->get('accurate_host')), '/');
        $session = trim((string) $this->settings->get('accurate_session_id'));

        if ($token === '' || $host === '' || $session === '') {
            return ['ok' => false, 'message' => 'Accurate Online API belum terhubung. Hubungkan OAuth Accurate di Setelan API terlebih dahulu.', 'accounts' => [], 'total_balance' => 0];
        }

        try {
            $res = Http::timeout(20)
                ->withToken($token)
                ->withHeaders(['X-Session-ID' => $session])
                ->get("{$host}/accurate/api/glaccount/list.do", [
                    'fields' => 'id,no,name,accountType,balance',
                    'filter.accountType' => 'CASH_BANK',
                    'sp.pageSize' => 50,
                ])
                ->json();
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => 'Gagal menarik saldo Kas/Bank Accurate: '.$e->getMessage(), 'accounts' => [], 'total_balance' => 0];
        }

        if (! is_array($res) || empty($res['s'])) {
            return ['ok' => false, 'message' => 'Accurate API: '.(string) (is_array($res['d'] ?? null) ? implode('; ', $res['d']) : ($res['d'] ?? 'Respon tidak valid.')), 'accounts' => [], 'total_balance' => 0];
        }

        $accounts = [];
        $total = 0;
        foreach ((array) ($res['d'] ?? []) as $row) {
            if (! is_array($row)) {
                continue;
            }
            $bal = (int) round((float) ($row['balance'] ?? 0));
            $total += $bal;
            $accounts[] = [
                'id' => (string) ($row['id'] ?? ''),
                'no' => (string) ($row['no'] ?? ''),
                'name' => (string) ($row['name'] ?? 'Akun Kas/Bank'),
                'balance' => $bal,
            ];
        }

        AccurateSyncRecord::query()->create([
            'direction' => 'pull_cashbank',
            'reference_key' => 'cashbank:'.now('Asia/Jakarta')->format('Y-m-d-Hi'),
            'summary_text' => count($accounts).' akun Kas dan Bank ditarik dari Accurate Online',
            'amount' => $total,
            'status' => 'success',
            'raw_payload' => ['accounts' => $accounts],
            'synced_by' => $actor?->id,
            'synced_at' => now(),
        ]);

        return [
            'ok' => true,
            'message' => count($accounts).' akun Kas dan Bank berhasil ditarik dari Accurate Online.',
            'accounts' => $accounts,
            'total_balance' => $total,
        ];
    }

    /**
     * Kirim rekap faktur penjualan harian per kanal ke Accurate Online (`POST /accurate/api/sales-invoice/save.do`).
     * Idempotent berdasarkan `invoice:{date}:{channel_code}` agar tidak pernah dobel posting.
     *
     * @return array{ok: bool, pushed: int, skipped: int, message: string}
     */
    public function pushDailySalesInvoices(string $date, ?User $actor = null): array
    {
        $token = trim((string) $this->settings->get('accurate_access_token'));
        $host = rtrim(trim((string) $this->settings->get('accurate_host')), '/');
        $session = trim((string) $this->settings->get('accurate_session_id'));

        if ($token === '' || $host === '' || $session === '') {
            return ['ok' => false, 'pushed' => 0, 'skipped' => 0, 'message' => 'Accurate Online API belum terhubung.'];
        }

        $day = Carbon::parse($date, 'Asia/Jakarta');
        $orders = OmnichannelOrder::query()
            ->with(['channel:id,code,name', 'items.masterSku:id,sku,accurate_code,name'])
            ->whereBetween('ordered_at', [$day->copy()->startOfDay(), $day->copy()->endOfDay()])
            ->whereNotIn('status_unified', [
                UnifiedOrderStatus::Unpaid->value,
                UnifiedOrderStatus::Cancelled->value,
            ])
            ->get();

        if ($orders->isEmpty()) {
            return ['ok' => true, 'pushed' => 0, 'skipped' => 0, 'message' => "Tidak ada pesanan lunas pada tanggal {$day->toDateString()} untuk dikirim ke Accurate."];
        }

        $groupedByChannel = $orders->groupBy(fn (OmnichannelOrder $o) => $o->channel?->code?->value ?? 'other');
        $pushed = 0;
        $skipped = 0;

        foreach ($groupedByChannel as $channelCode => $channelOrders) {
            $refKey = "invoice:{$day->toDateString()}:{$channelCode}";
            if (AccurateSyncRecord::query()->where('direction', 'push_invoice')->where('reference_key', $refKey)->where('status', 'success')->exists()) {
                $skipped++;

                continue;
            }

            $detailItems = [];
            $totalAmount = 0;
            foreach ($channelOrders as $ord) {
                $totalAmount += (int) $ord->gross_amount;
                foreach ($ord->items as $it) {
                    $code = (string) ($it->masterSku?->resolvedAccurateCode() ?: $it->sku ?: 'JUNSO');
                    $detailItems[] = [
                        'itemNo' => $code,
                        'quantity' => max(1, (int) $it->qty),
                        'unitPrice' => max(0, (int) $it->unit_price),
                    ];
                }
            }

            $channelName = $channelOrders->first()?->channel?->name ?? strtoupper($channelCode);

            try {
                $res = Http::timeout(20)
                    ->withToken($token)
                    ->withHeaders(['X-Session-ID' => $session])
                    ->post("{$host}/accurate/api/sales-invoice/save.do", [
                        'customerNo' => 'CUST-'.strtoupper($channelCode),
                        'transDate' => $day->format('d/m/Y'),
                        'description' => "Rekap Penjualan {$channelName} ({$day->toDateString()}) — {$channelOrders->count()} pesanan",
                        'detailItem' => $detailItems,
                    ])
                    ->json();

                $ok = is_array($res) && ! empty($res['s']);
                $accId = $ok ? (string) ($res['r']['id'] ?? $res['d']['id'] ?? '') : null;
                $errMsg = $ok ? null : (string) (is_array($res['d'] ?? null) ? implode('; ', $res['d']) : ($res['d'] ?? 'Gagal menyimpan faktur di Accurate.'));

                AccurateSyncRecord::query()->create([
                    'direction' => 'push_invoice',
                    'reference_key' => $refKey,
                    'accurate_id' => $accId,
                    'summary_text' => "Faktur {$channelName} {$day->toDateString()} ({$channelOrders->count()} order)",
                    'amount' => $totalAmount,
                    'status' => $ok ? 'success' : 'failed',
                    'error_message' => $errMsg,
                    'raw_payload' => is_array($res) ? $res : null,
                    'synced_by' => $actor?->id,
                    'synced_at' => now(),
                ]);

                if ($ok) {
                    $pushed++;
                }
            } catch (Throwable $e) {
                AccurateSyncRecord::query()->create([
                    'direction' => 'push_invoice',
                    'reference_key' => $refKey,
                    'summary_text' => "Faktur {$channelName} {$day->toDateString()}",
                    'amount' => $totalAmount,
                    'status' => 'failed',
                    'error_message' => $e->getMessage(),
                    'synced_by' => $actor?->id,
                    'synced_at' => now(),
                ]);
            }
        }

        if ($pushed > 0 && $actor !== null) {
            $this->activity->record(
                actor: $actor,
                module: 'Accurate Online',
                message: "Mengirim {$pushed} rekap faktur penjualan tanggal {$day->toDateString()} ke Accurate Online",
                publicMessage: 'Mengirim rekap faktur penjualan ke Accurate Online',
                link: '/accurate',
                action: 'accurate.api.push_invoices',
            );
        }

        return [
            'ok' => true,
            'pushed' => $pushed,
            'skipped' => $skipped,
            'message' => "{$pushed} faktur terkirim ke Accurate Online ({$skipped} dilewati karena sudah pernah dikirim).",
        ];
    }
}
