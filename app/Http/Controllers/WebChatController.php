<?php

namespace App\Http\Controllers;

use App\Models\WebChatMessage;
use App\Models\WebChatSession;
use App\Services\WebChatBotService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Inbox Chat Website junso.id di Dashboard CRM (Administrator, Owner, Karyawan).
 * Menerima handoff dari Bot AI website dan mengirim balasan real-time ke pengunjung.
 */
class WebChatController extends Controller
{
    public function index(Request $request, WebChatBotService $bot): Response
    {
        $filter = (string) $request->query('filter', 'all');
        $selectedId = (int) $request->query('session', 0);

        return Inertia::render('web-chat/index', $this->buildPayload($bot, $filter, $selectedId));
    }

    public function live(Request $request, WebChatBotService $bot): JsonResponse
    {
        $filter = (string) $request->query('filter', 'all');
        $selectedId = (int) $request->query('session', 0);

        return response()->json($this->buildPayload($bot, $filter, $selectedId));
    }

    public function reply(Request $request, WebChatSession $session, WebChatBotService $bot): RedirectResponse|JsonResponse
    {
        $validated = $request->validate([
            'body' => ['required', 'string', 'min:1', 'max:2000'],
        ], [
            'body.required' => 'Tulis pesan balasan terlebih dahulu.',
        ]);

        $msg = $bot->sendAdminReply($session, $request->user(), (string) $validated['body']);

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json([
                'ok' => true,
                'message' => $bot->serializeMessage($msg),
                'session' => $bot->serializeSession($session->fresh(['customer', 'assignedUser'])),
            ]);
        }

        return back()->with('success', 'Balasan terkirim ke pengunjung website junso.id.');
    }

    public function takeover(Request $request, WebChatSession $session): RedirectResponse
    {
        $session->update([
            'mode' => WebChatSession::MODE_ADMIN,
            'needs_admin' => false,
            'assigned_user_id' => $request->user()->id,
            'unread_for_admin' => 0,
        ]);

        $session->messages()->create([
            'sender_type' => WebChatMessage::SENDER_SYSTEM,
            'sender_user_id' => $request->user()->id,
            'sender_name' => 'Sistem JUNSO',
            'body' => "Admin {$request->user()->name} bergabung ke chat.",
        ]);

        return back()->with('success', 'Sesi diambil alih. Bot otomatis dijeda untuk chat ini.');
    }

    public function resumeBot(Request $request, WebChatSession $session, WebChatBotService $bot): RedirectResponse
    {
        $bot->resumeBot($session, $request->user());

        return back()->with('success', 'Sesi dikembalikan ke Bot AI JUNSO.');
    }

    public function close(Request $request, WebChatSession $session, WebChatBotService $bot): RedirectResponse
    {
        $bot->closeSession($session, $request->user());

        return back()->with('success', 'Percakapan ditandai selesai.');
    }

    public function markRead(WebChatSession $session): JsonResponse
    {
        if ($session->unread_for_admin > 0) {
            $session->update(['unread_for_admin' => 0]);
        }

        return response()->json(['ok' => true]);
    }

    /**
     * @return array<string, mixed>
     */
    private function buildPayload(WebChatBotService $bot, string $filter, int $selectedId): array
    {
        $query = WebChatSession::query()
            ->with(['customer:id,name,phone,email,rfm_segment,orders_count,membership_status', 'assignedUser:id,name']);

        if ($filter === 'admin') {
            $query->where(fn ($q) => $q->where('needs_admin', true)->orWhere('mode', WebChatSession::MODE_ADMIN));
        } elseif ($filter === 'bot') {
            $query->where('mode', WebChatSession::MODE_BOT);
        } elseif ($filter === 'closed') {
            $query->where('mode', WebChatSession::MODE_CLOSED);
        }

        $sessions = $query
            ->orderByDesc('needs_admin')
            ->orderByDesc('last_message_at')
            ->orderByDesc('id')
            ->limit(60)
            ->get();

        $activeSession = $selectedId > 0
            ? ($sessions->firstWhere('id', $selectedId) ?? WebChatSession::query()->with(['customer', 'assignedUser'])->find($selectedId))
            : $sessions->first();

        $messages = [];
        if ($activeSession !== null) {
            if ($activeSession->unread_for_admin > 0) {
                $activeSession->update(['unread_for_admin' => 0]);
            }
            $messages = $activeSession->messages()
                ->orderBy('id')
                ->limit(150)
                ->get()
                ->map(fn (WebChatMessage $m): array => $bot->serializeMessage($m))
                ->values()
                ->all();
        }

        return [
            'filter' => $filter,
            'counts' => [
                'all' => WebChatSession::query()->count(),
                'waiting_admin' => WebChatSession::query()->where('needs_admin', true)->count(),
                'admin_mode' => WebChatSession::query()->where('mode', WebChatSession::MODE_ADMIN)->count(),
                'bot_mode' => WebChatSession::query()->where('mode', WebChatSession::MODE_BOT)->count(),
                'closed' => WebChatSession::query()->where('mode', WebChatSession::MODE_CLOSED)->count(),
            ],
            'sessions' => $sessions->map(fn (WebChatSession $s): array => $bot->serializeSession($s))->values()->all(),
            'activeSession' => $activeSession !== null ? $bot->serializeSession($activeSession) : null,
            'messages' => $messages,
        ];
    }
}
