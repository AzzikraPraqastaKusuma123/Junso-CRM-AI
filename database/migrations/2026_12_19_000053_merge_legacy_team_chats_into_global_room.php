<?php

use App\Models\DailyTask;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Gabungkan thread chat/NOT lama yang ditujukan untuk Semua Tim (chat bareng sebelum ada ruang permanen)
     * ke dalam 1 grup permanen anti-hapus "Chat Semua Orang · Update Terbaru", tanpa menghilangkan isi chat,
     * keputusan penting, lampiran, atau urutan waktunya.
     */
    public function up(): void
    {
        if (! Schema::hasTable('daily_tasks') || ! Schema::hasTable('daily_task_messages') || ! Schema::hasColumn('daily_tasks', 'is_system_room')) {
            return;
        }

        DB::transaction(function (): void {
            $globalRoom = DailyTask::ensureGlobalRoom();
            if ($globalRoom === null) {
                return;
            }

            $legacyTeamChats = DB::table('daily_tasks')
                ->where('id', '<', $globalRoom->id)
                ->where('is_system_room', false)
                ->where('is_private', false)
                ->whereNull('assigned_to')
                ->where('is_daily_routine', false)
                ->where(function ($q): void {
                    $q->whereNull('room_kind')->orWhere('room_kind', DailyTask::KIND_TASK);
                })
                ->where(function ($q): void {
                    $q->whereNull('start_date')
                        ->orWhereNull('end_date')
                        ->orWhereColumn('start_date', 'end_date');
                })
                ->whereNotIn(DB::raw("COALESCE(source_label, '')"), [
                    'Minggu Ini',
                    'Dari Chat Permanen',
                    'Tim AI Marketing',
                    'Analisis Penjualan',
                ])
                ->orderBy('created_at')
                ->orderBy('id')
                ->get();

            if ($legacyTeamChats->isEmpty()) {
                return;
            }

            $insertedIntroIds = [];
            $fullyReadByUser = [];

            foreach ($legacyTeamChats as $legacy) {
                $existingMaxMsgId = (int) (DB::table('daily_task_messages')
                    ->where('daily_task_id', $legacy->id)
                    ->max('id') ?? 0);
                $hasMessages = $existingMaxMsgId > 0;
                $desc = trim((string) ($legacy->description ?? ''));
                $title = trim((string) ($legacy->title ?? ''));

                if ($desc !== '' || ! $hasMessages) {
                    $body = $desc !== '' ? $desc : ($title !== '' ? $title : 'Catatan Tim');
                    $introId = DB::table('daily_task_messages')->insertGetId([
                        'daily_task_id' => $globalRoom->id,
                        'user_id' => $legacy->created_by,
                        'message' => $body,
                        'message_type' => 'reply',
                        'is_proof' => false,
                        'is_daily_note' => (bool) ($legacy->is_pinned_note ?? false) || $desc !== '',
                        'is_decision' => false,
                        'created_at' => $legacy->created_at ?? now(),
                        'updated_at' => $legacy->created_at ?? now(),
                    ]);
                    $insertedIntroIds[] = $introId;
                }

                if ($hasMessages) {
                    DB::table('daily_task_messages')
                        ->where('daily_task_id', $legacy->id)
                        ->update(['daily_task_id' => $globalRoom->id]);
                }

                if (Schema::hasTable('daily_task_reads')) {
                    $reads = DB::table('daily_task_reads')
                        ->where('daily_task_id', $legacy->id)
                        ->get(['user_id', 'last_read_message_id']);

                    foreach ($reads as $read) {
                        $uid = (int) $read->user_id;
                        $readMsgId = (int) ($read->last_read_message_id ?? 0);
                        if ($readMsgId >= $existingMaxMsgId && $existingMaxMsgId > 0) {
                            $fullyReadByUser[$uid] = true;
                        }
                        $currentGlobalRead = DB::table('daily_task_reads')
                            ->where('daily_task_id', $globalRoom->id)
                            ->where('user_id', $uid)
                            ->first();

                        $nextId = max((int) ($currentGlobalRead?->last_read_message_id ?? 0), $readMsgId);
                        if ($currentGlobalRead !== null) {
                            DB::table('daily_task_reads')
                                ->where('id', $currentGlobalRead->id)
                                ->update([
                                    'last_read_message_id' => $nextId,
                                    'updated_at' => now(),
                                ]);
                        } else {
                            DB::table('daily_task_reads')->insert([
                                'daily_task_id' => $globalRoom->id,
                                'user_id' => $uid,
                                'last_read_message_id' => $nextId,
                                'created_at' => now(),
                                'updated_at' => now(),
                            ]);
                        }
                    }

                    DB::table('daily_task_reads')->where('daily_task_id', $legacy->id)->delete();
                }

                if (Schema::hasTable('activity_events')) {
                    DB::table('activity_events')
                        ->where('link', "/tasks?task={$legacy->id}")
                        ->update(['link' => "/tasks?task={$globalRoom->id}"]);
                }

                DB::table('daily_task_messages')
                    ->where('routed_task_id', $legacy->id)
                    ->update(['routed_task_id' => $globalRoom->id]);

                DB::table('daily_tasks')->where('id', $legacy->id)->delete();
            }

            // Pastikan pengguna yang sudah tuntas membaca thread lama tidak melihat lencana belum dibaca palsu
            // hanya karena baris deskripsi SOP lama baru disisipkan ke tabel pesan dengan ID lebih besar.
            if ($insertedIntroIds !== [] && $fullyReadByUser !== [] && Schema::hasTable('daily_task_reads')) {
                $maxInsertedId = max($insertedIntroIds);
                foreach (array_keys($fullyReadByUser) as $uid) {
                    $row = DB::table('daily_task_reads')
                        ->where('daily_task_id', $globalRoom->id)
                        ->where('user_id', $uid)
                        ->first();
                    if ($row !== null && (int) $row->last_read_message_id < $maxInsertedId) {
                        DB::table('daily_task_reads')
                            ->where('id', $row->id)
                            ->update([
                                'last_read_message_id' => $maxInsertedId,
                                'updated_at' => now(),
                            ]);
                    }
                }
            }
        });
    }

    public function down(): void
    {
        // Penggabungan riwayat chat tim lama ke ruang permanen bersifat satu arah agar tidak kehilangan pesan.
    }
};
