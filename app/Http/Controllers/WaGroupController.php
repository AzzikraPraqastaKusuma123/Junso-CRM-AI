<?php

namespace App\Http\Controllers;

use App\Enums\UserRole;
use App\Models\CrmSetting;
use App\Models\WaGroupAnnouncement;
use App\Models\WaGroupMessage;
use App\Models\WaGroupSession;
use App\Services\CrmSettingsService;
use App\Services\WaGroupCommunityService;
use App\Services\WaGroupSendGuard;
use App\Services\WaGroupStaff;
use App\Services\WhatsAppGroupBotService;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Panel Admin untuk bot grup WhatsApp: pantau percakapan, nyalakan/matikan per grup,
 * dan balas manual ke grup. Pengaturan gerbang ada di Setelan API.
 */
class WaGroupController extends Controller implements HasMiddleware
{
    /**
     * Karyawan yang ditunjuk sebagai CS grup boleh melihat, membalas, dan menandai selesai.
     * Menyetujui grup, mengganti mode, pengumuman, dan pengaturan tetap untuk Owner dan Administrator.
     */
    public static function middleware(): array
    {
        return [
            new Middleware(function (Request $request, Closure $next) {
                abort_unless(WaGroupStaff::canHandle($request->user()), 403);

                return $next($request);
            }),
            new Middleware(function (Request $request, Closure $next) {
                abort_unless(WaGroupStaff::canManage($request->user()), 403);

                return $next($request);
            }, only: ['update', 'storeAnnouncement', 'cancelAnnouncement', 'liveDraft', 'saveConfig']),
        ];
    }

    public function index(Request $request, WhatsAppGroupBotService $bot, CrmSettingsService $settings, WaGroupCommunityService $community): Response
    {
        $manage = WaGroupStaff::canManage($request->user());

        return Inertia::render('admin/wa-groups', [
            ...$this->buildPayload($request, $bot, $settings),
            // Dihitung hanya saat halaman dibuka, tidak ikut penyegaran berkala.
            'announcements' => fn (): ?array => $manage ? $this->announcementList() : null,
            'summary' => fn (): array => $community->summary(7),
            'approvedGroups' => fn (): array => WaGroupSession::query()->where('is_allowed', true)->orderBy('group_name')->get()
                ->map(fn (WaGroupSession $s): array => ['id' => $s->id, 'name' => $s->displayGroupName()])->values()->all(),
            'commands' => WaGroupCommunityService::COMMANDS,
        ]);
    }

    // -------------------------------------------------- Pengumuman terjadwal

    public function storeAnnouncement(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'body' => ['required', 'string', 'max:2000'],
            'send_at' => ['required', 'date_format:Y-m-d\TH:i'],
            'wa_group_session_id' => ['nullable', 'integer', 'exists:wa_group_sessions,id'],
        ], [
            'body.required' => 'Tulis isi pengumuman.',
            'send_at.required' => 'Pilih waktu kirim.',
        ]);

        $sendAt = Carbon::createFromFormat('Y-m-d\TH:i', $data['send_at'], 'Asia/Jakarta')->utc();
        if ($sendAt->lt(now()->subMinute())) {
            throw ValidationException::withMessages(['send_at' => 'Waktu kirim sudah lewat. Pilih waktu yang akan datang.']);
        }
        if (! empty($data['wa_group_session_id']) && ! WaGroupSession::query()->whereKey($data['wa_group_session_id'])->where('is_allowed', true)->exists()) {
            throw ValidationException::withMessages(['wa_group_session_id' => 'Grup ini belum disetujui.']);
        }

        WaGroupAnnouncement::query()->create([
            'wa_group_session_id' => $data['wa_group_session_id'] ?? null,
            'body' => trim($data['body']),
            'send_at' => $sendAt,
            'status' => WaGroupAnnouncement::STATUS_SCHEDULED,
            'created_by' => $request->user()?->id,
        ]);

        $request->attributes->set('activity_message', 'Menjadwalkan pengumuman grup WA untuk '
            .$sendAt->copy()->setTimezone('Asia/Jakarta')->format('d/m H:i').' WIB: '.mb_strimwidth(trim($data['body']), 0, 80, '...'));

        return back()->with('success', 'Pengumuman dijadwalkan.');
    }

    public function cancelAnnouncement(WaGroupAnnouncement $announcement): RedirectResponse
    {
        if ($announcement->status !== WaGroupAnnouncement::STATUS_SCHEDULED) {
            return back()->with('error', 'Pengumuman ini sudah terkirim atau sudah dibatalkan.');
        }
        $announcement->update(['status' => WaGroupAnnouncement::STATUS_CANCELLED]);

        return back()->with('success', 'Pengumuman dibatalkan.');
    }

    public function liveDraft(WaGroupCommunityService $community): JsonResponse
    {
        $draft = $community->liveAnnouncementDraft();
        if ($draft === null) {
            return response()->json(['message' => 'Belum ada jadwal LIVE yang akan datang.'], 404);
        }

        return response()->json($draft);
    }

    /** @return list<array<string, mixed>> */
    private function announcementList(): array
    {
        $active = [WaGroupAnnouncement::STATUS_SCHEDULED, 'sending'];
        $upcoming = WaGroupAnnouncement::query()->with(['session', 'creator:id,name'])
            ->whereIn('status', $active)->orderBy('send_at')->limit(20)->get();
        $recent = WaGroupAnnouncement::query()->with(['session', 'creator:id,name'])
            ->whereNotIn('status', $active)->orderByDesc('updated_at')->limit(10)->get();

        return $upcoming->concat($recent)->map(fn (WaGroupAnnouncement $a): array => [
            'id' => $a->id,
            'body' => $a->body,
            'send_at' => $a->send_at?->toIso8601String(),
            'sent_at' => $a->sent_at?->toIso8601String(),
            'status' => $a->status,
            'target' => $a->session?->displayGroupName() ?? 'Semua grup yang disetujui',
            'creator' => $a->creator?->name,
            'result' => $a->result,
        ])->values()->all();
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
            // Mode yang dipilih manual tidak dikembalikan otomatis ke mode bot.
            $waGroupSession->auto_admin = false;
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

    /** Pertanyaan Butuh Admin ditandai selesai, misalnya sudah dibalas lewat chat pribadi. */
    public function markHandled(Request $request, WaGroupMessage $waGroupMessage, WhatsAppGroupBotService $bot): RedirectResponse
    {
        $bot->markHandled($waGroupMessage, $request->user());

        return back()->with('success', 'Pertanyaan ditandai selesai.');
    }

    /**
     * Daftar Butuh Admin yang masih terbuka, paling lama di atas.
     *
     * @return list<array<string, mixed>>
     */
    private function needsAdminList(): array
    {
        return WaGroupMessage::query()
            ->with('session')
            ->where('needs_admin_status', WaGroupMessage::NEEDS_ADMIN_OPEN)
            ->orderBy('needs_admin_at')
            ->limit(50)
            ->get()
            ->map(fn (WaGroupMessage $m): array => [
                'id' => $m->id,
                'session_id' => $m->wa_group_session_id,
                'group' => $m->session?->displayGroupName() ?? '-',
                'sender' => trim((string) $m->sender_name) ?: 'Anggota',
                'body' => mb_strimwidth((string) $m->body, 0, 220, '...'),
                'reason' => $m->needs_admin_reason,
                'since' => $m->needs_admin_at?->toIso8601String(),
                'reminded' => (int) $m->needs_admin_reminded,
            ])
            ->values()
            ->all();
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

                // Penanda anggota: nomor pengirim yang cocok dengan pelanggan CRM.
                $members = app(WaGroupCommunityService::class)->membersByPhone(array_column($messages, 'sender_phone'));
                $messages = array_map(fn (array $m): array => [...$m, 'member' => $members[$m['sender_phone'] ?? ''] ?? null], $messages);
            }
        }

        $token = trim((string) $settings->get('wa_group_token'));
        $canConfigure = $request->user()?->role === UserRole::Administrator;
        $canManage = WaGroupStaff::canManage($request->user());

        return [
            'sessions' => $sessions,
            'selectedSession' => $selected,
            'messages' => $messages,
            'needsAdmin' => $this->needsAdminList(),
            'access' => ['can_manage' => $canManage, 'is_cs' => ! $canManage],
            'config' => [
                'enabled' => $bot->isEnabled(),
                'provider' => strtolower(trim((string) $settings->get('wa_group_provider'))) ?: 'fonnte',
                'reply_mode' => strtolower(trim((string) $settings->get('wa_group_reply_mode'))) ?: 'mention_or_question',
                'base_url' => trim((string) $settings->get('wa_group_base_url')),
                'trigger_word' => trim((string) $settings->get('wa_group_trigger_word')),
                'gateway_ready' => $token !== '',
                'token_set' => $token !== '',
                'webhook_set' => trim((string) $settings->get('wa_group_webhook_secret')) !== '',
                'webhook_weak' => ($weakLen = strlen(trim((string) $settings->get('wa_group_webhook_secret')))) > 0 && $weakLen < 24,
                'webhook_url' => url('/webhooks/wa').'?secret=ISI_KUNCI_PENGAMAN',
                'can_configure' => $canConfigure,
                'cooldown_seconds' => WhatsAppGroupBotService::GROUP_COOLDOWN_SECONDS,
                'hourly_limit' => WhatsAppGroupBotService::HOURLY_LIMIT,
                'listen_only' => WhatsAppGroupBotService::listenOnly(),
                'daily_limit' => WaGroupSendGuard::dailyLimit(),
                'sent_today' => app(WaGroupSendGuard::class)->sentToday(),
                'admin_idle_minutes' => WhatsAppGroupBotService::ADMIN_IDLE_MINUTES,
                'cs_user_ids' => WaGroupStaff::csUserIds(),
                'cs_options' => $canConfigure ? WaGroupStaff::csOptions() : [],
            ],
            // Langkah sambung di hosting dengan status yang terbaca sendiri. CS tidak perlu melihatnya.
            'setup' => $canManage ? [
                'steps' => app(\App\Services\WaGroupSetupService::class)->checklist(),
                'last_webhook' => app(\App\Services\WaGroupSetupService::class)->lastWebhook(),
            ] : null,
        ];
    }

    public function saveConfig(Request $request, CrmSettingsService $settings): RedirectResponse
    {
        // Token dan kunci gerbang termasuk pengaturan API: khusus Administrator.
        abort_unless($request->user()?->role === UserRole::Administrator, 403);

        $validated = $request->validate([
            'wa_group_enabled' => ['required', 'boolean'],
            'wa_group_provider' => ['required', 'in:fonnte,wablas'],
            'wa_group_reply_mode' => ['required', 'in:mention_or_question,all'],
            'wa_group_base_url' => ['nullable', 'url', 'max:255'],
            'wa_group_trigger_word' => ['nullable', 'string', 'max:40'],
            'wa_group_token' => ['nullable', 'string', 'max:255'],
            'wa_group_webhook_secret' => ['nullable', 'string', 'min:24', 'max:255'],
            'clear_token' => ['nullable', 'boolean'],
            'clear_webhook_secret' => ['nullable', 'boolean'],
            'wa_group_listen_only' => ['nullable', 'boolean'],
            'wa_group_daily_limit' => ['nullable', 'integer', 'min:'.WaGroupSendGuard::MIN_LIMIT, 'max:'.WaGroupSendGuard::MAX_LIMIT],
            'wa_group_cs_user_ids' => ['nullable', 'array', 'max:20'],
            'wa_group_cs_user_ids.*' => ['integer', 'exists:users,id'],
        ], [
            'wa_group_webhook_secret.min' => 'Kunci pengaman minimal 24 huruf supaya tidak bisa ditebak. Tekan Buat kunci acak.',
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

        $secretAfter = array_key_exists('wa_group_webhook_secret', $values)
            ? trim((string) $values['wa_group_webhook_secret'])
            : trim((string) $settings->get('wa_group_webhook_secret'));
        if ($values['wa_group_enabled'] && $secretAfter === '') {
            throw ValidationException::withMessages([
                'wa_group_webhook_secret' => 'Isi kunci pengaman webhook dulu sebelum menyalakan bot. Tanpa kunci ini siapa pun bisa mengirim pesan palsu ke bot.',
            ]);
        }

        $settings->update($values);

        if ($request->has('wa_group_listen_only')) {
            CrmSetting::set(WhatsAppGroupBotService::LISTEN_ONLY_SETTING, ! empty($validated['wa_group_listen_only']) ? '1' : '0');
        }
        if (isset($validated['wa_group_daily_limit'])) {
            CrmSetting::set(WaGroupSendGuard::SETTING, (string) $validated['wa_group_daily_limit']);
        }
        if ($request->has('wa_group_cs_user_ids')) {
            $allowed = array_column(WaGroupStaff::csOptions(), 'id');
            $ids = array_values(array_intersect(array_map('intval', $validated['wa_group_cs_user_ids'] ?? []), $allowed));
            CrmSetting::set(WaGroupStaff::CS_SETTING, json_encode($ids));
        }

        return back()->with('success', 'Pengaturan bot grup WhatsApp disimpan.');
    }
}
