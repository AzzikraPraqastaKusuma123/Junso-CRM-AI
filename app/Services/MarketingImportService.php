<?php

namespace App\Services;

use App\Models\ContentPost;
use App\Models\LiveSession;
use App\Models\MasterSku;
use App\Models\User;
use App\Support\SpreadsheetReader;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Impor CSV sesi Live / konten video. Nama kolom dikenali fleksibel (template
 * Junso maupun ekspor TikTok Seller Center berbahasa Indonesia/Inggris).
 * Kolom rupiah (GMV, biaya iklan) hanya disimpan bila pengimpor Owner.
 */
class MarketingImportService
{
    /** @var array<string, list<string>> */
    public const LIVE_COLUMNS = [
        'platform' => ['platform', 'kanal', 'channel'],
        'host_name' => ['host', 'nama host', 'creator', 'kreator', 'host name', 'nama kreator'],
        'title' => ['judul', 'title', 'nama live', 'live name', 'judul live', 'live title'],
        'started_at' => ['mulai', 'waktu mulai', 'start time', 'tanggal mulai', 'start', 'launched time', 'waktu tayang', 'tanggal'],
        'ended_at' => ['selesai', 'waktu selesai', 'end time', 'end', 'waktu berakhir'],
        'duration' => ['durasi', 'durasi menit', 'duration', 'duration min', 'duration minutes', 'live duration'],
        'views_total' => ['views live', 'total views', 'views', 'live views', 'tayangan', 'jumlah tayangan', 'penayangan'],
        'live_impressions' => ['impressions', 'impresi', 'live impressions', 'tayangan impresi'],
        'enter_room_rate_pct' => ['enter room rate', 'tap through rate', 'rasio masuk room'],
        'unique_viewers' => ['penonton unik', 'unique viewers', 'unique visitors', 'uv', 'room users'],
        'viewers_total' => ['penonton', 'total penonton', 'viewers', 'total viewers'],
        'peak_viewers' => ['puncak penonton', 'peak viewers', 'pcu', 'peak concurrent viewers', 'max concurrent viewers', 'penonton tertinggi'],
        'engaged_viewers' => ['engaged viewer', 'engaged viewers', 'penonton terlibat', 'over 1m views'],
        'avg_watch_seconds' => ['rata rata durasi tonton', 'rata rata durasi tonton detik', 'avg watch time', 'average viewing duration', 'avg viewing duration', 'rata rata waktu tonton'],
        'new_followers' => ['follower baru', 'pengikut baru', 'new followers', 'followers gained'],
        'likes_count' => ['likes', 'suka', 'jumlah suka'],
        'comments_count' => ['komentar', 'comments'],
        'comment_rate_pct' => ['comments rate', 'comment rate', 'rasio komentar'],
        'shares_count' => ['share', 'shares', 'dibagikan', 'bagikan'],
        'product_clicks' => ['klik produk', 'product clicks', 'klik keranjang', 'product click', 'klik keranjang kuning'],
        'add_to_cart_count' => ['atc', 'add to cart', 'tambah keranjang', 'masuk keranjang'],
        'ctr_pct' => ['ctr', 'click through rate', 'product click rate'],
        'click_to_order_pct' => ['click to order rate', 'ctor', 'cor', 'co', 'ctor main orders'],
        'ctor_sku_pct' => ['ctor sku orders', 'ctor sku', 'sku order ctor'],
        'orders_count' => ['pesanan', 'orders', 'sku orders', 'jumlah pesanan', 'order', 'pesanan dibuat', 'created orders', 'created sku orders'],
        'main_orders_count' => ['main orders', 'pesanan utama'],
        'buyers_count' => ['pembeli', 'pembeli unik', 'buyers', 'paying users', 'customers'],
        'units_sold' => ['unit terjual', 'items sold', 'pcs', 'terjual', 'pcs terjual', 'produk terjual', 'units sold'],
        'gmv' => ['gmv', 'direct gmv', 'omzet', 'revenue', 'gmv rp', 'sales', 'sales rp', 'penjualan'],
        'attributed_gmv' => ['attributed gmv', 'gmv teratribusi'],
        'watch_gpm' => ['watch gpm', 'gpm', 'gpm rp'],
        'aov' => ['abs', 'abs rp', 'aov', 'avg price', 'average basket size'],
        'ad_spend' => ['biaya iklan', 'ad spend', 'cost', 'biaya iklan rp', 'ads cost'],
        'notes' => ['catatan', 'notes', 'note'],
        'products' => ['sku', 'produk sku', 'sku produk', 'produk'],
    ];

    /** @var array<string, list<string>> */
    public const CONTENT_COLUMNS = [
        'title' => ['judul', 'title', 'video title', 'judul video', 'deskripsi video', 'video description', 'caption'],
        'url' => ['url', 'link', 'tautan', 'video link', 'link video'],
        'pillar' => ['pilar', 'pilar konten', 'pillar', 'kategori konten', 'jenis konten'],
        'platform' => ['platform'],
        'posted_at' => ['tanggal tayang', 'posted at', 'post time', 'tanggal', 'waktu posting', 'publish time', 'tanggal posting'],
        'views' => ['views', 'tayangan', 'penayangan', 'video views', 'jumlah tayangan'],
        'likes' => ['likes', 'suka', 'jumlah suka'],
        'comments' => ['komentar', 'comments'],
        'shares' => ['share', 'shares', 'dibagikan', 'bagikan'],
        'product_clicks' => ['klik produk', 'product clicks', 'klik keranjang', 'product click', 'klik keranjang kuning'],
        'orders_count' => ['pesanan', 'orders', 'sku orders', 'jumlah pesanan', 'order'],
        'units_sold' => ['unit terjual', 'items sold', 'pcs', 'terjual', 'pcs terjual', 'units sold'],
        'gmv' => ['gmv', 'omzet', 'revenue', 'gmv rp', 'penjualan'],
        'ad_spend' => ['biaya iklan', 'biaya boost', 'ad spend', 'cost', 'boost'],
        'notes' => ['catatan', 'notes', 'note'],
        'products' => ['sku', 'produk sku', 'sku produk', 'produk'],
    ];

    /**
     * @return array{imported: int, skipped: int, errors: list<string>}
     */
    public function import(string $type, UploadedFile $file, User $user): array
    {
        $rows = $this->readCsv($file);
        $columns = $type === 'live' ? self::LIVE_COLUMNS : self::CONTENT_COLUMNS;

        if ($rows === []) {
            return ['imported' => 0, 'skipped' => 0, 'errors' => ['File kosong atau tidak terbaca sebagai CSV.']];
        }

        $header = array_shift($rows);
        $map = $this->mapHeader($header, $columns);
        $required = $type === 'live' ? ['host_name', 'started_at'] : ['title', 'posted_at'];
        $missing = array_diff($required, array_keys($map));

        if ($missing !== []) {
            return ['imported' => 0, 'skipped' => 0, 'errors' => ['Kolom wajib tidak ditemukan: '.implode(', ', $missing).'. Gunakan template CSV dari halaman ini.']];
        }

        $isOwner = $user->canViewFinancialReports();
        $skuIndex = MasterSku::query()->get(['id', 'sku'])->keyBy(fn (MasterSku $s): string => mb_strtolower($s->sku));
        $imported = 0;
        $skipped = 0;
        $errors = [];

        foreach ($rows as $i => $raw) {
            $line = $i + 2;
            if (count(array_filter($raw, fn ($v): bool => trim((string) $v) !== '')) === 0) {
                continue;
            }

            $get = fn (string $key): string => isset($map[$key]) ? trim((string) ($raw[$map[$key]] ?? '')) : '';

            try {
                $products = $this->parseProducts($get('products'), $skuIndex);

                if ($type === 'live') {
                    $created = $this->importLiveRow($get, $user, $isOwner, $products);
                } else {
                    $created = $this->importContentRow($get, $user, $isOwner, $products);
                }

                $created ? $imported++ : $skipped++;
            } catch (Throwable $e) {
                $errors[] = "Baris {$line}: ".$e->getMessage();
                if (count($errors) >= 15) {
                    $errors[] = 'Impor dihentikan: terlalu banyak baris bermasalah.';
                    break;
                }
            }
        }

        return compact('imported', 'skipped', 'errors');
    }

    /**
     * @param  callable(string): string  $get
     * @param  array<int, array{units_sold: int}>  $products
     */
    private function importLiveRow(callable $get, User $user, bool $isOwner, array $products): bool
    {
        $host = $get('host_name');
        if ($host === '') {
            throw new \RuntimeException('nama host kosong.');
        }

        $start = $this->parseDate($get('started_at'));
        $end = $get('ended_at') !== '' ? $this->parseDate($get('ended_at')) : null;
        if ($end === null) {
            $minutes = $this->parseDurationMinutes($get('duration'));
            $end = $start->copy()->addMinutes(max(1, $minutes));
        }
        if ($end->lessThanOrEqualTo($start)) {
            throw new \RuntimeException('waktu selesai harus setelah waktu mulai.');
        }

        $exists = LiveSession::query()->where('host_name', $host)->where('started_at', $start)->exists();
        if ($exists) {
            return false;
        }

        DB::transaction(function () use ($get, $user, $isOwner, $products, $host, $start, $end): void {
            $viewsRaw = $this->parseInt($get('views_total'));
            $uniqueRaw = $this->parseInt($get('unique_viewers'));
            $viewersRaw = $this->parseInt($get('viewers_total'));
            $unique = $uniqueRaw > 0 ? $uniqueRaw : $viewersRaw;
            $views = $viewsRaw > 0 ? $viewsRaw : ($viewersRaw > 0 ? $viewersRaw : $unique);
            $viewers = $viewersRaw > 0 ? $viewersRaw : ($unique > 0 ? $unique : $views);

            $plat = mb_strtolower($get('platform'));
            $plat = str_contains($plat, 'shopee') ? 'shopee' : 'tiktok';
            $gmvVal = $isOwner ? $this->parseInt($get('gmv')) : 0;
            $ordersVal = $this->parseInt($get('orders_count'));
            $watchGpmVal = $isOwner ? $this->parseInt($get('watch_gpm')) : 0;
            if ($isOwner && $watchGpmVal === 0 && $gmvVal > 0 && $views > 0) {
                $watchGpmVal = (int) round($gmvVal / ($views / 1000));
            }
            $aovVal = $isOwner ? $this->parseInt($get('aov')) : 0;
            if ($isOwner && $aovVal === 0 && $gmvVal > 0 && $ordersVal > 0) {
                $aovVal = (int) round($gmvVal / $ordersVal);
            }
            $durMin = max(1, (int) $start->diffInMinutes($end));

            $session = LiveSession::query()->create([
                'created_by' => $user->id,
                'platform' => $plat,
                'host_name' => mb_substr($host, 0, 120),
                'title' => $get('title') !== '' ? mb_substr($get('title'), 0, 180) : null,
                'started_at' => $start,
                'ended_at' => $end,
                'views_total' => $views,
                'live_impressions' => $this->parseInt($get('live_impressions')),
                'enter_room_rate_pct' => $this->parsePercent($get('enter_room_rate_pct')),
                'unique_viewers' => $unique,
                'viewers_total' => $viewers,
                'peak_viewers' => $this->parseInt($get('peak_viewers')),
                'engaged_viewers' => $this->parseInt($get('engaged_viewers')),
                'avg_watch_seconds' => $this->parseDurationSeconds($get('avg_watch_seconds')),
                'new_followers' => $this->parseInt($get('new_followers')),
                'likes_count' => $this->parseInt($get('likes_count')),
                'comments_count' => $this->parseInt($get('comments_count')),
                'comment_rate_pct' => $this->parsePercent($get('comment_rate_pct')),
                'shares_count' => $this->parseInt($get('shares_count')),
                'product_clicks' => $this->parseInt($get('product_clicks')),
                'add_to_cart_count' => $this->parseInt($get('add_to_cart_count')),
                'ctr_pct' => $this->parsePercent($get('ctr_pct')),
                'click_to_order_pct' => $this->parsePercent($get('click_to_order_pct')),
                'ctor_sku_pct' => $this->parsePercent($get('ctor_sku_pct')),
                'orders_count' => $ordersVal,
                'main_orders_count' => $this->parseInt($get('main_orders_count')) ?: $ordersVal,
                'buyers_count' => $this->parseInt($get('buyers_count')),
                'units_sold' => $this->parseInt($get('units_sold')) ?: (int) array_sum(array_column($products, 'units_sold')),
                'gmv' => $gmvVal,
                'attributed_gmv' => $isOwner ? max($gmvVal, $this->parseInt($get('attributed_gmv'))) : 0,
                'watch_gpm' => $watchGpmVal,
                'gmv_per_hour' => $isOwner && $gmvVal > 0 ? (int) round($gmvVal / ($durMin / 60)) : 0,
                'aov' => $aovVal,
                'ad_spend' => $isOwner ? $this->parseInt($get('ad_spend')) : 0,
                'notes' => $get('notes') !== '' ? $get('notes') : null,
                'source' => 'csv',
            ]);
            $session->products()->sync($products);
        });

        return true;
    }

    /**
     * @param  callable(string): string  $get
     * @param  array<int, array{units_sold: int}>  $products
     */
    private function importContentRow(callable $get, User $user, bool $isOwner, array $products): bool
    {
        $title = $get('title');
        if ($title === '') {
            throw new \RuntimeException('judul konten kosong.');
        }

        $posted = $this->parseDate($get('posted_at'));
        $url = $get('url');

        $exists = ContentPost::query()
            ->when($url !== '', fn ($q) => $q->where('url', $url), fn ($q) => $q->where('title', $title)->where('posted_at', $posted))
            ->exists();
        if ($exists) {
            return false;
        }

        $pillar = $this->resolvePillar($get('pillar'));
        $platform = mb_strtolower($get('platform'));
        $platform = in_array($platform, ['tiktok', 'instagram', 'shopee', 'youtube'], true) ? $platform : 'tiktok';

        DB::transaction(function () use ($get, $user, $isOwner, $products, $title, $posted, $url, $pillar, $platform): void {
            $post = ContentPost::query()->create([
                'created_by' => $user->id,
                'platform' => $platform,
                'title' => mb_substr($title, 0, 180),
                'url' => $url !== '' ? mb_substr($url, 0, 500) : null,
                'pillar' => $pillar,
                'posted_at' => $posted,
                'views' => $this->parseInt($get('views')),
                'likes' => $this->parseInt($get('likes')),
                'comments' => $this->parseInt($get('comments')),
                'shares' => $this->parseInt($get('shares')),
                'product_clicks' => $this->parseInt($get('product_clicks')),
                'orders_count' => $this->parseInt($get('orders_count')),
                'units_sold' => $this->parseInt($get('units_sold')) ?: (int) array_sum(array_column($products, 'units_sold')),
                'gmv' => $isOwner ? $this->parseInt($get('gmv')) : 0,
                'ad_spend' => $isOwner ? $this->parseInt($get('ad_spend')) : 0,
                'notes' => $get('notes') !== '' ? $get('notes') : null,
                'source' => 'csv',
            ]);
            $post->products()->sync($products);
        });

        return true;
    }

    /**
     * Template CSV siap pakai (header + 1 baris contoh).
     *
     * @return list<list<string>>
     */
    public function template(string $type, bool $isOwner): array
    {
        if ($type === 'live') {
            $header = ['Host', 'Judul', 'Mulai', 'Selesai', 'Views Live', 'Penonton Unik', 'Puncak Penonton', 'Rata-rata Durasi Tonton (detik)', 'Follower Baru', 'Likes', 'Komentar', 'Share', 'Klik Produk', 'Pesanan', 'Pembeli Unik', 'Unit Terjual'];
            $sample = ['Rina', 'Live Malam Sunscreen', '2026-12-04 19:00', '2026-12-04 21:00', '5400', '3200', '180', '75', '64', '1450', '128', '35', '410', '38', '34', '45'];
        } else {
            $header = ['Judul', 'URL', 'Pilar', 'Tanggal Tayang', 'Views', 'Likes', 'Komentar', 'Share', 'Klik Produk', 'Pesanan', 'Unit Terjual'];
            $sample = ['Cara pakai sunscreen yang benar', 'https://www.tiktok.com/@junso/video/123', 'edukasi', '2026-12-04 12:00', '15000', '900', '45', '30', '260', '21', '24'];
        }

        if ($isOwner) {
            $header = [...$header, 'GMV', 'Biaya Iklan'];
            $sample = [...$sample, $type === 'live' ? '4500000' : '2100000', $type === 'live' ? '500000' : '150000'];
        }

        $header = [...$header, 'SKU', 'Catatan'];
        $sample = [...$sample, 'JUNSOSS:30;JUNSOFW:15', ''];

        return [$header, $sample];
    }

    /**
     * @return list<list<string>>
     */
    private function readCsv(UploadedFile $file): array
    {
        if (strtolower($file->getClientOriginalExtension()) === 'xlsx') {
            return array_slice(SpreadsheetReader::xlsxRows((string) $file->getRealPath()), 0, 2002);
        }

        $content = (string) file_get_contents($file->getRealPath());
        $content = preg_replace('/^\xEF\xBB\xBF/', '', $content) ?? $content;

        if (str_contains(substr($content, 0, 4), "\xFF\xFE") || str_contains(substr($content, 0, 4), "\xFE\xFF")) {
            $content = (string) mb_convert_encoding($content, 'UTF-8', 'UTF-16');
        }

        $firstLine = strtok($content, "\n") ?: '';
        $delimiter = substr_count($firstLine, ';') > substr_count($firstLine, ',') ? ';' : (substr_count($firstLine, "\t") > substr_count($firstLine, ',') ? "\t" : ',');

        $rows = [];
        $handle = fopen('php://temp', 'r+');
        if ($handle === false) {
            return [];
        }
        fwrite($handle, $content);
        rewind($handle);
        while (($row = fgetcsv($handle, 0, $delimiter, '"', '\\')) !== false) {
            $rows[] = array_map(fn ($v): string => (string) $v, $row);
            if (count($rows) > 2001) {
                break; // batas aman 2.000 baris per impor
            }
        }
        fclose($handle);

        return $rows;
    }

    /**
     * @param  list<string>  $header
     * @param  array<string, list<string>>  $columns
     * @return array<string, int>
     */
    private function mapHeader(array $header, array $columns): array
    {
        $normalized = array_map(fn (string $h): string => $this->normalize($h), $header);
        $map = [];

        foreach ($columns as $field => $aliases) {
            $aliases = array_map(fn (string $a): string => $this->normalize($a), $aliases);
            foreach ($normalized as $idx => $h) {
                if (in_array($h, $aliases, true)) {
                    $map[$field] = $idx;
                    break;
                }
            }
        }

        return $map;
    }

    private function normalize(string $value): string
    {
        $value = mb_strtolower(trim($value));
        $value = preg_replace('/\(.*?\)/', ' ', $value) ?? $value;
        $value = preg_replace('/[^a-z0-9]+/', ' ', $value) ?? $value;

        return trim(preg_replace('/\s+/', ' ', $value) ?? $value);
    }

    private function parseInt(string $value): int
    {
        $value = trim($value);
        if ($value === '' || $value === '-') {
            return 0;
        }

        // "1,2K" / "3.4K" / "1.2M" (format ringkas TikTok)
        if (preg_match('/^([\d.,]+)\s*([kKmM])$/', $value, $m) === 1) {
            $num = (float) str_replace(',', '.', $m[1]);

            return (int) round($num * (strtolower($m[2]) === 'k' ? 1_000 : 1_000_000));
        }

        // Buang desimal ",00" / ".00" di akhir, lalu ambil digit saja (Rp1.234.567 → 1234567).
        $value = preg_replace('/[.,]\d{1,2}$/', '', $value) ?? $value;

        return (int) preg_replace('/\D/', '', $value);
    }

    private function parsePercent(string $value): float
    {
        $value = trim($value);
        if ($value === '' || $value === '-') {
            return 0.0;
        }
        $hasSign = str_ends_with($value, '%');
        $clean = str_replace(',', '.', preg_replace('/[^0-9.,\-]/', '', $value) ?? '');
        if ($clean === '' || ! is_numeric($clean)) {
            return 0.0;
        }
        $num = max(0.0, (float) $clean);
        if (! $hasSign && $num > 0.0 && $num <= 1.0) {
            $num *= 100.0;
        }

        return round(min(999.99, $num), 2);
    }

    private function parseDate(string $value): Carbon
    {
        $value = trim($value);
        if ($value === '') {
            throw new \RuntimeException('tanggal/waktu kosong.');
        }

        foreach (['d/m/Y H:i:s', 'd/m/Y H:i', 'd/m/Y', 'd-m-Y H:i', 'd-m-Y', 'Y/m/d H:i'] as $format) {
            try {
                $parsed = Carbon::createFromFormat($format, $value, SalesAnalyticsService::TZ);
                if ($parsed !== null && $parsed->format($format) === $value) {
                    return $format === 'd/m/Y' || $format === 'd-m-Y' ? $parsed->startOfDay()->utc() : $parsed->utc();
                }
            } catch (Throwable) {
                // coba format berikutnya
            }
        }

        try {
            return Carbon::parse($value, SalesAnalyticsService::TZ)->utc();
        } catch (Throwable) {
            throw new \RuntimeException("format tanggal \"{$value}\" tidak dikenali (pakai 2026-12-04 19:00 atau 04/12/2026 19:00).");
        }
    }

    private function parseDurationMinutes(string $value): int
    {
        $value = trim($value);
        if (preg_match('/^(\d+):(\d{2})(?::(\d{2}))?$/', $value, $m) === 1) {
            return (int) $m[1] * 60 + (int) $m[2]; // "1:30" atau "01:30:00" → 90 menit
        }
        if (preg_match('/(\d+)\s*(j|jam|h)/i', $value, $h) === 1) {
            preg_match('/(\d+)\s*(m|mnt|menit|min)/i', $value, $mm);

            return (int) $h[1] * 60 + (int) ($mm[1] ?? 0);
        }

        return $this->parseInt($value);
    }

    private function parseDurationSeconds(string $value): int
    {
        $value = trim($value);
        if (preg_match('/^(?:(\d+):)?(\d+):(\d{2})$/', $value, $m) === 1) {
            return (int) ($m[1] ?: 0) * 3600 + (int) $m[2] * 60 + (int) $m[3];
        }
        if (preg_match('/(\d+)\s*m(?:in|nt|enit)?\s*(\d+)?\s*s?/i', $value, $m) === 1 && ! ctype_digit($value)) {
            return (int) $m[1] * 60 + (int) ($m[2] ?? 0);
        }

        return $this->parseInt($value);
    }

    /**
     * "JUNSOSS:30;JUNSOFW:15" atau "JUNSOSS, JUNSOFW" → [master_sku_id => ['units_sold' => n]].
     *
     * @param  Collection<string, MasterSku>  $skuIndex
     * @return array<int, array{units_sold: int}>
     */
    private function parseProducts(string $value, $skuIndex): array
    {
        $result = [];
        foreach (preg_split('/[;|,\n]+/', $value) ?: [] as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }
            [$code, $units] = array_pad(array_map('trim', explode(':', $part, 2)), 2, '0');
            $sku = $skuIndex->get(mb_strtolower($code));
            if ($sku === null) {
                throw new \RuntimeException("SKU \"{$code}\" tidak ada di Stok Gudang.");
            }
            $result[$sku->id] = ['units_sold' => ($result[$sku->id]['units_sold'] ?? 0) + $this->parseInt($units)];
        }

        return $result;
    }

    private function resolvePillar(string $value): string
    {
        $value = $this->normalize($value);
        foreach (ContentPost::PILLARS as $pillar) {
            if ($value === $pillar['value'] || $value === $this->normalize($pillar['label']) || str_replace(' ', '_', $value) === $pillar['value']) {
                return $pillar['value'];
            }
        }

        return match (true) {
            str_contains($value, 'edukasi') => 'edukasi',
            str_contains($value, 'review') => 'review',
            str_contains($value, 'before') => 'before_after',
            str_contains($value, 'promo') || str_contains($value, 'selling') => 'promo',
            str_contains($value, 'testi') => 'testimoni',
            default => 'lainnya',
        };
    }
}
