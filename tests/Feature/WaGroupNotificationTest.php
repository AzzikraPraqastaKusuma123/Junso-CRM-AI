<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\User;
use App\Models\WaGroupMessage;
use App\Models\WaGroupSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WaGroupNotificationTest extends TestCase
{
    use RefreshDatabase;

    private function waGroup(array $attrs = []): WaGroupSession
    {
        return WaGroupSession::query()->create($attrs + [
            'provider' => 'fonnte',
            'group_jid' => '1200000@g.us',
            'group_name' => 'Komunitas JUNSO',
            'mode' => WaGroupSession::MODE_BOT,
            'is_allowed' => true,
        ]);
    }

    public function test_feed_explains_each_kind_with_group_sender_and_reason(): void
    {
        $owner = User::factory()->create(['role' => UserRole::Owner, 'is_active' => true]);

        $base = $this->actingAs($owner)->getJson('/admin/wa-groups/notifications')->assertOk()->json();
        $this->assertSame([], $base['items']);

        $group = $this->waGroup();
        $question = $group->messages()->create(['sender_type' => WaGroupMessage::SENDER_MEMBER, 'sender_name' => 'Sari', 'sender_phone' => '62811', 'body' => 'Paket saya rusak, mau retur']);
        $group->messages()->create(['sender_type' => WaGroupMessage::SENDER_BOT, 'sender_name' => 'Bot JUNSO', 'body' => 'Admin JUNSO akan bantu ya.', 'meta' => ['suggest_admin' => true, 'reply_to' => $question->id, 'delivered' => true]]);
        $group->messages()->create(['sender_type' => WaGroupMessage::SENDER_MEMBER, 'sender_name' => 'Budi', 'sender_phone' => '62822', 'body' => 'cek ini bit.ly/x', 'meta' => ['skipped' => 'link_flagged', 'link' => true]]);
        $group->messages()->create(['sender_type' => WaGroupMessage::SENDER_BOT, 'sender_name' => 'Bot JUNSO', 'body' => 'Halo kak', 'meta' => ['delivered' => false, 'delivery_message' => 'Token salah']]);
        $group->messages()->create(['sender_type' => WaGroupMessage::SENDER_MEMBER, 'sender_name' => 'Ani', 'body' => 'Obrolan biasa', 'meta' => null]);

        $feed = $this->actingAs($owner)->getJson('/admin/wa-groups/notifications?'.http_build_query([
            'after_msg' => $base['after_msg'],
            'after_session' => $base['after_session'],
        ]))->assertOk()->json();

        $kinds = array_column($feed['items'], 'kind');
        $this->assertSame(['new_group', 'needs_admin', 'link', 'send_failed'], $kinds);

        $needs = $feed['items'][1];
        $this->assertSame('Komunitas JUNSO', $needs['group']);
        $this->assertSame('Sari', $needs['sender']);
        $this->assertSame('Paket saya rusak, mau retur', $needs['body']);
        $this->assertSame('Admin JUNSO akan bantu ya.', $needs['bot_reply']);
        $this->assertSame('/admin/wa-groups?session='.$group->id, $needs['url']);
        $this->assertSame('Token salah', $feed['items'][3]['reason']);

        // Cek berikutnya tidak mengulang kabar yang sama.
        $again = $this->actingAs($owner)->getJson('/admin/wa-groups/notifications?'.http_build_query([
            'after_msg' => $feed['after_msg'],
            'after_session' => $feed['after_session'],
        ]))->json();
        $this->assertSame([], $again['items']);
    }

    public function test_admin_mode_group_reports_every_member_message(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Administrator, 'is_active' => true]);
        $group = $this->waGroup(['mode' => WaGroupSession::MODE_ADMIN]);
        $msgId = (int) WaGroupMessage::query()->max('id');

        $group->messages()->create(['sender_type' => WaGroupMessage::SENDER_MEMBER, 'sender_name' => 'Sari', 'body' => 'Terima kasih min']);

        $feed = $this->actingAs($admin)->getJson("/admin/wa-groups/notifications?after_msg={$msgId}&after_session={$group->id}")->json();
        $this->assertSame('admin_chat', $feed['items'][0]['kind']);
        $this->assertSame('Terima kasih min', $feed['items'][0]['body']);
    }

    public function test_karyawan_cannot_read_feed(): void
    {
        $karyawan = User::factory()->create(['role' => UserRole::Karyawan, 'is_active' => true]);

        $this->actingAs($karyawan)->getJson('/admin/wa-groups/notifications')->assertForbidden();
    }
}
