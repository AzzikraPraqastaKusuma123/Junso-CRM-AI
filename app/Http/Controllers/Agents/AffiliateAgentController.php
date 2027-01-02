<?php

namespace App\Http\Controllers\Agents;

use App\Http\Controllers\Controller;
use App\Models\AffiliateContact;
use App\Models\AffiliateForm;
use App\Models\AffiliateScreening;
use App\Models\AffiliateSubmission;
use App\Models\User;
use App\Services\AffiliateFormService;
use App\Services\Agents\AffiliateOpsService;
use App\Services\Agents\AffiliateScreeningService;
use App\Support\CsvSafe;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Menu Operasional dan Affiliate untuk Fikri, Elisya, dan Neneng. */
class AffiliateAgentController extends Controller
{
    public function __construct(
        private readonly AffiliateOpsService $service,
        private readonly AffiliateScreeningService $screening,
    ) {}

    public function index(Request $request): Response
    {
        [$from, $to, $pic] = $this->filters($request);
        $this->service->syncForms();

        return Inertia::render('agents/operations', [
            'filters' => ['from' => $from, 'to' => $to, 'pic' => $pic ? (string) $pic : ''],
            'report' => fn () => $this->service->report($from, $to, $pic),
            'outcomes' => AffiliateOpsService::OUTCOMES,
            'canDecide' => $this->screening->canDecide($request->user()),
            'formsMissingCreatorShot' => fn () => AffiliateForm::query()->where('is_active', true)->get(['id', 'fields'])
                ->filter(fn (AffiliateForm $f): bool => ! collect((array) $f->fields)->contains(fn ($q): bool => ($q['key'] ?? '') === 'tiktok_creator_screenshot'))
                ->count(),
            'screenRules' => [
                'weights' => AffiliateScreeningService::WEIGHTS,
                'min_followers' => AffiliateScreeningService::MIN_FOLLOWERS,
                'priority_at' => AffiliateScreeningService::PRIORITY_AT,
                'review_at' => AffiliateScreeningService::REVIEW_AT,
                'min_coverage' => AffiliateScreeningService::MIN_COVERAGE,
            ],
            'screenings' => fn () => AffiliateScreening::query()
                ->with(['submission:id,tiktok_username,reference_code,status,created_at,tiktok_screenshots', 'decider:id,name'])
                ->orderByRaw("CASE verdict WHEN 'prioritas' THEN 0 WHEN 'perlu_dicek' THEN 1 WHEN 'belum_layak' THEN 2 ELSE 3 END")
                ->latest('screened_at')
                ->limit(100)
                ->get()
                ->map(fn (AffiliateScreening $s): array => [
                    'id' => $s->id,
                    'submission_id' => $s->affiliate_submission_id,
                    'handle' => ltrim((string) $s->submission?->tiktok_username, '@'),
                    'reference' => $s->submission?->reference_code,
                    'submission_status' => $s->submission?->status,
                    'submitted_at' => $s->submission?->created_at?->toIso8601String(),
                    'screenshots' => count((array) ($s->submission?->tiktok_screenshots ?? [])),
                    'followers' => $s->followers,
                    'items_sold_30d' => $s->items_sold_30d,
                    'gmv_30d' => $request->user()?->canViewFinancialReports() ? $s->gmv_30d : null,
                    'videos_30d' => $s->videos_30d,
                    'username_read' => $s->username_read,
                    'username_match' => $s->username_match,
                    'scores' => $s->scores ?? [],
                    'total_percent' => $s->total_percent,
                    'coverage_percent' => $s->coverage_percent,
                    'verdict' => $s->verdict,
                    'verdict_label' => AffiliateScreening::VERDICTS[$s->verdict] ?? $s->verdict,
                    'reasons' => $s->reasons ?? [],
                    'ai_summary' => $s->ai_summary,
                    'ai_engine' => $s->ai_engine,
                    'decision' => $s->decision,
                    'decider' => $s->decider?->name,
                    'decided_at' => $s->decided_at?->toIso8601String(),
                    'screened_at' => $s->screened_at?->toIso8601String(),
                    'sales_since' => $this->screening->salesSinceDecision($s),
                ]),
            'unscreened' => fn () => AffiliateSubmission::query()
                ->whereNotIn('id', AffiliateScreening::query()->select('affiliate_submission_id'))
                ->count(),
            'team' => fn () => User::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'contacts' => fn () => AffiliateContact::query()
                ->with('pic:id,name')
                ->withCount('followups')
                ->when($pic, fn ($q) => $q->where('pic_user_id', $pic))
                ->latest('first_contacted_at')
                ->limit(200)
                ->get()
                ->map(fn (AffiliateContact $c): array => [
                    'id' => $c->id,
                    'handle' => $c->handle,
                    'platform' => $c->platform,
                    'contact_channel' => $c->contact_channel,
                    'pic' => $c->pic?->name,
                    'first_contacted_at' => $c->first_contacted_at?->toIso8601String(),
                    'responded_at' => $c->responded_at?->toIso8601String(),
                    'form_submitted_at' => $c->form_submitted_at?->toIso8601String(),
                    'followups' => $c->followups_count,
                    'next_follow_up_on' => $c->next_follow_up_on?->toDateString(),
                    'outcome' => $c->outcome,
                    'notes' => $c->notes,
                ]),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'handle' => ['required', 'string', 'max:100'],
            'platform' => ['required', Rule::in(['tiktok', 'instagram', 'shopee', 'youtube'])],
            'contact_channel' => ['required', Rule::in(['dm', 'whatsapp', 'email', 'komentar', 'lainnya'])],
            'whatsapp' => ['nullable', 'string', 'max:40'],
            'pic_user_id' => ['nullable', 'integer', 'exists:users,id'],
            'first_contacted_at' => ['nullable', 'date'],
            'next_follow_up_on' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $contact = $this->service->addContact($data, $request->user());
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', '@'.$contact->handle.' tercatat sebagai kontak pertama.');
    }

    public function responded(AffiliateContact $contact): RedirectResponse
    {
        $this->service->markResponded($contact);

        return back()->with('success', 'Respons @'.$contact->handle.' tercatat.');
    }

    public function followUp(Request $request, AffiliateContact $contact): RedirectResponse
    {
        $data = $request->validate([
            'note' => ['nullable', 'string', 'max:300'],
            'next_follow_up_on' => ['nullable', 'date'],
        ]);
        $this->service->logFollowUp($contact, $request->user(), $data['note'] ?? null, $data['next_follow_up_on'] ?? null);

        return back()->with('success', 'Follow-up @'.$contact->handle.' tercatat.');
    }

    public function update(Request $request, AffiliateContact $contact): RedirectResponse
    {
        $data = $request->validate([
            'outcome' => ['required', Rule::in(array_keys(AffiliateOpsService::OUTCOMES))],
            'notes' => ['nullable', 'string', 'max:1000'],
            'pic_user_id' => ['nullable', 'integer', 'exists:users,id'],
        ]);
        $contact->update($data);

        return back()->with('success', 'Kontak diperbarui.');
    }

    public function destroy(Request $request, AffiliateContact $contact): RedirectResponse
    {
        $user = $request->user();
        $canDelete = $user !== null && (
            $user->isOwner()
            || $contact->created_by === null
            || (int) $contact->created_by === (int) $user->id
            || (int) $contact->pic_user_id === (int) $user->id
        );
        abort_unless($canDelete, 403, 'Hanya Owner atau pembuat/PIC kontak ini yang bisa menghapus.');

        $contact->delete();

        return back()->with('success', 'Kontak dihapus.');
    }

    /** Nilai ulang satu pendaftar, atau nilai pendaftar yang belum dinilai. */
    public function screen(Request $request): RedirectResponse
    {
        $data = $request->validate(['submission_id' => ['nullable', 'integer', 'exists:affiliate_submissions,id']]);
        if (isset($data['submission_id'])) {
            $s = $this->screening->screen(AffiliateSubmission::query()->findOrFail($data['submission_id']));

            return back()->with('success', 'Penilaian @'.ltrim((string) $s->submission?->tiktok_username, '@').': '.(AffiliateScreening::VERDICTS[$s->verdict] ?? $s->verdict).'.');
        }

        $done = $this->screening->screenPending(20);

        return back()->with('success', $done > 0 ? "{$done} pendaftar dinilai." : 'Tidak ada pendaftar baru yang perlu dinilai.');
    }

    /** Tambahkan pertanyaan wajib SS Pusat Kreator ke formulir pendaftaran yang aktif. Ditekan tim, tidak otomatis. */
    public function addCreatorShot(Request $request, AffiliateFormService $forms): RedirectResponse
    {
        abort_unless($this->screening->canDecide($request->user()), 403, 'Mengubah formulir affiliate untuk Owner, Administrator, Fikri, Elisya, dan Neneng.');
        $count = $forms->addCreatorScreenshotToActiveForms();

        return back()->with('success', $count > 0
            ? "Pertanyaan wajib SS Pusat Kreator ditambahkan ke {$count} formulir aktif. Pendaftar berikutnya wajib mengunggahnya."
            : 'Semua formulir aktif sudah punya pertanyaan SS Pusat Kreator.');
    }

    public function decide(Request $request, AffiliateScreening $screening): RedirectResponse
    {
        abort_unless($this->screening->canDecide($request->user()), 403, 'Keputusan affiliate untuk Owner, Administrator, Fikri, Elisya, dan Neneng.');
        $data = $request->validate(['decision' => ['required', Rule::in(['diterima', 'ditolak'])]]);

        try {
            $this->screening->decide($screening, $data['decision'], $request->user());
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Pendaftar ditandai '.$data['decision'].'. Pesan WhatsApp tidak dikirim otomatis.');
    }

    public function screeningMessage(AffiliateScreening $screening): JsonResponse
    {
        return response()->json($this->screening->draftMessage($screening->load('submission')));
    }

    public function draft(AffiliateContact $contact): JsonResponse
    {
        return response()->json($this->service->draftFollowUp($contact));
    }

    public function report(Request $request): StreamedResponse
    {
        [$from, $to, $pic] = $this->filters($request);
        $r = $this->service->report($from, $to, $pic);

        return response()->streamDownload(function () use ($r, $from, $to): void {
            $out = fopen('php://output', 'w');
            fputcsv($out, ["Laporan Operasional dan Affiliate {$from} sampai {$to}"]);
            fputcsv($out, ['Ukuran', 'Jumlah']);
            foreach ([
                'Kontak pertama unik' => $r['first_contacts'],
                'Respons' => $r['responses'],
                'Form masuk dari kontak' => $r['forms'],
                'Follow-up dilakukan' => $r['followups'],
                'Kontak yang di-follow-up' => $r['followup_contacts'],
                'Persen respons dari kontak baru' => $r['response_rate'] ?? 'belum tersedia',
                'Persen isi form dari kontak baru' => $r['form_rate'] ?? 'belum tersedia',
                'Form tanpa kontak tercatat' => $r['forms_without_contact'],
                'Follow-up jatuh tempo' => $r['due_followups'],
            ] as $label => $value) {
                fputcsv($out, [$label, $value]);
            }
            fputcsv($out, []);
            fputcsv($out, ['PIC', 'Kontak', 'Respons', 'Form']);
            foreach ($r['per_pic'] as $row) {
                fputcsv($out, CsvSafe::row([$row['pic'], $row['kontak'], $row['respons'], $row['form']]));
            }
            fclose($out);
        }, "operasional-affiliate-{$from}-{$to}.csv", ['Content-Type' => 'text/csv']);
    }

    /** @return array{0: string, 1: string, 2: ?int} */
    private function filters(Request $request): array
    {
        $today = CarbonImmutable::now('Asia/Jakarta');
        $valid = fn ($v): ?string => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) === 1 ? $v : null;
        $from = $valid($request->input('from')) ?? $today->startOfMonth()->toDateString();
        $to = $valid($request->input('to')) ?? $today->toDateString();
        if ($to < $from) {
            [$from, $to] = [$to, $from];
        }
        $pic = (int) $request->input('pic');

        return [$from, $to, $pic > 0 ? $pic : null];
    }
}
