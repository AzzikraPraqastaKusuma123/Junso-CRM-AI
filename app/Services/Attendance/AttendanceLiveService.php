<?php

namespace App\Services\Attendance;

use App\Models\AttendanceLocation;
use App\Models\AttendancePing;
use App\Models\AttendanceRecord;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Titik karyawan real time untuk peta langsung Owner.
 *
 * Hanya berjalan antara absen masuk dan absen pulang di hari itu, lalu berhenti sendiri.
 * Algoritma:
 * - Bacaan dengan akurasi lebih buruk dari batas dibuang, supaya titik tidak melompat.
 * - Jarak ke kantor dihitung dengan Haversine di server.
 * - Histeresis zona: masuk zona langsung dihitung; keluar zona baru dihitung bila jarak melebihi radius ditambah
 *   akurasi GPS dan terbaca dua kali berturut-turut, supaya titik tidak berkedip saat GPS goyang di dalam gedung.
 * - Jejak hanya disimpan bila zona berubah, bergeser minimal 20 m, atau sudah 55 detik sejak titik terakhir.
 * - Jejak dihapus setelah 30 hari.
 */
class AttendanceLiveService
{
    public const INTERVAL_SECONDS = 60;

    public const MIN_MOVE_METERS = 20;

    public const STALE_SECONDS = 300;

    public const KEEP_DAYS = 30;

    private const OUT_CONFIRM = 2;

    public function __construct(
        private readonly AttendanceService $attendance,
        private readonly AttendanceSettings $settings,
    ) {}

    /** Batas akurasi titik real time: tidak lebih ketat dari 150 m supaya GPS di dalam ruangan tetap terbaca. */
    public function accuracyLimit(): int
    {
        return max(150, (int) $this->settings->get('max_accuracy_m'));
    }

    /** Apakah akun ini sedang wajib membagikan lokasi: sudah absen masuk hari ini dan belum absen pulang. */
    public function activeRecord(User $user): ?AttendanceRecord
    {
        if (! $this->settings->get('live_tracking') || ! $this->attendance->isSubject($user)) {
            return null;
        }
        $record = $this->attendance->recordFor($user);

        return $record !== null
            && $record->check_in_at !== null
            && $record->check_out_at === null
            && $record->status !== AttendanceRecord::ABSENT
            && $record->review_status !== 'rejected'
            ? $record
            : null;
    }

    /**
     * Terima satu titik dari HP karyawan.
     *
     * @param  array{lat?: mixed, lng?: mixed, accuracy?: mixed, mock?: mixed, source?: mixed}  $input
     * @return array<string, mixed>
     */
    public function ping(User $user, array $input): array
    {
        $record = $this->activeRecord($user);
        if ($record === null) {
            $today = $this->attendance->recordFor($user);

            return ['tracking' => false, 'reason' => match (true) {
                ! $this->settings->get('live_tracking') => 'dimatikan',
                $today?->check_out_at !== null => 'sudah_pulang',
                default => 'belum_masuk',
            }];
        }

        $lat = is_numeric($input['lat'] ?? null) ? (float) $input['lat'] : null;
        $lng = is_numeric($input['lng'] ?? null) ? (float) $input['lng'] : null;
        $accuracy = is_numeric($input['accuracy'] ?? null) ? (int) round((float) $input['accuracy']) : null;
        if ($lat === null || $lng === null || abs($lat) > 90 || abs($lng) > 180 || $accuracy === null) {
            throw new AttendanceException('Titik lokasi tidak valid.');
        }
        $base = ['tracking' => true, 'interval' => self::INTERVAL_SECONDS, 'min_move' => self::MIN_MOVE_METERS];
        $now = $this->attendance->now();
        if ($accuracy > $this->accuracyLimit()) {
            // HP masih mengirim lokasi walau kurang akurat, jadi tidak dihitung lokasi mati.
            $record->forceFill(['live_seen_at' => $now->copy()->utc()])->saveQuietly();

            return [...$base, 'ignored' => 'akurasi', 'zone' => $record->live_zone];
        }

        $mock = filter_var($input['mock'] ?? null, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        $source = in_array($input['source'] ?? null, ['android', 'background', 'browser'], true) ? (string) $input['source'] : 'browser';
        if ($mock === true && Cache::add('attendance:mock-live:'.$record->id, 1, now()->addDays(2))) {
            $this->attendance->notifyOwners(sprintf('%s memakai lokasi palsu atau aplikasi Fake GPS saat jam kerja, terdeteksi pukul %s WIB.', $user->name, $now->format('H.i')), 'attendance.live.mock');
        }

        $location = $record->location ?? $this->attendance->nearestLocation($lat, $lng)[0];
        [$zone, $streak, $distance] = $this->zone($record, $location, $lat, $lng, $accuracy);

        $moved = $record->live_lat !== null && $record->live_lng !== null
            ? $this->attendance->distanceMeters($record->live_lat, $record->live_lng, $lat, $lng)
            : INF;
        $sinceLast = $record->live_at !== null ? $now->getTimestamp() - $record->live_at->getTimestamp() : PHP_INT_MAX;
        $zoneChanged = $zone !== $record->live_zone;

        // Kiriman terlalu rapat tanpa perubahan berarti diabaikan, supaya database tidak penuh.
        if (! $zoneChanged && $moved < self::MIN_MOVE_METERS && $sinceLast < 10) {
            return [...$base, 'ignored' => 'terlalu_rapat', 'zone' => $zone, 'distance' => $distance];
        }

        if ($zoneChanged || $moved >= self::MIN_MOVE_METERS || $sinceLast >= 55) {
            AttendancePing::query()->create([
                'user_id' => $user->id,
                'attendance_record_id' => $record->id,
                'lat' => round($lat, 7),
                'lng' => round($lng, 7),
                'accuracy_m' => min(65000, max(0, $accuracy)),
                'zone' => $zone,
                'distance_m' => $distance,
                'source' => $source,
                'mock' => $mock,
                'recorded_at' => $now->copy()->utc(),
            ]);
        }

        $record->forceFill([
            'live_lat' => round($lat, 7),
            'live_lng' => round($lng, 7),
            'live_accuracy_m' => min(65000, max(0, $accuracy)),
            'live_zone' => $zone,
            'live_distance_m' => $distance,
            'live_out_streak' => min(255, $streak),
            'live_source' => $source,
            'live_at' => $now->copy()->utc(),
            'live_seen_at' => $now->copy()->utc(),
        ])->saveQuietly();

        return [...$base, 'zone' => $zone, 'distance' => $distance, 'office' => $location?->name, 'radius' => $location?->radius_meters];
    }

    /**
     * Zona dengan histeresis keluar.
     *
     * @return array{0: string, 1: int, 2: ?int} zona, hitungan bacaan di luar berturut-turut, jarak meter
     */
    public function zone(AttendanceRecord $record, ?AttendanceLocation $location, float $lat, float $lng, int $accuracy): array
    {
        if ($location === null) {
            return ['none', 0, null];
        }
        $distance = $this->attendance->distanceMeters($lat, $lng, $location->latitude, $location->longitude);
        $previous = $record->live_zone ?? ($record->check_in_zone === 'out' ? 'out' : 'in');
        $streak = (int) $record->live_out_streak;

        if ($distance <= $location->radius_meters) {
            return ['in', 0, (int) round($distance)];
        }
        if ($distance > $location->radius_meters + $accuracy) {
            $streak++;

            return [$streak >= self::OUT_CONFIRM || $previous === 'out' ? 'out' : $previous, $streak, (int) round($distance)];
        }

        // Di pita ragu antara radius dan radius ditambah akurasi: zona tetap seperti sebelumnya.
        return [$previous, $streak, (int) round($distance)];
    }

    /**
     * Peta langsung untuk Owner: satu baris per karyawan wajib absen hari ini.
     *
     * @return array<string, mixed>
     */
    public function board(): array
    {
        $now = $this->attendance->now();
        $today = $now->copy()->startOfDay();
        $records = AttendanceRecord::query()->whereDate('attendance_date', $today->toDateString())->get()->keyBy('user_id');
        $rows = [];
        foreach ($this->attendance->subjects() as $user) {
            /** @var AttendanceRecord|null $r */
            $r = $records->get($user->id);
            $state = match (true) {
                $r === null => $this->attendance->approvedRequestOn($user, $today) !== null ? 'off' : 'none',
                $r->check_in_at === null => 'off',
                $r->check_out_at !== null => 'done',
                default => 'tracking',
            };
            $hasLive = $r?->live_at !== null && $r->live_lat !== null;
            $point = match (true) {
                $hasLive => ['lat' => (float) $r->live_lat, 'lng' => (float) $r->live_lng],
                $r?->check_in_lat !== null && $r->check_in_lng !== null => ['lat' => (float) $r->check_in_lat, 'lng' => (float) $r->check_in_lng],
                default => null,
            };
            $at = $hasLive ? $r->live_at : $r?->check_in_at;
            $age = $at !== null ? max(0, $now->getTimestamp() - $at->getTimestamp()) : null;
            $rows[] = [
                'user_id' => (int) $user->id,
                'name' => (string) $user->name,
                'state' => $state,
                'status' => $r?->status,
                'status_label' => $r !== null ? (AttendanceRecord::STATUS_LABELS[$r->status] ?? $r->status) : null,
                'late_minutes' => (int) ($r?->late_minutes ?? 0),
                'check_in' => $r?->check_in_at?->copy()->setTimezone(AttendanceService::TZ)->format('H.i'),
                'check_out' => $r?->check_out_at?->copy()->setTimezone(AttendanceService::TZ)->format('H.i'),
                'point' => $point,
                'live' => $hasLive,
                'zone' => $hasLive ? $r->live_zone : $r?->check_in_zone,
                'distance' => $hasLive ? $r->live_distance_m : $r?->check_in_distance_m,
                'accuracy' => $hasLive ? $r->live_accuracy_m : $r?->check_in_accuracy_m,
                'source' => $hasLive ? $r->live_source : $r?->check_in_source,
                'at' => $at?->copy()->setTimezone(AttendanceService::TZ)->format('H.i'),
                'age_seconds' => $age,
                'stale' => $state === 'tracking' && ($age === null || $age > self::STALE_SECONDS),
                'alert' => $r === null ? $this->attendance->alertState($user, $now) : null,
            ];
        }

        return [
            'now' => $now->format('H.i.s'),
            'interval' => 15,
            'stale_seconds' => self::STALE_SECONDS,
            'tracking_enabled' => (bool) $this->settings->get('live_tracking'),
            'offices' => AttendanceLocation::query()->where('is_active', true)->orderBy('name')->get()
                ->map(fn (AttendanceLocation $l): array => ['id' => $l->id, 'name' => $l->name, 'lat' => $l->latitude, 'lng' => $l->longitude, 'radius' => $l->radius_meters])->all(),
            'people' => $rows,
        ];
    }

    /** Hapus jejak lokasi yang lebih lama dari 30 hari. */
    public function prune(?Carbon $now = null): int
    {
        $cutoff = ($now ?? $this->attendance->now())->copy()->subDays(self::KEEP_DAYS)->utc();

        return AttendancePing::query()->where('recorded_at', '<', $cutoff)->delete();
    }
}
