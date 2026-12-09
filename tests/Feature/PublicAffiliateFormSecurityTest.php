<?php

namespace Tests\Feature;

use App\Models\AffiliateSubmission;
use App\Services\AffiliateFormService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PublicAffiliateFormSecurityTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, mixed> */
    private function answers(string $wa = '081233344455', string $tiktok = '@rinaglow'): array
    {
        return ['answers' => [
            'full_name' => 'Rina Affiliate',
            'age' => 23,
            'whatsapp' => $wa,
            'tiktok_username' => $tiktok,
            'shopee_username' => 'rinaglow_shop',
            'consent' => true,
        ]];
    }

    public function test_public_form_page_is_locked_down_and_hides_internal_data(): void
    {
        $form = app(AffiliateFormService::class)->ensureDefaultForm();
        $form->update(['require_access_code' => true, 'access_code' => 'KODE-RAHASIA-26']);

        $res = $this->get('/f/affiliate-junso')->assertOk();

        $csp = (string) $res->headers->get('Content-Security-Policy');
        $this->assertStringContainsString("frame-ancestors 'none'", $csp);
        $this->assertStringContainsString("form-action 'self'", $csp);
        $this->assertMatchesRegularExpression("/script-src 'self' 'nonce-[A-Za-z0-9]{32}'/", $csp);
        $res->assertHeader('X-Frame-Options', 'DENY');
        $res->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive');

        // Kode undangan & link internal CRM tidak pernah dikirim ke browser pengunjung.
        $res->assertDontSee('KODE-RAHASIA-26');
        $res->assertDontSee('/login');
        $res->assertDontSee('/owner');
    }

    public function test_submission_gets_reference_code_and_double_submit_is_not_duplicated(): void
    {
        app(AffiliateFormService::class)->ensureDefaultForm();

        $this->post('/f/affiliate-junso', $this->answers())
            ->assertRedirect()
            ->assertSessionHas('reference_code');

        $sub = AffiliateSubmission::query()->sole();
        $this->assertMatchesRegularExpression('/^AFF-[2-9A-HJ-NP-Z]{6}$/', (string) $sub->reference_code);

        // Dobel klik / kirim ulang akun yang sama: data tidak kembar, nomor sama.
        $this->post('/f/affiliate-junso', $this->answers())
            ->assertSessionHas('reference_code', $sub->reference_code);
        $this->assertSame(1, AffiliateSubmission::query()->count());

        // Akun TikTok lain dari orang yang sama tetap boleh didaftarkan.
        $this->post('/f/affiliate-junso', $this->answers(tiktok: '@rinaglow2'));
        $this->assertSame(2, AffiliateSubmission::query()->count());
    }

    public function test_submissions_are_rate_limited_per_visitor(): void
    {
        app(AffiliateFormService::class)->ensureDefaultForm();

        for ($i = 1; $i <= 5; $i++) {
            $this->post('/f/affiliate-junso', $this->answers('08123334440'.$i, "@akun{$i}"))->assertRedirect();
        }
        $this->post('/f/affiliate-junso', $this->answers('081233344499', '@akun6'))->assertStatus(429);
        $this->assertSame(5, AffiliateSubmission::query()->count());
    }

    public function test_form_visitor_cannot_reach_login_or_dashboard(): void
    {
        app(AffiliateFormService::class)->ensureDefaultForm();

        $cookie = $this->get('/f/affiliate-junso')->getCookie('junso_affiliate_form_lock', false);
        $this->assertNotNull($cookie);

        foreach (['/login', '/owner', '/admin', '/karyawan', '/settings'] as $path) {
            $this->withCookie('junso_affiliate_form_lock', 'affiliate-junso')
                ->get($path)
                ->assertRedirect('/f/affiliate-junso');
        }
    }
}
