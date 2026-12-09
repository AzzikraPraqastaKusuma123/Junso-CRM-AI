<?php

namespace App\Http\Controllers;

use App\Enums\Permission;
use App\Models\AccurateInsight;
use App\Services\AccurateInsightService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

/**
 * Halaman Owner: impor file Accurate dan analisis AI atas datanya.
 */
class AccurateController extends Controller
{
    public function index(Request $request, AccurateInsightService $insights): Response
    {
        $period = $insights->normalizePeriod((string) $request->query('period', 'all'));
        $selectedId = (int) $request->query('insight', 0);

        $history = AccurateInsight::query()
            ->with('creator:id,name')
            ->latest('id')
            ->limit(12)
            ->get();

        $current = $selectedId > 0
            ? ($history->firstWhere('id', $selectedId) ?? AccurateInsight::query()->with('creator:id,name')->find($selectedId))
            : $history->first();

        return Inertia::render('accurate/index', [
            'period' => $period,
            'periods' => collect(AccurateInsightService::PERIODS)
                ->map(fn (string $label, string $value): array => ['value' => $value, 'label' => $label])
                ->values()
                ->all(),
            'facts' => $insights->facts($period),
            'aiReady' => $insights->aiReady(),
            'canImport' => $request->user()?->hasPermission(Permission::ProductsEdit) ?? false,
            'insight' => $current ? $this->present($current) : null,
            'history' => $history->map(fn (AccurateInsight $i): array => [
                'id' => $i->id,
                'period_label' => $i->period_label,
                'created_at' => $i->created_at?->toIso8601String(),
                'creator' => $i->creator?->name,
            ])->all(),
        ]);
    }

    public function analyze(Request $request, AccurateInsightService $insights): RedirectResponse
    {
        $validated = $request->validate([
            'period' => ['required', 'string', 'in:'.implode(',', array_keys(AccurateInsightService::PERIODS))],
        ]);

        try {
            $insight = $insights->analyze($request->user(), $validated['period']);
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()
            ->to('/accurate?period='.$validated['period'].'&insight='.$insight->id)
            ->with('success', 'Analisis AI selesai dan tersimpan.');
    }

    /**
     * @return array<string, mixed>
     */
    private function present(AccurateInsight $insight): array
    {
        return [
            'id' => $insight->id,
            'period_label' => $insight->period_label,
            'content' => $insight->content,
            'model' => $insight->model,
            'created_at' => $insight->created_at?->toIso8601String(),
            'creator' => $insight->creator?->name,
            'facts' => [
                'jumlah_faktur' => $insight->facts['jumlah_faktur'] ?? 0,
                'omzet' => $insight->facts['omzet'] ?? 0,
            ],
        ];
    }
}
