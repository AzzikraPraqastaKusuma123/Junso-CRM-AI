<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\ActivityEvent;
use App\Models\AffiliateForm;
use App\Models\AffiliateScreening;
use App\Models\AffiliateSubmission;
use App\Models\User;
use App\Services\CrmSettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Penyaring pendaftar affiliate: AI membaca screenshot, persen dari rumus tetap, tim yang memutuskan. */
class AffiliateScreeningTest extends TestCase
{
    use RefreshDatabase;

    private function user(UserRole $role, string $name): User
    {
        return User::factory()->create(['role' => $role->value, 'is_active' => true, 'name' => $name]);
    }

    private function submission(string $handle, bool $withShots = true): AffiliateSubmission
    {
        $form = AffiliateForm::query()->firstOrCreate(['slug' => 'daftar'], ['title' => 'Daftar', 'fields' => []]);
        $sub = AffiliateSubmission::query()->create([
            'affiliate_form_id' => $form->id,
            'full_name' => 'Nama Rahasia',
            'whatsapp' => '081234567890',
            'whatsapp_normalized' => '6281234567890',
            'tiktok_username' => '@'.$handle,
            'status' => 'baru',
            'submitted_at' => now(),
        ]);
        if ($withShots) {
            Storage::disk('local')->put("affiliate-screenshots/{$sub->id}/a.png", 'gambar-profil');
            Storage::disk('local')->put("affiliate-screenshots/{$sub->id}/b.png", 'gambar-kreator');
            $sub->forceFill(['tiktok_screenshots' => [
                ['id' => 'a', 'path' => "affiliate-screenshots/{$sub->id}/a.png", 'name' => 'a.png'],
                ['id' => 'b', 'path' => "affiliate-screenshots/{$sub->id}/b.png", 'name' => 'b.png'],
            ]])->save();
        }

        return $sub;
    }

    /** @param  array<string, mixed>  $read */
    private function fakeGemini(array $read, ?string &$sent = null): void
    {
        app(CrmSettingsService::class)->update(['ai_provider' => 'gemini', 'ai_api_key' => 'kunci-uji', 'ai_model' => 'gemini-3.5-flash']);
        Http::fake(function (Request $request) use ($read, &$sent) {
            $sent = json_encode($request->data());

            return Http::response([
                'candidates' => [['content' => ['parts' => [['text' => json_encode($read)]]]]],
                'usageMetadata' => ['promptTokenCount' => 50, 'candidatesTokenCount' => 20],
            ]);
        });
    }

    public function test_pendaftar_kuat_jadi_prioritas_dan_lonceng_ke_tim_affiliate(): void
    {
        Storage::fake('local');
        $owner = $this->user(UserRole::Owner, 'Owner Junso');
        $fikri = $this->user(UserRole::Karyawan, 'Fikri');
        $elisya = $this->user(UserRole::Karyawan, 'Elisya');
        $other = $this->user(UserRole::Karyawan, 'Budi');
        $sub = $this->submission('kreatorkeren');
        $sent = null;
        $this->fakeGemini([
            'username' => '@KreatorKeren', 'followers' => 24500, 'terjual_30_hari' => 63, 'gmv_30_hari' => 4100000,
            'video_30_hari' => 12, 'kecocokan' => 90, 'keaslian' => 95, 'jenis_screenshot' => ['profil', 'pusat_kreator'],
            'ringkasan' => 'Kreator grooming pria yang aktif berjualan.',
        ], $sent);

        $this->artisan('crm:affiliate-screen')->assertSuccessful();

        $s = AffiliateScreening::query()->sole();
        $this->assertSame(AffiliateScreening::PRIORITY, $s->verdict);
        $this->assertSame(100, $s->coverage_percent);
        // 35x100 + 25x85 + 20x90 + 10x100 + 10x98 = 9405 / 100 = 94.
        $this->assertSame(94, $s->total_percent);
        $this->assertTrue($s->username_match);
        $this->assertSame('gemini', $s->ai_engine);

        // Yang dikirim ke AI hanya screenshot dan username, tanpa nama dan WhatsApp.
        $this->assertStringContainsString('inlineData', (string) $sent);
        $this->assertStringNotContainsString('Nama Rahasia', (string) $sent);
        $this->assertStringNotContainsString('6281234567890', (string) $sent);

        $bells = ActivityEvent::query()->where('action', 'affiliate.screen.priority')->get();
        $this->assertTrue($bells->contains('target_user_id', $fikri->id));
        $this->assertTrue($bells->contains('target_user_id', $elisya->id));
        $this->assertFalse($bells->contains('target_user_id', $other->id));

        // Dinilai ulang tidak membunyikan lonceng dua kali.
        $this->actingAs($owner)->post('/agen/operasional/screen', ['submission_id' => $sub->id])->assertSessionHas('success');
        $this->assertSame($bells->count(), ActivityEvent::query()->where('action', 'affiliate.screen.priority')->count());

        // Hanya tim affiliate, Owner, atau Administrator yang memutuskan.
        $this->actingAs($other)->post("/agen/operasional/screenings/{$s->id}/decide", ['decision' => 'diterima'])->assertForbidden();
        $this->actingAs($fikri)->post("/agen/operasional/screenings/{$s->id}/decide", ['decision' => 'diterima'])->assertSessionHas('success');
        $this->assertSame('diterima', $s->fresh()->decision);
        $this->assertSame('aktif', $sub->fresh()->status);
        $this->actingAs($fikri)->post("/agen/operasional/screenings/{$s->id}/decide", ['decision' => 'ditolak'])->assertSessionHas('error');

        $msg = $this->actingAs($fikri)->postJson("/agen/operasional/screenings/{$s->id}/message")->assertOk();
        $this->assertStringStartsWith('https://wa.me/6281234567890?text=', (string) $msg->json('url'));

        $this->actingAs($fikri)->get('/agen/operasional')->assertInertia(fn (Assert $page) => $page
            ->component('agents/operations')
            ->where('canDecide', true)
            ->has('screenings', 1)
            ->where('screenings.0.verdict', 'prioritas')
            ->where('screenings.0.sales_since.orders', 0)
            ->missing('screenings.0.whatsapp'));
    }

    public function test_syarat_wajib_followers_dan_username(): void
    {
        Storage::fake('local');
        $this->submission('kecil');
        $this->fakeGemini([
            'username' => 'kecil', 'followers' => 640, 'terjual_30_hari' => 5, 'kecocokan' => 80, 'keaslian' => 90,
            'ringkasan' => 'Akun kecil.',
        ]);
        $this->artisan('crm:affiliate-screen')->assertSuccessful();
        $s = AffiliateScreening::query()->sole();
        $this->assertSame(AffiliateScreening::UNQUALIFIED, $s->verdict);
        $this->assertStringContainsString('640', implode(' ', $s->reasons));

        $sub2 = $this->submission('asli');
        $this->fakeGemini([
            'username' => 'orang.lain', 'followers' => 50000, 'terjual_30_hari' => 100, 'kecocokan' => 90, 'keaslian' => 90,
            'ringkasan' => 'Username beda.',
        ]);
        $this->artisan('crm:affiliate-screen')->assertSuccessful();
        $s2 = AffiliateScreening::query()->where('affiliate_submission_id', $sub2->id)->sole();
        $this->assertSame(AffiliateScreening::UNQUALIFIED, $s2->verdict);
        $this->assertFalse($s2->username_match);
        $this->assertSame(0, ActivityEvent::query()->where('action', 'affiliate.screen.priority')->count());
    }

    public function test_angka_tak_terbaca_belum_tersedia_bukan_nol(): void
    {
        Storage::fake('local');
        $this->submission('samar');
        $this->fakeGemini(['username' => 'samar', 'followers' => 15000, 'terjual_30_hari' => null, 'kecocokan' => null, 'ringkasan' => 'Screenshot buram.']);
        $this->artisan('crm:affiliate-screen')->assertSuccessful();

        $s = AffiliateScreening::query()->sole();
        $this->assertNull($s->items_sold_30d);
        $this->assertNull($s->scores['penjualan']);
        $this->assertSame(AffiliateScreening::REVIEW, $s->verdict);
        $this->assertLessThan(60, $s->coverage_percent);
        $this->assertStringContainsString('Pusat Kreator', implode(' ', $s->reasons));

        // Tanpa AI dan tanpa screenshot: tetap dicek tim, tidak pernah dinilai nol.
        Http::fake();
        app(CrmSettingsService::class)->update(['ai_api_key' => '']);
        $this->submission('tanpass', false);
        $this->artisan('crm:affiliate-screen')->assertSuccessful();
        $s2 = AffiliateScreening::query()->latest('id')->first();
        $this->assertSame(AffiliateScreening::REVIEW, $s2->verdict);
        $this->assertNull($s2->total_percent);
        $this->assertStringContainsString('belum mengunggah screenshot', implode(' ', $s2->reasons));
    }
}
