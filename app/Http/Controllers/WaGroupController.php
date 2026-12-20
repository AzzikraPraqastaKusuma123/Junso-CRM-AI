<?php

namespace App\Http\Controllers;

use App\Models\WaGroupSession;
use App\Services\CrmSettingsService;
use App\Services\WhatsAppGroupBotService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Panel Admin untuk bot grup WhatsApp: pantau percakapan, nyalakan/matikan per grup,
 * dan balas manual ke grup. Pengaturan gerbang ada di Setelan API.
 */
class WaGroupController extends Controller
{
    public function index(Request $request, WhatsAppGroupBotService $bot, CrmSettingsService $settings): Response
    {
        return Inertia::render('admin/wa-groups', $this->buildPayload($request, $bot, $settings));
    }

    public function live(Request $request, WhatsAppGroupBotService $bot, CrmSettingsService $settings): JsonResponse
    {
        return response()->json($this->buildPayload($request, $bot, $settings));
    }

    public function reply(Request $request, WaGroupSession $waGroupSession, WhatsAppGroupBotService $bot): RedirectResponse|JsonResponse
    {
        $validated = $request->validate([
            'body' => ['required', 'string', 'min:1', 'max:2000'],
        ], [
            'body.required' => 'Tulis pesan balasan terlebih dahulu.',
        ]);

        $msg = $bot->sendAdminReply($waGroupSession, $request->user(), (string) $validated['body']);

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json([
                'ok' => true,
                'message' => $bot->serializeMessage($msg),
                'session' => $bot->serializeSession($waGroupSession->fresh(['assignedUser'])),
            ]);
        }

        return back()->with('success', 'Balasan terkirim ke grup.');
    }

    public function update(Request $request, WaGroupSession $waGroupSession): RedirectResponse
    {
        $validated = $request->validate([
            'mode' => ['nullable', 'in:bot,admin,off'],
            'is_allowed' => ['nullable', 'boolean'],
        ]);

        if (isset($validated['mode'])) {
            $waGroupSession->mode = $validated['mode'];
        }
        if ($request->has('is_allowed')) {
            $waGroupSession->is_allowed = (bool) $validated['is_allowed'];
        }
        $waGroupSession->save();

        return back()->with('success', 'Pengaturan grup diperbarui.');
    }

    public function markRead(WaGroupSession $waGroupSession): RedirectResponse
    {
        $waGroupSession->update(['unread_for_admin' => 0]);

        return back();
    }

    /**
     * @return array<string, mixed>
     */
    private function buildPayload(Request $request, WhatsAppGroupBotService $bot, CrmSettingsService $settings): array
    {
        $selectedId = (int) $request->query('session', 0);

        $sessions = WaGroupSession::query()
            ->with('assignedUser:id,name')
            ->orderByDesc('last_message_at')
            ->orderByDesc('id')
            ->limit(100)
            ->get()
            ->map(fn (WaGroupSession $s): array => $bot->serializeSession($s))
            ->values()
            ->all();

        $messages = [];
        $selected = null;
        if ($selectedId > 0) {
            $session = WaGroupSession::query()->with('assignedUser:id,name')->find($selectedId);
            if ($session !== null) {
                $session->update(['unread_for_admin' => 0]);
                $selected = $bot->serializeSession($session);
                $messages = $session->messages()
                    ->orderBy('id')
                    ->limit(200)
                    ->get()
                    ->map(fn ($m): array => $bot->serializeMessage($m))
                    ->values()
                    ->all();
            }
        }

        $token = trim((string) $settings->get('wa_group_token'));

        return [
            'sessions' => $sessions,
            'selectedSession' => $selected,
            'messages' => $messages,
            'config' => [
                'enabled' => $bot->isEnabled(),
                'provider' => strtolower(trim((string) $settings->get('wa_group_provider'))) ?: 'fonnte',
                'reply_mode' => strtolower(trim((string) $settings->get('wa_group_reply_mode'))) ?: 'mention_or_question',
                'base_url' => trim((string) $settings->get('wa_group_base_url')),
                'trigger_word' => trim((string) $settings->get('wa_group_trigger_word')),
                'gateway_ready' => $token !== '',
                'token_set' => $token !== '',
                'webhook_set' => trim((string) $settings->get('wa_group_webhook_secret')) !== '',
                'webhook_url' => url('/webhooks/wa'),
            ],
        ];
    }

    public function saveConfig(Request $request, CrmSettingsService $settings): RedirectResponse
    {
        $validated = $request->validate([
            'wa_group_enabled' => ['required', 'boolean'],
            'wa_group_provider' => ['required', 'in:fonnte,wablas'],
            'wa_group_reply_mode' => ['required', 'in:mention_or_question,all'],
            'wa_group_base_url' => ['nullable', 'url', 'max:255'],
            'wa_group_trigger_word' => ['nullable', 'string', 'max:40'],
            'wa_group_token' => ['nullable', 'string', 'max:255'],
            'wa_group_webhook_secret' => ['nullable', 'string', 'max:255'],
            'clear_token' => ['nullable', 'boolean'],
            'clear_webhook_secret' => ['nullable', 'boolean'],
        ]);

        $values = [
            'wa_group_enabled' => (bool) $validated['wa_group_enabled'],
            'wa_group_provider' => $validated['wa_group_provider'],
            'wa_group_reply_mode' => $validated['wa_group_reply_mode'],
            'wa_group_base_url' => $validated['wa_group_base_url'] ?? '',
            'wa_group_trigger_word' => $validated['wa_group_trigger_word'] ?? '',
        ];

        // Rahasia hanya diubah bila diisi, atau dikosongkan secara eksplisit.
        if (! empty($validated['clear_token'])) {
            $values['wa_group_token'] = null;
        } elseif (trim((string) ($validated['wa_group_token'] ?? '')) !== '') {
            $values['wa_group_token'] = $validated['wa_group_token'];
        }
        if (! empty($validated['clear_webhook_secret'])) {
            $values['wa_group_webhook_secret'] = null;
        } elseif (trim((string) ($validated['wa_group_webhook_secret'] ?? '')) !== '') {
            $values['wa_group_webhook_secret'] = $validated['wa_group_webhook_secret'];
        }

        $settings->update($values);

        return back()->with('success', 'Pengaturan bot grup WhatsApp disimpan.');
    }
}
