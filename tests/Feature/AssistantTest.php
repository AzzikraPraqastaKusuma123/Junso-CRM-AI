<?php

namespace Tests\Feature;

use App\Enums\ChannelCode;
use App\Enums\TaskStatus;
use App\Enums\UnifiedOrderStatus;
use App\Enums\UserRole;
use App\Models\AssistantBriefing;
use App\Models\AssistantReport;
use App\Models\Channel;
use App\Models\DailyTask;
use App\Models\DailyTaskMessage;
use App\Models\MasterSku;
use App\Models\OmnichannelOrder;
use App\Models\User;
use App\Services\Assistant\DataCatalog;
use App\Services\CrmSettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AssistantTest extends TestCase
{
    use RefreshDatabase;

    private function user(UserRole $role, string $email): User
    {
        return User::query()->create([
            'name' => ucfirst($role->value).' '.$email,
            'email' => $email,
            'role' => $role,
            'password' => 'Rahasia1234',
        ]);
    }

    private function seedData(): MasterSku
    {
        $ss = MasterSku::query()->create(['sku' => 'JUNSOSS', 'name' => 'Sun Shield', 'product_name' => 'Sun Shield', 'price' => 100000, 'cost_price' => 40000, 'stock_on_hand' => 70, 'safety_buffer' => 2, 'is_sellable' => true, 'is_active' => true]);
        MasterSku::query()->create(['sku' => 'BOXSS', 'name' => 'Box Sun Shield Spray', 'product_name' => 'Box Sun Shield Spray', 'price' => 0, 'cost_price' => 0, 'stock_on_hand' => 500, 'is_sellable' => false, 'is_active' => true]);

        $tiktok = Channel::query()->create(['code' => ChannelCode::TikTok->value, 'name' => 'TikTok Shop', 'mode' => 'sandbox', 'is_active' => true]);

        OmnichannelOrder::query()->create([
            'channel_id' => $tiktok->id,
            'external_order_id' => 'TT-1',
            'order_number' => 'TT-1',
            'status_unified' => UnifiedOrderStatus::Completed,
            'status_raw' => 'COMPLETED',
            'subtotal' => 300000,
            'gross_amount' => 300000,
            'net_payout' => 276000,
            'buyer_name' => 'Pembeli',
            'ordered_at' => now()->day <= 2 ? now()->subHours(2) : now()->subDays(2),
        ])->items()->create(['master_sku_id' => $ss->id, 'sku' => 'JUNSOSS', 'product_name' => 'Sun Shield', 'qty' => 3, 'unit_price' => 100000, 'line_total' => 300000]);

        return $ss;
    }

    private function ask(User $user, string $message, array $context = []): array
    {
        return $this->actingAs($user)
            ->postJson('/assistant/ask', ['message' => $message, 'page' => '/', 'context' => $context])
            ->assertOk()
            ->json();
    }

    public function test_guest_cannot_use_assistant(): void
    {
        $this->postJson('/assistant/ask', ['message' => 'halo'])->assertUnauthorized();
    }

    public function test_owner_gets_top_products_as_bar_chart(): void
    {
        $this->seedData();
        $owner = $this->user(UserRole::Owner, 'owner@example.test');

        $res = $this->ask($owner, 'produk terlaris bulan ini');

        $types = array_column($res['blocks'], 'type');
        $this->assertContains('bar', $types);
        $this->assertStringContainsString('Sun Shield', json_encode($res));
        $this->assertSame('rules', $res['engine']);
    }

    public function test_product_question_matches_sellable_sku_and_keeps_context(): void
    {
        $ss = $this->seedData();
        $owner = $this->user(UserRole::Owner, 'owner@example.test');

        $res = $this->ask($owner, 'analisis sun shield');
        $this->assertSame($ss->id, $res['context']['product_id'] ?? null);

        // Pertanyaan lanjutan memakai produk yang sama.
        $next = $this->ask($owner, 'kalau 7 hari terakhir?', $res['context']);
        $this->assertSame($ss->id, $next['context']['product_id'] ?? null);
    }

    public function test_karyawan_never_receives_rupiah(): void
    {
        $this->seedData();
        $karyawan = $this->user(UserRole::Karyawan, 'staf@example.test');

        foreach (['berapa profit bulan ini', 'produk terlaris', 'penjualan per kanal', 'analisis sun shield', 'omzet hari ini'] as $q) {
            $res = $this->ask($karyawan, $q);
            $this->assertStringNotContainsString('Rp', json_encode($res, JSON_UNESCAPED_UNICODE), "Bocor rupiah pada: {$q}");
        }
    }

    public function test_administrator_is_refused_business_data(): void
    {
        $this->seedData();
        $admin = $this->user(UserRole::Administrator, 'admin@example.test');

        $res = $this->ask($admin, 'produk terlaris bulan ini');
        $this->assertStringNotContainsString('Sun Shield', json_encode($res));
        $this->assertStringNotContainsString('Rp', json_encode($res, JSON_UNESCAPED_UNICODE));

        $this->actingAs($admin)->getJson('/assistant/suggestions')->assertOk()->assertJsonStructure(['suggestions']);
    }

    public function test_message_is_validated(): void
    {
        $owner = $this->user(UserRole::Owner, 'owner@example.test');

        $this->actingAs($owner)->postJson('/assistant/ask', ['message' => ''])->assertUnprocessable();
        $this->actingAs($owner)->postJson('/assistant/ask', ['message' => str_repeat('a', 8001)])->assertUnprocessable();
    }

    // ---- Katalog data -------------------------------------------------------

    public function test_data_catalog_enforces_role_columns(): void
    {
        $this->seedData();
        $catalog = app(DataCatalog::class);
        $owner = $this->user(UserRole::Owner, 'owner@example.test');
        $staff = $this->user(UserRole::Karyawan, 'staf@example.test');
        $admin = $this->user(UserRole::Administrator, 'admin@example.test');

        $rows = $catalog->query($owner, ['table' => 'omnichannel_orders', 'aggregates' => [['fn' => 'sum', 'column' => 'gross_amount', 'as' => 'omzet']]]);
        $this->assertSame(300000, $rows['rows'][0]['omzet']);

        $grouped = $catalog->query($staff, ['table' => 'omnichannel_order_items', 'group_by' => ['product_name'], 'aggregates' => [['fn' => 'sum', 'column' => 'qty', 'as' => 'pcs']]]);
        $this->assertSame(3, $grouped['rows'][0]['pcs']);

        $blocked = [
            [$staff, ['table' => 'omnichannel_orders', 'columns' => ['gross_amount']]],
            [$staff, ['table' => 'omnichannel_orders', 'aggregates' => [['fn' => 'sum', 'column' => 'net_payout']]]],
            [$staff, ['table' => 'erp_expenses']],
            [$admin, ['table' => 'master_skus']],
            [$owner, ['table' => 'users', 'columns' => ['password']]],
            [$owner, ['table' => 'channels', 'columns' => ['access_token']]],
            [$owner, ['table' => 'crm_settings']],
            [$owner, ['table' => 'sessions']],
        ];
        foreach ($blocked as [$user, $spec]) {
            try {
                $catalog->query($user, $spec);
                $this->fail('Seharusnya ditolak: '.json_encode($spec));
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        // Kolom yang tidak boleh dibaca tidak ikut muncul walau tanpa daftar kolom.
        $all = $catalog->query($staff, ['table' => 'omnichannel_orders']);
        $this->assertArrayNotHasKey('gross_amount', $all['rows'][0]);
        $this->assertArrayNotHasKey('raw_payload', $all['rows'][0]);
    }

    public function test_rules_engine_lists_readable_data(): void
    {
        $this->seedData();
        $res = $this->ask($this->user(UserRole::Karyawan, 'staf@example.test'), 'data apa saja yang bisa kamu baca?');

        $this->assertSame('table', $res['blocks'][0]['type']);
        $this->assertStringNotContainsString('Biaya operasional', json_encode($res, JSON_UNESCAPED_UNICODE));
    }

    // ---- Gemini -------------------------------------------------------------

    private function enableGemini(): void
    {
        app(CrmSettingsService::class)->update(['ai_provider' => 'gemini', 'ai_api_key' => 'kunci-uji', 'ai_model' => 'gemini-2.5-flash']);
    }

    /** @param array<string, mixed> $args */
    private function geminiCall(string $name, array $args): array
    {
        return ['candidates' => [['content' => ['role' => 'model', 'parts' => [['functionCall' => ['name' => $name, 'args' => $args]]]]]]];
    }

    private function geminiText(string $text): array
    {
        return ['candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => $text]]], 'finishReason' => 'STOP']]];
    }

    public function test_gemini_tool_call_without_args_is_sent_back_as_object(): void
    {
        $this->seedData();
        $this->enableGemini();

        // Gemini mengirim "args": {} yang terbaca PHP sebagai [], dan wajib dikirim balik sebagai objek.
        Http::fake(['generativelanguage.googleapis.com/*' => Http::sequence()
            ->push('{"candidates":[{"content":{"role":"model","parts":[{"functionCall":{"name":"alat_tidak_ada","args":{}}}]}}]}')
            ->push($this->geminiText('Selesai.')),
        ]);

        $res = $this->ask($this->user(UserRole::Owner, 'owner@example.test'), 'cek data');

        $this->assertSame('Selesai.', $res['reply']);
        $bodies = [];
        Http::assertSent(function ($request) use (&$bodies): bool {
            $bodies[] = $request->body();

            return true;
        });
        $this->assertCount(2, $bodies);
        $this->assertStringContainsString('"args":{}', $bodies[1]);
        $this->assertStringNotContainsString('"args":[]', $bodies[1]);
        $this->assertStringNotContainsString('"response":[]', $bodies[1]);
    }

    public function test_gemini_reads_data_through_tools_and_draws_chart(): void
    {
        $this->seedData();
        $this->enableGemini();

        Http::fake(['generativelanguage.googleapis.com/*' => Http::sequence()
            ->push($this->geminiCall('baca_data', ['table' => 'omnichannel_order_items', 'group_by' => ['product_name'], 'aggregates' => [['fn' => 'sum', 'column' => 'qty', 'as' => 'pcs']]]))
            ->push($this->geminiCall('tampilkan_diagram', ['jenis' => 'bar', 'judul' => 'Pcs per produk', 'satuan' => 'pcs', 'label' => ['Sun Shield'], 'nilai' => [3]]))
            ->push($this->geminiText('Sun Shield terjual **3 pcs**.')),
        ]);

        $res = $this->ask($this->user(UserRole::Owner, 'owner@example.test'), 'produk apa yang paling laku?');

        $this->assertSame('gemini', $res['engine']);
        $this->assertSame('Sun Shield terjual **3 pcs**.', $res['reply']);
        $this->assertSame('bar', $res['blocks'][0]['type']);
        $this->assertSame(3, $res['blocks'][0]['items'][0]['value']);

        // Hasil alat dikirim balik ke Gemini; kunci API lewat header, bukan URL.
        Http::assertSent(function ($request): bool {
            $parts = $request['contents'][count($request['contents']) - 1]['parts'] ?? [];

            return $request->hasHeader('x-goog-api-key', 'kunci-uji')
                && ! str_contains($request->url(), 'kunci-uji')
                && ($parts[0]['functionResponse']['name'] ?? null) === 'baca_data'
                && ($parts[0]['functionResponse']['response']['rows'][0]['pcs'] ?? null) === 3;
        });
    }

    public function test_gemini_cannot_leak_rupiah_to_karyawan(): void
    {
        $this->seedData();
        $this->enableGemini();

        Http::fake(['generativelanguage.googleapis.com/*' => Http::sequence()
            ->push($this->geminiCall('baca_data', ['table' => 'omnichannel_orders', 'columns' => ['gross_amount']]))
            ->push($this->geminiCall('tampilkan_diagram', ['jenis' => 'bar', 'satuan' => 'rp', 'label' => ['Web'], 'nilai' => [300000]]))
            ->push($this->geminiText('Omzet kemarin Rp 300.000 dari 1 pesanan.')),
        ]);

        $res = $this->ask($this->user(UserRole::Karyawan, 'staf@example.test'), 'omzet berapa?');

        $this->assertStringNotContainsString('300.000', $res['reply']);
        $this->assertSame([], $res['blocks']);
        Http::assertSent(fn ($r): bool => str_contains(json_encode($r['contents']), 'tidak boleh dibaca'));
        Http::assertSent(fn ($r): bool => str_contains(json_encode($r['contents']), 'tidak boleh melihat nilai rupiah'));
    }

    public function test_falls_back_to_rules_when_gemini_fails(): void
    {
        $this->seedData();
        $this->enableGemini();
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['error' => ['message' => 'API key not valid']], 400)]);

        $res = $this->ask($this->user(UserRole::Owner, 'owner@example.test'), 'produk terlaris sepanjang waktu');

        $this->assertSame('rules', $res['engine']);
        $this->assertArrayHasKey('notice', $res);
        $this->assertContains('bar', array_column($res['blocks'], 'type'));
    }

    // ---- Update harian ------------------------------------------------------

    public function test_daily_briefing_per_role(): void
    {
        $this->seedData();
        $this->travelTo(now('Asia/Jakarta')->setTime(9, 0));

        $owner = $this->actingAs($this->user(UserRole::Owner, 'owner@example.test'))->getJson('/assistant/briefing')->assertOk()->json('briefing');
        $staff = $this->actingAs($this->user(UserRole::Karyawan, 'staf@example.test'))->getJson('/assistant/briefing')->assertOk()->json('briefing');
        $admin = $this->actingAs($this->user(UserRole::Administrator, 'admin@example.test'))->getJson('/assistant/briefing')->assertOk()->json('briefing');

        $this->assertSame(now('Asia/Jakarta')->toDateString(), $owner['date']);
        $this->assertStringContainsString('Omzet kemarin', json_encode($owner));
        $this->assertStringNotContainsString('Rp', json_encode($staff, JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('sinkronisasi', $admin['reply']);

        // Tersimpan: permintaan berikutnya tidak membuat ulang.
        $this->assertSame(3, AssistantBriefing::query()->count());

        $this->artisan('crm:assistant-briefing --force')->assertSuccessful();
        $this->assertSame(3, AssistantBriefing::query()->count());
    }

    public function test_briefing_before_release_time_shows_previous_day(): void
    {
        app(CrmSettingsService::class)->update(['assistant_briefing_time' => '08:00']);
        $this->travelTo(now('Asia/Jakarta')->setTime(7, 30));

        $b = $this->actingAs($this->user(UserRole::Owner, 'owner@example.test'))->getJson('/assistant/briefing')->json('briefing');

        $this->assertSame(now('Asia/Jakarta')->subDay()->toDateString(), $b['date']);
    }

    // ---- Setelan Administrator ---------------------------------------------

    public function test_administrator_configures_assistant_identity(): void
    {
        Storage::fake('local');
        $admin = $this->user(UserRole::Administrator, 'admin@example.test');
        $owner = $this->user(UserRole::Owner, 'owner@example.test');

        $this->actingAs($owner)->post('/settings/assistant/avatar', ['avatar' => UploadedFile::fake()->image('a.png')])->assertForbidden();

        $this->actingAs($admin)
            ->post('/settings/assistant/avatar', ['avatar' => UploadedFile::fake()->image('a.png', 256, 256)])
            ->assertRedirect();
        $path = app(CrmSettingsService::class)->get('assistant_avatar_path');
        Storage::disk('local')->assertExists($path);

        $this->actingAs($owner)->get('/assistant/avatar')->assertOk();

        $this->actingAs($admin)->put('/settings', [
            'shopee_env' => 'sandbox', 'tiktok_env' => 'sandbox', 'ai_provider' => 'local', 'auto_sync_stock' => true,
            'assistant_name' => 'Mbak Juna', 'assistant_briefing_time' => '25:00',
        ])->assertSessionHasErrors('assistant_briefing_time');

        $this->actingAs($admin)->put('/settings', [
            'shopee_env' => 'sandbox', 'tiktok_env' => 'sandbox', 'ai_provider' => 'local', 'auto_sync_stock' => true,
            'assistant_name' => 'Mbak Juna', 'assistant_briefing_time' => '06:30',
        ])->assertSessionHasNoErrors();

        $this->actingAs($owner)->get('/owner')->assertInertia(fn (Assert $page) => $page
            ->where('assistant.name', 'Mbak Juna')
            ->where('assistant.ai', false)
            ->whereNot('assistant.avatar_url', null));

        $this->actingAs($admin)->delete('/settings/assistant/avatar')->assertRedirect();
        Storage::disk('local')->assertMissing($path);
    }

    public function test_connection_test_reports_missing_key(): void
    {
        $admin = $this->user(UserRole::Administrator, 'admin@example.test');

        $this->actingAs($admin)->postJson('/settings/assistant/test')->assertOk()->assertJson(['ok' => false]);
    }

    // ---- Aksi dengan ACC, file, dan laporan ke Admin ------------------------

    private function staff(string $name, string $email): User
    {
        return User::query()->create([
            'name' => $name,
            'email' => $email,
            'role' => UserRole::Karyawan,
            'password' => 'Rahasia1234',
            'is_active' => true,
        ]);
    }

    /** @return array<string, mixed> */
    private function actionBlock(array $res): array
    {
        $block = collect($res['blocks'])->firstWhere('type', 'action');
        $this->assertNotNull($block, 'Jawaban tidak berisi kartu ACC.');

        return $block;
    }

    public function test_note_is_only_a_proposal_until_owner_presses_acc(): void
    {
        Storage::fake('local');
        $owner = $this->user(UserRole::Owner, 'owner@example.test');
        $budi = $this->staff('Budi Santoso', 'budi@example.test');
        $this->staff('Sari Wulandari', 'sari@example.test');

        $upload = $this->actingAs($owner)
            ->postJson('/assistant/uploads', ['file' => UploadedFile::fake()->image('rak.jpg')])
            ->assertOk()
            ->assertJsonPath('type', 'file')
            ->json();

        $res = $this->actingAs($owner)->postJson('/assistant/ask', [
            'message' => 'kirim not ke budi: cek rak gudang belakang besok jam 9 penting',
            'page' => '/',
            'attachments' => [$upload['id']],
        ])->assertOk()->json();

        $card = $this->actionBlock($res);
        $this->assertSame('send_note', $card['kind']);
        $this->assertSame('pending', $card['status']);
        $this->assertStringContainsString('Budi Santoso', $card['title']);
        $this->assertSame('rak.jpg', $card['files'][0]['name']);

        // Belum ada data yang berubah sebelum ACC.
        $this->assertDatabaseCount('daily_tasks', 0);

        // Karyawan lain tidak bisa menjalankan usulan milik Owner.
        $this->actingAs($budi)->postJson("/assistant/actions/{$card['id']}/approve")->assertForbidden();

        $done = $this->actingAs($owner)->postJson("/assistant/actions/{$card['id']}/approve")
            ->assertOk()
            ->assertJsonPath('action.status', 'approved')
            ->json('action');
        $this->assertSame('/tasks', $done['result']['link']);

        $task = DailyTask::query()->sole();
        $this->assertSame($budi->id, $task->assigned_to);
        $this->assertSame(now('Asia/Jakarta')->addDay()->toDateString(), $task->task_date->toDateString());
        $this->assertStringContainsString('rak gudang', strtolower($task->title.' '.$task->description));

        $message = DailyTaskMessage::query()->where('daily_task_id', $task->id)->whereNotNull('attachment_path')->sole();
        Storage::disk('local')->assertExists($message->attachment_path);

        // ACC kedua ditolak: tidak ada NOT ganda.
        $this->actingAs($owner)->postJson("/assistant/actions/{$card['id']}/approve")->assertStatus(409);
        $this->assertDatabaseCount('daily_tasks', 1);
    }

    public function test_cancelled_proposal_changes_nothing(): void
    {
        $owner = $this->user(UserRole::Owner, 'owner@example.test');
        $this->staff('Budi Santoso', 'budi@example.test');

        $card = $this->actionBlock($this->ask($owner, 'kirim not ke budi: rapikan etalase'));

        $this->actingAs($owner)->postJson("/assistant/actions/{$card['id']}/cancel")
            ->assertOk()->assertJsonPath('action.status', 'cancelled');
        $this->actingAs($owner)->postJson("/assistant/actions/{$card['id']}/approve")->assertStatus(409);
        $this->assertDatabaseCount('daily_tasks', 0);
    }

    public function test_karyawan_cannot_send_notes_through_assistant(): void
    {
        $this->staff('Budi Santoso', 'budi@example.test');
        $staff = $this->staff('Sari Wulandari', 'sari@example.test');

        $res = $this->ask($staff, 'kirim not ke budi: cek stok');

        $this->assertNull(collect($res['blocks'])->firstWhere('type', 'action'));
        $this->assertDatabaseCount('assistant_actions', 0);
    }

    public function test_owner_approves_submitted_task_with_acc(): void
    {
        $owner = $this->user(UserRole::Owner, 'owner@example.test');
        $budi = $this->staff('Budi Santoso', 'budi@example.test');

        $card = $this->actionBlock($this->ask($owner, 'kirim not ke budi: hitung ulang stok sunscreen'));
        $this->actingAs($owner)->postJson("/assistant/actions/{$card['id']}/approve")->assertOk();
        $task = DailyTask::query()->sole();
        $task->update(['status' => TaskStatus::Submitted]);

        $review = $this->actionBlock($this->ask($owner, 'acc tugas budi'));
        $this->assertSame('review_task', $review['kind']);
        $this->assertSame(TaskStatus::Submitted, $task->fresh()->status);

        $this->actingAs($owner)->postJson("/assistant/actions/{$review['id']}/approve")->assertOk();
        $this->assertSame(TaskStatus::Completed, $task->fresh()->status);
        $this->assertSame($budi->id, $task->fresh()->assigned_to);
    }

    public function test_assistant_builds_excel_and_word_files_for_owner_only(): void
    {
        Storage::fake('local');
        $this->seedData();
        $owner = $this->user(UserRole::Owner, 'owner@example.test');
        $staff = $this->staff('Sari Wulandari', 'sari@example.test');

        $xlsx = collect($this->ask($owner, 'buatkan file excel ringkasan penjualan')['blocks'])->firstWhere('type', 'file');
        $this->assertNotNull($xlsx);
        $this->assertStringEndsWith('.xlsx', $xlsx['name']);

        $docx = collect($this->ask($owner, 'buatkan dokumen word stok produk')['blocks'])->firstWhere('type', 'file');
        $this->assertStringEndsWith('.docx', $docx['name']);

        $download = $this->actingAs($owner)->get($xlsx['url'].'?download=1')->assertOk();
        $this->assertStringContainsString('attachment', (string) $download->headers->get('content-disposition'));

        // File hanya bisa diunduh pembuatnya.
        $this->actingAs($staff)->get($xlsx['url'])->assertForbidden();
    }

    public function test_upload_rejects_unsupported_files(): void
    {
        Storage::fake('local');
        $owner = $this->user(UserRole::Owner, 'owner@example.test');

        $this->actingAs($owner)
            ->postJson('/assistant/uploads', ['file' => UploadedFile::fake()->create('virus.exe', 10)])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('file');
    }

    public function test_problem_report_reaches_admin_and_reply_returns_to_user(): void
    {
        $staff = $this->staff('Sari Wulandari', 'sari@example.test');
        $admin = $this->user(UserRole::Administrator, 'admin@example.test');

        $this->actingAs($staff)->postJson('/assistant/reports', [
            'message' => 'Jawaban stok tidak cocok',
            'page' => '/inventory',
            'transcript' => [['role' => 'user', 'text' => 'stok sunscreen?']],
        ])->assertOk();

        $report = AssistantReport::query()->sole();
        $this->assertSame('open', $report->status);

        // Hanya Administrator yang membuka halaman laporan.
        $this->actingAs($staff)->get('/admin/assistant-reports')->assertForbidden();
        $this->actingAs($admin)->get('/admin/assistant-reports')
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/assistant-reports')
                ->where('counts.open', 1)
                ->where('reports.0.message', 'Jawaban stok tidak cocok')
                ->where('navStats.assistantReports', 1));

        $this->actingAs($admin)->patch("/admin/assistant-reports/{$report->id}", ['admin_note' => 'Sudah diperbaiki, coba lagi.'])
            ->assertRedirect();

        $this->actingAs($staff)->getJson('/assistant/briefing')
            ->assertOk()
            ->assertJsonPath('admin_replies.0.reply', 'Sudah diperbaiki, coba lagi.');

        // Balasan hanya muncul sekali.
        $this->actingAs($staff)->getJson('/assistant/briefing')->assertJsonCount(0, 'admin_replies');
    }

    public function test_assistant_proposes_admin_report_when_asked(): void
    {
        $staff = $this->staff('Sari Wulandari', 'sari@example.test');

        $card = $this->actionBlock($this->ask($staff, 'tolong hubungkan ke admin, jawaban asisten salah terus'));
        $this->assertSame('report_admin', $card['kind']);
        $this->assertDatabaseCount('assistant_reports', 0);

        $this->actingAs($staff)->postJson("/assistant/actions/{$card['id']}/approve")->assertOk();
        $this->assertDatabaseCount('assistant_reports', 1);
    }

    public function test_gemini_can_only_propose_notes(): void
    {
        $this->enableGemini();
        $owner = $this->user(UserRole::Owner, 'owner@example.test');
        $budi = $this->staff('Budi Santoso', 'budi@example.test');

        Http::fake(['generativelanguage.googleapis.com/*' => Http::sequence()
            ->push($this->geminiCall('cari_karyawan', ['nama' => 'budi']))
            ->push($this->geminiCall('usulkan_not', ['karyawan_ids' => [$budi->id], 'judul' => 'Cek rak', 'prioritas' => 'high']))
            ->push($this->geminiText('Draf NOT untuk Budi siap. Tekan **ACC** untuk mengirim.')),
        ]);

        $res = $this->ask($owner, 'suruh budi cek rak');

        $this->assertSame('gemini', $res['engine']);
        $card = $this->actionBlock($res);
        $this->assertSame('pending', $card['status']);
        $this->assertDatabaseCount('daily_tasks', 0);
    }

    public function test_gemini_gives_karyawan_no_note_tools(): void
    {
        $this->enableGemini();
        $staff = $this->staff('Budi Santoso', 'budi@example.test');
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response($this->geminiText('Baik.'))]);

        $this->ask($staff, 'kirim not ke semua');

        Http::assertSent(function ($r): bool {
            $tools = json_encode($r['tools'] ?? []);

            return str_contains($tools, 'laporkan_ke_admin')
                && ! str_contains($tools, 'usulkan_not')
                && ! str_contains($tools, 'usulkan_acc_tugas');
        });
    }
}
