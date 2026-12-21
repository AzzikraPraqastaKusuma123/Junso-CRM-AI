<?php

namespace App\Http\Controllers;

use App\Models\KnowledgeEntry;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Pusat pengetahuan toko. Isi publik dipakai Chat Website dan bot grup WA,
 * isi internal hanya dipakai AI asisten tim.
 */
class KnowledgeController extends Controller
{
    public function index(): Response
    {
        $entries = KnowledgeEntry::query()
            ->with('editor:id,name')
            ->orderBy('category')
            ->orderBy('title')
            ->get()
            ->map(fn (KnowledgeEntry $e): array => [
                'id' => $e->id,
                'title' => $e->title,
                'content' => $e->content,
                'audience' => $e->audience,
                'category' => $e->category,
                'is_active' => $e->is_active,
                'editor' => $e->editor?->name,
                'updated_at' => $e->updated_at?->toIso8601String(),
            ]);

        return Inertia::render('knowledge/index', [
            'entries' => $entries,
            'categories' => $entries->pluck('category')->filter()->unique()->values(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $entry = KnowledgeEntry::create([...$this->validated($request), 'updated_by' => $request->user()->id]);

        $request->attributes->set('activity_message', 'Menambah pengetahuan toko: '.$entry->title);

        return back()->with('success', 'Pengetahuan tersimpan.');
    }

    public function update(Request $request, KnowledgeEntry $entry): RedirectResponse
    {
        $entry->update([...$this->validated($request), 'updated_by' => $request->user()->id]);

        $request->attributes->set('activity_message', 'Mengubah pengetahuan toko: '.$entry->title);

        return back()->with('success', 'Pengetahuan diperbarui.');
    }

    public function destroy(Request $request, KnowledgeEntry $entry): RedirectResponse
    {
        $title = $entry->title;
        $entry->delete();

        $request->attributes->set('activity_message', 'Menghapus pengetahuan toko: '.$title);

        return back()->with('success', 'Pengetahuan dihapus.');
    }

    /** @return array<string, mixed> */
    private function validated(Request $request): array
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:160'],
            'content' => ['required', 'string', 'max:4000'],
            'audience' => ['required', Rule::in([KnowledgeEntry::AUDIENCE_PUBLIC, KnowledgeEntry::AUDIENCE_INTERNAL])],
            'category' => ['nullable', 'string', 'max:60'],
            'is_active' => ['boolean'],
        ]);

        return [...$data, 'is_active' => (bool) ($data['is_active'] ?? true)];
    }
}
