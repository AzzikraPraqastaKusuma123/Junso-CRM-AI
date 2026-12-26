<?php

namespace App\Http\Controllers;

use App\Models\WaGroupMessage;
use App\Models\WaGroupSession;
use App\Services\ActivityService;
use App\Services\WaGateway\WaGatewayFactory;
use App\Services\WaGroupNotificationService;
use App\Services\WaGroupStaff;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Pesan uji dari CRM ke satu grup yang sudah disetujui, khusus Administrator.
 * Dipakai setelah CRM diunggah ke hosting untuk memastikan token gerbang benar.
 */
class WaGroupSetupController extends Controller
{
    public const TEST_MESSAGE = 'Tes sambungan Bot JUNSO dari CRM. Pesan ini bisa diabaikan ya kak.';

    /** Kabar Bot Grup WA yang belum diambil HP ini. */
    public function notifications(Request $request, WaGroupNotificationService $notifications): JsonResponse
    {
        // Karyawan hanya menerima notifikasi bot grup bila ditunjuk sebagai CS grup.
        abort_unless(WaGroupStaff::canHandle($request->user()), 403);

        $data = $request->validate([
            'after_msg' => ['nullable', 'integer', 'min:0'],
            'after_session' => ['nullable', 'integer', 'min:0'],
        ]);

        return response()->json($notifications->pending(
            isset($data['after_msg']) ? (int) $data['after_msg'] : null,
            isset($data['after_session']) ? (int) $data['after_session'] : null,
        ));
    }

    public function test(Request $request, WaGroupSession $waGroupSession, WaGatewayFactory $gateways, ActivityService $activity): RedirectResponse
    {
        if (! $waGroupSession->is_allowed) {
            return back()->with('error', 'Setujui grup ini dulu sebelum mengirim pesan uji.');
        }

        $gateway = $gateways->make();
        $sent = $gateway !== null
            ? $gateway->sendGroupMessage($waGroupSession->group_jid, self::TEST_MESSAGE)
            : ['ok' => false, 'message' => 'Token gerbang belum diisi.'];

        $waGroupSession->messages()->create([
            'sender_type' => WaGroupMessage::SENDER_ADMIN,
            'sender_user_id' => $request->user()?->id,
            'sender_name' => 'Pesan uji',
            'body' => self::TEST_MESSAGE,
            'meta' => ['delivered' => $sent['ok'], 'delivery_message' => $sent['message'], 'test' => true],
        ]);

        $activity->record(
            $request->user(),
            'Grup WA',
            ($sent['ok'] ? 'Pesan uji terkirim ke grup ' : 'Pesan uji gagal ke grup ').$waGroupSession->displayGroupName().'.',
            null,
            '/admin/wa-groups?session='.$waGroupSession->id,
        );

        return $sent['ok']
            ? back()->with('success', 'Pesan uji terkirim. Cek grup WhatsApp, pesannya seharusnya sudah muncul.')
            : back()->with('error', 'Pesan uji gagal: '.$sent['message']);
    }
}
