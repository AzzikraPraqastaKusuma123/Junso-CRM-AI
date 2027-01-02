<?php

namespace App\Services;

use App\Enums\ChannelCode;
use App\Models\AffiliateContact;
use App\Models\Channel;
use App\Models\LiveHostSlot;
use App\Models\LiveSession;
use App\Models\MasterSku;
use App\Models\QcPackage;
use App\Models\StockBatch;
use App\Models\WebChatSession;
use Carbon\CarbonImmutable;

/**
 * Pengingat isi data: bagian yang fiturnya sudah ada tetapi datanya masih kosong,
 * supaya tim tahu apa yang perlu diisi. Hanya menghitung data asli; data uji QC
 * tidak dihitung. Tidak mengubah apa pun.
 */
class DataReminderService
{
    private const TZ = 'Asia/Jakarta';

    /** @return list<array{key: string, title: string, detail: string, pic: string, href: string, action: string}> */
    public function items(): array
    {
        $now = CarbonImmutable::now(self::TZ);
        $weekAgo = $now->subDays(7)->utc();
        $items = [];

        if (! QcPackage::query()->where('is_dummy', false)->where('created_at', '>=', $weekAgo)->exists()) {
            $items[] = [
                'key' => 'qc',
                'title' => 'QC Pesanan belum dipakai 7 hari terakhir',
                'detail' => 'Belum ada paket asli yang dicatat. Sesuai SOP, mulai dari 10 paket TikTok Live: catat packer, checker, scan resi, dan bukti foto.',
                'pic' => 'Elisya dan tim gudang',
                'href' => '/agen/qc',
                'action' => 'Buka QC Pesanan',
            ];
        }

        if (! AffiliateContact::query()->where('created_at', '>=', $weekAgo)->exists()) {
            $items[] = [
                'key' => 'affiliate',
                'title' => 'Kontak affiliate belum dicatat 7 hari terakhir',
                'detail' => 'Catat setiap kontak pertama ke creator supaya respons, form, dan follow-up terhitung.',
                'pic' => 'Fikri dan Neneng',
                'href' => '/agen/operasional',
                'action' => 'Buka Operasional',
            ];
        }

        if (MasterSku::query()->where('is_active', true)->exists() && ! StockBatch::query()->whereNotNull('expired_at')->exists()) {
            $items[] = [
                'key' => 'batch',
                'title' => 'Batch dan tanggal kedaluwarsa stok masih kosong',
                'detail' => 'Isi kode batch dan tanggal kedaluwarsa saat barang masuk, supaya QC dan komplain bisa dicocokkan per batch.',
                'pic' => 'Tim gudang',
                'href' => '/warehouse',
                'action' => 'Buka Gudang',
            ];
        }

        $webLive = Channel::query()->where('code', ChannelCode::WebJunso->value)->where('is_active', true)->whereNotNull('last_synced_at')->exists();
        if ($webLive && ! WebChatSession::query()->exists()) {
            $items[] = [
                'key' => 'webchat',
                'title' => 'Chat Website belum pernah menerima pesan',
                'detail' => 'Belum ada satu pun chat dari widget Tanya JUNSO. Pastikan widget sudah terpasang di website junso.id, lalu coba kirim satu pesan uji dari website.',
                'pic' => 'Tim chat website',
                'href' => '/web-chat',
                'action' => 'Buka Chat Website',
            ];
        }

        $weekStart = $now->startOfWeek(CarbonImmutable::MONDAY);
        $hadLive = LiveSession::query()->official()->where('platform', 'tiktok')->where('started_at', '>=', $now->subDays(14)->utc())->exists();
        $hasSlots = LiveHostSlot::query()->where('lane', 'tiktok')->whereBetween('slot_date', [$weekStart->toDateString(), $weekStart->addDays(6)->toDateString()])->exists();
        if ($hadLive && ! $hasSlots) {
            $items[] = [
                'key' => 'host',
                'title' => 'Jadwal Host LIVE minggu ini masih kosong',
                'detail' => 'Isi host di jalur TikTok supaya Rekap Host LIVE menunjukkan hasil per orang, bukan per akun.',
                'pic' => 'Penanggung jawab LIVE',
                'href' => '/tasks?mode=live',
                'action' => 'Buka Jadwal Host',
            ];
        }

        return $items;
    }
}
