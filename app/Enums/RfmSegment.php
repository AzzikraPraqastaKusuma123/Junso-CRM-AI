<?php

namespace App\Enums;

enum RfmSegment: string
{
    case Champions = 'champions';
    case LoyalVip = 'loyal_vip';
    case PotentialLoyalist = 'potential_loyalist';
    case AtRisk = 'at_risk';
    case Hibernating = 'hibernating';
    case NewCustomer = 'new';

    public function label(): string
    {
        return match ($this) {
            self::Champions => 'Champions',
            self::LoyalVip => 'Loyal / Skin Club VIP',
            self::PotentialLoyalist => 'Potential Loyalist',
            self::AtRisk => 'At Risk (Perlu Follow-up)',
            self::Hibernating => 'Hibernating',
            self::NewCustomer => 'Pelanggan Baru',
        };
    }
}
