<?php

namespace App\Http\Controllers;

use App\Models\ContentPlannerItem;
use App\Services\AiMarketing\ContentLinkAnalyzer;
use App\Services\ContentPlannerLinkService;
use App\Services\ContentPlannerService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Kelola Jadwal Konten & Content Planner di NOT.
 * Melihat terbuka untuk semua staf NOT; membuat/mengubah/menyetujui/impor hanya Owner atau Karyawan berizin.
 */
class ContentPlannerController extends Controller
{
    public function store(Request $request, ContentPlannerService $planner): RedirectResponse
    {
        $data = $request->validate($this->rules());
        $planner->createItem($data, $request->user());

        return back()->with('success', 'Jadwal konten berhasil ditambahkan.');
    }

    public function update(Request $request, ContentPlannerItem $contentPlannerItem, ContentPlannerService $planner): RedirectResponse
    {
        $data = $request->validate($this->rules());
        $before = $contentPlannerItem->post_link;
        $this->relink($planner->updateItem($contentPlannerItem, $data, $request->user()), $before);

        return back()->with('success', 'Jadwal konten berhasil diperbarui.');
    }

    public function updateStatus(Request $request, ContentPlannerItem $contentPlannerItem, ContentPlannerService $planner): RedirectResponse
    {
        $data = $request->validate([
            'status' => ['nullable', Rule::in(ContentPlannerService::STATUSES)],
            'approval_status' => ['nullable', Rule::in(ContentPlannerService::APPROVAL_STATUSES)],
            'revision_notes' => ['nullable', 'string', 'max:2000'],
            'post_link' => ['nullable', 'string', 'max:1000'],
            'video_link' => ['nullable', 'string', 'max:1000'],
        ]);

        $before = $contentPlannerItem->post_link;
        $this->relink($planner->updateStatus($contentPlannerItem, $data, $request->user()), $before);

        return back()->with('success', 'Status konten diperbarui.');
    }

    public function destroy(Request $request, ContentPlannerItem $contentPlannerItem, ContentPlannerService $planner): RedirectResponse
    {
        $planner->deleteItem($contentPlannerItem, $request->user());

        return back()->with('success', 'Jadwal konten dihapus.');
    }

    public function import(Request $request, ContentPlannerService $planner): RedirectResponse
    {
        $data = $request->validate([
            'file' => ['required', 'file', 'mimes:xlsx,csv,txt', 'max:10240'],
            'replace' => ['nullable', 'boolean'],
        ], [
            'file.required' => 'Pilih file Excel (.xlsx) atau CSV jadwal konten terlebih dahulu.',
            'file.mimes' => 'Format file harus .xlsx atau .csv.',
        ]);

        $result = $planner->importSpreadsheet(
            $request->file('file'),
            $request->user(),
            (bool) ($data['replace'] ?? false)
        );

        if ($result['imported'] === 0 && $result['skipped'] === 0) {
            return back()->with('error', 'Tidak ada baris Kalender Posting atau Content Planner yang terbaca dari file ini.');
        }

        return back()->with(
            'success',
            "Impor selesai: {$result['imported']} jadwal konten ditambahkan ({$result['calendar_count']} Kalender Posting, {$result['planner_count']} Brief Planner), {$result['skipped']} duplikat dilewati."
        );
    }

    public function export(ContentPlannerService $planner): BinaryFileResponse
    {
        return $planner->exportXlsx();
    }

    /** @return array<string, mixed> */
    /** Link postingan yang diganti orang disambungkan ulang ke konten tersinkron supaya angka analisisnya resmi. */
    private function relink(ContentPlannerItem $item, ?string $before): void
    {
        if (! ContentPlannerLinkService::ready() || trim((string) $item->post_link) === trim((string) $before)) {
            return;
        }
        $url = trim((string) $item->post_link);
        $post = $url !== '' ? app(ContentLinkAnalyzer::class)->syncedPostFor($url) : null;
        $item->forceFill(['content_post_id' => $post?->id, 'link_source' => $url !== '' ? 'manual' : null])->saveQuietly();
    }

    private function rules(): array
    {
        return [
            'title' => ['nullable', 'string', 'max:200', 'required_without:hook'],
            'post_date' => ['nullable', 'date_format:Y-m-d'],
            'post_time' => ['nullable', 'date_format:H:i'],
            'work_date' => ['nullable', 'date_format:Y-m-d'],
            'creator_name' => ['nullable', 'string', 'max:80'],
            'products' => ['nullable', 'array', 'max:10'],
            'products.*' => ['string', 'max:40'],
            'platforms' => ['nullable', 'array', 'max:10'],
            'platforms.*' => ['string', 'max:40'],
            'content_pillars' => ['nullable', 'array', 'max:10'],
            'content_pillars.*' => ['string', 'max:40'],
            'content_type' => ['nullable', Rule::in(ContentPlannerService::CONTENT_TYPES)],
            'hook' => ['nullable', 'string', 'max:2000'],
            'key_message' => ['nullable', 'string', 'max:2000'],
            'cta' => ['nullable', 'string', 'max:1000'],
            'script_text' => ['nullable', 'string', 'max:15000'],
            'visual_reference' => ['nullable', 'string', 'max:1000'],
            'voice_over' => ['nullable', 'string', 'max:15000'],
            'asset_needed' => ['nullable', 'string', 'max:1000'],
            'approval_status' => ['nullable', Rule::in(ContentPlannerService::APPROVAL_STATUSES)],
            'revision_notes' => ['nullable', 'string', 'max:2000'],
            'caption' => ['nullable', 'string', 'max:4000'],
            'video_link' => ['nullable', 'string', 'max:1000'],
            'post_link' => ['nullable', 'string', 'max:1000'],
            'status' => ['nullable', Rule::in(ContentPlannerService::STATUSES)],
            'note' => ['nullable', 'string', 'max:2000'],
            'source_sheet' => ['nullable', 'string', 'max:40'],
        ];
    }
}
