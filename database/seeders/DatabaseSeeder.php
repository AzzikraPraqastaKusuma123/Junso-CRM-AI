<?php

namespace Database\Seeders;

use App\Enums\ChannelCode;
use App\Enums\TaskPriority;
use App\Enums\TaskStatus;
use App\Enums\UserRole;
use App\Models\Channel;
use App\Models\DailyTask;
use App\Models\DailyTaskMessage;
use App\Models\User;
use App\Services\OmnichannelSyncService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Throwable;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $defaultPassword = (string) env('SEED_ADMIN_PASSWORD', 'password');

        $accounts = [
            [
                'email' => 'admin@junso.id',
                'name' => 'Administrator Junso',
                'role' => UserRole::Administrator,
            ],
            [
                'email' => 'owner@junso.id',
                'name' => 'Owner Junso',
                'role' => UserRole::Owner,
            ],
            [
                'email' => 'karyawan@junso.id',
                'name' => 'Staf Operasional Junso',
                'role' => UserRole::Karyawan,
            ],
        ];

        $usersByEmail = [];
        foreach ($accounts as $acc) {
            $usersByEmail[$acc['email']] = User::query()->updateOrCreate(
                ['email' => $acc['email']],
                [
                    'name' => $acc['name'],
                    'role' => $acc['role'],
                    'is_active' => true,
                    'password' => Hash::make($defaultPassword),
                    'email_verified_at' => now(),
                ]
            );
        }

        if (DailyTask::query()->count() === 0) {
            $owner = $usersByEmail['owner@junso.id'];
            $karyawan = $usersByEmail['karyawan@junso.id'];

            $task = DailyTask::query()->create([
                'created_by' => $owner->id,
                'assigned_to' => $karyawan->id,
                'title' => 'Cek stok fisik JUNSOFW & JUNSOAC lalu pastikan order siap kirim dipacking',
                'description' => 'Cocokkan jumlah rak gudang dengan angka inventori di Hub dan kirim feedback bila ada selisih atau kemasan rusak.',
                'category' => 'cek_stok',
                'priority' => TaskPriority::High,
                'status' => TaskStatus::InProgress,
                'task_date' => now('Asia/Jakarta')->toDateString(),
                'due_time' => '16:00',
                'is_pinned_note' => true,
                'source_path' => '/inventory',
                'source_label' => 'Stok Gudang',
            ]);

            DailyTaskMessage::query()->create([
                'daily_task_id' => $task->id,
                'user_id' => $owner->id,
                'message' => 'Tolong kabari lewat kolom chat ini kalau stok JUNSOAC di rak menipis ya.',
                'message_type' => 'reply',
                'is_daily_note' => true,
            ]);

            DailyTaskMessage::query()->create([
                'daily_task_id' => $task->id,
                'user_id' => $karyawan->id,
                'message' => 'Siap Owner, saat ini JUNSOFW sudah dicek aman 85 pcs, lanjut cek JUNSOAC.',
                'message_type' => 'feedback',
            ]);
        }

        /** @var OmnichannelSyncService $sync */
        $sync = app(OmnichannelSyncService::class);
        $sync->ensureDefaultChannels();

        // Jika bukan testing dan Bridge website junso.id sedang aktif, langsung tarik
        // data produk, pelanggan Skin Club, & pesanan nyata dari website.
        if (! app()->environment('testing')) {
            $webChannel = Channel::query()->where('code', ChannelCode::WebJunso->value)->first();
            if ($webChannel !== null) {
                try {
                    $health = $sync->testConnection($webChannel);
                    if ($health['ok']) {
                        $sync->syncProducts($webChannel);
                        $sync->syncCustomersFromWeb($webChannel);
                        $sync->syncOrders($webChannel);
                    }
                } catch (Throwable) {
                    // Website belum aktif — sinkronisasi bisa dijalankan lewat tombol di UI atau `php artisan crm:sync-all`
                }
            }
        }
    }
}
