<?php

namespace Tests\Feature;

use App\Enums\TaskStatus;
use App\Enums\UserRole;
use App\Http\Controllers\NotAppController;
use App\Models\DailyTask;
use App\Models\PushSubscription;
use App\Models\User;
use App\Services\CaptchaService;
use App\Services\Push\NotPushNotifier;
use App\Services\Push\WebPushService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Aplikasi HP NOT Junso: chat yang sama dengan halaman NOT website, plus notifikasi HP.
 */
class NotAppTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $budi;

    private User $sari;

    /** @var array<int, array{key: \OpenSSLAsymmetricKey, public: string, auth: string}> perangkat palsu per orang */
    private array $devices = [];

    /** @var list<array{endpoint: string, payload: array<string, mixed>, headers: array<string, mixed>}> */
    private array $pushed = [];

    private int $pushStatus = 201;

    private bool $pushOffline = false;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');

        $this->owner = User::query()->create(['name' => 'Owner', 'email' => 'o@example.test', 'role' => UserRole::Owner, 'password' => 'Rahasia1234']);
        $this->budi = User::query()->create(['name' => 'Budi', 'email' => 'b@example.test', 'role' => UserRole::Karyawan, 'password' => 'Rahasia1234']);
        $this->sari = User::query()->create(['name' => 'Sari', 'email' => 's@example.test', 'role' => UserRole::Karyawan, 'password' => 'Rahasia1234']);

        Http::fake(function (HttpRequest $request) {
            $userId = (int) basename(parse_url($request->url(), PHP_URL_PATH));
            $this->pushed[] = [
                'endpoint' => $request->url(),
                'user_id' => $userId,
                'payload' => $this->decrypt($userId, $request->body()),
                'headers' => $request->headers(),
            ];

            return $this->pushOffline ? Http::failedConnection() : Http::response('', $this->pushStatus);
        });
    }

    private function sslConfig(): array
    {
        $conf = dirname(PHP_BINARY).'/extras/ssl/openssl.cnf';

        return is_file($conf) ? ['config' => $conf] : [];
    }

    /** Daftarkan HP palsu untuk orang ini, seperti yang dilakukan browser. */
    private function subscribe(User $user, bool $silent = true, ?string $endpoint = null): void
    {
        $key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC, ...$this->sslConfig()]);
        $d = openssl_pkey_get_details($key)['ec'];
        $public = "\x04".str_pad($d['x'], 32, "\x00", STR_PAD_LEFT).str_pad($d['y'], 32, "\x00", STR_PAD_LEFT);
        $auth = random_bytes(16);
        $this->devices[$user->id] = ['key' => $key, 'public' => $public, 'auth' => $auth];

        $this->actingAs($user)->postJson('/not-app/push', [
            'endpoint' => $endpoint ?? 'https://fcm.googleapis.com/fcm/send/'.$user->id,
            'keys' => ['p256dh' => WebPushService::b64uEncode($public), 'auth' => WebPushService::b64uEncode($auth)],
            'silent' => $silent,
        ])->assertOk();
    }

    /** Buka isi notifikasi seperti HP penerima (RFC 8291). */
    private function decrypt(int $userId, string $body): array
    {
        $device = $this->devices[$userId];
        $salt = substr($body, 0, 16);
        $idLen = ord($body[20]);
        $asPublic = substr($body, 21, $idLen);
        $cipher = substr($body, 21 + $idLen);
        $tag = substr($cipher, -16);
        $cipher = substr($cipher, 0, -16);

        $shared = openssl_pkey_derive(openssl_pkey_get_public(WebPushService::publicKeyPem($asPublic)), $device['key'], 32);
        $ikm = hash_hkdf('sha256', $shared, 32, "WebPush: info\x00".$device['public'].$asPublic, $device['auth']);
        $cek = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\x00", $salt);
        $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\x00", $salt);
        $plain = openssl_decrypt($cipher, 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag);
        $this->assertIsString($plain, 'Isi notifikasi harus bisa dibuka oleh HP penerima.');
        $this->assertStringEndsWith("\x02", $plain);

        return json_decode(substr($plain, 0, -1), true);
    }

    private function teamTask(array $attrs = []): DailyTask
    {
        return DailyTask::query()->create([
            'created_by' => $this->owner->id, 'title' => 'Info tim', 'category' => 'operasional',
            'priority' => 'normal', 'status' => TaskStatus::Pending, 'task_date' => now()->toDateString(),
            ...$attrs,
        ]);
    }

    /** @return list<int> */
    private function pushedTo(): array
    {
        return array_values(array_unique(array_map(fn ($p) => $p['user_id'], $this->pushed)));
    }

    public function test_app_opens_the_real_not_page_for_owner_and_karyawan_only(): void
    {
        $this->actingAs($this->budi)->get('/not-app')->assertRedirect('/tasks?app=not');
        $this->actingAs($this->budi)->get('/not-app?room=5')->assertRedirect('/tasks?app=not&task=5');

        // Halaman NOT asli dengan manifest NOT Junso, jadi semua fitur dan hak akses sama dengan website.
        $this->actingAs($this->budi)->get('/tasks?app=not')
            ->assertOk()
            ->assertSee('/not-app.webmanifest', false)
            ->assertSee('content="NOT Junso"', false)
            ->assertInertia(fn (Assert $page) => $page->component('tasks/index'));

        // Halaman NOT biasa di website tetap memakai manifest CRM Junso.
        $this->actingAs($this->owner)->get('/tasks')->assertOk()->assertSee('/manifest.webmanifest', false);

        $this->actingAs($this->budi)->getJson('/not-app/push')
            ->assertOk()
            ->assertJsonPath('supported', true)
            ->assertJson(fn ($json) => $json->where('supported', true)->whereType('public_key', 'string'));

        $admin = User::query()->create(['name' => 'Admin', 'email' => 'a@example.test', 'role' => UserRole::Administrator, 'password' => 'Rahasia1234']);
        $this->actingAs($admin)->get('/not-app')->assertForbidden();
        // Administrator boleh mengaktifkan Web Push untuk notifikasi semua modul (Akses, Alert, Absensi, Update Tim).
        $this->actingAs($admin)->getJson('/not-app/push')
            ->assertOk()
            ->assertJsonPath('supported', true);
    }

    public function test_subscribe_validates_push_service_and_sends_confirmation(): void
    {
        $this->actingAs($this->budi)->postJson('/not-app/push', [
            'endpoint' => 'https://evil.example.com/collect',
            'keys' => ['p256dh' => WebPushService::b64uEncode("\x04".str_repeat('a', 64)), 'auth' => WebPushService::b64uEncode(str_repeat('b', 16))],
        ])->assertUnprocessable();
        $this->actingAs($this->budi)->postJson('/not-app/push', [
            'endpoint' => 'https://fcm.googleapis.com/fcm/send/x',
            'keys' => ['p256dh' => 'pendek', 'auth' => 'pendek'],
        ])->assertUnprocessable();
        $this->assertSame(0, PushSubscription::query()->count());

        $this->subscribe($this->budi, silent: false);
        $this->assertSame(1, PushSubscription::query()->where('user_id', $this->budi->id)->count());
        $this->assertCount(1, $this->pushed);
        $this->assertSame('Notifikasi CRM Junso aktif', $this->pushed[0]['payload']['title']);

        // VAPID ditandatangani kunci server dan bisa diverifikasi dengan kunci publiknya.
        $auth = $this->pushed[0]['headers']['Authorization'][0];
        $this->assertMatchesRegularExpression('/^vapid t=[\w-]+\.[\w-]+\.[\w-]+, k=[\w-]+$/', $auth);
        preg_match('/t=([\w.-]+), k=([\w-]+)/', $auth, $m);
        [$h, $c, $s] = explode('.', $m[1]);
        $claims = json_decode(WebPushService::b64uDecode($c), true);
        $this->assertSame('https://fcm.googleapis.com', $claims['aud']);
        $raw = WebPushService::b64uDecode($s);
        $der = $this->rawToDer($raw);
        $this->assertSame(1, openssl_verify("{$h}.{$c}", $der, WebPushService::publicKeyPem(WebPushService::b64uDecode($m[2])), OPENSSL_ALGO_SHA256));

        // Daftar ulang diam-diam tidak mengirim notifikasi uji dan tidak membuat baris ganda.
        $this->subscribe($this->budi);
        $this->assertSame(1, PushSubscription::query()->count());
    }

    private function rawToDer(string $raw): string
    {
        $int = function (string $v): string {
            $v = ltrim($v, "\x00");
            if (ord($v[0]) > 0x7F) {
                $v = "\x00".$v;
            }

            return "\x02".chr(strlen($v)).$v;
        };
        $seq = $int(substr($raw, 0, 32)).$int(substr($raw, 32));

        return "\x30".chr(strlen($seq)).$seq;
    }

    public function test_chat_message_from_website_notifies_others_but_not_sender(): void
    {
        $this->subscribe($this->owner);
        $this->subscribe($this->budi);
        $this->subscribe($this->sari);
        $this->pushed = [];

        $global = DailyTask::ensureGlobalRoom();
        $this->actingAs($this->budi)->postJson("/tasks/{$global->id}/messages", ['message' => 'Stok kardus habis'])->assertOk();

        $this->assertEqualsCanonicalizing([$this->owner->id, $this->sari->id], $this->pushedTo());
        $payload = $this->pushed[0]['payload'];
        $this->assertSame('Grup Junso', $payload['title']);
        $this->assertSame('Budi: Stok kardus habis', $payload['body']);
        $this->assertSame('/tasks?app=not&task='.$global->id, $payload['url']);
        $this->assertSame('not-'.$global->id, $this->pushed[0]['headers']['Topic'][0]);
    }

    public function test_private_not_notifies_only_its_recipients(): void
    {
        $this->subscribe($this->owner);
        $this->subscribe($this->budi);
        $this->subscribe($this->sari);
        $this->pushed = [];

        // Tanpa judul: website membuat chat personal, notifikasinya memakai nama pengirim.
        $this->actingAs($this->owner)->post('/tasks', [
            'description' => 'Sudah makan siang?',
            'recipient_ids' => [$this->sari->id],
        ])->assertSessionHasNoErrors();
        $this->assertSame([$this->sari->id], $this->pushedTo());
        $this->assertSame('Owner', $this->pushed[0]['payload']['title']);
        $this->assertSame('Sudah makan siang?', $this->pushed[0]['payload']['body']);

        // Dengan atau tanpa judul/jam: tetap memakai 1 ruang personal 1-ke-1 yang sama, notifikasi memakai nama pengirim.
        $this->pushed = [];
        $this->actingAs($this->owner)->post('/tasks', [
            'title' => 'Cek retur pelanggan Medan',
            'description' => 'Hari ini ya',
            'recipient_ids' => [$this->sari->id],
        ])->assertSessionHasNoErrors();

        $this->assertSame([$this->sari->id], $this->pushedTo());
        $this->assertSame(1, DailyTask::query()->where('is_private', true)->where('room_kind', DailyTask::KIND_DIRECT)->count());
        $this->assertSame('Owner', $this->pushed[0]['payload']['title']);

        $task = DailyTask::query()->where('is_private', true)->where('room_kind', DailyTask::KIND_DIRECT)->latest('id')->firstOrFail();
        $this->pushed = [];
        $this->actingAs($this->sari)->postJson("/tasks/{$task->id}/messages", ['message' => 'Siap, saya cek'])->assertOk();
        $this->assertSame([$this->owner->id], $this->pushedTo());
    }

    public function test_assigned_team_not_skips_uninvolved_karyawan_like_the_website(): void
    {
        $this->subscribe($this->owner);
        $this->subscribe($this->budi);
        $this->subscribe($this->sari);
        $task = $this->teamTask(['assigned_to' => $this->budi->id]);
        app(NotPushNotifier::class)->flush();
        $this->pushed = [];

        $this->actingAs($this->budi)->postJson("/tasks/{$task->id}/messages", ['message' => 'Sudah selesai'])->assertOk();

        $this->assertSame([$this->owner->id], $this->pushedTo());
    }

    public function test_gone_device_is_removed_and_logout_stops_notifications_on_that_phone(): void
    {
        $this->subscribe($this->sari);
        $this->pushStatus = 410;
        $global = DailyTask::ensureGlobalRoom();
        $this->actingAs($this->budi)->postJson("/tasks/{$global->id}/messages", ['message' => 'Halo'])->assertOk();
        $this->assertSame(0, PushSubscription::query()->count());

        $this->pushStatus = 201;
        $this->subscribe($this->budi);
        $hash = PushSubscription::query()->value('endpoint_hash');
        $this->actingAs($this->budi)->withCookie(NotAppController::DEVICE_COOKIE, $hash)->post('/logout');
        $this->assertSame(0, PushSubscription::query()->count());
    }

    public function test_unsubscribe_only_removes_own_device(): void
    {
        $this->subscribe($this->budi);
        $this->actingAs($this->sari)->deleteJson('/not-app/push', ['endpoint' => 'https://fcm.googleapis.com/fcm/send/'.$this->budi->id])->assertOk();
        $this->assertSame(1, PushSubscription::query()->count());

        $this->actingAs($this->budi)->deleteJson('/not-app/push', ['endpoint' => 'https://fcm.googleapis.com/fcm/send/'.$this->budi->id])->assertOk();
        $this->assertSame(0, PushSubscription::query()->count());
    }

    public function test_encryption_matches_the_official_rfc8291_example(): void
    {
        // Contoh resmi RFC 8291 bagian 5. Hasil yang sama persis berarti Chrome, Safari, dan Firefox bisa membuka isi notifikasi.
        $d = WebPushService::b64uDecode('yfWPiYE-n46HLnH0KqZOF1fJJU3MYrct3AELtAQ-oRw');
        $asPublic = WebPushService::b64uDecode('BP4z9KsN6nGRTbVYI_c7VJSPQTBtkgcy27mlmlMoZIIgDll6e3vCYLocInmYWAmS6TlzAC8wEqKK6PBru3jl7A8');
        $der = hex2bin('30770201010420').$d.hex2bin('a00a06082a8648ce3d030107a144034200').$asPublic;
        $key = openssl_pkey_get_private("-----BEGIN EC PRIVATE KEY-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END EC PRIVATE KEY-----\n");

        $body = app(WebPushService::class)->encryptWith(
            'When I grow up, I want to be a watermelon',
            WebPushService::b64uDecode('BCVxsr7N_eNgVRqvHtD0zTZsEc6-VV-JvLexhqUzORcxaOzi6-AYWXvTBHm4bjyPjs7Vd8pZGH6SRpkNtoIAiw4'),
            WebPushService::b64uDecode('BTBZMqHH6r4Tts7J_aSIgg'),
            WebPushService::b64uDecode('DGv6ra1nlYgDCS1FRnbzlw'),
            $key,
        );

        $this->assertSame(
            'DGv6ra1nlYgDCS1FRnbzlwAAEABBBP4z9KsN6nGRTbVYI_c7VJSPQTBtkgcy27mlmlMoZIIgDll6e3vCYLocInmYWAmS6TlzAC8wEqKK6PBru3jl7A_yl95bQpu6cVPTpK4Mqgkf1CXztLVBSt2Ks3oZwbuwXPXLWyouBWLVWGNWQexSgSxsj_Qulcy4a-fN',
            WebPushService::b64uEncode($body),
        );
    }

    public function test_login_from_the_app_returns_to_the_not_page(): void
    {
        $this->get('/tasks?app=not')->assertRedirect(route('login'));

        $captcha = app(CaptchaService::class);
        $code = $captcha->issue($this->app['session.store'], 5, 'gambar-notapp-0000001');
        $this->post('/login', [
            'email' => $this->budi->email, 'password' => 'Rahasia1234',
            'captcha' => $code, 'captcha_id' => 'gambar-notapp-0000001',
        ])->assertRedirect('/tasks?app=not');
        $this->post('/logout');

        // Login biasa dari halaman CRM lain tetap ke beranda seperti sebelumnya.
        $this->get('/orders')->assertRedirect(route('login'));
        $code = $captcha->issue($this->app['session.store'], 5, 'gambar-notapp-0000002');
        $this->post('/login', [
            'email' => $this->owner->email, 'password' => 'Rahasia1234',
            'captcha' => $code, 'captcha_id' => 'gambar-notapp-0000002',
        ])->assertRedirect('/owner');
    }

    public function test_each_account_keeps_at_most_ten_devices(): void
    {
        for ($i = 1; $i <= 12; $i++) {
            $this->subscribe($this->budi, endpoint: 'https://fcm.googleapis.com/fcm/send/budi-hp-'.$i);
            $this->travel(1)->seconds();
        }

        $kept = PushSubscription::query()->where('user_id', $this->budi->id)->pluck('endpoint')->all();
        $this->assertCount(NotAppController::MAX_DEVICES_PER_USER, $kept);
        $this->assertNotContains('https://fcm.googleapis.com/fcm/send/budi-hp-1', $kept);
        $this->assertContains('https://fcm.googleapis.com/fcm/send/budi-hp-12', $kept);
    }

    public function test_server_network_trouble_or_busy_push_service_never_removes_devices(): void
    {
        $this->subscribe($this->sari);
        $global = DailyTask::ensureGlobalRoom();

        // Internet server putus: 15 pesan tetap terkirim di chat, perangkat Sari tetap terdaftar.
        $this->pushOffline = true;
        for ($i = 0; $i < 15; $i++) {
            $this->actingAs($this->budi)->postJson("/tasks/{$global->id}/messages", ['message' => "Pesan {$i}"])->assertOk();
        }
        $this->assertSame(0, PushSubscription::query()->value('failures'));

        // Layanan push sibuk (503) juga tidak menghapus.
        $this->pushOffline = false;
        $this->pushStatus = 503;
        for ($i = 0; $i < 12; $i++) {
            $this->actingAs($this->budi)->postJson("/tasks/{$global->id}/messages", ['message' => "Sibuk {$i}"])->assertOk();
        }
        $this->assertSame(1, PushSubscription::query()->count());

        // Ditolak terus (403) tapi baru saja aktif: belum dihapus. Setelah 3 hari tanpa berhasil: dihapus.
        $this->pushStatus = 403;
        for ($i = 0; $i < 12; $i++) {
            $this->actingAs($this->budi)->postJson("/tasks/{$global->id}/messages", ['message' => "Tolak {$i}"])->assertOk();
        }
        $this->assertSame(1, PushSubscription::query()->count());
        $this->travel(4)->days();
        $this->actingAs($this->budi)->postJson("/tasks/{$global->id}/messages", ['message' => 'Terakhir'])->assertOk();
        $this->assertSame(0, PushSubscription::query()->count());
    }

    public function test_chat_keeps_working_even_if_the_notification_table_is_missing(): void
    {
        Schema::drop('push_subscriptions');
        $global = DailyTask::ensureGlobalRoom();

        $this->actingAs($this->budi)->postJson("/tasks/{$global->id}/messages", ['message' => 'Tetap terkirim'])->assertOk();
        $this->assertDatabaseHas('daily_task_messages', ['message' => 'Tetap terkirim']);
    }

    public function test_many_devices_are_notified_in_one_go(): void
    {
        foreach ([$this->owner, $this->sari] as $user) {
            $this->subscribe($user);
        }
        for ($i = 1; $i <= 11; $i++) {
            $extra = User::query()->create(['name' => "Staf {$i}", 'email' => "staf{$i}@example.test", 'role' => UserRole::Karyawan, 'password' => 'Rahasia1234']);
            $this->subscribe($extra);
        }
        $this->pushed = [];

        $global = DailyTask::ensureGlobalRoom();
        $this->actingAs($this->budi)->postJson("/tasks/{$global->id}/messages", ['message' => 'Rapat jam 3'])->assertOk();

        $this->assertCount(13, $this->pushed);
        $this->assertSame(13, PushSubscription::query()->whereNotNull('last_sent_at')->count());
    }

    public function test_resending_after_a_lost_connection_never_duplicates_the_message(): void
    {
        $room = $this->teamTask();
        $send = fn (User $user, string $key, array $extra = []) => $this->actingAs($user)
            ->post("/tasks/{$room->id}/messages", ['message' => 'Stok aman', 'client_key' => $key, ...$extra], ['Accept' => 'application/json'])
            ->assertOk()->json('messages.*.id');

        $first = $send($this->owner, 'kiriman-001-0', ['attachment' => UploadedFile::fake()->image('rak.jpg')]);
        $this->assertCount(1, $first);
        $this->assertSame($first, $send($this->owner, 'kiriman-001-0', ['attachment' => UploadedFile::fake()->image('rak.jpg')]));
        $this->assertSame(1, $room->messages()->count());

        // Pesan baru dengan isi sama, dan orang lain, tetap tersimpan sendiri.
        $this->assertNotSame($first, $send($this->owner, 'kiriman-002-0'));
        $this->assertNotSame($first, $send($this->budi, 'kiriman-001-0'));
        $this->assertSame(3, $room->messages()->count());
    }

    public function test_schedule_for_one_person_is_not_turned_into_a_personal_chat(): void
    {
        $today = now('Asia/Jakarta')->toDateString();
        $this->actingAs($this->owner)->post('/tasks/schedule', [
            'title' => 'Foto katalog', 'description' => 'Bawa lampu', 'start_date' => $today,
            'start_time' => '09:00', 'due_time' => '10:00', 'recipient_ids' => [$this->budi->id],
        ])->assertSessionHasNoErrors();
        $schedule = DailyTask::query()->where('title', 'Foto katalog')->firstOrFail();

        $this->actingAs($this->owner)->post('/tasks', ['description' => 'Halo Budi', 'recipient_ids' => [$this->budi->id]])->assertSessionHasNoErrors();
        $this->actingAs($this->budi)->post('/tasks', ['description' => 'Halo bu', 'recipient_ids' => [$this->owner->id]])->assertSessionHasNoErrors();

        $schedule->refresh();
        $this->assertSame(['Foto katalog', 'Bawa lampu', DailyTask::KIND_TASK], [$schedule->title, $schedule->description, $schedule->room_kind]);
        $direct = DailyTask::query()->where('room_kind', DailyTask::KIND_DIRECT)->get();
        $this->assertCount(1, $direct);
        $this->assertSame(2, $direct->first()->messages()->count());
    }

    public function test_live_and_content_tabs_notice_schedule_changes_from_others(): void
    {
        $pulse = fn (string $mode = '') => $this->actingAs($this->budi)->getJson('/update-tim/live-pulse'.($mode !== '' ? "?mode={$mode}" : ''))->assertOk()->json('fingerprint');
        [$chat, $live, $content] = [$pulse(), $pulse('live'), $pulse('content')];

        $this->actingAs($this->owner)->post('/tasks/host-live/crews', ['name' => 'Kru A', 'role' => 'host'])->assertSessionHasNoErrors();
        $this->assertNotSame($live, $pulse('live'));
        $this->assertSame($content, $pulse('content'));

        $this->actingAs($this->owner)->post('/tasks/content-planner/items', ['title' => 'Konten A'])->assertSessionHasNoErrors();
        $this->assertNotSame($content, $pulse('content'));
        $this->assertSame($chat, $pulse());
    }

    public function test_logout_on_one_phone_keeps_other_devices_signed_in_and_returns_to_the_app(): void
    {
        $this->budi->forceFill(['remember_token' => 'token-perangkat-lain'])->save();
        $this->actingAs($this->budi)->post('/logout', ['not_app' => true])->assertRedirect(route('login'));
        $this->assertGuest();
        $this->assertSame('token-perangkat-lain', $this->budi->fresh()->remember_token);

        $code = app(CaptchaService::class)->issue($this->app['session.store'], 5, 'gambar-notapp-0000003');
        $this->post('/login', [
            'email' => $this->budi->email, 'password' => 'Rahasia1234', 'remember' => true,
            'captcha' => $code, 'captcha_id' => 'gambar-notapp-0000003',
        ])->assertRedirect(url('/not-app'))->assertCookie(Auth::guard('web')->getRecallerName());
    }

    public function test_changing_password_signs_out_other_devices_but_remembers_this_one(): void
    {
        $recaller = Auth::guard('web')->getRecallerName();
        $this->budi->forceFill(['remember_token' => 'token-lama'])->save();
        $payload = ['current_password' => 'Rahasia1234', 'password' => 'SandiBaru#4821', 'password_confirmation' => 'SandiBaru#4821'];

        $response = $this->actingAs($this->budi)->withCookie($recaller, 'apa-saja')->put('/account/password', $payload)
            ->assertSessionHasNoErrors()->assertCookie($recaller);

        $fresh = $this->budi->fresh();
        $this->assertNotSame('token-lama', $fresh->remember_token);
        $this->assertStringContainsString($fresh->remember_token, $response->getCookie($recaller)->getValue());
    }

    public function test_asisten_junso_live_and_video_push_notifies_both_owner_and_karyawan(): void
    {
        $this->subscribe($this->owner);
        $this->subscribe($this->budi);
        $this->subscribe($this->sari);

        $groups = app(\App\Services\Not\NotGroupService::class);
        $groups->ensure();
        app(NotPushNotifier::class)->flush();
        $this->pushed = [];

        $daily = $groups->room(\App\Services\Not\NotGroupService::DAILY);
        $this->assertNotNull($daily);
        $this->assertSame('Asisten Junso', $daily->title);

        $msg = $groups->post($daily, "LIVE Dimulai · TikTok\nHost: Host Junso — \"Flash Sale\"\nLink LIVE: https://www.tiktok.com/@junso/live");
        app(NotPushNotifier::class)->flush();

        // Pembuat grup (Owner) DAN seluruh Karyawan menerima push notification berjudul "Asisten Junso" (bukan "Owner:").
        $this->assertEqualsCanonicalizing([$this->owner->id, $this->budi->id, $this->sari->id], $this->pushedTo());
        $payload = $this->pushed[0]['payload'];
        $this->assertSame('Asisten Junso', $payload['title']);
        $this->assertStringStartsWith('LIVE Dimulai · TikTok', $payload['body']);
        $this->assertSame('/tasks?app=not&task='.$daily->id.'&msg='.$msg->id, $payload['url']);
    }
}
