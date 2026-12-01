<?php

namespace App\Http\Controllers\Shop;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\MembershipApplicationService;
use App\Services\MembershipService;
use App\Services\TestimonialService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Halaman Junso Club: benefit & ajakan bergabung untuk guest; status
 * keanggotaan + poin untuk member (docs/prd.md §5, business-rules §6).
 */
class ClubController extends Controller
{
    public function __invoke(
        Request $request,
        MembershipService $membership,
        MembershipApplicationService $skinClub,
        TestimonialService $testimonials,
    ): Response {
        $user = $request->user();
        $discount = $membership->discountConfig();
        $payment = $skinClub->paymentInfo();

        return Inertia::render('club/index', [
            'membership' => $user instanceof User ? [
                'name' => $user->name,
                'points_balance' => $membership->balance($user),
            ] : null,
            'skinClub' => $user instanceof User ? [
                'is_member' => $user->hasActiveMembership(),
                'status' => $user->membership?->status->value,
                'fee' => $payment['fee'],
                'benefit_text' => $payment['benefit_text'],
                'duration_months' => $payment['duration_months'],
            ] : null,
            'rules' => [
                'rupiah_per_point' => $membership->rupiahPerPoint(),
                'discount_threshold' => $discount['threshold'],
                'discount_percent' => $discount['percent'],
            ],
            'testimonials' => $testimonials->published(),
        ]);
    }
}
