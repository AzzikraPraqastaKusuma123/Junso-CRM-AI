<?php

namespace Database\Seeders;

use App\Enums\ChannelCode;
use App\Enums\UnifiedOrderStatus;
use App\Models\Channel;
use App\Models\ChannelListing;
use App\Models\InventoryMovement;
use App\Models\MasterSku;
use App\Models\OmnichannelOrder;
use App\Models\SkuBundleItem;
use App\Models\User;
use App\Services\OmnichannelSyncService;
use App\Services\RfmAnalyzerService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        User::query()->firstOrCreate(
            ['email' => 'admin@junso.id'],
            [
                'name' => 'Admin Junso CRM',
                'password' => Hash::make((string) env('SEED_ADMIN_PASSWORD', 'password')),
                'email_verified_at' => now(),
            ]
        );

        /** @var OmnichannelSyncService $sync */
        $sync = app(OmnichannelSyncService::class);
        $sync->ensureDefaultChannels();

        $channels = Channel::query()->get()->keyBy(fn (Channel $c) => $c->code->value);

        $coreSkus = [
            ['sku' => 'JUNSOFW', 'name' => 'Junso Daily Face Cleanser', 'category_name' => 'Cleanser', 'price' => 279000, 'weight_grams' => 100, 'stock_on_hand' => 100],
            ['sku' => 'JUNSOSS', 'name' => 'Junso Sun Shield Spray SPF', 'category_name' => 'Sunscreen', 'price' => 389000, 'weight_grams' => 50, 'stock_on_hand' => 100],
            ['sku' => 'JUNSOTS', 'name' => 'Junso Acne Calming Toner Serum', 'category_name' => 'Serum', 'price' => 398000, 'weight_grams' => 30, 'stock_on_hand' => 100],
            ['sku' => 'JUNSOAS', 'name' => 'Junso Acne Spot Treatment', 'category_name' => 'Treatment', 'price' => 249000, 'weight_grams' => 20, 'stock_on_hand' => 100],
            ['sku' => 'JUNSOHC', 'name' => 'Junso Styling Hair Cream', 'category_name' => 'Haircare', 'price' => 289000, 'weight_grams' => 100, 'stock_on_hand' => 100],
        ];

        $skuModels = [];
        foreach ($coreSkus as $index => $row) {
            $sku = MasterSku::query()->firstOrCreate(
                ['sku' => $row['sku']],
                [
                    ...$row,
                    'product_name' => $row['name'],
                    'safety_buffer' => 2,
                    'is_bundle' => false,
                    'is_active' => true,
                    'junso_variant_id' => $index + 1,
                ]
            );

            if ($sku->wasRecentlyCreated) {
                InventoryMovement::query()->create([
                    'master_sku_id' => $sku->id,
                    'delta' => $row['stock_on_hand'],
                    'stock_after' => $row['stock_on_hand'],
                    'source' => 'seeder_initial',
                    'reference_id' => $sku->sku,
                    'note' => 'Stok awal katalog Junso',
                    'created_at' => now(),
                ]);
            }

            foreach ($channels as $code => $channel) {
                ChannelListing::query()->firstOrCreate(
                    [
                        'channel_id' => $channel->id,
                        'external_product_id' => (string) ($index + 1),
                        'external_variant_id' => (string) ($index + 1),
                    ],
                    [
                        'master_sku_id' => $sku->id,
                        'external_sku' => $sku->sku,
                        'external_name' => $sku->name,
                        'channel_price' => $sku->price,
                        'sync_stock' => true,
                        'last_synced_stock' => max(0, $sku->stock_on_hand - $sku->safety_buffer),
                        'last_synced_at' => now(),
                    ]
                );
            }

            $skuModels[$row['sku']] = $sku;
        }

        // Contoh SKU Bundle (hitung otomatis dari komponen Cleanser + Toner Serum + Acne Spot)
        $bundle = MasterSku::query()->firstOrCreate(
            ['sku' => 'JUNSO-ACNE-KIT'],
            [
                'name' => 'Junso Complete Acne Routine Kit (3-in-1)',
                'product_name' => 'Junso Complete Acne Routine Kit',
                'category_name' => 'Bundle',
                'price' => 850000,
                'weight_grams' => 150,
                'stock_on_hand' => 0,
                'safety_buffer' => 2,
                'is_bundle' => true,
                'is_active' => true,
            ]
        );

        foreach (['JUNSOFW', 'JUNSOTS', 'JUNSOAS'] as $compSku) {
            if (isset($skuModels[$compSku])) {
                SkuBundleItem::query()->firstOrCreate(
                    ['bundle_sku_id' => $bundle->id, 'component_sku_id' => $skuModels[$compSku]->id],
                    ['qty' => 1]
                );
            }
        }

        if (OmnichannelOrder::query()->count() === 0) {
            $sync->upsertNormalizedOrder($channels[ChannelCode::WebJunso->value], [
                'external_order_id' => '9001',
                'order_number' => 'JNS-20261201-0001',
                'status_unified' => UnifiedOrderStatus::Completed,
                'status_raw' => 'selesai',
                'subtotal' => 677000,
                'discount_amount' => 67700,
                'platform_fee' => 0,
                'shipping_cost' => 0,
                'gross_amount' => 609300,
                'net_payout' => 609300,
                'shipping_provider' => 'biteship',
                'shipping_service' => 'jne:reg',
                'airwaybill_number' => 'JNE-DEMO-001',
                'buyer_name' => 'Andi Pratama',
                'buyer_phone' => '081234567890',
                'buyer_email' => 'andi@example.com',
                'shipping_city' => 'Jakarta Selatan',
                'ordered_at' => now()->subDays(5)->toIso8601String(),
                'items' => [
                    ['sku' => 'JUNSOFW', 'product_name' => 'Junso Daily Face Cleanser', 'qty' => 1, 'unit_price' => 279000, 'line_total' => 279000],
                    ['sku' => 'JUNSOTS', 'product_name' => 'Junso Acne Calming Toner Serum', 'qty' => 1, 'unit_price' => 398000, 'line_total' => 398000],
                ],
            ]);

            $sync->upsertNormalizedOrder($channels[ChannelCode::Shopee->value], [
                'external_order_id' => 'SHP-261201-001',
                'order_number' => 'SHP-261201-001',
                'status_unified' => UnifiedOrderStatus::ReadyToShip,
                'status_raw' => 'READY_TO_SHIP',
                'subtotal' => 389000,
                'discount_amount' => 0,
                'platform_fee' => 25285,
                'shipping_cost' => 14000,
                'gross_amount' => 389000,
                'net_payout' => 363715,
                'shipping_provider' => 'shopee',
                'shipping_service' => 'J&T Express',
                'buyer_name' => 'Bagus Santoso',
                'buyer_phone' => '081377889900',
                'shipping_city' => 'Bandung',
                'ordered_at' => now()->subHours(4)->toIso8601String(),
                'items' => [
                    ['sku' => 'JUNSOSS', 'product_name' => 'Junso Sun Shield Spray SPF', 'qty' => 1, 'unit_price' => 389000, 'line_total' => 389000],
                ],
            ]);

            $sync->upsertNormalizedOrder($channels[ChannelCode::TikTok->value], [
                'external_order_id' => 'TTS-261201-001',
                'order_number' => 'TTS-261201-001',
                'status_unified' => UnifiedOrderStatus::ReadyToShip,
                'status_raw' => 'AWAITING_SHIPMENT',
                'subtotal' => 289000,
                'discount_amount' => 0,
                'platform_fee' => 23120,
                'shipping_cost' => 12000,
                'gross_amount' => 289000,
                'net_payout' => 265880,
                'shipping_provider' => 'tiktok',
                'shipping_service' => 'JNE Regular',
                'buyer_name' => 'Andi Pratama',
                'buyer_phone' => '6281234567890',
                'shipping_city' => 'Jakarta Selatan',
                'ordered_at' => now()->subHour()->toIso8601String(),
                'items' => [
                    ['sku' => 'JUNSOHC', 'product_name' => 'Junso Styling Hair Cream', 'qty' => 1, 'unit_price' => 289000, 'line_total' => 289000],
                ],
            ]);
        }

        app(RfmAnalyzerService::class)->recalculateAll();
    }
}
