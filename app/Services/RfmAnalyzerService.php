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
        $paidOrders = $customer->orders()
            ->whereNotIn('status_unified', [
                UnifiedOrderStatus::Cancelled->value,
                UnifiedOrderStatus::Unpaid->value,
            ]);

        $ordersCount = (clone $paidOrders)->count();
        $totalSpent = (int) (clone $paidOrders)->sum('gross_amount');
        $lastOrderedAtRaw = (clone $paidOrders)->max('ordered_at');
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
            foreach ($customers as $customer) {
                $this->recalculate($customer);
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
