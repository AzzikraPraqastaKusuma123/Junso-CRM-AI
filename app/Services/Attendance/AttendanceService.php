<?php

namespace App\Services\Attendance;

use App\Enums\Permission;
use App\Enums\UserRole;
use App\Models\AttendanceHoliday;
use App\Models\AttendanceLocation;
use App\Models\AttendanceRecord;
use App\Models\AttendanceRequest;
use App\Models\RecordHistory;
use App\Models\User;
use App\Services\ActivityService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\IpUtils;
use Throwable;

/**
 * Inti absensi. Jam selalu dari server dalam WIB, jam di HP tidak pernah dipakai.
 * Jarak ke kantor dihitung di server dengan rumus Haversine. Lokasi diambil saat absen; selama jam kerja, dari absen masuk
 * sampai absen pulang, titik karyawan dikirim berkala untuk peta langsung Owner lewat AttendanceLiveService.
 */
class AttendanceService
{
    public const TZ = 'Asia/Jakarta';

    public const MODULE = 'Absensi';

    /** Pulang lewat sekian menit dari jam pulang dikabarkan ke Owner. */
    public const OVERTIME_ALERT_MINUTES = 15;

    /** Belum absen pulang sekian menit setelah jam pulang: karyawan diingatkan lagi dan Owner diberi tahu. */
    public const CHECKOUT_ESCALATE_MINUTES = 60;

    private const EARTH_RADIUS_M = 6371000;

    /** Foto absen kantor yang ditolak AI boleh diulang 3 kali; foto berikutnya dicek Owner. */
    public const MAX_PHOTO_RETRIES = 3;

    /** @var array<string, AttendanceHoliday>|null */
    private static ?array $holidayMap = null;

    public function __construct(
        private readonly AttendanceSettings $settings,
        private readonly AttendancePhotoAiService $photoAi,
        private readonly ActivityService $activity,
    ) {
        self::$holidayMap = null;
    }

    public function now(): Carbon
    {
        return Carbon::now(self::TZ);
    }

    public function today(): Carbon
    {
        return $this->now()->startOfDay();
    }

    // ---------------------------------------------------------------- akses

    public function isAdmin(User $user): bool
    {
        return $user->userRole() === UserRole::Administrator;
    }

    /** Boleh mengatur lokasi, jam, AI, libur, dan koreksi manual. */
    public function canManage(User $user): bool
    {
        return $this->isAdmin($user) || $user->hasPermission(Permission::AttendanceManage);
    }

    /** Boleh melihat absensi semua karyawan, termasuk pemegang izin Lihat absensi tim yang tidak bisa memutuskan apa pun. */
    public function canViewTeam(User $user): bool
    {
        return $this->canReview($user) || ($user->is_active && $user->hasPermission(Permission::AttendanceView));
    }

    /** Boleh melihat absensi tim dan memutuskan review serta pengajuan. */
    public function canReview(User $user): bool
    {
        return in_array($user->userRole(), [UserRole::Owner, UserRole::Administrator], true)
            || $user->hasPermission(Permission::AttendanceReview)
            || $user->hasPermission(Permission::AttendanceManage);
    }

    /** Pengajuan Izin, Sakit, Cuti, dan Dinas Luar hanya diputuskan Owner. */
    public function canDecideRequest(User $user): bool
    {
        return $user->is_active && $user->userRole() === UserRole::Owner;
    }

    // ---------------------------------------------------------------- jadwal

    /** Akun yang wajib absen: semua Karyawan aktif, kecuali dibebaskan; Owner hanya bila diwajibkan. */
    public function isSubject(User $user): bool
    {
        if (! $user->is_active || $this->isAdmin($user)) {
            return false;
        }
        $required = $this->settings->overrides()[(int) $user->id]['required'] ?? null;

        return $user->userRole() === UserRole::Karyawan ? $required !== false : $required === true;
    }

    /** @return Collection<int, User> */
    public function subjects(): Collection
    {
        return User::query()->where('is_active', true)
            ->whereIn('role', [UserRole::Karyawan->value, UserRole::Owner->value])
            ->orderBy('name')->get()
            ->filter(fn (User $u): bool => $this->isSubject($u))->values();
    }

    /** @return array{start: string, end: string, grace: int} */
    public function scheduleFor(User $user): array
    {
        $s = $this->settings->all();
        $o = $this->settings->overrides()[(int) $user->id] ?? null;

        return ['start' => $o['start'] ?? $s['start_time'], 'end' => $o['end'] ?? $s['end_time'], 'grace' => $s['grace_minutes']];
    }

    public function holiday(Carbon $date): ?AttendanceHoliday
    {
        $key = $date->toDateString();
        if (self::$holidayMap === null) {
            self::$holidayMap = [];
            foreach (AttendanceHoliday::query()->get() as $h) {
                $dKey = $h->holiday_date instanceof Carbon ? $h->holiday_date->toDateString() : (string) $h->holiday_date;
                self::$holidayMap[$dKey] = $h;
            }
        }

        return self::$holidayMap[$key] ?? null;
    }

    public static function clearHolidayCache(): void
    {
        self::$holidayMap = null;
    }

    public function isWorkday(Carbon $date): bool
    {
        return in_array((int) $date->isoWeekday(), $this->settings->workDays(), true) && $this->holiday($date) === null;
    }

    public function approvedRequestOn(User $user, Carbon $date): ?AttendanceRequest
    {
        $d = $date->toDateString();

        return AttendanceRequest::query()->where('user_id', $user->id)->where('status', 'approved')
            ->whereDate('start_date', '<=', $d)->whereDate('end_date', '>=', $d)->first();
    }

    // ---------------------------------------------------------------- lokasi

    public function distanceMeters(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return self::EARTH_RADIUS_M * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }

    /**
     * Skor bukti kehadiran untuk lokasi yang punya tulisan wajib:
     * di dalam radius kantor 60, di tepi zona 30, lalu tulisan kantor terbaca persis menambah 40.
     * Bila foto patokan sudah dipasang, tambahan 40 hanya diberikan kalau foto absen juga sama dengan foto patokan.
     *
     * @return array{score: int, location: int, text: int}
     */
    public function evidence(string $zone, string $mode, ?bool $textMatch, ?bool $photoMatch = null): array
    {
        $location = $mode === 'office' ? match ($zone) {
            'in' => 60,
            'gray' => 30,
            default => 0,
        } : 0;
        $text = $textMatch === true && $photoMatch !== false ? 40 : 0;

        return ['score' => $location + $text, 'location' => $location, 'text' => $text];
    }

    /** Penanda yang harus terlihat di foto, misalnya Logo Lion Parcel atau tulisan PT Bangun Prima Makmur. */
    public function markerLabel(?AttendanceLocation $location): string
    {
        $logo = trim((string) ($location?->required_visual_marker ?: 'Logo Lion Parcel'));
        $text = trim((string) ($location?->required_text ?? ''));
        if ($text === '') {
            return $logo;
        }

        return $logo.($this->settings->get('marker_rule') === 'all' ? ' dan' : ' atau').' tulisan "'.$text.'"';
    }

    /** Tulisan yang harus terbaca: tulisan utama, atau tanda depan ruko bila lokasi punya pengenal kedua. */
    public function textRuleLabel(?AttendanceLocation $location): string
    {
        $text = trim((string) $location?->required_text);
        $main = 'tulisan "'.$text.'"';
        $alt = $location?->altParts() ?? [];
        if ($alt === []) {
            return $main;
        }
        $altRule = 'minimal '.$location->altMin().' dari '.count($alt).' tanda depan ruko: '.implode(', ', $alt);

        return $text === '' ? $altRule : $main.' atau '.$altRule;
    }

    /** @return array{0: ?AttendanceLocation, 1: ?float} lokasi aktif terdekat dan jaraknya */
    public function nearestLocation(float $lat, float $lng): array
    {
        $best = null;
        $bestDistance = null;
        foreach (AttendanceLocation::query()->where('is_active', true)->get() as $loc) {
            $d = $this->distanceMeters($lat, $lng, $loc->latitude, $loc->longitude);
            if ($bestDistance === null || $d < $bestDistance) {
                $best = $loc;
                $bestDistance = $d;
            }
        }

        return [$best, $bestDistance];
    }

    /**
     * Zona: in = di dalam radius; gray = sedikit di luar radius tapi masih dalam batas akurasi GPS;
     * out = di luar zona.
     *
     * @return array{location: ?AttendanceLocation, distance: ?int, zone: string}
     */
    public function zoneFor(float $lat, float $lng, int $accuracy): array
    {
        [$loc, $distance] = $this->nearestLocation($lat, $lng);
        if ($loc === null || $distance === null) {
            return ['location' => null, 'distance' => null, 'zone' => 'none'];
        }
        $zone = match (true) {
            $distance <= $loc->radius_meters => 'in',
            $distance <= $loc->radius_meters + $accuracy => 'gray',
            default => 'out',
        };

        return ['location' => $loc, 'distance' => (int) round($distance), 'zone' => $zone];
    }

    /** True bila IP sama dengan Wi-Fi kantor, null bila Wi-Fi kantor belum diatur. */
    public function officeNetwork(?string $ip): ?bool
    {
        $ips = $this->settings->officeIps();
        if ($ips === []) {
            return null;
        }
        if ($ip === null || $ip === '') {
            return false;
        }
        try {
            return IpUtils::checkIp($ip, $ips);
        } catch (Throwable) {
            return in_array($ip, $ips, true);
        }
    }

    // ---------------------------------------------------------------- absen

    public function recordFor(User $user, ?Carbon $date = null): ?AttendanceRecord
    {
        return AttendanceRecord::query()->where('user_id', $user->id)
            ->whereDate('attendance_date', ($date ?? $this->today())->toDateString())->first();
    }

    /**
     * Absen masuk.
     *
     * @param  array{lat?: mixed, lng?: mixed, accuracy?: mixed, mock?: mixed, source?: mixed, mode?: mixed, reason?: mixed, device?: mixed, device_label?: mixed, in_app?: mixed}  $input
     */
    public function checkIn(User $user, array $input, UploadedFile $photo, ?string $ip): AttendanceRecord
    {
        if (! $this->isSubject($user)) {
            throw new AttendanceException('Akun ini tidak termasuk daftar wajib absen. Hubungi Administrator bila seharusnya ikut absen.');
        }
        $s = $this->settings->all();
        $now = $this->now();
        $today = $now->copy()->startOfDay();

        $existing = $this->recordFor($user, $today);
        $preApprovedField = $existing !== null
            && $existing->status === AttendanceRecord::FIELD
            && $existing->check_in_at === null;
        if ($existing !== null && ! $preApprovedField) {
            throw new AttendanceException(match ($existing->status) {
                AttendanceRecord::EXCUSED, AttendanceRecord::SICK, AttendanceRecord::LEAVE => 'Hari ini Anda tercatat '.AttendanceRecord::STATUS_LABELS[$existing->status].', jadi tidak perlu absen.',
                AttendanceRecord::ABSENT => 'Hari ini sudah ditutup sebagai Alpha. Hubungi Owner atau Administrator.',
                default => 'Anda sudah absen masuk hari ini pukul '.$existing->check_in_at?->setTimezone(self::TZ)->format('H.i').' WIB.',
            }, 'sudah_absen');
        }
        $leave = $this->approvedRequestOn($user, $today);
        if ($leave !== null && $leave->type !== 'field') {
            throw new AttendanceException('Hari ini Anda tercatat '.AttendanceRequest::TYPES[$leave->type].' yang sudah disetujui, jadi tidak perlu absen.');
        }

        $mode = in_array($input['mode'] ?? 'office', ['field', 'wfh'], true) ? (string) $input['mode'] : 'office';
        $reason = trim((string) ($input['reason'] ?? ''));
        if ($mode !== 'office') {
            if (! $s['allow_field_mode']) {
                throw new AttendanceException('Mode Dinas Luar atau WFH sedang dimatikan Administrator.');
            }
            if (mb_strlen($reason) < 5) {
                throw new AttendanceException('Tulis alasan Dinas Luar atau WFH, minimal 5 huruf.');
            }
            // Batas Dinas Luar dan WFH per bulan, kecuali Dinas Luar hari ini sudah disetujui Owner lewat Pengajuan.
            if ($s['field_monthly_limit'] > 0 && $leave === null) {
                $used = AttendanceRecord::query()->where('user_id', $user->id)->whereIn('mode', ['field', 'wfh'])->whereNotNull('check_in_at')
                    ->whereDate('attendance_date', '>=', $today->copy()->startOfMonth()->toDateString())->count();
                if ($used >= $s['field_monthly_limit']) {
                    throw new AttendanceException("Batas Dinas Luar atau WFH bulan ini {$s['field_monthly_limit']} kali sudah terpakai. Ajukan Dinas Luar lewat Pengajuan supaya disetujui Owner dulu.", 'batas_dinas');
                }
            }
        }

        $lat = is_numeric($input['lat'] ?? null) ? (float) $input['lat'] : null;
        $lng = is_numeric($input['lng'] ?? null) ? (float) $input['lng'] : null;
        $accuracy = is_numeric($input['accuracy'] ?? null) ? (int) round((float) $input['accuracy']) : null;
        $hasGps = $lat !== null && $lng !== null && abs($lat) <= 90 && abs($lng) <= 180 && $accuracy !== null;
        $mock = filter_var($input['mock'] ?? null, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        $source = ($input['source'] ?? '') === 'android' ? 'android' : 'browser';
        if ($s['require_app'] && $source !== 'android' && ! filter_var($input['in_app'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            throw new AttendanceException('Absen hanya bisa lewat aplikasi CRM Junso di HP. Buka menu Unduh Aplikasi, pasang aplikasinya, lalu absen dari aplikasi.', 'wajib_aplikasi');
        }

        $reasons = [];
        $zone = ['location' => null, 'distance' => null, 'zone' => 'none'];
        if ($hasGps) {
            $zone = $this->zoneFor($lat, $lng, (int) $accuracy);
        }

        if ($mode === 'office') {
            if ($s['require_gps']) {
                if (! $hasGps) {
                    throw new AttendanceException('Lokasi GPS belum terbaca. Nyalakan GPS dan izinkan lokasi untuk CRM Junso, lalu coba lagi.', 'gps');
                }
                if ($accuracy > $s['max_accuracy_m']) {
                    throw new AttendanceException("Sinyal GPS kurang akurat, sekitar {$accuracy} m. Batasnya {$s['max_accuracy_m']} m. Pindah ke dekat pintu atau jendela lalu coba lagi.", 'akurasi', ['accuracy' => $accuracy]);
                }
                if ($zone['location'] === null) {
                    throw new AttendanceException('Lokasi kantor belum diatur Administrator, jadi absen belum bisa dipakai.', 'lokasi');
                }
                if ($zone['zone'] === 'out' || ($zone['zone'] === 'gray' && ! $s['gray_zone_review'])) {
                    throw new AttendanceException(sprintf(
                        'Anda berada %s m dari %s, batas zona %d m. Absen dari dalam zona kantor%s.',
                        number_format((int) $zone['distance'], 0, ',', '.'),
                        $zone['location']->name,
                        $zone['location']->radius_meters,
                        $s['allow_field_mode'] ? ', atau pilih Dinas Luar atau WFH dengan alasan' : '',
                    ), 'luar_zona', ['distance' => $zone['distance'], 'radius' => $zone['location']->radius_meters]);
                }
                if ($zone['zone'] === 'gray') {
                    $reasons[] = sprintf('Di tepi zona: %d m dari kantor, radius %d m, akurasi GPS sekitar %d m.', $zone['distance'], $zone['location']->radius_meters, $accuracy);
                }
            }
        } else {
            $reasons[] = ($mode === 'wfh' ? 'WFH' : 'Dinas Luar').': '.mb_substr($reason, 0, 300);
        }
        if ($mock === true) {
            if ($s['mock_action'] === 'reject') {
                if (Cache::add('attendance:mock-reject:'.$user->id.':'.$today->toDateString(), 1, now()->addDays(2))) {
                    $this->notifyOwners(sprintf('%s mencoba absen masuk dengan lokasi palsu atau aplikasi Fake GPS pukul %s WIB. Absennya ditolak.', $user->name, $now->format('H.i')), 'attendance.mock.rejected');
                }
                throw new AttendanceException('Absen ditolak karena HP memakai lokasi palsu atau aplikasi Fake GPS. Hapus atau matikan aplikasi lokasi palsu, matikan lokasi tiruan di Opsi pengembang, lalu coba lagi.', 'lokasi_palsu');
            }
            $reasons[] = 'HP memakai lokasi palsu atau aplikasi Fake GPS.';
        }

        // Satu akun satu HP absen: HP lain tetap bisa absen, tapi dicek Owner.
        $security = app(AttendanceSecurityService::class);
        $device = $security->deviceCheck($user, $input['device'] ?? null, (string) ($input['device_label'] ?? 'HP'), $today);
        if ($device['state'] === 'new') {
            $reasons[] = 'Absen dari HP lain yang belum terdaftar'.($device['registered_label'] ? ', HP terdaftar: '.$device['registered_label'] : '').'. Kemungkinan titip absen atau ganti HP.';
        } elseif ($device['state'] === 'missing') {
            $reasons[] = 'Kode HP absen tidak terbaca, kemungkinan data aplikasi atau browser dihapus.';
        }
        // Satu HP dipakai dua akun: terdaftar untuk akun lain atau sudah dipakai absen akun lain hari ini.
        if ($device['shared_with'] !== []) {
            array_unshift($reasons, 'HP ini juga dipakai absen oleh '.implode(', ', $device['shared_with']).' hari ini atau terdaftar sebagai HP absen mereka. Kemungkinan titip absen.');
        }

        $network = $this->officeNetwork($ip);
        if ($mode === 'office' && $network === false) {
            $reasons[] = 'Absen dari jaringan internet di luar IP Wi-Fi kantor yang terdaftar.';
        }
        $path = $this->storePhoto($photo, 'attendance/'.$today->format('Y/m'), $user->id.'-'.$today->format('Ymd').'-in');

        $location = $zone['location'] ?? AttendanceLocation::query()->where('is_active', true)->first();
        // Verifikasi AI Logo/plang kantor hanya berlaku untuk absen di kantor.
        // Mode Dinas Luar dan WFH berada di luar kantor, jadi fotonya langsung masuk review Owner atau Admin.
        $evidenceMode = $mode === 'office' && (trim((string) ($location?->required_text ?? '')) !== '' || ($location?->altParts() ?? []) !== []);
        $ai = null;
        $challenge = $s['liveness_challenge'] ? $security->challengeFor($user) : null;
        if ($s['require_logo_ai'] && $mode === 'office') {
            $ai = $this->photoAi->analyze($path, $location, $user->id, $s['face_match'] ? $security->facePath($user) : null, $challenge);
        }
        $gestureFail = $challenge !== null && ($ai['gesture'] ?? null) === false;
        if ($evidenceMode) {
            $spoofed = ($ai['spoof'] ?? false) === true && $s['anti_spoof'];
            // Wajah wajib terlihat di foto absen kantor, bersama tulisan kantor di belakangnya.
            $noFace = ($ai['face'] ?? null) === false;
            if ($ai !== null && $ai['status'] !== AttendancePhotoAiService::UNAVAILABLE) {
                $ai['status'] = ($ai['text_match'] ?? false) === true && ($ai['photo_match'] ?? null) !== false && ! $spoofed && ! $noFace && ! $gestureFail && ($ai['face_same'] ?? null) !== false
                    ? AttendancePhotoAiService::VERIFIED
                    : AttendancePhotoAiService::NEEDS_REVIEW;
            }
            $evidence = $this->evidence((string) $zone['zone'], $mode, $ai['text_match'] ?? null, $ai['photo_match'] ?? null);
            if ($spoofed) {
                $reasons[] = 'Foto curiga diambil dari layar HP, monitor, atau kertas.';
            }
            if ($noFace) {
                $reasons[] = 'Wajah tidak terlihat di foto.';
            }
            if ($evidence['score'] < $s['evidence_min_score']) {
                $why = match (true) {
                    $evidence['text'] > 0 => '',
                    ($ai['text_match'] ?? null) === true && ($ai['photo_match'] ?? null) === false => ' Tulisan cocok, tetapi foto tidak sama dengan foto patokan kantor.',
                    default => ' '.ucfirst($this->textRuleLabel($location)).' belum terbaca persis di foto.',
                };
                $reasons[] = sprintf('Skor bukti %d%%, di bawah batas sah %d%%.', $evidence['score'], $s['evidence_min_score']).$why;
            }
            $required = trim((string) $location?->required_text);
            $rule = $this->textRuleLabel($location);
            if ($ai === null || $ai['status'] === AttendancePhotoAiService::UNAVAILABLE) {
                $reasons[] = 'Foto belum dicek AI, jadi Owner memeriksa wajah dan '.$rule.' secara manual.';
            } else {
                $problems = [];
                if ($noFace) {
                    $problems[] = 'wajah tidak terlihat';
                }
                if (($ai['text_match'] ?? null) !== true) {
                    $problems[] = $rule.' belum terbaca persis';
                } elseif (($ai['photo_match'] ?? null) === false) {
                    $problems[] = 'tempatnya tidak sama dengan foto patokan kantor';
                }
                if ($spoofed) {
                    $problems[] = 'foto curiga diambil dari layar HP atau kertas';
                }
                if ($gestureFail) {
                    $problems[] = 'gerakan "'.$challenge.'" tidak terlihat';
                }
                if (($ai['face_same'] ?? null) === false) {
                    $problems[] = 'wajah tidak sesuai dengan foto acuan pemilik akun';
                }
                if ($problems !== [] && $s['ai_fail_action'] === 'reject') {
                    $fails = (int) Cache::get($this->failKey($user, $today), 0);
                    if ($fails < self::MAX_PHOTO_RETRIES) {
                        Storage::disk('local')->delete($path);
                        $fails = $this->bumpFailedAttempts($user, $today);
                        $left = self::MAX_PHOTO_RETRIES - $fails;
                        throw new AttendanceException(
                            'Foto ditolak AI: '.implode(', ', $problems).'. Foto ulang dengan wajah Anda dan '.($required !== '' ? 'tulisan '.$required : $rule).' terlihat jelas di belakang'
                                .($required !== '' && $location?->altParts() !== [] && $location !== null ? ', atau di depan ruko dengan minimal '.$location->altMin().' tanda terlihat: '.implode(', ', $location->altParts()).'.' : '.')
                                .($gestureFail ? ' Ikuti gerakan tantangan baru yang tampil di kamera.' : '')
                                .($left > 0 ? " Sisa {$left} kali foto ulang, setelah itu foto dikirim ke Owner untuk dicek." : ' Foto berikutnya langsung dikirim ke Owner untuk dicek.'),
                            'foto_ditolak',
                            ['attempts' => $fails, 'problems' => $problems],
                        );
                    }
                    $reasons[] = 'Foto sudah ditolak AI '.$fails.' kali, jadi dicek Owner: '.implode(', ', $problems).'.';
                }
                if ($gestureFail && $s['ai_fail_action'] !== 'reject') {
                    $reasons[] = 'Gerakan tantangan "'.$challenge.'" tidak terlihat di foto.';
                }
            }
            $ai = [...($ai ?? []), 'raw' => [...($ai['raw'] ?? []),
                'required_text' => $required,
                'evidence_score' => $evidence['score'], 'evidence_location' => $evidence['location'], 'evidence_text' => $evidence['text']]];
        } elseif ($ai !== null) {
            if ($ai['status'] === AttendancePhotoAiService::REJECTED && $s['ai_fail_action'] === 'reject') {
                $fails = (int) Cache::get($this->failKey($user, $today), 0);
                if ($fails < self::MAX_PHOTO_RETRIES) {
                    Storage::disk('local')->delete($path);
                    $fails = $this->bumpFailedAttempts($user, $today);
                    $left = self::MAX_PHOTO_RETRIES - $fails;
                    throw new AttendanceException(
                        'Foto ditolak AI: '.$ai['summary'].' Foto ulang dengan wajah dan '.$this->markerLabel($zone['location'] ?? null).' terlihat jelas di dalam bingkai.'
                            .($left > 0 ? " Sisa {$left} kali foto ulang, setelah itu foto dikirim ke Owner untuk dicek." : ' Foto berikutnya langsung dikirim ke Owner untuk dicek.'),
                        'foto_ditolak',
                        ['attempts' => $fails, 'score' => $ai['score']],
                    );
                }
                $reasons[] = 'Foto sudah ditolak AI '.$fails.' kali, jadi dicek Owner: '.$ai['summary'];
            } elseif ($ai['status'] === AttendancePhotoAiService::REJECTED) {
                $reasons[] = 'Foto tidak lolos AI: '.$ai['summary'];
            } elseif ($ai['status'] === AttendancePhotoAiService::NEEDS_REVIEW) {
                $reasons[] = 'Foto perlu dicek: '.$ai['summary'];
            } elseif ($ai['status'] === AttendancePhotoAiService::UNAVAILABLE) {
                $reasons[] = $ai['summary'];
            }
            if ($gestureFail) {
                $reasons[] = 'Gerakan tantangan "'.$challenge.'" tidak terlihat di foto.';
            }
        }
        if (($ai['face_same'] ?? null) === false) {
            array_unshift($reasons, 'Wajah tidak sama dengan foto acuan karyawan ini. Kemungkinan titip absen.');
        }
        // Saat AI mati, $ai hanya berisi catatan bukti tanpa status, jadi status dibaca dengan aman.
        if ($s['liveness_challenge'] && isset($ai['status']) && $ai['status'] !== AttendancePhotoAiService::UNAVAILABLE && $challenge === null) {
            $reasons[] = 'Foto diambil tanpa tantangan gerakan, jadi dicek Owner.';
        }

        [$status, $late] = $this->punctuality($user, $now, $today);
        $failedAttempts = (int) Cache::get($this->failKey($user, $today), 0);
        $raw = $ai['raw'] ?? null;
        if ($failedAttempts > 0) {
            $raw = [...($raw ?? []), 'failed_attempts' => $failedAttempts];
        }
        if (! in_array($device['state'], ['off', 'none'], true)) {
            $raw = [...($raw ?? []), 'device_state' => $device['state'], 'device_label' => mb_substr((string) ($input['device_label'] ?? ''), 0, 120) ?: null];
            if ($device['shared_with'] !== []) {
                $raw['device_shared_with'] = $device['shared_with'];
            }
        }

        try {
            $attributes = [
                'user_id' => $user->id,
                'attendance_date' => $today->toDateString(),
                'location_id' => $zone['location']?->id,
                'mode' => $mode,
                'status' => $status,
                'check_in_at' => $now->copy()->utc(),
                'late_minutes' => $late,
                'check_in_lat' => $hasGps ? round($lat, 7) : null,
                'check_in_lng' => $hasGps ? round($lng, 7) : null,
                'check_in_accuracy_m' => $hasGps ? min(65000, max(0, (int) $accuracy)) : null,
                'check_in_distance_m' => $zone['distance'],
                'check_in_zone' => $zone['zone'],
                'check_in_mock' => $mock,
                'check_in_source' => $source,
                'check_in_device' => $device['hash'],
                'check_in_ip' => $ip !== null ? mb_substr($ip, 0, 45) : null,
                'check_in_office_network' => $network,
                'check_in_photo_path' => $path,
                'ai_status' => $ai['status'] ?? null,
                'ai_score' => $ai['score'] ?? null,
                'ai_logo_detected' => $ai['logo'] ?? null,
                'ai_face_detected' => $ai['face'] ?? null,
                'ai_spoof_suspected' => $ai['spoof'] ?? null,
                'ai_summary' => isset($ai['summary']) ? mb_substr($ai['summary'], 0, 500) : null,
                'ai_raw_json' => $raw,
                'review_status' => $reasons === [] ? 'approved' : 'pending',
                'review_reasons' => $reasons === [] ? null : $reasons,
                'note' => $preApprovedField ? ($existing->note ?? null) : ($this->isWorkday($today) ? null : 'Masuk di hari libur.'),
            ];
            if ($preApprovedField && $existing !== null) {
                $existing->forceFill($attributes)->save();
                $record = $existing->refresh();
            } else {
                $record = AttendanceRecord::query()->create($attributes);
            }
        } catch (Throwable $e) {
            Storage::disk('local')->delete($path);
            if (str_contains(strtolower($e->getMessage()), 'unique') || str_contains(strtolower($e->getMessage()), 'duplicate')) {
                throw new AttendanceException('Anda sudah absen masuk hari ini.', 'sudah_absen');
            }
            throw $e;
        }
        Cache::forget($this->failKey($user, $today));
        $security->forgetChallenge($user);
        $security->maybeAutoFace($record);

        if ($record->review_status === 'pending') {
            $this->notifyReviewers(sprintf('%s absen masuk %s WIB dan perlu dicek: %s', $user->name, $now->format('H.i'), $reasons[0]), 'attendance.review.pending');
        } elseif ($record->status === AttendanceRecord::LATE) {
            $this->notifyReviewers(sprintf('%s absen masuk terlambat %d menit (%s WIB).', $user->name, $record->late_minutes, $now->format('H.i')), 'attendance.checkin.late');
        }
        if ($record->status === AttendanceRecord::LATE) {
            try {
                app(AttendanceWarningService::class)->check($user, $record);
            } catch (Throwable) {
                // Peringatan tidak boleh menggagalkan absen yang sudah tersimpan.
            }
        }

        return $record;
    }

    /** @return array{0: string, 1: int} status tepat waktu atau terlambat, dan menit telat dihitung dari jam masuk */
    public function punctuality(User $user, Carbon $at, Carbon $day): array
    {
        if (! $this->isWorkday($day)) {
            return [AttendanceRecord::ON_TIME, 0];
        }
        $sch = $this->scheduleFor($user);
        $start = Carbon::parse($day->toDateString().' '.$sch['start'].':00', self::TZ);
        $deadline = $start->copy()->addMinutes($sch['grace']);
        if ($at->getTimestamp() <= $deadline->getTimestamp()) {
            return [AttendanceRecord::ON_TIME, 0];
        }

        return [AttendanceRecord::LATE, (int) min(65000, (int) ceil(($at->getTimestamp() - $start->getTimestamp()) / 60))];
    }

    /** @param  array{lat?: mixed, lng?: mixed, accuracy?: mixed}  $input */
    public function checkOut(User $user, array $input, ?UploadedFile $photo): AttendanceRecord
    {
        $now = $this->now();
        $today = $now->copy()->startOfDay();
        $record = $this->recordFor($user, $today);
        $recordDay = $today;
        // Dukung shift lembur melewati tengah malam (maksimal 18 jam dari absen masuk kemarin).
        if ($record === null || $record->check_in_at === null) {
            $yesterday = $today->copy()->subDay();
            $prev = $this->recordFor($user, $yesterday);
            if ($prev !== null && $prev->check_in_at !== null && $prev->check_out_at === null
                && $prev->status !== AttendanceRecord::ABSENT && $prev->review_status !== 'rejected'
                && ($now->getTimestamp() - $prev->check_in_at->getTimestamp()) <= 18 * 3600) {
                $record = $prev;
                $recordDay = $yesterday;
            }
        }
        if ($record === null || $record->check_in_at === null || $record->status === AttendanceRecord::ABSENT || $record->review_status === 'rejected') {
            throw new AttendanceException('Anda belum absen masuk hari ini.');
        }
        if ($record->check_out_at !== null) {
            throw new AttendanceException('Anda sudah absen pulang pukul '.$record->check_out_at->setTimezone(self::TZ)->format('H.i').' WIB.');
        }
        // Foto pulang wajib di jam berapa pun, termasuk pulang cepat atau lembur.
        if ($photo === null) {
            throw new AttendanceException('Absen pulang wajib foto selfie, jam berapa pun. Buka kamera lalu ambil foto dengan wajah dan tulisan kantor di belakang.');
        }

        $lat = is_numeric($input['lat'] ?? null) ? (float) $input['lat'] : null;
        $lng = is_numeric($input['lng'] ?? null) ? (float) $input['lng'] : null;
        $accuracy = is_numeric($input['accuracy'] ?? null) ? max(0, (int) round((float) $input['accuracy'])) : 0;
        $distance = null;
        $outZone = null;
        $outLocation = null;
        if ($lat !== null && $lng !== null) {
            $z = $this->zoneFor($lat, $lng, $accuracy);
            $distance = $z['distance'];
            $outZone = $z['zone'];
            $outLocation = $z['location'];
        }

        $sch = $this->scheduleFor($user);
        $end = Carbon::parse($recordDay->toDateString().' '.$sch['end'].':00', self::TZ);
        $workday = $this->isWorkday($recordDay);
        $diffToEnd = intdiv($end->getTimestamp() - $now->getTimestamp(), 60);

        $record->forceFill([
            'check_out_at' => $now->copy()->utc(),
            'work_minutes' => (int) min(65000, max(0, intdiv($now->getTimestamp() - $record->check_in_at->getTimestamp(), 60))),
            'early_leave_minutes' => $workday ? max(0, min(65000, $diffToEnd)) : 0,
            'overtime_minutes' => $workday ? max(0, min(65000, -$diffToEnd)) : 0,
            'check_out_lat' => $lat !== null ? round($lat, 7) : null,
            'check_out_lng' => $lng !== null ? round($lng, 7) : null,
            'check_out_distance_m' => $distance,
            'check_out_zone' => $outZone,
            'check_out_photo_path' => $photo !== null ? $this->storePhoto($photo, 'attendance/'.$today->format('Y/m'), $user->id.'-'.$today->format('Ymd').'-out') : null,
        ])->save();

        // Absen pulang tidak ditolak di luar zona, tapi Owner langsung mendapat notifikasi di web dan aplikasi HP.
        if ($record->mode === 'office') {
            if ($outZone === 'out') {
                $this->notifyReviewers(sprintf('%s absen pulang di luar zona kantor pukul %s WIB, sekitar %s m dari %s.',
                    $user->name, $now->format('H.i'), number_format((int) $distance, 0, ',', '.'), $outLocation?->name ?? 'kantor'), 'attendance.checkout.outside');
            } elseif ($lat === null && $this->settings->get('require_gps')) {
                $this->notifyReviewers(sprintf('%s absen pulang pukul %s WIB tanpa lokasi GPS.', $user->name, $now->format('H.i')), 'attendance.checkout.no-gps');
            }
        }

        if ($record->early_leave_minutes >= 15) {
            $this->notifyReviewers(
                sprintf('%s absen pulang %d menit lebih awal (%s WIB).', $user->name, $record->early_leave_minutes, $now->format('H.i')),
                'attendance.checkout.early',
            );
        }
        // Pulang lewat dari jam pulang juga dikabarkan ke Owner, supaya lembur dan lupa absen terlihat.
        if ($record->overtime_minutes >= self::OVERTIME_ALERT_MINUTES) {
            $this->notifyReviewers(
                sprintf('%s absen pulang pukul %s WIB, lewat %s dari jam pulang %s WIB.', $user->name, $now->format('H.i'), $this->durationText($record->overtime_minutes), str_replace(':', '.', $sch['end'])),
                'attendance.checkout.overtime',
            );
        }

        $this->checkCheckoutPhoto($user, $record, $outLocation);

        return $record;
    }

    /** Menit menjadi teks pendek, misalnya 1 jam 20 menit. */
    private function durationText(int $minutes): string
    {
        $h = intdiv($minutes, 60);
        $m = $minutes % 60;

        return trim(($h > 0 ? $h.' jam ' : '').($m > 0 || $h === 0 ? $m.' menit' : ''));
    }

    /**
     * Foto pulang dicek AI seperti foto masuk: wajah, orang yang sama, tulisan kantor, dan bukan foto layar.
     * Absen pulang tidak pernah ditolak; foto yang tidak sesuai hanya ditandai dan Owner diberi tahu.
     */
    private function checkCheckoutPhoto(User $user, AttendanceRecord $record, ?AttendanceLocation $location): void
    {
        $s = $this->settings->all();
        $path = (string) $record->check_out_photo_path;
        if ($path === '' || ! $s['checkout_ai'] || ! $s['require_logo_ai'] || $record->mode !== 'office' || $record->check_out_zone === 'out') {
            return;
        }
        $location ??= AttendanceLocation::query()->where('is_active', true)->first();
        $security = app(AttendanceSecurityService::class);
        try {
            $ai = $this->photoAi->analyze($path, $location, $user->id, $s['face_match'] ? $security->facePath($user) : null);
        } catch (Throwable) {
            return;
        }
        $problems = [];
        if ($ai['status'] !== AttendancePhotoAiService::UNAVAILABLE) {
            if (($ai['face'] ?? null) === false) {
                $problems[] = 'wajah tidak terlihat';
            }
            if (($ai['face_same'] ?? null) === false) {
                $problems[] = 'wajah tidak sama dengan foto acuan';
            }
            if (($ai['text_match'] ?? null) === false) {
                $problems[] = 'tulisan kantor atau tanda depan ruko tidak terbaca';
            }
            if (($ai['spoof'] ?? false) === true && $s['anti_spoof']) {
                $problems[] = 'tampak foto dari layar atau kertas';
            }
        }
        $status = match (true) {
            $ai['status'] === AttendancePhotoAiService::UNAVAILABLE => 'unavailable',
            $problems === [] && $ai['status'] === AttendancePhotoAiService::VERIFIED => 'verified',
            $problems === [] => 'review',
            default => 'flagged',
        };
        $record->forceFill([
            'check_out_ai_status' => $status,
            'check_out_ai_summary' => mb_substr($problems !== [] ? ucfirst(implode(', ', $problems)).'. '.$ai['summary'] : (string) $ai['summary'], 0, 500),
            'check_out_ai_json' => $ai['raw'] ?? null,
        ])->save();
        if ($status === 'flagged') {
            $this->notifyReviewers(
                sprintf('Foto absen pulang %s pukul %s WIB perlu dicek: %s.', $user->name, $record->check_out_at?->setTimezone(self::TZ)->format('H.i') ?? '-', implode(', ', $problems)),
                'attendance.checkout.photo',
            );
        }
    }

    // ---------------------------------------------------------------- pengajuan

    /** @param  array{type: string, start_date: string, end_date: string, reason: string}  $data */
    public function submitRequest(User $user, array $data, ?UploadedFile $attachment): AttendanceRequest
    {
        if (! isset(AttendanceRequest::TYPES[$data['type']])) {
            throw new AttendanceException('Jenis pengajuan tidak dikenal.');
        }
        $start = Carbon::parse($data['start_date'], self::TZ)->startOfDay();
        $end = Carbon::parse($data['end_date'], self::TZ)->startOfDay();
        if ($end->lt($start)) {
            throw new AttendanceException('Tanggal selesai tidak boleh sebelum tanggal mulai.');
        }
        if ($start->diffInDays($end) > 30) {
            throw new AttendanceException('Satu pengajuan paling lama 31 hari.');
        }
        $overlap = AttendanceRequest::query()->where('user_id', $user->id)->whereIn('status', ['pending', 'approved'])
            ->whereDate('start_date', '<=', $end->toDateString())->whereDate('end_date', '>=', $start->toDateString())->exists();
        if ($overlap) {
            throw new AttendanceException('Sudah ada pengajuan lain di tanggal itu.');
        }
        if ($data['type'] === 'sick' && $attachment === null) {
            throw new AttendanceException('Pengajuan Sakit wajib melampirkan surat sakit dari dokter atau klinik, berupa foto atau PDF.');
        }

        $request = AttendanceRequest::query()->create([
            'user_id' => $user->id,
            'type' => $data['type'],
            'start_date' => $start->toDateString(),
            'end_date' => $end->toDateString(),
            'reason' => mb_substr(trim($data['reason']), 0, 1000),
            'attachment_path' => $attachment !== null ? $this->storePhoto($attachment, 'attendance/requests', $user->id.'-'.$start->format('Ymd')) : null,
        ]);

        $label = AttendanceRequest::TYPES[$request->type];
        $range = $start->equalTo($end) ? $start->translatedFormat('d M Y') : $start->translatedFormat('d M').' sampai '.$end->translatedFormat('d M Y');
        $this->notifyOwners("{$user->name} mengajukan {$label} untuk {$range}".($request->type === 'sick' ? ' dengan surat sakit' : '').'. Cek lalu setujui atau tolak.', 'attendance.request.pending');

        return $request;
    }

    public function decideRequest(AttendanceRequest $request, string $decision, User $actor, ?string $note): void
    {
        if (! $this->canDecideRequest($actor)) {
            throw new AttendanceException('Pengajuan Izin, Sakit, Cuti, dan Dinas Luar hanya bisa disetujui atau ditolak Owner.');
        }
        if ($request->status !== 'pending') {
            throw new AttendanceException('Pengajuan ini sudah diputuskan.');
        }
        $approve = $decision === 'approve';

        DB::transaction(function () use ($request, $approve, $actor, $note): void {
            $request->forceFill([
                'status' => $approve ? 'approved' : 'rejected',
                'decided_by' => $actor->id,
                'decided_at' => now(),
                'decision_note' => $note !== null ? mb_substr($note, 0, 500) : null,
            ])->save();

            if (! $approve) {
                return;
            }
            $user = $request->user;
            for ($d = $request->start_date->copy(); $d->lte($request->end_date); $d->addDay()) {
                $day = Carbon::parse($d->toDateString(), self::TZ);
                if (! $this->isWorkday($day)) {
                    continue;
                }
                $record = $this->recordFor($user, $day);
                if ($record !== null && $record->check_in_at !== null) {
                    if ($request->type === 'field') {
                        $record->forceFill(['mode' => 'field'])->save();
                    }

                    continue;
                }
                AttendanceRecord::query()->updateOrCreate(
                    ['user_id' => $user->id, 'attendance_date' => $day->toDateString()],
                    ['status' => $request->type, 'mode' => $request->type === 'field' ? 'field' : 'office', 'review_status' => 'approved',
                        'reviewed_by' => $actor->id, 'reviewed_at' => now(), 'note' => mb_substr(AttendanceRequest::TYPES[$request->type].': '.$request->reason, 0, 500)],
                );
            }
        });

        $label = AttendanceRequest::TYPES[$request->type];
        $this->activity->record($actor, self::MODULE, "Pengajuan {$label} Anda ".($approve ? 'disetujui' : 'ditolak').' oleh '.$actor->name.'.'.($note ? ' Catatan: '.$note : ''),
            null, '/absensi', $request->user, null, 'attendance.request.decided');
    }

    public function decideReview(AttendanceRecord $record, string $decision, User $actor, ?string $note): void
    {
        if ($record->review_status !== 'pending') {
            throw new AttendanceException('Absen ini sudah diputuskan.');
        }
        $approve = $decision === 'approve';
        $record->forceFill([
            'review_status' => $approve ? 'approved' : 'rejected',
            'status' => $approve ? $record->status : AttendanceRecord::ABSENT,
            'reviewed_by' => $actor->id,
            'reviewed_at' => now(),
            'review_note' => $note !== null ? mb_substr($note, 0, 500) : null,
        ])->save();
        if ($approve) {
            app(AttendanceSecurityService::class)->maybeAutoFace($record);
        }

        $date = $record->attendance_date->translatedFormat('d M Y');
        $this->activity->record($actor, self::MODULE, "Absen Anda {$date} ".($approve ? 'disetujui' : 'ditolak dan dihitung Alpha').' oleh '.$actor->name.'.'.($note ? ' Catatan: '.$note : ''),
            null, '/absensi', $record->user, null, 'attendance.review.decided');
    }

    // ---------------------------------------------------------------- koreksi manual

    /**
     * Input atau koreksi manual oleh Administrator, misalnya saat HP karyawan rusak. Alasan wajib dan tercatat di Riwayat Aktivitas.
     *
     * @param  array{status: string, check_in?: ?string, check_out?: ?string}  $data
     */
    public function manualSave(User $actor, User $user, string $date, array $data, string $reason): AttendanceRecord
    {
        $day = Carbon::parse($date, self::TZ)->startOfDay();
        if ($day->gt($this->today())) {
            throw new AttendanceException('Tanggal koreksi tidak boleh di masa depan.');
        }
        if (! array_key_exists($data['status'], AttendanceRecord::STATUS_LABELS)) {
            throw new AttendanceException('Status tidak dikenal.');
        }
        $in = $this->timeOn($day, $data['check_in'] ?? null);
        $out = $this->timeOn($day, $data['check_out'] ?? null);
        if ($out !== null && $in === null) {
            throw new AttendanceException('Isi jam masuk bila jam pulang diisi.');
        }
        if ($in !== null && $out !== null && $out->lte($in)) {
            throw new AttendanceException('Jam pulang harus setelah jam masuk.');
        }

        $status = $data['status'];
        $late = 0;
        if (in_array($status, [AttendanceRecord::ON_TIME, AttendanceRecord::LATE], true)) {
            if ($in === null) {
                throw new AttendanceException('Isi jam masuk untuk status Tepat Waktu atau Terlambat.');
            }
            [$status, $late] = $this->punctuality($user, $in, $day);
        }

        $record = $this->recordFor($user, $day) ?? new AttendanceRecord(['user_id' => $user->id, 'attendance_date' => $day->toDateString()]);
        $before = $record->exists ? $this->auditFields($record) : [];

        $work = $in !== null && $out !== null ? intdiv($out->getTimestamp() - $in->getTimestamp(), 60) : null;
        $workday = $this->isWorkday($day);
        $diffToEnd = $out !== null ? intdiv(Carbon::parse($day->toDateString().' '.$this->scheduleFor($user)['end'].':00', self::TZ)->getTimestamp() - $out->getTimestamp(), 60) : 0;
        $record->forceFill([
            'status' => $status,
            'check_in_at' => $in?->copy()->utc(),
            'check_out_at' => $out?->copy()->utc(),
            'late_minutes' => $late,
            'work_minutes' => $work !== null ? min(65000, max(0, $work)) : null,
            'early_leave_minutes' => $out !== null && $workday ? max(0, min(65000, $diffToEnd)) : 0,
            'overtime_minutes' => $out !== null && $workday ? max(0, min(65000, -$diffToEnd)) : 0,
            'review_status' => 'approved',
            'reviewed_by' => $actor->id,
            'reviewed_at' => now(),
            'review_note' => mb_substr('Koreksi manual: '.$reason, 0, 500),
            'is_manual' => true,
        ])->save();

        $after = $this->auditFields($record);
        $changes = [];
        foreach ($after as $key => $value) {
            if (($before[$key] ?? null) !== $value) {
                $changes[$key] = ['old' => $before[$key] ?? null, 'new' => $value];
            }
        }
        $changes['alasan'] = ['new' => mb_substr($reason, 0, 300)];
        try {
            RecordHistory::query()->create([
                'auditable_type' => 'absensi',
                'auditable_id' => (int) $record->id,
                'label' => mb_substr('Absensi '.$user->name.' · '.$day->translatedFormat('d M Y'), 0, 200),
                'event' => $before === [] ? RecordHistory::EVENT_CREATED : RecordHistory::EVENT_UPDATED,
                'actor_id' => $actor->id,
                'actor_name' => mb_substr((string) $actor->name, 0, 120),
                'route' => 'attendance.manual',
                'changes' => $changes,
            ]);
        } catch (Throwable) {
            // Riwayat tidak boleh menggagalkan koreksinya.
        }

        $this->activity->record($actor, self::MODULE, 'Absensi Anda '.$day->translatedFormat('d M Y').' dikoreksi oleh '.$actor->name.' menjadi '.AttendanceRecord::STATUS_LABELS[$status].'. Alasan: '.$reason,
            null, '/absensi', $user, null, 'attendance.manual');

        return $record;
    }

    /** @return array<string, ?string> */
    private function auditFields(AttendanceRecord $r): array
    {
        return [
            'status' => AttendanceRecord::STATUS_LABELS[$r->status] ?? $r->status,
            'check_in_at' => $r->check_in_at?->copy()->setTimezone(self::TZ)->format('H.i'),
            'check_out_at' => $r->check_out_at?->copy()->setTimezone(self::TZ)->format('H.i'),
            'late_minutes' => $r->late_minutes > 0 ? (string) $r->late_minutes : null,
        ];
    }

    private function timeOn(Carbon $day, ?string $hm): ?Carbon
    {
        if ($hm === null || preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $hm) !== 1) {
            return null;
        }

        return Carbon::parse($day->toDateString().' '.$hm.':00', self::TZ);
    }

    // ---------------------------------------------------------------- otomatis

    /** Tutup hari kerja: karyawan wajib absen tanpa catatan dan tanpa izin ditandai Alpha. */
    public function markAbsent(Carbon $day): int
    {
        if (! $this->isWorkday($day)) {
            return 0;
        }
        $dayEndUtc = $day->copy()->endOfDay()->utc();
        $count = 0;
        foreach ($this->subjects() as $user) {
            if ($user->created_at !== null && $user->created_at->gt($dayEndUtc)) {
                continue;
            }
            if ($this->recordFor($user, $day) !== null) {
                continue;
            }
            $leave = $this->approvedRequestOn($user, $day);
            AttendanceRecord::query()->create([
                'user_id' => $user->id,
                'attendance_date' => $day->toDateString(),
                'status' => $leave !== null ? $leave->type : AttendanceRecord::ABSENT,
                'mode' => $leave?->type === 'field' ? 'field' : 'office',
                'review_status' => 'approved',
                'note' => $leave !== null ? mb_substr(AttendanceRequest::TYPES[$leave->type].': '.$leave->reason, 0, 500) : 'Tidak absen sampai akhir hari.',
            ]);
            $count += $leave === null ? 1 : 0;
        }

        return $count;
    }

    /** Pengingat dan rekap sesuai jam di Kontrol Absensi. Dipanggil tiap menit, tiap jenis hanya sekali sehari. */
    public function tick(?Carbon $now = null): array
    {
        $now ??= $this->now();
        $today = $now->copy()->startOfDay();
        $s = $this->settings->all();
        $done = [];

        $due = function (string $hm, string $key) use ($now, $today): bool {
            $at = Carbon::parse($today->toDateString().' '.$hm.':00', self::TZ);
            if ($now->lt($at) || $now->gt($at->copy()->addMinutes(60))) {
                return false;
            }

            return Cache::add("attendance:{$key}:".$today->toDateString(), 1, now()->addDays(2));
        };

        // Backfill penutupan Alpha kemarin bila cron sempat berhenti pada pukul 23:55–23:59
        // dan kemarin merupakan hari kerja yang memiliki catatan absensi aktif.
        $yesterday = $today->copy()->subDay();
        if ($this->isWorkday($yesterday)
            && AttendanceRecord::query()->whereDate('attendance_date', $yesterday->toDateString())->exists()
            && Cache::add('attendance:close:'.$yesterday->toDateString(), 1, now()->addDays(2))) {
            $yesterdayMarked = $this->markAbsent($yesterday);
            if ($yesterdayMarked > 0) {
                $done['alpha_yesterday'] = $yesterdayMarked;
            }
        }

        if ($now->format('H:i') >= '23:55' && Cache::add('attendance:close:'.$today->toDateString(), 1, now()->addDays(2))) {
            $done['alpha'] = $this->markAbsent($today);
            try {
                $done['pings_pruned'] = app(AttendanceLiveService::class)->prune();
            } catch (Throwable) {
                // Pembersihan jejak lokasi dicoba lagi besok.
            }
        }
        try {
            $filled = app(AttendanceWarningService::class)->fillAiSummaries(2);
            if ($filled > 0) {
                $done['warning_ai'] = $filled;
            }
        } catch (Throwable) {
            // Ringkasan AI peringatan boleh menyusul.
        }
        try {
            $live = app(AttendanceSecurityService::class)->monitorLive($now);
            if ($live['out_alerts'] + $live['gps_alerts'] > 0) {
                $done['live_alerts'] = $live['out_alerts'] + $live['gps_alerts'];
            }
        } catch (Throwable) {
            // Pemantau lokasi dicoba lagi menit berikutnya.
        }
        if (! $s['notify_enabled'] || ! $this->isWorkday($today)) {
            return $done;
        }

        if ($due($s['reminder_in'], 'remind-in')) {
            $n = 0;
            foreach ($this->subjects() as $user) {
                if ($this->recordFor($user, $today) === null && $this->approvedRequestOn($user, $today) === null) {
                    $this->activity->record(null, self::MODULE, 'Pengingat: Anda belum absen masuk. Batas jam masuk '.$this->scheduleFor($user)['start'].' WIB.', null, '/absensi', $user, null, 'attendance.remind.in');
                    $n++;
                }
            }
            $done['remind_in'] = $n;
        }
        $alerted = $this->lateAlerts($now);
        if ($alerted > 0) {
            $done['late_alert'] = $alerted;
        }
        if ($due($s['recap_time'], 'recap')) {
            $text = $this->dailyRecapText($today);
            foreach (User::query()->where('is_active', true)->whereIn('role', [UserRole::Owner->value, UserRole::Administrator->value])->get() as $boss) {
                $this->activity->record(null, self::MODULE, $text, null, '/absensi?tab=tim', $boss, null, 'attendance.recap');
            }
            $done['recap'] = 1;
        }
        $out = $this->checkoutReminders($now, $s['reminder_out'], $s['end_time']);
        if ($out['remind'] + $out['escalate'] > 0) {
            $done['remind_out'] = $out['remind'];
            $done['checkout_late'] = $out['escalate'];
        }

        return $done;
    }

    /**
     * Pengingat absen pulang per karyawan, mengikuti jam pulang masing-masing.
     * Pengingat pertama memakai selisih Jam pengingat pulang dari jam pulang kantor, bawaan 5 menit.
     * Bila sudah lewat 60 menit dan belum absen pulang, karyawan diingatkan lagi dan Owner diberi tahu.
     *
     * @return array{remind: int, escalate: int}
     */
    public function checkoutReminders(Carbon $now, string $reminderOut, string $officeEnd): array
    {
        $today = $now->copy()->startOfDay();
        $officeEndAt = Carbon::parse($today->toDateString().' '.$officeEnd.':00', self::TZ);
        $offset = max(0, min(120, intdiv(Carbon::parse($today->toDateString().' '.$reminderOut.':00', self::TZ)->getTimestamp() - $officeEndAt->getTimestamp(), 60)));
        $result = ['remind' => 0, 'escalate' => 0];
        $open = AttendanceRecord::query()->whereDate('attendance_date', $today->toDateString())->whereNotNull('check_in_at')->whereNull('check_out_at')
            ->where('status', '!=', AttendanceRecord::ABSENT)->with('user')->get();
        foreach ($open as $r) {
            $user = $r->user;
            if ($user === null || ! $user->is_active || $r->review_status === 'rejected') {
                continue;
            }
            $end = $this->scheduleFor($user)['end'];
            $endAt = Carbon::parse($today->toDateString().' '.$end.':00', self::TZ);
            $late = intdiv($now->getTimestamp() - $endAt->getTimestamp(), 60);
            $day = $today->toDateString();
            if ($late >= $offset && $late < self::CHECKOUT_ESCALATE_MINUTES && Cache::add("attendance:remind-out:{$user->id}:{$day}", 1, now()->addDays(2))) {
                $this->activity->record(null, self::MODULE, 'Sudah jam pulang ('.str_replace(':', '.', $end).' WIB). Absen pulang dengan foto selfie sebelum meninggalkan kantor.', null, '/absensi', $user, null, 'attendance.remind.out');
                $result['remind']++;
            }
            if ($late >= self::CHECKOUT_ESCALATE_MINUTES && $late < 8 * 60 && Cache::add("attendance:checkout-late:{$user->id}:{$day}", 1, now()->addDays(2))) {
                $this->activity->record(null, self::MODULE, 'Anda belum absen pulang, sudah lewat '.$this->durationText($late).' dari jam pulang '.str_replace(':', '.', $end).' WIB. Absen pulang sekarang dengan foto.', null, '/absensi', $user, null, 'attendance.remind.out.late');
                $this->notifyReviewers(sprintf('%s belum absen pulang, sudah lewat %s dari jam pulang %s WIB.', $user->name, $this->durationText($late), str_replace(':', '.', $end)), 'attendance.checkout.missing');
                $result['escalate']++;
            }
        }

        return $result;
    }

    public function dailyRecapText(Carbon $day): string
    {
        $board = $this->board($day);
        $late = array_values(array_filter($board, fn (array $r): bool => $r['status'] === AttendanceRecord::LATE));
        $onTime = count(array_filter($board, fn (array $r): bool => $r['status'] === AttendanceRecord::ON_TIME));
        $pending = count(array_filter($board, fn (array $r): bool => $r['review_status'] === 'pending'));
        $missing = array_values(array_filter($board, fn (array $r): bool => $r['status'] === null));
        $off = count(array_filter($board, fn (array $r): bool => in_array($r['status'], [AttendanceRecord::EXCUSED, AttendanceRecord::SICK, AttendanceRecord::LEAVE, AttendanceRecord::FIELD], true)));

        $parts = ["Absensi {$day->translatedFormat('d M')}: {$onTime} tepat waktu", count($late).' terlambat'];
        if ($late !== []) {
            $parts[count($parts) - 1] .= ' ('.implode(', ', array_map(fn (array $r): string => $r['name'].' '.$r['late_minutes'].' menit', array_slice($late, 0, 5))).')';
        }
        if ($pending > 0) {
            $parts[] = "{$pending} perlu review foto";
        }
        if ($off > 0) {
            $parts[] = "{$off} izin, sakit, cuti, atau dinas luar";
        }
        $parts[] = count($missing).' belum absen'.($missing !== [] ? ' ('.implode(', ', array_map(fn (array $r): string => $r['name'], array_slice($missing, 0, 5))).')' : '');

        return implode(', ', $parts).'.';
    }

    /**
     * Papan hari ini: satu baris per akun wajib absen, juga yang belum absen.
     *
     * @return list<array<string, mixed>>
     */
    public function board(Carbon $day): array
    {
        $records = AttendanceRecord::query()->whereDate('attendance_date', $day->toDateString())->get()->keyBy('user_id');
        $rows = [];
        foreach ($this->subjects() as $user) {
            $r = $records->get($user->id);
            $rows[] = [
                'user_id' => $user->id,
                'name' => (string) $user->name,
                'status' => $r?->status,
                'late_minutes' => (int) ($r?->late_minutes ?? 0),
                'review_status' => $r?->review_status,
                'record' => $r,
            ];
        }

        return $rows;
    }

    /** Jam peringatan telat untuk akun ini, misalnya 09.30 bila jam masuk 09.00 dan batas peringatan 30 menit. */
    public function lateAlertAt(User $user, Carbon $day): Carbon
    {
        return Carbon::parse($day->toDateString().' '.$this->scheduleFor($user)['start'].':00', self::TZ)
            ->addMinutes((int) $this->settings->get('late_alert_minutes'));
    }

    /**
     * Status peringatan hari ini untuk satu akun: late_missing bila sudah lewat jam peringatan dan belum absen,
     * late bila sudah lewat jam masuk dan belum absen, null bila aman.
     */
    public function alertState(User $user, ?Carbon $now = null): ?string
    {
        $now ??= $this->now();
        $today = $now->copy()->startOfDay();
        if (! $this->isSubject($user) || ! $this->isWorkday($today) || $this->recordFor($user, $today) !== null || $this->approvedRequestOn($user, $today) !== null) {
            return null;
        }
        $start = Carbon::parse($today->toDateString().' '.$this->scheduleFor($user)['start'].':00', self::TZ);
        $end = Carbon::parse($today->toDateString().' '.$this->scheduleFor($user)['end'].':00', self::TZ);
        if ($now->lte($start) || $now->gte($end)) {
            return null;
        }

        return $now->gte($this->lateAlertAt($user, $today)) ? 'late_missing' : 'late';
    }

    /**
     * Lewat jam masuk ditambah batas peringatan, misalnya 09.30, karyawan yang belum absen mendapat peringatan merah,
     * dan Owner mendapat satu daftar. Masing-masing hanya sekali sehari.
     */
    public function lateAlerts(Carbon $now): int
    {
        if (! $this->settings->get('notify_enabled') || ! $this->isWorkday($now->copy()->startOfDay())) {
            return 0;
        }
        $today = $now->copy()->startOfDay();
        $names = [];
        foreach ($this->subjects() as $user) {
            if ($this->alertState($user, $now) !== 'late_missing') {
                continue;
            }
            $at = $this->lateAlertAt($user, $today);
            if ($now->gt($at->copy()->addMinutes(90)) || ! Cache::add('attendance:late-alert:'.$user->id.':'.$today->toDateString(), 1, now()->addDays(2))) {
                continue;
            }
            $start = $this->scheduleFor($user)['start'];
            $this->activity->record(null, self::MODULE, sprintf(
                'Peringatan: sudah lewat %s WIB dan Anda belum absen masuk. Jam masuk %s WIB, jadi Anda sudah terlambat %d menit. Segera absen di aplikasi.',
                $at->format('H.i'), $start, (int) $this->settings->get('late_alert_minutes'),
            ), null, '/absensi', $user, null, 'attendance.alert.late');
            $names[] = (string) $user->name;
        }
        if ($names !== [] && Cache::add('attendance:late-alert-owner:'.$today->toDateString().':'.md5(implode(',', $names)), 1, now()->addDays(2))) {
            $this->notifyOwners(sprintf('Lewat batas peringatan, %d karyawan belum absen masuk: %s.', count($names), implode(', ', array_slice($names, 0, 8))), 'attendance.alert.missing');
        }

        return count($names);
    }

    // ---------------------------------------------------------------- notifikasi dan file

    /** Kabar untuk Owner saja, misalnya pengajuan yang menunggu keputusan dan peringatan telat. */
    public function notifyOwners(string $message, string $action, string $link = '/absensi?tab=tim'): void
    {
        foreach (User::query()->where('is_active', true)->where('role', UserRole::Owner->value)->get() as $owner) {
            $this->activity->record(null, self::MODULE, $message, null, $link, $owner, null, $action);
        }
    }

    public function notifyReviewers(string $message, string $action): void
    {
        $users = User::query()->where('is_active', true)->get()->filter(fn (User $u): bool => $this->canReview($u));
        foreach ($users as $u) {
            $this->activity->record(null, self::MODULE, $message, null, '/absensi?tab=tim', $u, null, $action);
        }
    }

    public function storePhoto(UploadedFile $file, string $dir, string $prefix): string
    {
        $ext = match (strtolower((string) $file->getMimeType())) {
            'image/png' => 'png',
            'image/webp' => 'webp',
            'application/pdf' => 'pdf',
            default => 'jpg',
        };
        $path = $file->storeAs($dir, $prefix.'-'.Str::lower(Str::random(10)).'.'.$ext, 'local');
        if (! is_string($path) || $path === '') {
            throw new AttendanceException('Foto gagal disimpan. Coba lagi.');
        }

        return $path;
    }

    /** Hapus file foto absen yang lebih lama dari batas simpan. Angka absen tetap tersimpan. */
    public function prunePhotos(bool $dryRun = false): int
    {
        $cutoff = $this->today()->subDays($this->settings->retentionDays())->toDateString();
        $count = 0;
        AttendanceRecord::query()->whereDate('attendance_date', '<', $cutoff)
            ->where(fn ($q) => $q->whereNotNull('check_in_photo_path')->orWhereNotNull('check_out_photo_path'))
            ->orderBy('id')->chunkById(500, function ($rows) use (&$count, $dryRun): void {
                foreach ($rows as $r) {
                    foreach (['check_in_photo_path', 'check_out_photo_path'] as $col) {
                        if ($r->{$col} !== null) {
                            $count++;
                            if (! $dryRun) {
                                Storage::disk('local')->delete($r->{$col});
                            }
                        }
                    }
                    if (! $dryRun) {
                        $r->forceFill(['check_in_photo_path' => null, 'check_out_photo_path' => null])->saveQuietly();
                    }
                }
            });
        AttendanceRequest::query()->whereDate('end_date', '<', $cutoff)->whereNotNull('attachment_path')->orderBy('id')
            ->chunkById(500, function ($rows) use (&$count, $dryRun): void {
                foreach ($rows as $r) {
                    $count++;
                    if (! $dryRun) {
                        Storage::disk('local')->delete($r->attachment_path);
                        $r->forceFill(['attachment_path' => null])->saveQuietly();
                    }
                }
            });

        return $count;
    }

    public function diskUsageBytes(): int
    {
        $disk = Storage::disk('local');
        $total = 0;
        try {
            foreach ($disk->allFiles('attendance') as $file) {
                $total += (int) $disk->size($file);
            }
        } catch (Throwable) {
            return $total;
        }

        return $total;
    }

    private function failKey(User $user, Carbon $day): string
    {
        return 'attendance:ai-fail:'.$user->id.':'.$day->toDateString();
    }

    private function bumpFailedAttempts(User $user, Carbon $day): int
    {
        $key = $this->failKey($user, $day);
        Cache::add($key, 0, now()->addDays(2));

        return (int) Cache::increment($key);
    }
}
