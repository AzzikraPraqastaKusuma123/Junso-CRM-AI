<?php

namespace Tests\Feature;

use App\Enums\Permission;
use App\Enums\UserRole;
use App\Models\LiveCrew;
use App\Models\LiveCrewShift;
use App\Models\LiveHostSlot;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class HostLiveScheduleTest extends TestCase
{
    use RefreshDatabase;

    /** Karyawan baru otomatis dapat izin bawaan; tes ini mengatur izinnya sendiri. */
    private function user(UserRole $role, array $permissions = []): User
    {
        $user = User::factory()->create(['role' => $role->value, 'is_active' => true]);
        if ($role === UserRole::Karyawan) {
            $user->syncPermissions($permissions);
        }

        return $user;
    }

    private function crew(string $name, string $role = 'host'): LiveCrew
    {
        return LiveCrew::query()->create(['name' => $name, 'role' => $role]);
    }

    private function slot(LiveCrew $crew, string $lane, int $start, int $end, string $date = '2026-12-14'): array
    {
        return ['slot_date' => $date, 'lane' => $lane, 'start_hour' => $start, 'end_hour' => $end, 'live_crew_id' => $crew->id];
    }

    public function test_everyone_can_view_but_only_owner_or_permission_can_edit(): void
    {
        $tasya = $this->crew('Tasya');
        LiveHostSlot::query()->create([...$this->slot($tasya, 'tiktok', 19, 22), 'slot_date' => '2026-12-14']);

        $this->actingAs($this->user(UserRole::Karyawan))
            ->get('/tasks?mode=live&date_live=2026-12-14')
            ->assertInertia(fn (Assert $page) => $page
                ->where('hostLive.can_edit', false)
                ->where('hostLive.date', '2026-12-14')
                ->has('hostLive.day_slots', 1)
                ->where('hostLive.day_slots.0.crew_name', 'Tasya')
                ->where('hostLive.day_slots.0.lane', 'tiktok'));

        $this->actingAs($this->user(UserRole::Owner))
            ->get('/tasks?mode=live&date_live=2026-12-14')
            ->assertInertia(fn (Assert $page) => $page->where('hostLive.can_edit', true));

        $this->actingAs($this->user(UserRole::Karyawan, [Permission::LiveScheduleManage]))
            ->get('/tasks?mode=live&date_live=2026-12-14')
            ->assertInertia(fn (Assert $page) => $page->where('hostLive.can_edit', true));
    }

    public function test_karyawan_without_permission_cannot_change_schedule(): void
    {
        $tasya = $this->crew('Tasya');

        $this->actingAs($this->user(UserRole::Karyawan))
            ->post('/tasks/host-live/slots', $this->slot($tasya, 'tiktok', 19, 22))
            ->assertSessionHas('error');

        // Izin lain, misalnya kelola penjualan, tidak cukup untuk membuat jadwal.
        $this->actingAs($this->user(UserRole::Karyawan, [Permission::SalesManage, Permission::OrdersManage]))
            ->post('/tasks/host-live/slots', $this->slot($tasya, 'tiktok', 19, 22))
            ->assertSessionHas('error');

        $this->assertSame(0, LiveHostSlot::query()->count());

        $this->actingAs($this->user(UserRole::Karyawan, [Permission::LiveScheduleManage]))
            ->post('/tasks/host-live/slots', $this->slot($tasya, 'tiktok', 19, 22))
            ->assertSessionHas('success');

        $this->assertSame(1, LiveHostSlot::query()->count());
    }

    public function test_same_person_cannot_be_scheduled_twice_in_overlapping_hours(): void
    {
        $owner = $this->user(UserRole::Owner);
        $tasya = $this->crew('Tasya');
        $rifda = $this->crew('Rifda');

        $this->actingAs($owner)->post('/tasks/host-live/slots', $this->slot($tasya, 'tiktok', 19, 22))->assertSessionHasNoErrors();
        $this->actingAs($owner)->post('/tasks/host-live/slots', $this->slot($tasya, 'shopee', 21, 23))
            ->assertSessionHasErrors('live_crew_id');
        // Berbeda orang di kolom yang sama boleh, contoh host berdua.
        $this->actingAs($owner)->post('/tasks/host-live/slots', $this->slot($rifda, 'tiktok', 19, 22))->assertSessionHasNoErrors();
        // Jam bersambung tidak bentrok.
        $this->actingAs($owner)->post('/tasks/host-live/slots', $this->slot($tasya, 'content', 22, 23))->assertSessionHasNoErrors();

        $this->assertSame(3, LiveHostSlot::query()->count());
    }

    public function test_repeat_fills_selected_weekdays_and_skips_clashes(): void
    {
        $owner = $this->user(UserRole::Owner);
        $neneng = $this->crew('Neneng');
        // Rabu 16 Desember sudah ada jadwal Neneng di jam yang sama.
        LiveHostSlot::query()->create($this->slot($neneng, 'shopee', 10, 12, '2026-12-16'));

        // Senin 14 sampai Minggu 20 Desember, hanya Senin sampai Jumat.
        $this->actingAs($owner)->post('/tasks/host-live/slots', [
            ...$this->slot($neneng, 'tiktok', 7, 11),
            'repeat_until' => '2026-12-20',
            'weekdays' => [1, 2, 3, 4, 5],
        ])->assertSessionHas('success');

        $dates = LiveHostSlot::query()->where('lane', 'tiktok')->orderBy('slot_date')->get()
            ->map(fn (LiveHostSlot $s): string => $s->slot_date->toDateString())->all();
        $this->assertSame(['2026-12-14', '2026-12-15', '2026-12-17', '2026-12-18'], $dates);
    }

    public function test_copy_day_skips_or_replaces_existing_days(): void
    {
        $owner = $this->user(UserRole::Owner);
        $tasya = $this->crew('Tasya');
        $rafli = $this->crew('Rafli', 'operator');
        LiveHostSlot::query()->create($this->slot($tasya, 'tiktok', 19, 22));
        LiveHostSlot::query()->create($this->slot($rafli, 'operator', 7, 16));
        LiveHostSlot::query()->create($this->slot($tasya, 'shopee', 7, 10, '2026-12-16'));

        $this->actingAs($owner)->post('/tasks/host-live/copy-day', [
            'from' => '2026-12-14', 'to_start' => '2026-12-15', 'to_end' => '2026-12-16', 'replace' => false,
        ])->assertSessionHas('success');

        $this->assertSame(2, LiveHostSlot::query()->whereDate('slot_date', '2026-12-15')->count());
        $this->assertSame(1, LiveHostSlot::query()->whereDate('slot_date', '2026-12-16')->count());

        $this->actingAs($owner)->post('/tasks/host-live/copy-day', [
            'from' => '2026-12-14', 'to_start' => '2026-12-16', 'to_end' => '2026-12-16', 'replace' => true,
        ]);
        $this->assertSame(['operator', 'tiktok'], LiveHostSlot::query()->whereDate('slot_date', '2026-12-16')
            ->orderBy('lane')->pluck('lane')->all());
    }

    public function test_shifts_fill_ranges_and_schedule_flags_off_days_and_overtime(): void
    {
        $owner = $this->user(UserRole::Owner);
        $rian = $this->crew('Rian', 'operator');
        $tasya = $this->crew('Tasya');

        $this->actingAs($owner)->put('/tasks/host-live/shifts', [
            'live_crew_id' => $rian->id, 'date_from' => '2026-12-14', 'date_to' => '2026-12-20',
            'code' => 'C', 'weekdays' => [1, 2, 3, 4, 5],
        ])->assertSessionHas('success');
        $this->actingAs($owner)->put('/tasks/host-live/shifts', [
            'live_crew_id' => $tasya->id, 'date_from' => '2026-12-14', 'code' => 'SICK',
        ]);

        $this->assertSame(5, LiveCrewShift::query()->where('live_crew_id', $rian->id)->count());
        $c = LiveCrewShift::query()->where('live_crew_id', $rian->id)->first();
        $this->assertSame(['13:00', '22:00'], [$c->starts_at, $c->ends_at]);

        // Operator sampai jam 24 padahal shift C selesai jam 22: 2 jam di luar shift.
        LiveHostSlot::query()->create($this->slot($rian, 'operator', 15, 24));
        // Tasya sakit tapi masih ada di jadwal.
        LiveHostSlot::query()->create($this->slot($tasya, 'tiktok', 19, 22));

        $this->actingAs($owner)->get('/tasks?mode=live&date_live=2026-12-14')
            ->assertInertia(fn (Assert $page) => $page
                ->where('hostLive.days.2026-12-14.off_day', 1)
                ->where('hostLive.shifts.'.$rian->id.'.2026-12-14.code', 'C')
                ->where('hostLive.day_slots', fn ($slots) => collect($slots)->firstWhere('lane', 'operator')['outside_hours'] === 2
                    && collect($slots)->firstWhere('lane', 'tiktok')['off_day'] !== null));

        // Kosongkan shift.
        $this->actingAs($owner)->put('/tasks/host-live/shifts', [
            'live_crew_id' => $tasya->id, 'date_from' => '2026-12-14', 'code' => null,
        ]);
        $this->assertSame(0, LiveCrewShift::query()->where('live_crew_id', $tasya->id)->count());
    }

    public function test_import_command_is_safe_to_run_twice(): void
    {
        $path = 'storage/framework/testing/jadwal-host-live-test.json';
        @mkdir(base_path('storage/framework/testing'), 0777, true);
        file_put_contents(base_path($path), json_encode([
            'crews' => [
                ['name' => 'Tasya', 'role' => 'host', 'is_freelance' => false, 'is_active' => true, 'sort_order' => 1],
                ['name' => 'Rafli', 'role' => 'operator', 'is_freelance' => false, 'is_active' => true, 'sort_order' => 2],
            ],
            'shifts' => [['Tasya', '2026-12-01', 'C', '13:00', '22:00', null]],
            'slots' => [
                ['2026-12-01', 19, 22, 'tiktok', 'Tasya', null],
                ['2026-12-01', 7, 16, 'operator', 'Rafli', null],
                ['2026-12-01', 14, 17, 'external', null, 'Amatera'],
            ],
        ]));

        $this->artisan('jadwal-live:import', ['file' => $path])->assertSuccessful();
        $this->artisan('jadwal-live:import', ['file' => $path])->assertSuccessful();
        @unlink(base_path($path));

        $this->assertSame(2, LiveCrew::query()->count());
        $this->assertSame(1, LiveCrewShift::query()->count());
        $this->assertSame(3, LiveHostSlot::query()->count());
        $this->assertNull(LiveHostSlot::query()->where('lane', 'external')->value('live_crew_id'));
    }

    public function test_inputter_name_and_history_are_recorded_and_editors_listed(): void
    {
        $tasya = $this->crew('Tasya');
        $owner = $this->user(UserRole::Owner);
        $maker = $this->user(UserRole::Karyawan, [Permission::LiveScheduleManage]);
        $maker->update(['name' => 'Rina Penjadwal']);
        $other = $this->user(UserRole::Karyawan, [Permission::SalesManage]);
        $other->update(['name' => 'Budi Gudang']);

        $this->actingAs($maker)
            ->post('/tasks/host-live/slots', $this->slot($tasya, 'tiktok', 19, 22))
            ->assertSessionHas('success');
        $slot = LiveHostSlot::query()->firstOrFail();
        $this->assertSame($maker->id, $slot->created_by);

        $this->actingAs($maker)
            ->put("/tasks/host-live/slots/{$slot->id}", $this->slot($tasya, 'tiktok', 18, 22))
            ->assertSessionHas('success');
        $this->actingAs($maker)
            ->put('/tasks/host-live/shifts', ['live_crew_id' => $tasya->id, 'date_from' => '2026-12-14', 'date_to' => '2026-12-14', 'code' => 'B'])
            ->assertSessionHas('success');

        foreach (['tambah', 'ubah', 'shift'] as $action) {
            $this->assertDatabaseHas('live_schedule_logs', ['user_id' => $maker->id, 'action' => $action]);
        }

        $names = fn ($editors): array => collect($editors)->pluck('name')->all();

        $this->actingAs($other)
            ->get('/tasks?mode=live&date_live=2026-12-14')
            ->assertInertia(fn (Assert $page) => $page
                ->where('hostLive.can_edit', false)
                ->where('hostLive.day_slots.0.input_by', 'Rina Penjadwal')
                ->where("hostLive.shifts.{$tasya->id}.2026-12-14.by", 'Rina Penjadwal')
                ->where('hostLive.logs.0.by', 'Rina Penjadwal')
                ->where('hostLive.logs.0.action', 'shift')
                ->where('hostLive.editors', fn ($editors) => in_array('Rina Penjadwal', $names($editors), true)
                    && in_array($owner->name, $names($editors), true)
                    && ! in_array('Budi Gudang', $names($editors), true)));

        $this->actingAs($maker)->delete("/tasks/host-live/slots/{$slot->id}")->assertSessionHas('success');
        $this->assertDatabaseHas('live_schedule_logs', ['user_id' => $maker->id, 'action' => 'hapus']);
    }
}
