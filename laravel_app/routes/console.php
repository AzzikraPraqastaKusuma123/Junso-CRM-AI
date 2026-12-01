<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Batalkan pesanan yang lewat batas bayar & kembalikan stok (business-rules §4).
Schedule::command('orders:cancel-expired')->everyFifteenMinutes();

// Selesaikan pesanan dikirim setelah N hari & berikan poin (business-rules §4).
Schedule::command('orders:auto-complete')->daily();

// Tandai keanggotaan Skin Club yang lewat masa berlaku (business-rules §6a).
Schedule::command('memberships:expire')->daily();
