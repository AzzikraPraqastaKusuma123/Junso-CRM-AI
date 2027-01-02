<?php

namespace App\Services\Attendance;

use App\Models\AttendancePet;
use App\Models\AttendanceRecord;
use App\Models\CrmSetting;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Mesin gamifikasi absensi super ringan:
 * - Karyawan memecahkan telur misteri terlebih dahulu baru mulai mendapat poin dan koin.
 * - Setiap karyawan otomatis mendapat hewan peliharaan yang berbeda-beda (8 spesies unik).
 * - Setiap spesies memiliki 4 aksesori khas berbeda yang dibuka dengan koin disiplin.
 * - Seluruh poin dihitung deterministik dari attendance_records sejak tanggal telur menetas.
 */
class AttendancePetService
{
    public const FEED_COIN_COST = 15;

    public const FEAST_COIN_COST = 35;

    public const HEALTH_SINCE_SETTING = 'attendance_pet_health_since';

    public const HATCH_WELCOME_BONUS = 10;

    /** Target pengeraman telur 1 minggu kerja (6 hari hadir) sebelum siap dipecahkan. */
    public const HATCH_TARGET_DAYS = 6;

    /** @var list<array{level: int, title: string, min_xp: int}> */
    public const LEVELS = [
        ['level' => 1, 'title' => 'Bayi', 'min_xp' => 0],
        ['level' => 2, 'title' => 'Aktif', 'min_xp' => 100],
        ['level' => 3, 'title' => 'Tangguh', 'min_xp' => 300],
        ['level' => 4, 'title' => 'Profesional', 'min_xp' => 600],
        ['level' => 5, 'title' => 'Legenda JUNSO', 'min_xp' => 1000],
    ];

    public function __construct(
        private readonly AttendanceService $attendance,
        private readonly AttendanceSettings $settings,
        private readonly AttendanceInsightService $insight,
    ) {}

    public function enabled(): bool
    {
        return (bool) $this->settings->get('gamification_enabled');
    }

    public function petFor(User $user): AttendancePet
    {
        return AttendancePet::query()->firstOrCreate(
            ['user_id' => $user->id],
            [
                'species' => 'cat',
                'pet_name' => 'Telur Misteri',
                'hatched_at' => null,
                'accessory' => 'none',
                'unlocked_accessories' => ['none'],
                'coins_spent' => 0,
                'feed_count' => 0,
            ]
        );
    }

    /**
     * Lencana ringkas muka peliharaan untuk ditampilkan di profil karyawan (sidebar dan halaman Profil Akun).
     *
     * @return array{species: string, accessory: string, pet_name: string, species_label: string}|null
     */
    public function profileBadge(User $user): ?array
    {
        if (! $this->enabled() || ! $this->attendance->isSubject($user)) {
            return null;
        }
        $pet = AttendancePet::query()->where('user_id', $user->id)->whereNotNull('hatched_at')->first();
        if ($pet === null) {
            return null;
        }
        $catalog = AttendancePet::accessoriesFor($pet->species);
        $acc = array_key_exists($pet->accessory, $catalog) ? $pet->accessory : 'none';

        return [
            'species' => $pet->species,
            'species_label' => AttendancePet::SPECIES[$pet->species]['label'] ?? 'Teman Kerja',
            'accessory' => $acc,
            'pet_name' => $pet->pet_name,
        ];
    }

    /**
     * Pecahkan telur misteri: pilih spesies unik yang belum dimiliki karyawan lain,
     * aktifkan perolehan poin mulai hari ini, dan berikan bonus sambutan +10 XP & +10 Koin.
     *
     * @return array{species: string, species_label: string, pet_name: string, message: string}
     */
    public function hatch(User $user): array
    {
        return DB::transaction(function () use ($user): array {
            $pet = $this->petFor($user);
            $pet = AttendancePet::query()->whereKey($pet->id)->lockForUpdate()->firstOrFail();

            if ($pet->isHatched()) {
                throw new AttendanceException("Telur Anda sudah menetas menjadi {$pet->pet_name}!");
            }

            $presentDays = $this->incubationDaysFor($user);
            if ($presentDays < self::HATCH_TARGET_DAYS) {
                $remain = self::HATCH_TARGET_DAYS - $presentDays;
                throw new AttendanceException("Telur masih dierami ({$presentDays} dari ".self::HATCH_TARGET_DAYS." hari hadir / 1 minggu kerja). Tinggal {$remain} hari hadir lagi sampai siap menetas!");
            }

            $species = $this->pickUniqueSpecies((int) $user->id);
            $meta = AttendancePet::SPECIES[$species];

            $today = $this->attendance->today();
            $this->healthSinceDate($today);

            $pet->species = $species;
            $pet->pet_name = $meta['default_name'];
            $pet->hatched_at = $this->attendance->now()->utc();
            $pet->last_fed_date = $today->toDateString();
            $pet->accessory = 'none';
            $pet->unlocked_accessories = ['none'];
            $pet->coins_spent = 0;
            $pet->save();

            return [
                'species' => $species,
                'species_label' => $meta['label'],
                'pet_name' => $meta['default_name'],
                'message' => "Selamat! Telur menetas menjadi {$meta['label']} ({$meta['default_name']}) +".self::HATCH_WELCOME_BONUS." poin sambutan. Mulai kumpulkan poin disiplin!",
            ];
        });
    }

    /**
     * Profil peliharaan dan poin disiplin lengkap untuk karyawan.
     * Sebelum telur dipecahkan, poin dan koin bernilai 0 sampai karyawan menetaskan telurnya.
     *
     * @param  array<string, mixed>|null  $monthStat
     * @return array<string, mixed>
     */
    public function profile(User $user, Carbon $month, ?array $monthStat = null): array
    {
        $pet = $this->petFor($user);
        $today = $this->attendance->today();

        if (! $pet->isHatched()) {
            $days = $this->incubationDaysFor($user);
            $capped = min(self::HATCH_TARGET_DAYS, $days);
            $ready = $days >= self::HATCH_TARGET_DAYS;
            $stage = match (true) {
                $ready => 'ready',
                $days >= 4 => 'almost',
                $days >= 2 => 'cracking',
                default => 'warm',
            };
            $stageMeta = match ($stage) {
                'ready' => [
                    'mood_label' => 'Siap Menetas!',
                    'speech' => 'Pengeraman 1 minggu selesai! Ketuk telur 3 kali untuk memecahkannya dan dapatkan hewan unik Anda.',
                ],
                'almost' => [
                    'mood_label' => 'Mau Menetas!',
                    'speech' => 'Cangkang bergetar dan bercahaya! Tinggal '.(self::HATCH_TARGET_DAYS - $capped).' hari hadir lagi sampai siap pecah.',
                ],
                'cracking' => [
                    'mood_label' => 'Mulai Retak',
                    'speech' => 'Krek... mulai muncul retakan halus! Lanjutkan absen rutin '.(self::HATCH_TARGET_DAYS - $capped).' hari lagi.',
                ],
                default => [
                    'mood_label' => 'Telur Hangat',
                    'speech' => 'Erami telur selama 1 minggu kerja ('.self::HATCH_TARGET_DAYS.' hari hadir) agar menetas jadi hewan unik dan mulai kumpulkan poin.',
                ],
            };

            return [
                'hatched' => false,
                'hatched_label' => null,
                'hatch_days' => $capped,
                'hatch_target_days' => self::HATCH_TARGET_DAYS,
                'hatch_ready' => $ready,
                'egg_stage' => $stage,
                'species' => $pet->species,
                'species_label' => 'Telur Misteri',
                'pet_name' => 'Telur Misteri',
                'accessory' => 'none',
                'xp' => 0,
                'month_points' => 0,
                'coins' => 0,
                'coins_earned' => 0,
                'level' => 0,
                'level_title' => $stageMeta['mood_label'],
                'level_min_xp' => 0,
                'next_level_xp' => 100,
                'progress_pct' => (int) round(($capped / self::HATCH_TARGET_DAYS) * 100),
                'mood' => 'waiting',
                'mood_label' => $stageMeta['mood_label'],
                'health' => 'egg',
                'energy' => 100,
                'speech' => $stageMeta['speech'],
                'fed_today' => false,
                'free_feed_today' => false,
                'feed_cost' => self::FEED_COIN_COST,
                'feast_cost' => self::FEAST_COIN_COST,
                'porridge_available' => false,
                'food' => null,
                'feed_count' => 0,
                'streak' => 0,
                'can_preview_states' => app()->environment('local'),
                'badges' => $this->badges(['xp' => 0, 'coins' => 0, 'early' => 0, 'perfect_proof' => 0], 0, null),
                'species_options' => [],
                'accessories' => [],
            ];
        }

        $hatchedDate = $pet->hatched_at->copy()->setTimezone(AttendanceService::TZ)->toDateString();
        $records = AttendanceRecord::query()
            ->where('user_id', $user->id)
            ->whereDate('attendance_date', '>=', $hatchedDate)
            ->orderBy('attendance_date')
            ->get();

        $totals = $this->tallyRecords($user, $records, $pet);
        $stat = $monthStat ?? ($this->insight->monthStats($month, [$user])[0] ?? null);
        $streak = $this->hatchedStreak($records, (int) ($stat['streak'] ?? 0));
        $monthScore = $stat['score'] ?? null;

        // Bonus streak seumur hidup dihitung dari rekor streak terbaik pasca menetas agar pergantian bulan
        // atau pindah filter ?bulan= tidak pernah menurunkan level maupun menimbulkan utang koin.
        $bestStreak = $streak;
        $run = 0;
        foreach ($records as $r) {
            if (in_array($r->status, [AttendanceRecord::ON_TIME, AttendanceRecord::FIELD], true) && $r->review_status !== 'rejected') {
                $run++;
                if ($run > $bestStreak) {
                    $bestStreak = $run;
                }
            } elseif (in_array($r->status, [AttendanceRecord::LATE, AttendanceRecord::ABSENT], true)) {
                $run = 0;
            }
        }
        $streakBonus = $this->streakBonus($bestStreak);
        $xp = max(0, self::HATCH_WELCOME_BONUS + $totals['xp'] + $streakBonus);
        $coinsEarned = max(0, self::HATCH_WELCOME_BONUS + $totals['coins'] + $streakBonus);
        $coins = max(0, $coinsEarned - (int) $pet->coins_spent);

        $levelInfo = $this->levelFor($xp);
        $todayRec = $records->first(fn (AttendanceRecord $r): bool => $r->attendance_date?->isSameDay($today) === true);
        $fedToday = $this->isFedToday($pet, $today);
        $freeFeedToday = $todayRec !== null && in_array($todayRec->status, [AttendanceRecord::ON_TIME, AttendanceRecord::FIELD], true);
        $condition = $this->resolveCondition($user, $pet, $today, $todayRec, $fedToday);
        $porridgeAvailable = ! $fedToday
            && $condition['health'] === 'sick'
            && ! $freeFeedToday
            && $coins < self::FEED_COIN_COST;

        $catalog = AttendancePet::accessoriesFor($pet->species);
        $equipped = array_key_exists($pet->accessory, $catalog) ? $pet->accessory : 'none';
        $unlocked = $pet->unlockedList();
        $accessories = [];
        foreach ($catalog as $key => $meta) {
            $isUnlocked = in_array($key, $unlocked, true);
            $accessories[] = [
                'key' => $key,
                'label' => $meta['label'],
                'cost' => $meta['cost'],
                'unlocked' => $isUnlocked,
                'equipped' => $equipped === $key,
                'can_buy' => ! $isUnlocked && $coins >= $meta['cost'],
            ];
        }

        $badges = $this->badges($totals, $streak, $monthScore);

        return [
            'hatched' => true,
            'hatched_label' => $pet->hatched_at->copy()->setTimezone(AttendanceService::TZ)->translatedFormat('d M Y'),
            'hatch_days' => self::HATCH_TARGET_DAYS,
            'hatch_target_days' => self::HATCH_TARGET_DAYS,
            'hatch_ready' => true,
            'egg_stage' => 'hatched',
            'species' => $pet->species,
            'species_label' => AttendancePet::SPECIES[$pet->species]['label'] ?? 'Teman Kerja',
            'pet_name' => $pet->pet_name,
            'accessory' => $equipped,
            'xp' => $xp,
            'month_points' => $this->monthPoints($user, $records, $month, $streak, $pet),
            'coins' => $coins,
            'coins_earned' => $coinsEarned,
            'level' => $levelInfo['level'],
            'level_title' => $levelInfo['title'],
            'level_min_xp' => $levelInfo['min_xp'],
            'next_level_xp' => $levelInfo['next_xp'],
            'progress_pct' => $levelInfo['progress_pct'],
            'mood' => $condition['mood'],
            'mood_label' => $condition['label'],
            'health' => $condition['health'],
            'energy' => $condition['energy'],
            'speech' => $condition['speech'],
            'fed_today' => $fedToday,
            'free_feed_today' => $freeFeedToday,
            'feed_cost' => $freeFeedToday ? 0 : self::FEED_COIN_COST,
            'feast_cost' => self::FEAST_COIN_COST,
            'porridge_available' => $porridgeAvailable,
            'food' => AttendancePet::foodFor($pet->species),
            'feed_count' => (int) $pet->feed_count,
            'streak' => $streak,
            'can_preview_states' => app()->environment('local'),
            'badges' => $badges,
            'species_options' => [],
            'accessories' => $accessories,
        ];
    }

    /**
     * Papan peringkat positif: hanya Top 3 bulan berjalan yang sudah memecahkan telur dan punya poin > 0.
     * Dilengkapi foto/muka profil karyawan serta muka hewan unik miliknya.
     *
     * @return list<array<string, mixed>>
     */
    public function leaderboard(Carbon $month): array
    {
        $subjects = $this->attendance->subjects();
        if ($subjects->isEmpty()) {
            return [];
        }

        $ids = $subjects->pluck('id')->all();
        $pets = AttendancePet::query()->whereIn('user_id', $ids)->whereNotNull('hatched_at')->get()->keyBy('user_id');
        if ($pets->isEmpty()) {
            return [];
        }

        $hatchedSubjects = $subjects->filter(fn (User $u): bool => $pets->has($u->id))->values();
        $stats = collect($this->insight->monthStats($month, $hatchedSubjects->all()))->keyBy('user_id');
        $recordsByUser = AttendanceRecord::query()
            ->whereIn('user_id', $hatchedSubjects->pluck('id')->all())
            ->get()
            ->groupBy('user_id');

        $rows = [];
        foreach ($hatchedSubjects as $user) {
            /** @var AttendancePet $pet */
            $pet = $pets->get($user->id);
            $hatchedDate = $pet->hatched_at->copy()->setTimezone(AttendanceService::TZ)->toDateString();
            $userRecords = $recordsByUser->get($user->id, collect())
                ->filter(fn (AttendanceRecord $r): bool => ($r->attendance_date?->toDateString() ?? '') >= $hatchedDate)
                ->values();

            $stat = $stats->get($user->id);
            $streak = $this->hatchedStreak($userRecords, (int) ($stat['streak'] ?? 0));
            $monthPts = $this->monthPoints($user, $userRecords, $month, $streak, $pet);
            if ($monthPts <= 0) {
                continue;
            }

            $totals = $this->tallyRecords($user, $userRecords, $pet);
            $lvl = $this->levelFor(max(0, self::HATCH_WELCOME_BONUS + $totals['xp'] + $this->streakBonus($streak)));
            $catalog = AttendancePet::accessoriesFor($pet->species);
            $acc = array_key_exists($pet->accessory, $catalog) ? $pet->accessory : 'none';

            $rows[] = [
                'user_id' => (int) $user->id,
                'name' => (string) $user->name,
                'avatar_url' => $user->avatarUrl(),
                'avatar_preset' => $user->resolvedAvatarPreset(),
                'species' => $pet->species,
                'species_label' => AttendancePet::SPECIES[$pet->species]['label'] ?? 'Teman Kerja',
                'pet_name' => $pet->pet_name,
                'accessory' => $acc,
                'level' => $lvl['level'],
                'level_title' => $lvl['title'],
                'month_points' => $monthPts,
                'streak' => $streak,
                'score' => $stat['score'] ?? null,
            ];
        }

        usort($rows, function (array $a, array $b): int {
            return [$b['month_points'], $b['streak'], $b['score'] ?? -1, $a['name']]
                <=> [$a['month_points'], $a['streak'], $a['score'] ?? -1, $b['name']];
        });

        return array_values(array_map(
            fn (array $row, int $i): array => ['rank' => $i + 1, ...$row],
            array_slice($rows, 0, 3),
            array_keys(array_slice($rows, 0, 3))
        ));
    }

    /** Ubah nama peliharaan atau pasang/buka aksesori khas spesies pakai koin disiplin. */
    public function updatePet(User $user, ?string $petName, ?string $accessory): string
    {
        return DB::transaction(function () use ($user, $petName, $accessory): string {
            $pet = $this->petFor($user);
            $pet = AttendancePet::query()->whereKey($pet->id)->lockForUpdate()->firstOrFail();

            if (! $pet->isHatched()) {
                throw new AttendanceException('Pecahkan telur misteri terlebih dahulu sebelum mengubah nama atau memasang aksesori.');
            }

            $catalog = AttendancePet::accessoriesFor($pet->species);
            $changes = [];

            if ($petName !== null) {
                $clean = trim((string) preg_replace('/\s+/', ' ', $petName));
                if ($clean !== '' && $clean !== $pet->pet_name) {
                    $pet->pet_name = mb_substr($clean, 0, 40);
                    $changes[] = 'nama menjadi '.$pet->pet_name;
                }
            }

            if ($accessory !== null) {
                if (! array_key_exists($accessory, $catalog)) {
                    throw new AttendanceException('Aksesori tersebut bukan milik jenis hewan peliharaan Anda.');
                }
                $unlocked = $pet->unlockedList();
                if (! in_array($accessory, $unlocked, true)) {
                    $cost = (int) $catalog[$accessory]['cost'];
                    $profile = $this->profile($user, $this->attendance->today()->startOfMonth());
                    if ((int) $profile['coins'] < $cost) {
                        throw new AttendanceException("Koin belum cukup untuk membuka {$catalog[$accessory]['label']} (butuh {$cost} koin, tersedia {$profile['coins']} koin).");
                    }
                    $unlocked[] = $accessory;
                    $pet->unlocked_accessories = array_values(array_unique($unlocked));
                    $pet->coins_spent = (int) $pet->coins_spent + $cost;
                    $changes[] = "{$catalog[$accessory]['label']} dibuka ({$cost} koin)";
                }
                if ($pet->accessory !== $accessory) {
                    $pet->accessory = $accessory;
                    $changes[] = 'memakai '.$catalog[$accessory]['label'];
                }
            }

            $pet->save();

            return $changes === []
                ? 'Pengaturan peliharaan tersimpan.'
                : 'Peliharaan diperbarui: '.implode(', ', $changes).'.';
        });
    }

    /**
     * Beri makan peliharaan 1 kali per hari (tanpa tabel log tambahan):
     * - meal "daily": gratis bila sudah absen tepat waktu hari ini, atau 15 koin (+5 XP).
     * - meal "feast": makanan spesial favorit 35 koin (+20 XP).
     * - meal "porridge": Bubur Hangat gratis (0 XP) khusus saat sakit, tidak dapat porsi gratis, dan koin < 15.
     * Pembaruan bersifat atomik terhadap last_fed_date & coins_spent agar dua permintaan bersamaan tidak memotong koin dua kali.
     */
    public function feed(User $user, string $meal = 'daily'): string
    {
        return DB::transaction(function () use ($user, $meal): string {
            $today = $this->attendance->today();
            $todayDate = $today->toDateString();
            $pet = $this->petFor($user);
            $pet = AttendancePet::query()->whereKey($pet->id)->lockForUpdate()->firstOrFail();

            if (! $pet->isHatched()) {
                throw new AttendanceException('Pecahkan telur misteri terlebih dahulu sebelum memberi makan.');
            }

            if ($this->isFedToday($pet, $today)) {
                throw new AttendanceException("{$pet->pet_name} sudah kenyang hari ini. Beri makan lagi besok ya.");
            }

            $wasSick = $this->hasMissedWorkday($user, $pet, $today);
            $food = AttendancePet::foodFor($pet->species);
            $isFeast = $meal === 'feast';
            $isPorridge = $meal === 'porridge';
            $todayRec = $this->attendance->recordFor($user, $today);
            $freeDaily = $todayRec !== null && in_array($todayRec->status, [AttendanceRecord::ON_TIME, AttendanceRecord::FIELD], true);

            $profile = $this->profile($user, $today->copy()->startOfMonth());
            $availableCoins = (int) $profile['coins'];

            if ($isPorridge) {
                if (! $wasSick || $freeDaily || $availableCoins >= self::FEED_COIN_COST) {
                    throw new AttendanceException('Bubur Hangat hanya tersedia saat peliharaan sakit dan koin belum cukup untuk porsi harian.');
                }
                $cost = 0;
                $feedUnits = 0;
                $dishName = 'Bubur Hangat';
            } else {
                $cost = $isFeast ? self::FEAST_COIN_COST : ($freeDaily ? 0 : self::FEED_COIN_COST);
                $feedUnits = $isFeast ? 4 : 1; // 1 unit = +5 XP, 4 unit = +20 XP (tanpa migrasi baru)
                $dishName = $isFeast ? $food['feast'] : $food['daily'];
            }

            $xpGain = $feedUnits * 5;

            if ($cost > 0 && $availableCoins < $cost) {
                throw new AttendanceException(
                    $isFeast
                        ? "Koin belum cukup untuk {$dishName} (butuh {$cost} koin, tersedia {$availableCoins} koin)."
                        : "Koin belum cukup ({$cost} koin). Absen tepat waktu hari ini supaya dapat {$dishName} gratis."
                );
            }

            $nextCoinsSpent = (int) $pet->coins_spent + $cost;
            $nextFeedCount = min(65000, (int) $pet->feed_count + $feedUnits);

            $affected = AttendancePet::query()
                ->whereKey($pet->id)
                ->where('coins_spent', (int) $pet->coins_spent)
                ->where(function ($q) use ($todayDate): void {
                    $q->whereNull('last_fed_date')->orWhereDate('last_fed_date', '<', $todayDate);
                })
                ->update([
                    'last_fed_date' => $todayDate,
                    'coins_spent' => $nextCoinsSpent,
                    'feed_count' => $nextFeedCount,
                    'updated_at' => now(),
                ]);

            if ($affected !== 1) {
                throw new AttendanceException("{$pet->pet_name} sudah kenyang hari ini. Beri makan lagi besok ya.");
            }

            if ($wasSick) {
                Cache::put($this->recoveredCacheKey((int) $user->id, $today), true, 86400);

                return $isPorridge
                    ? "{$pet->pet_name} sudah sembuh setelah makan Bubur Hangat."
                    : "{$pet->pet_name} sudah sembuh setelah makan {$dishName} (+{$xpGain} XP).";
            }

            if ($isFeast) {
                return "{$pet->pet_name} lahap menyantap {$dishName} ({$cost} koin), +{$xpGain} XP.";
            }

            return $freeDaily
                ? "{$pet->pet_name} sudah kenyang menyantap {$dishName} gratis (+{$xpGain} XP)."
                : "{$pet->pet_name} sudah kenyang menyantap {$dishName} ({$cost} koin, +{$xpGain} XP).";
        });
    }

    /** Hitung jumlah hari hadir (tepat waktu, dinas luar, atau hadir terlambat) untuk pengeraman 1 minggu. */
    private function incubationDaysFor(User $user): int
    {
        return AttendanceRecord::query()
            ->where('user_id', $user->id)
            ->whereIn('status', [
                AttendanceRecord::ON_TIME,
                AttendanceRecord::FIELD,
                AttendanceRecord::LATE,
            ])
            ->count();
    }

    /**
     * Pilih spesies unik yang belum diambil karyawan aktif lain.
     * Bila seluruh 8 spesies sudah dipakai (tim > 8 orang), pilih spesies yang paling sedikit dipakai.
     */
    private function pickUniqueSpecies(int $excludeUserId): string
    {
        $all = array_keys(AttendancePet::SPECIES);
        $usedCounts = array_fill_keys($all, 0);

        $existing = AttendancePet::query()
            ->whereNotNull('hatched_at')
            ->where('user_id', '!=', $excludeUserId)
            ->pluck('species');

        foreach ($existing as $sp) {
            if (is_string($sp) && array_key_exists($sp, $usedCounts)) {
                $usedCounts[$sp]++;
            }
        }

        $minUsage = min($usedCounts);
        $candidates = array_values(array_keys(array_filter(
            $usedCounts,
            fn (int $cnt): bool => $cnt === $minUsage
        )));

        return $candidates[random_int(0, count($candidates) - 1)];
    }

    /** Batasi streak agar tidak melebihi jumlah hari hadir sejak telur menetas. */
    private function hatchedStreak(Collection $hatchedRecords, int $monthStreak): int
    {
        $onTimeDays = $hatchedRecords->filter(
            fn (AttendanceRecord $r): bool => in_array($r->status, [AttendanceRecord::ON_TIME, AttendanceRecord::FIELD], true)
        )->count();

        return min($monthStreak, $onTimeDays);
    }

    /**
     * @param  Collection<int, AttendanceRecord>  $records
     * @return array{xp: int, coins: int, early: int, perfect_proof: int}
     */
    private function tallyRecords(User $user, Collection $records, ?AttendancePet $pet): array
    {
        $schedule = $this->attendance->scheduleFor($user);
        $xp = 0;
        $coins = 0;
        $early = 0;
        $perfectProof = 0;

        foreach ($records as $r) {
            [$rXp, $rCoins, $isEarly, $isPerfect] = $this->pointsForRecord($r, $schedule['start']);
            $xp += $rXp;
            $coins += $rCoins;
            if ($isEarly) {
                $early++;
            }
            if ($isPerfect) {
                $perfectProof++;
            }
        }

        $feedXp = ((int) ($pet?->feed_count ?? 0)) * 5;

        return [
            'xp' => max(0, $xp + $feedXp),
            'coins' => max(0, $coins),
            'early' => $early,
            'perfect_proof' => $perfectProof,
        ];
    }

    /** @param  Collection<int, AttendanceRecord>  $records */
    private function monthPoints(User $user, Collection $records, Carbon $month, int $streak, AttendancePet $pet): int
    {
        $start = $month->copy()->startOfMonth()->toDateString();
        $end = $month->copy()->endOfMonth()->toDateString();
        $schedule = $this->attendance->scheduleFor($user);
        $pts = 0;

        foreach ($records as $r) {
            $d = $r->attendance_date?->toDateString();
            if ($d === null || $d < $start || $d > $end) {
                continue;
            }
            [$rXp] = $this->pointsForRecord($r, $schedule['start']);
            $pts += $rXp;
        }

        $hatchedMonth = $pet->hatched_at?->copy()->setTimezone(AttendanceService::TZ)->format('Y-m');
        $welcome = $hatchedMonth === $month->format('Y-m') ? self::HATCH_WELCOME_BONUS : 0;

        return max(0, $pts + $welcome + $this->streakBonus($streak));
    }

    /** @return array{0: int, 1: int, 2: bool, 3: bool} [xp, coins, isEarly, isPerfectProof] */
    private function pointsForRecord(AttendanceRecord $r, string $startHm): array
    {
        $xp = 0;
        $coins = 0;
        $isEarly = false;
        $isPerfect = false;

        if ($r->status === AttendanceRecord::ON_TIME) {
            $xp += 20;
            $coins += 20;
            if ($r->check_in_at !== null && $r->attendance_date !== null) {
                $deadline = Carbon::parse($r->attendance_date->toDateString().' '.$startHm.':00', AttendanceService::TZ);
                $earlySeconds = $deadline->getTimestamp() - $r->check_in_at->getTimestamp();
                if ($earlySeconds >= 900) {
                    $xp += 5;
                    $coins += 5;
                    $isEarly = true;
                }
            }
        } elseif ($r->status === AttendanceRecord::FIELD) {
            $xp += 20;
            $coins += 20;
        } elseif ($r->status === AttendanceRecord::LATE) {
            if ((int) $r->late_minutes <= 15) {
                $xp += 5;
                $coins += 5;
            }
        } elseif ($r->status === AttendanceRecord::ABSENT) {
            $xp -= 20;
        }

        if ($r->check_out_at !== null && in_array($r->status, [AttendanceRecord::ON_TIME, AttendanceRecord::FIELD, AttendanceRecord::LATE], true)) {
            $xp += 10;
            $coins += 10;
        }

        $raw = is_array($r->ai_raw_json) ? $r->ai_raw_json : [];
        $textMatch = array_key_exists('text_match', $raw) ? ($raw['text_match'] === true) : false;
        if ($r->check_in_zone === 'in' && ($textMatch || $r->ai_status === AttendancePhotoAiService::VERIFIED)) {
            $xp += 5;
            $coins += 5;
            $isPerfect = true;
        }

        return [$xp, $coins, $isEarly, $isPerfect];
    }

    private function streakBonus(int $streak): int
    {
        return match (true) {
            $streak >= 20 => 150,
            $streak >= 10 => 75,
            $streak >= 5 => 30,
            $streak >= 3 => 15,
            default => 0,
        };
    }

    /** @return array{level: int, title: string, min_xp: int, next_xp: ?int, progress_pct: int} */
    private function levelFor(int $xp): array
    {
        $current = self::LEVELS[0];
        $next = null;
        foreach (self::LEVELS as $i => $tier) {
            if ($xp >= $tier['min_xp']) {
                $current = $tier;
                $next = self::LEVELS[$i + 1] ?? null;
            }
        }

        if ($next === null) {
            return [
                'level' => $current['level'],
                'title' => $current['title'],
                'min_xp' => $current['min_xp'],
                'next_xp' => null,
                'progress_pct' => 100,
            ];
        }

        $span = max(1, $next['min_xp'] - $current['min_xp']);
        $pct = (int) round(min(100, max(0, (($xp - $current['min_xp']) / $span) * 100)));

        return [
            'level' => $current['level'],
            'title' => $current['title'],
            'min_xp' => $current['min_xp'],
            'next_xp' => $next['min_xp'],
            'progress_pct' => $pct,
        ];
    }

    /** Tanggal pemasangan pertama fitur lapar/sakit (WIB), agar hewan lama tidak langsung sakit di hari pemasangan. */
    private function healthSinceDate(Carbon $today): Carbon
    {
        $raw = CrmSetting::get(self::HEALTH_SINCE_SETTING);
        if (is_string($raw) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw) === 1) {
            return Carbon::createFromFormat('Y-m-d', $raw, AttendanceService::TZ)->startOfDay();
        }
        $date = $today->toDateString();
        CrmSetting::set(self::HEALTH_SINCE_SETTING, $date);

        return $today->copy()->startOfDay();
    }

    private function recoveredCacheKey(int $userId, Carbon $today): string
    {
        return "attendance:pet:recovered:{$userId}:{$today->toDateString()}";
    }

    /** Hari menetas dihitung sebagai hari sudah makan, sama seperti tanggal last_fed_date hari ini. */
    private function isFedToday(AttendancePet $pet, Carbon $today): bool
    {
        if (! $pet->isHatched()) {
            return false;
        }
        $todayStr = $today->toDateString();
        if ($pet->last_fed_date !== null && $pet->last_fed_date->toDateString() === $todayStr) {
            return true;
        }

        return $pet->hatched_at->copy()->setTimezone(AttendanceService::TZ)->toDateString() === $todayStr;
    }

    /**
     * Cek apakah ada minimal 1 hari kerja penuh yang terlewat tanpa makan sejak pemasangan fitur
     * dan sejak tanggal terakhir makan (atau hari menetas).
     * Hari libur, akhir pekan, serta izin/sakit/cuti/dinas luar yang disetujui tidak dihitung terlewat.
     */
    private function hasMissedWorkday(User $user, AttendancePet $pet, Carbon $today): bool
    {
        if (! $pet->isHatched()) {
            return false;
        }

        $since = $this->healthSinceDate($today);
        $hatchedDay = $pet->hatched_at->copy()->setTimezone(AttendanceService::TZ)->startOfDay();
        $lastFedDay = $pet->last_fed_date !== null
            ? Carbon::createFromFormat('Y-m-d', $pet->last_fed_date->toDateString(), AttendanceService::TZ)->startOfDay()
            : null;
        $lastCovered = $lastFedDay !== null && $lastFedDay->gt($hatchedDay) ? $lastFedDay : $hatchedDay;

        $firstCheck = $lastCovered->copy()->addDay();
        if ($since->gt($firstCheck)) {
            $firstCheck = $since->copy();
        }
        $yesterday = $today->copy()->subDay()->startOfDay();
        if ($firstCheck->gt($yesterday)) {
            return false;
        }

        // Batasi pemindaian mundur paling jauh 45 hari agar selalu ringan.
        $earliest = $yesterday->copy()->subDays(45);
        if ($firstCheck->lt($earliest)) {
            $firstCheck = $earliest;
        }

        $excusedRecords = AttendanceRecord::query()
            ->where('user_id', $user->id)
            ->whereDate('attendance_date', '>=', $firstCheck->toDateString())
            ->whereDate('attendance_date', '<=', $yesterday->toDateString())
            ->whereIn('status', [
                AttendanceRecord::EXCUSED,
                AttendanceRecord::SICK,
                AttendanceRecord::LEAVE,
                AttendanceRecord::FIELD,
            ])
            ->pluck('attendance_date')
            ->map(fn ($d): string => $d instanceof Carbon ? $d->toDateString() : (string) $d)
            ->all();
        $excusedSet = array_flip($excusedRecords);

        // Ambil seluruh pengajuan disetujui dalam rentang sekali saja (menghilangkan N+1 query).
        $approvedReqs = \App\Models\AttendanceRequest::query()
            ->where('user_id', $user->id)
            ->where('status', 'approved')
            ->whereDate('start_date', '<=', $yesterday->toDateString())
            ->whereDate('end_date', '>=', $firstCheck->toDateString())
            ->get(['start_date', 'end_date']);

        for ($d = $yesterday->copy(); $d->gte($firstCheck); $d->subDay()) {
            if (! $this->attendance->isWorkday($d)) {
                continue;
            }
            $ds = $d->toDateString();
            if (isset($excusedSet[$ds])) {
                continue;
            }
            $coveredByRequest = $approvedReqs->contains(
                fn ($req): bool => $req->start_date->toDateString() <= $ds && $req->end_date->toDateString() >= $ds
            );
            if ($coveredByRequest) {
                continue;
            }

            return true;
        }

        return false;
    }

    /**
     * Kondisi hewan berdasarkan aturan makan harian WIB:
     * - Kenyang (sudah makan hari ini / hari menetas): energi 100%.
     * - Sembuh (baru diberi makan saat sakit hari ini): energi 100%.
     * - Sakit (terlewat >= 1 hari kerja penuh tanpa makan): energi 15%.
     * - Lapar (belum makan hari ini, hari kerja sebelumnya sudah makan): energi mengikuti hitungan saat ini.
     *
     * @return array{health: string, mood: string, label: string, energy: int, speech: string}
     */
    private function resolveCondition(
        User $user,
        AttendancePet $pet,
        Carbon $today,
        ?AttendanceRecord $todayRec,
        bool $fedToday,
    ): array {
        $name = $pet->pet_name;

        if ($fedToday) {
            if (Cache::get($this->recoveredCacheKey((int) $user->id, $today)) === true) {
                return [
                    'health' => 'recovered',
                    'mood' => 'happy',
                    'label' => 'Sembuh',
                    'energy' => 100,
                    'speech' => "{$name} sudah sembuh",
                ];
            }

            return [
                'health' => 'full',
                'mood' => 'happy',
                'label' => 'Kenyang',
                'energy' => 100,
                'speech' => "{$name} sudah kenyang",
            ];
        }

        if ($this->hasMissedWorkday($user, $pet, $today)) {
            return [
                'health' => 'sick',
                'mood' => 'sick',
                'label' => 'Sakit',
                'energy' => 15,
                'speech' => "{$name} sakit karena kemarin belum makan",
            ];
        }

        // Lapar: energi mengikuti hitungan kondisi harian sekarang, tanpa mengulang kabar terlambat.
        $energy = $this->baseHungryEnergy($user, $today, $todayRec);

        return [
            'health' => 'hungry',
            'mood' => 'hungry',
            'label' => 'Lapar',
            'energy' => $energy,
            'speech' => "{$name} lapar, beri makan hari ini supaya besok tidak sakit",
        ];
    }

    private function baseHungryEnergy(User $user, Carbon $today, ?AttendanceRecord $todayRec): int
    {
        $leave = $this->attendance->approvedRequestOn($user, $today);
        if ($leave !== null && $leave->type !== 'field') {
            return 85;
        }
        if ($todayRec !== null) {
            return match ($todayRec->status) {
                AttendanceRecord::ON_TIME, AttendanceRecord::FIELD => 92,
                AttendanceRecord::LATE => 55,
                AttendanceRecord::ABSENT => 40,
                default => 80,
            };
        }
        if (! $this->attendance->isWorkday($today)) {
            return 90;
        }
        $schedule = $this->attendance->scheduleFor($user);
        $deadline = Carbon::parse($today->toDateString().' '.$schedule['start'].':00', AttendanceService::TZ)
            ->addMinutes($schedule['grace']);

        return $this->attendance->now()->gt($deadline) ? 55 : 80;
    }

    /**
     * @param  array{xp: int, coins: int, early: int, perfect_proof: int}  $totals
     * @return list<array{key: string, label: string, hint: string, earned: bool}>
     */
    private function badges(array $totals, int $streak, ?int $monthScore): array
    {
        return [
            [
                'key' => 'early_bird',
                'label' => 'Pejuang Pagi',
                'hint' => 'Minimal 3 kali datang 15 menit lebih awal',
                'earned' => $totals['early'] >= 3,
            ],
            [
                'key' => 'streak_5',
                'label' => 'Anti Telat 5 Hari',
                'hint' => '5 hari kerja berturut-turut tepat waktu',
                'earned' => $streak >= 5,
            ],
            [
                'key' => 'perfect_proof',
                'label' => 'Bukti Sempurna',
                'hint' => 'Minimal 5 kali absen lolos GPS dan foto 100%',
                'earned' => $totals['perfect_proof'] >= 5,
            ],
            [
                'key' => 'discipline_star',
                'label' => 'Bintang Disiplin',
                'hint' => 'Skor disiplin bulan ini minimal 90',
                'earned' => $monthScore !== null && $monthScore >= 90,
            ],
        ];
    }
}
