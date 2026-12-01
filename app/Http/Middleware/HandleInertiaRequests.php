<?php

namespace App\Http\Middleware;

use App\Enums\UnifiedOrderStatus;
use App\Models\Channel;
use App\Models\OmnichannelOrder;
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
        return [
            ...parent::share($request),
            'appName' => config('app.name', 'Junso CRM AI'),
            'auth' => [
                'user' => $request->user() === null ? null : [
                    'id' => $request->user()->id,
                    'name' => $request->user()->name,
                    'email' => $request->user()->email,
                ],
            ],
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
            ],
            'navStats' => function (): array {
                if (! Schema::hasTable('omnichannel_orders')) {
                    return ['readyToShip' => 0, 'connectedChannels' => 0];
                }

                return [
                    'readyToShip' => OmnichannelOrder::query()
                        ->where('status_unified', UnifiedOrderStatus::ReadyToShip->value)
                        ->count(),
                    'connectedChannels' => Channel::query()
                        ->where('is_active', true)
                        ->count(),
                ];
            },
        ];
    }
}
