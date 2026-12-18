<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Pisahkan penuh 6 gudang fisik / Accurate dari stok e-commerce (Website, TikTok, Shopee).
 *
 * Gudang resmi: Junso Lt.2, Junso Lt.3, Junso Lt.4, Junso Lt.5, Gudang Online Shop, dan Gudang Acara.
 * Semuanya memakai warehouse_stocks (is_primary = false), sehingga perubahan stok gudang
 * tidak pernah mengubah atau mengirim angka stok ke Website/TikTok/Shopee.
 * Bila database nyata Junso terdeteksi, saldo awal 10 Des 2026 & izin akses Zikra ikut disiapkan.
 */
return new class extends Migration
{
    public function up(): void
    {
        $now = now();
        $warehouses = [
            [
                'code' => 'junso_lt2',
                'name' => 'Junso Lt.2',
                'description' => 'Gudang lantai 2 — produk jadi & stok utama Accurate. Terpisah dari e-commerce.',
                'is_primary' => false,
                'sort_order' => 1,
            ],
            [
                'code' => 'junso_lt3',
                'name' => 'Junso Lt.3',
                'description' => 'Gudang lantai 3 — stok cadangan & operasional. Terpisah dari e-commerce.',
                'is_primary' => false,
                'sort_order' => 2,
            ],
            [
                'code' => 'junso_lt4',
                'name' => 'Junso Lt.4',
                'description' => 'Gudang lantai 4 — hardbox, label, botol kemasan & stok lantai 4.',
                'is_primary' => false,
                'sort_order' => 3,
            ],
            [
                'code' => 'junso_lt5',
                'name' => 'Junso Lt.5',
                'description' => 'Gudang lantai 5 — penyimpanan botol kemasan & lantai 5.',
                'is_primary' => false,
                'sort_order' => 4,
            ],
            [
                'code' => 'online',
                'name' => 'Gudang Online Shop',
                'description' => 'Stok fisik internal untuk packing online shop. Terpisah dari Website, TikTok Shop, dan Shopee.',
                'is_primary' => false,
                'sort_order' => 5,
            ],
            [
                'code' => 'event',
                'name' => 'Gudang Acara',
                'description' => 'Stok fisik untuk dibawa ke acara dan booth offline. Tidak masuk data e-commerce.',
                'is_primary' => false,
                'sort_order' => 6,
            ],
        ];

        foreach ($warehouses as $w) {
            DB::table('warehouses')->updateOrInsert(
                ['code' => $w['code']],
                [
                    'name' => $w['name'],
                    'description' => $w['description'],
                    'is_primary' => $w['is_primary'],
                    'sort_order' => $w['sort_order'],
                    'updated_at' => $now,
                    'created_at' => DB::table('warehouses')->where('code', $w['code'])->value('created_at') ?? $now,
                ]
            );
        }

        // Hanya jalankan seed saldo awal & izin Zikra di database operasional Junso yang sudah punya SKU real.
        if (! DB::table('master_skus')->where('sku', 'JUNSOFW')->exists()) {
            return;
        }

        $whIds = DB::table('warehouses')->pluck('id', 'code')->all();

        $ensureSku = function (array $item) use ($now): int {
            $existing = DB::table('master_skus')
                ->where('sku', $item['sku'])
                ->orWhere('accurate_code', $item['sku'])
                ->first(['id', 'cost_price']);

            if ($existing !== null) {
                if ((int) $existing->cost_price === 0 && ($item['cost_price'] ?? 0) > 0) {
                    DB::table('master_skus')->where('id', $existing->id)->update([
                        'cost_price' => $item['cost_price'],
                        'updated_at' => $now,
                    ]);
                }

                return (int) $existing->id;
            }

            return (int) DB::table('master_skus')->insertGetId([
                'sku' => $item['sku'],
                'accurate_code' => $item['sku'],
                'name' => $item['name'],
                'product_name' => $item['name'],
                'category_name' => $item['category_name'],
                'item_type' => 'INV',
                'unit' => 'PCS',
                'price' => 0,
                'cost_price' => $item['cost_price'],
                'packaging_cost' => 0,
                'weight_grams' => 0,
                'stock_on_hand' => 0,
                'safety_buffer' => 0,
                'is_bundle' => false,
                'is_sellable' => false,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        };

        $seedRows = [
            ['sku' => '100039', 'name' => 'Hardbox', 'category_name' => 'Kemasan', 'cost_price' => 69000, 'qty' => ['junso_lt4' => 45]],
            ['sku' => 'JUNSOAS', 'name' => 'JUNSO ACNE SPOT TREATMENT', 'category_name' => 'Acne Spot', 'cost_price' => 49364, 'qty' => ['junso_lt2' => 189, 'junso_lt3' => 34, 'junso_lt4' => 9]],
            ['sku' => '100033', 'name' => 'JUNSO ACNE SPOT TREATMENT 2', 'category_name' => 'Skincare', 'cost_price' => 49364, 'qty' => ['junso_lt2' => 300]],
            ['sku' => 'JUNSOFW', 'name' => 'JUNSO FACEWASH', 'category_name' => 'Face Cleanser', 'cost_price' => 42735, 'qty' => ['junso_lt2' => 897, 'junso_lt3' => 40]],
            ['sku' => 'JUNSOHC', 'name' => 'JUNSO HAIR CREAM', 'category_name' => 'Hair Cream', 'cost_price' => 52153, 'qty' => ['junso_lt2' => 196, 'junso_lt3' => 23, 'junso_lt4' => 7]],
            ['sku' => 'JUNSOSS', 'name' => 'JUNSO SUN SCREEN SPRAY', 'category_name' => 'Sunscreen', 'cost_price' => 64252, 'qty' => ['junso_lt2' => 185, 'junso_lt3' => 43, 'junso_lt4' => 5]],
            ['sku' => 'JUNSOSS2', 'name' => 'JUNSO SUN SCREEN SPRAY 2', 'category_name' => 'Skincare', 'cost_price' => 64252, 'qty' => ['junso_lt2' => 220, 'junso_lt3' => 46]],
            ['sku' => 'JUNSOTS', 'name' => 'JUNSO TONER SERUM', 'category_name' => 'Toner Serum', 'cost_price' => 61477, 'qty' => ['junso_lt2' => 220, 'junso_lt3' => 14, 'junso_lt4' => 10]],
            ['sku' => 'JUNSOTS2', 'name' => 'JUNSO TONER SERUM 2', 'category_name' => 'Skincare', 'cost_price' => 61477, 'qty' => ['junso_lt2' => 270, 'junso_lt3' => 17, 'junso_lt4' => 3]],
            ['sku' => '100032', 'name' => 'Label acne spot', 'category_name' => 'Kemasan', 'cost_price' => 1935, 'qty' => ['junso_lt4' => 645]],
            ['sku' => '100035', 'name' => 'Parfum', 'category_name' => 'Umum', 'cost_price' => 50000, 'qty' => ['junso_lt3' => 23, 'junso_lt4' => 5]],
            ['sku' => 'BOT-FW', 'name' => 'junso facewash bottle', 'category_name' => 'Kemasan', 'cost_price' => 5280, 'qty' => ['junso_lt4' => 2999]],
            ['sku' => 'BOT-HC', 'name' => 'junso hair cream bottle', 'category_name' => 'Kemasan', 'cost_price' => 5280, 'qty' => ['junso_lt5' => 2999]],
        ];

        $hasAnyWarehouseStock = DB::table('warehouse_stocks')->exists();
        if (! $hasAnyWarehouseStock) {
            foreach ($seedRows as $row) {
                $skuId = $ensureSku($row);
                foreach ($row['qty'] as $whCode => $qty) {
                    $whId = $whIds[$whCode] ?? null;
                    if ($whId === null || $qty <= 0) {
                        continue;
                    }

                    DB::table('warehouse_stocks')->insert([
                        'warehouse_id' => $whId,
                        'master_sku_id' => $skuId,
                        'qty' => $qty,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);

                    DB::table('inventory_movements')->insert([
                        'master_sku_id' => $skuId,
                        'warehouse_id' => $whId,
                        'delta' => $qty,
                        'stock_after' => $qty,
                        'source' => 'warehouse_input',
                        'reference_id' => 'ACCURATE-20261210:'.$whCode.':'.$row['sku'],
                        'note' => 'Saldo awal Accurate Per Tgl. 10 Des 2026 (terpisah dari e-commerce)',
                        'created_at' => $now,
                    ]);
                }
            }
        }

        // Beri akun Azzikra Praqasta Kusuma (Zikra) izin input barang & gudang (HPP tetap khusus Owner).
        $zikra = DB::table('users')->where('email', 'azzikrapraqasta@junso.id')->first(['id']);
        if ($zikra !== null) {
            $adminId = DB::table('users')->where('role', 'administrator')->orderBy('id')->value('id');
            foreach (['stock.manage', 'products.edit', 'warehouse.manage'] as $perm) {
                DB::table('user_permissions')->updateOrInsert(
                    ['user_id' => $zikra->id, 'permission' => $perm],
                    ['granted_by' => $adminId, 'updated_at' => $now, 'created_at' => $now]
                );
            }
        }
    }

    public function down(): void
    {
        // Pertahankan data operasional apabila rollback tidak sengaja dijalankan.
        DB::table('warehouses')->whereIn('code', ['junso_lt2', 'junso_lt3', 'junso_lt4', 'junso_lt5'])->delete();
        DB::table('warehouses')->where('code', 'online')->update(['name' => 'Toko Online', 'is_primary' => true, 'sort_order' => 1]);
        DB::table('warehouses')->where('code', 'event')->update(['name' => 'Acara Event', 'is_primary' => false, 'sort_order' => 2]);
    }
};
