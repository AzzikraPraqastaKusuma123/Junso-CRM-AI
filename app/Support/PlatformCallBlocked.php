<?php

namespace App\Support;

use GuzzleHttp\Exception\ConnectException;

/**
 * Panggilan yang ditolak PlatformCallGuard di CRM lokal. Tetap dianggap koneksi gagal,
 * tetapi tidak dicoba ulang, karena hasilnya pasti sama dan hanya membuat halaman lambat.
 */
class PlatformCallBlocked extends ConnectException {}
