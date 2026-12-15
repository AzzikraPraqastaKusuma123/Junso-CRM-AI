<?php

namespace App\Console\Commands;

use App\Models\LiveCrew;
use App\Models\LiveCrewShift;
use App\Models\LiveHostSlot;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Impor Jadwal Host Live dari spreadsheet lama yang sudah dirapikan.
 * Aman dijalankan ulang: crew dan shift diperbarui, jadwal live hanya
 * diisi pada tanggal yang belum punya jadwal sehingga input baru tidak tertimpa.
 */
class ImportHostLiveSchedule extends Command
{
    protected $signature = 'jadwal-live:import {file=database/data/jadwal-host-live-2026.json}';

    protected $description = 'Impor jadwal host live dan shift crew dari file JSON hasil olahan spreadsheet';

    public function handle(): int
    {
        $path = base_path((string) $this->argument('file'));
        if (! is_file($path)) {
            $this->error("File tidak ditemukan: {$path}");

            return self::FAILURE;
        }
        $data = json_decode((string) file_get_contents($path), true);
        if (! is_array($data) || ! isset($data['crews'], $data['shifts'], $data['slots'])) {
            $this->error('Isi file tidak sesuai format jadwal host live.');

            return self::FAILURE;
        }

        $stats = ['crew' => 0, 'shift' => 0, 'slot' => 0, 'skipped_days' => 0];

        DB::transaction(function () use ($data, &$stats): void {
            $ids = [];
            foreach ($data['crews'] as $c) {
                $crew = LiveCrew::query()->firstOrCreate(['name' => $c['name']], [
                    'role' => $c['role'],
                    'is_freelance' => (bool) $c['is_freelance'],
                    'is_active' => (bool) $c['is_active'],
                    'sort_order' => (int) $c['sort_order'],
                ]);
                $stats['crew'] += $crew->wasRecentlyCreated ? 1 : 0;
                $ids[$c['name']] = $crew->id;
            }

            foreach ($data['shifts'] as [$name, $date, $code, $start, $end, $note]) {
                LiveCrewShift::query()->updateOrCreate(
                    ['live_crew_id' => $ids[$name], 'shift_date' => $date],
                    ['code' => $code, 'starts_at' => $start, 'ends_at' => $end, 'note' => $note],
                );
                $stats['shift']++;
            }

            $byDate = [];
            foreach ($data['slots'] as $s) {
                $byDate[$s[0]][] = $s;
            }
            foreach ($byDate as $date => $rows) {
                if (LiveHostSlot::query()->whereDate('slot_date', $date)->exists()) {
                    $stats['skipped_days']++;

                    continue;
                }
                foreach ($rows as [$d, $start, $end, $lane, $name, $location]) {
                    LiveHostSlot::query()->create([
                        'slot_date' => $d,
                        'start_hour' => $start,
                        'end_hour' => $end,
                        'lane' => $lane,
                        'live_crew_id' => $name !== null ? $ids[$name] : null,
                        'location' => $location,
                    ]);
                    $stats['slot']++;
                }
            }
        });

        $this->info(sprintf(
            'Selesai: %d crew baru, %d shift, %d blok jadwal live. %d tanggal dilewati karena sudah punya jadwal.',
            $stats['crew'], $stats['shift'], $stats['slot'], $stats['skipped_days'],
        ));

        return self::SUCCESS;
    }
}
