<?php

namespace Database\Seeders;

use App\Enums\ChannelCode;
use App\Enums\UserRole;
use App\Models\Channel;
use App\Models\User;
use App\Services\OmnichannelSyncService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Throwable;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $defaultPassword = (string) env('SEED_ADMIN_PASSWORD', 'Junso#Aman2026!');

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

        foreach ($accounts as $acc) {
            User::query()->updateOrCreate(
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
