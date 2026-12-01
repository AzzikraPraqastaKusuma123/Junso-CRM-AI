<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\AdjustPointsRequest;
use App\Models\Order;
use App\Models\PointTransaction;
use App\Models\User;
use App\Services\MembershipService;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

class MemberController extends Controller
{
    public function __construct(private MembershipService $membership) {}

    public function index(): Response
    {
        $members = User::query()
            ->withCount('orders')
            ->withSum('pointTransactions as points_balance', 'points')
            ->latest()
            ->paginate(15)
            ->through(fn (User $user): array => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'is_admin' => $user->is_admin,
                'orders_count' => $user->orders_count,
                'points_balance' => (int) ($user->points_balance ?? 0),
                'joined_at' => $user->created_at?->toIso8601String(),
            ]);

        return Inertia::render('admin/members/index', ['members' => $members]);
    }

    public function show(User $member): Response
    {
        // Dua daftar berdampingan → nama parameter halaman berbeda + withQueryString
        // agar masing-masing bisa berpindah halaman tanpa mengganggu yang lain.
        $orders = $member->orders()
            ->latest()
            ->paginate(10, ['*'], 'orders_page')
            ->withQueryString()
            ->through(fn (Order $order): array => [
                'id' => $order->id,
                'order_number' => $order->order_number,
                'status' => $order->status->value,
                'status_label' => $order->status->label(),
                'total' => $order->total,
                'created_at' => $order->created_at?->toIso8601String(),
            ]);

        $points = $member->pointTransactions()
            ->latest()
            ->paginate(10, ['*'], 'points_page')
            ->withQueryString()
            ->through(fn (PointTransaction $tx): array => [
                'id' => $tx->id,
                'type' => $tx->type->value,
                'type_label' => $tx->type->label(),
                'points' => $tx->points,
                'note' => $tx->note,
                'created_at' => $tx->created_at?->toIso8601String(),
            ]);

        return Inertia::render('admin/members/show', [
            'member' => [
                'id' => $member->id,
                'name' => $member->name,
                'email' => $member->email,
                'is_admin' => $member->is_admin,
                'joined_at' => $member->created_at?->toIso8601String(),
                'points_balance' => $this->membership->balance($member),
            ],
            'orders' => $orders,
            'points' => $points,
        ]);
    }

    public function adjustPoints(AdjustPointsRequest $request, User $member): RedirectResponse
    {
        $this->membership->adjust(
            $member,
            (int) $request->validated('points'),
            (string) $request->validated('note'),
            $request->user(),
        );

        return back()->with('success', 'Poin member berhasil disesuaikan.');
    }
}
