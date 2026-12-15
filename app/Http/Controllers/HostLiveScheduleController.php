<?php

namespace App\Http\Controllers;

use App\Models\LiveCrew;
use App\Models\LiveHostSlot;
use App\Models\User;
use App\Services\HostLiveScheduleService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Ubah Jadwal Host Live di NOT. Butuh izin "Buat jadwal host live" atau peran Owner. */
class HostLiveScheduleController extends Controller
{
    private const MESSAGES = [
        'end_hour.gt' => 'Jam selesai harus sesudah jam mulai.',
        'live_crew_id.exists' => 'Nama host atau operator tidak ditemukan.',
        'lane.in' => 'Pilih kolom jadwal yang tersedia.',
        'name.unique' => 'Nama ini sudah ada di daftar crew.',
    ];

    public function __construct(private readonly HostLiveScheduleService $schedule) {}

    public function storeSlot(Request $request): RedirectResponse
    {
        $data = $request->validate([
            ...$this->slotRules(),
            'slot_date' => ['required', 'date_format:Y-m-d'],
            'repeat_until' => ['nullable', 'date_format:Y-m-d'],
            'weekdays' => ['nullable', 'array'],
            'weekdays.*' => ['integer', 'between:0,6'],
        ], self::MESSAGES);

        $result = $this->schedule->createSlots($data, $this->user($request));
        $message = $result['created'] === 1 ? 'Jadwal disimpan.' : "{$result['created']} jadwal disimpan.";
        if ($result['skipped'] !== []) {
            $message .= ' Dilewati karena bentrok: '.implode(', ', $result['skipped']).'.';
        }
        if ($result['warnings'] !== []) {
            $message .= ' Perhatikan: '.implode(' ', $result['warnings']);
        }

        return back()->with('success', $message);
    }

    public function updateSlot(Request $request, LiveHostSlot $slot): RedirectResponse
    {
        $data = $request->validate($this->slotRules(), self::MESSAGES);
        $warning = $this->schedule->updateSlot($slot, $data, $this->user($request));

        return back()->with('success', 'Jadwal diperbarui.'.($warning ? ' Perhatikan: '.$warning : ''));
    }

    public function destroySlot(Request $request, LiveHostSlot $slot): RedirectResponse
    {
        $this->schedule->deleteSlot($slot, $this->user($request));

        return back()->with('success', 'Jadwal dihapus.');
    }

    public function copyDay(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to_start' => ['required', 'date_format:Y-m-d'],
            'to_end' => ['required', 'date_format:Y-m-d'],
            'weekdays' => ['nullable', 'array'],
            'weekdays.*' => ['integer', 'between:0,6'],
            'replace' => ['boolean'],
        ]);

        $r = $this->schedule->copyDay(
            $data['from'], $data['to_start'], $data['to_end'],
            $data['weekdays'] ?? null, (bool) ($data['replace'] ?? false), $this->user($request),
        );
        $message = "Jadwal disalin ke {$r['days']} hari.";
        if ($r['skipped'] > 0) {
            $message .= " {$r['skipped']} hari dilewati karena sudah punya jadwal.";
        }

        return back()->with('success', $message);
    }

    public function setShifts(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'live_crew_id' => ['required', 'integer', 'exists:live_crews,id'],
            'date_from' => ['required', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d'],
            'code' => ['nullable', Rule::in(array_keys(HostLiveScheduleService::SHIFT_CODES))],
            'note' => ['nullable', 'string', 'max:120'],
            'weekdays' => ['nullable', 'array'],
            'weekdays.*' => ['integer', 'between:0,6'],
        ], self::MESSAGES);

        $crew = LiveCrew::query()->findOrFail($data['live_crew_id']);
        $count = $this->schedule->setShifts(
            $crew, $data['date_from'], $data['date_to'] ?? null, $data['code'] ?? null,
            $data['note'] ?? null, $data['weekdays'] ?? null, $this->user($request),
        );

        return back()->with('success', ($data['code'] ?? null) === null
            ? "Shift {$crew->name} dikosongkan di {$count} hari."
            : "Shift {$crew->name} diisi di {$count} hari.");
    }

    public function storeCrew(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:60', 'unique:live_crews,name'],
            'role' => ['required', Rule::in(array_keys(LiveCrew::ROLES))],
            'is_freelance' => ['boolean'],
        ], self::MESSAGES);

        LiveCrew::query()->create([...$data, 'name' => trim($data['name']), 'is_active' => true]);
        $this->schedule->log($this->user($request), 'crew', 'Menambah crew '.trim($data['name']).', '.LiveCrew::ROLES[$data['role']].(($data['is_freelance'] ?? false) ? ' freelance' : ''));

        return back()->with('success', "{$data['name']} ditambahkan ke daftar crew.");
    }

    public function updateCrew(Request $request, LiveCrew $crew): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:60', Rule::unique('live_crews', 'name')->ignore($crew->id)],
            'role' => ['required', Rule::in(array_keys(LiveCrew::ROLES))],
            'is_freelance' => ['boolean'],
            'is_active' => ['boolean'],
        ], self::MESSAGES);

        $wasActive = $crew->is_active;
        $crew->update([...$data, 'name' => trim($data['name'])]);
        $this->schedule->log($this->user($request), 'crew', match (true) {
            $wasActive && ! $crew->is_active => "Menonaktifkan crew {$crew->name}",
            ! $wasActive && $crew->is_active => "Mengaktifkan crew {$crew->name}",
            default => "Mengubah data crew {$crew->name}",
        });

        return back()->with('success', "Data {$crew->name} diperbarui.");
    }

    private function slotRules(): array
    {
        return [
            'lane' => ['required', Rule::in(array_keys(HostLiveScheduleService::LANES))],
            'start_hour' => ['required', 'integer', 'between:0,23'],
            'end_hour' => ['required', 'integer', 'between:1,24', 'gt:start_hour'],
            'live_crew_id' => ['nullable', 'integer', 'exists:live_crews,id'],
            'location' => ['nullable', 'string', 'max:80'],
            'note' => ['nullable', 'string', 'max:160'],
        ];
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
