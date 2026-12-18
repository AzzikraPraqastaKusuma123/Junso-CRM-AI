<?php

namespace App\Services\Social;

use App\Models\ContentPlannerVideo;
use App\Models\SocialPost;

/**
 * Platform yang videonya bisa diunggah lebih awal agar tayang tepat pada jam jadwal.
 * Instagram: container diunggah dulu, media_publish dipanggil tepat pada menitnya.
 * Facebook: Reels diunggah dengan jadwal bawaan Facebook (video_state=SCHEDULED).
 */
interface PreparablePublisher extends SocialPublisher
{
    /** Berapa menit sebelum jam tayang video mulai disiapkan. */
    public function prepareWindowMinutes(): int;

    /** Jarak minimal dari sekarang ke jam tayang agar persiapan aman. Di bawah ini, posting biasa saat jamnya tiba. */
    public function prepareMinLeadMinutes(): int;

    /**
     * Unggah video lebih awal. Mengisi external_id. Melempar RuntimeException bila platform menolak.
     */
    public function prepare(SocialPost $post, ContentPlannerVideo $video): void;

    /**
     * Batalkan video yang sudah disiapkan, misalnya karena jadwal diubah atau dibatalkan.
     * Melempar RuntimeException bila platform menolak.
     */
    public function release(SocialPost $post): void;
}
