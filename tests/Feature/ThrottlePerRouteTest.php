<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class ThrottlePerRouteTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Route::middleware(['web', 'throttle:60,1'])->get('/_uji/polling', fn () => 'ok')->name('uji.polling');
        Route::middleware(['web', 'throttle:5,1'])->get('/_uji/tombol', fn () => 'ok')->name('uji.tombol');
        Route::middleware(['web', 'throttle:120,1'])->group(function () {
            Route::get('/_uji/grup', fn () => 'ok')->name('uji.grup');
            Route::get('/_uji/grup-ketat', fn () => 'ok')->middleware('throttle:3,1')->name('uji.grup-ketat');
        });
    }

    public function test_polling_does_not_use_up_another_route_limit(): void
    {
        $this->actingAs(User::factory()->create());

        for ($i = 0; $i < 22; $i++) {
            $this->get('/_uji/polling')->assertOk();
        }

        $this->get('/_uji/tombol')->assertOk();
    }

    public function test_each_route_still_has_its_own_limit(): void
    {
        $this->actingAs(User::factory()->create());

        for ($i = 0; $i < 5; $i++) {
            $this->get('/_uji/tombol')->assertOk();
        }

        $this->get('/_uji/tombol')->assertStatus(429);
        $this->get('/_uji/polling')->assertOk();
    }

    public function test_group_limit_and_route_limit_count_separately(): void
    {
        $this->actingAs(User::factory()->create());

        for ($i = 0; $i < 10; $i++) {
            $this->get('/_uji/grup')->assertOk();
        }

        for ($i = 0; $i < 3; $i++) {
            $this->get('/_uji/grup-ketat')->assertOk();
        }

        $this->get('/_uji/grup-ketat')->assertStatus(429);
    }
}
