<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AffiliateForm;
use App\Models\AffiliateSubmission;
use App\Models\User;
use App\Services\AffiliateFormService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class PublicAffiliateScreenshotTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        app(AffiliateFormService::class)->ensureDefaultForm();
    }

    /** @return array<string, mixed> */
    private function payload(array $files = [], string $wa = '081233344455'): array
    {
        return [
            'answers' => [
                'full_name' => 'Rina Affiliate',
                'age' => 23,
                'whatsapp' => $wa,
                'tiktok_username' => '@rinaglow',
                'shopee_username' => 'rinaglow_shop',
                'consent' => true,
            ],
            'files' => ['tiktok_screenshot' => $files],
        ];
    }

    public function test_public_form_shows_screenshot_question_and_allows_blob_previews(): void
    {
        $res = $this->get('/f/affiliate-junso')->assertOk();
        $res->assertSee('SS profil TikTok');
        $res->assertSee('name="files[tiktok_screenshot][]"', false);
        $res->assertSee('enctype="multipart/form-data"', false);
        $this->assertStringContainsString("img-src 'self' data: blob:", (string) $res->headers->get('Content-Security-Policy'));
    }

    public function test_affiliate_uploads_screenshots_and_staff_can_edit_them(): void
    {
        $this->post('/f/affiliate-junso', $this->payload([
            UploadedFile::fake()->image('profil.jpg', 600, 1200),
            UploadedFile::fake()->image('followers.png', 600, 1200),
        ]))->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('reference_code');

        $sub = AffiliateSubmission::query()->sole();
        // Pertanyaan SS tidak tercampur ke username TikTok.
        $this->assertSame('@rinaglow', $sub->tiktok_username);
        $this->assertCount(2, $sub->tiktok_screenshots);
        $this->assertSame('form', $sub->tiktok_screenshots[0]['source']);
        $this->assertSame('Pendaftar: Rina Affiliate', $sub->tiktok_screenshots[0]['uploaded_by_name']);
        $this->assertSame('2 gambar', $sub->answers['tiktok_screenshot']);
        Storage::disk('local')->assertExists($sub->tiktok_screenshots[0]['path']);

        // Karyawan melihat SS dari formulir dan bisa menghapus atau menambah lewat Edit.
        $staff = User::query()->create([
            'name' => 'Rani Staf',
            'email' => 'rani@junso.id',
            'role' => UserRole::Karyawan,
            'password' => 'Rahasia1234',
            'is_active' => true,
        ]);
        $this->actingAs($staff)->get('/affiliates')->assertInertia(fn (Assert $page) => $page
            ->has('submissions.data.0.tiktok_screenshots', 2)
            ->where('submissions.data.0.tiktok_screenshots.0.source', 'form'));

        $first = $sub->tiktok_screenshots[0];
        $this->actingAs($staff)->put("/affiliates/submissions/{$sub->id}", [
            'full_name' => 'Rina Affiliate',
            'tiktok_username' => '@rinaglow',
            'status' => 'aktif',
            'remove_screenshots' => [$first['id']],
            'screenshots' => [UploadedFile::fake()->image('profil-baru.jpg')],
        ])->assertSessionHasNoErrors();

        $after = $sub->fresh()->tiktok_screenshots;
        $this->assertCount(2, $after);
        Storage::disk('local')->assertMissing($first['path']);
        $this->assertSame('Rani Staf', $after[1]['uploaded_by_name']);
    }

    public function test_only_images_up_to_three_and_required_setting_is_respected(): void
    {
        $this->post('/f/affiliate-junso', $this->payload([UploadedFile::fake()->create('virus.php', 5, 'application/x-php')]))
            ->assertSessionHasErrors('files.tiktok_screenshot.0');
        $this->post('/f/affiliate-junso', $this->payload(array_map(fn (int $i) => UploadedFile::fake()->image("ss{$i}.jpg"), range(1, 4))))
            ->assertSessionHasErrors('files.tiktok_screenshot');
        $this->assertSame(0, AffiliateSubmission::query()->count());

        // Tanpa SS tetap boleh, karena bawaannya tidak wajib.
        $this->post('/f/affiliate-junso', $this->payload())->assertSessionHasNoErrors();
        $this->assertNull(AffiliateSubmission::query()->sole()->tiktok_screenshots);

        // Karyawan menjadikannya wajib di editor formulir.
        $form = AffiliateForm::query()->where('slug', 'affiliate-junso')->firstOrFail();
        $form->update(['fields' => collect($form->fields)->map(fn ($f) => $f['key'] === 'tiktok_screenshot' ? [...$f, 'required' => true] : $f)->all()]);
        $this->post('/f/affiliate-junso', $this->payload([], '081299988877'))->assertSessionHasErrors('files.tiktok_screenshot');
    }

    public function test_resending_with_screenshots_adds_them_to_the_same_affiliate(): void
    {
        $this->post('/f/affiliate-junso', $this->payload())->assertSessionHasNoErrors();
        $this->post('/f/affiliate-junso', $this->payload([UploadedFile::fake()->image('profil.jpg')]))->assertSessionHasNoErrors();

        $sub = AffiliateSubmission::query()->sole();
        $this->assertCount(1, $sub->tiktok_screenshots);
    }

    public function test_migration_adds_screenshot_question_after_tiktok_username_once(): void
    {
        $old = AffiliateForm::query()->create([
            'slug' => 'form-lama',
            'title' => 'Form Lama',
            'is_active' => true,
            'fields' => array_values(array_filter(AffiliateFormService::defaultFields(), fn ($f) => $f['type'] !== 'image')),
        ]);

        $migration = require database_path('migrations/2026_12_15_000043_add_tiktok_screenshot_question_to_affiliate_forms.php');
        $migration->up();
        $migration->up();

        $keys = array_column($old->fresh()->fields, 'key');
        $this->assertSame(1, count(array_keys($keys, 'tiktok_screenshot')));
        $this->assertSame(array_search('tiktok_username', $keys) + 1, array_search('tiktok_screenshot', $keys));
        $this->assertSame(1, collect(DB::table('affiliate_forms')->where('slug', 'affiliate-junso')->value('fields') ? json_decode(DB::table('affiliate_forms')->where('slug', 'affiliate-junso')->value('fields'), true) : [])->where('key', 'tiktok_screenshot')->count());
    }
}
