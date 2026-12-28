<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Http\Middleware\HandleStudioInertia;
use App\Models\AiSchedulePlan;
use App\Models\StudioClaudeKey;
use App\Models\StudioProject;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Media proyek di server, tautan unggah, alat Claude untuk media, dan cadangan susunan. */
class StudioMediaTest extends TestCase
{
    use RefreshDatabase;

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['inertia.testing.ensure_pages_exist' => false]);
        config(['services.studio.require_claude' => false]);
    }

    private function user(UserRole $role = UserRole::Owner): User
    {
        return User::factory()->create(['role' => $role->value]);
    }

    private function project(User $user, array $extra = []): StudioProject
    {
        return StudioProject::query()->create(array_merge(['user_id' => $user->id, 'title' => 'Rina dan Odol', 'aspect' => '9:16', 'duration' => 0], $extra));
    }

    private function mp4(int $size = 250000): string
    {
        return "\x00\x00\x00\x18ftypmp42\x00\x00\x00\x00mp42isom".random_bytes($size);
    }

    /** Unggah file utuh potong demi potong, sama seperti browser. */
    private function upload(User $user, StudioProject $project, string $assetId, string $bytes, array $extra = [], int $part = 100000)
    {
        $parts = str_split($bytes, $part);
        $res = null;
        foreach ($parts as $i => $chunk) {
            $res = $this->actingAs($user)->post("/studio/proyek/{$project->id}/media/chunk", $extra + [
                'asset_id' => $assetId, 'index' => $i, 'total' => count($parts), 'size' => strlen($bytes),
                'chunk' => UploadedFile::fake()->createWithContent('c.bin', $chunk),
            ], ['Accept' => 'application/json']);
        }

        return $res;
    }

    private function rpc(string $key, string $tool, array $args = []): array
    {
        $res = $this->withHeaders(['Authorization' => 'Bearer '.$key])->postJson('/studio/mcp', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $args],
        ])->assertOk();

        return ['error' => (bool) $res->json('result.isError'), 'text' => (string) $res->json('result.content.0.text'), 'data' => json_decode((string) $res->json('result.content.0.text'), true)];
    }

    public function test_media_dari_editor_tersimpan_di_server_dan_bisa_dibuka_dari_browser_lain(): void
    {
        $user = $this->user();
        $project = $this->project($user);
        $bytes = $this->mp4();

        $res = $this->upload($user, $project, 'vid0001abc', $bytes, ['name' => 'rina.mp4', 'kind' => 'video', 'duration' => 14.5, 'width' => 1080, 'height' => 1920])->assertOk();
        $res->assertJsonPath('done', true)->assertJsonPath('asset.src', "/studio/media/{$project->id}/vid0001abc")
            ->assertJsonPath('asset.kind', 'video')->assertJsonPath('asset.duration', 14.5);
        // Unggahan dari editor tidak mengubah susunan di server; editor sendiri yang mencatat alamatnya.
        $this->assertNull($project->fresh()->data);

        $file = $this->actingAs($user)->get("/studio/media/{$project->id}/vid0001abc")->assertOk();
        $this->assertSame('video/mp4', $file->headers->get('Content-Type'));
        $this->assertSame($bytes, $file->getFile()->getContent());

        // Owner lain boleh melihat, Karyawan lain tidak, alamat aneh ditolak.
        $this->actingAs($this->user())->get("/studio/media/{$project->id}/vid0001abc")->assertOk();
        $this->actingAs($this->user(UserRole::Karyawan))->get("/studio/media/{$project->id}/vid0001abc")->assertForbidden();
        $this->actingAs($user)->get("/studio/media/{$project->id}/..%2Fx")->assertNotFound();
        $this->app['auth']->forgetGuards();
        $this->get("/studio/media/{$project->id}/vid0001abc")->assertRedirect(route('login'));
    }

    public function test_unggahan_media_tahan_internet_putus_dan_menolak_file_aneh(): void
    {
        $user = $this->user();
        $project = $this->project($user);
        $bytes = $this->mp4();
        $parts = str_split($bytes, 100000);
        $send = fn (int $i, string $id = 'ulang0001') => $this->actingAs($user)->post("/studio/proyek/{$project->id}/media/chunk", [
            'asset_id' => $id, 'index' => $i, 'total' => count($parts), 'size' => strlen($bytes), 'kind' => 'video',
            'chunk' => UploadedFile::fake()->createWithContent('c.bin', $parts[$i]),
        ], ['Accept' => 'application/json']);

        $send(0)->assertOk();
        $send(1)->assertOk();
        $send(1)->assertOk()->assertJsonPath('done', false);
        $src = $send(2)->assertOk()->json('asset.src');
        $this->assertSame($src, $send(2)->assertOk()->json('asset.src'));
        $this->assertSame($bytes, Storage::disk('local')->get("studio-media/{$project->id}/ulang0001"));
        $send(1, 'lompat0001')->assertStatus(409);

        // Isi file bukan media ditolak walau namanya .mp4, dan tidak tertinggal di server.
        $this->upload($user, $project, 'teks00001', str_repeat('bukan video ', 100), ['name' => 'x.mp4'])->assertStatus(422);
        $this->assertFalse(Storage::disk('local')->exists("studio-media/{$project->id}/teks00001"));
        // Hanya pemilik yang boleh mengunggah, dan id media wajib aman.
        $this->upload($this->user(), $project, 'orang0001', $this->mp4(1000))->assertForbidden();
        $this->upload($user, $project, '../evil', $this->mp4(1000))->assertStatus(422);
    }

    public function test_tautan_unggah_menambahkan_media_ke_proyek_dan_editor_yang_terbuka_memuatnya(): void
    {
        $user = $this->user();
        $project = $this->project($user);
        $inertia = ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleStudioInertia::class)->version(request())];

        $this->actingAs($user)->get("/studio/proyek/{$project->id}/unggah", $inertia)->assertOk()
            ->assertJsonPath('component', 'proyek/unggah')->assertJsonPath('props.maxFileMb', 200);
        $this->actingAs($this->user())->get("/studio/proyek/{$project->id}/unggah")->assertForbidden();

        $this->actingAs($user)->getJson("/studio/proyek/{$project->id}/versi?sejak=0")->assertOk()->assertJsonMissingPath('data');
        $this->upload($user, $project, 'foto00001', base64_decode(self::PNG), ['name' => 'produk.png', 'kind' => 'image', 'attach' => '1'])->assertOk();

        $fresh = $project->fresh();
        $this->assertSame(1, $fresh->revision);
        $this->assertSame('image', $fresh->data['assets'][0]['kind']);
        $this->assertSame(['Teks', 'Video', 'Musik'], array_column($fresh->data['tracks'], 'name'));
        $this->assertSame('media_ditambah', $fresh->auditSummary()['history'][0]['action']);

        $poll = $this->actingAs($user)->getJson("/studio/proyek/{$project->id}/versi?sejak=0")->assertOk();
        $poll->assertJsonPath('revision', 1)->assertJsonPath('data.assets.0.id', 'foto00001');
        $this->actingAs($user)->getJson("/studio/proyek/{$project->id}/versi?sejak=1")->assertOk()->assertJsonMissingPath('data');
        $this->actingAs($this->user(UserRole::Karyawan))->getJson("/studio/proyek/{$project->id}/versi?sejak=0")->assertForbidden();
    }

    public function test_claude_membuat_proyek_kosong_melihat_isi_memasang_media_tanpa_menimpa_klip(): void
    {
        $user = $this->user();
        $key = StudioClaudeKey::issue($user);

        $made = $this->rpc($key, 'buat_proyek_kosong', ['judul' => 'Rina dan Odol (video jadi)']);
        $this->assertFalse($made['error']);
        $project = StudioProject::query()->findOrFail($made['data']['proyek_id']);
        $this->assertStringEndsWith("/studio/proyek/{$project->id}/unggah", $made['data']['link_unggah']);
        $this->assertSame([], $project->data['clips']);

        $link = $this->rpc($key, 'tautan_unggah_media', ['proyek_id' => $made['data']['link']]);
        $this->assertSame($made['data']['link_unggah'], $link['data']['link_unggah']);

        $this->upload($user, $project, 'vid0002abc', $this->mp4(), ['name' => 'rina.mp4', 'kind' => 'video', 'duration' => 20, 'attach' => '1'])->assertOk();
        $seen = $this->rpc($key, 'lihat_proyek', ['proyek_id' => $project->id]);
        $this->assertSame('vid0002abc', $seen['data']['media'][0]['media_id']);
        $this->assertTrue($seen['data']['media'][0]['di_server']);
        $this->assertFalse($seen['data']['media'][0]['dipakai_di_timeline']);

        $first = $this->rpc($key, 'pasang_media', ['proyek_id' => $project->id, 'media_id' => 'vid0002abc']);
        $this->assertSame(['Video', 0, 20], [$first['data']['lapisan'], $first['data']['mulai_detik'], $first['data']['durasi_detik']]);
        // Waktu bertabrakan: klip baru masuk lapisan baru di atas Video, klip lama tidak tertimpa.
        $second = $this->rpc($key, 'pasang_media', ['proyek_id' => $project->id, 'media_id' => 'vid0002abc', 'mulai_detik' => 5, 'durasi_detik' => 3]);
        $this->assertSame('Video 2', $second['data']['lapisan']);
        $fresh = $project->fresh();
        $this->assertSame(['Teks', 'Video 2', 'Video', 'Musik'], array_column($fresh->data['tracks'], 'name'));
        $this->assertCount(2, $fresh->data['clips']);
        $this->assertSame(20.0, (float) $fresh->duration);
        $this->assertSame('claude_ai', $fresh->auditSummary()['history'][0]['action']);

        $this->assertTrue($this->rpc($key, 'pasang_media', ['proyek_id' => $project->id, 'media_id' => 'tidakada'])['error']);
        // Proyek orang lain tidak bisa dilihat atau diubah.
        $other = $this->project($this->user());
        $this->assertTrue($this->rpc($key, 'lihat_proyek', ['proyek_id' => $other->id])['error']);
        $this->assertTrue($this->rpc($key, 'pasang_media', ['proyek_id' => $other->id, 'media_id' => 'x'])['error']);
    }

    public function test_claude_mengirim_video_jadi_dari_server_ke_upload_konten_sebagai_draf(): void
    {
        $user = $this->user();
        $key = StudioClaudeKey::issue($user);
        $project = $this->project($user);
        $this->upload($user, $project, 'jadi00001', $this->mp4(), ['name' => 'rina-odol.mp4', 'kind' => 'video', 'duration' => 30, 'width' => 1080, 'height' => 1920, 'attach' => '1'])->assertOk();
        $this->upload($user, $project, 'foto00002', base64_decode(self::PNG), ['name' => 'p.png', 'kind' => 'image', 'attach' => '1'])->assertOk();

        $this->assertTrue($this->rpc($key, 'kirim_ke_upload_konten', ['proyek_id' => $project->id, 'media_id' => 'foto00002', 'platform' => ['tiktok']])['error']);

        $sent = $this->rpc($key, 'kirim_ke_upload_konten', [
            'proyek_id' => $project->id, 'media_id' => 'jadi00001', 'platform' => ['tiktok'],
            'caption' => "Rina dan Odol\n#junso", 'jadwal' => ['tiktok' => now('Asia/Jakarta')->addDay()->format('Y-m-d').' 19:00'],
        ]);
        $this->assertFalse($sent['error'], $sent['text']);
        $this->assertSame(1, $sent['data']['platforms']);
        $this->assertSame(1, AiSchedulePlan::query()->count());
        // Video asli di Media proyek tetap utuh.
        $this->assertTrue(Storage::disk('local')->exists("studio-media/{$project->id}/jadi00001"));
        $this->assertSame('kirim_crm', $project->fresh()->auditSummary()['history'][0]['action']);
    }

    public function test_susun_ulang_menyimpan_cadangan_yang_bisa_dipulihkan_dan_hapus_proyek_membersihkan_media(): void
    {
        $user = $this->user();
        $key = StudioClaudeKey::issue($user);
        $made = $this->rpc($key, 'buat_proyek_video', ['judul' => 'Odol', 'adegan' => [['waktu' => '0-5 detik', 'naskah' => 'Halo', 'teks_layar' => 'Halo']]]);
        $project = StudioProject::query()->findOrFail($made['data']['proyek_id']);
        $before = $project->data;

        $this->actingAs($user)->postJson("/studio/proyek/{$project->id}/pulihkan-susunan")->assertNotFound();
        $rebuilt = $this->actingAs($user)->postJson("/studio/proyek/{$project->id}/susun-animasi")->assertOk();
        $this->assertNotNull($rebuilt->json('backup_at'));

        $restored = $this->actingAs($user)->postJson("/studio/proyek/{$project->id}/pulihkan-susunan")->assertOk();
        $this->assertSame($before, $restored->json('data'));
        $this->actingAs($this->user())->postJson("/studio/proyek/{$project->id}/pulihkan-susunan")->assertForbidden();

        $inertia = ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleStudioInertia::class)->version(request())];
        $this->actingAs($user)->get("/studio/proyek/{$project->id}", $inertia)->assertJsonPath('props.project.backup_at', $rebuilt->json('backup_at'));

        $this->upload($user, $project, 'hapus0001', $this->mp4(1000), ['kind' => 'video'])->assertOk();
        $this->actingAs($user)->delete("/studio/proyek/{$project->id}")->assertRedirect();
        $this->assertFalse(Storage::disk('local')->exists("studio-media/{$project->id}/hapus0001"));
        $this->assertFalse(Storage::disk('local')->exists("studio-backup/{$project->id}.json"));
    }

    public function test_unggah_media_mcp_dengan_kunci_pribadi_berhasil_dan_menolak_akun_lain(): void
    {
        $owner = $this->user();
        $other = $this->user(UserRole::Karyawan);
        $project = $this->project($owner);
        $ownerKey = StudioClaudeKey::issue($owner);
        $otherKey = StudioClaudeKey::issue($other);
        $bytes = $this->mp4(220000);
        $parts = str_split($bytes, 100000);

        // Tanpa kunci atau kunci salah -> 401
        $this->post('/studio/mcp/media/chunk', [
            'proyek_id' => $project->id,
            'asset_id' => 'mcpvid001',
            'index' => 0,
            'total' => 1,
            'size' => strlen($bytes),
            'chunk' => UploadedFile::fake()->createWithContent('c.bin', $parts[0]),
        ], ['Accept' => 'application/json'])->assertUnauthorized();

        // Akun lain mencoba unggah ke proyek milik owner -> 404
        $this->withHeaders(['Authorization' => 'Bearer '.$otherKey])->post('/studio/mcp/media/chunk', [
            'proyek_id' => $project->id,
            'asset_id' => 'mcpvid001',
            'index' => 0,
            'total' => 1,
            'size' => strlen($bytes),
            'chunk' => UploadedFile::fake()->createWithContent('c.bin', $parts[0]),
        ], ['Accept' => 'application/json'])->assertNotFound();

        // Pemilik proyek mengunggah bertahap memakai Bearer key -> otomatis masuk Media proyek di server
        $last = null;
        foreach ($parts as $i => $chunk) {
            $last = $this->withHeaders(['Authorization' => 'Bearer '.$ownerKey])->post('/studio/mcp/media/chunk', [
                'proyek_id' => route('studio.projects.show', $project),
                'asset_id' => 'mcpvid001',
                'index' => $i,
                'total' => count($parts),
                'size' => strlen($bytes),
                'name' => 'promo-laptop.mp4',
                'kind' => 'video',
                'duration' => 12.5,
                'width' => 1080,
                'height' => 1920,
                'chunk' => UploadedFile::fake()->createWithContent('c.bin', $chunk),
            ], ['Accept' => 'application/json'])->assertOk();
        }
        $last->assertJsonPath('done', true)
            ->assertJsonPath('asset.id', 'mcpvid001')
            ->assertJsonPath('asset.name', 'promo-laptop.mp4')
            ->assertJsonPath('asset.duration', 12.5);

        $this->assertTrue(Storage::disk('local')->exists("studio-media/{$project->id}/mcpvid001"));

        // Claude langsung melihat media tersebut di lihat_proyek dengan di_server = true
        $seen = $this->rpc($ownerKey, 'lihat_proyek', ['proyek_id' => $project->id]);
        $this->assertFalse($seen['error'], $seen['text']);
        $this->assertSame('mcpvid001', $seen['data']['media'][0]['media_id']);
        $this->assertTrue($seen['data']['media'][0]['di_server']);
    }
}
