<?php

namespace Tests\Feature;

use App\Enums\ChannelCode;
use App\Enums\Permission;
use App\Enums\UnifiedOrderStatus;
use App\Enums\UserRole;
use App\Models\Channel;
use App\Models\ErpExpense;
use App\Models\InventoryMovement;
use App\Models\MasterSku;
use App\Models\OmnichannelOrder;
use App\Models\User;
use App\Support\SpreadsheetReader;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Tests\TestCase;
use ZipArchive;

class AccurateReportImportTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::query()->create([
            'name' => 'Owner Test',
            'email' => 'owner-acc@example.test',
            'role' => UserRole::Owner,
            'password' => 'Rahasia1234',
        ]);
    }

    public function test_multi_sheet_faktur_penjualan_updates_skus_stock_and_orders_idempotently(): void
    {
        $fw = MasterSku::query()->create([
            'sku' => 'JUNSOFW',
            'accurate_code' => 'JUNSOFW',
            'name' => 'Junso Daily Face Cleanser',
            'product_name' => 'Junso Daily Face Cleanser',
            'category_name' => 'Skincare',
            'price' => 279000,
            'stock_on_hand' => 945,
            'safety_buffer' => 2,
            'is_sellable' => true,
            'is_active' => true,
        ]);

        // Awalnya masih false (seperti hasil sync awal sebelumnya), harus jadi true setelah faktur jual ditemukan.
        $ss2 = MasterSku::query()->create([
            'sku' => 'JUNSOSS2',
            'accurate_code' => 'JUNSOSS2',
            'name' => 'JUNSO SUN SCREEN SPRAY 2',
            'product_name' => 'JUNSO SUN SCREEN SPRAY 2',
            'category_name' => 'Skincare',
            'price' => 389000,
            'stock_on_hand' => 274,
            'safety_buffer' => 10,
            'is_sellable' => false,
            'is_active' => true,
        ]);

        $hardbox = MasterSku::query()->create([
            'sku' => '100039',
            'accurate_code' => '100039',
            'name' => 'Hardbox',
            'product_name' => 'Hardbox',
            'category_name' => 'Umum',
            'price' => 0,
            'stock_on_hand' => 50,
            'safety_buffer' => 10,
            'is_sellable' => false,
            'is_active' => true,
        ]);

        // Baseline stok fisik Accurate dicatat 04 Des 2026 -> faktur sebelum 04 Des tidak memotong stok lagi.
        foreach ([$fw, $ss2, $hardbox] as $sku) {
            InventoryMovement::query()->create([
                'master_sku_id' => $sku->id,
                'delta' => $sku->stock_on_hand,
                'stock_after' => $sku->stock_on_hand,
                'source' => 'accurate_sync',
                'reference_id' => $sku->sku,
                'note' => 'Baseline 4 Des',
                'created_at' => Carbon::create(2026, 12, 4, 8, 30, 0, 'Asia/Jakarta')->utc(),
            ]);
        }

        // Order TikTok yang sudah ditarik via API sebelumnya: tidak boleh dobel order atau dobel potong stok.
        $tiktok = Channel::query()->create([
            'code' => ChannelCode::TikTok,
            'name' => 'TikTok Shop',
            'mode' => 'live',
            'is_active' => true,
        ]);
        OmnichannelOrder::query()->create([
            'channel_id' => $tiktok->id,
            'external_order_id' => '585418625425769845',
            'order_number' => '585418625425769845',
            'status_unified' => UnifiedOrderStatus::Completed,
            'status_raw' => 'COMPLETED',
            'gross_amount' => 1076767,
            'net_payout' => 980000,
            'buyer_name' => 's***si',
            'ordered_at' => Carbon::create(2026, 8, 7, 12, 0, 0, 'Asia/Jakarta')->utc(),
        ]);

        $xlsxPath = $this->buildMultiSheetWorkbook([
            'Faktur Penjualan - Default' => $this->invoiceSheetRows(
                invoiceNo: 'SI.2026.12.00008',
                dateStr: '06 Des 2026',
                customer: 'Sarah (The American Club)',
                courier: '',
                total: 549000,
                items: [
                    ['JUNSOFW', 'JUNSO FACEWASH', 1, 279000, 0, 279000],
                    ['JUNSOSS2', 'JUNSO SUN SCREEN SPRAY 2', 1, 389000, 0, 389000],
                    ['100039', 'Hardbox', 1, 69000, 0, 69000],
                    ['100035', 'Parfum', 1, 0, 0, 0],
                ],
            ),
            'Faktur Penjualan - Default 2' => $this->invoiceSheetRows(
                invoiceNo: 'SI.2026.08.00008',
                dateStr: '07 Agt 2026',
                customer: 'Sanusi - Tiktok',
                courier: 'JNT',
                total: 1067466,
                items: [
                    ['JUNSOFW', 'JUNSO FACEWASH', 2, 279000, 24267, 533733],
                ],
            ),
            'Faktur Penjualan - Default 3' => $this->invoiceSheetRows(
                invoiceNo: 'SI.2026.08.00007',
                dateStr: '07 Agt 2026',
                customer: 'Meilany - Shopee',
                courier: 'AnterAja Sameday',
                total: 1894000,
                items: [
                    ['JUNSOFW', 'JUNSO FACEWASH', 4, 279000, 0, 1116000],
                    ['JUNSOSS2', 'JUNSO SUN SCREEN SPRAY 2', 2, 389000, 0, 778000],
                ],
            ),
        ]);

        $this->assertCount(3, SpreadsheetReader::xlsxSheets($xlsxPath));

        $upload = new UploadedFile($xlsxPath, 'faktur.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);

        $this->actingAs($this->owner)
            ->post('/inventory/import-accurate', ['csv_file' => $upload])
            ->assertRedirect()
            ->assertSessionHas('success');

        // Hanya faktur 06 Des (setelah baseline 04 Des) yang memotong stok! Faktur Agustus (Shopee/TikTok lama) tidak memotong ulang.
        $this->assertSame(944, $fw->fresh()->stock_on_hand);
        $this->assertSame(273, $ss2->fresh()->stock_on_hand);
        $this->assertTrue($ss2->fresh()->is_sellable);
        $this->assertSame(49, $hardbox->fresh()->stock_on_hand);
        $this->assertFalse($hardbox->fresh()->is_sellable);

        // Parfum (100035) otomatis dibuat di master_skus.
        $parfum = MasterSku::query()->where('accurate_code', '100035')->first();
        $this->assertNotNull($parfum);
        $this->assertFalse($parfum->is_sellable);

        // 2 order baru masuk (SI.2026.12.00008 offline & SI.2026.08.00007 shopee), sedangkan Sanusi (SI.2026.08.00008) dilewati karena sudah ada di API TikTok.
        $this->assertDatabaseHas('omnichannel_orders', ['external_order_id' => 'SI.2026.12.00008']);
        $this->assertDatabaseHas('omnichannel_orders', ['external_order_id' => 'SI.2026.08.00007']);
        $this->assertDatabaseMissing('omnichannel_orders', ['external_order_id' => 'SI.2026.08.00008']);

        // Upload ulang file yang sama -> idempoten, stok TIDAK terpotong kedua kali!
        $uploadAgain = new UploadedFile($xlsxPath, 'faktur.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
        $this->actingAs($this->owner)
            ->post('/inventory/import-accurate', ['csv_file' => $uploadAgain])
            ->assertRedirect();

        $this->assertSame(944, $fw->fresh()->stock_on_hand);
        $this->assertSame(273, $ss2->fresh()->stock_on_hand);
        $this->assertSame(49, $hardbox->fresh()->stock_on_hand);

        // Upload Penjualan Pelanggan per Barang untuk 01–09 Des 2026:
        // JUNSOFW 2 pcs total -> 1 sudah dipotong faktur SI.2026.12.00008, jadi sisa 1 pcs yang dipotong!
        $summaryPath = $this->buildMultiSheetWorkbook([
            'Sheet1' => [
                ['', 'Pt Prima Indah Esthera'],
                ['', 'Penjualan Pelanggan per Barang'],
                ['', 'Dari 01 Des 2026 s/d 09 Des 2026'],
                ['', 'Cabang : [Semua Cabang]'],
                ['', '', 'Pelanggan', 'Nama Barang', 'Satuan', 'Kuantitas', 'Penjualan'],
                ['', '', 'Sarah (The American Club)', 'JUNSO FACEWASH', 'PCS', '2', '415660'],
                ['', '', '', 'Total Nama Barang', '', '2', '415660'],
                ['', '', 'Total Pelanggan', '', '', '2', '415660'],
            ],
        ]);
        $summaryUpload = new UploadedFile($summaryPath, 'penjualan.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
        $this->actingAs($this->owner)
            ->post('/inventory/import-accurate', ['csv_file' => $summaryUpload])
            ->assertRedirect();

        $this->assertSame(943, $fw->fresh()->stock_on_hand);
    }

    public function test_histori_bank_import_records_expenses_and_skips_transfers_idempotently(): void
    {
        $bankPath = $this->buildMultiSheetWorkbook([
            'Sheet1' => [
                ['', 'Pt Prima Indah Esthera'],
                ['', 'Histori Bank'],
                ['', 'Dari 01 Des 2026 s/d 09 Des 2026'],
                ['', 'Bank : Pettycash Lisa'],
                ['', 'Tanggal', '', '', 'No Bukti #', '', '', '', 'No. Trans #', '', 'Tipe Transaksi', '', 'Keterangan', '', '', '', '', '', '', 'Debit', '', '', 'Kredit', '', 'Saldo Akhir'],
                ['', '46357', '', '', 'JV.2026.12.00006', '', '', '', 'BT.2026.12.00002', '', 'Transfer Bank', '', 'Topup Pettycash Lisa', '', '', '', '', '', '', '1500000', '', '', '0', '', '1500000'],
                ['', '46357', '', '', 'JV.2026.12.00007', '', '', '', '1101010101.2026.12.00001', '', 'Pembayaran', '', 'Pembayaran Beban Iklan & Promosi', '', '', '', '', '', '', '0', '', '', '500000', '', '1000000'],
                ['', '46361', '', '', 'JV.2026.12.00013', '', '', '', '1101010102.2026.12.00003', '', 'Pembayaran', '', 'Pembayaran beban marketing', '', '', '', '', '', '', '0', '', '', '15000', '', '873000'],
                ['', 'ACCURATE Accounting System Report'],
            ],
        ]);

        $upload = new UploadedFile($bankPath, 'histori-bank.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);

        $this->actingAs($this->owner)
            ->post('/finance/import-accurate', ['csv_file' => $upload])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertSame(2, ErpExpense::query()->count());
        $this->assertDatabaseHas('erp_expenses', [
            'title' => 'Pembayaran Beban Iklan & Promosi',
            'amount' => 500000,
            'category' => 'marketing',
        ]);
        $marketing = ErpExpense::query()->where('title', 'Pembayaran beban marketing')->first();
        $this->assertNotNull($marketing);
        $this->assertSame(15000, $marketing->amount);
        $this->assertSame('2026-12-05', $marketing->expense_date->toDateString());
        $this->assertDatabaseMissing('erp_expenses', [
            'title' => 'Topup Pettycash Lisa',
        ]);

        // Upload ulang -> tetap 2 record.
        $upload2 = new UploadedFile($bankPath, 'histori-bank.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
        $this->actingAs($this->owner)
            ->post('/finance/import-accurate', ['csv_file' => $upload2])
            ->assertRedirect();

        $this->assertSame(2, ErpExpense::query()->count());
    }

    public function test_manual_accurate_format_inputs_for_sku_invoice_and_bank_expense(): void
    {
        $offline = Channel::query()->create([
            'code' => ChannelCode::OfflineEvent,
            'name' => 'Event / Acara (Offline)',
            'mode' => 'manual',
            'is_active' => true,
        ]);

        // 1. Input Barang & Jasa persis format Accurate (Kategori, Kode Barang, Jenis, Satuan, Harga, Stok, Akun)
        $this->actingAs($this->owner)
            ->post('/inventory/skus', [
                'sku' => 'JUNSO-NEW',
                'accurate_code' => '100099',
                'name' => 'Junso Serum Baru',
                'category_name' => 'Skincare',
                'item_type' => 'INV',
                'unit' => 'Botol',
                'price' => 320000,
                'cost_price' => 85000,
                'packaging_cost' => 6000,
                'stock_on_hand' => 25,
                'safety_buffer' => 2,
                'is_bundle' => false,
                'is_sellable' => true,
                'is_active' => true,
                'accounting_codes' => [
                    'barang_terkirim' => '110402',
                    'pembelian_belum_tertagih' => '210203',
                    'penjualan' => '400099',
                    'diskon_penjualan' => '400004',
                    'retur_penjualan' => '400003',
                    'retur_pembelian' => '110401',
                ],
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $createdSku = MasterSku::query()->where('sku', 'JUNSO-NEW')->firstOrFail();
        $this->assertSame('100099', $createdSku->accurate_code);
        $this->assertSame('Botol', $createdSku->unit);
        $this->assertSame('400099', $createdSku->resolvedAccountingCodes()['penjualan']);

        // 2. Input Faktur Penjualan manual persis Accurate (No. Faktur SI.*, Tgl Faktur, Syarat Pembayaran, Jasa Pengiriman, Diskon per item)
        $this->actingAs($this->owner)
            ->post('/orders/manual', [
                'channel_id' => $offline->id,
                'status' => 'completed',
                'order_number' => 'SI.2026.12.00099',
                'ordered_at' => '2026-12-07',
                'payment_method' => 'C.O.D',
                'shipping_provider' => 'SPX',
                'buyer_name' => 'Andi (Accurate)',
                'shipping_city' => 'Jakarta Selatan',
                'discount_amount' => 0,
                'items' => [[
                    'master_sku_id' => $createdSku->id,
                    'qty' => 2,
                    'unit_price' => 320000,
                    'discount_amount' => 40000,
                ]],
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $order = OmnichannelOrder::query()->where('order_number', 'SI.2026.12.00099')->firstOrFail();
        $this->assertSame(600000, $order->gross_amount);
        $this->assertSame('SPX', $order->shipping_provider);
        $this->assertSame('C.O.D', $order->shipping_service);
        $this->assertSame('2026-12-07', $order->ordered_at->timezone('Asia/Jakarta')->toDateString());

        // 3. Input Biaya Bank manual persis Accurate (No Bukti JV.*, No. Trans, Bank/Kas)
        $this->actingAs($this->owner)
            ->post('/finance/expenses', [
                'expense_date' => '2026-12-08',
                'voucher_no' => 'JV.2026.12.00099',
                'transaction_no' => '1101010102.2026.12.00009',
                'bank_name' => 'Pettycash Lisa',
                'category' => 'marketing',
                'title' => 'Pembayaran beban iklan IG',
                'amount' => 125000,
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $expense = ErpExpense::query()->where('title', 'Pembayaran beban iklan IG')->firstOrFail();
        $this->assertStringContainsString('[Accurate JV.2026.12.00099] Pettycash Lisa', (string) $expense->note);
    }

    public function test_karyawan_with_permissions_can_input_orders_and_import_excel_while_omzet_stays_hidden(): void
    {
        $karyawan = User::query()->create([
            'name' => 'Staf Karyawan',
            'email' => 'karyawan-input@example.test',
            'role' => UserRole::Karyawan,
            'password' => 'Rahasia1234',
        ]);
        $karyawan->syncPermissions([Permission::OrdersManage, Permission::ProductsEdit], $this->owner);

        $offline = Channel::query()->create([
            'code' => ChannelCode::OfflineEvent,
            'name' => 'Event / Acara (Offline)',
            'mode' => 'manual',
            'is_active' => true,
        ]);

        $sku = MasterSku::query()->create([
            'sku' => 'JUNSOFW',
            'accurate_code' => 'JUNSOFW',
            'name' => 'JUNSO FACEWASH',
            'product_name' => 'JUNSO FACEWASH',
            'category_name' => 'Skincare',
            'unit' => 'PCS',
            'price' => 279000,
            'stock_on_hand' => 50,
            'safety_buffer' => 2,
            'is_sellable' => true,
            'is_active' => true,
        ]);

        // 1. Karyawan menerima daftar SKU di /orders namun tetap tidak melihat omzet rupiah.
        $this->actingAs($karyawan)
            ->get('/orders')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('sellableSkus', 1)
                ->where('channelSummary.0.gross_amount', null));

        // 2. Karyawan bisa mengunduh template Excel order dan menginput order manual.
        $this->actingAs($karyawan)->get('/orders/template-csv')->assertOk();

        $this->actingAs($karyawan)
            ->post('/orders/manual', [
                'channel_id' => $offline->id,
                'status' => 'completed',
                'order_number' => 'SI.2026.12.00101',
                'ordered_at' => '2026-12-09',
                'payment_method' => 'C.O.D',
                'shipping_provider' => 'JNT',
                'buyer_name' => 'Pelanggan Karyawan',
                'items' => [[
                    'master_sku_id' => $sku->id,
                    'qty' => 2,
                    'unit_price' => 279000,
                ]],
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('omnichannel_orders', [
            'order_number' => 'SI.2026.12.00101',
            'buyer_name' => 'Pelanggan Karyawan',
        ]);
        $this->assertSame(48, $sku->fresh()->stock_on_hand);

        // 3. Karyawan bisa impor Faktur Penjualan Excel Accurate dari menu Pesanan maupun Stok Gudang.
        $xlsxPath = $this->buildMultiSheetWorkbook([
            'Faktur Penjualan - Default' => $this->invoiceSheetRows(
                invoiceNo: 'SI.2026.12.00102',
                dateStr: '09 Des 2026',
                customer: 'Cust Excel Karyawan',
                courier: 'SPX',
                total: 279000,
                items: [['JUNSOFW', 'JUNSO FACEWASH', 1, 279000, 0, 279000]],
            ),
        ]);
        $upload = new UploadedFile($xlsxPath, 'faktur-karyawan.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);

        $this->actingAs($karyawan)
            ->post('/orders/import-csv', [
                'channel_id' => $offline->id,
                'csv_file' => $upload,
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('omnichannel_orders', [
            'external_order_id' => 'SI.2026.12.00102',
            'buyer_name' => 'Cust Excel Karyawan',
        ]);
        $this->assertSame(47, $sku->fresh()->stock_on_hand);

        // 4. Karyawan juga bisa mengedit & mengupdate data Event / Acara Offline + stok otomatis ikut disesuaikan.
        $eventOrder = OmnichannelOrder::query()->where('order_number', 'SI.2026.12.00101')->firstOrFail();
        $this->actingAs($karyawan)
            ->put("/orders/{$eventOrder->id}", [
                'status' => 'completed',
                'buyer_name' => 'Pelanggan Acara Revisi',
                'event_name' => 'Jakarta X Beauty Booth A1',
                'shipping_city' => 'Jakarta Pusat',
                'payment_method' => 'QRIS',
                'shipping_provider' => 'Ambil di Booth',
                'ordered_at' => '2026-12-09',
                'discount_amount' => 58000,
                'notes' => 'Update jumlah jadi 4 pcs',
                'items' => [[
                    'master_sku_id' => $sku->id,
                    'qty' => 4,
                    'unit_price' => 279000,
                ]],
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $eventOrder->refresh();
        $this->assertSame('Pelanggan Acara Revisi', $eventOrder->buyer_name);
        $this->assertSame('Jakarta X Beauty Booth A1', $eventOrder->raw_payload['event_name'] ?? null);
        $this->assertSame(1058000, $eventOrder->gross_amount);
        $this->assertSame(45, $sku->fresh()->stock_on_hand);

        // Batalkan pesanan acara offline -> 4 pcs dikembalikan ke stok gudang (45 -> 49).
        $this->actingAs($karyawan)
            ->put("/orders/{$eventOrder->id}", [
                'status' => 'cancelled',
                'buyer_name' => 'Pelanggan Acara Revisi',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertSame(49, $sku->fresh()->stock_on_hand);
    }

    /**
     * @param  list<array{0: string, 1: string, 2: int, 3: int, 4: int, 5: int}>  $items
     * @return list<list<string>>
     */
    private function invoiceSheetRows(
        string $invoiceNo,
        string $dateStr,
        string $customer,
        string $courier,
        int $total,
        array $items,
    ): array {
        $rows = array_fill(0, 30, []);
        $rows[1] = ['', 'Pt Prima Indah Esthera'];
        $rows[9] = $this->sparseRow([18 => 'Faktur Penjualan']);
        $rows[12] = $this->sparseRow([18 => $dateStr]);
        $rows[13] = $this->sparseRow([28 => 'No. Faktur', 31 => $invoiceNo]);
        $rows[15] = $this->sparseRow([1 => $customer]);
        $rows[25] = $this->sparseRow([18 => $courier]);
        $rows[29] = $this->sparseRow([1 => 'Kode Barang', 9 => 'Nama Barang', 17 => 'Kts.', 23 => '@Harga', 27 => 'Diskon', 34 => 'Total Harga']);

        $r = 30;
        foreach ($items as [$code, $name, $qty, $price, $disc, $lineTot]) {
            $rows[$r++] = $this->sparseRow([
                1 => $code,
                9 => $name,
                17 => (string) $qty,
                23 => (string) $price,
                27 => (string) $disc,
                34 => (string) $lineTot,
            ]);
        }
        $rows[$r + 1] = $this->sparseRow([25 => 'Total', 34 => (string) $total]);

        return $rows;
    }

    /**
     * @param  array<int, string>  $cells
     * @return list<string>
     */
    private function sparseRow(array $cells): array
    {
        $max = max(array_keys($cells));
        $row = array_fill(0, $max + 1, '');
        foreach ($cells as $idx => $val) {
            $row[$idx] = $val;
        }

        return $row;
    }

    /**
     * @param  array<string, list<list<string>>>  $sheets
     */
    private function buildMultiSheetWorkbook(array $sheets): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'acc_xlsx_').'.xlsx';
        $zip = new ZipArchive;
        $zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE);

        $contentTypes = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>';

        $wbSheets = '';
        $wbRels = '';
        $idx = 1;
        foreach ($sheets as $name => $rows) {
            $contentTypes .= '<Override PartName="/xl/worksheets/sheet'.$idx.'.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
            $safeName = htmlspecialchars($name, ENT_XML1);
            $wbSheets .= '<sheet name="'.$safeName.'" sheetId="'.$idx.'" r:id="rId'.$idx.'"/>';
            $wbRels .= '<Relationship Id="rId'.$idx.'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet'.$idx.'.xml"/>';
            $zip->addFromString("xl/worksheets/sheet{$idx}.xml", $this->sheetXml($rows));
            $idx++;
        }
        $contentTypes .= '</Types>';

        $zip->addFromString('[Content_Types].xml', $contentTypes);
        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>'.$wbSheets.'</sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'.$wbRels.'</Relationships>');
        $zip->close();

        return $tmp;
    }

    /**
     * @param  list<list<string>>  $rows
     */
    private function sheetXml(array $rows): string
    {
        $body = '';
        foreach ($rows as $rIdx => $cells) {
            if ($cells === []) {
                continue;
            }
            $rNum = $rIdx + 1;
            $cXml = '';
            foreach ($cells as $cIdx => $val) {
                if ($val === '') {
                    continue;
                }
                $col = $this->colLetters($cIdx);
                $esc = htmlspecialchars($val, ENT_XML1);
                $cXml .= '<c r="'.$col.$rNum.'" t="inlineStr"><is><t>'.$esc.'</t></is></c>';
            }
            if ($cXml !== '') {
                $body .= '<row r="'.$rNum.'">'.$cXml.'</row>';
            }
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'.$body.'</sheetData></worksheet>';
    }

    private function colLetters(int $idx): string
    {
        $n = $idx + 1;
        $out = '';
        while ($n > 0) {
            $rem = ($n - 1) % 26;
            $out = chr(65 + $rem).$out;
            $n = intdiv($n - 1, 26);
        }

        return $out;
    }
}
