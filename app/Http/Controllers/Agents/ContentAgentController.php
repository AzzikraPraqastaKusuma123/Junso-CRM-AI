<?php

namespace App\Http\Controllers\Agents;

use App\Http\Controllers\Controller;
use App\Models\ContentBrief;
use App\Models\MasterSku;
use App\Models\User;
use App\Services\Agents\ContentAssistantService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

/** Menu Asisten Konten untuk Fahmi, Fikri, Carlos, dan Neneng. */
class ContentAgentController extends Controller
{
    public function __construct(private readonly ContentAssistantService $service) {}

    public function index(Request $request): Response
    {
        $status = $request->input('status');

        return Inertia::render('agents/content', [
            'filters' => ['status' => is_string($status) ? $status : ''],
            'platforms' => ContentAssistantService::PLATFORMS,
            'canApprove' => $this->service->canApprove($request->user()),
            'team' => fn () => User::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'products' => fn () => MasterSku::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'counts' => fn () => collect(ContentBrief::STATUSES)->mapWithKeys(fn (string $s): array => [$s => ContentBrief::query()->where('status', $s)->count()]),
            'briefs' => fn () => ContentBrief::query()
                ->with(['pic:id,name', 'approver:id,name'])
                ->when(in_array($status, ContentBrief::STATUSES, true), fn ($q) => $q->where('status', $status))
                ->latest()
                ->limit(100)
                ->get()
                ->map(fn (ContentBrief $b): array => [
                    'id' => $b->id,
                    'kind' => $b->kind,
                    'title' => $b->title,
                    'platform' => $b->platform,
                    'is_wave' => $b->is_wave,
                    'products' => $b->products ?? [],
                    'body' => $b->body,
                    'status' => $b->status,
                    'scheduled_at' => $b->scheduled_at?->toIso8601String(),
                    'posted_url' => $b->posted_url,
                    'ai_engine' => $b->ai_engine,
                    'pic' => $b->pic?->name,
                    'approver' => $b->approver?->name,
                    'created_at' => $b->created_at?->toIso8601String(),
                ]),
        ]);
    }

    public function generate(Request $request): JsonResponse
    {
        $data = $this->validateDraft($request);

        try {
            return response()->json($this->service->generate(
                $data['kind'],
                $data['topic'],
                $data['platform'],
                array_map('intval', $data['sku_ids'] ?? []),
                (bool) ($data['is_wave'] ?? false),
                (int) ($data['minutes'] ?? 0),
            ));
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validateDraft($request);
        $extra = $request->validate([
            'title' => ['required', 'string', 'max:200'],
            'body' => ['required', 'string', 'max:20000'],
            'ai_engine' => ['nullable', Rule::in(['gemini', 'template', 'manual'])],
            'pic_user_id' => ['nullable', 'integer', 'exists:users,id'],
        ]);

        $isWave = (bool) ($data['is_wave'] ?? false);
        $skuIds = array_map('intval', $data['sku_ids'] ?? []);
        if ($isWave && $skuIds !== []) {
            return back()->with('error', 'Konten Wave harus tanpa produk.');
        }

        ContentBrief::query()->create([
            'kind' => $data['kind'],
            'title' => $extra['title'],
            'platform' => $data['platform'],
            'is_wave' => $isWave,
            'products' => $skuIds === [] ? [] : MasterSku::query()->whereIn('id', $skuIds)->pluck('name')->all(),
            'topic' => $data['topic'],
            'body' => $extra['body'],
            'status' => 'draf',
            'ai_engine' => $extra['ai_engine'] ?? 'manual',
            'pic_user_id' => $extra['pic_user_id'] ?? $request->user()->id,
            'created_by' => $request->user()->id,
        ]);

        return back()->with('success', 'Draf tersimpan. Minta persetujuan sebelum dijadwalkan.');
    }

    public function advance(Request $request, ContentBrief $brief): RedirectResponse
    {
        $data = $request->validate([
            'to' => ['required', Rule::in(ContentBrief::STATUSES)],
            'scheduled_at' => ['nullable', 'date'],
            'posted_url' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $this->service->advance($brief, $data['to'], $request->user(), $data);
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Status konten menjadi '.$data['to'].'.');
    }

    public function update(Request $request, ContentBrief $brief): RedirectResponse
    {
        if ($brief->status !== 'draf') {
            return back()->with('error', 'Hanya draf yang bisa diubah. Konten yang sudah disetujui tidak diubah diam-diam.');
        }
        $data = $request->validate([
            'title' => ['required', 'string', 'max:200'],
            'body' => ['required', 'string', 'max:20000'],
        ]);
        $brief->update($data);

        return back()->with('success', 'Draf diperbarui.');
    }

    public function destroy(Request $request, ContentBrief $brief): RedirectResponse
    {
        if ($brief->status === 'tayang') {
            return back()->with('error', 'Konten yang sudah tayang disimpan sebagai arsip.');
        }

        $user = $request->user();
        $canDelete = $user !== null && (
            $user->isOwner()
            || $brief->created_by === null
            || (int) $brief->created_by === (int) $user->id
            || (int) $brief->pic_user_id === (int) $user->id
        );
        abort_unless($canDelete, 403, 'Hanya Owner atau pembuat/PIC draf ini yang bisa menghapus.');

        $brief->delete();

        return back()->with('success', 'Draf dihapus.');
    }

    /** @return array<string, mixed> */
    private function validateDraft(Request $request): array
    {
        return $request->validate([
            'kind' => ['required', Rule::in(ContentBrief::KINDS)],
            'topic' => ['required', 'string', 'max:500'],
            'platform' => ['required', Rule::in(array_keys(ContentAssistantService::PLATFORMS))],
            'is_wave' => ['boolean'],
            'sku_ids' => ['array', 'max:5'],
            'sku_ids.*' => ['integer', 'exists:master_skus,id'],
            'minutes' => ['nullable', 'integer', 'min:5', 'max:240'],
        ]);
    }
}
