<?php

namespace App\Services;

use App\Enums\UnifiedOrderStatus;
use App\Models\Channel;
use App\Models\LiveSession;
use App\Models\OmnichannelOrder;
use App\Models\OmnichannelOrderItem;
use App\Models\SalesTarget;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;

/**
 * Target Penjualan Bulanan/Mingguan per Kanal dan Host LIVE + Kalkulasi Komisi/Bonus Host LIVE.
 * Isolasi keuangan ketat: GMV, Target GMV, dan nominal Rupiah Komisi/Bonus HANYA tampil untuk Owner.
 */
class SalesTargetService
{
    public function __construct(private readonly ActivityService $activity) {}

    /** @return array<string, mixed> */
    public function dashboard(string $periodMonth, bool $canViewFinancials): array
    {
        if (! preg_match('/^\d{4}-\d{2}$/', $periodMonth)) {
            $periodMonth = now('Asia/Jakarta')->format('Y-m');
        }

        $start = Carbon::createFromFormat('Y-m-d', $periodMonth.'-01', 'Asia/Jakarta')->startOfMonth();
        $end = $start->copy()->endOfMonth();

        // Data realisasi per kanal dari pesanan lunas
        $channels = Channel::query()->get()->keyBy('id');
        $paidOrders = OmnichannelOrder::query()
            ->whereBetween('ordered_at', [$start, $end])
            ->whereNotIn('status_unified', [
                UnifiedOrderStatus::Unpaid->value,
                UnifiedOrderStatus::Cancelled->value,
            ])
            ->get(['id', 'channel_id', 'gross_amount']);

        $orderIds = $paidOrders->pluck('id')->all();
        $unitsByOrder = $orderIds === []
            ? []
            : OmnichannelOrderItem::query()
                ->whereIn('omnichannel_order_id', $orderIds)
                ->selectRaw('omnichannel_order_id, SUM(qty) as qty_sum')
                ->groupBy('omnichannel_order_id')
                ->pluck('qty_sum', 'omnichannel_order_id')
                ->all();

        $channelActuals = ['all' => ['units' => 0, 'gmv' => 0, 'orders' => 0]];
        foreach ($paidOrders as $o) {
            $code = $channels[$o->channel_id]?->code?->value ?? 'other';
            $u = (int) ($unitsByOrder[$o->id] ?? 0);
            $g = (int) $o->gross_amount;
            $channelActuals['all']['units'] += $u;
            $channelActuals['all']['gmv'] += $g;
            $channelActuals['all']['orders']++;

            if (! isset($channelActuals[$code])) {
                $channelActuals[$code] = ['units' => 0, 'gmv' => 0, 'orders' => 0];
            }
            $channelActuals[$code]['units'] += $u;
            $channelActuals[$code]['gmv'] += $g;
            $channelActuals[$code]['orders']++;
        }

        // Data realisasi Host LIVE dari tabel `live_sessions`
        $hostActuals = [];
        if (Schema::hasTable('live_sessions')) {
            $sessions = LiveSession::query()
                ->whereBetween('started_at', [$start, $end])
                ->get(['host_name', 'units_sold', 'orders_count', 'gmv', 'views_total']);

            foreach ($sessions as $s) {
                $hostKey = mb_strtolower(trim((string) ($s->host_name ?: 'host')));
                if (! isset($hostActuals[$hostKey])) {
                    $hostActuals[$hostKey] = [
                        'host_name' => trim((string) ($s->host_name ?: 'Host')),
                        'sessions' => 0,
                        'units' => 0,
                        'orders' => 0,
                        'gmv' => 0,
                        'views' => 0,
                    ];
                }
                $hostActuals[$hostKey]['sessions']++;
                $hostActuals[$hostKey]['units'] += (int) $s->units_sold;
                $hostActuals[$hostKey]['orders'] += (int) $s->orders_count;
                $hostActuals[$hostKey]['gmv'] += (int) $s->gmv;
                $hostActuals[$hostKey]['views'] += (int) $s->views_total;
            }
        }

        $targets = Schema::hasTable('sales_targets')
            ? SalesTarget::query()->where('period_month', $periodMonth)->orderBy('scope_type')->orderBy('scope_label')->get()
            : collect();

        $channelRows = [];
        $hostRows = [];
        $totalHostBonus = 0;

        foreach ($targets as $t) {
            if ($t->scope_type === 'host') {
                $hk = mb_strtolower(trim($t->scope_key));
                $act = $hostActuals[$hk] ?? ['sessions' => 0, 'units' => 0, 'orders' => 0, 'gmv' => 0, 'views' => 0];
                $unitPct = $t->target_units > 0 ? round(($act['units'] / $t->target_units) * 100, 1) : 0.0;
                $gmvPct = $t->target_gmv > 0 ? round(($act['gmv'] / $t->target_gmv) * 100, 1) : 0.0;
                $achievePct = $t->target_gmv > 0 ? $gmvPct : $unitPct;
                $eligibleBonus = $achievePct >= max(0, (int) $t->min_achievement_pct);

                $gmvBonus = (int) round(($act['gmv'] * (int) $t->commission_rate_bps) / 10000);
                $unitBonus = $act['units'] * (int) $t->bonus_per_unit;
                $estimatedBonus = $eligibleBonus ? ($gmvBonus + $unitBonus) : 0;
                $totalHostBonus += $estimatedBonus;

                $hostRows[] = [
                    'id' => $t->id,
                    'scope_key' => $t->scope_key,
                    'scope_label' => $t->scope_label,
                    'sessions_count' => $act['sessions'],
                    'target_units' => (int) $t->target_units,
                    'actual_units' => $act['units'],
                    'unit_progress_pct' => $unitPct,
                    'target_gmv' => $canViewFinancials ? (int) $t->target_gmv : null,
                    'actual_gmv' => $canViewFinancials ? $act['gmv'] : null,
                    'gmv_progress_pct' => $canViewFinancials ? $gmvPct : null,
                    'commission_percent' => round(((int) $t->commission_rate_bps) / 100, 2),
                    'bonus_per_unit' => $canViewFinancials ? (int) $t->bonus_per_unit : null,
                    'min_achievement_pct' => (int) $t->min_achievement_pct,
                    'eligible_bonus' => $eligibleBonus,
                    'estimated_bonus' => $canViewFinancials ? $estimatedBonus : null,
                ];
            } else {
                $ck = strtolower(trim($t->scope_key));
                $act = $channelActuals[$ck] ?? ['units' => 0, 'gmv' => 0, 'orders' => 0];
                $unitPct = $t->target_units > 0 ? round(($act['units'] / $t->target_units) * 100, 1) : 0.0;
                $gmvPct = $t->target_gmv > 0 ? round(($act['gmv'] / $t->target_gmv) * 100, 1) : 0.0;

                $channelRows[] = [
                    'id' => $t->id,
                    'scope_type' => $t->scope_type,
                    'scope_key' => $t->scope_key,
                    'scope_label' => $t->scope_label,
                    'actual_orders' => $act['orders'],
                    'target_units' => (int) $t->target_units,
                    'actual_units' => $act['units'],
                    'unit_progress_pct' => $unitPct,
                    'target_gmv' => $canViewFinancials ? (int) $t->target_gmv : null,
                    'actual_gmv' => $canViewFinancials ? $act['gmv'] : null,
                    'gmv_progress_pct' => $canViewFinancials ? $gmvPct : null,
                ];
            }
        }

        return [
            'ok' => true,
            'period_month' => $periodMonth,
            'can_view_financials' => $canViewFinancials,
            'channel_targets' => $channelRows,
            'host_targets' => $hostRows,
            'detected_hosts' => array_values(array_map(static fn (array $h): array => [
                'host_name' => $h['host_name'],
                'sessions' => $h['sessions'],
                'units' => $h['units'],
                'gmv' => $canViewFinancials ? $h['gmv'] : null,
            ], $hostActuals)),
            'total_host_bonus' => $canViewFinancials ? $totalHostBonus : null,
        ];
    }

    /** @param array<string, mixed> $data */
    public function upsert(array $data, User $actor): SalesTarget
    {
        $scopeType = (string) $data['scope_type'];
        $scopeKey = mb_strtolower(trim((string) $data['scope_key']));
        $commissionBps = isset($data['commission_percent'])
            ? max(0, min(5000, (int) round(((float) $data['commission_percent']) * 100)))
            : 0;

        $target = SalesTarget::query()->updateOrCreate(
            [
                'period_month' => (string) $data['period_month'],
                'scope_type' => $scopeType,
                'scope_key' => $scopeKey,
            ],
            [
                'scope_label' => trim((string) $data['scope_label']),
                'target_units' => max(0, (int) ($data['target_units'] ?? 0)),
                'target_gmv' => max(0, (int) ($data['target_gmv'] ?? 0)),
                'commission_rate_bps' => $commissionBps,
                'bonus_per_unit' => max(0, (int) ($data['bonus_per_unit'] ?? 0)),
                'min_achievement_pct' => max(0, min(100, (int) ($data['min_achievement_pct'] ?? 80))),
                'notes' => isset($data['notes']) ? trim((string) $data['notes']) : null,
                'created_by' => $actor->id,
            ],
        );

        $this->activity->record(
            actor: $actor,
            module: 'Target dan KPI',
            message: "Menyimpan target {$target->scope_label} periode {$target->period_month}",
            publicMessage: "Memperbarui target penjualan {$target->scope_label}",
            link: '/sales-analytics',
            action: 'sales_targets.save',
        );

        return $target;
    }

    public function delete(SalesTarget $target, User $actor): void
    {
        $label = $target->scope_label;
        $target->delete();

        $this->activity->record(
            actor: $actor,
            module: 'Target dan KPI',
            message: "Menghapus target {$label}",
            publicMessage: "Menghapus target {$label}",
            link: '/sales-analytics',
            action: 'sales_targets.delete',
        );
    }
}
