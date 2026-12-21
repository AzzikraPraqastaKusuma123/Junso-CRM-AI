<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\ActivityEvent;
use App\Models\User;
use App\Services\CrmSettingsService;
use App\Services\OmnichannelSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Panel admin junso.id di CRM: semua aksi lewat Bridge bertanda tangan. */
class WebsiteAdminTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $admin;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        app(CrmSettingsService::class)->update([
            'junso_web_base_url' => 'https://toko.test',
            'junso_bridge_secret' => 'rahasia-uji',
        ]);
        $this->owner = User::query()->create(['name' => 'Owner Junso', 'email' => 'owner@example.test', 'role' => UserRole::Owner, 'password' => 'Rahasia1234']);
        $this->admin = User::query()->create(['name' => 'Admin Junso', 'email' => 'admin@example.test', 'role' => UserRole::Administrator, 'password' => 'Rahasia1234']);
        $this->staff = User::query()->create(['name' => 'Budi Staf', 'email' => 'staf@example.test', 'role' => UserRole::Karyawan, 'password' => 'Rahasia1234']);
    }

    private function fakeBridge(array $extra = []): void
    {
        Http::fake($extra + [
            'toko.test/api/bridge/admin/summary' => Http::response(['awaiting_payment' => 1, 'awaiting_verification' => 2, 'processing' => 3, 'shipped' => 0, 'memberships_pending' => 1, 'memberships_active' => 5]),
            'toko.test/api/bridge/admin/orders?*' => Http::response(['data' => [['id' => 7, 'order_number' => 'JNS-7', 'customer' => 'Rafi', 'status' => 'menunggu_verifikasi', 'status_label' => 'Menunggu Verifikasi', 'payment_gateway' => null, 'proof_status' => 'pending', 'total' => 150000, 'airwaybill_number' => null, 'created_at' => now()->toIso8601String()]], 'meta' => ['current_page' => 1, 'last_page' => 1, 'total' => 1], 'statuses' => []]),
            'toko.test/api/bridge/admin/orders/7/accept' => Http::response(['message' => 'Pembayaran diterima. Pesanan masuk tahap diproses.', 'status' => 'diproses', 'status_label' => 'Diproses']),
            'toko.test/api/bridge/admin/orders/7/proof/3' => Http::response('PNGDATA', 200, ['Content-Type' => 'image/png']),
            'toko.test/api/bridge/admin/orders/7/label' => Http::response('<html><body>AWB123</body></html>', 200, ['Content-Type' => 'text/html; charset=UTF-8']),
            'toko.test/api/bridge/admin/testimonials' => Http::response(['message' => 'Testimoni berhasil dibuat.', 'testimonial' => ['id' => 1]], 201),
        ]);
    }

    public function test_only_owner_and_admin_can_open_the_website_admin(): void
    {
        $this->fakeBridge();

        $this->actingAs($this->staff)->get('/website-admin')->assertForbidden();
        $this->actingAs($this->staff)->post('/website-admin/orders/7/accept')->assertForbidden();

        foreach ([$this->owner, $this->admin] as $user) {
            $this->actingAs($user)->get('/website-admin')
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->component('website-admin/index')
                    ->where('tab', 'pesanan')
                    ->where('filters.status', 'menunggu_verifikasi')
                    ->where('summary.awaiting_verification', 2)
                    ->where('data.data.0.order_number', 'JNS-7')
                    ->where('bridgeError', null));
        }
    }

    public function test_missing_bridge_on_hosting_shows_clear_message(): void
    {
        Http::fake(['toko.test/*' => Http::response(['message' => 'The route api/bridge/admin/summary could not be found.'], 404)]);

        $this->actingAs($this->owner)->get('/website-admin')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('bridgeError', 'Fitur admin belum terpasang di junso.id. Unggah dulu file bridge terbaru ke hosting.'));
    }

    public function test_accept_payment_sends_signed_request_and_logs_who_did_it(): void
    {
        $this->fakeBridge();

        $this->actingAs($this->owner)
            ->from('/website-admin')
            ->post('/website-admin/orders/7/accept', ['order_number' => 'JNS-7'])
            ->assertRedirect('/website-admin')
            ->assertSessionHas('success', 'Pembayaran diterima. Pesanan masuk tahap diproses.');

        Http::assertSent(function (ClientRequest $request): bool {
            if ($request->url() !== 'https://toko.test/api/bridge/admin/orders/7/accept') {
                return false;
            }
            $ts = $request->header('X-Bridge-Timestamp')[0] ?? '';
            $expected = hash_hmac('sha256', $ts.'.POST./api/bridge/admin/orders/7/accept.'.$request->body(), 'rahasia-uji');

            return hash_equals($expected, $request->header('X-Bridge-Signature')[0] ?? '');
        });

        $event = ActivityEvent::query()->where('action', 'website-admin.orders.accept')->sole();
        $this->assertSame($this->owner->id, $event->actor_id);
        $this->assertSame('Website junso.id', $event->module);
        $this->assertStringContainsString('#JNS-7', $event->message);
    }

    public function test_bridge_rejection_shows_error_and_is_not_logged(): void
    {
        Http::fake(['toko.test/api/bridge/admin/orders/7/complete' => Http::response(['message' => 'Pesanan tidak bisa diubah dari Diproses ke Selesai.', 'errors' => ['status' => ['Pesanan tidak bisa diubah dari Diproses ke Selesai.']]], 422)]);

        $this->actingAs($this->admin)
            ->from('/website-admin')
            ->post('/website-admin/orders/7/complete', ['order_number' => 'JNS-7'])
            ->assertRedirect('/website-admin')
            ->assertSessionHas('error', 'Pesanan tidak bisa diubah dari Diproses ke Selesai.');

        $this->assertSame(0, ActivityEvent::query()->where('action', 'website-admin.orders.complete')->count());
    }

    public function test_reject_payment_requires_a_reason(): void
    {
        Http::fake();

        $this->actingAs($this->owner)
            ->from('/website-admin')
            ->post('/website-admin/orders/7/reject', ['reason' => ''])
            ->assertSessionHasErrors('reason');

        Http::assertNothingSent();
    }

    public function test_testimonial_photo_is_sent_inside_the_signed_body(): void
    {
        $this->fakeBridge();

        $this->actingAs($this->owner)
            ->from('/website-admin?tab=testimoni')
            ->post('/website-admin/testimonials', [
                'author' => 'Budi',
                'quote' => 'Kulit lebih segar',
                'is_active' => '1',
                'before' => UploadedFile::fake()->image('sebelum.jpg', 40, 30),
            ])
            ->assertSessionHas('success', 'Testimoni berhasil dibuat.');

        Http::assertSent(function (ClientRequest $request): bool {
            $body = json_decode($request->body(), true);

            return $request->url() === 'https://toko.test/api/bridge/admin/testimonials'
                && ($body['author'] ?? null) === 'Budi'
                && ($body['is_active'] ?? null) === true
                && ($body['_uploads'][0]['field'] ?? null) === 'before'
                && base64_decode((string) ($body['_uploads'][0]['data'] ?? ''), true) !== false;
        });
    }

    public function test_products_tab_lists_web_products(): void
    {
        $this->fakeBridge([
            'toko.test/api/bridge/admin/products*' => Http::response(['data' => [['id' => 4, 'name' => 'Serum Junso', 'slug' => 'serum-junso', 'category' => 'Serum', 'price' => 150000, 'sku' => 'SRM-30', 'stock' => 7, 'variants_count' => 1, 'is_active' => true, 'image_url' => null, 'url' => 'https://toko.test/products/serum-junso']], 'meta' => ['current_page' => 1, 'last_page' => 1, 'total' => 1], 'categories' => [['id' => 1, 'name' => 'Serum']]]),
        ]);

        $this->actingAs($this->admin)
            ->get('/website-admin?tab=produk&q=SRM')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('tab', 'produk')
                ->where('data.data.0.sku', 'SRM-30')
                ->where('data.categories.0.name', 'Serum'));

        Http::assertSent(fn (ClientRequest $request): bool => str_starts_with($request->url(), 'https://toko.test/api/bridge/admin/products?') && str_contains($request->url(), 'q=SRM'));
    }

    public function test_product_save_sends_content_variants_and_photos_and_logs_it(): void
    {
        $this->fakeBridge([
            'toko.test/api/bridge/admin/products/4' => Http::response(['message' => 'Produk berhasil diperbarui.', 'product' => ['id' => 4]]),
        ]);

        $this->actingAs($this->owner)
            ->from('/website-admin?tab=produk')
            ->post('/website-admin/products/4', [
                'name' => 'Serum Junso Baru',
                'category_id' => '1',
                'description' => 'Deskripsi baru',
                'how_to_use' => 'Oles tipis',
                'is_active' => '1',
                'default_variant_index' => '1',
                'variants' => [
                    ['id' => '11', 'name' => '30 ml', 'sku' => 'SRM-30', 'price' => '150000', 'stock' => '7', 'weight_grams' => '100', 'is_active' => '1'],
                    ['id' => '', 'name' => '50 ml', 'sku' => 'SRM-50', 'price' => '220000', 'stock' => '3', 'weight_grams' => '150', 'is_active' => '1'],
                ],
                'remove_image_ids' => ['5'],
                'images' => [UploadedFile::fake()->image('a.jpg', 40, 30), UploadedFile::fake()->image('b.jpg', 40, 30)],
            ])
            ->assertSessionHas('success', 'Produk berhasil diperbarui.');

        Http::assertSent(function (ClientRequest $request): bool {
            $body = json_decode($request->body(), true);

            return $request->url() === 'https://toko.test/api/bridge/admin/products/4'
                && ($body['name'] ?? null) === 'Serum Junso Baru'
                && ($body['variants'][0]['id'] ?? null) === 11
                && ! array_key_exists('id', $body['variants'][1] ?? ['id' => 1])
                && ($body['variants'][1]['stock'] ?? null) === 3
                && ($body['default_variant_index'] ?? null) === 1
                && ($body['remove_image_ids'] ?? null) === [5]
                && array_column($body['_uploads'] ?? [], 'field') === ['images.0', 'images.1'];
        });

        $this->assertDatabaseHas('activity_events', [
            'actor_id' => $this->owner->id,
            'module' => 'Website junso.id',
            'message' => 'Mengubah produk website Serum Junso Baru',
        ]);
    }

    public function test_new_variant_needs_price_and_stock_and_nothing_is_sent(): void
    {
        Http::fake();

        $this->actingAs($this->owner)
            ->from('/website-admin?tab=produk')
            ->post('/website-admin/products', [
                'name' => 'Toner',
                'default_variant_index' => '0',
                'variants' => [['name' => '100 ml', 'sku' => 'TNR-100', 'weight_grams' => '200']],
            ])
            ->assertSessionHasErrors('variants.0.price');

        Http::assertNothingSent();
    }

    public function test_staff_cannot_change_web_products(): void
    {
        Http::fake();

        $this->actingAs($this->staff)->post('/website-admin/products/4/delete', ['name' => 'Serum'])->assertForbidden();

        Http::assertNothingSent();
    }

    public function test_payment_proof_and_label_are_proxied_safely(): void
    {
        $this->fakeBridge();

        $this->actingAs($this->owner)->get('/website-admin/orders/7/proof/3')
            ->assertOk()
            ->assertHeader('Content-Type', 'image/png')
            ->assertHeader('Cache-Control', 'no-store, private');

        $label = $this->actingAs($this->owner)->get('/website-admin/orders/7/label')->assertOk();
        $this->assertStringContainsString('AWB123', (string) $label->getContent());
        $this->assertStringStartsWith('sandbox', (string) $label->headers->get('Content-Security-Policy'));

        $this->actingAs($this->staff)->get('/website-admin/orders/7/proof/3')->assertForbidden();
    }

    public function test_transfer_proof_and_skin_club_signup_ring_the_bell_for_owner_and_admin(): void
    {
        Http::fake();
        $sync = app(OmnichannelSyncService::class);

        $sync->handleWebBridgeWebhook('order.updated', ['data' => ['order_id' => 7, 'order_number' => 'JNS-7', 'status' => 'menunggu_verifikasi']]);
        $sync->handleWebBridgeWebhook('membership.updated', ['data' => ['user_id' => 3, 'status' => 'pending']]);
        $sync->handleWebBridgeWebhook('order.updated', ['data' => ['order_id' => 8, 'order_number' => 'JNS-8', 'status' => 'diproses']]);

        $events = ActivityEvent::query()->where('action', 'website-admin.incoming')->get();
        $this->assertCount(4, $events);
        $this->assertEqualsCanonicalizing(['owner', 'administrator', 'owner', 'administrator'], $events->pluck('target_role')->all());
        $this->assertTrue($events->contains(fn (ActivityEvent $e): bool => str_contains($e->message, '#JNS-7')));
        $this->assertFalse($events->contains(fn (ActivityEvent $e): bool => str_contains($e->message, '#JNS-8')));

        $this->assertSame(0, ActivityEvent::query()->visibleTo($this->staff)->where('action', 'website-admin.incoming')->count());
        $this->assertSame(2, ActivityEvent::query()->visibleTo($this->owner)->where('action', 'website-admin.incoming')->count());
    }
}
