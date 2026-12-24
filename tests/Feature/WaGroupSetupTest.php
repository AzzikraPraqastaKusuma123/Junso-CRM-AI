<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\CrmSetting;
use App\Models\User;
use App\Models\WaGroupMessage;
use App\Models\WaGroupSession;
use App\Services\WaGroupSetupService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class WaGroupSetupTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'rahasia_benar';

    private function configureBot(bool $enabled = true): void
    {
        CrmSetting::set('wa_group_enabled', $enabled);
        CrmSetting::set('wa_group_provider', 'fonnte');
        CrmSetting::set('wa_group_token', 'TEST_TOKEN');
        CrmSetting::set('wa_group_webhook_secret', self::SECRET);
    }

    private function group(bool $allowed = true): WaGroupSession
    {
        return WaGroupSession::query()->create([
            'provider' => 'fonnte',
            'group_jid' => '1200000@g.us',
            'group_name' => 'Komunitas JUNSO',
            'mode' => WaGroupSession::MODE_BOT,
            'is_allowed' => $allowed,
        ]);
    }

    public function test_webhook_records_last_delivery_without_message_text(): void
    {
        $this->configureBot(enabled: false);

        $this->postJson('/webhooks/wa?secret=salah', ['sender' => '1@g.us', 'message' => 'rahasia pelanggan'])->assertStatus(401);
        $last = app(WaGroupSetupService::class)->lastWebhook();
        $this->assertSame('secret_wrong', $last['result']);
        $this->assertSame(['sender', 'message'], $last['fields']);
        $this->assertStringNotContainsString('rahasia pelanggan', json_encode(Cache::get(WaGroupSetupService::LAST_WEBHOOK_KEY)));

        $this->postJson('/webhooks/wa?secret='.self::SECRET, ['sender' => '1@g.us', 'message' => 'halo'])->assertOk();
        $this->assertSame('disabled', app(WaGroupSetupService::class)->lastWebhook()['result']);
    }

    public function test_received_group_message_marks_webhook_and_group_steps(): void
    {
        Http::fake(['api.fonnte.com/*' => Http::response(['status' => true], 200)]);
        $this->configureBot();

        $this->postJson('/webhooks/wa?secret='.self::SECRET, [
            'device' => '628999000000',
            'sender' => '1200000@g.us',
            'group' => 'Komunitas JUNSO',
            'member' => '628110001111',
            'name' => 'Sari',
            'message' => 'Halo semua',
        ])->assertOk();

        $steps = collect(app(WaGroupSetupService::class)->checklist())->keyBy('key');
        $this->assertTrue($steps['token']['ok']);
        $this->assertTrue($steps['webhook']['ok']);
        $this->assertTrue($steps['enabled']['ok']);
        $this->assertTrue($steps['group']['ok']);
        $this->assertFalse($steps['approve']['ok']);
        $this->assertFalse($steps['test']['ok']);
    }

    public function test_admin_sends_test_message_to_approved_group(): void
    {
        Http::fake(['api.fonnte.com/*' => Http::response(['status' => true], 200)]);
        $this->configureBot();
        $admin = User::factory()->create(['role' => UserRole::Administrator, 'is_active' => true]);
        $group = $this->group();

        $this->actingAs($admin)->post("/admin/wa-groups/{$group->id}/test")->assertSessionHas('success');

        Http::assertSent(fn ($request) => $request->url() === 'https://api.fonnte.com/send' && $request['target'] === '1200000@g.us');
        $msg = WaGroupMessage::query()->latest('id')->first();
        $this->assertTrue($msg->meta['delivered']);
        $this->assertTrue($msg->meta['test']);
        $this->assertTrue(collect(app(WaGroupSetupService::class)->checklist())->firstWhere('key', 'test')['ok']);

        $this->actingAs($admin)->get('/admin/wa-groups')->assertInertia(fn (Assert $page) => $page
            ->has('setup.steps', 10)
            ->where('setup.last_webhook', null));
    }

    public function test_test_message_rules(): void
    {
        Http::fake();
        $this->configureBot();
        $owner = User::factory()->create(['role' => UserRole::Owner, 'is_active' => true]);
        $admin = User::factory()->create(['role' => UserRole::Administrator, 'is_active' => true]);
        $pending = $this->group(allowed: false);

        $this->actingAs($owner)->post("/admin/wa-groups/{$pending->id}/test")->assertForbidden();
        $this->actingAs($admin)->post("/admin/wa-groups/{$pending->id}/test")->assertSessionHas('error');
        Http::assertNothingSent();
    }
}
