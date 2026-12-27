<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AiMarketingJob;
use App\Models\AiMarketingStep;
use App\Models\AiSchedulePlan;
use App\Models\ContentPlannerVideo;
use App\Models\EditorAccessToken;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class EditorStudioTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    /** @return array{0: User, 1: array<string, string>} */
    private function editorUser(UserRole $role = UserRole::Karyawan): array
    {
        $user = User::factory()->create(['role' => $role->value]);

        return [$user, ['Authorization' => 'Bearer '.EditorAccessToken::issue($user)]];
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
            'output' => ['ringkasan' => 'x', 'konten' => [[
                'ide_id' => 'I1',
                'judul' => 'Kulit kusam pagi hari',
                'platform' => 'TikTok',
                'durasi_detik' => 15,
                'hook' => 'Kulit kusam tiap bangun tidur?',
                'adegan' => [
                    ['waktu' => '0-3 detik', 'visual' => 'Close up wajah', 'naskah' => 'Bangun tidur kusam?', 'teks_layar' => 'KULIT KUSAM?'],
                    ['waktu' => '3-10 detik', 'visual' => 'Pakai toner', 'naskah' => 'Coba ini', 'teks_layar' => 'Rutin pagi'],
                ],
                'cta' => 'Cek keranjang kuning',
                'caption' => 'Rutin pagi bareng Junso',
                'hashtag' => ['#junso', '#skincare'],
                'klaim_dipakai' => [],
            ]]],
        ]);

        return $job;
    }

    public function test_editor_membaca_skrip_yang_lolos_milik_sendiri_saja(): void
    {
        [$user, $auth] = $this->editorUser();
        $own = $this->sentJob($user, ['recipient_id' => $user->id]);
        $other = $this->sentJob(User::factory()->create(['role' => UserRole::Karyawan->value]), ['recipient_id' => User::factory()->create()->id]);
        $running = $this->sentJob($user, ['status' => AiMarketingJob::RUNNING]);

        $this->getJson('/api/editor/ai-jobs')->assertStatus(401);
        $this->getJson('/api/editor/ai-jobs', $auth)->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $own->id)
            ->assertJsonPath('data.0.konten.0.judul', 'Kulit kusam pagi hari');

        $this->getJson("/api/editor/ai-jobs/{$own->id}", $auth)->assertOk()
            ->assertJsonPath('data.konten.0.adegan.1.teks_layar', 'Rutin pagi')
            ->assertJsonPath('data.konten.0.hashtag.1', '#skincare')
            ->assertJsonPath('data.has_video', false);
        $this->getJson("/api/editor/ai-jobs/{$other->id}", $auth)->assertNotFound();
        $this->getJson("/api/editor/ai-jobs/{$running->id}", $auth)->assertNotFound();
    }

    public function test_status_produksi_tercatat_dan_tampil_di_tim_ai(): void
    {
        [$user, $auth] = $this->editorUser(UserRole::Owner);
        $job = $this->sentJob($user);
        $url = config('services.editor.url').'/proyek/01ABC';

        $this->postJson("/api/editor/ai-jobs/{$job->id}/status", ['konten' => 0, 'project_url' => 'https://jahat.test/proyek/1'], $auth)->assertStatus(422);
        $this->postJson("/api/editor/ai-jobs/{$job->id}/status", ['konten' => 5, 'project_url' => $url], $auth)->assertNotFound();
        $this->postJson("/api/editor/ai-jobs/{$job->id}/status", ['konten' => 0, 'project_url' => $url], $auth)->assertOk();

        $this->assertSame('diedit', $job->fresh()->flags['produksi']['0']['status']);
        $this->actingAs($user)->get("/ai-marketing/jobs/{$job->id}")->assertInertia(fn ($page) => $page->where('job.produksi.0.status', 'diedit'));
    }

    public function test_tombol_produksi_membawa_pekerjaan_ke_editor(): void
    {
        $user = User::factory()->create(['role' => UserRole::Owner->value]);
        $location = $this->actingAs($user)->get('/editor/buka?job=12&k=1')->headers->get('Location');

        $this->assertStringContainsString('&next='.urlencode('/dari-tim-ai/12/1'), $location);
    }

    public function test_video_jadi_masuk_upload_konten_sebagai_draf_dan_status_dikirim(): void
    {
        [$user, $auth] = $this->editorUser();
        $job = $this->sentJob($user);
        $bytes = str_pad("\x00\x00\x00\x18ftypmp42", 300000, "\x00");
        $parts = str_split($bytes, 200000);

        $path = null;
        foreach ($parts as $i => $part) {
            $res = $this->post('/api/editor/kirim/chunk', [
                'upload_id' => 'abcdefghijklmnop1234',
                'index' => $i,
                'total' => count($parts),
                'size' => strlen($bytes),
                'chunk' => UploadedFile::fake()->createWithContent('c.bin', $part),
            ], $auth + ['Accept' => 'application/json'])->assertOk();
            $path = $res->json('path') ?? $path;
        }
        $this->assertStringStartsWith("social-uploads/{$user->id}/", $path);

        $this->postJson('/api/editor/kirim', [
            'path' => $path,
            'title' => 'Kulit kusam pagi hari',
            'caption' => "Rutin pagi bareng Junso\n#junso",
            'platforms' => ['tiktok', 'instagram'],
            'name' => 'kulit-kusam.mp4',
            'duration' => 15,
            'width' => 1080,
            'height' => 1920,
            'job_id' => $job->id,
            'konten' => 0,
        ], $auth)->assertOk()->assertJsonPath('platforms', 2);

        $plan = AiSchedulePlan::query()->with('slots')->sole();
        $this->assertSame(AiSchedulePlan::DRAFT, $plan->status);
        $this->assertEqualsCanonicalizing(['tiktok', 'instagram'], $plan->slots->pluck('platform')->all());
        $this->assertSame(1, ContentPlannerVideo::query()->count());
        Storage::disk('local')->assertMissing($path);
        $this->assertSame('dikirim', $job->fresh()->flags['produksi']['0']['status']);
    }

    public function test_kiriman_ditolak_bila_file_bukan_milik_sendiri_atau_bukan_video(): void
    {
        [$user, $auth] = $this->editorUser();
        Storage::disk('local')->put('social-uploads/999/x.mp4', 'a');

        $this->postJson('/api/editor/kirim', ['path' => 'social-uploads/999/x.mp4', 'platforms' => ['tiktok']], $auth)->assertStatus(422);
        $this->post('/api/editor/kirim/chunk', [
            'upload_id' => 'qrstuvwxyzabcdef1234',
            'index' => 0,
            'total' => 1,
            'size' => 5,
            'chunk' => UploadedFile::fake()->createWithContent('c.bin', 'bukan'),
        ], $auth + ['Accept' => 'application/json'])->assertStatus(422);
    }
}
