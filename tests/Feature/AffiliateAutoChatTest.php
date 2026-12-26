<?php

namespace Tests\Feature;

use App\Enums\ChannelCode;
use App\Enums\Permission;
use App\Enums\UserRole;
use App\Models\AccessRequest;
use App\Models\AffiliateAutoChatJob;
use App\Models\AffiliateAutoChatSetting;
use App\Models\AffiliateInboxAiState;
use App\Models\Channel;
use App\Models\CrmSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AffiliateAutoChatTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $owner;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create([
            'name' => 'Admin Junso',
            'role' => UserRole::Administrator->value,
            'is_active' => true,
        ]);

        $this->owner = User::factory()->create([
            'name' => 'Owner Junso',
            'role' => UserRole::Owner->value,
            'is_active' => true,
        ]);

        $this->staff = User::factory()->create([
            'name' => 'Zikra',
            'role' => UserRole::Karyawan->value,
            'is_active' => true,
        ]);

        CrmSetting::set('tiktok_app_key', 'app_test');
        CrmSetting::set('tiktok_app_secret', 'secret_test');

        Channel::query()->create([
            'code' => ChannelCode::TikTok->value,
            'name' => 'TikTok Shop JUNSO',
            'mode' => 'live',
            'shop_name' => 'JUNSO STORE',
            'external_shop_id' => '7495735912345678901',
            'is_active' => true,
            'access_token' => 'tok_live_test',
            'refresh_token' => 'ref_live_test',
            'token_expires_at' => now()->addDays(10),
            'credentials' => [
                'app_key' => 'app_test',
                'app_secret' => 'secret_test',
                'shop_cipher' => 'cipher_test',
                'granted_scopes' => [
                    'seller.affiliate_messages.write',
                    'seller.affiliate_collaboration.read',
                    'seller.affiliate_collaboration.write',
                    'seller.creator_marketplace.read',
                ],
            ],
        ]);
    }

    public function test_rbac_admin_and_owner_can_manage_while_karyawan_must_request_access_first(): void
    {
        // 1. Administrator dan Owner langsung punya can_manage = true.
        $this->actingAs($this->admin)
            ->getJson('/affiliates/auto-chat/data')
            ->assertOk()
            ->assertJsonPath('can_manage', true);

        $this->actingAs($this->owner)
            ->getJson('/affiliates/auto-chat/data')
            ->assertOk()
            ->assertJsonPath('can_manage', true);

        // 2. Karyawan tanpa izin hanya baca status (can_manage = false) dan diblokir 403 saat mencoba ubah/simulasi/antre.
        $this->actingAs($this->staff)
            ->getJson('/affiliates/auto-chat/data')
            ->assertOk()
            ->assertJsonPath('can_manage', false)
            ->assertJsonPath('permission_code', Permission::AffiliateAutoChat->value);

        $this->actingAs($this->staff)
            ->putJson('/affiliates/auto-chat/settings', [
                'brand_name' => 'JUNSO STORE',
                'form_url' => 'https://crm.junso.id/f/affiliate-junso',
                'whatsapp_contact' => '+62 851-2805-7003',
                'commission_summary' => 'Komisi 15%',
                'sample_policy' => 'Sampel gratis tersedia',
                'template_outreach' => 'Halo {nama_kreator}, ayo gabung JUNSO!',
                'template_followup' => 'Halo {nama_kreator}, izin follow up ya Kak.',
                'template_sample_reminder' => 'Halo {nama_kreator}, semoga sampelnya sudah sampai.',
                'daily_outreach_limit' => 25,
                'max_initial_messages' => 3,
                'human_pause_hours' => 24,
                'active_hours_start' => '09:00',
                'active_hours_end' => '20:00',
            ])
            ->assertForbidden()
            ->assertJsonPath('access_required', true)
            ->assertJsonPath('permission', Permission::AffiliateAutoChat->value);

        $this->actingAs($this->staff)
            ->postJson('/affiliates/auto-chat/jobs/enqueue', [
                'creators' => ['@kreator_tes'],
            ])
            ->assertForbidden();

        // 3. Karyawan mengirim Minta Akses ke Administrator -> Administrator menyetujui -> Karyawan langsung bisa mengakses!
        $this->actingAs($this->staff)
            ->postJson('/access-requests', [
                'permission' => Permission::AffiliateAutoChat->value,
                'reason' => 'Untuk bantu kelola balasan kreator TikTok.',
            ])
            ->assertOk();

        $req = AccessRequest::query()
            ->where('user_id', $this->staff->id)
            ->where('permission', Permission::AffiliateAutoChat->value)
            ->firstOrFail();

        $this->actingAs($this->admin)
            ->post("/access-requests/{$req->id}/decide", ['decision' => 'approve'])
            ->assertRedirect();

        $this->staff = $this->staff->fresh();

        $this->actingAs($this->staff)
            ->getJson('/affiliates/auto-chat/data')
            ->assertOk()
            ->assertJsonPath('can_manage', true);

        $this->actingAs($this->staff)
            ->postJson('/affiliates/auto-chat/simulate-outreach', [
                'creator_name' => '@budi_grooming',
                'scenario' => 'outreach',
            ])
            ->assertOk()
            ->assertJsonPath('ok', true);
    }

    public function test_admin_can_configure_offer_data_and_test_outreach_and_escalation_simulations(): void
    {
        // Admin mengatur data penawaran resmi terlebih dahulu.
        $this->actingAs($this->admin)
            ->putJson('/affiliates/auto-chat/settings', [
                'brand_name' => 'JUNSO OFFICIAL',
                'form_url' => 'https://crm.junso.id/f/affiliate-junso',
                'whatsapp_contact' => '+62 851-9999-0001',
                'commission_summary' => 'Komisi 18% khusus kreator aktif',
                'sample_policy' => 'Sampel gratis dikirim setelah pengajuan disetujui.',
                'template_outreach' => 'Halo {nama_kreator}, gabung {brand} ({komisi}). Daftar: {link_form} WA: {wa_admin}',
                'template_followup' => 'Halo {nama_kreator}, follow up undangan {brand}.',
                'template_sample_reminder' => 'Halo {nama_kreator}, pengingat sampel {produk}.',
                'daily_outreach_limit' => 40,
                'max_initial_messages' => 3,
                'human_pause_hours' => 24,
                'active_hours_start' => '09:00',
                'active_hours_end' => '20:00',
                'outreach_enabled' => false,
                'auto_reply_enabled' => false,
                'auto_reply_mode' => 'semi_auto',
                'escalation_keywords_json' => ['ratecard', 'endorse', 'rusak'],
            ])
            ->assertOk()
            ->assertJsonPath('payload.setting.brand_name', 'JUNSO OFFICIAL')
            ->assertJsonPath('payload.setting.commission_summary', 'Komisi 18% khusus kreator aktif');

        // Simulasi Outreach membaca data resmi Admin.
        $outreachRes = $this->actingAs($this->owner)
            ->postJson('/affiliates/auto-chat/simulate-outreach', [
                'creator_name' => '@rizky_pria',
                'scenario' => 'outreach',
            ])
            ->assertOk()
            ->json();

        $this->assertStringContainsString('@rizky_pria', (string) $outreachRes['message']);
        $this->assertStringContainsString('Komisi 18% khusus kreator aktif', (string) $outreachRes['message']);
        $this->assertStringContainsString('https://crm.junso.id/f/affiliate-junso', (string) $outreachRes['message']);
        $this->assertStringContainsString('+62 851-9999-0001', (string) $outreachRes['message']);

        // Simulasi Auto-Reply untuk topik aman (komisi) -> decision = reply.
        $safeReply = $this->actingAs($this->owner)
            ->postJson('/affiliates/auto-chat/simulate-reply', [
                'creator_name' => '@rizky_pria',
                'message' => 'Kak komisinya berapa persen ya?',
            ])
            ->assertOk()
            ->json();

        $this->assertSame('reply', $safeReply['decision']);
        $this->assertSame('komisi', $safeReply['topic']);
        $this->assertStringContainsString('Komisi 18% khusus kreator aktif', (string) $safeReply['reply']);

        // Simulasi Auto-Reply untuk topik sensitif (ratecard / endorse) -> wajib decision = escalate!
        $escalated = $this->actingAs($this->owner)
            ->postJson('/affiliates/auto-chat/simulate-reply', [
                'creator_name' => '@rizky_pria',
                'message' => 'Halo kak, ratecard endorse aku 3 juta per video ya',
            ])
            ->assertOk()
            ->json();

        $this->assertSame('escalate', $escalated['decision']);
        $this->assertStringContainsString('ratecard', (string) $escalated['escalation_reason']);
    }

    public function test_outreach_queue_enforces_tiktok_initial_limit_and_sends_safely(): void
    {
        // Kreator @sudah_limit sudah dikirimi 3 pesan awal (batas setting default 3) tanpa membalas -> wajib dilewati!
        AffiliateInboxAiState::query()->create([
            'conversation_id' => 'conv_limit_1',
            'creator_username' => '@sudah_limit',
            'ai_status' => AffiliateInboxAiState::STATUS_IDLE,
            'initial_messages_sent' => 3,
            'creator_has_replied' => false,
        ]);

        Http::fake(function (Request $req) {
            $url = $req->url();
            if (str_contains($url, '/marketplace_creators/search')) {
                return Http::response([
                    'code' => 0,
                    'data' => [
                        'creators' => [
                            ['username' => 'kreator_baru', 'creator_open_id' => 'open_kreator_baru_123456', 'creator_user_id' => 'u_kreator_baru'],
                        ],
                    ],
                ]);
            }
            if (str_contains($url, '/conversations') && $req->method() === 'POST' && ! str_contains($url, '/messages')) {
                return Http::response([
                    'code' => 0,
                    'data' => ['conversation_id' => 'conv_new_999'],
                ]);
            }
            if (str_contains($url, '/messages') && $req->method() === 'POST') {
                return Http::response([
                    'code' => 0,
                    'data' => ['message_id' => 'msg_sent_777'],
                ]);
            }

            return Http::response(['code' => 0, 'data' => []]);
        });

        // Masukkan 2 kreator: @kreator_baru (masuk antrean) dan @sudah_limit (dilewati karena sudah mencapai batas pesan awal).
        $this->actingAs($this->admin)
            ->postJson('/affiliates/auto-chat/jobs/enqueue', [
                'creators' => ['@kreator_baru', '@sudah_limit'],
                'scenario' => 'outreach',
                'card_type' => 'none',
            ])
            ->assertOk()
            ->assertJsonPath('queued_count', 1)
            ->assertJsonPath('skipped_count', 1);

        // Proses antrean -> @kreator_baru terkirim ke TikTok IM!
        $this->actingAs($this->admin)
            ->postJson('/affiliates/auto-chat/jobs/process', ['max' => 5])
            ->assertOk()
            ->assertJsonPath('sent', 1)
            ->assertJsonPath('failed', 0);

        $job = AffiliateAutoChatJob::query()->where('creator_username', '@kreator_baru')->firstOrFail();
        $this->assertSame(AffiliateAutoChatJob::STATUS_SENT, $job->status);
        $this->assertSame('conv_new_999', $job->conversation_id);
        $this->assertSame('msg_sent_777', $job->sent_message_id);
    }

    public function test_auto_reply_semi_auto_drafts_escalates_and_pauses_when_human_replies(): void
    {
        $sentBodies = [];

        Http::fake(function (Request $req) use (&$sentBodies) {
            $url = $req->url();
            if (str_contains($url, '/conversations') && $req->method() === 'GET' && ! str_contains($url, '/messages')) {
                return Http::response([
                    'code' => 0,
                    'data' => [
                        'has_more' => false,
                        'conversations' => [
                            [
                                'id' => 'conv_safe_1',
                                'username' => 'dika_skincare',
                                'creator_im_id' => 'im_dika_111',
                                'unread_count' => 1,
                            ],
                            [
                                'id' => 'conv_esc_2',
                                'username' => 'mega_kol',
                                'creator_im_id' => 'im_mega_222',
                                'unread_count' => 1,
                            ],
                        ],
                    ],
                ]);
            }
            if (str_contains($url, '/conv_safe_1/messages') && $req->method() === 'GET') {
                return Http::response([
                    'code' => 0,
                    'data' => [
                        'has_more' => false,
                        'messages' => [
                            [
                                'conversation_index' => '1797999000001',
                                'message_body' => [
                                    'id' => 'msg_dika_1',
                                    'type' => 'TEXT',
                                    'sender_id' => 'im_dika_111',
                                    'content' => '{"content":"Halo kak, cara daftar affiliate dan link formnya mana ya?"}',
                                    'create_time' => now()->timestamp,
                                ],
                            ],
                        ],
                    ],
                ]);
            }
            if (str_contains($url, '/conv_esc_2/messages') && $req->method() === 'GET') {
                return Http::response([
                    'code' => 0,
                    'data' => [
                        'has_more' => false,
                        'messages' => [
                            [
                                'conversation_index' => '1797999000002',
                                'message_body' => [
                                    'id' => 'msg_mega_1',
                                    'type' => 'TEXT',
                                    'sender_id' => 'im_mega_222',
                                    'content' => '{"content":"Kak paket sampel yang datang pecah dan rusak nih, gimana ya?"}',
                                    'create_time' => now()->timestamp,
                                ],
                            ],
                        ],
                    ],
                ]);
            }
            if (str_contains($url, '/messages') && $req->method() === 'POST') {
                $sentBodies[] = $req->data();

                return Http::response([
                    'code' => 0,
                    'data' => ['message_id' => 'msg_approved_100'],
                ]);
            }

            return Http::response(['code' => 0, 'data' => []]);
        });

        // Default mode = semi_auto -> conv_safe_1 menjadi draft_ready (0 terkirim otomatis), conv_esc_2 menjadi needs_admin!
        $this->actingAs($this->owner)
            ->postJson('/affiliates/auto-chat/inbox/scan')
            ->assertOk()
            ->assertJsonPath('drafted', 1)
            ->assertJsonPath('auto_replied', 0)
            ->assertJsonPath('escalated', 1);

        $this->assertCount(0, $sentBodies, 'Mode Semi-Otomatis tidak boleh mengirim pesan tanpa persetujuan manusia.');

        $safeState = AffiliateInboxAiState::query()->where('conversation_id', 'conv_safe_1')->firstOrFail();
        $escState = AffiliateInboxAiState::query()->where('conversation_id', 'conv_esc_2')->firstOrFail();

        $this->assertSame(AffiliateInboxAiState::STATUS_DRAFT_READY, $safeState->ai_status);
        $this->assertSame(AffiliateInboxAiState::STATUS_NEEDS_ADMIN, $escState->ai_status);
        $this->assertStringContainsString('https://crm.junso.id/f/affiliate-junso', (string) $safeState->draft_reply);

        // Setujui dan kirim draf AI pada conv_safe_1.
        $this->actingAs($this->owner)
            ->postJson("/affiliates/auto-chat/inbox/{$safeState->id}/approve", [
                'reply' => 'Halo @dika_skincare, silakan daftar di https://crm.junso.id/f/affiliate-junso ya Kak!',
                'send_card' => false,
            ])
            ->assertOk()
            ->assertJsonPath('ok', true);

        $this->assertCount(1, $sentBodies);

        // Ketika manusia membalas manual lewat Inbox Kreator, AI pada percakapan itu otomatis dijeda (paused_human).
        $this->actingAs($this->owner)
            ->postJson('/affiliates/tiktok-platform/conversations/conv_esc_2/messages', [
                'content' => 'Halo Kak Mega, maaf atas ketidaknyamanannya, segera kami kirim pengganti ya.',
            ])
            ->assertOk();

        $escState->refresh();
        $this->assertSame(AffiliateInboxAiState::STATUS_PAUSED_HUMAN, $escState->ai_status);
        $this->assertTrue($escState->isPausedForHuman());
    }
}
