<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\ContentPost;
use App\Models\User;
use App\Services\Assistant\AiResultsReader;
use App\Services\Assistant\GeminiAssistant;
use App\Services\Assistant\PlatformPlaybook;
use App\Services\Assistant\TopicGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use ReflectionMethod;
use Tests\TestCase;

/** Upgrade Asisten AI: penjaga topik dasbor, satu pintu hasil AI, diagnosa views, dan panduan strategi. */
class AssistantUpgradeTest extends TestCase
{
    use RefreshDatabase;

    private function user(UserRole $role): User
    {
        return User::query()->create(['name' => $role->value, 'email' => $role->value.'@example.test', 'role' => $role, 'password' => 'Rahasia1234']);
    }

    public function test_guard_blocks_clear_off_topic_questions(): void
    {
        foreach (['Resep nasi goreng yang enak dong', 'Siapa presiden yang menang pemilu?', 'Tolong kerjakan PR matematika saya', 'Ramalan zodiak hari ini', 'Prediksi skor bola nanti malam'] as $q) {
            $this->assertTrue(TopicGuard::isOffTopic($q), $q);
        }
    }

    public function test_guard_lets_dashboard_questions_through(): void
    {
        foreach (['Kenapa views video TikTok kita turun?', 'Produk apa yang perlu restock?', 'Buat caption lagu untuk video produk serum', 'halo', 'terima kasih', 'Obat jerawat Junso mana yang paling laku?', 'Strategi algoritma Shopee supaya produk naik'] as $q) {
            $this->assertFalse(TopicGuard::isOffTopic($q), $q);
        }
    }

    public function test_guard_lets_general_marketing_questions_through(): void
    {
        foreach (['Jelaskan teori STP dan positioning', 'Contoh copywriting AIDA yang bagus', 'Bagaimana strategi branding brand lokal agar dikenal?', 'Apa itu funnel TOFU MOFU BOFU?', 'Analisis kompetitor skincare pria di Indonesia', 'Brand values: Precision dan Simplicity, buatkan pilar konten'] as $q) {
            $this->assertFalse(TopicGuard::isOffTopic($q), $q);
        }
    }

    public function test_long_message_up_to_limit_is_accepted(): void
    {
        $user = $this->user(UserRole::Karyawan);
        $long = 'Brand values Junso: Precision, Simplicity, dan Confidence untuk pria modern. '.str_repeat('Rutinitas skincare harus singkat dan jelas. ', 150);
        $this->assertGreaterThan(5000, mb_strlen($long));

        $this->actingAs($user)->postJson('/assistant/ask', ['message' => mb_substr($long, 0, 8000)])->assertOk();
        $this->actingAs($user)->postJson('/assistant/ask', ['message' => str_repeat('a', 8001)])->assertUnprocessable();
    }

    public function test_marketing_knowledge_is_in_prompt_for_business_roles_only(): void
    {
        $prompt = new ReflectionMethod(GeminiAssistant::class, 'systemPrompt');
        foreach ([UserRole::Owner, UserRole::Karyawan] as $role) {
            $text = $prompt->invoke(app(GeminiAssistant::class), $this->user($role), '/', 'tes');
            $this->assertStringContainsString('PENGETAHUAN MARKETING UMUM', $text, $role->value);
        }
        $admin = $prompt->invoke(app(GeminiAssistant::class), $this->user(UserRole::Administrator), '/', 'tes');
        $this->assertStringNotContainsString('PENGETAHUAN MARKETING UMUM', $admin);
    }

    public function test_off_topic_chat_is_refused_without_calling_ai(): void
    {
        $res = $this->actingAs($this->user(UserRole::Karyawan))
            ->postJson('/assistant/ask', ['message' => 'Resep rendang padang dong'])
            ->assertOk()->json();

        $this->assertSame('guard', $res['engine']);
        $this->assertStringStartsWith(TopicGuard::REFUSAL, $res['reply']);
        $this->assertCount(3, $res['suggestions']);
    }

    public function test_new_tools_are_available_for_business_roles_only(): void
    {
        $tools = new ReflectionMethod(GeminiAssistant::class, 'tools');
        $names = fn (User $u): array => array_column($tools->invoke(app(GeminiAssistant::class), $u), 'name');

        foreach ([UserRole::Owner, UserRole::Karyawan] as $role) {
            $list = $names($this->user($role));
            foreach (['baca_hasil_ai', 'diagnosa_views_konten', 'panduan_strategi_platform'] as $tool) {
                $this->assertContains($tool, $list, $role->value.' '.$tool);
            }
        }
        $this->assertNotContains('baca_hasil_ai', $names($this->user(UserRole::Administrator)));
    }

    public function test_system_prompt_always_ends_with_topic_rule(): void
    {
        $prompt = new ReflectionMethod(GeminiAssistant::class, 'systemPrompt');
        foreach ([UserRole::Owner, UserRole::Karyawan, UserRole::Administrator] as $role) {
            $text = $prompt->invoke(app(GeminiAssistant::class), $this->user($role), '/', 'tes');
            $this->assertStringEndsWith(trim(TopicGuard::promptRule()), trim($text));
        }
    }

    public function test_results_reader_refuses_administrator_and_unknown_source(): void
    {
        $reader = app(AiResultsReader::class);
        try {
            $reader->read($this->user(UserRole::Administrator), 'qc_komplain');
            $this->fail('Administrator seharusnya ditolak.');
        } catch (InvalidArgumentException) {
            $this->assertTrue(true);
        }

        $this->expectException(InvalidArgumentException::class);
        $reader->read($this->user(UserRole::Owner), 'tidak_ada');
    }

    public function test_results_reader_reads_every_local_source(): void
    {
        $owner = $this->user(UserRole::Owner);
        foreach (array_keys(AiResultsReader::SOURCES) as $source) {
            if ($source === 'analitik_tiktok_shop') {
                continue; // Memanggil API TikTok sungguhan, diuji di halaman TikTok Shop.
            }
            $res = app(AiResultsReader::class)->read($owner, $source);
            $this->assertSame($source, $res['sumber']);
            $this->assertTrue($res['tersedia'], $source);
        }
    }

    public function test_money_keys_are_removed_for_karyawan(): void
    {
        $strip = new ReflectionMethod(AiResultsReader::class, 'withoutMoney');
        $clean = $strip->invoke(app(AiResultsReader::class), [
            'units' => 5, 'gmv' => 900000, 'rows' => [['host' => 'Neneng', 'omzet_total' => 1, 'harga_jual' => 2, 'orders' => 3]],
        ]);

        $this->assertSame(['units' => 5, 'rows' => [['host' => 'Neneng', 'orders' => 3]]], $clean);
    }

    public function test_view_diagnosis_compares_top_and_bottom_videos_without_money(): void
    {
        foreach (range(1, 12) as $i) {
            ContentPost::query()->create([
                'platform' => 'tiktok', 'account_type' => 'official', 'title' => "Video {$i}", 'pillar' => $i % 2 ? 'Edukasi' : 'Promo',
                'posted_at' => now()->subDays($i), 'duration_seconds' => $i <= 6 ? 20 : 75,
                'views' => $i <= 6 ? 10000 + $i : 500 + $i, 'likes' => 100, 'comments' => 10, 'shares' => 5,
                'gmv' => 123456, 'source' => 'manual',
            ]);
        }

        $res = app(PlatformPlaybook::class)->diagnoseViews('video', 30);

        $this->assertTrue($res['tersedia']);
        $this->assertSame(12, $res['total_video']);
        $this->assertSame(20.0, $res['seperempat_teratas']['median_durasi_detik']);
        $this->assertSame(75.0, $res['seperempat_terbawah']['median_durasi_detik']);
        $this->assertStringNotContainsString('123456', json_encode($res));
    }

    public function test_view_diagnosis_says_when_data_is_too_thin(): void
    {
        $res = app(PlatformPlaybook::class)->diagnoseViews('live', 30);

        $this->assertFalse($res['tersedia']);
    }

    public function test_every_playbook_topic_separates_official_facts_and_lists_forbidden_tactics(): void
    {
        foreach (PlatformPlaybook::TOPICS as $topic) {
            $g = app(PlatformPlaybook::class)->guide($topic);
            $this->assertNotEmpty($g['fakta_resmi'], $topic);
            $this->assertNotEmpty($g['praktik_terbaik'], $topic);
            $this->assertNotEmpty($g['dilarang_untuk_menaikkan_views'], $topic);
        }
    }
}
