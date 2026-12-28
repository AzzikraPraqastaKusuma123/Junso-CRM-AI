<?php

namespace App\Http\Controllers;

use App\Models\PushSubscription;
use App\Models\User;
use App\Services\Push\NotPushNotifier;
use App\Services\Push\WebPushService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Aplikasi HP NOT Junso. Isinya halaman NOT website yang asli, jadi semua fitur dan hak akses
 * per akun sama persis. Di sini hanya pintu masuk aplikasi dan pendaftaran notifikasi HP.
 */
class NotAppController extends Controller
{
    /** Cookie penanda perangkat ini, agar notifikasinya berhenti saat orang itu keluar dari akun. */
    public const DEVICE_COOKIE = 'not_push_device';

    /** Batas perangkat per akun, agar daftar penerima tidak bisa dibanjiri. */
    public const MAX_DEVICES_PER_USER = 10;

    /** Pintu masuk aplikasi: halaman NOT dalam mode aplikasi HP. ?room=ID langsung membuka NOT itu. */
    public function show(Request $request): RedirectResponse
    {
        $query = ['app' => 'not'];
        if ($request->integer('room') > 0) {
            $query['task'] = $request->integer('room');
        }

        return redirect('/tasks?'.http_build_query($query));
    }

    /** Kunci publik notifikasi untuk browser HP ini. */
    public function pushKey(WebPushService $push): JsonResponse
    {
        return response()->json([
            'supported' => $push->supported(),
            'public_key' => $push->publicKey(),
        ]);
    }

    /** Daftarkan HP ini untuk menerima notifikasi NOT. */
    public function subscribe(Request $request, WebPushService $push): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $data = $request->validate([
            'endpoint' => ['required', 'string', 'max:2000', 'url:https'],
            'keys.p256dh' => ['required', 'string', 'max:255', 'regex:/^[A-Za-z0-9_-]+={0,2}$/'],
            'keys.auth' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9_-]+={0,2}$/'],
            'silent' => ['nullable', 'boolean'],
        ]);

        $publicKey = rtrim($data['keys']['p256dh'], '=');
        $authToken = rtrim($data['keys']['auth'], '=');
        if (! WebPushService::allowedEndpoint($data['endpoint'])
            || strlen(WebPushService::b64uDecode($publicKey)) !== 65
            || strlen(WebPushService::b64uDecode($authToken)) !== 16) {
            throw ValidationException::withMessages(['endpoint' => 'Browser ini memberi data notifikasi yang tidak dikenal.']);
        }
        if (! $push->supported() || $push->publicKey() === null) {
            throw ValidationException::withMessages(['endpoint' => 'Server belum mendukung notifikasi HP.']);
        }

        $hash = PushSubscription::hashEndpoint($data['endpoint']);
        $sub = PushSubscription::query()->updateOrCreate(['endpoint_hash' => $hash], [
            'user_id' => $user->id,
            'endpoint' => $data['endpoint'],
            'public_key' => $publicKey,
            'auth_token' => $authToken,
            'user_agent' => Str::limit((string) $request->userAgent(), 250, ''),
            'failures' => 0,
        ]);

        $sub->touch();

        // Simpan hanya perangkat terbaru per akun.
        PushSubscription::query()
            ->where('user_id', $user->id)
            ->whereNotIn('id', PushSubscription::query()->where('user_id', $user->id)->latest('updated_at')->latest('id')->limit(self::MAX_DEVICES_PER_USER)->pluck('id'))
            ->delete();

        $testSent = null;
        if (! ($data['silent'] ?? false)) {
            $isAdmin = $user->userRole() === \App\Enums\UserRole::Administrator;
            $testSent = $push->send($sub, [
                'title' => 'Notifikasi CRM Junso aktif',
                'body' => 'HP/browser ini akan menerima seluruh notifikasi CRM Junso sesuai akun Anda.',
                'url' => $isAdmin ? '/admin' : '/tasks?app=not',
                'tag' => 'not-welcome',
            ]);
        }

        Cookie::queue(self::DEVICE_COOKIE, $hash, 60 * 24 * 400);

        return response()->json(['ok' => true, 'test_sent' => $testSent]);
    }

    /**
     * Notifikasi untuk aplikasi Android NOT Junso: pesan dan NOT baru sejak titik terakhir HP ini.
     * Penerima dan isinya sama dengan notifikasi web. Tanpa titik awal, hanya titik awal yang dikirim.
     */
    public function notifications(Request $request, NotPushNotifier $notifier): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $data = $request->validate([
            'after_msg' => ['nullable', 'integer', 'min:0'],
            'after_task' => ['nullable', 'integer', 'min:0'],
        ]);

        return response()->json($notifier->pendingFor(
            $user,
            isset($data['after_msg']) ? (int) $data['after_msg'] : null,
            isset($data['after_task']) ? (int) $data['after_task'] : null,
        ));
    }

    /** Matikan notifikasi untuk HP ini saja. */
    public function unsubscribe(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $data = $request->validate(['endpoint' => ['required', 'string', 'max:2000']]);

        PushSubscription::query()
            ->where('endpoint_hash', PushSubscription::hashEndpoint($data['endpoint']))
            ->where('user_id', $user->id)
            ->delete();
        Cookie::queue(Cookie::forget(self::DEVICE_COOKIE));

        return response()->json(['ok' => true]);
    }
}
