<?php

namespace App\Services;

use App\Enums\RfmSegment;
use App\Enums\UnifiedOrderStatus;
use App\Models\CrmCustomer;
use Illuminate\Support\Carbon;

/**
 * Menghitung ulang metrik belanja (Recency, Frequency, Monetary) dan mengklasifikasikan
 * segmen RFM pelanggan secara konsisten lintas seluruh kanal penjualan.
 */
class RfmAnalyzerService
{
    public function recalculate(CrmCustomer $customer): CrmCustomer
    {
        $agg = $customer->orders()
            ->where('is_sample', false)
            ->whereNotIn('status_unified', [
                UnifiedOrderStatus::Cancelled->value,
                UnifiedOrderStatus::Unpaid->value,
            ])
            ->selectRaw('COUNT(*) as orders_count, COALESCE(SUM(gross_amount), 0) as total_spent, MAX(ordered_at) as last_ordered_at')
            ->first();

        $ordersCount = (int) ($agg?->orders_count ?? 0);
        $totalSpent = (int) ($agg?->total_spent ?? 0);
        $lastOrderedAtRaw = $agg?->last_ordered_at;
        $lastOrderAt = $lastOrderedAtRaw !== null ? Carbon::parse((string) $lastOrderedAtRaw) : null;

        $segment = $this->classify(
            ordersCount: $ordersCount,
            totalSpent: $totalSpent,
            lastOrderAt: $lastOrderAt,
            membershipStatus: $customer->membership_status,
        );

        $customer->update([
            'orders_count' => $ordersCount,
            'total_spent' => $totalSpent,
            'last_order_at' => $lastOrderAt,
            'rfm_segment' => $segment,
        ]);

        return $customer->refresh();
    }

    public function recalculateAll(): int
    {
        $updated = 0;

        CrmCustomer::query()->chunkById(100, function ($customers) use (&$updated): void {
            $ids = $customers->pluck('id')->all();
            $aggByCustomer = \Illuminate\Support\Facades\DB::table('omnichannel_orders')
                ->whereIn('crm_customer_id', $ids)
                ->where('is_sample', false)
                ->whereNotIn('status_unified', [
                    UnifiedOrderStatus::Cancelled->value,
                    UnifiedOrderStatus::Unpaid->value,
                ])
                ->groupBy('crm_customer_id')
                ->selectRaw('crm_customer_id, COUNT(*) as orders_count, COALESCE(SUM(gross_amount), 0) as total_spent, MAX(ordered_at) as last_ordered_at')
                ->get()
                ->keyBy('crm_customer_id');

            foreach ($customers as $customer) {
                $agg = $aggByCustomer->get($customer->id);
                $ordersCount = (int) ($agg->orders_count ?? 0);
                $totalSpent = (int) ($agg->total_spent ?? 0);
                $lastOrderAt = ! empty($agg->last_ordered_at) ? Carbon::parse((string) $agg->last_ordered_at) : null;

                $segment = $this->classify(
                    ordersCount: $ordersCount,
                    totalSpent: $totalSpent,
                    lastOrderAt: $lastOrderAt,
                    membershipStatus: $customer->membership_status,
                );

                $customer->update([
                    'orders_count' => $ordersCount,
                    'total_spent' => $totalSpent,
                    'last_order_at' => $lastOrderAt,
                    'rfm_segment' => $segment,
                ]);
                $updated++;
            }
        });

        return $updated;
    }

    public function classify(
        int $ordersCount,
        int $totalSpent,
        ?Carbon $lastOrderAt,
        ?string $membershipStatus = null,
    ): RfmSegment {
        $isActiveVip = strtolower((string) $membershipStatus) === 'active';

        if ($ordersCount <= 0 || $lastOrderAt === null) {
            return $isActiveVip ? RfmSegment::LoyalVip : RfmSegment::NewCustomer;
        }

        $daysSince = max(0, (int) $lastOrderAt->diffInDays(now()));

        if ($daysSince <= 30 && $ordersCount >= 4 && $totalSpent >= 1_500_000) {
            return RfmSegment::Champions;
        }

        if ($isActiveVip && $daysSince <= 90) {
            return RfmSegment::LoyalVip;
        }

        if ($ordersCount >= 3 && $daysSince <= 60) {
            return RfmSegment::LoyalVip;
        }

        if ($ordersCount >= 2 && $daysSince <= 60) {
            return RfmSegment::PotentialLoyalist;
        }

        if ($ordersCount === 1 && $daysSince <= 45) {
            return RfmSegment::NewCustomer;
        }

        if (($ordersCount >= 2 && $daysSince <= 120) || ($ordersCount === 1 && $daysSince <= 90)) {
            return RfmSegment::AtRisk;
        }

        return RfmSegment::Hibernating;
    }
}
