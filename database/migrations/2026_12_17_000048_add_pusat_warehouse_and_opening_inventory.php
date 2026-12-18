<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Tambah Gudang Pusat / Kemasan agar selisih 8.661 pcs kemasan/stiker/paperbag dari
 * laporan Nilai Persediaan (01 Jan - 16 Des 2026) tercatat terpisah dari Lt.2-Lt.5
 * dan Gudang Online Shop, melengkapi 8 barang yang belum ada & kode resmi Accurate
 * (100010, 100013), serta menjaga stok e-commerce tetap terpisah 100%.
 */
return new class extends Migration
{
    public function up(): void
    {
        $now = now();

        $warehouses = [
            ['code' => 'junso_lt2', 'sort_order' => 1],
            ['code' => 'junso_lt3', 'sort_order' => 2],
            ['code' => 'junso_lt4', 'sort_order' => 3],
            ['code' => 'junso_lt5', 'sort_order' => 4],
            ['code' => 'online', 'sort_order' => 6],
            ['code' => 'event', 'sort_order' => 7],
        ];
        foreach ($warehouses as $w) {
            DB::table('warehouses')->where('code', $w['code'])->update([
                'sort_order' => $w['sort_order'],
                'updated_at' => $now,
            ]);
        }

        DB::table('warehouses')->updateOrInsert(
            ['code' => 'pusat'],
            [
                'name' => 'Gudang Pusat / Kemasan',
                'description' => 'Gudang pusat penyimpanan botol airless, box, label, stiker, dan paperbag. Terpisah dari e-commerce.',
                'is_primary' => false,
                'sort_order' => 5,
                'updated_at' => $now,
                'created_at' => DB::table('warehouses')->where('code', 'pusat')->value('created_at') ?? $now,
            ]
        );

        // Hanya jalankan kelengkapan data real pada database operasional Junso.
        if (! DB::table('master_skus')->where('sku', 'JUNSOFW')->exists()) {
            return;
        }

        // Perbaiki kode resmi Accurate untuk botol facewash (100010) dan hair cream (100013).
        foreach (['BOT-FW' => '100010', 'BOT-HC' => '100013'] as $oldCode => $officialCode) {
            $oldRow = DB::table('master_skus')->where('sku', $oldCode)->first(['id']);
            $targetExists = DB::table('master_skus')->where('sku', $officialCode)->exists();
            if ($oldRow !== null && ! $targetExists) {
                DB::table('master_skus')->where('id', $oldRow->id)->update([
                    'sku' => $officialCode,
                    'accurate_code' => $officialCode,
                    'updated_at' => $now,
                ]);
            }
        }

        // Lengkapi 8 barang kemasan yang ada di laporan Nilai Persediaan 16 Des 2026.
        $missingItems = [
            ['sku' => '100031', 'name' => 'Paperbag Junso - Kecil', 'cost_price' => 5500],
            ['sku' => '100030', 'name' => 'Stiker Junso - Bening', 'cost_price' => 16500],
            ['sku' => '100029', 'name' => 'Stiker Junso - Besar', 'cost_price' => 13000],
            ['sku' => '100028', 'name' => 'Stiker Junso - Kecil', 'cost_price' => 9500],
            ['sku' => '100011', 'name' => 'junso facewash cup', 'cost_price' => 0],
            ['sku' => '100012', 'name' => 'junso facewash plug', 'cost_price' => 0],
            ['sku' => '100015', 'name' => 'junso hair cream cup', 'cost_price' => 0],
            ['sku' => '100014', 'name' => 'junso hair cream plug', 'cost_price' => 0],
        ];
        foreach ($missingItems as $item) {
            $exists = DB::table('master_skus')
                ->where('sku', $item['sku'])
                ->orWhere('accurate_code', $item['sku'])
                ->exists();
            if (! $exists) {
                DB::table('master_skus')->insert([
                    'sku' => $item['sku'],
                    'accurate_code' => $item['sku'],
                    'name' => $item['name'],
                    'product_name' => $item['name'],
                    'category_name' => 'Kemasan',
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
            }
        }

        // Lengkapi HPP barang kemasan sesuai laporan Nilai Persediaan (01 Jan - 16 Des 2026).
        $hppMap = [
            '100023' => 7300,
            '100024' => 6500,
            '100022' => 1650,
            '100020' => 1650,
            '100021' => 1650,
            '100026' => 1908,
            '100027' => 1152,
            '100031' => 5500,
            '100030' => 16500,
            '100029' => 13000,
            '100028' => 9500,
            '100010' => 5280,
            '100013' => 5280,
        ];
        foreach ($hppMap as $code => $hpp) {
            $codeStr = (string) $code;
            DB::table('master_skus')
                ->where(function ($q) use ($codeStr): void {
                    $q->where('sku', $codeStr)->orWhere('accurate_code', $codeStr);
                })
                ->where('cost_price', 0)
                ->update(['cost_price' => $hpp, 'updated_at' => $now]);
        }

        // Isi saldo persediaan awal Gudang Pusat / Kemasan untuk 8.661 pcs selisih (total semua gudang menjadi 18.105 pcs).
        $pusatId = DB::table('warehouses')->where('code', 'pusat')->value('id');
        if ($pusatId === null || DB::table('warehouse_stocks')->where('warehouse_id', $pusatId)->exists()) {
            return;
        }

        $openingPusat = [
            '100023' => 927,
            '100024' => 938,
            '100022' => 7,
            '100021' => 535,
            '100026' => 1697,
            '100027' => 690,
            '100031' => 999,
            '100030' => 1035,
            '100029' => 994,
            '100028' => 839,
        ];
        $openingDate = '2026-12-16 09:36:00';

        foreach ($openingPusat as $code => $qty) {
            $codeStr = (string) $code;
            $skuId = DB::table('master_skus')->where('sku', $codeStr)->orWhere('accurate_code', $codeStr)->value('id');
            if ($skuId === null || $qty <= 0) {
                continue;
            }

            DB::table('warehouse_stocks')->insert([
                'warehouse_id' => $pusatId,
                'master_sku_id' => $skuId,
                'qty' => $qty,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            DB::table('inventory_movements')->insert([
                'master_sku_id' => $skuId,
                'warehouse_id' => $pusatId,
                'delta' => $qty,
                'stock_after' => $qty,
                'source' => 'warehouse_opening',
                'reference_id' => 'ACCURATE-NP-20261216:pusat:'.$codeStr,
                'note' => 'Persediaan Gudang Awal (Rekonsiliasi Nilai Persediaan 16 Des 2026)',
                'created_at' => $openingDate,
            ]);
        }
    }

    public function down(): void
    {
        DB::table('warehouses')->where('code', 'pusat')->delete();
        DB::table('warehouses')->where('code', 'online')->update(['sort_order' => 5]);
        DB::table('warehouses')->where('code', 'event')->update(['sort_order' => 6]);
    }
};
