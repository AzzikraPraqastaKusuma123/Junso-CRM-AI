<?php

namespace App\Http\Controllers\Studio;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\StudioClaudeKey;
use App\Models\StudioProject;
use App\Services\ActivityService;
use App\Services\Social\UploadPageService;
use App\Services\Studio\StudioMedia;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Daftar proyek dan halaman editor Studio Editor AI. */
class ProjectController extends Controller
{
    public function index(Request $request): Response
    {
        $user = $request->user();
        $canSeeAll = in_array($user->userRole(), [UserRole::Owner, UserRole::Administrator], true);
        $query = StudioProject::query()->with('user:id,name,role')->latest('updated_at');
        if (! $canSeeAll) {
            $query->where('user_id', $user->id);
        }

        // Kolom data yang besar tidak ikut diambil, jadi daftar tetap cepat walau proyeknya banyak.
        return Inertia::render('proyek/index', [
            'canSeeAll' => $canSeeAll,
            'projects' => $query->limit(200)->get(['id', 'user_id', 'title', 'aspect', 'duration', 'revision', 'meta', 'created_at', 'updated_at'])->map(function (StudioProject $p) use ($user): array {
                $audit = $p->auditSummary();

                return [
                    'id' => $p->id,
                    'title' => $p->title,
                    'aspect' => $p->aspect,
                    'duration' => $p->duration,
                    'revision' => (int) $p->revision,
                    'owner' => $audit['created_by_name'],
                    'created_by_name' => $audit['created_by_name'],
                    'created_by_role' => $audit['created_by_role'],
                    'created_at' => $audit['created_at'],
                    'updated_by_name' => $audit['updated_by_name'],
                    'updated_by_role' => $audit['updated_by_role'],
                    'mine' => $p->isOwnedBy($user),
                    'updated_at' => $p->updated_at?->timezone('Asia/Jakarta')->format('d M Y H.i'),
                    'history' => $audit['history'],
                ];
            }),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        if (StudioClaudeKey::blocks($request->user())) {
            return redirect()->route('studio.claude.show')->with('error', 'Sambungkan Claude dulu. Studio Editor AI wajib tersambung dengan Claude sebelum membuat proyek.');
        }
        $data = $request->validate([
            'title' => ['required', 'string', 'max:120'],
            'aspect' => ['required', Rule::in(array_keys(StudioProject::ASPECTS))],
        ]);

        $user = $request->user();
        $project = StudioProject::query()->create($data + [
            'user_id' => $user->id,
            'data' => null,
            'meta' => StudioProject::withInitialAudit(
                $user,
                'dibuat',
                'Membuat proyek baru (rasio '.$data['aspect'].')',
            ),
            'duration' => 0,
        ]);

        app(ActivityService::class)->record(
            actor: $user,
            module: 'Studio Editor AI',
            message: "{$user->name} membuat proyek Studio baru: \"{$project->title}\".",
            publicMessage: "{$user->name} membuat proyek Studio baru: \"{$project->title}\".",
            link: '/studio/proyek/'.$project->id,
            action: 'studio.projects.store',
        );

        return redirect()->route('studio.projects.show', $project);
    }

    public function show(Request $request, StudioProject $project, StudioMedia $media): Response
    {
        abort_unless($project->canBeOpenedBy($request->user()), 403);
        $project->loadMissing('user:id,name,role');
        [$width, $height] = StudioProject::ASPECTS[$project->aspect] ?? StudioProject::ASPECTS['9:16'];
        $audit = $project->auditSummary();

        return Inertia::render('proyek/editor', [
            'project' => [
                'id' => $project->id,
                'title' => $project->title,
                'aspect' => $project->aspect,
                'width' => $width,
                'height' => $height,
                'data' => $project->data,
                'meta' => $project->meta,
                'revision' => (int) $project->revision,
                'can_edit' => $project->isOwnedBy($request->user()),
                'can_send' => $project->isOwnedBy($request->user()) && UploadPageService::canUpload($request->user()),
                'created_by_name' => $audit['created_by_name'],
                'created_by_role' => $audit['created_by_role'],
                'created_at' => $audit['created_at'],
                'updated_by_name' => $audit['updated_by_name'],
                'updated_at' => $audit['updated_at'],
                'history' => $audit['history'],
                'backup_at' => $project->isOwnedBy($request->user()) ? $media->backupAt($project) : null,
            ],
        ]);
    }

    /**
     * Revisi proyek terbaru. Bila lebih baru dari milik editor, susunannya ikut dikirim,
     * supaya media dari tautan unggah atau perubahan dari Claude langsung muncul di editor yang terbuka.
     */
    public function version(Request $request, StudioProject $project): JsonResponse
    {
        abort_unless($project->canBeOpenedBy($request->user()), 403);
        $since = (int) $request->validate(['sejak' => ['required', 'integer', 'min:0']])['sejak'];
        $revision = (int) $project->revision;
        if ($revision <= $since) {
            return response()->json(['revision' => $revision]);
        }

        return response()->json([
            'revision' => $revision,
            'title' => $project->title,
            'data' => $project->data,
            'history' => $project->loadMissing('user:id,name,role')->auditSummary()['history'],
        ]);
    }

    public function update(Request $request, StudioProject $project): JsonResponse
    {
        abort_unless($project->isOwnedBy($request->user()), 403);

        $validated = $request->validate([
            'title' => ['sometimes', 'string', 'max:120'],
            'data' => ['sometimes', 'array'],
            'duration' => ['sometimes', 'numeric', 'min:0', 'max:3600'],
            'revision' => ['sometimes', 'integer', 'min:0'],
        ]);

        if (isset($validated['data']) && strlen((string) json_encode($validated['data'])) > 2_000_000) {
            return response()->json(['ok' => false, 'message' => 'Proyek terlalu besar untuk disimpan.'], 422);
        }

        // Simpan hanya bila belum ada yang menyimpan versi lebih baru dari tab atau laptop lain.
        $expected = $validated['revision'] ?? null;
        unset($validated['revision']);

        $titleChanged = isset($validated['title']) && trim((string) $validated['title']) !== trim((string) $project->title);
        $nextRev = (int) $project->revision + 1;
        $auditMeta = $project->buildAuditMetaForEvent(
            $request->user(),
            $titleChanged ? 'judul_diubah' : 'diubah',
            $titleChanged
                ? 'Mengubah judul menjadi "'.trim((string) $validated['title']).'"'
                : 'Menyimpan perubahan timeline',
            $nextRev,
        );

        $updated = StudioProject::query()
            ->whereKey($project->getKey())
            ->when($expected !== null, fn ($q) => $q->where('revision', $expected))
            ->update(array_merge(
                array_map(fn ($v) => is_array($v) ? json_encode($v) : $v, $validated),
                [
                    'meta' => json_encode($auditMeta),
                    'revision' => DB::raw('revision + 1'),
                    'updated_at' => now(),
                ],
            ));

        if ($updated === 0) {
            return response()->json([
                'ok' => false,
                'conflict' => true,
                'message' => 'Proyek ini baru disimpan dari tab atau laptop lain. Muat ulang supaya tidak saling menimpa.',
            ], 409);
        }

        $fresh = $project->fresh()->load('user:id,name,role');
        $audit = $fresh->auditSummary();

        return response()->json([
            'ok' => true,
            'revision' => (int) $fresh->revision,
            'saved_at' => now('Asia/Jakarta')->format('H.i.s'),
            'updated_by_name' => $audit['updated_by_name'],
            'history' => $audit['history'],
        ]);
    }

    public function destroy(Request $request, StudioProject $project, StudioMedia $media): RedirectResponse
    {
        abort_unless($project->isOwnedBy($request->user()), 403);
        $media->purge($project);
        $project->delete();

        return redirect()->route('studio.projects.index');
    }
}
