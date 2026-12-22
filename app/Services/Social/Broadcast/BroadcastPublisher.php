<?php

namespace App\Services\Social\Broadcast;

use App\Models\SocialBroadcast;

/**
 * Alur posting foto, carousel, teks, atau Story untuk satu platform.
 * Dibagi dua langkah seperti video: kirim, lalu cek sampai tayang.
 */
interface BroadcastPublisher
{
    public function ready(): bool;

    /** @return list<string> format yang didukung platform ini */
    public function formats(): array;

    /** Kirim ke platform. Mengisi external_id. Melempar RuntimeException bila ditolak. */
    public function start(SocialBroadcast $broadcast): void;

    /** True bila sudah tayang (post_url diisi bila ada), false bila masih diproses. */
    public function check(SocialBroadcast $broadcast): bool;
}
