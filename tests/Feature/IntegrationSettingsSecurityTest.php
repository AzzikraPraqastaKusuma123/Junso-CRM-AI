<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\ActivityEvent;
use App\Models\CrmSetting;
use App\Models\User;
use App\Services\Social\SocialPublishService;
use App\Support\RuntimeSettings;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class IntegrationSettingsSecurityTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, mixed> */
    private function payload(array $extra = []): array
    {
        return [
            'shopee_env' => 'production',
            'tiktok_env' => 'production',
            'ai_provider' => 'local',
            'auto_sync_stock' => true,
            ...$extra,
        ];
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => UserRole::Administrator, 'is_active' => true]);
    }

    private function asHosting(string $url = 'https://crm.junso.id'): void
    {
        // Di luar lingkungan testing, Laravel tidak lagi melewati penjaga CSRF untuk tes.
        $this->withoutMiddleware(PreventRequestForgery::class);
        $this->app['env'] = 'production';
        config(['app.url' => $url]);
    }

    public function test_posting_switch_cannot_be_turned_on_outside_hosting(): void
    {
        $this->actingAs($this->admin())
            ->put('/settings', $this->payload(['social_publish_enabled' => true]))
            ->assertSessionHasErrors('social_publish_enabled');

        $this->assertNotSame('1', CrmSetting::get('social_publish_enabled'));
        $this->assertNull(CrmSetting::get(RuntimeSettings::PUBLISH_HOST));
    }

    public function test_posting_switch_turned_on_at_hosting_is_locked_to_that_server(): void
    {
        $this->asHosting();
        config(['services.social_publish.enabled' => false]);

        $this->actingAs($this->admin())
            ->put('/settings', $this->payload(['social_publish_enabled' => true]))
            ->assertSessionHasNoErrors();

        $this->assertSame('1', CrmSetting::get('social_publish_enabled'));
        $this->assertSame('crm.junso.id', CrmSetting::get(RuntimeSettings::PUBLISH_HOST));

        RuntimeSettings::apply();
        $this->assertTrue(SocialPublishService::enabledHere());

        $this->actingAs($this->admin())
            ->put('/settings', $this->payload(['social_publish_enabled' => false]))
            ->assertSessionHasNoErrors();
        $this->assertNull(CrmSetting::get(RuntimeSettings::PUBLISH_HOST));

        config(['services.social_publish.enabled' => false]);
        RuntimeSettings::apply();
        $this->assertFalse(SocialPublishService::enabledHere());
    }

    public function test_database_copied_to_another_server_does_not_publish(): void
    {
        CrmSetting::set('social_publish_enabled', '1');
        CrmSetting::set(RuntimeSettings::PUBLISH_HOST, 'crm.junso.id');

        // Laptop dengan alamat ngrok, walau diset production.
        $this->asHosting('https://contoh.ngrok-free.app');
        config(['services.social_publish.enabled' => false]);
        RuntimeSettings::apply();
        $this->assertFalse(SocialPublishService::enabledHere());

        // Alamat sama, tetapi bukan lingkungan production.
        $this->app['env'] = 'local';
        config(['app.url' => 'https://crm.junso.id', 'services.social_publish.enabled' => false]);
        RuntimeSettings::apply();
        $this->assertFalse(SocialPublishService::enabledHere());
    }

    public function test_env_switch_keeps_working_as_before(): void
    {
        config(['services.social_publish.enabled' => true]);
        RuntimeSettings::apply();

        $this->assertTrue(SocialPublishService::enabledHere());
        $this->assertTrue((bool) config('services.social_publish.enabled_from_env'));
    }

    public function test_public_form_host_rejects_the_crm_address_and_saves_clean_host(): void
    {
        $this->asHosting();
        $admin = $this->admin();

        foreach (['crm.junso.id', 'https://CRM.junso.id/', 'localhost'] as $bad) {
            $this->actingAs($admin)
                ->put('/settings', $this->payload(['public_form_host' => $bad]))
                ->assertSessionHasErrors('public_form_host');
        }
        $this->actingAs($admin)
            ->put('/settings', $this->payload(['public_form_host' => 'bukan domain']))
            ->assertSessionHasErrors('public_form_host');
        $this->assertNull(CrmSetting::get('public_form_host'));

        $this->actingAs($admin)
            ->put('/settings', $this->payload(['public_form_host' => 'https://form.junso.id/']))
            ->assertSessionHasNoErrors();
        $this->assertSame('form.junso.id', CrmSetting::get('public_form_host'));

        config(['services.public_forms.host' => '']);
        RuntimeSettings::apply();
        $this->assertSame('form.junso.id', config('services.public_forms.host'));

        // Nilai rusak yang tersimpan langsung di database tetap tidak diterapkan bila sama dengan alamat CRM.
        CrmSetting::set('public_form_host', 'crm.junso.id');
        config(['services.public_forms.host' => '']);
        RuntimeSettings::apply();
        $this->assertSame('', config('services.public_forms.host'));
    }

    public function test_only_administrator_can_change_settings_and_secrets_never_reach_browser(): void
    {
        $owner = User::factory()->create(['role' => UserRole::Owner, 'is_active' => true]);
        $this->actingAs($owner)->put('/settings', $this->payload(['meta_app_secret' => 'rahasia-owner']))->assertForbidden();
        $this->assertNull(CrmSetting::get('meta_app_secret'));

        $admin = $this->admin();
        $this->actingAs($admin)
            ->put('/settings', $this->payload(['meta_app_secret' => 'rahasia-xyz-123', 'threads_app_id' => '987654321']))
            ->assertSessionHasNoErrors();

        $stored = (string) CrmSetting::get('meta_app_secret');
        $this->assertStringStartsWith('enc:', $stored);
        $this->assertStringNotContainsString('rahasia-xyz-123', $stored);

        $page = $this->actingAs($admin)->get('/settings');
        $page->assertInertia(fn (Assert $p) => $p
            ->where('settings.meta_app_secret', '')
            ->where('secretsSet.meta_app_secret', true)
            ->has('socialPublish'));
        $this->assertStringNotContainsString('rahasia-xyz-123', $page->getContent());

        $log = (string) ActivityEvent::query()->latest('id')->value('message');
        $this->assertStringContainsString('meta_app_secret diganti', $log);
        $this->assertStringContainsString('threads_app_id', $log);
        $this->assertStringNotContainsString('rahasia-xyz-123', $log);
        $this->assertStringNotContainsString('987654321', $log);
    }
}
