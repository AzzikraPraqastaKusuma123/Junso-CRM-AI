<?php

namespace App\Services;

use App\Models\AffiliateForm;
use App\Models\AffiliateSubmission;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Layanan Form Builder & Database Akun Affiliate JUNSO.
 * Menyediakan template bawaan selaras formulir Pendataan Affiliate JUNSO + kolom Umur,
 * validasi ketat isian publik, dan sanitasi data.
 */
class AffiliateFormService
{
    public const FIELD_TYPES = ['text', 'textarea', 'number', 'phone', 'select', 'checkbox', 'image'];

    /** Batas SS profil TikTok per affiliate, dari formulir publik dan dari CRM digabung. */
    public const MAX_SCREENSHOTS = 6;

    /** Batas gambar untuk satu pertanyaan Gambar di formulir publik. */
    public const MAX_IMAGES_PER_FIELD = 3;

    public const SCREENSHOT_MAX_KB = 10 * 1024;

    public const SCREENSHOT_MIMES = ['jpg', 'jpeg', 'png', 'webp', 'gif', 'heic', 'heif'];

    /** Pertanyaan SS profil TikTok bawaan. Karyawan bisa mengubah judul, keterangan, wajib, dan urutannya. */
    public static function screenshotField(): array
    {
        return [
            'key' => 'tiktok_screenshot',
            'label' => 'SS profil TikTok',
            'type' => 'image',
            'placeholder' => '',
            'helper' => 'Screenshot halaman profil TikTok Kakak yang terlihat foto profil, username, dan jumlah followers. Boleh sampai 3 gambar.',
            'required' => false,
            'options' => [],
            'system_map' => null,
        ];
    }

    /**
     * Pertanyaan SS Pusat Kreator TikTok Shop. Wajib, karena angka penjualan 30 hari hanya terlihat di sana
     * dan Penyaring Affiliate AI memakainya untuk bobot penjualan terbesar.
     *
     * @return array<string, mixed>
     */
    public static function creatorScreenshotField(): array
    {
        return [
            'key' => 'tiktok_creator_screenshot',
            'label' => 'SS Pusat Kreator TikTok Shop',
            'type' => 'image',
            'placeholder' => '',
            'helper' => 'Buka TikTok, Profil, Pusat Kreator atau TikTok Shop Kreator, lalu screenshot halaman data 30 hari terakhir yang terlihat produk terjual dan GMV. Boleh sampai 3 gambar.',
            'required' => true,
            'options' => [],
            'system_map' => null,
        ];
    }

    /**
     * Tambahkan pertanyaan SS Pusat Kreator ke formulir yang belum punya, tepat setelah SS profil TikTok.
     * Hanya dijalankan saat tim menekan tombolnya. Mengembalikan jumlah formulir yang diubah.
     */
    public function addCreatorScreenshotToActiveForms(): int
    {
        $changed = 0;
        foreach (AffiliateForm::query()->where('is_active', true)->get() as $form) {
            $fields = is_array($form->fields) ? array_values($form->fields) : [];
            if (collect($fields)->contains(fn ($f): bool => ($f['key'] ?? '') === 'tiktok_creator_screenshot')) {
                continue;
            }
            $at = collect($fields)->search(fn ($f): bool => ($f['key'] ?? '') === 'tiktok_screenshot');
            if ($at === false) {
                $at = collect($fields)->search(fn ($f): bool => ($f['key'] ?? '') === 'tiktok_username');
            }
            $position = $at === false ? count($fields) : $at + 1;
            array_splice($fields, $position, 0, [self::creatorScreenshotField()]);
            $form->forceFill(['fields' => $fields])->save();
            $changed++;
        }

        return $changed;
    }

    /**
     * Simpan satu gambar SS profil TikTok untuk affiliate. Hasilnya data SS yang disimpan di kolom tiktok_screenshots.
     *
     * @return array<string, mixed>|null
     */
    public function storeScreenshot(AffiliateSubmission $submission, UploadedFile $file, ?int $userId, string $byName, string $source): ?array
    {
        $ext = strtolower($file->guessExtension() ?: $file->getClientOriginalExtension() ?: 'jpg');
        if (! in_array($ext, self::SCREENSHOT_MIMES, true)) {
            $ext = 'jpg';
        }
        $path = Storage::disk('local')->putFileAs(
            "affiliate-screenshots/{$submission->id}",
            $file,
            Str::random(32).'.'.$ext,
        );
        if (! $path) {
            return null;
        }
        $name = preg_replace('/[^\pL\pN._ -]+/u', '-', $file->getClientOriginalName()) ?: 'ss-profil-tiktok';

        return [
            'id' => Str::lower(Str::random(12)),
            'path' => $path,
            'name' => Str::limit(trim($name), 120, ''),
            'size' => (int) ($file->getSize() ?? 0),
            'source' => $source,
            'uploaded_by' => $userId,
            'uploaded_by_name' => mb_substr($byName, 0, 80),
            'uploaded_at' => now()->toIso8601String(),
        ];
    }

    public const SYSTEM_MAPS = ['full_name', 'age', 'whatsapp', 'tiktok_username', 'shopee_username', 'consent'];

    /**
     * Pastikan form utama "Pendataan JUNSO Affiliate Program" tersedia di database.
     */
    public function ensureDefaultForm(): AffiliateForm
    {
        return AffiliateForm::query()->firstOrCreate(
            ['slug' => 'affiliate-junso'],
            [
                'title' => 'Pendataan JUNSO Affiliate Program',
                'description' => 'Halo Kak! Terima kasih sudah menjadi affiliate JUNSO. Data ini kami gunakan untuk mengirim bahan konten siap pakai, mencatat performa penjualan, dan memasukkan Kakak ke program bonus dan reward affiliate. Pengisian hanya sekitar 1 menit.',
                'thank_you_message' => 'Terima kasih Kak! Data akun affiliate Kakak sudah diterima oleh tim JUNSO Official. Tim kami akan segera menghubungi lewat WhatsApp untuk pengiriman bahan konten dan info reward affiliate.',
                'is_active' => true,
                'require_access_code' => false,
                'access_code' => null,
                'fields' => self::defaultFields(),
            ]
        );
    }

    /**
     * Daftar pertanyaan awal persis sesuai formulir Pendataan Affiliate JUNSO + kolom Umur.
     *
     * @return list<array<string, mixed>>
     */
    public static function defaultFields(): array
    {
        return [
            [
                'key' => 'full_name',
                'label' => 'Nama lengkap',
                'type' => 'text',
                'placeholder' => 'Masukkan nama lengkap Kakak',
                'helper' => '',
                'required' => true,
                'options' => [],
                'system_map' => 'full_name',
            ],
            [
                'key' => 'age',
                'label' => 'Umur (tahun)',
                'type' => 'number',
                'placeholder' => 'Contoh: 24',
                'helper' => 'Usia saat ini dalam tahun',
                'required' => true,
                'options' => [],
                'system_map' => 'age',
            ],
            [
                'key' => 'whatsapp',
                'label' => 'Nomor WhatsApp',
                'type' => 'phone',
                'placeholder' => '08xxxxxxxxxx',
                'helper' => 'Pastikan aktif di WhatsApp untuk pengiriman bahan konten dan reward',
                'required' => true,
                'options' => [],
                'system_map' => 'whatsapp',
            ],
            [
                'key' => 'tiktok_username',
                'label' => 'Username akun TikTok',
                'type' => 'text',
                'placeholder' => '@namaakun',
                'helper' => 'Contoh: @namaakun — tulis "belum ada" jika belum punya',
                'required' => true,
                'options' => [],
                'system_map' => 'tiktok_username',
            ],
            self::screenshotField(),
            [
                'key' => 'shopee_username',
                'label' => 'Username akun Shopee',
                'type' => 'text',
                'placeholder' => 'nama_akun_shopee',
                'helper' => 'Tulis "belum ada" jika belum punya',
                'required' => true,
                'options' => [],
                'system_map' => 'shopee_username',
            ],
            [
                'key' => 'consent',
                'label' => 'Persetujuan penggunaan data',
                'type' => 'checkbox',
                'placeholder' => '',
                'helper' => '',
                'required' => true,
                'options' => ['Saya setuju data ini digunakan oleh JUNSO untuk keperluan program affiliate'],
                'system_map' => 'consent',
            ],
        ];
    }

    /**
     * Bersihkan dan normalkan struktur pertanyaan dari Form Builder dashboard.
     *
     * @param  array<int, array<string, mixed>>  $rawFields
     * @return list<array<string, mixed>>
     */
    public function sanitizeFields(array $rawFields): array
    {
        $usedKeys = [];
        $out = [];

        foreach ($rawFields as $idx => $f) {
            $label = trim((string) ($f['label'] ?? ''));
            if ($label === '') {
                continue;
            }

            $type = (string) ($f['type'] ?? 'text');
            if (! in_array($type, self::FIELD_TYPES, true)) {
                $type = 'text';
            }

            $rawKey = trim((string) ($f['key'] ?? ''));
            $key = $rawKey !== ''
                ? Str::slug($rawKey, '_')
                : Str::slug($label, '_');
            $key = mb_substr($key !== '' ? $key : 'pertanyaan_'.($idx + 1), 0, 50);

            $baseKey = $key;
            $suffix = 2;
            while (in_array($key, $usedKeys, true)) {
                $key = mb_substr($baseKey, 0, 44).'_'.$suffix;
                $suffix++;
            }
            $usedKeys[] = $key;

            $optionsRaw = $f['options'] ?? [];
            if (is_string($optionsRaw)) {
                $optionsRaw = preg_split('/\r\n|\r|\n/', $optionsRaw) ?: [];
            }
            $options = array_values(array_filter(
                array_map(fn ($o): string => mb_substr(trim((string) $o), 0, 200), is_array($optionsRaw) ? $optionsRaw : []),
                fn (string $o): bool => $o !== ''
            ));

            if ($type === 'checkbox' && $options === []) {
                $options = ['Ya, saya setuju'];
            }

            $sysMap = isset($f['system_map']) && in_array((string) $f['system_map'], self::SYSTEM_MAPS, true)
                ? (string) $f['system_map']
                : null;

            $out[] = [
                'key' => $key,
                'label' => mb_substr($label, 0, 180),
                'type' => $type,
                'placeholder' => mb_substr(trim((string) ($f['placeholder'] ?? '')), 0, 150),
                'helper' => mb_substr(trim((string) ($f['helper'] ?? '')), 0, 220),
                'required' => (bool) ($f['required'] ?? false),
                'options' => $options,
                'system_map' => $sysMap,
            ];
        }

        return $out;
    }

    /**
     * Normalkan nomor WhatsApp Indonesia ke format digit `62...` untuk 1-klik wa.me.
     */
    public function normalizeWhatsapp(?string $phone): ?string
    {
        if ($phone === null || trim($phone) === '') {
            return null;
        }
        $digits = preg_replace('/\D+/', '', $phone) ?? '';
        if ($digits === '' || strlen($digits) < 8) {
            return null;
        }
        if (str_starts_with($digits, '0')) {
            return '62'.substr($digits, 1);
        }
        if (! str_starts_with($digits, '62')) {
            return '62'.$digits;
        }

        return $digits;
    }

    /**
     * Bangun struktur atribut `AffiliateSubmission` dari jawaban form dinamis.
     *
     * @param  array<string, mixed>  $answers
     * @return array<string, mixed>
     */
    public function extractStructuredColumns(AffiliateForm $form, array $answers): array
    {
        $fields = is_array($form->fields) ? $form->fields : [];
        $mapped = [
            'full_name' => null,
            'age' => null,
            'whatsapp' => null,
            'tiktok_username' => null,
            'shopee_username' => null,
            'consent_agreed' => false,
        ];

        foreach ($fields as $field) {
            $key = (string) ($field['key'] ?? '');
            $sys = (string) ($field['system_map'] ?? '');
            // Pertanyaan Gambar disimpan sebagai SS, bukan kolom data.
            if ($key === '' || ($field['type'] ?? '') === 'image' || ! array_key_exists($key, $answers)) {
                continue;
            }
            $val = $answers[$key];

            if ($sys === 'full_name' || ($mapped['full_name'] === null && $key === 'full_name')) {
                $mapped['full_name'] = trim((string) $val);
            } elseif ($sys === 'age' || ($mapped['age'] === null && in_array($key, ['age', 'umur'], true))) {
                $num = (int) $val;
                $mapped['age'] = $num > 0 ? min(120, $num) : null;
            } elseif ($sys === 'whatsapp' || ($mapped['whatsapp'] === null && in_array($key, ['whatsapp', 'nomor_whatsapp'], true))) {
                $mapped['whatsapp'] = trim((string) $val);
            } elseif ($sys === 'tiktok_username' || ($mapped['tiktok_username'] === null && str_contains($key, 'tiktok'))) {
                $mapped['tiktok_username'] = trim((string) $val);
            } elseif ($sys === 'shopee_username' || ($mapped['shopee_username'] === null && str_contains($key, 'shopee'))) {
                $mapped['shopee_username'] = trim((string) $val);
            } elseif ($sys === 'consent' || $field['type'] === 'checkbox') {
                $mapped['consent_agreed'] = is_array($val) ? count($val) > 0 : filter_var($val, FILTER_VALIDATE_BOOL);
            }
        }

        $name = trim((string) ($mapped['full_name'] ?? ''));
        if ($name === '') {
            foreach ($answers as $v) {
                if (is_string($v) && trim($v) !== '') {
                    $name = trim($v);
                    break;
                }
            }
        }

        return [
            'full_name' => mb_substr($name !== '' ? $name : 'Anggota Affiliate', 0, 150),
            'age' => $mapped['age'],
            'whatsapp' => $mapped['whatsapp'] !== null && $mapped['whatsapp'] !== '' ? mb_substr($mapped['whatsapp'], 0, 40) : null,
            'whatsapp_normalized' => $this->normalizeWhatsapp($mapped['whatsapp']),
            'tiktok_username' => $mapped['tiktok_username'] !== null && $mapped['tiktok_username'] !== '' ? mb_substr($mapped['tiktok_username'], 0, 100) : null,
            'shopee_username' => $mapped['shopee_username'] !== null && $mapped['shopee_username'] !== '' ? mb_substr($mapped['shopee_username'], 0, 100) : null,
            'consent_agreed' => (bool) $mapped['consent_agreed'],
        ];
    }

    /**
     * Format baris submission untuk UI CRM (aman dibaca Karyawan maupun Owner —
     * angka GMV hanya dikirim bila `$canViewFinancials === true`).
     *
     * @return array<string, mixed>
     */
    public function formatSubmission(AffiliateSubmission $sub, bool $canViewFinancials = false): array
    {
        return [
            'id' => $sub->id,
            'reference_code' => $sub->reference_code,
            'affiliate_form_id' => $sub->affiliate_form_id,
            'form_title' => $sub->form?->title ?? 'Formulir Affiliate',
            'form_slug' => $sub->form?->slug ?? '',
            'full_name' => $sub->full_name,
            'age' => $sub->age,
            'whatsapp' => $sub->whatsapp,
            'whatsapp_normalized' => $sub->whatsapp_normalized,
            'wa_url' => $sub->whatsappUrl(),
            'tiktok_username' => $sub->tiktok_username,
            'tiktok_url' => $sub->tiktokProfileUrl(),
            'tiktok_verify_status' => (string) ($sub->tiktok_verify_status ?: 'pending'),
            'tiktok_verify_label' => $sub->verifyStatusLabel(),
            'tiktok_nickname' => $sub->tiktok_nickname,
            'tiktok_avatar_url' => $sub->tiktok_avatar_url,
            'tiktok_creator_level' => $sub->tiktok_creator_level,
            'tiktok_followers' => $sub->tiktok_followers,
            'tiktok_avg_video_views' => $sub->tiktok_avg_video_views,
            'tiktok_avg_live_views' => $sub->tiktok_avg_live_views,
            'tiktok_creator_gmv' => $canViewFinancials ? $sub->tiktok_creator_gmv : null,
            'tiktok_verify_note' => $sub->tiktok_verify_note,
            'tiktok_verified_at' => $sub->tiktok_verified_at?->toIso8601String(),
            'tiktok_screenshots' => collect(is_array($sub->tiktok_screenshots) ? $sub->tiktok_screenshots : [])
                ->filter(fn ($shot): bool => is_array($shot) && isset($shot['id']))
                ->map(fn (array $shot): array => [
                    'id' => (string) $shot['id'],
                    'name' => (string) ($shot['name'] ?? 'SS profil TikTok'),
                    'url' => "/affiliates/submissions/{$sub->id}/screenshots/{$shot['id']}",
                    'uploaded_by' => $shot['uploaded_by_name'] ?? null,
                    'source' => $shot['source'] ?? 'crm',
                    'uploaded_at' => $shot['uploaded_at'] ?? null,
                ])
                ->values()
                ->all(),
            'shopee_username' => $sub->shopee_username,
            'consent_agreed' => $sub->consent_agreed,
            'answers' => is_array($sub->answers) ? $sub->answers : [],
            'status' => $sub->status,
            'status_label' => AffiliateSubmission::STATUSES[$sub->status] ?? $sub->status,
            'internal_notes' => $sub->internal_notes,
            'submitted_at' => $sub->submitted_at?->toIso8601String(),
            'updated_at' => $sub->updated_at?->toIso8601String(),
            'updated_by_name' => $sub->relationLoaded('editor') ? $sub->editor?->name : null,
        ];
    }
}
