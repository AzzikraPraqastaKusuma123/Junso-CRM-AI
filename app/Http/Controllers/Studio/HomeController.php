<?php

namespace App\Http\Controllers\Studio;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\StudioClaudeKey;
use App\Models\StudioProject;
use App\Services\Studio\StudioCrm;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

/** Beranda Studio Editor AI: mulai proyek baru, lanjutkan edit, dan skrip yang siap dibuat. */
class HomeController extends Controller
{
    public function __invoke(Request $request, StudioCrm $crm): Response
    {
        $user = $request->user();
        $canSeeAll = in_array($user->userRole(), [UserRole::Owner, UserRole::Administrator], true);

        $recent = StudioProject::query()
            ->with('user:id,name,role')
            ->when(! $canSeeAll, fn ($q) => $q->where('user_id', $user->id))
            ->latest('updated_at')
            ->limit(8)
            ->get(['id', 'user_id', 'title', 'aspect', 'duration', 'revision', 'meta', 'created_at', 'updated_at']);

        // Skrip Tim AI yang belum dijadikan video oleh akun ini. Bila CRM sedang bermasalah, beranda tetap tampil.
        $made = StudioProject::query()->where('user_id', $user->id)->whereNotNull('crm_job_id')
            ->get(['crm_job_id', 'crm_konten'])->map(fn (StudioProject $p): string => $p->crm_job_id.'-'.$p->crm_konten)->all();
        $ready = [];
        $sent = 0;
        try {
            foreach ($crm->jobs($user) as $job) {
                foreach ($job['konten'] as $k) {
                    $status = ((array) $job['produksi'])[(string) $k['index']]['status'] ?? null;
                    $sent += $status === 'dikirim' ? 1 : 0;
                    if ($status === null && ! in_array($job['id'].'-'.$k['index'], $made, true)) {
                        $ready[] = ['job' => $job['id'], 'index' => $k['index'], 'judul' => $k['judul'], 'platform' => $k['platform'], 'durasi' => $k['durasi_detik'], 'product' => $job['product']];
                    }
                }
            }
        } catch (Throwable $e) {
            report($e);
        }

        return Inertia::render('beranda', [
            'recent' => $recent->map(function (StudioProject $p) use ($user): array {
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
                    'mine' => $p->isOwnedBy($user),
                    'updated_at' => $p->updated_at?->timezone('Asia/Jakarta')->format('d M Y H.i'),
                    'history' => $audit['history'],
                ];
            }),
            'ready' => array_slice($ready, 0, 6),
            'stats' => [
                'projects' => StudioProject::query()->when(! $canSeeAll, fn ($q) => $q->where('user_id', $user->id))->count(),
                'ready' => count($ready),
                'sent' => $sent,
                'claude' => StudioClaudeKey::status($user) === 'tersambung',
            ],
        ]);
    }
}
