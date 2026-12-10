<?php

namespace Tests\Feature;

use App\Enums\ChannelCode;
use App\Enums\UnifiedOrderStatus;
use App\Enums\UserRole;
use App\Models\ActivityEvent;
use App\Models\AiMarketingJob;
use App\Models\AiMarketingStep;
use App\Models\AiProductFact;
use App\Models\Channel;
use App\Models\DailyTask;
use App\Models\MasterSku;
use App\Models\OmnichannelOrder;
use App\Models\User;
use App\Services\AiMarketing\AiMarketingConfig;
use App\Services\CrmSettingsService;
use App\Services\OmnichannelSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AiMarketingTeamTest extends TestCase
{
    use RefreshDatabase;

    private const MARKERS = [
        'raka' => 'Kamu Raka',
        'cleo' => 'Kamu Cleo',
        'nara' => 'Kamu Nara',
        'tara' => 'Kamu Tara',
        'ari' => 'Kamu Ari',
    ];

    /** @var array<string, list<array<string, mixed>>> Antrean jawaban palsu per agent. */
    private array $queue = [];

    /** @var array<string, int> Jumlah panggilan per agent. */
    private array $calls = [];

    /** @var (callable(string): void)|null */
    private $beforeReply = null;

    private function user(UserRole $role, array $permissions = []): User
    {
        $user = User::factory()->create(['role' => $role->value, 'is_active' => true]);
        foreach ($permissions as $p) {
            $user->permissions()->firstOrCreate(['permission' => $p]);
        }

        return $user;
    }

    private function product(): MasterSku
    {
        return MasterSku::query()->create([
            'sku' => 'JUNSOFW', 'name' => 'Daily Face Cleanser', 'product_name' => 'Daily Face Cleanser',
            'price' => 279000, 'cost_price' => 0, 'stock_on_hand' => 40, 'safety_buffer' => 5,
            'is_bundle' => false, 'is_sellable' => true, 'is_active' => true,
        ]);
    }

    /** Pesanan dengan data pribadi pembeli yang tidak boleh terkirim ke AI. */
    private function buyerOrder(MasterSku $sku): void
    {
        app(OmnichannelSyncService::class)->ensureDefaultChannels();
        $channel = Channel::query()->where('code', ChannelCode::TikTok->value)->firstOrFail();

        $order = OmnichannelOrder::query()->create([
            'channel_id' => $channel->id,
            'external_order_id' => 'TT-RAHASIA-1',
            'order_number' => 'TT-RAHASIA-1',
            'status_unified' => UnifiedOrderStatus::Completed->value,
            'status_raw' => 'completed',
            'subtotal' => 279000,
            'gross_amount' => 279000,
            'net_payout' => 279000,
            'buyer_name' => 'Bapak Rahasia',
            'buyer_phone' => '081277776666',
            'shipping_city' => 'Jl. Melati Rahasia No. 9',
            'ordered_at' => now()->subDays(3),
            'raw_payload' => [],
        ]);
        $order->items()->create([
            'master_sku_id' => $sku->id, 'sku' => 'JUNSOFW', 'product_name' => 'Daily Face Cleanser',
            'qty' => 3, 'unit_price' => 279000, 'line_total' => 837000,
        ]);
    }

    private function configureAi(): void
    {
        app(CrmSettingsService::class)->update(['ai_provider' => 'gemini', 'ai_api_key' => 'kunci-uji', 'ai_model' => 'gemini-2.5-flash']);
    }

    /** @return array<string, mixed> */
    private function rakaReply(): array
    {
        return [
            'ringkasan' => 'Tiga ide & satu edukasi.',
            'ide' => [
                ['id' => 'x', 'judul' => 'Rutinitas pagi 30 detik', 'angle' => 'Praktis', 'target_audiens' => 'Pria aktif', 'format' => 'Video pendek', 'hook' => 'Cuma 30 detik', 'klaim_utama' => ['Membersihkan wajah dengan lembut'], 'alasan_data' => 'Terlaris'],
                ['id' => 'y', 'judul' => 'Salah kaprah cuci muka', 'angle' => 'Edukasi', 'target_audiens' => 'Pemula', 'format' => 'Video pendek', 'hook' => 'Masih pakai sabun mandi?', 'klaim_utama' => ['Praktis dipakai'], 'alasan_data' => 'Edukasi ditonton lama'],
                ['id' => 'z', 'judul' => 'Jerawat hilang semalam', 'angle' => 'Hasil cepat', 'target_audiens' => 'Remaja', 'format' => 'Video pendek', 'hook' => 'Besok mulus', 'klaim_utama' => ['Menyembuhkan jerawat dalam semalam'], 'alasan_data' => '-'],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function cleoReply(): array
    {
        return [
            'ringkasan' => 'Klaim diperiksa.',
            'klaim' => [
                ['ide_id' => 'I1', 'klaim' => 'Membersihkan wajah dengan lembut', 'status' => 'valid', 'alasan' => 'Sesuai data resmi', 'sumber' => 'Data resmi CRM'],
                ['ide_id' => 'I2', 'klaim' => 'Praktis dipakai', 'status' => 'perlu_cek', 'alasan' => 'Belum ada data', 'sumber' => 'tidak ada'],
                // AI keliru meloloskan klaim obat: sistem wajib menolaknya.
                ['ide_id' => 'I3', 'klaim' => 'Menyembuhkan jerawat dalam semalam', 'status' => 'valid', 'alasan' => '-', 'sumber' => '-'],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function naraReply(string $hook = 'Cuma 30 detik sebelum berangkat'): array
    {
        return [
            'ringkasan' => 'Satu skrip.',
            'konten' => [[
                'ide_id' => 'I1', 'judul' => 'Rutinitas pagi 30 detik', 'platform' => 'TikTok', 'durasi_detik' => 30,
                'hook' => $hook,
                'adegan' => [['waktu' => '0 sampai 3 detik', 'visual' => 'Close up', 'naskah' => $hook, 'teks_layar' => '30 detik']],
                'cta' => 'Cek keranjang kuning', 'caption' => 'Rutinitas pagi', 'hashtag' => ['junso', '#skincarepria'],
                'klaim_dipakai' => ['Membersihkan wajah dengan lembut'],
            ]],
        ];
    }

    /** @return array<string, mixed> */
    private function taraReply(int $score): array
    {
        return [
            'ringkasan' => "Skor {$score}.",
            'per_konten' => [[
                'ide_id' => 'I1', 'skor' => $score, 'kekuatan' => ['Alur jelas'],
                'masalah' => $score < 80 ? [['bagian' => 'Hook', 'masalah' => 'Kurang kuat', 'saran' => 'Sebut manfaat di awal']] : [],
            ]],
        ];
    }

    /** @return array<string, mixed> */
    private function ariReply(bool $pass = true): array
    {
        return ['ringkasan' => 'Audit selesai.', 'lolos' => $pass, 'temuan' => []];
    }

    /**
     * Gemini palsu: setiap agent dikenali dari instruksi sistemnya.
     *
     * @param  array<string, list<array<string, mixed>>>  $queue
     */
    private function fakeTeam(array $queue = []): void
    {
        $this->queue = $queue + [
            'raka' => [$this->rakaReply()],
            'cleo' => [$this->cleoReply()],
            'nara' => [$this->naraReply()],
            'tara' => [$this->taraReply(88)],
            'ari' => [$this->ariReply()],
        ];
        $this->calls = [];

        Http::fake(['generativelanguage.googleapis.com/*' => function (Request $request) {
            $data = $request->data();

            if (isset($data['tools'])) {
                return Http::response([
                    'candidates' => [[
                        'content' => ['parts' => [['text' => 'Klaim membersihkan didukung data BPOM.']]],
                        'groundingMetadata' => ['groundingChunks' => [['web' => ['uri' => 'https://cekbpom.pom.go.id', 'title' => 'BPOM']]]],
                    ]],
                    'usageMetadata' => ['promptTokenCount' => 40, 'candidatesTokenCount' => 10],
                ]);
            }

            $system = (string) ($data['systemInstruction']['parts'][0]['text'] ?? '');
            foreach (self::MARKERS as $agent => $marker) {
                if (! str_contains($system, $marker)) {
                    continue;
                }

                $this->calls[$agent] = ($this->calls[$agent] ?? 0) + 1;
                if ($this->beforeReply !== null) {
                    ($this->beforeReply)($agent);
                }
                // Jawaban terakhir dipakai ulang bila antrean habis.
                $reply = count($this->queue[$agent]) > 1 ? array_shift($this->queue[$agent]) : $this->queue[$agent][0];

                return Http::response([
                    'candidates' => [['content' => ['parts' => [['text' => json_encode($reply)]]]]],
                    'usageMetadata' => ['promptTokenCount' => 100, 'candidatesTokenCount' => 50],
                ]);
            }

            return Http::response(['error' => ['message' => 'agent tidak dikenal']], 500);
        }]);
    }

    private function startJob(User $user, array $input = []): AiMarketingJob
    {
        $this->actingAs($user)
            ->post('/ai-marketing/jobs', $input + [
                'target' => 'ari',
                'goal' => 'penjualan',
                'platform' => 'tiktok',
                'content_count' => 1,
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        return AiMarketingJob::query()->latest('id')->firstOrFail();
    }

    private function drive(User $user, AiMarketingJob $job, int $max = 20): AiMarketingJob
    {
        for ($i = 0; $i < $max; $i++) {
            $job->refresh();
            if ($job->status !== AiMarketingJob::RUNNING) {
                break;
            }
            $this->actingAs($user)
                ->post("/ai-marketing/jobs/{$job->id}/advance")
                ->assertRedirect("/ai-marketing/jobs/{$job->id}");
        }

        return $job->refresh();
    }

    public function test_full_run_is_sent_to_not_and_never_sends_buyer_data(): void
    {
        $this->configureAi();
        $sku = $this->product();
        $this->buyerOrder($sku);
        $this->fakeTeam();
        $owner = $this->user(UserRole::Owner);
        $zikra = $this->user(UserRole::Karyawan);
        $other = $this->user(UserRole::Karyawan);

        $job = $this->drive($owner, $this->startJob($owner, ['product_id' => $sku->id, 'recipient_id' => $zikra->id]));

        $this->assertSame(AiMarketingJob::SENT, $job->status);
        $this->assertNull($job->next_agent);
        $this->assertSame(['raka', 'cleo', 'nara', 'tara', 'ari'], $job->steps->pluck('agent')->all());
        // Raka, riset Cleo, Cleo, Nara, Tara, Ari.
        $this->assertSame(6, $job->ai_calls);
        $this->assertSame('Rutinitas pagi 30 detik', $job->flags['judul']);

        $raka = $job->latestStep('raka');
        $this->assertSame(['I1', 'I2', 'I3'], array_column($raka->output['ide'], 'id'));
        $this->assertStringNotContainsString('&', $raka->output['ringkasan']);

        // Klaim obat ditolak sistem walau AI bilang valid, idenya dibuang.
        $cleo = $job->latestStep('cleo');
        $i3 = collect($cleo->output['klaim'])->firstWhere('ide_id', 'I3');
        $this->assertSame('ditolak', $i3['status']);
        $this->assertSame(['I1', 'I2'], $cleo->output['ide_lolos']);
        // Belum ada data klaim resmi: klaim valid diturunkan menjadi perlu cek.
        $this->assertSame('perlu_cek', collect($cleo->output['klaim'])->firstWhere('ide_id', 'I1')['status']);
        $this->assertTrue($cleo->output['tanpa_data_resmi']);
        $this->assertSame('https://cekbpom.pom.go.id', $cleo->sources[0]['uri']);

        $this->assertSame(['#junso', '#skincarepria'], $job->latestStep('nara')->output['konten'][0]['hashtag']);
        $this->assertSame(1, $job->flags['klaim_perlu_cek']);

        Http::assertSent(function (Request $request): bool {
            $body = json_encode($request->data());

            return str_contains($body, 'Daily Face Cleanser') && str_contains($body, 'terjual_30_hari');
        });
        Http::assertNotSent(function (Request $request): bool {
            $body = json_encode($request->data());

            return str_contains($body, '081277776666')
                || str_contains($body, 'Melati Rahasia')
                || str_contains($body, 'Bapak Rahasia');
        });

        $this->actingAs($owner)
            ->get("/ai-marketing/jobs/{$job->id}")
            ->assertInertia(fn (Assert $page) => $page
                ->component('ai-marketing/show')
                ->where('demo', false)
                ->where('job.status', AiMarketingJob::SENT)
                ->where('job.can.revise', false)
                ->where('job.can.send', false)
                ->where('job.can.drive', false)
                ->where('job.recipient.name', $zikra->name)
                ->where('job.timeline.5.state', 'done')
                ->where('job.task_id', $job->daily_task_id)
                ->has('job.steps', 5));

        // Hasil langsung menjadi tugas di NOT untuk penerima, tanpa tahap persetujuan.
        $task = DailyTask::query()->findOrFail($job->daily_task_id);
        $this->assertSame($zikra->id, $task->assigned_to);
        $this->assertSame($owner->id, $task->created_by);
        $this->assertSame('konten_live', $task->category);
        $this->assertSame('/ai-marketing/jobs/'.$job->id, $task->source_path);
        $this->assertStringContainsString('Rutinitas pagi 30 detik', $task->title);
        $this->assertStringContainsString('Klaim yang perlu dicek', $task->description);
        $this->assertTrue(ActivityEvent::query()->where('target_user_id', $zikra->id)->where('link', "/tasks?task={$task->id}")->exists());

        // Penerima bisa membuka hasil lengkapnya, karyawan lain tidak.
        $this->actingAs($zikra)->get("/ai-marketing/jobs/{$job->id}")->assertOk();
        $this->actingAs($zikra)->get('/ai-marketing')->assertInertia(fn (Assert $page) => $page->has('jobs', 1)->where('access.run', false));
        $this->actingAs($other)->get("/ai-marketing/jobs/{$job->id}")->assertForbidden();
        $this->actingAs($zikra)->get('/tasks')->assertOk();
    }

    public function test_official_claims_keep_valid_status(): void
    {
        $this->configureAi();
        $sku = $this->product();
        AiProductFact::query()->create([
            'master_sku_id' => $sku->id,
            'bpom_number' => 'NA18230100001',
            'official_claims' => [['claim' => 'Membersihkan wajah dengan lembut', 'source' => 'Dokumen BPOM']],
            'forbidden_claims' => [],
        ]);
        $this->fakeTeam();
        $owner = $this->user(UserRole::Owner);

        $job = $this->drive($owner, $this->startJob($owner, ['product_id' => $sku->id]));

        $claim = collect($job->latestStep('cleo')->output['klaim'])->firstWhere('ide_id', 'I1');
        $this->assertSame('valid', $claim['status']);
        $this->assertFalse($job->latestStep('cleo')->output['tanpa_data_resmi']);
    }

    public function test_low_quality_score_sends_script_back_to_nara_then_needs_review(): void
    {
        $this->configureAi();
        $this->fakeTeam(['tara' => [$this->taraReply(60)]]);
        $owner = $this->user(UserRole::Owner);

        $job = $this->drive($owner, $this->startJob($owner));

        $this->assertSame(AiMarketingJob::NEEDS_REVIEW, $job->status);
        $this->assertSame(2, $job->revision_count);
        $this->assertSame(3, $this->calls['nara']);
        $this->assertSame(3, $this->calls['tara']);
        $this->assertArrayNotHasKey('ari', $this->calls);
        $this->assertStringContainsString('Kurang kuat', (string) $job->steps->where('agent', 'nara')->last()->feedback);

        Http::assertSent(fn (Request $request): bool => str_contains(json_encode($request->data()), 'Perbaiki draf sebelumnya'));

        // Belum dikirim ke NOT; pembuat memilih revisi atau kirim apa adanya.
        $this->assertNull($job->daily_task_id);
        $this->actingAs($owner)
            ->get("/ai-marketing/jobs/{$job->id}")
            ->assertInertia(fn (Assert $page) => $page->where('job.can.revise', true)->where('job.can.send', true));
    }

    public function test_ari_blocks_forbidden_wording_even_when_ai_says_pass(): void
    {
        $this->configureAi();
        $this->fakeTeam([
            'nara' => [$this->naraReply('Dijamin bersih permanen'), $this->naraReply()],
        ]);
        $owner = $this->user(UserRole::Owner);

        $job = $this->drive($owner, $this->startJob($owner));

        $first = $job->steps->where('agent', 'ari')->first();
        $this->assertFalse($first->passed);
        $this->assertTrue(collect($first->output['temuan'])->contains(fn ($t) => $t['oleh'] === 'sistem' && $t['tingkat'] === 'tinggi'));

        // Setelah Nara memperbaiki, Ari meloloskan.
        $this->assertSame(AiMarketingJob::SENT, $job->status);
        $this->assertSame(1, $job->revision_count);
        $this->assertSame(2, $this->calls['ari']);
    }

    public function test_job_can_stop_at_chosen_agent_and_continue_later(): void
    {
        $this->configureAi();
        $this->fakeTeam();
        $owner = $this->user(UserRole::Owner);

        $job = $this->drive($owner, $this->startJob($owner, ['target' => 'nara']));

        $this->assertSame(AiMarketingJob::PAUSED, $job->status);
        $this->assertSame('tara', $job->next_agent);
        $this->assertArrayNotHasKey('tara', $this->calls);

        $this->actingAs($owner)->post("/ai-marketing/jobs/{$job->id}/continue")->assertSessionHas('success');
        $job = $this->drive($owner, $job);

        $this->assertSame(AiMarketingJob::SENT, $job->status);
        $this->assertSame('ari', $job->target_agent);
    }

    public function test_stop_while_agent_is_working_keeps_job_stopped(): void
    {
        $this->configureAi();
        $this->fakeTeam();
        $owner = $this->user(UserRole::Owner);
        $job = $this->startJob($owner);

        // Pekerjaan dihentikan dari tab lain saat Raka sedang menunggu jawaban AI.
        $this->beforeReply = function (string $agent) use ($job): void {
            if ($agent === 'raka') {
                AiMarketingJob::query()->whereKey($job->id)->update(['status' => AiMarketingJob::STOPPED, 'next_agent' => null]);
            }
        };

        $this->actingAs($owner)->post("/ai-marketing/jobs/{$job->id}/advance");
        $job->refresh();

        $this->assertSame(AiMarketingJob::STOPPED, $job->status);
        $this->assertNull($job->next_agent);
        $this->assertSame(1, $job->steps()->count());
        $this->assertSame(1, $job->ai_calls);
    }

    public function test_failed_step_can_be_retried(): void
    {
        $this->configureAi();
        $this->fakeTeam(['raka' => [['ringkasan' => 'Kosong', 'ide' => []], $this->rakaReply()]]);
        $owner = $this->user(UserRole::Owner);

        $job = $this->drive($owner, $this->startJob($owner));
        $this->assertSame(AiMarketingJob::FAILED, $job->status);

        $this->actingAs($owner)->post("/ai-marketing/jobs/{$job->id}/retry")->assertSessionHas('success');
        $job = $this->drive($owner, $job);

        $this->assertSame(AiMarketingJob::SENT, $job->status);
    }

    public function test_needs_review_is_revised_by_creator_then_delivered_to_recipient(): void
    {
        $this->configureAi();
        $this->fakeTeam(['tara' => [$this->taraReply(60), $this->taraReply(60), $this->taraReply(60), $this->taraReply(90)]]);
        $staff = $this->user(UserRole::Karyawan, ['ai_marketing.run']);
        $zikra = $this->user(UserRole::Karyawan);

        $job = $this->drive($staff, $this->startJob($staff, ['recipient_id' => $zikra->id]));
        $this->assertSame(AiMarketingJob::NEEDS_REVIEW, $job->status);
        $this->assertNull($job->daily_task_id);
        $this->assertSame(0, DailyTask::query()->count());
        // Pembuat diberi tahu bahwa hasil perlu dicek.
        $this->assertTrue(ActivityEvent::query()->where('target_user_id', $staff->id)->where('link', "/ai-marketing/jobs/{$job->id}")->exists());

        // Penerima boleh melihat hasilnya, tetapi tidak bisa merevisi atau mengirim.
        $this->actingAs($zikra)->get("/ai-marketing/jobs/{$job->id}")
            ->assertInertia(fn (Assert $page) => $page
                ->where('job.can.revise', false)
                ->where('job.can.send', false)
                ->where('job.timeline.5.key', 'not')
                ->where('job.timeline.5.state', 'review')
                ->where('job.timeline.5.name', $zikra->name));
        $this->actingAs($zikra)
            ->post("/ai-marketing/jobs/{$job->id}/revise", ['note' => 'x'])
            ->assertForbidden();

        $this->actingAs($staff)
            ->get('/ai-marketing?status=perlu_dicek')
            ->assertInertia(fn (Assert $page) => $page
                ->where('counts.perlu_dicek', 1)
                ->where('navStats.aiAttention', 1)
                ->has('jobs', 1));

        // Revisi wajib disertai catatan.
        $this->actingAs($staff)
            ->post("/ai-marketing/jobs/{$job->id}/revise", ['note' => ''])
            ->assertSessionHasErrors('note');

        $this->actingAs($staff)
            ->post("/ai-marketing/jobs/{$job->id}/revise", ['note' => 'Hook pakai pertanyaan.'])
            ->assertSessionHas('success');
        $job->refresh();
        $this->assertSame(AiMarketingJob::RUNNING, $job->status);
        $this->assertSame('nara', $job->next_agent);
        $this->assertSame(1, $job->human_revisions);

        $job = $this->drive($staff, $job);
        $this->assertSame(AiMarketingJob::SENT, $job->status);
        Http::assertSent(fn (Request $request): bool => str_contains(json_encode($request->data()), 'Hook pakai pertanyaan.'));

        $task = DailyTask::query()->findOrFail($job->daily_task_id);
        $this->assertSame($zikra->id, $task->assigned_to);
        $this->assertSame($staff->id, $task->created_by);
        $this->assertStringNotContainsString('PERHATIAN', $task->description);
        $this->assertSame('revise', $job->decisions[0]['type']);

        // Sudah terkirim: tidak bisa direvisi atau dikirim ulang.
        $this->actingAs($staff)
            ->post("/ai-marketing/jobs/{$job->id}/send")
            ->assertSessionHas('error');
        $this->assertSame(1, DailyTask::query()->count());
    }

    public function test_needs_review_can_be_sent_anyway_with_warning(): void
    {
        $this->configureAi();
        $this->fakeTeam(['tara' => [$this->taraReply(60)]]);
        $owner = $this->user(UserRole::Owner);

        $job = $this->drive($owner, $this->startJob($owner));
        $this->assertSame(AiMarketingJob::NEEDS_REVIEW, $job->status);

        $this->actingAs($owner)
            ->post("/ai-marketing/jobs/{$job->id}/send")
            ->assertSessionHas('success');
        $job->refresh();

        $this->assertSame(AiMarketingJob::SENT, $job->status);
        $this->assertSame('send', $job->decision);
        $task = DailyTask::query()->findOrFail($job->daily_task_id);
        // Pilihan Semua Staf: tugas tanpa penerima tertentu.
        $this->assertNull($task->assigned_to);
        $this->assertStringContainsString('PERHATIAN', $task->description);
        $this->assertStringContainsString('Skor kualitas Tara', $task->description);
        $this->assertTrue(ActivityEvent::query()->where('target_role', UserRole::Karyawan->value)->where('link', "/tasks?task={$task->id}")->exists());
    }

    public function test_access_rules_for_each_role(): void
    {
        $this->configureAi();
        $this->fakeTeam();
        $plain = $this->user(UserRole::Karyawan);
        $runner = $this->user(UserRole::Karyawan, ['ai_marketing.run']);
        $other = $this->user(UserRole::Karyawan, ['ai_marketing.run']);
        $owner = $this->user(UserRole::Owner);
        $admin = $this->user(UserRole::Administrator);

        // Karyawan tanpa izin boleh melihat halaman, tetapi tidak bisa memulai.
        $this->actingAs($plain)
            ->get('/ai-marketing')
            ->assertInertia(fn (Assert $page) => $page
                ->component('ai-marketing/index')
                ->where('access.run', false)
                ->where('access.brand', false)
                ->where('brand', null)
                ->where('settings', null));
        $this->actingAs($plain)
            ->post('/ai-marketing/jobs', ['target' => 'ari', 'goal' => 'penjualan', 'platform' => 'tiktok', 'content_count' => 1])
            ->assertSessionHas('access_required', 'ai_marketing.run');
        $this->assertSame(0, AiMarketingJob::query()->count());

        $job = $this->startJob($runner);

        // Pekerjaan karyawan lain tidak terlihat.
        $this->actingAs($other)->get("/ai-marketing/jobs/{$job->id}")->assertForbidden();
        $this->actingAs($other)->post("/ai-marketing/jobs/{$job->id}/stop")->assertForbidden();
        $this->actingAs($other)
            ->get('/ai-marketing')
            ->assertInertia(fn (Assert $page) => $page->where('access.seeAll', false)->has('jobs', 0));

        // Owner melihat semua dan mengelola brand, tetapi pengaturan hanya Administrator.
        $this->actingAs($owner)
            ->get('/ai-marketing')
            ->assertInertia(fn (Assert $page) => $page
                ->where('access.seeAll', true)
                ->where('access.brand', true)
                ->where('access.settings', false)
                ->has('jobs', 1)
                ->has('productFacts'));
        $this->actingAs($owner)->put('/ai-marketing/settings', ['max_revisions' => 1, 'qc_threshold' => 70, 'daily_jobs_per_user' => 5, 'cleo_search' => false])->assertForbidden();
        $this->actingAs($runner)->put('/ai-marketing/brand', ['tone' => 'santai'])->assertForbidden();
        $this->actingAs($runner)->get('/ai-marketing/demo')->assertForbidden();

        $this->actingAs($admin)
            ->put('/ai-marketing/settings', ['max_revisions' => 1, 'qc_threshold' => 70, 'daily_jobs_per_user' => 5, 'cleo_search' => false, 'models' => ['nara' => 'gemini-2.5-pro']])
            ->assertSessionHas('success');
        $settings = app(AiMarketingConfig::class)->settings();
        $this->assertSame(1, $settings['max_revisions']);
        $this->assertSame(70, $settings['qc_threshold']);
        $this->assertFalse($settings['cleo_search']);
        $this->assertSame('gemini-2.5-pro', $settings['models']['nara']);

        $this->actingAs($admin)
            ->put('/ai-marketing/settings', ['max_revisions' => 1, 'qc_threshold' => 70, 'daily_jobs_per_user' => 5, 'cleo_search' => false, 'models' => ['nara' => 'model; drop']])
            ->assertSessionHasErrors('models.nara');
    }

    public function test_brand_and_product_claims_are_saved_by_owner(): void
    {
        $sku = $this->product();
        $owner = $this->user(UserRole::Owner);

        $this->actingAs($owner)
            ->put('/ai-marketing/brand', [
                'nama_brand' => 'JUNSO',
                'tone' => 'Santai dan percaya diri',
                'target_audiens' => 'Pria 20 sampai 35 tahun',
                'kata_terlarang' => "murah banget\n\nglowing instan",
            ])
            ->assertSessionHas('success');
        $brand = app(AiMarketingConfig::class)->brand();
        $this->assertSame(['murah banget', 'glowing instan'], $brand['kata_terlarang']);
        $this->assertTrue(app(AiMarketingConfig::class)->brandFilled());

        $this->actingAs($owner)
            ->put("/ai-marketing/products/{$sku->id}", [
                'bpom_number' => 'NA18230100001',
                'ingredients' => 'Niacinamide',
                'official_claims' => [['claim' => 'Membersihkan wajah', 'source' => 'Uji lab']],
                'forbidden_claims' => 'memutihkan',
            ])
            ->assertSessionHas('success');
        $fact = AiProductFact::query()->where('master_sku_id', $sku->id)->sole();
        $this->assertTrue($fact->isComplete());
        $this->assertSame(['memutihkan'], $fact->forbiddenClaims());

        $this->actingAs($owner)
            ->get('/ai-marketing')
            ->assertInertia(fn (Assert $page) => $page
                ->where('readiness.brand', true)
                ->where('readiness.products_filled', 1)
                ->where('products.0.has_facts', true));
    }

    public function test_daily_limit_and_missing_ai_key_are_explained(): void
    {
        $owner = $this->user(UserRole::Owner);
        app(CrmSettingsService::class)->update(['ai_provider' => 'local', 'ai_api_key' => '']);

        $this->actingAs($owner)
            ->post('/ai-marketing/jobs', ['target' => 'ari', 'goal' => 'penjualan', 'platform' => 'tiktok', 'content_count' => 1])
            ->assertSessionHas('error');
        $this->assertSame(0, AiMarketingJob::query()->count());

        $this->configureAi();
        $this->fakeTeam();
        app(AiMarketingConfig::class)->saveSettings(['max_revisions' => 2, 'qc_threshold' => 80, 'daily_jobs_per_user' => 1, 'cleo_search' => true, 'models' => []]);

        $this->startJob($owner);
        $this->actingAs($owner)
            ->post('/ai-marketing/jobs', ['target' => 'ari', 'goal' => 'penjualan', 'platform' => 'tiktok', 'content_count' => 1])
            ->assertSessionHas('error');
        $this->assertSame(1, AiMarketingJob::query()->count());
    }

    public function test_presentation_mode_shows_example_without_saving_or_calling_ai(): void
    {
        Http::fake();
        $owner = $this->user(UserRole::Owner);

        $this->actingAs($owner)
            ->get('/ai-marketing/demo?target=nara&content_count=2')
            ->assertInertia(fn (Assert $page) => $page
                ->component('ai-marketing/show')
                ->where('demo', true)
                ->where('job.id', 0)
                ->where('job.status', AiMarketingJob::PAUSED)
                ->where('job.can.drive', false)
                ->has('job.steps', 3));

        $this->actingAs($owner)
            ->get('/ai-marketing/demo')
            ->assertInertia(fn (Assert $page) => $page
                ->where('job.status', AiMarketingJob::SENT)
                ->where('job.timeline.5.state', 'done')
                ->where('job.recipient.name', 'Semua Staf')
                ->has('job.steps', 7));

        $this->assertSame(0, AiMarketingJob::query()->count());
        $this->assertSame(0, AiMarketingStep::query()->count());
        Http::assertNothingSent();
    }

    public function test_scheduler_finishes_jobs_whose_page_was_closed(): void
    {
        $this->configureAi();
        $this->fakeTeam();
        $owner = $this->user(UserRole::Owner);
        $job = $this->startJob($owner);

        // Baru dibuat: dilewati supaya tidak berebut dengan halaman.
        $this->artisan('crm:ai-marketing-run', ['--seconds' => 30])->assertSuccessful();
        $this->assertSame(0, $job->steps()->count());

        $this->travel(30)->seconds();
        $this->artisan('crm:ai-marketing-run', ['--seconds' => 30])->assertSuccessful();

        $this->assertSame(AiMarketingJob::SENT, $job->refresh()->status);
    }
}
