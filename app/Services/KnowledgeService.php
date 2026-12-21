<?php

namespace App\Services;

use App\Models\KnowledgeEntry;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

/**
 * Pusat pengetahuan toko: tanya jawab, SOP, dan info toko yang ditulis sekali
 * lalu dipakai bersama oleh Chat Website, bot grup WA, dan AI asisten tim.
 */
class KnowledgeService
{
    /** Batas isi yang dikirim ke AI supaya hemat token. */
    private const MAX_ENTRIES = 40;

    private const MAX_CHARS = 600;

    /**
     * Entri publik untuk bot pelanggan.
     *
     * @return list<array{judul: string, isi: string}>
     */
    public function publicForBots(): array
    {
        return $this->entries(publicOnly: true)
            ->map(fn (KnowledgeEntry $e): array => ['judul' => $e->title, 'isi' => Str::limit($e->content, self::MAX_CHARS)])
            ->values()
            ->all();
    }

    /**
     * Cari entri paling cocok dengan pertanyaan. Dipakai saat AI tidak tersedia
     * dan oleh alat cari_pengetahuan di AI asisten.
     *
     * @return list<array{id: int, judul: string, isi: string, untuk: string, skor: int}>
     */
    public function search(string $question, bool $publicOnly, int $limit = 3): array
    {
        $words = $this->words($question);
        if ($words === []) {
            return [];
        }

        return $this->entries($publicOnly)
            ->map(function (KnowledgeEntry $e) use ($words): array {
                $title = ' '.implode(' ', $this->words($e->title)).' ';
                $body = ' '.implode(' ', $this->words($e->content)).' ';
                $score = 0;
                foreach ($words as $w) {
                    if (str_contains($title, " {$w} ")) {
                        $score += 3;
                    } elseif (str_contains($body, " {$w} ")) {
                        $score += 1;
                    }
                }

                return ['id' => $e->id, 'judul' => $e->title, 'isi' => $e->content, 'untuk' => $e->audience, 'skor' => $score];
            })
            ->filter(fn (array $r): bool => $r['skor'] >= 3)
            ->sortByDesc('skor')
            ->take($limit)
            ->values()
            ->all();
    }

    /** Judul semua entri aktif, untuk daftar singkat di instruksi AI asisten. */
    public function titles(): array
    {
        return $this->entries(publicOnly: false)->pluck('title')->values()->all();
    }

    /** @return Collection<int, KnowledgeEntry> */
    private function entries(bool $publicOnly)
    {
        try {
            if (! Schema::hasTable('knowledge_entries')) {
                return collect();
            }

            return KnowledgeEntry::query()
                ->active()
                ->when($publicOnly, fn ($q) => $q->where('audience', KnowledgeEntry::AUDIENCE_PUBLIC))
                ->orderBy('category')
                ->orderBy('title')
                ->limit(self::MAX_ENTRIES)
                ->get();
        } catch (Throwable) {
            return collect();
        }
    }

    /** @return list<string> */
    private function words(string $text): array
    {
        $plain = (string) preg_replace('/[^a-z0-9\s]/', ' ', Str::lower(Str::ascii($text)));
        $stop = ['yang', 'untuk', 'dengan', 'apakah', 'bagaimana', 'gimana', 'berapa', 'kapan', 'dimana', 'bisa', 'tidak', 'kalau', 'kak', 'min', 'admin', 'saya', 'mau', 'tanya', 'ini', 'itu', 'dan', 'atau', 'ada', 'apa', 'nya'];

        return array_values(array_unique(array_filter(
            explode(' ', $plain),
            fn (string $w): bool => mb_strlen($w) >= 3 && ! in_array($w, $stop, true),
        )));
    }
}
