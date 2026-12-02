<?php

namespace App\Http\Middleware;

use App\Enums\TaskStatus;
use App\Enums\UnifiedOrderStatus;
use App\Models\Channel;
use App\Models\CrmCustomer;
use App\Models\DailyTask;
use App\Models\MasterSku;
use App\Models\OmnichannelOrder;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';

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
                    'can_view_reports' => $role?->canViewFinancialReports() ?? false,
                    'can_manage_users' => $role?->canManageUsers() ?? false,
                    'can_manage_settings' => $role?->canManageSettings() ?? false,
                ],
            ],
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
            ],
            'navStats' => function () use ($user): array {
                if (! Schema::hasTable('omnichannel_orders')) {
                    return [
                        'readyToShip' => 0,
                        'connectedChannels' => 0,
                        'lowStock' => 0,
                        'pendingVips' => 0,
                        'pendingTasks' => 0,
                    ];
                }

                $lowStock = Schema::hasTable('master_skus')
                    ? MasterSku::query()
                        ->where('is_active', true)
                        ->where('is_bundle', false)
                        ->whereColumn('stock_on_hand', '<=', 'safety_buffer')
                        ->count()
                    : 0;

                $pendingVips = Schema::hasTable('crm_customers')
                    ? CrmCustomer::query()->where('membership_status', 'pending')->count()
                    : 0;

                $pendingTasks = 0;
                if ($user !== null && Schema::hasTable('daily_tasks')) {
                    $taskQuery = DailyTask::query();
                    if ($user->canViewFinancialReports()) {
                        $pendingTasks = $taskQuery->whereIn('status', [
                            TaskStatus::Pending->value,
                            TaskStatus::InProgress->value,
                            TaskStatus::Submitted->value,
                            TaskStatus::Revision->value,
                        ])->count();
                    } else {
                        $pendingTasks = $taskQuery
                            ->where(fn ($q) => $q->where('assigned_to', $user->id)->orWhereNull('assigned_to'))
                            ->whereIn('status', [
                                TaskStatus::Pending->value,
                                TaskStatus::InProgress->value,
                                TaskStatus::Revision->value,
                            ])->count();
                    }
                }

                return [
                    'readyToShip' => OmnichannelOrder::query()
                        ->where('status_unified', UnifiedOrderStatus::ReadyToShip->value)
                        ->count(),
                    'connectedChannels' => Channel::query()
                        ->where('is_active', true)
                        ->count(),
                    'lowStock' => $lowStock,
                    'pendingVips' => $pendingVips,
                    'pendingTasks' => $pendingTasks,
                ];
            },
        ];
    }
}
