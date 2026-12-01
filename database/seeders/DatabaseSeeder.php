<?php

namespace Database\Seeders;

use App\Enums\ChannelCode;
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
        User::query()->firstOrCreate(
            ['email' => 'admin@junso.id'],
            [
                'name' => 'Admin Junso CRM',
                'password' => Hash::make((string) env('SEED_ADMIN_PASSWORD', 'password')),
                'email_verified_at' => now(),
            ]
        );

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
