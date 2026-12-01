<?php

namespace App\Http\Controllers\Admin;

use App\Enums\MembershipStatus;
use App\Http\Controllers\Controller;
use App\Models\Membership;
use App\Services\MembershipApplicationService;
use App\Services\MembershipNotifier;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Kelola pendaftaran Junso Skin Club: lihat pengajuan, aktifkan, atau tolak.
 */
class MembershipController extends Controller
{
    public function __construct(
        private MembershipApplicationService $service,
        private MembershipNotifier $notifier,
    ) {}

    public function index(Request $request): Response
    {
        $status = $request->string('status')->toString();

        $memberships = Membership::query()
            ->with('user:id,name,email')
            ->when(
                in_array($status, array_column(MembershipStatus::cases(), 'value'), true),
                fn ($query) => $query->where('status', $status),
            )
            ->latest('applied_at')
            ->paginate(15)
            ->withQueryString()
            ->through(fn (Membership $m): array => [
                'id' => $m->id,
                'name' => $m->user?->name,
                'email' => $m->user?->email,
                'member_no' => $m->member_no,
                'tier' => $m->tier,
                'status' => $m->status->value,
                'status_label' => $m->status->label(),
                'applied_at' => $m->applied_at?->toIso8601String(),
                'expires_at' => $m->expires_at?->toIso8601String(),
            ]);

        return Inertia::render('admin/memberships/index', [
            'memberships' => $memberships,
            'filter' => ['status' => $status],
            'statuses' => array_map(
                fn (MembershipStatus $s): array => ['value' => $s->value, 'label' => $s->label()],
                MembershipStatus::cases(),
            ),
        ]);
    }

    public function show(Membership $membership): Response
    {
        $membership->load('user:id,name,email');

        return Inertia::render('admin/memberships/show', [
            'membership' => [
                'id' => $membership->id,
                'name' => $membership->user?->name,
                'email' => $membership->user?->email,
                'member_no' => $membership->member_no,
                'tier' => $membership->tier,
                'status' => $membership->status->value,
                'status_label' => $membership->status->label(),
                // 'doku' = iuran otomatis (aktif sendiri lewat webhook, tombol
                // di bawah cuma override manual); null = alur lama transfer +
                // WhatsApp (docs/business-rules.md §6a).
                'payment_gateway' => $membership->payment_gateway,
                'phone' => $membership->phone,
                'address' => $membership->address,
                'shipping_province' => $membership->shipping_province,
                'shipping_city' => $membership->shipping_city,
                'shipping_district' => $membership->shipping_district,
                'shipping_postal_code' => $membership->shipping_postal_code,
                'shipping_service' => $membership->shipping_service,
                'shipping_cost' => $membership->shipping_cost,
                'shipping_free' => $membership->shipping_free,
                'skin_type' => $this->label(Membership::SKIN_TYPES, $membership->skin_type),
                'goals' => array_map(
                    fn (string $g): string => Membership::GOALS[$g] ?? $g,
                    $membership->goals ?? [],
                ),
                'interest' => $this->label(Membership::INTERESTS, $membership->interest),
                'birthdate' => $membership->birthdate?->toDateString(),
                'applied_at' => $membership->applied_at?->toIso8601String(),
                'started_at' => $membership->started_at?->toIso8601String(),
                'expires_at' => $membership->expires_at?->toIso8601String(),
                'admin_note' => $membership->admin_note,
            ],
        ]);
    }

    public function activate(Request $request, Membership $membership): RedirectResponse
    {
        $this->service->activate($membership, $request->user());
        $this->notifier->activated($membership);

        return back()->with('success', 'Keanggotaan diaktifkan. Nomor kartu diterbitkan & email terkirim.');
    }

    public function reject(Request $request, Membership $membership): RedirectResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
        ]);

        $this->service->reject($membership, $request->user(), $validated['reason']);
        $this->notifier->rejected($membership, $validated['reason']);

        return back()->with('success', 'Pendaftaran ditolak & email terkirim.');
    }

    /**
     * @param  array<string, string>  $map
     */
    private function label(array $map, ?string $value): ?string
    {
        return $value !== null ? ($map[$value] ?? $value) : null;
    }
}
