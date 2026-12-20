<?php

namespace App\Http\Controllers;

use App\Models\WebChatMessage;
use App\Models\WebChatSession;
use App\Services\CrmSettingsService;
use App\Services\WebChatBotService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Endpoint Bridge HMAC-SHA256 untuk menerima chat pengunjung website junso.id
 * secara aman server-to-server (dipanggil oleh StoreChatProxyController di junso.id).
 */
class WebChatBridgeController extends Controller
{
    private const MAX_DRIFT_SECONDS = 300;

    public function session(Request $request, CrmSettingsService $settings, WebChatBotService $bot): JsonResponse
    {
        if ($denied = $this->verifySignature($request, $settings)) {
            return $denied;
        }

        $validated = $request->validate([
            'session_token' => ['nullable', 'string', 'max:64'],
            'visitor_name' => ['nullable', 'string', 'max:120'],
            'visitor_phone' => ['nullable', 'string', 'max:40'],
            'visitor_email' => ['nullable', 'string', 'max:160'],
            'junso_user_id' => ['nullable', 'integer'],
            'page_url' => ['nullable', 'string', 'max:500'],
        ]);

        $session = $bot->startOrResumeSession($validated);
        $messages = $session->messages()
            ->orderBy('id')
            ->limit(80)
            ->get()
            ->map(fn (WebChatMessage $m): array => $bot->serializeMessage($m))
            ->values()
            ->all();

        return response()->json([
            'ok' => true,
            'session' => $bot->serializeSession($session),
            'messages' => $messages,
        ]);
    }

    public function messages(Request $request, CrmSettingsService $settings, WebChatBotService $bot): JsonResponse
    {
        if ($denied = $this->verifySignature($request, $settings)) {
            return $denied;
        }

        $token = trim((string) $request->query('session_token', ''));
        $afterId = max(0, (int) $request->query('after_id', 0));

        if ($token === '') {
            return response()->json(['ok' => false, 'message' => 'Session token wajib diisi.'], 422);
        }

        $session = WebChatSession::query()->where('session_token', $token)->first();
        if ($session === null) {
            return response()->json(['ok' => false, 'message' => 'Sesi chat tidak ditemukan.'], 404);
        }

        $messages = $session->messages()
            ->when($afterId > 0, fn ($q) => $q->where('id', '>', $afterId))
            ->orderBy('id')
            ->limit(100)
            ->get()
            ->map(fn (WebChatMessage $m): array => $bot->serializeMessage($m))
            ->values()
            ->all();

        return response()->json([
            'ok' => true,
            'session' => $bot->serializeSession($session),
            'messages' => $messages,
        ]);
    }

    public function message(Request $request, CrmSettingsService $settings, WebChatBotService $bot): JsonResponse
    {
        if ($denied = $this->verifySignature($request, $settings)) {
            return $denied;
        }

        $validated = $request->validate([
            'session_token' => ['required', 'string', 'max:64'],
            'body' => ['required', 'string', 'min:1', 'max:1500'],
            'page_url' => ['nullable', 'string', 'max:500'],
            'visitor_name' => ['nullable', 'string', 'max:120'],
            'visitor_phone' => ['nullable', 'string', 'max:40'],
            'visitor_email' => ['nullable', 'string', 'max:160'],
            'junso_user_id' => ['nullable', 'integer'],
        ]);

        $session = WebChatSession::query()->where('session_token', $validated['session_token'])->first();
        if ($session === null) {
            $session = $bot->startOrResumeSession($validated);
        }

        $res = $bot->handleVisitorMessage($session, (string) $validated['body'], $validated['page_url'] ?? null);

        return response()->json([
            'ok' => true,
            ...$res,
        ]);
    }

    public function handoff(Request $request, CrmSettingsService $settings, WebChatBotService $bot): JsonResponse
    {
        if ($denied = $this->verifySignature($request, $settings)) {
            return $denied;
        }

        $validated = $request->validate([
            'session_token' => ['required', 'string', 'max:64'],
            'visitor_name' => ['nullable', 'string', 'max:120'],
            'visitor_phone' => ['nullable', 'string', 'max:40'],
            'visitor_email' => ['nullable', 'string', 'max:160'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $session = WebChatSession::query()->where('session_token', $validated['session_token'])->first();
        if ($session === null) {
            $session = $bot->startOrResumeSession($validated);
        }

        $res = $bot->handoffToAdmin(
            $session,
            $validated['visitor_name'] ?? null,
            $validated['visitor_phone'] ?? null,
            $validated['visitor_email'] ?? null,
            $validated['reason'] ?? null,
        );

        return response()->json([
            'ok' => true,
            ...$res,
        ]);
    }

    private function verifySignature(Request $request, CrmSettingsService $settings): ?JsonResponse
    {
        $secret = trim((string) $settings->get('junso_bridge_secret'));
        if ($secret === '') {
            return response()->json(['ok' => false, 'message' => 'Bridge secret belum diatur di CRM.'], 401);
        }

        $timestamp = $request->header('X-Bridge-Timestamp');
        $signature = $request->header('X-Bridge-Signature');

        if (! is_string($timestamp) || ! ctype_digit($timestamp) || ! is_string($signature) || $signature === '') {
            return response()->json(['ok' => false, 'message' => 'Unauthorized.'], 401);
        }

        if (abs(time() - (int) $timestamp) > self::MAX_DRIFT_SECONDS) {
            return response()->json(['ok' => false, 'message' => 'Request kedaluwarsa.'], 401);
        }

        $method = strtoupper($request->method());
        $path = '/'.ltrim($request->path(), '/');
        $rawBody = $method === 'GET' ? '' : $request->getContent();
        $expected = hash_hmac('sha256', $timestamp.'.'.$method.'.'.$path.'.'.$rawBody, $secret);

        if (! hash_equals($expected, $signature)) {
            return response()->json(['ok' => false, 'message' => 'Signature tidak valid.'], 401);
        }

        return null;
    }
}
