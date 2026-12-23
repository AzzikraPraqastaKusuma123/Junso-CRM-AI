<?php

namespace App\Http\Controllers;

use App\Models\SalesTarget;
use App\Services\SalesTargetService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SalesTargetController extends Controller
{
    public function index(Request $request, SalesTargetService $targets): JsonResponse
    {
        $month = (string) $request->query('month', now('Asia/Jakarta')->format('Y-m'));
        $canViewFinancials = $request->user()?->canViewFinancialReports() ?? false;

        return response()->json($targets->dashboard($month, $canViewFinancials));
    }

    public function store(Request $request, SalesTargetService $targets): JsonResponse
    {
        $validated = $request->validate([
            'period_month' => ['required', 'regex:/^\d{4}-\d{2}$/'],
            'scope_type' => ['required', 'in:channel,host,staff'],
            'scope_key' => ['required', 'string', 'max:100'],
            'scope_label' => ['required', 'string', 'max:120'],
            'target_units' => ['required', 'integer', 'min:0'],
            'target_gmv' => ['nullable', 'integer', 'min:0'],
            'commission_percent' => ['nullable', 'numeric', 'min:0', 'max:50'],
            'bonus_per_unit' => ['nullable', 'integer', 'min:0'],
            'min_achievement_pct' => ['nullable', 'integer', 'min:0', 'max:100'],
            'notes' => ['nullable', 'string', 'max:400'],
        ]);

        $row = $targets->upsert($validated, $request->user());

        return response()->json(['ok' => true, 'message' => 'Target penjualan dan aturan komisi berhasil disimpan.', 'id' => $row->id]);
    }

    public function destroy(Request $request, SalesTarget $salesTarget, SalesTargetService $targets): JsonResponse
    {
        $targets->delete($salesTarget, $request->user());

        return response()->json(['ok' => true, 'message' => 'Target dihapus.']);
    }
}
