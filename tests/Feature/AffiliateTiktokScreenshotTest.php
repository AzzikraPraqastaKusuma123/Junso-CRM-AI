<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AffiliateForm;
use App\Models\AffiliateSubmission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AffiliateTiktokScreenshotTest extends TestCase
{
    use RefreshDatabase;

    private User $staff;

    private AffiliateSubmission $sub;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');

        $this->staff = User::query()->create([
            'name' => 'Rani Staf',
            'email' => 'rani@junso.id',
            'role' => UserRole::Karyawan,
            'password' => 'Rahasia1234',
            'is_active' => true,
        ]);
        $form = AffiliateForm::query()->create([
            'slug' => 'affiliate-junso',
            'title' => 'Form Affiliate JUNSO',
            'is_active' => true,
            'fields' => [],
        ]);
        $this->sub = AffiliateSubmission::query()->create([
            'affiliate_form_id' => $form->id,
            'full_name' => 'Nadia Glow',
            'tiktok_username' => '@nadiaglow',
            'answers' => ['full_name' => 'Nadia Glow', 'pilihan' => true],
            'status' => 'baru',
            'submitted_at' => now(),
        ]);
    }

    /** @return array<string, mixed> */
    private function base(array $extra = []): array
    {
        return [
            'full_name' => 'Nadia Glow',
            'tiktok_username' => '@nadiaglow',
            'status' => 'aktif',
            ...$extra,
        ];
    }

    public function test_staff_uploads_tiktok_profile_screenshots_and_they_show_in_list(): void
    {
        $this->actingAs($this->staff)->put("/affiliates/submissions/{$this->sub->id}", $this->base([
            'screenshots' => [
                UploadedFile::fake()->image('profil.png', 600, 1200),
                UploadedFile::fake()->image('followers.jpg', 600, 1200),
            ],
        ]))->assertRedirect()->assertSessionHasNoErrors();

        $shots = $this->sub->fresh()->tiktok_screenshots;
        $this->assertCount(2, $shots);
        $this->assertSame('Rani Staf', $shots[0]['uploaded_by_name']);
        Storage::disk('local')->assertExists($shots[0]['path']);
        // Jawaban formulir lain tidak ikut berubah.
        $this->assertTrue($this->sub->fresh()->answers['pilihan']);

        $this->actingAs($this->staff)->get('/affiliates')->assertInertia(fn (Assert $page) => $page
            ->where('canEdit', true)
            ->where('canManage', false)
            ->has('submissions.data.0.tiktok_screenshots', 2)
            ->where('submissions.data.0.tiktok_screenshots.0.uploaded_by', 'Rani Staf')
            ->where('submissions.data.0.updated_by_name', 'Rani Staf'));

        $this->actingAs($this->staff)->get("/affiliates/submissions/{$this->sub->id}/screenshots/{$shots[0]['id']}")->assertOk();
    }

    public function test_remove_screenshot_deletes_file_and_limit_is_six(): void
    {
        $this->actingAs($this->staff)->put("/affiliates/submissions/{$this->sub->id}", $this->base([
            'screenshots' => array_map(fn (int $i) => UploadedFile::fake()->image("ss-{$i}.jpg"), range(1, 6)),
        ]))->assertSessionHasNoErrors();
        $shots = $this->sub->fresh()->tiktok_screenshots;
        $this->assertCount(6, $shots);

        // SS ketujuh ditolak sebelum ada yang dihapus.
        $this->actingAs($this->staff)->put("/affiliates/submissions/{$this->sub->id}", $this->base([
            'screenshots' => [UploadedFile::fake()->image('ss-7.jpg')],
        ]))->assertSessionHasErrors('screenshots');
        $this->assertCount(6, $this->sub->fresh()->tiktok_screenshots);

        // Hapus satu lalu tambah satu dalam sekali simpan.
        $this->actingAs($this->staff)->put("/affiliates/submissions/{$this->sub->id}", $this->base([
            'remove_screenshots' => [$shots[0]['id']],
            'screenshots' => [UploadedFile::fake()->image('ss-baru.jpg')],
        ]))->assertSessionHasNoErrors();
        $after = $this->sub->fresh()->tiktok_screenshots;
        $this->assertCount(6, $after);
        Storage::disk('local')->assertMissing($shots[0]['path']);
        $this->assertSame('ss-baru.jpg', end($after)['name']);
    }

    public function test_only_images_are_accepted_and_screenshots_need_login(): void
    {
        $this->actingAs($this->staff)->put("/affiliates/submissions/{$this->sub->id}", $this->base([
            'screenshots' => [UploadedFile::fake()->create('virus.php', 10, 'application/x-php')],
        ]))->assertSessionHasErrors('screenshots.0');
        $this->assertNull($this->sub->fresh()->tiktok_screenshots);

        $this->actingAs($this->staff)->put("/affiliates/submissions/{$this->sub->id}", $this->base([
            'screenshots' => [UploadedFile::fake()->image('profil.png')],
        ]));
        $shot = $this->sub->fresh()->tiktok_screenshots[0];

        auth()->logout();
        $this->get("/affiliates/submissions/{$this->sub->id}/screenshots/{$shot['id']}")->assertRedirect();
        $this->actingAs($this->staff)->get("/affiliates/submissions/{$this->sub->id}/screenshots/bukanada123")->assertNotFound();
    }

    public function test_deleting_affiliate_removes_its_screenshots(): void
    {
        $owner = User::query()->create([
            'name' => 'Owner',
            'email' => 'owner@junso.id',
            'role' => UserRole::Owner,
            'password' => 'Rahasia1234',
            'is_active' => true,
        ]);
        $this->actingAs($this->staff)->put("/affiliates/submissions/{$this->sub->id}", $this->base([
            'screenshots' => [UploadedFile::fake()->image('profil.png')],
        ]));
        $path = $this->sub->fresh()->tiktok_screenshots[0]['path'];

        $this->actingAs($owner)->delete("/affiliates/submissions/{$this->sub->id}")->assertRedirect();
        Storage::disk('local')->assertMissing($path);
    }
}
