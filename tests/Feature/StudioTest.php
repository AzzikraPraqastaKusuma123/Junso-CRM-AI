<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Http\Middleware\HandleStudioInertia;
use App\Models\AiMarketingJob;
use App\Models\AiMarketingStep;
use App\Models\AiProductFact;
use App\Models\AiSchedulePlan;
use App\Models\ContentPlannerVideo;
use App\Models\MasterSku;
use App\Models\StudioClaudeKey;
use App\Models\StudioProject;
use App\Models\User;
use App\Services\Studio\ScriptTimeline;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Studio Editor AI di dalam CRM, di /studio. */
class StudioTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        // Halaman Studio ada di resources/js/studio/pages, bukan di folder halaman CRM.
        config(['inertia.testing.ensure_pages_exist' => false]);
        // Tes lain fokus ke fitur editor; aturan wajib Claude diuji tersendiri di bawah.
        config(['services.studio.require_claude' => false]);
    }

    private function user(UserRole $role = UserRole::Karyawan): User
    {
        return User::factory()->create(['role' => $role->value]);
    }

    private function script(): array
    {
        return [
            'judul' => 'Kulit kusam pagi hari',
            'platform' => 'TikTok',
            'durasi_detik' => 15,
            'hook' => 'Kulit kusam tiap bangun tidur?',
            'adegan' => [
                ['waktu' => '0-3 detik', 'visual' => 'Close up wajah', 'naskah' => 'Bangun tidur kusam?', 'teks_layar' => ''],
                ['waktu' => '3 - 10 detik', 'visual' => 'Pakai toner', 'naskah' => 'Coba ini', 'teks_layar' => 'Rutin pagi'],
            ],
            'cta' => 'Cek keranjang kuning',
            'caption' => 'Rutin pagi bareng Junso',
            'hashtag' => ['#junso', '#skincare'],
        ];
    }

    private function sentJob(User $creator, array $extra = []): AiMarketingJob
    {
        $job = AiMarketingJob::query()->create(array_merge([
            'created_by' => $creator->id,
            'brief' => ['tujuan' => 'awareness', 'platform' => 'tiktok', 'jumlah_konten' => 1],
            'mode' => AiMarketingJob::MODE_IDE,
            'target_agent' => 'ari',
            'status' => AiMarketingJob::SENT,
            'finished_at' => now(),
        ], $extra));
        AiMarketingStep::query()->create([
            'ai_marketing_job_id' => $job->id,
            'agent' => 'nara',
            'round' => 1,
            'attempt' => 1,
            'status' => 'done',
            'passed' => true,
            'output' => ['ringkasan' => 'x', 'konten' => [$this->script() + ['ide_id' => 'I1', 'klaim_dipakai' => []]]],
        ]);

        return $job;
    }

    private function sku(array $extra = []): MasterSku
    {
        return MasterSku::query()->create(array_merge([
            'sku' => 'SKU-'.fake()->unique()->numerify('####'),
            'name' => 'Toner Junso',
            'product_name' => 'Toner Junso',
            'price' => 25000,
            'cost_price' => 9000,
            'stock_on_hand' => 5,
            'is_active' => true,
            'is_sellable' => true,
            'image_url' => 'https://junso.id/storage/toner.webp',
        ], $extra));
    }

    private function project(User $user, array $extra = []): StudioProject
    {
        return StudioProject::query()->create(array_merge(['user_id' => $user->id, 'title' => 'Iklan toner', 'aspect' => '9:16', 'duration' => 13], $extra));
    }

    private function chunk(StudioProject $project, string $id, string $bytes)
    {
        return $this->post("/studio/proyek/{$project->id}/kirim/chunk", [
            'upload_id' => $id,
            'index' => 0,
            'total' => 1,
            'size' => strlen($bytes),
            'chunk' => UploadedFile::fake()->createWithContent('c.bin', $bytes),
        ], ['Accept' => 'application/json']);
    }

    /** @return array<string, string> */
    private function inertia(): array
    {
        return ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleStudioInertia::class)->version(request())];
    }

    private function rpc(string $key, string $method, array $params = [], int $id = 1)
    {
        return $this->withHeaders(['Authorization' => 'Bearer '.$key])
            ->postJson('/studio/mcp', ['jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => $params]);
    }

    public function test_tombol_studio_di_crm_membuka_halaman_studio(): void
    {
        $user = $this->user(UserRole::Owner);

        $this->get('/editor/buka')->assertRedirect(route('login'));
        $this->get('/studio/proyek')->assertRedirect(route('login'));

        $this->assertSame(route('studio.home'), $this->actingAs($user)->get('/editor/buka')->headers->get('Location'));
        $this->assertSame(route('studio.tim-ai.open', ['job' => 12, 'konten' => 1]), $this->actingAs($user)->get('/editor/buka?job=12&k=1')->headers->get('Location'));
        $this->assertSame(route('studio.tim-ai.index'), $this->actingAs($user)->get('/editor/buka?to=tim-ai')->headers->get('Location'));
        $this->assertSame(route('studio.home'), $this->actingAs($user)->get('/editor/buka?to=jahat')->headers->get('Location'));
    }

    public function test_halaman_studio_memakai_tampilan_sendiri_yang_ringan(): void
    {
        $user = $this->user();

        $html = $this->actingAs($user)->get('/studio/proyek')->assertOk()->getContent();
        $manifest = json_decode((string) file_get_contents(public_path('build/manifest.json')), true);
        $this->assertStringContainsString($manifest['resources/js/studio.tsx']['file'], $html);
        $this->assertStringNotContainsString($manifest['resources/js/app.tsx']['file'], $html);

        $this->actingAs($user)->get('/studio/proyek', $this->inertia())->assertOk()
            ->assertJsonPath('component', 'proyek/index')
            ->assertJsonPath('props.auth.user.name', $user->name)
            ->assertJsonPath('props.auth.user.home', $user->userRole()->homePath())
            // Hitungan menu dan notifikasi CRM tidak ikut dihitung di Studio.
            ->assertJsonMissingPath('props.navStats')
            ->assertJsonMissingPath('props.activity');
    }

    public function test_beranda_menampilkan_proyek_terbaru_dan_skrip_siap_dibuat(): void
    {
        $user = $this->user();
        $this->project($user, ['title' => 'Video lama']);
        $this->project($this->user(), ['title' => 'Milik orang lain']);
        $job = $this->sentJob($user, ['recipient_id' => $user->id]);

        $this->actingAs($user)->get('/studio', $this->inertia())->assertOk()
            ->assertJsonPath('component', 'beranda')
            ->assertJsonCount(1, 'props.recent')
            ->assertJsonPath('props.recent.0.title', 'Video lama')
            ->assertJsonPath('props.ready.0.job', $job->id)
            ->assertJsonPath('props.ready.0.judul', 'Kulit kusam pagi hari')
            ->assertJsonPath('props.stats.projects', 1)
            ->assertJsonPath('props.stats.ready', 1)
            ->assertJsonPath('props.stats.claude', false);

        // Skrip yang sudah dibuat jadi proyek tidak muncul lagi di daftar siap dibuat.
        $this->actingAs($user)->get("/studio/dari-tim-ai/{$job->id}/0");
        $this->actingAs($user)->get('/studio', $this->inertia())->assertJsonCount(0, 'props.ready')->assertJsonPath('props.stats.ready', 0);
    }

    public function test_wajib_claude_menolak_buat_proyek_sampai_claude_benar_benar_tersambung(): void
    {
        config(['services.studio.require_claude' => true]);
        $user = $this->user();
        $job = $this->sentJob($user, ['recipient_id' => $user->id]);

        // Belum punya kunci: halaman tetap terbuka dengan status untuk pemberitahuan, tapi proyek tidak bisa dibuat.
        $this->actingAs($user)->get('/studio', $this->inertia())->assertOk()
            ->assertJsonPath('props.claude.status', 'belum')
            ->assertJsonPath('props.claude.required', true);
        $this->actingAs($user)->post('/studio/proyek', ['title' => 'Iklan serum', 'aspect' => '9:16'])
            ->assertRedirect(route('studio.claude.show'))->assertSessionHas('error');
        $this->actingAs($user)->get("/studio/dari-tim-ai/{$job->id}/0")->assertRedirect(route('studio.claude.show'));
        $this->assertSame(0, StudioProject::query()->count());

        // Kunci sudah dibuat tapi Claude belum pernah menyambung: masih ditolak.
        $key = StudioClaudeKey::issue($user);
        $this->actingAs($user)->get('/studio/claude', $this->inertia())->assertJsonPath('props.status', 'menunggu')
            ->assertJsonPath('props.claude.status', 'menunggu');
        $this->actingAs($user)->post('/studio/proyek', ['title' => 'Iklan serum', 'aspect' => '9:16'])->assertRedirect(route('studio.claude.show'));

        // Claude menyambung lewat connector: proyek bisa dibuat.
        $this->rpc($key, 'tools/list')->assertOk();
        $this->actingAs($user)->get('/studio', $this->inertia())->assertJsonPath('props.claude.status', 'tersambung')
            ->assertJsonPath('props.stats.claude', true);
        $this->actingAs($user)->post('/studio/proyek', ['title' => 'Iklan serum', 'aspect' => '9:16'])
            ->assertRedirect(route('studio.projects.show', StudioProject::query()->sole()));
    }

    public function test_aturan_wajib_claude_bisa_dimatikan_untuk_uji_lokal(): void
    {
        config(['services.studio.require_claude' => false]);
        $user = $this->user();

        $this->actingAs($user)->get('/studio', $this->inertia())->assertJsonPath('props.claude.required', false);
        $this->actingAs($user)->post('/studio/proyek', ['title' => 'Iklan serum', 'aspect' => '9:16'])
            ->assertRedirect(route('studio.projects.show', StudioProject::query()->sole()));
    }

    public function test_akun_nonaktif_tidak_bisa_membuka_studio(): void
    {
        $user = $this->user();
        $user->forceFill(['is_active' => false])->save();

        $this->actingAs($user)->get('/studio/proyek')->assertRedirect(route('login'));
    }

    public function test_buat_simpan_dan_hapus_proyek(): void
    {
        $user = $this->user();

        $this->actingAs($user)->post('/studio/proyek', ['title' => 'Iklan serum', 'aspect' => '9:16'])->assertRedirect();
        $project = StudioProject::query()->sole();
        $this->assertSame($user->id, (int) $project->user_id);

        $this->actingAs($user)->get("/studio/proyek/{$project->id}", $this->inertia())->assertOk()
            ->assertJsonPath('component', 'proyek/editor')
            ->assertJsonPath('props.project.can_edit', true);

        $payload = ['title' => 'Iklan serum baru', 'data' => ['version' => 1, 'tracks' => [], 'clips' => [], 'assets' => []], 'duration' => 12.5, 'revision' => 0];
        $this->actingAs($user)->putJson("/studio/proyek/{$project->id}", $payload)->assertOk()->assertJsonPath('revision', 1);
        $this->assertSame('Iklan serum baru', $project->fresh()->title);
        $this->assertSame(1, $project->fresh()->data['version']);

        $this->actingAs($user)->delete("/studio/proyek/{$project->id}")->assertRedirect(route('studio.projects.index'));
        $this->assertSame(0, StudioProject::query()->count());
    }

    public function test_dua_tab_tidak_saling_menimpa_dan_token_sesi_baru(): void
    {
        $user = $this->user();
        $project = $this->project($user);
        $data = ['version' => 1, 'tracks' => [], 'clips' => [], 'assets' => []];

        $this->actingAs($user)->putJson("/studio/proyek/{$project->id}", ['title' => 'Tab satu', 'data' => $data, 'revision' => 0])->assertOk();
        $this->actingAs($user)->putJson("/studio/proyek/{$project->id}", ['title' => 'Tab dua', 'data' => $data, 'revision' => 0])
            ->assertStatus(409)->assertJsonPath('conflict', true);
        $this->assertSame('Tab satu', $project->fresh()->title);

        $this->actingAs($user)->getJson('/studio/sesi')->assertOk()->assertJsonStructure(['token']);
    }

    public function test_karyawan_lain_tidak_bisa_membuka_dan_owner_hanya_melihat(): void
    {
        $karyawan = $this->user();
        $project = $this->project($karyawan);
        $other = $this->user();
        $boss = $this->user(UserRole::Owner);

        $this->actingAs($other)->get("/studio/proyek/{$project->id}")->assertForbidden();
        $this->actingAs($other)->putJson("/studio/proyek/{$project->id}", ['title' => 'Ubah'])->assertForbidden();
        $this->actingAs($other)->delete("/studio/proyek/{$project->id}")->assertForbidden();
        $this->actingAs($other)->get('/studio/proyek', $this->inertia())->assertJsonCount(0, 'props.projects');

        $this->actingAs($boss)->get("/studio/proyek/{$project->id}", $this->inertia())->assertOk()->assertJsonPath('props.project.can_edit', false);
        $this->actingAs($boss)->putJson("/studio/proyek/{$project->id}", ['title' => 'Ubah'])->assertForbidden();
        $this->actingAs($boss)->get('/studio/proyek', $this->inertia())->assertJsonCount(1, 'props.projects');
    }

    public function test_produk_tanpa_hpp_dan_fakta_produk(): void
    {
        $user = $this->user();
        $sku = $this->sku(['name' => 'Serum Kilau', 'product_name' => 'Serum Kilau']);
        $this->sku(['name' => 'Produk Nonaktif', 'product_name' => 'Produk Nonaktif', 'is_active' => false]);
        AiProductFact::query()->create([
            'master_sku_id' => $sku->id,
            'bpom_number' => 'NA18230100001',
            'official_claims' => [['claim' => 'Membersihkan wajah', 'source' => 'Label']],
            'forbidden_claims' => ['Menyembuhkan jerawat'],
        ]);

        $list = $this->actingAs($user)->getJson('/studio/crm/produk?q=Kilau')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Serum Kilau')
            ->assertJsonPath('data.0.has_facts', true);
        $this->assertStringNotContainsString('cost_price', $list->getContent());
        $this->assertStringNotContainsString('9000', $list->getContent());

        $this->actingAs($user)->getJson('/studio/crm/produk/'.$sku->id)->assertOk()
            ->assertJsonPath('data.facts.bpom', 'NA18230100001')
            ->assertJsonPath('data.facts.claims.0', 'Membersihkan wajah')
            ->assertJsonPath('data.facts.forbidden.0', 'Menyembuhkan jerawat');
        $this->actingAs($user)->getJson('/studio/crm/produk/999999')->assertNotFound();
    }

    public function test_foto_produk_hanya_dari_host_yang_diizinkan(): void
    {
        $user = $this->user();
        Http::fake([
            'https://junso.id/storage/a.webp' => Http::response('RIFFxxxxWEBP', 200, ['Content-Type' => 'image/webp']),
            'https://junso.id/a.svg' => Http::response('<svg onload=alert(1)>', 200, ['Content-Type' => 'image/svg+xml']),
        ]);

        foreach (['http://junso.id/a.webp', 'https://jahat.test/a.webp', 'https://junso.id:8443/a.webp', 'https://u:p@junso.id/a.webp', 'file:///etc/passwd'] as $bad) {
            $this->actingAs($user)->get('/studio/crm-gambar?u='.urlencode($bad))->assertNotFound();
        }
        $this->actingAs($user)->get('/studio/crm-gambar?u='.urlencode('https://junso.id/a.svg'))->assertNotFound();
        $this->actingAs($user)->get('/studio/crm-gambar?u='.urlencode('https://junso.id/storage/a.webp'))
            ->assertOk()->assertHeader('Content-Type', 'image/webp');
    }

    public function test_skrip_jadi_video_animasi_tanpa_ai(): void
    {
        $built = (new ScriptTimeline)->build($this->script(), ['id' => 3, 'name' => 'Toner', 'image_url' => 'https://junso.id/a.webp'], null, 7, 0);
        $clips = collect($built['data']['clips']);
        $track = fn (string $name) => collect($built['data']['tracks'])->firstWhere('name', $name)['id'];
        $on = fn (string $name) => $clips->where('trackId', $track($name))->values();

        $this->assertSame(['Teks', 'Subtitle', 'Ajakan', 'Video', 'Latar', 'Musik'], collect($built['data']['tracks'])->pluck('name')->all());
        $this->assertSame(13.0, (float) $built['duration']);
        $this->assertSame(['Kulit kusam tiap bangun tidur?', 'Rutin pagi'], $on('Teks')->pluck('text')->all());
        $this->assertSame(['shake', 'none'], $on('Teks')->pluck('motion')->all());
        $this->assertSame(['Bangun tidur kusam?', 'Coba ini'], $on('Subtitle')->pluck('text')->all());
        $this->assertSame(['shape', 'shape', 'shape'], $on('Latar')->pluck('kind')->all());
        $this->assertSame([3.0, 10.0], $on('Video')->pluck('start')->map(fn ($v) => (float) $v)->all());
        $this->assertSame('Cek keranjang kuning', $on('Ajakan')->sole()['text']);
        $this->assertStringStartsWith('/studio/crm-gambar?u=', $built['data']['assets'][0]['src']);
    }

    public function test_buka_skrip_tim_ai_membuat_proyek_sekali_dan_tercatat_diedit(): void
    {
        $user = $this->user();
        $job = $this->sentJob($user, ['recipient_id' => $user->id]);
        $other = $this->sentJob($this->user(), ['recipient_id' => $this->user()->id]);

        $this->actingAs($user)->get('/studio/tim-ai', $this->inertia())->assertOk()
            ->assertJsonPath('component', 'tim-ai')
            ->assertJsonPath('props.error', null)
            ->assertJsonCount(1, 'props.jobs')
            ->assertJsonPath('props.jobs.0.konten.0.judul', 'Kulit kusam pagi hari');

        $this->actingAs($user)->get("/studio/dari-tim-ai/{$job->id}/0")->assertRedirect();
        $project = StudioProject::query()->sole();
        $this->assertSame(['tim-ai', $job->id, 0], [$project->meta['source'], $project->crm_job_id, $project->crm_konten]);
        $this->assertSame('Kulit kusam pagi hari', $project->title);
        $this->assertSame('diedit', $job->fresh()->flags['produksi']['0']['status']);
        $this->assertSame(route('studio.projects.show', $project), $job->fresh()->flags['produksi']['0']['project_url']);

        $this->actingAs($user)->get("/studio/dari-tim-ai/{$job->id}/0")->assertRedirect(route('studio.projects.show', $project));
        $this->assertSame(1, StudioProject::query()->count());
        $this->actingAs($user)->get("/studio/dari-tim-ai/{$job->id}/4")->assertRedirect(route('studio.tim-ai.index'));
        $this->actingAs($user)->get("/studio/dari-tim-ai/{$other->id}/0")->assertRedirect(route('studio.tim-ai.index'));
        $this->assertSame(1, StudioProject::query()->count());
    }

    public function test_video_mentah_tim_ai_hanya_untuk_yang_berhak(): void
    {
        $user = $this->user();
        Storage::disk('local')->put('ai-marketing/v.mp4', 'video');
        $job = $this->sentJob($user, ['recipient_id' => $user->id, 'mode' => AiMarketingJob::MODE_VIDEO, 'video_path' => 'ai-marketing/v.mp4', 'video_name' => 'v.mp4']);
        $plain = $this->sentJob($user, ['recipient_id' => $user->id]);

        $this->actingAs($user)->get("/studio/crm/tim-ai/{$job->id}/video")->assertOk()->assertHeader('Content-Type', 'video/mp4');
        $this->actingAs($user)->get("/studio/crm/tim-ai/{$plain->id}/video")->assertNotFound();
        $this->actingAs($this->user())->get("/studio/crm/tim-ai/{$job->id}/video")->assertNotFound();
    }

    public function test_proyek_lama_disusun_ulang_tanpa_menghapus_rekaman_dan_musik(): void
    {
        $user = $this->user();
        $old = (new ScriptTimeline)->build($this->script(), ['id' => 3, 'name' => 'Toner', 'image_url' => 'https://junso.id/a.webp'], null, 7, 0);
        $data = $old['data'];
        $data['clips'] = [['id' => 'diam', 'trackId' => collect($data['tracks'])->firstWhere('name', 'Video')['id'], 'kind' => 'image', 'assetId' => $data['assets'][0]['id'], 'start' => 0, 'duration' => 13]];
        $data['tracks'][] = ['id' => 'rek', 'kind' => 'visual', 'name' => 'Rekaman', 'muted' => false, 'hidden' => false];
        $data['assets'][] = ['id' => 'v1', 'name' => 'rekaman.mp4', 'kind' => 'video', 'duration' => 3, 'size' => 10];
        $data['clips'][] = ['id' => 'r1', 'trackId' => 'rek', 'kind' => 'video', 'assetId' => 'v1', 'start' => 0, 'duration' => 3];
        $musik = collect($data['tracks'])->firstWhere('kind', 'audio')['id'];
        $data['assets'][] = ['id' => 'm1', 'name' => 'lagu.mp3', 'kind' => 'audio', 'duration' => 30, 'size' => 10];
        $data['clips'][] = ['id' => 'a1', 'trackId' => $musik, 'kind' => 'audio', 'assetId' => 'm1', 'start' => 0, 'duration' => 13];
        $project = $this->project($user, ['title' => 'Lama', 'data' => $data, 'meta' => $old['meta'], 'crm_job_id' => 7, 'crm_konten' => 0]);

        $new = $this->actingAs($user)->postJson("/studio/proyek/{$project->id}/susun-animasi")->assertOk()->json('data');
        $clips = collect($new['clips']);

        $this->assertNotContains('diam', $clips->pluck('id'));
        $this->assertSame(['r1', 'a1'], $clips->whereIn('id', ['r1', 'a1'])->pluck('id')->values()->all());
        $this->assertSame(['Teks', 'Subtitle', 'Ajakan', 'Rekaman', 'Video', 'Latar', 'Musik'], collect($new['tracks'])->pluck('name')->all());
        $this->assertCount(1, collect($new['assets'])->where('kind', 'image'));
        $this->assertSame('diam', $project->fresh()->data['clips'][0]['id']);

        $this->actingAs($this->user())->postJson("/studio/proyek/{$project->id}/susun-animasi")->assertForbidden();
    }

    public function test_video_jadi_masuk_upload_konten_dengan_jadwal_dan_status_dikirim(): void
    {
        $user = $this->user(UserRole::Owner);
        $job = $this->sentJob($user);
        $project = $this->project($user, ['crm_job_id' => $job->id, 'crm_konten' => 0]);
        $bytes = str_pad("\x00\x00\x00\x18ftypmp42", 300000, "\x00");
        $tomorrow = now('Asia/Jakarta')->addDay()->format('Y-m-d');

        // Dua potongan berurutan, sama seperti Upload Konten.
        $parts = str_split($bytes, 200000);
        $path = null;
        foreach ($parts as $i => $part) {
            $path = $this->actingAs($user)->post("/studio/proyek/{$project->id}/kirim/chunk", [
                'upload_id' => 'abcdefghijklmnop1234', 'index' => $i, 'total' => count($parts), 'size' => strlen($bytes),
                'chunk' => UploadedFile::fake()->createWithContent('c.bin', $part),
            ], ['Accept' => 'application/json'])->assertOk()->json('path') ?? $path;
        }
        $this->assertStringStartsWith("social-uploads/{$user->id}/", $path);

        $res = $this->actingAs($user)->postJson("/studio/proyek/{$project->id}/kirim", [
            'path' => $path,
            'title' => 'Kulit kusam pagi hari',
            'caption' => "Rutin pagi\n#junso",
            'platforms' => ['tiktok', 'instagram'],
            'duration' => 13, 'width' => 1080, 'height' => 1920,
            'times' => ['tiktok' => $tomorrow.' 19:00', 'instagram' => $tomorrow.' 20:30'],
        ])->assertOk()->assertJsonPath('platforms', 2);

        $plan = AiSchedulePlan::query()->with('slots')->sole();
        $this->assertSame(AiSchedulePlan::DRAFT, $plan->status);
        $slots = $plan->slots->keyBy('platform');
        $this->assertSame($tomorrow.' 19:00', $slots['tiktok']->scheduled_at->timezone('Asia/Jakarta')->format('Y-m-d H:i'));
        $this->assertSame(1, ContentPlannerVideo::query()->count());
        $this->assertCount(2, $res->json('jadwal'));
        $this->assertSame('dikirim', $job->fresh()->flags['produksi']['0']['status']);

        // Jam yang sudah lewat ditolak dengan pesan yang jelas.
        $late = $this->actingAs($user)->chunk($project, 'jadwal1111111111abcd', $bytes)->json('path');
        $this->actingAs($user)->postJson("/studio/proyek/{$project->id}/kirim", [
            'path' => $late, 'platforms' => ['tiktok'],
            'times' => ['tiktok' => now('Asia/Jakarta')->subHour()->format('Y-m-d H:i')],
        ])->assertStatus(422)->assertJsonPath('message', 'Jam tayang TikTok minimal 5 menit dari sekarang.');
    }

    public function test_potongan_yang_dikirim_ulang_saat_internet_putus_tidak_merusak_video(): void
    {
        $user = $this->user(UserRole::Owner);
        $project = $this->project($user);
        $bytes = "\x00\x00\x00\x18ftypmp42".random_bytes(250000);
        $parts = str_split($bytes, 100000);
        $send = fn (int $i) => $this->actingAs($user)->post("/studio/proyek/{$project->id}/kirim/chunk", [
            'upload_id' => 'ulangulangulang12345', 'index' => $i, 'total' => count($parts), 'size' => strlen($bytes),
            'chunk' => UploadedFile::fake()->createWithContent('c.bin', $parts[$i]),
        ], ['Accept' => 'application/json']);

        $send(0)->assertOk();
        $send(1)->assertOk();
        // Jawaban potongan kedua tidak sampai ke browser, jadi potongan itu dikirim lagi.
        $send(1)->assertOk()->assertJsonPath('done', false);
        $path = $send(2)->assertOk()->json('path');
        // Jawaban potongan terakhir juga hilang: kiriman ulang memakai hasil yang sama.
        $this->assertSame($path, $send(2)->assertOk()->json('path'));
        $this->assertSame($bytes, Storage::disk('local')->get($path));

        // Melompati potongan tetap ditolak.
        $this->actingAs($user)->post("/studio/proyek/{$project->id}/kirim/chunk", [
            'upload_id' => 'lompatlompatlompat12', 'index' => 1, 'total' => 3, 'size' => strlen($bytes),
            'chunk' => UploadedFile::fake()->createWithContent('c.bin', $parts[1]),
        ], ['Accept' => 'application/json'])->assertStatus(409);

        // Kiriman akhir mengembalikan riwayat agar editor tahu video ini sudah dikirim.
        $res = $this->actingAs($user)->postJson("/studio/proyek/{$project->id}/kirim", [
            'path' => $path, 'platforms' => ['tiktok'],
            'times' => ['tiktok' => now('Asia/Jakarta')->addDay()->format('Y-m-d').' 19:00'],
        ])->assertOk();
        $this->assertSame('kirim_crm', $res->json('history.0.action'));
    }

    public function test_editor_tahu_akun_mana_yang_boleh_mengirim_ke_upload_konten(): void
    {
        $owner = $this->user(UserRole::Owner);
        $this->actingAs($owner)->get('/studio/proyek/'.$this->project($owner)->id, $this->inertia())
            ->assertOk()->assertJsonPath('props.project.can_send', true);

        $other = $this->user(UserRole::Owner);
        $project = $this->project($owner);
        $res = $this->actingAs($other)->get('/studio/proyek/'.$project->id, $this->inertia());
        if ($res->status() === 200) {
            $res->assertJsonPath('props.project.can_send', false);
        } else {
            $res->assertForbidden();
        }
    }

    public function test_kiriman_ditolak_bila_bukan_pemilik_bukan_video_atau_file_orang_lain(): void
    {
        $user = $this->user();
        $project = $this->project($user);
        Storage::disk('local')->put('social-uploads/999/x.mp4', 'a');

        $this->actingAs($user)->chunk($project, 'qrstuvwxyzabcdef1234', 'bukan')->assertStatus(422);
        $this->actingAs($user)->postJson("/studio/proyek/{$project->id}/kirim", ['path' => 'social-uploads/999/x.mp4', 'platforms' => ['tiktok']])->assertStatus(422);
        $this->actingAs($this->user())->chunk($project, 'qrstuvwxyzabcdef5678', 'abc')->assertForbidden();
        $this->actingAs($this->user())->postJson("/studio/proyek/{$project->id}/kirim", ['path' => 'x', 'platforms' => ['tiktok']])->assertForbidden();
    }

    public function test_usulan_jam_tayang_terbaik(): void
    {
        $user = $this->user(UserRole::Owner);
        $tomorrow = now('Asia/Jakarta')->addDay()->format('Y-m-d');

        $res = $this->actingAs($user)->getJson('/studio/crm/jam-terbaik?date='.$tomorrow.'&platforms[]=tiktok&platforms[]=facebook')->assertOk();
        $this->assertMatchesRegularExpression('/^\d{2}:\d{2}$/', (string) $res->json('times.tiktok.time'));
        $this->assertNotNull($res->json('times.facebook.date'));
        $this->actingAs($user)->getJson('/studio/crm/jam-terbaik?date=besok&platforms[]=tiktok')->assertStatus(422);
    }

    public function test_halaman_ai_marketing_tetap_menampilkan_status_produksi(): void
    {
        $user = $this->user(UserRole::Owner);
        $job = $this->sentJob($user, ['recipient_id' => $user->id, 'flags' => ['produksi' => ['0' => ['status' => 'diedit', 'by' => 'Zikra']]]]);

        $this->actingAs($user)->get('/ai-marketing')->assertInertia(fn ($page) => $page
            ->where('jobs', fn ($jobs) => collect($jobs)->firstWhere('id', $job->id)['produksi']['0']['by'] === 'Zikra'));
        $this->actingAs($user)->get("/ai-marketing/jobs/{$job->id}")->assertInertia(fn ($page) => $page->where('job.produksi.0.status', 'diedit'));
    }

    public function test_connector_claude_tanpa_kunci_atau_kunci_salah_ditolak(): void
    {
        $this->postJson('/studio/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->assertStatus(401);
        $this->rpc('jse_'.str_repeat('a', 43), 'tools/list')->assertStatus(401);
        $key = StudioClaudeKey::issue($this->user());
        // Kunci tidak boleh dikirim lewat alamat URL.
        $this->postJson('/studio/mcp?key='.$key, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->assertStatus(401);
        $this->get('/studio/mcp')->assertStatus(405);
    }

    public function test_connector_claude_tanpa_sesi_dan_akun_nonaktif_ditolak(): void
    {
        $user = $this->user();
        $key = StudioClaudeKey::issue($user);

        $res = $this->rpc($key, 'initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => new \stdClass]);
        $res->assertOk()
            ->assertJsonPath('result.protocolVersion', '2025-06-18')
            ->assertJsonPath('result.serverInfo.name', 'junso-studio-editor');
        // Connector tidak membuat sesi atau cookie apa pun.
        $this->assertEmpty($res->headers->getCookies());

        $this->withHeaders(['Authorization' => 'Bearer '.$key])
            ->postJson('/studio/mcp', ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'])->assertStatus(202);
        $names = collect($this->rpc($key, 'tools/list')->assertOk()->json('result.tools'))->pluck('name')->all();
        $this->assertSame(['cari_produk', 'fakta_produk', 'daftar_skrip_tim_ai', 'lihat_skrip_tim_ai', 'buat_proyek_video', 'buat_proyek_kosong', 'lihat_proyek', 'tautan_unggah_media', 'pasang_media', 'kirim_ke_upload_konten', 'daftar_proyek'], $names);
        $this->assertNotNull(StudioClaudeKey::query()->sole()->used_at);

        $user->forceFill(['is_active' => false])->save();
        $this->rpc($key, 'tools/list')->assertStatus(401);
    }

    public function test_claude_membuat_proyek_video_dengan_foto_produk_dan_mencari_produk(): void
    {
        $user = $this->user();
        $key = StudioClaudeKey::issue($user);
        $sku = $this->sku(['name' => 'Hair Cream Junso', 'product_name' => 'Hair Cream Junso']);

        $search = json_decode($this->rpc($key, 'tools/call', ['name' => 'cari_produk', 'arguments' => ['kata' => 'hair']])->json('result.content.0.text'), true);
        $this->assertSame('Hair Cream Junso', $search['produk'][0]['nama']);
        $this->assertArrayNotHasKey('cost_price', $search['produk'][0]);

        $res = $this->rpc($key, 'tools/call', ['name' => 'buat_proyek_video', 'arguments' => [
            'judul' => 'Rambut rapi seharian',
            'durasi_detik' => 15,
            'produk_id' => $sku->id,
            'hook' => 'Rambut lepek jam 10 pagi?',
            'adegan' => [
                ['waktu' => '0-3 detik', 'visual' => 'Rambut lepek', 'naskah' => 'Lepek lagi?', 'teks_layar' => ''],
                ['waktu' => '3-12 detik', 'visual' => 'Pakai hair cream', 'naskah' => 'Cukup sedikit', 'teks_layar' => 'Rapi sampai malam'],
            ],
            'cta' => 'Cek keranjang kuning',
        ]]);
        $res->assertOk()->assertJsonPath('result.isError', false);
        $data = json_decode($res->json('result.content.0.text'), true);
        $project = StudioProject::query()->findOrFail($data['proyek_id']);
        $this->assertSame($user->id, (int) $project->user_id);
        $this->assertSame('claude', $project->meta['source']);
        $this->assertSame(route('studio.projects.show', $project), $data['link']);
        $this->assertTrue($data['foto_produk']);
        $this->assertStringStartsWith('/studio/crm-gambar?u=', $project->data['assets'][0]['src']);

        $bad = $this->rpc($key, 'tools/call', ['name' => 'buat_proyek_video', 'arguments' => ['judul' => 'Tanpa adegan']]);
        $bad->assertOk()->assertJsonPath('result.isError', true);
        $missing = $this->rpc($key, 'tools/call', ['name' => 'fakta_produk', 'arguments' => ['produk_id' => 999999]]);
        $missing->assertOk()->assertJsonPath('result.isError', true);
        $this->assertStringContainsString('Produk tidak ditemukan', $missing->json('result.content.0.text'));
        $this->rpc($key, 'metode/aneh')->assertOk()->assertJsonPath('error.code', -32601);
    }

    public function test_claude_hanya_membaca_skrip_milik_akunnya(): void
    {
        $user = $this->user();
        $key = StudioClaudeKey::issue($user);
        $own = $this->sentJob($user, ['recipient_id' => $user->id]);
        $other = $this->sentJob($this->user(), ['recipient_id' => $this->user()->id]);

        $list = json_decode($this->rpc($key, 'tools/call', ['name' => 'daftar_skrip_tim_ai', 'arguments' => []])->json('result.content.0.text'), true);
        $this->assertSame([$own->id], array_column($list['pekerjaan'], 'id'));
        $this->rpc($key, 'tools/call', ['name' => 'lihat_skrip_tim_ai', 'arguments' => ['pekerjaan_id' => $other->id]])->assertJsonPath('result.isError', true);
    }

    public function test_halaman_kunci_claude_buat_ganti_dan_putus(): void
    {
        $user = $this->user();

        $this->actingAs($user)->get('/studio/claude', $this->inertia())->assertOk()
            ->assertJsonPath('component', 'claude')
            ->assertJsonPath('props.connected', false)
            ->assertJsonPath('props.connectorUrl', route('studio.mcp.handle'))
            ->assertJsonCount(11, 'props.tools');

        $first = $this->actingAs($user)->postJson('/studio/claude/kunci')->assertOk()->json('key');
        $this->assertStringStartsWith('jse_', $first);
        $this->assertDatabaseMissing('studio_claude_keys', ['key_hash' => $first]);

        $second = $this->actingAs($user)->postJson('/studio/claude/kunci')->json('key');
        $this->rpc($first, 'tools/list')->assertStatus(401);
        $this->rpc($second, 'tools/list')->assertOk();

        $this->actingAs($user)->deleteJson('/studio/claude/kunci')->assertOk();
        $this->rpc($second, 'tools/list')->assertStatus(401);
    }
}
