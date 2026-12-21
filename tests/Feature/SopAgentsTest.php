<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\ActivityEvent;
use App\Models\AffiliateContact;
use App\Models\AffiliateForm;
use App\Models\AffiliateSubmission;
use App\Models\Channel;
use App\Models\ContentBrief;
use App\Models\CrmSetting;
use App\Models\LiveSession;
use App\Models\MarketplaceProductStat;
use App\Models\MasterSku;
use App\Models\OmnichannelOrder;
use App\Models\QcPackage;
use App\Models\User;
use App\Services\Agents\MarketplaceAnalysisService;
use App\Services\Agents\QcService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** SOP Zikra: tiga agen dan QC Pesanan dan Komplain, diuji dengan data dummy. */
class SopAgentsTest extends TestCase
{
    use RefreshDatabase;

    private function karyawan(string $name): User
    {
        return User::factory()->create(['name' => $name, 'role' => UserRole::Karyawan]);
    }

    private function package(User $packer, User $checker, array $extra = []): QcPackage
    {
        return app(QcService::class)->create([
            'source' => 'tiktok_live',
            'awb_expected' => 'JX123',
            'courier_cutoff_at' => now()->addHours(3)->timezone('Asia/Jakarta')->format('Y-m-d H:i'),
            'items' => [['sku' => 'FW-01', 'name' => 'Facial Wash', 'qty' => 1]],
            'packer_user_id' => $packer->id,
            'checker_user_id' => $checker->id,
            ...$extra,
        ], $packer);
    }

    public function test_wrong_awb_holds_package_immediately(): void
    {
        Storage::fake('local');
        $packer = $this->karyawan('Fikry');
        $checker = $this->karyawan('Elisya Caety');
        $p = $this->package($packer, $checker);

        $this->actingAs($packer)->post("/agen/qc/packages/{$p->id}/check", [
            'awb_scanned' => 'JX999',
            'physical_check' => 'lolos',
            'proof' => UploadedFile::fake()->image('bukti.jpg'),
        ])->assertRedirect();

        $p->refresh();
        $this->assertSame('tahan_qc', $p->status);
        $this->assertStringContainsString('Resi tidak cocok', (string) $p->hold_reason);
    }

    public function test_only_assigned_checker_can_pass_and_missing_photo_holds(): void
    {
        $packer = $this->karyawan('Fikry');
        $checker = $this->karyawan('Elisya Caety');
        $other = $this->karyawan('Neneng');
        $p = $this->package($packer, $checker);
        $p->update(['awb_scanned' => 'JX123', 'physical_check' => 'lolos', 'status' => 'dipacking',
            'items' => [['sku' => 'FW-01', 'name' => 'Facial Wash', 'qty' => 1, 'batch_code' => 'B1', 'expired_at' => '2027-12-01']]]);

        $this->actingAs($other)->post("/agen/qc/packages/{$p->id}/pass")->assertSessionHas('error');
        $this->actingAs($packer)->post("/agen/qc/packages/{$p->id}/pass")->assertSessionHas('error');
        $this->assertSame('dipacking', $p->refresh()->status);

        // Bukti foto kosong: checker pun tidak bisa meloloskan, paket ditahan.
        $this->actingAs($checker)->post("/agen/qc/packages/{$p->id}/pass")->assertSessionHas('error');
        $this->assertSame('tahan_qc', $p->refresh()->status);
        $this->assertStringContainsString('Bukti foto', (string) $p->hold_reason);

        $p->update(['proof_path' => 'qc-proofs/x.jpg']);
        $this->actingAs($checker)->post("/agen/qc/packages/{$p->id}/pass")->assertSessionHas('success');
        $this->assertSame('lolos_qc', $p->refresh()->status);
        $this->assertSame($checker->id, $p->passed_by);
    }

    public function test_printed_label_is_not_handover_and_handover_needs_matching_scan(): void
    {
        $packer = $this->karyawan('Fikry');
        $checker = $this->karyawan('Elisya Caety');
        $p = $this->package($packer, $checker);
        $p->update(['status' => 'lolos_qc', 'awb_scanned' => 'JX123', 'proof_path' => 'x.jpg', 'physical_check' => 'lolos']);

        $this->actingAs($packer)->post("/agen/qc/packages/{$p->id}/label")->assertSessionHas('success');
        $this->assertSame('lolos_qc', $p->refresh()->status);
        $this->assertNull($p->handover_at);

        $this->actingAs($packer)->post("/agen/qc/packages/{$p->id}/handover", ['awb' => 'SALAH'])->assertSessionHas('error');
        $this->assertSame('tahan_qc', $p->refresh()->status);

        $p->update(['status' => 'lolos_qc']);
        $this->actingAs($packer)->post("/agen/qc/packages/{$p->id}/handover", ['awb' => 'jx 123'])->assertSessionHas('success');
        $this->assertSame('diserahkan', $p->refresh()->status);
        $this->assertNotNull($p->handover_scan_at);
    }

    public function test_packer_and_checker_must_differ(): void
    {
        $same = $this->karyawan('Fikry');

        $this->actingAs($same)->post('/agen/qc/packages', [
            'source' => 'tiktok_live',
            'courier_cutoff_at' => now()->addHour()->format('Y-m-d H:i'),
            'items' => [['sku' => 'FW-01', 'qty' => 1]],
            'packer_user_id' => $same->id,
            'checker_user_id' => $same->id,
        ])->assertSessionHasErrors('checker_user_id');
    }

    public function test_demo_data_passes_all_sop_scenarios_and_alerts_elisya_and_neneng(): void
    {
        $owner = User::factory()->create(['role' => UserRole::Owner]);
        $elisya = $this->karyawan('Elisya Caety');
        $neneng = $this->karyawan('Neneng');
        $fikry = $this->karyawan('Fikry');
        MasterSku::query()->create(['sku' => 'FW-01', 'name' => 'Facial Wash', 'product_name' => 'Facial Wash']);

        $this->actingAs($owner)->post('/agen/qc/demo')->assertRedirect('/agen/qc?view=uji');

        $this->assertSame(10, QcPackage::query()->where('is_dummy', true)->count());
        $report = app(QcService::class)->testReport();
        $this->assertCount(5, $report);
        foreach ($report as $row) {
            $this->assertTrue($row['ok'], $row['scenario'].': '.$row['actual']);
        }

        $bells = ActivityEvent::query()->where('module', 'QC Pesanan')->get();
        $this->assertTrue($bells->contains('target_user_id', $elisya->id));
        $this->assertTrue($bells->contains('target_user_id', $neneng->id));
        $this->assertFalse($bells->contains('target_user_id', $fikry->id));
        $this->assertStringContainsString('[DATA UJI]', (string) $bells->first()->message);
        $this->assertStringContainsString('PIC:', (string) $bells->first()->message);
        $this->assertStringContainsString('Tindak lanjut:', (string) $bells->first()->message);

        // Tidak dikirim dua kali dalam 3 jam.
        $this->assertSame(0, app(QcService::class)->notify());

        $this->actingAs($owner)->delete('/agen/qc/demo')->assertRedirect('/agen/qc');
        $this->assertSame(0, QcPackage::query()->count());
    }

    public function test_affiliate_first_contact_is_unique_and_forms_link_automatically(): void
    {
        $fikry = $this->karyawan('Fikry');
        $form = AffiliateForm::query()->create(['title' => 'Daftar', 'slug' => 'daftar', 'fields' => []]);
        AffiliateSubmission::query()->create([
            'affiliate_form_id' => $form->id, 'full_name' => 'Budi', 'tiktok_username' => '@BudiReview', 'submitted_at' => now(),
        ]);

        $this->actingAs($fikry)->post('/agen/operasional/contacts', ['handle' => '@budireview', 'platform' => 'tiktok', 'contact_channel' => 'dm'])
            ->assertSessionHas('success');
        $this->actingAs($fikry)->post('/agen/operasional/contacts', ['handle' => 'BudiReview', 'platform' => 'tiktok', 'contact_channel' => 'dm'])
            ->assertSessionHas('error');

        $contact = AffiliateContact::query()->sole();
        $this->assertNotNull($contact->form_submitted_at);
        $this->actingAs($fikry)->post("/agen/operasional/contacts/{$contact->id}/follow-up", ['note' => 'Tanya sampel'])->assertSessionHas('success');

        $this->actingAs($fikry)->get('/agen/operasional')->assertInertia(fn (Assert $page) => $page
            ->component('agents/operations')
            ->where('report.first_contacts', 1)
            ->where('report.forms', 1)
            ->where('report.followups', 1));

        $draft = $this->actingAs($fikry)->postJson("/agen/operasional/contacts/{$contact->id}/draft")->assertOk()->json();
        $this->assertSame('template', $draft['engine']);
        $this->assertStringContainsString('budireview', mb_strtolower($draft['text']));
    }

    public function test_marketplace_marks_missing_data_as_unavailable_not_zero(): void
    {
        $neneng = $this->karyawan('Neneng');
        Channel::query()->create(['code' => 'tiktok', 'name' => 'TikTok Shop']);
        $csv = "Nama Produk,Impresi,Klik,Pesanan Dibayar\nFacial Wash,5000,200,2\nSerum,,,\n";

        $this->actingAs($neneng)->post('/agen/marketplace/import', [
            'file' => UploadedFile::fake()->createWithContent('sc.csv', $csv),
            'channel' => 'tiktok',
            'from' => '2026-12-01',
            'to' => '2026-12-07',
        ])->assertSessionHas('success');

        $this->assertNull(MarketplaceProductStat::query()->where('product_name', 'Facial Wash')->value('orders_completed'));
        $rows = collect(app(MarketplaceAnalysisService::class)->analyze('2026-12-01', '2026-12-07'));
        $fw = $rows->firstWhere('product', 'Facial Wash');
        $serum = $rows->firstWhere('product', 'Serum');

        $this->assertSame(200, $fw['clicks']);
        $this->assertNull($fw['orders_completed']);
        $this->assertStringContainsString('konversi 1%', $fw['obstacle']);
        $this->assertNull($serum['clicks']);
        $this->assertStringContainsString('belum tersedia', $serum['obstacle']);

        $this->actingAs($neneng)->postJson('/agen/marketplace/summary', ['from' => '2026-12-01', 'to' => '2026-12-07'])
            ->assertOk()->assertJsonPath('engine', 'aturan');
    }

    public function test_content_wave_rejects_products_and_status_moves_one_step_with_approval(): void
    {
        $fahmi = $this->karyawan('Muhammad Khoirul Fahmi');
        $owner = User::factory()->create(['role' => UserRole::Owner]);
        $sku = MasterSku::query()->create(['sku' => 'FW-01', 'name' => 'Facial Wash', 'product_name' => 'Facial Wash']);

        $this->actingAs($fahmi)->postJson('/agen/konten/generate', [
            'kind' => 'brief', 'topic' => 'Rutin pagi', 'platform' => 'tiktok', 'is_wave' => true, 'sku_ids' => [$sku->id],
        ])->assertStatus(422);

        $draft = $this->actingAs($fahmi)->postJson('/agen/konten/generate', [
            'kind' => 'rundown', 'topic' => 'Rutin pagi', 'platform' => 'live', 'is_wave' => true, 'minutes' => 30,
        ])->assertOk()->json();
        $this->assertSame('template', $draft['engine']);
        $this->assertStringNotContainsString('Facial Wash', $draft['body']);

        $this->actingAs($fahmi)->post('/agen/konten', [
            'kind' => 'rundown', 'topic' => 'Rutin pagi', 'platform' => 'live', 'is_wave' => true,
            'title' => $draft['title'], 'body' => $draft['body'], 'ai_engine' => 'template',
        ])->assertSessionHas('success');
        $brief = ContentBrief::query()->sole();

        $this->actingAs($fahmi)->post("/agen/konten/{$brief->id}/status", ['to' => 'terjadwal', 'scheduled_at' => '2026-12-25 10:00'])->assertSessionHas('error');
        $this->actingAs($fahmi)->post("/agen/konten/{$brief->id}/status", ['to' => 'disetujui'])->assertSessionHas('error');
        $this->actingAs($owner)->post("/agen/konten/{$brief->id}/status", ['to' => 'disetujui'])->assertSessionHas('success');
        $this->actingAs($fahmi)->post("/agen/konten/{$brief->id}/status", ['to' => 'terjadwal', 'scheduled_at' => '2026-12-25 10:00'])->assertSessionHas('success');
        $this->actingAs($fahmi)->post("/agen/konten/{$brief->id}/status", ['to' => 'tayang'])->assertSessionHas('error');
        $this->actingAs($fahmi)->post("/agen/konten/{$brief->id}/status", ['to' => 'tayang', 'posted_url' => 'https://www.tiktok.com/@junso/video/1'])->assertSessionHas('success');
        $this->assertSame('tayang', $brief->refresh()->status);
    }

    public function test_all_four_pages_render_for_karyawan(): void
    {
        $user = $this->karyawan('Zikra');

        foreach (['/agen/marketplace' => 'agents/marketplace', '/agen/operasional' => 'agents/operations', '/agen/konten' => 'agents/content', '/agen/qc' => 'agents/qc'] as $url => $component) {
            $this->actingAs($user)->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page->component($component));
        }
    }

    public function test_platform_ship_deadline_triggers_alert_even_when_courier_cutoff_is_far(): void
    {
        $packer = $this->karyawan('Fikry');
        $checker = $this->karyawan('Elisya Caety');
        $p = $this->package($packer, $checker, [
            'courier_cutoff_at' => now()->addHours(8)->timezone('Asia/Jakarta')->format('Y-m-d H:i'),
            'ship_deadline_at' => now()->addMinutes(30)->timezone('Asia/Jakarta')->format('Y-m-d H:i'),
        ]);

        $alert = collect(app(QcService::class)->alerts())->firstWhere('package_id', $p->id);
        $this->assertNotNull($alert);
        $this->assertStringContainsString('batas kirim platform', $alert['reason']);
    }

    public function test_tiktok_orders_enter_qc_queue_with_platform_deadline_live_flag_and_cancel_hold(): void
    {
        $checker = $this->karyawan('Elisya Caety');
        CrmSetting::set('qc_default_checker_id', (string) $checker->id);
        $channel = Channel::query()->create(['code' => 'tiktok', 'name' => 'TikTok Shop']);
        $live = LiveSession::query()->create(['host_name' => 'Host', 'started_at' => now()->subHours(2), 'ended_at' => now()->addHour()]);
        $deadline = now()->addHours(20)->timestamp;
        $order = OmnichannelOrder::query()->create([
            'channel_id' => $channel->id, 'external_order_id' => 'T1', 'order_number' => 'T1', 'status_unified' => 'ready_to_ship',
            'status_raw' => 'AWAITING_SHIPMENT', 'buyer_name' => 'Pembeli', 'ordered_at' => now()->subHour(),
            'airwaybill_number' => 'JX777', 'raw_payload' => ['rts_sla_time' => $deadline],
        ]);
        $order->items()->create(['sku' => 'FW-01', 'product_name' => 'Facial Wash', 'qty' => 2, 'unit_price' => 1000, 'line_total' => 2000]);

        $this->assertSame(1, app(QcService::class)->importPlatformOrders()['created']);
        $this->assertSame(0, app(QcService::class)->importPlatformOrders()['created']);

        $p = QcPackage::query()->sole();
        $this->assertSame('tiktok_live', $p->source);
        $this->assertSame($live->id, $p->live_session_id);
        $this->assertSame($deadline, $p->ship_deadline_at->timestamp);
        $this->assertTrue($p->courier_cutoff_at->lte($p->ship_deadline_at));
        $this->assertSame('JX777', $p->awb_expected);
        $this->assertSame($checker->id, $p->checker_user_id);
        $this->assertStringNotContainsString('Pembeli', json_encode($p->toArray()));

        $order->update(['status_unified' => 'cancelled']);
        $this->assertSame(1, app(QcService::class)->importPlatformOrders()['held']);
        $this->assertSame('tahan_qc', $p->refresh()->status);
        $this->assertStringContainsString('dibatalkan', (string) $p->hold_reason);
    }

    public function test_only_supervisors_can_assign_checker(): void
    {
        $elisya = $this->karyawan('Elisya Caety');
        $fikry = $this->karyawan('Fikry');
        $zikra = $this->karyawan('Zikra');
        $p = $this->package($fikry, $elisya);

        $this->actingAs($zikra)->post("/agen/qc/packages/{$p->id}/assign", ['checker_user_id' => $zikra->id])->assertForbidden();
        $this->actingAs($elisya)->post("/agen/qc/packages/{$p->id}/assign", ['packer_user_id' => $fikry->id, 'checker_user_id' => $fikry->id])->assertSessionHas('error');
        $this->actingAs($elisya)->post("/agen/qc/packages/{$p->id}/assign", ['packer_user_id' => $fikry->id, 'checker_user_id' => $zikra->id])->assertSessionHas('success');
        $this->assertSame($zikra->id, $p->refresh()->checker_user_id);
    }
}
