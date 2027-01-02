<?php

namespace Tests\Feature;

use App\Enums\ChannelCode;
use App\Enums\UnifiedOrderStatus;
use App\Enums\UserRole;
use App\Models\Channel;
use App\Models\CrmSetting;
use App\Models\OmnichannelOrder;
use App\Models\SyncLog;
use App\Models\User;
use App\Services\AiMarketing\PublicPageReader;
use App\Services\RetentionAndLoyaltyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use ReflectionMethod;
use RuntimeException;
use Tests\TestCase;

/** Pengaman celah 1 Jan: klaim poin, webhook WA, webhook TikTok, dan pengalihan alamat di Analisis Link. */
class SecurityGapFixTest extends TestCase
{
    use RefreshDatabase;

    private function tiktokChannel(): Channel
    {
        CrmSetting::set('tiktok_app_key', 'app_key_live');
        CrmSetting::set('tiktok_app_secret', 'app_secret_live');

        return Channel::query()->create([
            'code' => ChannelCode::TikTok->value,
            'name' => 'TikTok Shop',
            'shop_name' => 'Junso Official TikTok',
            'external_shop_id' => '749001122',
            'mode' => 'live',
            'access_token' => 'tts_access_valid',
            'is_active' => true,
        ]);
    }

    private function order(Channel $channel, string $number, string $phone): OmnichannelOrder
    {
        return OmnichannelOrder::query()->create([
            'channel_id' => $channel->id,
            'external_order_id' => $number,
            'order_number' => $number,
            'status_unified' => UnifiedOrderStatus::Completed,
            'status_raw' => 'COMPLETED',
            'buyer_name' => 'Budi Santoso',
            'buyer_phone' => $phone,
            'gross_amount' => 200000,
            'net_payout' => 180000,
            'ordered_at' => now()->subDay(),
        ]);
    }

    private function claim(string $order, string $phone): TestResponse
    {
        return $this->postJson('/klaim-poin', ['order_number' => $order, 'phone' => $phone, 'buyer_name' => 'Budi Santoso']);
    }

    public function test_klaim_poin_tidak_membuka_pesanan_mana_yang_ada(): void
    {
        $this->order($this->tiktokChannel(), 'TT-SEC-1', '081234569988');

        $missing = $this->claim('TT-TIDAK-ADA', '081234569988')->assertStatus(422);
        $wrongPhone = $this->claim('TT-SEC-1', '081200000000')->assertStatus(422);

        $this->assertSame(RetentionAndLoyaltyService::CLAIM_MISMATCH_MESSAGE, $missing->json('message'));
        $this->assertSame($missing->json('message'), $wrongPhone->json('message'));
    }

    public function test_nomor_hp_lengkap_dicocokkan_lebih_dari_empat_angka(): void
    {
        $this->order($this->tiktokChannel(), 'TT-SEC-2', '081234569988');

        // Empat angka terakhir sama, tapi nomornya orang lain: ditolak.
        $this->claim('TT-SEC-2', '089999999988')->assertStatus(422);
        // Awalan 62 tetap dianggap nomor yang sama.
        $this->claim('TT-SEC-2', '6281234569988')->assertOk()->assertJsonPath('ok', true);
    }

    public function test_nomor_pesanan_dikunci_setelah_lima_kali_salah_dari_alamat_mana_pun(): void
    {
        $this->order($this->tiktokChannel(), 'TT-SEC-3', '081234569988');

        foreach (['10.0.0.1', '10.0.0.2', '10.0.0.3', '10.0.0.4', '10.0.0.5'] as $ip) {
            $this->withServerVariables(['REMOTE_ADDR' => $ip])->claim('TT-SEC-3', '0812000'.rand(10000, 99999))->assertStatus(422);
        }

        // Data benar dari alamat baru tetap ditahan sampai kunci berakhir.
        $locked = $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.9'])->claim('TT-SEC-3', '081234569988')->assertStatus(422);
        $this->assertStringContainsString('Terlalu banyak percobaan', (string) $locked->json('message'));

        $this->travel(61)->minutes();
        $this->claim('TT-SEC-3', '081234569988')->assertOk()->assertJsonPath('ok', true);
    }

    public function test_webhook_wa_mengunci_penebak_kunci(): void
    {
        CrmSetting::set('wa_group_enabled', true);
        CrmSetting::set('wa_group_provider', 'fonnte');
        CrmSetting::set('wa_group_token', 'TEST_TOKEN');
        CrmSetting::set('wa_group_webhook_secret', str_repeat('k', 32));

        for ($i = 0; $i < 20; $i++) {
            $this->postJson('/webhooks/wa?secret=tebakan'.$i, ['sender' => '1@g.us', 'message' => 'halo'])->assertStatus(401);
        }

        // Kunci benar dari alamat yang sama tetap ditahan sementara.
        $this->postJson('/webhooks/wa?secret='.str_repeat('k', 32), ['sender' => '1@g.us', 'message' => 'halo'])->assertStatus(429);
        // Gerbang di alamat lain tidak ikut terkunci.
        $this->withServerVariables(['REMOTE_ADDR' => '10.9.9.9'])
            ->postJson('/webhooks/wa?secret='.str_repeat('k', 32), ['sender' => '1@g.us', 'message' => 'halo'])->assertOk();
    }

    public function test_halaman_grup_wa_memberi_tahu_kunci_yang_terlalu_pendek(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Administrator->value]);
        CrmSetting::set('wa_group_webhook_secret', 'pendek');
        $this->actingAs($admin)->get('/admin/wa-groups')->assertOk()
            ->assertInertia(fn ($page) => $page->where('config.webhook_weak', true));

        CrmSetting::set('wa_group_webhook_secret', str_repeat('k', 32));
        $this->actingAs($admin)->get('/admin/wa-groups')->assertOk()
            ->assertInertia(fn ($page) => $page->where('config.webhook_weak', false));
    }

    public function test_webhook_tiktok_menolak_pesan_lama_dan_pesan_kembar(): void
    {
        $this->tiktokChannel();
        $send = function (array $payload) {
            $body = json_encode($payload, JSON_UNESCAPED_SLASHES);

            return $this->call('POST', '/webhooks/tiktok', [], [], [], [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_TIKTOK_SIGNATURE' => hash_hmac('sha256', 'app_key_live'.$body, 'app_secret_live'),
            ], $body);
        };

        $send(['type' => 99, 'shop_id' => '749001122', 'timestamp' => now()->subDays(3)->getTimestamp(), 'data' => []])
            ->assertOk()->assertJsonPath('ignored', 'stale');
        $send(['type' => 99, 'shop_id' => '749001122', 'timestamp' => now()->addHour()->getTimestamp(), 'data' => []])
            ->assertOk()->assertJsonPath('ignored', 'stale');
        $this->assertSame(0, SyncLog::query()->where('topic', 'like', 'webhook.tiktok.%')->count());

        $fresh = ['type' => 99, 'shop_id' => '749001122', 'timestamp' => now()->getTimestamp(), 'data' => []];
        $send($fresh)->assertOk()->assertJsonMissingPath('duplicate');
        $send($fresh)->assertOk()->assertJsonPath('duplicate', true);
    }

    public function test_pengalihan_alamat_hanya_boleh_ke_https(): void
    {
        $reader = app(PublicPageReader::class);
        $guard = (new ReflectionMethod(PublicPageReader::class, 'redirectGuard'))->invoke($reader);

        $this->assertSame(['https'], $guard['protocols']);
        $this->expectException(RuntimeException::class);
        ($guard['on_redirect'])(null, null, 'http://169.254.169.254/latest/meta-data');
    }
}
