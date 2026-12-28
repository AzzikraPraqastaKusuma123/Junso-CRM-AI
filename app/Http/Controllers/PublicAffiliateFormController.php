<?php

namespace App\Http\Controllers;

use App\Models\AffiliateForm;
use App\Models\AffiliateSubmission;
use App\Services\ActivityService;
use App\Services\AffiliateFormService;
use App\Services\TikTokAffiliateSyncService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Halaman publik terisolasi penuh untuk pengisian data anggota Affiliate JUNSO (`/f/{slug}`).
 * Tidak terhubung ke halaman login maupun dashboard CRM dan dilengkapi anti-spam + kode akses opsional.
 */
class PublicAffiliateFormController extends Controller
{
    public function show(string $slug, AffiliateFormService $service): Response
    {
        if ($slug === 'affiliate-junso') {
            $service->ensureDefaultForm();
        }

        $form = AffiliateForm::query()->where('slug', $slug)->firstOrFail();

        // Nonce sekali pakai: hanya script resmi di halaman ini yang boleh berjalan.
        $nonce = Str::random(32);

        return response()
            ->view('public-affiliate-form', [
                'form' => $form,
                'cspNonce' => $nonce,
            ])
            ->header('X-Robots-Tag', 'noindex, nofollow, noarchive')
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0')
            ->header('Content-Security-Policy', self::contentSecurityPolicy($nonce));
    }

    /**
     * CSP ketat khusus form publik: tidak bisa dibingkai situs lain, tidak memuat script luar,
     * dan data hanya boleh dikirim ke server JUNSO sendiri.
     */
    public static function contentSecurityPolicy(string $nonce): string
    {
        $dev = app()->environment('local') && is_file(public_path('hot')) ? ' http://localhost:* http://127.0.0.1:* ws://localhost:* ws://127.0.0.1:*' : '';

        return implode('; ', [
            "default-src 'self'",
            "script-src 'self' 'nonce-{$nonce}'{$dev}",
            "style-src 'self' 'unsafe-inline' https://fonts.bunny.net{$dev}",
            "font-src 'self' https://fonts.bunny.net data:",
            // blob: untuk pratinjau gambar yang dipilih sebelum dikirim.
            "img-src 'self' data: blob:",
            "connect-src 'self'{$dev}",
            "form-action 'self'",
            "frame-ancestors 'none'",
            "base-uri 'none'",
            "object-src 'none'",
        ]);
    }

    /**
     * Simpan gambar dari formulir ke SS profil TikTok affiliate, sampai batas per affiliate.
     * Jawaban pertanyaan Gambar dicatat sebagai jumlah gambarnya.
     *
     * @param  array<string, list<UploadedFile>>  $imageFiles
     */
    private function attachImages(AffiliateSubmission $submission, array $imageFiles, AffiliateFormService $service): void
    {
        if ($imageFiles === [] || collect($imageFiles)->flatten()->isEmpty()) {
            return;
        }
        $shots = is_array($submission->tiktok_screenshots) ? $submission->tiktok_screenshots : [];
        $answers = is_array($submission->answers) ? $submission->answers : [];
        $byName = 'Pendaftar: '.$submission->full_name;

        foreach ($imageFiles as $key => $files) {
            $saved = 0;
            foreach ($files as $file) {
                if (count($shots) >= AffiliateFormService::MAX_SCREENSHOTS) {
                    break 2;
                }
                $entry = $service->storeScreenshot($submission, $file, null, $byName, 'form');
                if ($entry !== null) {
                    $entry['field'] = $key;
                    $shots[] = $entry;
                    $saved++;
                }
            }
            if ($saved > 0) {
                $answers[$key] = "{$saved} gambar";
            }
        }

        $submission->forceFill(['tiktok_screenshots' => $shots, 'answers' => $answers])->save();
    }

    public function submit(
        Request $request,
        string $slug,
        AffiliateFormService $service,
        TikTokAffiliateSyncService $affiliateSync,
    ): RedirectResponse {
        $form = AffiliateForm::query()->where('slug', $slug)->firstOrFail();

        if (! $form->is_active) {
            return back()->with('error', 'Maaf, formulir pendaftaran ini sedang ditutup sementara oleh tim JUNSO.');
        }

        // Honeypot anti-bot: jika kolom jebakan tersembunyi terisi, tolak diam-diam tanpa simpan spam.
        if (trim((string) $request->input('website_url', '')) !== '') {
            return back()->with('success', $form->thank_you_message ?: 'Terima kasih! Data Kakak berhasil dikirim.');
        }

        // Verifikasi Kode Undangan Khusus Anggota Affiliate (bila diaktifkan Owner/Admin).
        if ($form->require_access_code && trim((string) $form->access_code) !== '') {
            $provided = strtolower(trim((string) $request->input('access_code', '')));
            $expected = strtolower(trim((string) $form->access_code));
            if ($provided === '' || ! hash_equals($expected, $provided)) {
                return back()
                    ->withErrors(['access_code' => 'Kode undangan anggota affiliate tidak valid. Hubungi tim JUNSO untuk kode resmi.'])
                    ->withInput($request->except('access_code'));
            }
        }

        $fields = is_array($form->fields) ? $form->fields : [];
        $rules = [];
        $messages = [];

        foreach ($fields as $field) {
            $key = (string) ($field['key'] ?? '');
            if ($key === '') {
                continue;
            }
            $label = (string) ($field['label'] ?? $key);
            $type = (string) ($field['type'] ?? 'text');
            $required = (bool) ($field['required'] ?? false);
            $fieldPath = 'answers.'.$key;

            if ($type === 'image') {
                // Gambar dikirim lewat files[key][], terpisah dari jawaban teks.
                $filePath = 'files.'.$key;
                $rules[$filePath] = [$required ? 'required' : 'nullable', 'array', 'max:'.AffiliateFormService::MAX_IMAGES_PER_FIELD];
                $rules[$filePath.'.*'] = ['file', 'mimes:'.implode(',', AffiliateFormService::SCREENSHOT_MIMES), 'max:'.AffiliateFormService::SCREENSHOT_MAX_KB];
                $messages[$filePath.'.required'] = "Kolom \"{$label}\" wajib diunggah.";
                $messages[$filePath.'.max'] = "Kolom \"{$label}\" maksimal ".AffiliateFormService::MAX_IMAGES_PER_FIELD.' gambar.';
                $messages[$filePath.'.*.mimes'] = "Kolom \"{$label}\" harus berupa gambar JPG, PNG, WEBP, atau HEIC.";
                $messages[$filePath.'.*.max'] = "Ukuran satu gambar pada \"{$label}\" maksimal ".(AffiliateFormService::SCREENSHOT_MAX_KB / 1024).' MB.';
                $messages[$filePath.'.*.uploaded'] = "Gambar pada \"{$label}\" gagal terunggah. Coba gambar yang lebih kecil.";
                $messages[$filePath.'.*.file'] = "Gambar pada \"{$label}\" gagal terunggah. Coba pilih ulang.";
            } elseif ($type === 'checkbox') {
                $rules[$fieldPath] = $required ? ['accepted'] : ['nullable', 'boolean'];
                $messages[$fieldPath.'.accepted'] = "Kolom \"{$label}\" wajib dicentang.";
            } elseif ($type === 'number') {
                $isAge = (($field['system_map'] ?? null) === 'age') || in_array($key, ['age', 'umur'], true);
                $rules[$fieldPath] = [
                    $required ? 'required' : 'nullable',
                    'integer',
                    $isAge ? 'min:12' : 'min:0',
                    $isAge ? 'max:100' : 'max:999999999',
                ];
                $messages[$fieldPath.'.required'] = "Kolom \"{$label}\" wajib diisi.";
                $messages[$fieldPath.'.integer'] = "Kolom \"{$label}\" harus berupa angka.";
            } elseif ($type === 'select') {
                $options = is_array($field['options'] ?? null) ? $field['options'] : [];
                $rules[$fieldPath] = array_values(array_filter([
                    $required ? 'required' : 'nullable',
                    'string',
                    'max:200',
                    $options !== [] ? 'in:'.implode(',', array_map(fn ($o) => str_replace(',', '', (string) $o), $options)) : null,
                ]));
                $messages[$fieldPath.'.required'] = "Silakan pilih salah satu opsi pada \"{$label}\".";
            } elseif ($type === 'textarea') {
                $rules[$fieldPath] = [$required ? 'required' : 'nullable', 'string', 'max:1500'];
                $messages[$fieldPath.'.required'] = "Kolom \"{$label}\" wajib diisi.";
            } else {
                $rules[$fieldPath] = [$required ? 'required' : 'nullable', 'string', 'max:200'];
                $messages[$fieldPath.'.required'] = "Kolom \"{$label}\" wajib diisi.";
            }
        }

        $validated = $request->validate($rules, $messages);
        $rawAnswers = is_array($validated['answers'] ?? null) ? $validated['answers'] : [];

        // Simpan hanya jawaban milik field resmi form ini agar payload bersih dari field injeksi.
        $cleanAnswers = [];
        foreach ($fields as $field) {
            $key = (string) ($field['key'] ?? '');
            if ($key === '' || ($field['type'] ?? '') === 'image' || ! array_key_exists($key, $rawAnswers)) {
                continue;
            }
            $val = $rawAnswers[$key];
            if (($field['type'] ?? '') === 'checkbox') {
                $cleanAnswers[$key] = filter_var($val, FILTER_VALIDATE_BOOL);
            } elseif (($field['type'] ?? '') === 'number') {
                $cleanAnswers[$key] = $val !== null && $val !== '' ? (int) $val : null;
            } else {
                $cleanAnswers[$key] = is_string($val) ? trim($val) : $val;
            }
        }

        $structured = $service->extractStructuredColumns($form, $cleanAnswers);

        // Gambar dari semua pertanyaan Gambar, per pertanyaan dengan jumlahnya.
        $imageFiles = [];
        foreach ($fields as $field) {
            $key = (string) ($field['key'] ?? '');
            if ($key === '' || ($field['type'] ?? '') !== 'image') {
                continue;
            }
            $picked = array_values(array_filter((array) $request->file("files.{$key}", [])));
            $imageFiles[$key] = array_slice($picked, 0, AffiliateFormService::MAX_IMAGES_PER_FIELD);
        }

        // Kirim ganda (dobel klik / tekan kirim ulang) untuk akun yang sama dalam 24 jam: jangan buat data kembar.
        $duplicate = AffiliateSubmission::query()
            ->where('affiliate_form_id', $form->id)
            ->where('submitted_at', '>=', now()->subDay())
            ->when(
                filled($structured['whatsapp_normalized'] ?? null),
                fn ($q) => $q->where('whatsapp_normalized', $structured['whatsapp_normalized']),
                fn ($q) => $q->where('submitted_ip', $request->ip())->where('full_name', $structured['full_name'] ?? ''),
            )
            ->where('tiktok_username', $structured['tiktok_username'] ?? null)
            ->first();
        if ($duplicate !== null) {
            // Kirim ulang dengan SS baru: tambahkan ke data yang sudah ada, tanpa data kembar.
            $this->attachImages($duplicate, $imageFiles, $service);

            return back()
                ->with('success', 'Data akun ini sudah kami terima sebelumnya, tidak perlu dikirim ulang.')
                ->with('reference_code', $duplicate->reference_code);
        }

        $submission = AffiliateSubmission::query()->create([
            'affiliate_form_id' => $form->id,
            ...$structured,
            'answers' => $cleanAnswers,
            'status' => 'baru',
            'submitted_ip' => $request->ip(),
            'submitted_at' => now(),
        ]);

        $this->attachImages($submission, $imageFiles, $service);

        // Otomatis tautkan transaksi TikTok Affiliate yang sudah ada bila username TikTok cocok.
        $affiliateSync->relinkSubmission($submission);

        // Kirim notifikasi ke tim CRM dan aplikasi HP saat ada pendaftar affiliate baru.
        $who = trim((string) ($submission->full_name ?: 'Kreator baru'));
        $handle = trim((string) ($submission->tiktok_username ?? ''));
        $handleText = $handle !== '' ? ' (@'.ltrim($handle, '@').')' : '';
        app(ActivityService::class)->record(
            actor: null,
            module: 'Affiliate',
            message: "Pendaftar affiliate baru: {$who}{$handleText} lewat {$form->title}.",
            publicMessage: "Pendaftar affiliate baru: {$who}{$handleText} lewat {$form->title}.",
            link: '/affiliates',
            action: 'affiliates.submissions.incoming',
        );

        // Cek otomatis akun TikTok (validitas, followers, viewers) jika Creator Marketplace aktif.
        if (! app()->runningUnitTests() && ! $affiliateSync->statusSummary()['marketplace_scope_missing']) {
            try {
                $affiliateSync->verifySubmissionCreator($submission, true);
            } catch (Throwable) {
                // Jangan blokir pengiriman form bila API TikTok sedang lambat; scheduler akan memverifikasi ulang.
            }
        }

        return back()
            ->with('success', $form->thank_you_message ?: 'Terima kasih! Data akun affiliate Kakak berhasil disimpan.')
            ->with('reference_code', $submission->reference_code);
    }
}
