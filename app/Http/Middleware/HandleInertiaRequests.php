<?php

namespace App\Http\Middleware;

use App\Enums\TaskStatus;
use App\Enums\UnifiedOrderStatus;
use App\Enums\UserRole;
use App\Models\Channel;
use App\Models\CrmCustomer;
use App\Models\DailyTask;
use App\Models\LoginAuditLog;
use App\Models\MasterSku;
use App\Models\OmnichannelOrder;
use App\Models\SyncLog;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';

    private static ?bool $tablesReady = null;

    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        /** @var User|null $user */
        $user = $request->user();
        $role = $user?->userRole();

        return [
            ...parent::share($request),
            'appName' => config('app.name', 'Junso CRM AI'),
            'auth' => [
                'user' => $user === null ? null : [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'role' => $role?->value ?? 'karyawan',
                    'role_label' => $role?->label() ?? 'Karyawan',
                    'home_path' => $role?->homePath() ?? '/karyawan',
                    'can_view_reports' => $role?->canViewFinancialReports() ?? false,
                    'can_manage_users' => $role?->canManageUsers() ?? false,
                    'can_manage_settings' => $role?->canManageSettings() ?? false,
                ],
            ],
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
            ],
            'navStats' => function () use ($user, $role): array {
                $empty = [
                    'readyToShip' => 0,
                    'connectedChannels' => 0,
                    'lowStock' => 0,
                    'pendingVips' => 0,
                    'pendingTasks' => 0,
                    'failedSyncs24h' => 0,
                    'failedLogins24h' => 0,
                ];

                if ($user === null || ! $this->hasAppTables()) {
                    return $empty;
                }

                $since24h = now()->subDay();

                if ($role === UserRole::Administrator) {
                    return [
                        ...$empty,
                        'connectedChannels' => Channel::query()->where('is_active', true)->count(),
                        'failedSyncs24h' => SyncLog::query()->where('created_at', '>=', $since24h)->where('status', 'failed')->count(),
                        'failedLogins24h' => LoginAuditLog::query()->where('created_at', '>=', $since24h)->whereIn('event', ['captcha_failed', 'login_failed', 'locked_out'])->count(),
                    ];
                }

                $lowStock = MasterSku::query()
                    ->where('is_active', true)
                    ->where('is_bundle', false)
                    ->whereColumn('stock_on_hand', '<=', 'safety_buffer')
                    ->count();

                $readyToShip = OmnichannelOrder::query()
                    ->where('status_unified', UnifiedOrderStatus::ReadyToShip->value)
                    ->count();

                if ($role === UserRole::Owner) {
                    $pendingTasks = DailyTask::query()->whereIn('status', [
                        TaskStatus::Pending->value,
                        TaskStatus::InProgress->value,
                        TaskStatus::Submitted->value,
                        TaskStatus::Revision->value,
                    ])->count();

                    $pendingVips = CrmCustomer::query()->where('membership_status', 'pending')->count();

                    return [
                        ...$empty,
                        'readyToShip' => $readyToShip,
                        'lowStock' => $lowStock,
                        'pendingVips' => $pendingVips,
                        'pendingTasks' => $pendingTasks,
                    ];
                }

                $pendingTasks = DailyTask::query()
                    ->where(fn ($q) => $q->where('assigned_to', $user->id)->orWhereNull('assigned_to'))
                    ->whereIn('status', [
                        TaskStatus::Pending->value,
                        TaskStatus::InProgress->value,
                        TaskStatus::Revision->value,
                    ])->count();

                return [
                    ...$empty,
                    'readyToShip' => $readyToShip,
                    'lowStock' => $lowStock,
                    'pendingTasks' => $pendingTasks,
                ];
            },
        ];
    }

    private function hasAppTables(): bool
    {
        if (self::$tablesReady !== null && ! app()->runningUnitTests()) {
            return self::$tablesReady;
        }

        $ready = Schema::hasTable('omnichannel_orders') && Schema::hasTable('daily_tasks');
        self::$tablesReady = $ready;

        return $ready;
    }
}
