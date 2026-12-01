<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        // Akun admin awal — ganti password saat handover ke klien.
        $admin = User::query()->updateOrCreate(
            ['email' => 'admin@junso.id'],
            [
                'name' => 'Admin Junso',
                'password' => config('store.seed_admin_password'),
                'email_verified_at' => now(),
            ]
        );
        $admin->forceFill(['is_admin' => true])->save();

        // Admin dev lokal (password lemah — sengaja tidak dibuat di produksi).
        if (app()->environment('local')) {
            $devAdmin = User::query()->updateOrCreate(
                ['email' => 'admin@gmail.com'],
                [
                    'name' => 'Admin',
                    'password' => 'admin123',
                    'email_verified_at' => now(),
                ]
            );
            $devAdmin->forceFill(['is_admin' => true])->save();
        }

        $this->call(ProductSeeder::class);
        $this->call(PageSeeder::class);
        $this->call(TestimonialSeeder::class);
        $this->call(VoucherSeeder::class);
    }
}
