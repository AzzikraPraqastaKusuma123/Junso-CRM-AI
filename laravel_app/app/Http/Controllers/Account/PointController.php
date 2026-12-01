<?php

namespace App\Http\Controllers\Account;

use App\Http\Controllers\Controller;
use App\Models\PointTransaction;
use App\Services\MembershipService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class PointController extends Controller
{
    public function __construct(private MembershipService $membership) {}

    public function index(Request $request): Response
    {
        $user = $request->user();

        $transactions = $user->pointTransactions()
            ->latest()
            ->paginate(15)
            ->through(fn (PointTransaction $tx): array => [
                'id' => $tx->id,
                'type' => $tx->type->value,
                'type_label' => $tx->type->label(),
                'points' => $tx->points,
                'note' => $tx->note,
                'created_at' => $tx->created_at?->toIso8601String(),
            ]);

        return Inertia::render('account/points', [
            'balance' => $this->membership->balance($user),
            'transactions' => $transactions,
        ]);
    }
}
