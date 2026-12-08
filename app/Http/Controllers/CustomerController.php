<?php

namespace App\Http\Controllers;

use App\Enums\RfmSegment;
use App\Models\CrmCustomer;
use App\Models\OmnichannelOrder;
use App\Services\AiInsightService;
use App\Services\OmnichannelSyncService;
use App\Services\RfmAnalyzerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class CustomerController extends Controller
{
    public function index(Request $request, OmnichannelSyncService $sync): Response
    {
        $canViewFinancials = $request->user()?->canViewFinancialReports() ?? false;
        $segment = (string) $request->query('segment', 'all');
        $search = trim((string) $request->query('search', ''));

        $repeatFrom = now('Asia/Jakarta')->subDays(90)->startOfDay()->utc();
        $repeatTo = now('Asia/Jakarta')->subDays(30)->endOfDay()->utc();

        $customers = CrmCustomer::query()
            ->when($segment === 'repeat_due', function ($q) use ($repeatFrom, $repeatTo): void {
                $q->whereNotNull('last_order_at')
                    ->whereBetween('last_order_at', [$repeatFrom, $repeatTo]);
            })
            ->when($segment !== 'all' && $segment !== 'repeat_due', fn ($q) => $q->where('rfm_segment', $segment))
            ->when($search !== '', function ($q) use ($search): void {
                $q->where(function ($sub) use ($search): void {
                    $sub->where('name', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%")
                        ->orWhere('phone_normalized', 'like', "%{$search}%")
                        ->orWhere('member_no', 'like', "%{$search}%");
                });
            })
            ->orderByDesc('total_spent')
            ->paginate(20)
            ->withQueryString()
            ->through(fn (CrmCustomer $c): array => [
                'id' => $c->id,
                'name' => $c->name,
                'email' => $c->email,
                'phone_normalized' => $c->phone_normalized,
                'wa_url' => $this->buildWaUrl($c->phone_normalized, $c->name),
                'city' => $c->city,
                'skin_type' => $c->skin_type,
                'member_no' => $c->member_no,
                'membership_status' => $c->membership_status,
                'points_balance' => $c->points_balance,
                'orders_count' => $c->orders_count,
                'total_spent' => $canViewFinancials ? $c->total_spent : null,
                'last_order_at' => $c->last_order_at?->toIso8601String(),
                'rfm_segment' => $c->rfm_segment->value,
                'rfm_label' => $c->rfm_segment->label(),
            ]);

        $repeatDueQuery = CrmCustomer::query()
            ->with(['orders' => fn ($q) => $q->with('items:id,omnichannel_order_id,product_name,qty')->latest('ordered_at')->limit(1)])
            ->whereNotNull('last_order_at')
            ->whereBetween('last_order_at', [$repeatFrom, $repeatTo])
            ->orderBy('last_order_at');

        $repeatDueCount = (clone $repeatDueQuery)->count();
        $repeatOrderQueue = (clone $repeatDueQuery)
            ->limit(12)
            ->get()
            ->map(function (CrmCustomer $c): array {
                $daysSince = $c->last_order_at !== null
                    ? (int) $c->last_order_at->diffInDays(now())
                    : 30;
                $lastOrder = $c->orders->first();
                $lastProduct = $lastOrder?->items?->first()?->product_name ?? 'produk Junso';
                $msg = "Halo Kak {$c->name}, sudah sekitar {$daysSince} hari sejak pembelian {$lastProduct} di Junso Official. Stok skincare-nya masih aman atau mau restock sekalian konsultasi kondisi kulitnya? 😊";

                return [
                    'id' => $c->id,
                    'name' => $c->name,
                    'phone_normalized' => $c->phone_normalized,
                    'city' => $c->city,
                    'skin_type' => $c->skin_type,
                    'orders_count' => $c->orders_count,
                    'days_since_last_order' => $daysSince,
                    'last_product' => $lastProduct,
                    'last_order_at' => $c->last_order_at?->toIso8601String(),
                    'wa_url' => $this->buildWaUrl($c->phone_normalized, $c->name, $msg),
                ];
            })
            ->values()
            ->all();

        $counts = CrmCustomer::query()
            ->selectRaw('rfm_segment, count(*) as total')
            ->groupBy('rfm_segment')
            ->pluck('total', 'rfm_segment')
            ->all();

        $webOverview = $sync->getWebBridgeOverview();

        return Inertia::render('customers/index', [
            'customers' => $customers,
            'repeatOrderQueue' => $repeatOrderQueue,
            'repeatDueCount' => $repeatDueCount,
            'customerSummary' => [
                'total_customers' => CrmCustomer::query()->count(),
                'web_customers' => $webOverview['synced_customers_count'],
                'active_members' => $webOverview['active_members'],
                'points_total' => $webOverview['points_total'],
                'source_url' => $webOverview['source_url'],
                'last_synced_at' => $webOverview['last_synced_at'],
            ],
            'filters' => [
                'segment' => $segment,
                'search' => $search,
            ],
            'segments' => array_map(fn (RfmSegment $s): array => [
                'value' => $s->value,
                'label' => $s->label(),
                'count' => (int) ($counts[$s->value] ?? 0),
            ], RfmSegment::cases()),
        ]);
    }

    private function buildWaUrl(?string $phone, string $name, ?string $customMessage = null): ?string
    {
        if ($phone === null || trim($phone) === '') {
            return null;
        }
        $digits = preg_replace('/\D+/', '', $phone) ?? '';
        if ($digits === '' || strlen($digits) < 9) {
            return null;
        }
        if (str_starts_with($digits, '0')) {
            $digits = '62'.substr($digits, 1);
        } elseif (! str_starts_with($digits, '62')) {
            $digits = '62'.$digits;
        }

        $text = $customMessage ?? "Halo Kak {$name}, terima kasih sudah berbelanja di Junso Official. Ada yang bisa kami bantu untuk rutinitas skincare-nya?";

        return 'https://wa.me/'.$digits.'?text='.rawurlencode($text);
    }

    public function show(Request $request, CrmCustomer $customer): Response
    {
        $canViewFinancials = $request->user()?->canViewFinancialReports() ?? false;
        $customer->load(['orders.channel:id,code,name', 'orders.items']);

        return Inertia::render('customers/show', [
            'customer' => [
                'id' => $customer->id,
                'junso_user_id' => $customer->junso_user_id,
                'name' => $customer->name,
                'email' => $customer->email,
                'phone_normalized' => $customer->phone_normalized,
                'city' => $customer->city,
                'province' => $customer->province,
                'skin_type' => $customer->skin_type,
                'goals' => $customer->goals ?? [],
                'interest' => $customer->interest,
                'member_no' => $customer->member_no,
                'membership_status' => $customer->membership_status,
                'points_balance' => $customer->points_balance,
                'orders_count' => $customer->orders_count,
                'total_spent' => $canViewFinancials ? $customer->total_spent : null,
                'last_order_at' => $customer->last_order_at?->toIso8601String(),
                'rfm_segment' => $customer->rfm_segment->value,
                'rfm_label' => $customer->rfm_segment->label(),
                'ai_notes' => $canViewFinancials
                    ? $customer->ai_notes
                    : ($customer->ai_notes !== null
                        ? (string) preg_replace('/\s*\(total\s+Rp\s*[\d\.,]+\)/i', '', $customer->ai_notes)
                        : null),
            ],
            'orders' => $customer->orders->map(fn (OmnichannelOrder $order): array => [
                'id' => $order->id,
                'order_number' => $order->order_number,
                'channel_code' => $order->channel?->code->value,
                'channel_name' => $order->channel?->name,
                'status_unified' => $order->status_unified->value,
                'status_label' => $order->status_unified->label(),
                'gross_amount' => $canViewFinancials ? $order->gross_amount : null,
                'ordered_at' => $order->ordered_at->toIso8601String(),
                'items_summary' => $order->items->map(fn ($i) => $i->product_name.' x'.$i->qty)->implode(', '),
            ])->values()->all(),
        ]);
    }

    public function recalculateRfm(RfmAnalyzerService $rfm): RedirectResponse
    {
        $count = $rfm->recalculateAll();

        return back()->with('success', "Segmentasi RFM berhasil dihitung ulang untuk {$count} pelanggan.");
    }

    public function aiInsight(Request $request, CrmCustomer $customer, AiInsightService $ai): JsonResponse
    {
        $canViewFinancials = $request->user()?->canViewFinancialReports() ?? false;

        return response()->json($ai->generateCustomerInsight($customer, $canViewFinancials));
    }
}
