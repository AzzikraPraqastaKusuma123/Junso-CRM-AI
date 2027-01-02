<?php

namespace App\Services\Attendance;

use App\Models\AttendanceLocation;
use App\Services\Assistant\GeminiAssistant;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * Pemeriksa foto absen dengan Gemini Vision: wajah terlihat, penanda kantor seperti Logo Lion Parcel
 * terlihat, tulisan wajib seperti plang "PT Bangun Prima Makmur" terbaca, dan bukan foto ulang dari layar atau kertas.
 * Kecocokan tulisan diputuskan server dari teks yang dibaca AI, tidak hanya dari jawaban ya atau tidak AI. Satu panggilan hemat per absen masuk.
 * Mode presisi: tulisan harus terbaca lengkap dengan urutan yang sama, dan foto dibandingkan dengan sampai delapan foto patokan kantor.
 * Lokasi boleh punya pengenal kedua, misalnya depan ruko: LION PARCEL PERMATA KOTA, nomor telepon, dan R-9, sah bila minimal 2 terbaca persis.
 * Bila AI mati, kuota habis, atau jaringan gangguan, hasilnya "unavailable" dan absen masuk antrean review,
 * jadi karyawan tidak dirugikan.
 */
class AttendancePhotoAiService
{
    public const VERIFIED = 'verified';

    public const NEEDS_REVIEW = 'needs_review';

    public const REJECTED = 'rejected';

    public const UNAVAILABLE = 'manual_fallback';

    public function __construct(
        private readonly GeminiAssistant $gemini,
        private readonly AttendanceSettings $settings,
    ) {}

    public function available(): bool
    {
        return $this->gemini->isConfigured() && $this->gemini->provider() === 'gemini';
    }

    /**
     * Bila ada foto acuan wajah, AI juga menilai apakah orangnya sama. Bila ada tantangan gerakan, AI menilai apakah gerakannya terlihat.
     *
     * @return array{status: string, score: ?int, logo: ?bool, face: ?bool, spoof: ?bool, text_read: ?string, text_match: ?bool, photo_match: ?bool, face_same: ?bool, gesture: ?bool, summary: string, raw: ?array<string, mixed>}
     */
    public function analyze(string $photoPath, ?AttendanceLocation $location, ?int $userId = null, ?string $facePath = null, ?string $challenge = null): array
    {
        $marker = trim((string) ($location?->required_visual_marker ?: 'Logo Lion Parcel'));
        $requiredText = trim((string) ($location?->required_text ?? ''));
        $altParts = $location?->altParts() ?? [];
        $altMin = $location?->altMin() ?? 0;
        if (! $this->available()) {
            return $this->unavailable('AI foto belum diatur atau bukan Google Gemini, jadi foto dicek manual oleh Owner atau Admin.');
        }

        $disk = Storage::disk('local');
        $s = $this->settings->all();
        $parts = [];
        $refCount = 0;
        foreach ($location?->referencePaths() ?? [] as $ref) {
            if ($disk->exists($ref)) {
                $parts[] = $this->inlineImagePart($disk, $ref);
                $refCount++;
            }
        }
        $hasReference = $refCount > 0;
        if (! $disk->exists($photoPath)) {
            return $this->unavailable('File foto tidak terbaca, jadi foto dicek manual.');
        }
        $hasFace = $facePath !== null && $facePath !== '' && $disk->exists($facePath);
        if ($hasFace) {
            $parts[] = $this->inlineImagePart($disk, $facePath);
        }
        $challenge = $challenge !== null && trim($challenge) !== '' ? trim($challenge) : null;
        $parts[] = $this->inlineImagePart($disk, $photoPath);

        $schema = [
            'type' => 'OBJECT',
            'properties' => [
                'logo_detected' => ['type' => 'BOOLEAN'],
                'face_detected' => ['type' => 'BOOLEAN'],
                'spoof_suspected' => ['type' => 'BOOLEAN'],
                'location_match_score' => ['type' => 'INTEGER'],
                'text_read' => ['type' => 'STRING'],
                'alasan' => ['type' => 'STRING'],
            ],
            'required' => ['logo_detected', 'face_detected', 'spoof_suspected', 'location_match_score', 'text_read', 'alasan'],
        ];
        if ($hasFace) {
            $schema['properties']['same_person'] = ['type' => 'BOOLEAN'];
            $schema['required'][] = 'same_person';
        }
        if ($challenge !== null) {
            $schema['properties']['gesture_done'] = ['type' => 'BOOLEAN'];
            $schema['required'][] = 'gesture_done';
        }

        $system = 'Kamu pemeriksa foto absensi kantor. Nilai foto apa adanya dan jangan menebak. '
            .'Jangan menilai penampilan, fisik, atau pribadi orangnya. Jawab dalam bahasa Indonesia yang singkat.';
        $prompt = ($hasReference
            ? ($refCount > 1
                ? "Gambar 1 sampai {$refCount} adalah foto patokan pintu, tulisan, dan {$marker} di kantor".($altParts !== [] ? ', termasuk depan ruko' : '').". Gambar terakhir adalah foto absen karyawan.\n"
                : "Gambar pertama adalah foto patokan {$marker} di kantor. Gambar terakhir adalah foto absen karyawan.\n")
            : "Gambar ini adalah foto absen karyawan. Tidak ada foto patokan, jadi nilai dari penanda {$marker} saja.\n")
            .($hasFace ? 'Gambar sebelum gambar terakhir adalah foto acuan wajah karyawan pemilik akun ini, bukan foto patokan kantor.'."\n" : '')
            ."Isi:\n"
            ."- logo_detected: true bila {$marker} benar-benar terlihat jelas di foto absen, termasuk tulisan atau ciri visualnya.\n"
            ."- face_detected: true bila ada wajah manusia asli yang jelas menghadap kamera, tidak gelap dan tidak buram.\n"
            ."- spoof_suspected: true bila foto absen tampak difoto ulang dari layar HP, monitor, atau kertas cetak, misalnya ada bingkai layar, pantulan, pola piksel, atau tepi kertas.\n"
            .($hasReference
                ? '- location_match_score: 0 sampai 100, seberapa yakin foto absen memotret tempat yang sama persis dengan salah satu foto patokan: pintu, stiker tulisan, spanduk, logo, warna, dan susunan yang sama. '
                    .'Foto absen berupa selfie biasanya hanya memperlihatkan sebagian tempat di belakang orangnya, misalnya sebagian spanduk, pintu kaca, atau nomor ruko, dan sudutnya dari bawah atau samping. Beri nilai tinggi bila bagian yang terlihat jelas sama dengan bagian itu di foto patokan. Beri di bawah 50 bila tempatnya hanya mirip atau tidak terlihat jelas.'."\n"
                : "- location_match_score: 0 sampai 100, seberapa yakin latar foto absen adalah kantor yang sama dan {$marker} terlihat.\n")
            .'- text_read: salin persis semua tulisan plang, papan nama, stiker pintu, nomor telepon, nomor ruko, atau spanduk fisik yang benar-benar terlihat jelas di latar foto absen, paling banyak 300 huruf. '
            .'Tulisan bisa berupa stiker di pintu kaca buram yang memantulkan cahaya, tetap baca huruf demi huruf bila jelas. Isi kosong bila tidak ada tulisan yang terbaca. DILARANG menebak atau melengkapi huruf yang tidak terlihat.'
            .($altParts !== [] ? ' Pada spanduk toko, baca juga baris kecil paling bawah yang biasanya berisi nama cabang dan nomor telepon, serta nomor ruko yang tertempel di atas pintu. Salin nomor telepon lengkap dengan tanda + bila ada.' : '')."\n"
            ."- catatan_stempel: bagian bawah foto dapat memuat bilah stempel resmi sistem berisi jam WIB, hari/tanggal, koordinat GPS, alamat, dan peta mini zona. ABAIKAN seluruh teks dan gambar di dalam bilah stempel tersebut saat menilai logo_detected, spoof_suspected, dan text_read; nilai hanya objek fisik nyata pada foto.\n"
            .($hasFace ? '- same_person: true bila wajah di foto absen jelas orang yang sama dengan foto acuan wajah, dilihat dari ciri wajah seperti bentuk mata, hidung, alis, dan garis wajah. Abaikan perbedaan rambut, kacamata, pakaian, cahaya, dan sudut. Isi false bila orangnya berbeda atau wajah tidak cukup jelas untuk dibandingkan.'."\n" : '')
            .($challenge !== null ? '- gesture_done: true bila orang di foto absen benar-benar melakukan gerakan ini: "'.$challenge.'". Isi false bila gerakannya tidak terlihat atau berbeda.'."\n" : '')
            .'- alasan: satu kalimat untuk Owner, misalnya bagian mana yang kurang jelas.';

        try {
            $data = $this->gemini->structured($system, $prompt, $schema, 'attendance.photo_check', 1024, null, $userId, $parts)['data'] ?? null;
        } catch (RuntimeException $e) {
            return $this->unavailable('AI foto sedang tidak tersedia: '.mb_substr($e->getMessage(), 0, 160));
        } catch (Throwable) {
            return $this->unavailable('AI foto sedang gangguan, jadi foto dicek manual.');
        }
        if (! is_array($data)) {
            return $this->unavailable('Jawaban AI tidak terbaca, jadi foto dicek manual.');
        }

        $score = max(0, min(100, (int) ($data['location_match_score'] ?? 0)));
        $logo = (bool) ($data['logo_detected'] ?? false);
        $face = (bool) ($data['face_detected'] ?? false);
        $spoof = (bool) ($data['spoof_suspected'] ?? false);
        $summary = mb_substr(trim((string) ($data['alasan'] ?? '')), 0, 400);
        $textRead = mb_substr(trim((string) ($data['text_read'] ?? '')), 0, 320);
        $strict = (bool) $s['ai_strict'];
        $mainMatch = $requiredText !== '' ? self::textMatches($requiredText, $textRead, $strict) : null;
        $alt = $altParts !== [] ? self::altMatches($altParts, $altMin, $textRead, $strict) : null;
        // Lokasi yang hanya punya tanda depan ruko tanpa tulisan utama tetap dicek dari tanda itu.
        $textMatch = $mainMatch === null && $alt === null ? null : ($mainMatch === true || ($alt['ok'] ?? false));
        $markerUsed = match (true) {
            $mainMatch === true => 'utama',
            ($alt['ok'] ?? false) === true => 'kedua',
            default => null,
        };
        $photoMatch = $hasReference ? $score >= (int) $s['photo_match_min'] : null;
        $faceSame = $hasFace && array_key_exists('same_person', $data) ? (bool) $data['same_person'] : null;
        $gesture = $challenge !== null && array_key_exists('gesture_done', $data) ? (bool) $data['gesture_done'] : null;

        return [
            'status' => $this->decide($score, $logo, $face, $spoof, $textMatch),
            'score' => $score,
            'logo' => $logo,
            'face' => $face,
            'spoof' => $spoof,
            'text_read' => $textRead !== '' ? $textRead : null,
            'text_match' => $textMatch,
            'photo_match' => $photoMatch,
            'face_same' => $faceSame,
            'gesture' => $gesture,
            'summary' => $summary !== '' ? $summary : 'AI tidak memberi alasan.',
            'raw' => ['logo_detected' => $logo, 'face_detected' => $face, 'spoof_suspected' => $spoof, 'location_match_score' => $score, 'marker' => $marker, 'reference' => $hasReference,
                'required_text' => $requiredText !== '' ? $requiredText : null, 'text_read' => $textRead !== '' ? $textRead : null, 'text_match' => $textMatch,
                'main_match' => $mainMatch, 'marker_used' => $markerUsed, 'alt_texts' => $altParts !== [] ? $altParts : null, 'alt_min' => $altParts !== [] ? $altMin : null, 'alt_found' => $alt['found'] ?? null,
                'reference_count' => $refCount, 'photo_match' => $photoMatch, 'photo_match_min' => (int) $s['photo_match_min'], 'strict' => $strict,
                'face_reference' => $hasFace, 'face_same' => $faceSame, 'challenge' => $challenge, 'gesture_done' => $gesture],
        ];
    }

    /**
     * Keputusan tiga tingkat dari angka AI, dengan ambang yang diatur Administrator.
     * Bila lokasi punya tulisan wajib, penanda lolos bila logo atau tulisan terlihat, atau keduanya bila aturannya "all".
     */
    public function decide(int $score, bool $logo, bool $face, bool $spoof, ?bool $textMatch = null): string
    {
        $s = $this->settings->all();
        $spoofCounts = $spoof && $s['anti_spoof'];
        $markerOk = match (true) {
            $textMatch === null => $logo,
            $s['marker_rule'] === 'all' => $logo && $textMatch,
            default => $logo || $textMatch,
        };

        if ($score < $s['ai_review_score'] || ! $face || ! $markerOk || $spoofCounts) {
            return self::REJECTED;
        }

        return $score >= $s['ai_pass_score'] ? self::VERIFIED : self::NEEDS_REVIEW;
    }

    /**
     * Cocokkan tulisan wajib dengan teks yang dibaca AI.
     * Mode presisi: semua kata, termasuk PT, harus terbaca lengkap dengan urutan yang sama; yang diabaikan hanya
     * huruf besar kecil, titik, dan spasi. Mode longgar: awalan PT boleh hilang dan salah baca satu atau dua huruf diterima.
     */
    public static function textMatches(string $required, string $read, bool $strict = false): bool
    {
        $norm = fn (string $t): string => trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/[^A-Z0-9]+/', ' ', mb_strtoupper($t))));
        if ($strict) {
            $need = $norm($required);
            $got = $norm($read);

            return $need !== '' && $got !== '' && str_contains(' '.$got.' ', ' '.$need.' ');
        }
        $need = (string) preg_replace('/^(PT|CV|UD)\s+/', '', $norm($required));
        $got = $norm($read);
        if ($need === '' || $got === '') {
            return false;
        }
        if (str_contains($got, $need)) {
            return true;
        }
        $limit = max(1, intdiv(strlen($need), 10));
        $words = explode(' ', $got);
        $needWords = count(explode(' ', $need));
        foreach (array_keys($words) as $i) {
            for ($n = max(1, $needWords - 1); $n <= $needWords + 1; $n++) {
                $window = implode(' ', array_slice($words, $i, $n));
                if ($window !== '' && levenshtein($need, $window) <= $limit) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Pengenal kedua: hitung tanda yang terbaca persis, sah bila jumlahnya mencapai batas minimal.
     * Nomor telepon dicocokkan angka per angka, awalan +62, 62, atau 0 dianggap sama. Kode pendek seperti R-9 boleh terbaca R9 atau R.9.
     *
     * @param  list<string>  $parts
     * @return array{ok: bool, count: int, found: array<string, bool>}
     */
    public static function altMatches(array $parts, int $min, string $read, bool $strict = true): array
    {
        $found = [];
        foreach ($parts as $part) {
            $found[$part] = self::partMatches($part, $read, $strict);
        }
        $count = count(array_filter($found));

        return ['ok' => $parts !== [] && $count >= max(1, $min), 'count' => $count, 'found' => $found];
    }

    /** Cocokkan satu tanda: nomor telepon, kode pendek seperti R-9, atau tulisan biasa. */
    public static function partMatches(string $part, string $read, bool $strict = true): bool
    {
        $digits = (string) preg_replace('/\D+/', '', $part);
        if (strlen($digits) >= 6) {
            $phone = fn (string $d): string => (string) preg_replace('/^(?:62|0)/', '', $d);
            $need = $phone($digits);
            // Ambil setiap deret angka yang boleh dipisah spasi, titik, atau tanda hubung, lalu bandingkan utuh.
            preg_match_all('/\+?\d[\d\s.\-]{4,}\d/', $read, $m);
            // Deret angka bisa menempel dengan angka lain, jadi setiap potongan berurutan diuji sendiri.
            foreach ($m[0] as $run) {
                $chunks = preg_split('/\s+/', trim($run)) ?: [];
                for ($i = 0; $i < count($chunks); $i++) {
                    $joined = '';
                    for ($j = $i; $j < count($chunks); $j++) {
                        $joined .= (string) preg_replace('/\D+/', '', $chunks[$j]);
                        if ($phone($joined) === $need) {
                            return true;
                        }
                    }
                }
            }

            return false;
        }
        $compact = (string) preg_replace('/[^A-Z0-9]+/', '', mb_strtoupper($part));
        if ($compact !== '' && strlen($compact) <= 6) {
            $pattern = implode('[\s.\-]*', array_map(fn (string $c): string => preg_quote($c, '/'), str_split($compact)));

            return preg_match('/(?<![A-Z0-9])'.$pattern.'(?![A-Z0-9])/', mb_strtoupper($read)) === 1;
        }

        return self::textMatches($part, $read, $strict);
    }

    /**
     * Perkecil gambar ke maksimal 1024px JPEG agar total 10 foto patokan + wajah + selfie
     * tetap ringan (~1-2 MB) dan tidak melewati batas inline 20 MB Gemini API.
     *
     * @return array{inlineData: array{mimeType: string, data: string}}
     */
    private function inlineImagePart(\Illuminate\Contracts\Filesystem\Filesystem $disk, string $path): array
    {
        $raw = (string) $disk->get($path);
        $mime = $this->mime($path);

        if ($raw !== '' && strlen($raw) > 220_000 && function_exists('imagecreatefromstring') && function_exists('imagejpeg')) {
            try {
                $src = @imagecreatefromstring($raw);
                if ($src !== false) {
                    $w = imagesx($src);
                    $h = imagesy($src);
                    $maxSide = 1024;
                    if ($w > $maxSide || $h > $maxSide) {
                        $scale = $maxSide / max($w, $h);
                        $nw = max(1, (int) round($w * $scale));
                        $nh = max(1, (int) round($h * $scale));
                        $dst = imagecreatetruecolor($nw, $nh);
                        if ($dst !== false) {
                            imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
                            ob_start();
                            imagejpeg($dst, null, 78);
                            $resized = ob_get_clean();
                            imagedestroy($dst);
                            if (is_string($resized) && $resized !== '' && strlen($resized) < strlen($raw)) {
                                imagedestroy($src);

                                return ['inlineData' => ['mimeType' => 'image/jpeg', 'data' => base64_encode($resized)]];
                            }
                        }
                    }
                    imagedestroy($src);
                }
            } catch (Throwable) {
                // Pakai gambar asli bila GD tidak mendukung format tersebut.
            }
        }

        return ['inlineData' => ['mimeType' => $mime, 'data' => base64_encode($raw)]];
    }

    private function mime(string $path): string
    {
        return match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
            'png' => 'image/png',
            'webp' => 'image/webp',
            default => 'image/jpeg',
        };
    }

    /** @return array{status: string, score: null, logo: null, face: null, spoof: null, text_read: null, text_match: null, photo_match: null, face_same: null, gesture: null, summary: string, raw: null} */
    private function unavailable(string $why): array
    {
        return ['status' => self::UNAVAILABLE, 'score' => null, 'logo' => null, 'face' => null, 'spoof' => null, 'text_read' => null, 'text_match' => null, 'photo_match' => null, 'face_same' => null, 'gesture' => null, 'summary' => $why, 'raw' => null];
    }
}
