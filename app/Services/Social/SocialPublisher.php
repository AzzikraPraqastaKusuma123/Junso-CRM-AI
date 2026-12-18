<?php

namespace App\Services\Social;

use App\Models\ContentPlannerVideo;
use App\Models\SocialPost;

/**
 * Alur posting satu platform. Video besar diproses platform beberapa menit,
 * jadi posting dibagi dua langkah: kirim video, lalu cek sampai tayang.
 */
interface SocialPublisher
{
    /** Siap memposting dengan sambungan yang ada sekarang. */
    public function ready(): bool;

    /**
     * Kirim video. Mengisi external_id agar bisa dicek di langkah berikutnya.
     * Melempar RuntimeException bila platform menolak.
     */
    public function start(SocialPost $post, ContentPlannerVideo $video): void;

    /**
     * Cek hasil di platform. Kembalikan true bila sudah tayang (post_url diisi bila tersedia),
     * false bila masih diproses. Melempar RuntimeException bila gagal.
     */
    public function check(SocialPost $post): bool;
}
