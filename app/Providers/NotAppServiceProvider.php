<?php

namespace App\Providers;

use App\Http\Controllers\NotAppController;
use App\Models\DailyTask;
use App\Models\DailyTaskMessage;
use App\Models\PushSubscription;
use App\Services\Push\NotPushNotifier;
use App\Services\Push\WebPushService;
use Illuminate\Auth\Events\CurrentDeviceLogout;
use Illuminate\Auth\Events\Logout;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/**
 * Aplikasi HP NOT Junso: notifikasi untuk NOT baru dan pesan chat baru.
 * Dipasang lewat event model agar tidak mengubah alur kirim chat di halaman NOT website.
 */
class NotAppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(WebPushService::class);
        $this->app->singleton(NotPushNotifier::class);
    }

    public function boot(): void
    {
        DailyTask::created(fn (DailyTask $task) => $this->app->make(NotPushNotifier::class)->taskCreated($task));
        DailyTaskMessage::created(fn (DailyTaskMessage $message) => $this->app->make(NotPushNotifier::class)->messageCreated($message));

        // Keluar dari akun di HP ini: hentikan notifikasi akun itu di HP ini.
        Event::listen([Logout::class, CurrentDeviceLogout::class], function (Logout|CurrentDeviceLogout $event): void {
            $hash = request()->cookie(NotAppController::DEVICE_COOKIE);
            if (is_string($hash) && $event->user !== null) {
                PushSubscription::query()
                    ->where('endpoint_hash', $hash)
                    ->where('user_id', $event->user->getAuthIdentifier())
                    ->delete();
            }
        });
    }
}
