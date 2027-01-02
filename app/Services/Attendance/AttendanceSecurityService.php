<?php

namespace App\Services\Attendance;

use App\Models\AttendanceCheckoutRequest;
use App\Models\AttendancePing;
use App\Models\AttendanceProfile;
use App\Models\AttendanceRecord;
use App\Models\User;
use App\Services\ActivityService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Penutup celah absensi.
 * - Satu akun satu HP absen: HP pertama yang dipakai absen otomatis terdaftar. HP lain tetap bisa absen, tapi masuk antrean cek Owner.
 * - Foto acuan wajah: diambil otomatis dari absen pertama yang lolos, lalu AI membandingkan wajah di setiap absen kantor.
 * - Tantangan gerakan acak di setiap absen masuk, supaya foto dari layar atau foto lama tidak bisa dipakai.
 * - Pengajuan jam pulang untuk hari yang lupa absen pulang, paling lama 3 hari ke belakang, diputuskan Owner.
 * - Pemantau tiap menit: menit di luar zona kantor, menit lokasi mati, dan notifikasi ke Owner bila melewati batas.
 */
class AttendanceSecurityService
{
    public const CHALLENGES = [
        'Angkat 2 jari membentuk huruf V di samping wajah',
        'Acungkan jempol di samping wajah',
        'Tunjukkan telapak tangan terbuka di samping wajah',
        'Angkat 3 jari di samping wajah',
        'Tunjuk ke atas dengan 1 jari di samping wajah',
    ];

    public const CHALLENGE_TTL_MINUTES = 15;

    public const CHECKOUT_FIX_DAYS = 3;

    public function __construct(
        private readonly AttendanceService $attendance,
        private readonly AttendanceSettings $settings,
        private readonly ActivityService $activity,
    ) {}

    public function profile(User $user): ?AttendanceProfile
    {
        return AttendanceProfile::query()->where('user_id', $user->id)->first();
    }

    private function profileFor(User $user): AttendanceProfile
    {
        return AttendanceProfile::query()->firstOrCreate(['user_id' => $user->id]);
    }

    // ---------------------------------------------------------------- HP absen

    /** Kode HP dari browser atau aplikasi disimpan sebagai sidik acak, tidak pernah disimpan mentah. */
    public static function hashDevice(mixed $raw): ?string
    {
        if (! is_string($raw) || preg_match('/^[A-Za-z0-9-]{16,64}$/', $raw) !== 1) {
            return null;
        }

        return hash('sha256', 'absen-hp|'.$raw);
    }

    /** Label singkat HP dari User-Agent, misalnya Aplikasi CRM Junso di Android. */
    public static function deviceLabel(?string $userAgent, string $source): string
    {
        $ua = (string) $userAgent;
        $os = match (true) {
            str_contains($ua, 'Android') => 'Android',
            str_contains($ua, 'iPhone') || str_contains($ua, 'iPad') => 'iPhone',
            str_contains($ua, 'Windows') => 'Windows',
            str_contains($ua, 'Mac OS') => 'Mac',
            str_contains($ua, 'Linux') => 'Linux',
            default => 'perangkat lain',
        };

        return ($source === 'android' ? 'Aplikasi CRM Junso' : 'Browser').' di '.$os;
    }

    /**
     * Cek HP saat absen masuk.
     * ok = HP terdaftar, first = HP pertama dan langsung didaftarkan, new = HP lain, missing = kode HP tidak terkirim padahal sudah ada HP terdaftar,
     * none = belum ada HP terdaftar dan kode HP tidak terkirim, off = aturan mati.
     *
     * shared = belum ada HP terdaftar, tetapi HP ini milik atau sudah dipakai akun lain, jadi tidak didaftarkan otomatis.
     * shared_with berisi nama akun lain yang memakai HP yang sama, untuk semua keadaan selain off dan none.
     *
     * @return array{state: string, hash: ?string, registered_label: ?string, shared_with: list<string>}
     */
    public function deviceCheck(User $user, mixed $raw, string $label, ?Carbon $day = null): array
    {
        $hash = self::hashDevice($raw);
        if (! $this->settings->get('device_lock')) {
            return ['state' => 'off', 'hash' => $hash, 'registered_label' => null, 'shared_with' => []];
        }
        $shared = $hash !== null ? $this->sharedDeviceUsers($user, $hash, $day ?? now(AttendanceService::TZ)) : [];
        $profile = $this->profile($user);
        if ($profile?->device_hash === null) {
            if ($hash === null) {
                return ['state' => 'none', 'hash' => null, 'registered_label' => null, 'shared_with' => []];
            }
            // HP milik akun lain tidak boleh otomatis menjadi HP absen akun ini: celah titip absen.
            if ($shared !== []) {
                return ['state' => 'shared', 'hash' => $hash, 'registered_label' => null, 'shared_with' => $shared];
            }
            $this->profileFor($user)->forceFill(['device_hash' => $hash, 'device_label' => mb_substr($label, 0, 120), 'device_set_at' => now()])->save();

            return ['state' => 'first', 'hash' => $hash, 'registered_label' => $label, 'shared_with' => []];
        }
        if ($hash !== null && hash_equals($profile->device_hash, $hash)) {
            return ['state' => 'ok', 'hash' => $hash, 'registered_label' => $profile->device_label, 'shared_with' => $shared];
        }

        return ['state' => $hash === null ? 'missing' : 'new', 'hash' => $hash, 'registered_label' => $profile->device_label, 'shared_with' => $shared];
    }

    /**
     * Nama akun aktif lain yang memakai HP yang sama: HP itu terdaftar sebagai HP absennya,
     * atau dipakai absen masuk akun tersebut di hari yang sama.
     *
     * @return list<string>
     */
    public function sharedDeviceUsers(User $user, string $hash, Carbon $day): array
    {
        $registered = AttendanceProfile::query()->where('device_hash', $hash)->where('user_id', '!=', $user->id)->pluck('user_id');
        $usedToday = AttendanceRecord::query()->where('check_in_device', $hash)->where('user_id', '!=', $user->id)
            ->whereDate('attendance_date', $day->toDateString())->pluck('user_id');
        $ids = $registered->merge($usedToday)->unique()->values();
        if ($ids->isEmpty()) {
            return [];
        }

        return User::query()->whereIn('id', $ids)->where('is_active', true)->orderBy('name')->pluck('name')->map(fn ($n): string => (string) $n)->values()->all();
    }

    /** Daftarkan HP dari satu catatan absen sebagai HP absen karyawan itu, misalnya saat HP lama rusak. */
    public function registerDeviceFromRecord(AttendanceRecord $record, User $actor): void
    {
        $hash = (string) $record->check_in_device;
        if (strlen($hash) !== 64) {
            throw new AttendanceException('Absen ini tidak membawa kode HP, jadi HP-nya tidak bisa didaftarkan.');
        }
        $user = $record->user;
        $label = (string) (($record->ai_raw_json ?? [])['device_label'] ?? 'HP baru');
        $this->profileFor($user)->forceFill(['device_hash' => $hash, 'device_label' => mb_substr($label, 0, 120), 'device_set_at' => now()])->save();
        $this->markRecord($record, 'device_registered_at');
        $this->activity->record($actor, AttendanceService::MODULE, 'HP absen Anda diganti ke '.$label.' oleh '.$actor->name.'. Absen berikutnya dari HP ini langsung sah.',
            null, '/absensi', $user, null, 'attendance.device.registered');
    }

    public function resetDevice(User $user, User $actor): void
    {
        $profile = $this->profile($user);
        if ($profile === null || $profile->device_hash === null) {
            throw new AttendanceException('Akun ini belum punya HP absen terdaftar.');
        }
        $profile->forceFill(['device_hash' => null, 'device_label' => null, 'device_set_at' => null])->save();
        $this->activity->record($actor, AttendanceService::MODULE, 'HP absen Anda direset oleh '.$actor->name.'. HP yang dipakai absen berikutnya otomatis terdaftar.',
            null, '/absensi', $user, null, 'attendance.device.reset');
    }

    // ---------------------------------------------------------------- foto acuan wajah

    public function facePath(User $user): ?string
    {
        $path = $this->profile($user)?->face_photo_path;

        return $path !== null && Storage::disk('local')->exists($path) ? $path : null;
    }

    /** Salin foto absen masuk menjadi foto acuan wajah. Salinan tidak ikut terhapus saat foto absen lama dibersihkan. */
    public function setFaceFromRecord(AttendanceRecord $record, ?User $actor): void
    {
        $disk = Storage::disk('local');
        $source = (string) $record->check_in_photo_path;
        if ($source === '' || ! $disk->exists($source)) {
            throw new AttendanceException('Foto absen ini sudah tidak ada, jadi tidak bisa dijadikan foto acuan wajah.');
        }
        $ext = strtolower(pathinfo($source, PATHINFO_EXTENSION)) ?: 'jpg';
        $target = 'attendance/faces/'.$record->user_id.'-'.Str::lower(Str::random(12)).'.'.$ext;
        if (! $disk->copy($source, $target)) {
            throw new AttendanceException('Foto acuan wajah gagal disimpan. Coba lagi.');
        }
        $profile = $this->profileFor($record->user);
        $old = $profile->face_photo_path;
        $profile->forceFill(['face_photo_path' => $target, 'face_set_at' => now(), 'face_set_by' => $actor?->id])->save();
        if ($old !== null && $old !== $target) {
            $disk->delete($old);
        }
        $this->markRecord($record, 'face_reference_set_at');
        if ($actor !== null) {
            $this->activity->record($actor, AttendanceService::MODULE, 'Foto acuan wajah absen Anda diganti oleh '.$actor->name.' memakai foto absen '.$record->attendance_date->translatedFormat('d M Y').'.',
                null, '/absensi', $record->user, null, 'attendance.face.set');
        }
    }

    /** Tandai absen ini sudah dipakai untuk HP absen atau foto acuan, supaya tombolnya tidak muncul lagi. */
    private function markRecord(AttendanceRecord $record, string $key): void
    {
        $raw = $record->ai_raw_json ?? [];
        $raw[$key] = now()->toIso8601String();
        $record->forceFill(['ai_raw_json' => $raw])->save();
    }

    /** Foto acuan dibuat otomatis dari absen kantor pertama yang sah dan wajahnya terlihat. */
    public function maybeAutoFace(AttendanceRecord $record): void
    {
        if (! $this->settings->get('face_match') || $record->mode !== 'office' || $record->review_status !== 'approved'
            || $record->ai_face_detected !== true || $record->user === null || $this->facePath($record->user) !== null) {
            return;
        }
        // Absen dari HP yang belum terdaftar tidak boleh menjadi foto acuan.
        if (in_array(($record->ai_raw_json ?? [])['device_state'] ?? null, ['new', 'missing', 'shared'], true)) {
            return;
        }
        try {
            $this->setFaceFromRecord($record, null);
        } catch (Throwable) {
            // Foto acuan dicoba lagi di absen berikutnya.
        }
    }

    public function clearFace(User $user, User $actor): void
    {
        $profile = $this->profile($user);
        if ($profile === null || $profile->face_photo_path === null) {
            throw new AttendanceException('Akun ini belum punya foto acuan wajah.');
        }
        Storage::disk('local')->delete($profile->face_photo_path);
        $profile->forceFill(['face_photo_path' => null, 'face_set_at' => null, 'face_set_by' => null])->save();
        $this->activity->record($actor, AttendanceService::MODULE, 'Foto acuan wajah absen Anda dihapus oleh '.$actor->name.'. Absen kantor berikutnya yang sah menjadi foto acuan baru.',
            null, '/absensi', $user, null, 'attendance.face.cleared');
    }

    // ---------------------------------------------------------------- tantangan gerakan

    /** Tantangan baru setiap kali kamera absen masuk dibuka, berlaku 15 menit. */
    public function issueChallenge(User $user): ?string
    {
        if (! $this->settings->get('liveness_challenge')) {
            return null;
        }
        $text = self::CHALLENGES[random_int(0, count(self::CHALLENGES) - 1)];
        Cache::put($this->challengeKey($user), $text, now()->addMinutes(self::CHALLENGE_TTL_MINUTES));

        return $text;
    }

    public function challengeFor(User $user): ?string
    {
        $text = Cache::get($this->challengeKey($user));

        return is_string($text) && in_array($text, self::CHALLENGES, true) ? $text : null;
    }

    public function forgetChallenge(User $user): void
    {
        Cache::forget($this->challengeKey($user));
    }

    private function challengeKey(User $user): string
    {
        return 'attendance:challenge:'.$user->id;
    }

    // ---------------------------------------------------------------- lupa absen pulang

    /**
     * Hari yang lupa absen pulang dalam 3 hari terakhir, tanpa hari ini.
     *
     * @return list<array<string, mixed>>
     */
    public function checkoutCandidates(User $user): array
    {
        $today = $this->attendance->today();
        $records = AttendanceRecord::query()->where('user_id', $user->id)
            ->whereDate('attendance_date', '>=', $today->copy()->subDays(self::CHECKOUT_FIX_DAYS)->toDateString())
            ->whereDate('attendance_date', '<', $today->toDateString())
            ->whereNotNull('check_in_at')->whereNull('check_out_at')
            ->orderByDesc('attendance_date')->get();
        if ($records->isEmpty()) {
            return [];
        }
        $requests = AttendanceCheckoutRequest::query()->whereIn('attendance_record_id', $records->pluck('id'))->latest('id')->get()->groupBy('attendance_record_id');
        $tz = AttendanceService::TZ;

        return $records->map(function (AttendanceRecord $r) use ($requests, $tz): array {
            $last = $requests->get($r->id)?->first();

            return [
                'record_id' => (int) $r->id,
                'date' => $r->attendance_date->toDateString(),
                'date_label' => $r->attendance_date->translatedFormat('l, d M Y'),
                'check_in' => $r->check_in_at->copy()->setTimezone($tz)->format('H:i'),
                'schedule_end' => $this->attendance->scheduleFor($r->user)['end'],
                'request' => $last !== null ? ['status' => $last->status, 'time' => $last->check_out_time, 'note' => $last->decision_note] : null,
            ];
        })->values()->all();
    }

    public function submitCheckoutFix(User $user, int $recordId, string $time, string $reason): AttendanceCheckoutRequest
    {
        $candidate = collect($this->checkoutCandidates($user))->firstWhere('record_id', $recordId);
        if ($candidate === null) {
            throw new AttendanceException('Hari itu tidak bisa diajukan. Jam pulang hanya bisa diajukan untuk '.self::CHECKOUT_FIX_DAYS.' hari terakhir yang lupa absen pulang.');
        }
        if (in_array($candidate['request']['status'] ?? null, ['pending', 'approved'], true)) {
            throw new AttendanceException('Jam pulang hari itu sudah diajukan.');
        }
        if (preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $time) !== 1 || $time <= $candidate['check_in']) {
            throw new AttendanceException('Jam pulang harus setelah jam masuk '.str_replace(':', '.', $candidate['check_in']).' WIB.');
        }
        $reason = trim($reason);
        if (mb_strlen($reason) < 5) {
            throw new AttendanceException('Tulis alasan minimal 5 huruf.');
        }

        $request = AttendanceCheckoutRequest::query()->create([
            'user_id' => $user->id,
            'attendance_record_id' => $recordId,
            'check_out_time' => $time,
            'reason' => mb_substr($reason, 0, 500),
        ]);
        $this->attendance->notifyOwners(sprintf('%s lupa absen pulang %s dan mengajukan jam pulang %s WIB. Alasan: %s', $user->name, $candidate['date_label'], str_replace(':', '.', $time), mb_substr($reason, 0, 160)),
            'attendance.checkout-fix.pending');

        return $request;
    }

    public function decideCheckoutFix(AttendanceCheckoutRequest $request, string $decision, User $actor, ?string $note): void
    {
        if (! $this->attendance->canDecideRequest($actor)) {
            throw new AttendanceException('Pengajuan jam pulang hanya bisa disetujui atau ditolak Owner.');
        }
        if ($request->status !== 'pending') {
            throw new AttendanceException('Pengajuan ini sudah diputuskan.');
        }
        $approve = $decision === 'approve';
        $record = $request->record;
        if ($approve && ($record === null || $record->check_in_at === null)) {
            throw new AttendanceException('Catatan absen hari itu sudah tidak ada.');
        }

        DB::transaction(function () use ($request, $approve, $actor, $note, $record): void {
            $request->forceFill([
                'status' => $approve ? 'approved' : 'rejected',
                'decided_by' => $actor->id,
                'decided_at' => now(),
                'decision_note' => $note !== null ? mb_substr($note, 0, 500) : null,
            ])->save();
            if (! $approve || $record->check_out_at !== null) {
                return;
            }
            $tz = AttendanceService::TZ;
            $day = Carbon::parse($record->attendance_date->toDateString(), $tz)->startOfDay();
            $out = Carbon::parse($day->toDateString().' '.$request->check_out_time.':00', $tz);
            $end = Carbon::parse($day->toDateString().' '.$this->attendance->scheduleFor($record->user)['end'].':00', $tz);
            $workday = $this->attendance->isWorkday($day);
            $diffToEnd = intdiv($end->getTimestamp() - $out->getTimestamp(), 60);
            $record->forceFill([
                'check_out_at' => $out->copy()->utc(),
                'work_minutes' => (int) min(65000, max(0, intdiv($out->getTimestamp() - $record->check_in_at->getTimestamp(), 60))),
                'early_leave_minutes' => $workday ? max(0, min(65000, $diffToEnd)) : 0,
                'overtime_minutes' => $workday ? max(0, min(65000, -$diffToEnd)) : 0,
                'note' => mb_substr(trim(($record->note ? $record->note.' ' : '').'Jam pulang '.str_replace(':', '.', $request->check_out_time).' diajukan karena lupa absen pulang, disetujui '.$actor->name.'.'), 0, 500),
            ])->save();
        });

        $this->activity->record($actor, AttendanceService::MODULE, 'Pengajuan jam pulang '.str_replace(':', '.', $request->check_out_time).' WIB untuk '.$record?->attendance_date?->translatedFormat('d M Y').' '.($approve ? 'disetujui' : 'ditolak').' oleh '.$actor->name.'.'.($note ? ' Catatan: '.$note : ''),
            null, '/absensi', $request->user, null, 'attendance.checkout-fix.decided');
    }

    /** @return list<array<string, mixed>> pengajuan jam pulang yang menunggu Owner */
    public function pendingCheckoutFixes(): array
    {
        $tz = AttendanceService::TZ;

        return AttendanceCheckoutRequest::query()->with(['user:id,name', 'record'])->where('status', 'pending')->orderBy('id')->limit(50)->get()
            ->filter(fn (AttendanceCheckoutRequest $r): bool => $r->record !== null)
            ->map(fn (AttendanceCheckoutRequest $r): array => [
                'id' => (int) $r->id,
                'user' => $r->user?->name,
                'date_label' => $r->record->attendance_date->translatedFormat('l, d M Y'),
                'check_in' => $r->record->check_in_at?->copy()->setTimezone($tz)->format('H.i'),
                'check_out' => str_replace(':', '.', $r->check_out_time),
                'reason' => $r->reason,
                'created_at' => $r->created_at?->copy()->setTimezone($tz)->translatedFormat('d M H.i'),
            ])->values()->all();
    }

    // ---------------------------------------------------------------- pemantau tiap menit

    /**
     * Dipanggil tiap menit dari tick. Menghitung menit di luar zona dan menit lokasi mati untuk karyawan yang sedang bekerja,
     * lalu mengabari Owner sekali per kejadian bila melewati batas di Kontrol Absensi.
     *
     * @return array{out_alerts: int, gps_alerts: int}
     */
    public function monitorLive(Carbon $now): array
    {
        $done = ['out_alerts' => 0, 'gps_alerts' => 0];
        if (! $this->settings->get('live_tracking')) {
            return $done;
        }
        $s = $this->settings->all();
        $tz = AttendanceService::TZ;
        $today = $now->copy()->startOfDay();
        $records = AttendanceRecord::query()->whereDate('attendance_date', $today->toDateString())
            ->whereNotNull('check_in_at')
            ->whereNull('check_out_at')
            ->where('status', '!=', AttendanceRecord::ABSENT)
            ->where('review_status', '!=', 'rejected')
            ->with(['user', 'location'])->get();

        foreach ($records as $r) {
            $user = $r->user;
            if ($user === null || ! $user->is_active || ! Cache::add('attendance:live-minute:'.$r->id.':'.$now->format('YmdHi'), 1, now()->addMinutes(5))) {
                continue;
            }
            $sch = $this->attendance->scheduleFor($user);
            $end = Carbon::parse($today->toDateString().' '.$sch['end'].':00', $tz);
            $workHours = $now->lt($end);
            $native = in_array($r->live_source ?? $r->check_in_source, ['android', 'background'], true);
            $seen = $r->live_seen_at ?? $r->live_at ?? $r->check_in_at;
            $age = $seen !== null ? $now->getTimestamp() - $seen->getTimestamp() : null;
            $fresh = $age !== null && $age <= AttendanceLiveService::STALE_SECONDS;
            $out = $r->mode === 'office' && $fresh && $r->live_zone === 'out';

            $changes = [];
            if ($out && $workHours) {
                $changes['out_zone_minutes'] = min(65000, (int) $r->out_zone_minutes + 1);
            }
            if ($native && ! $fresh && $workHours) {
                $changes['gps_off_minutes'] = min(65000, (int) $r->gps_off_minutes + 1);
            }
            if ($changes !== []) {
                $r->forceFill($changes)->saveQuietly();
            }

            if ($out && $workHours && $s['out_zone_alert_minutes'] > 0) {
                $since = $this->outSince($r);
                $minutes = $since !== null ? intdiv($now->getTimestamp() - $since->getTimestamp(), 60) : 0;
                if ($since !== null && $minutes >= $s['out_zone_alert_minutes'] && Cache::add('attendance:out-alert:'.$r->id.':'.$since->getTimestamp(), 1, now()->addDays(2))) {
                    $this->attendance->notifyOwners(sprintf('%s sudah %d menit di luar zona kantor sejak %s WIB, sekitar %s m dari %s.',
                        $user->name, $minutes, $since->copy()->setTimezone($tz)->format('H.i'), number_format((int) $r->live_distance_m, 0, ',', '.'), $r->location?->name ?? 'kantor'),
                        'attendance.live.out-zone');
                    $done['out_alerts']++;
                }
            }

            if ($native && $workHours && $seen !== null && $s['gps_off_alert_minutes'] > 0 && $age >= $s['gps_off_alert_minutes'] * 60
                && Cache::add('attendance:gps-alert:'.$r->id.':'.$seen->getTimestamp(), 1, now()->addDays(2))) {
                $at = $seen->copy()->setTimezone($tz)->format('H.i');
                $this->attendance->notifyOwners(sprintf('Lokasi %s tidak terkirim sejak %s WIB, sudah %d menit. GPS, data internet, atau HP kemungkinan dimatikan.', $user->name, $at, intdiv($age, 60)),
                    'attendance.live.gps-off');
                $this->activity->record(null, AttendanceService::MODULE, 'Lokasi kerja Anda tidak terkirim sejak '.$at.' WIB. Nyalakan GPS dan data internet, lalu buka aplikasi CRM Junso.',
                    null, '/absensi', $user, null, 'attendance.live.gps-off-self');
                $done['gps_alerts']++;
            }
        }

        return $done;
    }

    /** Awal kejadian di luar zona: titik keluar zona pertama setelah titik terakhir di dalam zona. */
    private function outSince(AttendanceRecord $r): ?Carbon
    {
        $lastIn = AttendancePing::query()->where('attendance_record_id', $r->id)->where('zone', '!=', 'out')->max('recorded_at');
        $first = AttendancePing::query()->where('attendance_record_id', $r->id)->where('zone', 'out')
            ->when($lastIn !== null, fn ($q) => $q->where('recorded_at', '>', $lastIn))->min('recorded_at');

        return $first !== null ? Carbon::parse($first, 'UTC') : null;
    }
}
