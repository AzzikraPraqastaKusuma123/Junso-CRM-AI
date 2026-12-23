<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\ContentPost;
use App\Models\SocialInsight;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WeeklyContentReportTest extends TestCase
{
    use RefreshDatabase;

    private CarbonImmutable $monday;

    protected function setUp(): void
    {
        parent::setUp();
        $this->monday = CarbonImmutable::now('Asia/Jakarta')->subWeek()->startOfWeek(CarbonImmutable::MONDAY);
    }

    private function tiktok(string $id, int $dayOffset, int $views, string $type = 'official'): void
    {
        ContentPost::query()->create([
            'platform' => 'tiktok',
            'external_id' => $id,
            'title' => 'Video '.$id,
            'url' => 'https://www.tiktok.com/@junso/video/'.$id,
            'posted_at' => $this->monday->addDays($dayOffset)->setTime(19, 0)->utc(),
            'views' => $views,
            'likes' => intdiv($views, 10),
            'comments' => 1,
            'shares' => 0,
            'source' => 'api',
            'account_type' => $type,
        ]);
    }

    private function user(UserRole $role): User
    {
        return User::factory()->create(['role' => $role->value, 'is_active' => true]);
    }

    public function test_report_ranks_best_and_worst_and_skips_affiliate_content(): void
    {
        foreach ([['1', 0, 500], ['2', 1, 50], ['3', 2, 900], ['4', 3, 200], ['5', 4, 120]] as [$id, $d, $v]) {
            $this->tiktok($id, $d, $v);
        }
        $this->tiktok('9', 2, 99999, 'affiliate');
        $this->tiktok('6', -3, 400);
        SocialInsight::query()->create(['platform' => 'instagram', 'remote_id' => 'ig1', 'title' => 'Reel IG', 'posted_at' => $this->monday->addDay()->utc(), 'views' => null, 'likes' => 12]);

        $res = $this->actingAs($this->user(UserRole::Karyawan))
            ->getJson('/agen/upload/report?week='.$this->monday->addDays(3)->toDateString())
            ->assertOk()
            ->assertJsonPath('from', $this->monday->toDateString())
            ->json();

        $tiktok = collect($res['platforms'])->firstWhere('key', 'tiktok');
        $this->assertSame(5, $tiktok['totals']['posts']);
        $this->assertSame(1770, $tiktok['totals']['views']);
        $this->assertSame(['Video 3', 'Video 1', 'Video 4'], array_column($tiktok['top'], 'title'));
        $this->assertSame(['Video 2', 'Video 5'], array_column($tiktok['bottom'], 'title'));
        $this->assertSame(400, $tiktok['previous']['views']);

        $ig = collect($res['platforms'])->firstWhere('key', 'instagram');
        $this->assertSame(1, $ig['totals']['posts']);
        $this->assertNull($ig['totals']['views']);
        $this->assertSame([], $ig['top']);
    }

    public function test_note_falls_back_to_rules_and_is_saved_for_the_week(): void
    {
        foreach ([['1', 0, 500], ['2', 1, 50], ['3', 2, 900], ['4', 3, 200]] as [$id, $d, $v]) {
            $this->tiktok($id, $d, $v);
        }
        $owner = $this->user(UserRole::Owner);
        $week = $this->monday->toDateString();

        $this->actingAs($owner)->postJson('/agen/upload/report/note?week='.$week)
            ->assertOk()
            ->assertJsonPath('note.engine', 'aturan');

        $this->actingAs($owner)->getJson('/agen/upload/report?week='.$week)
            ->assertOk()
            ->assertJsonPath('note.engine', 'aturan');
    }

    public function test_excel_download_and_access_rules(): void
    {
        $this->tiktok('1', 0, 500);
        $week = $this->monday->toDateString();

        $res = $this->actingAs($this->user(UserRole::Owner))->get('/agen/upload/report/export?week='.$week);
        $res->assertOk();
        $this->assertStringContainsString('laporan-konten-'.$week.'.xlsx', (string) $res->headers->get('content-disposition'));

        $this->actingAs($this->user(UserRole::Administrator))->getJson('/agen/upload/report?week='.$week)->assertOk();
        $this->actingAs($this->user(UserRole::Administrator))->postJson('/agen/upload/report/note?week='.$week)->assertOk();
    }

    public function test_future_week_is_clamped_to_this_week(): void
    {
        $this->actingAs($this->user(UserRole::Owner))
            ->getJson('/agen/upload/report?week='.CarbonImmutable::now('Asia/Jakarta')->addWeeks(3)->toDateString())
            ->assertOk()
            ->assertJsonPath('is_current', true)
            ->assertJsonPath('can_next', false);
    }
}
