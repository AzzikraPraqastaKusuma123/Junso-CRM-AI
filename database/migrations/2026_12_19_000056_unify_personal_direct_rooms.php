<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('daily_tasks') || ! Schema::hasColumn('daily_tasks', 'direct_key')) {
            return;
        }

        DB::transaction(function (): void {
            $candidates = DB::table('daily_tasks')
                ->where('is_system_room', false)
                ->where('is_private', true)
                ->where(function ($q): void {
                    $q->whereNull('room_kind')->orWhereIn('room_kind', ['task', 'direct']);
                })
                ->orderBy('id')
                ->get();

            if ($candidates->isEmpty()) {
                return;
            }

            $recipientsByTask = DB::table('daily_task_recipients')
                ->whereIn('daily_task_id', $candidates->pluck('id')->all())
                ->get()
                ->groupBy('daily_task_id');

            $users = DB::table('users')
                ->pluck('name', 'id');

            /** @var array<string, list<object>> $pairs */
            $pairs = [];

            foreach ($candidates as $task) {
                $participantIds = collect([(int) $task->created_by, $task->assigned_to !== null ? (int) $task->assigned_to : null])
                    ->merge(($recipientsByTask->get($task->id) ?? collect())->pluck('user_id')->map(fn ($id): int => (int) $id))
                    ->filter(fn ($id): bool => is_int($id) && $id > 0)
                    ->unique()
                    ->sort()
                    ->values()
                    ->all();

                if (count($participantIds) !== 2) {
                    continue;
                }

                $key = $participantIds[0].':'.$participantIds[1];
                $pairs[$key][] = $task;
            }

            $hasAiJobsTaskCol = Schema::hasTable('ai_marketing_jobs')
                && Schema::hasColumn('ai_marketing_jobs', 'daily_task_id');

            foreach ($pairs as $key => $rooms) {
                usort($rooms, static function (object $a, object $b): int {
                    $aDirect = ($a->room_kind ?? '') === 'direct' ? 0 : 1;
                    $bDirect = ($b->room_kind ?? '') === 'direct' ? 0 : 1;

                    return $aDirect <=> $bDirect ?: ((int) $a->id <=> (int) $b->id);
                });

                $canonical = $rooms[0];
                [$userA, $userB] = array_map('intval', explode(':', $key));
                $peerId = (int) $canonical->created_by === $userA ? $userB : $userA;
                $peerName = (string) ($users->get($peerId) ?? $canonical->title ?? 'Chat Personal');

                // Jika room canonical dulunya adalah NOT bertajuk tugas, pastikan instruksi awalnya ikut tersimpan sebagai pesan agar tidak hilang.
                if (($canonical->room_kind ?? '') !== 'direct') {
                    $oldTitle = trim((string) ($canonical->title ?? ''));
                    $oldDesc = trim((string) ($canonical->description ?? ''));
                    $isPlaceholderTitle = $oldTitle === '' || $oldTitle === $peerName || str_starts_with($oldTitle, 'Note dengan lampiran') || str_starts_with($oldTitle, 'Tugas dengan lampiran');
                    $seedText = trim(($isPlaceholderTitle ? '' : $oldTitle).(($isPlaceholderTitle || $oldTitle === '' || $oldDesc === '') ? '' : "\n").$oldDesc);
                    if ($seedText !== '') {
                        $alreadyFirst = DB::table('daily_task_messages')
                            ->where('daily_task_id', $canonical->id)
                            ->where(function ($q) use ($oldTitle, $seedText): void {
                                $q->where('message', $seedText);
                                if ($oldTitle !== '') {
                                    $q->orWhere('message', 'like', $oldTitle.'%');
                                }
                            })
                            ->exists();
                        if (! $alreadyFirst) {
                            $now = Carbon::now();
                            DB::table('daily_task_messages')->insert([
                                'daily_task_id' => $canonical->id,
                                'user_id' => $canonical->created_by,
                                'message' => $seedText,
                                'message_type' => 'reply',
                                'is_daily_note' => (bool) ($canonical->is_pinned_note ?? false),
                                'created_at' => $canonical->created_at ?? $now,
                                'updated_at' => $canonical->updated_at ?? $now,
                            ]);
                        }
                    }
                }

                // Gabungkan semua room duplikat pasangan yang sama ke $canonical->id.
                foreach (array_slice($rooms, 1) as $dup) {
                    $dupMsgCount = DB::table('daily_task_messages')
                        ->where('daily_task_id', $dup->id)
                        ->count();

                    $dupTitle = trim((string) ($dup->title ?? ''));
                    $dupDesc = trim((string) ($dup->description ?? ''));
                    $isDupPlaceholder = $dupTitle === '' || $dupTitle === $peerName || str_starts_with($dupTitle, 'Note dengan lampiran') || str_starts_with($dupTitle, 'Tugas dengan lampiran');
                    $dupText = trim(($isDupPlaceholder ? '' : $dupTitle).(($isDupPlaceholder || $dupTitle === '' || $dupDesc === '') ? '' : "\n").$dupDesc);

                    if ($dupText !== '' && $dupMsgCount === 0) {
                        $now = Carbon::now();
                        DB::table('daily_task_messages')->insert([
                            'daily_task_id' => $canonical->id,
                            'user_id' => $dup->created_by,
                            'message' => $dupText,
                            'message_type' => 'reply',
                            'is_daily_note' => (bool) ($dup->is_pinned_note ?? false),
                            'created_at' => $dup->created_at ?? $now,
                            'updated_at' => $dup->updated_at ?? $now,
                        ]);
                    }

                    DB::table('daily_task_messages')
                        ->where('daily_task_id', $dup->id)
                        ->update(['daily_task_id' => $canonical->id]);

                    DB::table('daily_task_messages')
                        ->where('routed_task_id', $dup->id)
                        ->update(['routed_task_id' => $canonical->id]);

                    if ($hasAiJobsTaskCol) {
                        DB::table('ai_marketing_jobs')
                            ->where('daily_task_id', $dup->id)
                            ->update(['daily_task_id' => $canonical->id]);
                    }

                    $dupReads = DB::table('daily_task_reads')->where('daily_task_id', $dup->id)->get();
                    foreach ($dupReads as $read) {
                        $cur = DB::table('daily_task_reads')
                            ->where('daily_task_id', $canonical->id)
                            ->where('user_id', $read->user_id)
                            ->first();
                        if ($cur !== null) {
                            DB::table('daily_task_reads')
                                ->where('id', $cur->id)
                                ->update([
                                    'last_read_message_id' => max((int) ($cur->last_read_message_id ?? 0), (int) ($read->last_read_message_id ?? 0)),
                                    'hidden_at' => ($cur->hidden_at !== null && $read->hidden_at !== null) ? $cur->hidden_at : null,
                                ]);
                            DB::table('daily_task_reads')->where('id', $read->id)->delete();
                        } else {
                            DB::table('daily_task_reads')->where('id', $read->id)->update(['daily_task_id' => $canonical->id]);
                        }
                    }

                    DB::table('daily_task_recipients')->where('daily_task_id', $dup->id)->delete();
                    DB::table('daily_tasks')->where('id', $dup->id)->delete();
                }

                // Pastikan kedua anggota terhubung dan canonical bersih menjadi KIND_DIRECT tanpa judul terpisah.
                $now = Carbon::now();
                DB::table('daily_task_recipients')->insertOrIgnore([
                    'daily_task_id' => $canonical->id,
                    'user_id' => $peerId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                DB::table('daily_tasks')
                    ->where('id', $canonical->id)
                    ->update([
                        'assigned_to' => $peerId,
                        'is_private' => true,
                        'is_system_room' => false,
                        'room_kind' => 'direct',
                        'direct_key' => $key,
                        'title' => $peerName,
                        'description' => null,
                    ]);
            }
        });
    }

    public function down(): void
    {
        // Penyatuan ruang personal tidak dikembalikan agar riwayat pesan tetap utuh.
    }
};
