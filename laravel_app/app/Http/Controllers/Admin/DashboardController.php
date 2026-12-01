<?php

namespace App\Http\Controllers\Admin;

use App\Enums\MembershipStatus;
use App\Enums\OrderStatus;
use App\Http\Controllers\Controller;
use App\Models\Membership;
use App\Models\Order;
use App\Models\OrderItem;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function __invoke(): Response
    {
        $revenueStatuses = [
            OrderStatus::Processing->value,
            OrderStatus::Shipped->value,
            OrderStatus::Completed->value,
        ];

        return Inertia::render('admin/dashboard', [
            'stats' => [
                'new_orders_today' => Order::query()
                    ->whereDate('created_at', today())
                    ->count(),
                'awaiting_verification' => Order::query()
                    ->where('status', OrderStatus::AwaitingVerification->value)
                    ->count(),
                'revenue_this_month' => (int) Order::query()
                    ->whereIn('status', $revenueStatuses)
                    ->whereBetween('created_at', [now()->startOfMonth(), now()->endOfMonth()])
                    ->sum('total'),
                'orders_this_month' => Order::query()
                    ->whereIn('status', $revenueStatuses)
                    ->whereBetween('created_at', [now()->startOfMonth(), now()->endOfMonth()])
                    ->count(),
                'memberships_pending' => Membership::query()
                    ->where('status', MembershipStatus::Pending->value)
                    ->count(),
                'memberships_active' => Membership::query()
                    ->where('status', MembershipStatus::Active->value)
                    ->count(),
            ],
            'best_sellers' => OrderItem::query()
                ->select('product_name', DB::raw('SUM(qty) as total_qty'))
                ->whereHas('order', fn ($query) => $query
                    ->where('status', '!=', OrderStatus::Cancelled->value)
                    ->where('created_at', '>=', now()->subDays(30)))
                ->groupBy('product_name')
                ->orderByDesc('total_qty')
                ->limit(5)
                ->get()
                ->map(fn (OrderItem $item): array => [
                    'product_name' => $item->product_name,
                    'total_qty' => (int) $item->getAttribute('total_qty'),
                ])
                ->all(),
        ]);
    }
}
