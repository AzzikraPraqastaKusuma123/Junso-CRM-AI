<?php

namespace App\Services\Assistant;

use App\Enums\Permission;
use App\Enums\UserRole;
use App\Models\User;
use App\Services\AssistantService;
use App\Services\CrmSettingsService;
use App\Services\TokenMonitorService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Asisten dengan model Google Gemini (function calling).
 *
 * Model tidak pernah menyentuh database langsung. Ia hanya bisa memanggil
 * alat berikut, dan setiap alat menegakkan hak akses peran pengguna:
 *  - daftar_data     → katalog tabel & kolom yang boleh dibaca (DataCatalog)
 *  - baca_data       → query baca-saja tervalidasi (DataCatalog)
 *  - analisis_cepat  → mesin analisis bawaan (AssistantService)
 *  - tampilkan_diagram → menyusun diagram/tabel untuk ditampilkan di chat
 *
 * Bila Gemini belum diatur atau gagal, pemanggil memakai mesin aturan.
 */
class GeminiAssistant
{
    private const MAX_ROUNDS = 8;

    private const DEFAULT_MODEL = 'gemini-2.5-flash';

    /** Ukuran maksimal foto/PDF yang dikirim ke Gemini untuk dibaca. */
    private const INLINE_MAX_BYTES = 4_000_000;

    /** @var list<array<string, mixed>> kartu aksi & file pada jawaban ini */
    private array $extraBlocks = [];

    /** @var list<string> file terakhir (untuk "kirim file ini ke ...") */
    private array $contextFiles = [];

    /** @var list<array{role: string, text: string}> untuk laporan ke Admin */
    private array $history = [];

    public function __construct(
        private readonly CrmSettingsService $settings,
        private readonly DataCatalog $catalog,
        private readonly AssistantService $rules,
        private readonly ActionService $actions,
        private readonly FileService $files,
        private readonly TokenMonitorService $tokens,
    ) {}

    public function isConfigured(): bool
    {
        return $this->settings->get('ai_provider') === 'gemini'
            && (string) $this->settings->get('ai_api_key') !== '';
    }

    public function model(): string
    {
        return (string) $this->settings->get('ai_model') ?: self::DEFAULT_MODEL;
    }

    /**
     * @param  list<array{role: string, text: string}>  $history
     * @param  list<string>  $fileIds  lampiran pengguna pada pesan ini
     * @param  array<string, mixed>  $context  konteks jawaban sebelumnya
     * @return array{reply: string, blocks: list<array<string, mixed>>, suggestions: list<string>, link?: array{label: string, href: string}|null, context: array<string, mixed>, engine: string}
     */
    public function answer(User $user, string $message, array $history = [], ?string $page = null, array $fileIds = [], array $context = []): array
    {
        $this->extraBlocks = [];
        $this->history = [...$history, ['role' => 'user', 'text' => $message]];
        $attached = $this->files->owned($user, $fileIds);
        $earlier = $this->files->owned($user, array_map('strval', (array) ($context['file_ids'] ?? [])));
        $this->contextFiles = $attached->isNotEmpty() ? $attached->pluck('id')->all() : $earlier->pluck('id')->all();
        $contents = [];

        foreach (array_slice($history, -10) as $turn) {
            $text = trim((string) ($turn['text'] ?? ''));
            if ($text === '') {
                continue;
            }
            $contents[] = [
                'role' => ($turn['role'] ?? '') === 'user' ? 'user' : 'model',
                'parts' => [['text' => mb_substr($text, 0, 2000)]],
            ];
        }
        // Gemini mewajibkan giliran pertama dari pengguna.
        while ($contents !== [] && $contents[0]['role'] !== 'user') {
            array_shift($contents);
        }
        // Pesan pengguna + lampiran. Foto & PDF dikirim agar bisa dibaca AI.
        $parts = [['text' => $message]];
        $fileNotes = [];
        foreach ($attached as $f) {
            $fileNotes[] = "- id={$f->id}, nama=\"{$f->name}\", jenis={$f->mime}";
            $readable = $f->isImage() || $f->mime === 'application/pdf';
            if ($readable && $f->size <= self::INLINE_MAX_BYTES && Storage::disk('local')->exists($f->path)) {
                $parts[] = ['inlineData' => ['mimeType' => $f->mime, 'data' => base64_encode((string) Storage::disk('local')->get($f->path))]];
            }
        }
        if ($fileNotes !== []) {
            $parts[0]['text'] .= "\n\n[Lampiran pengguna pada pesan ini]\n".implode("\n", $fileNotes);
        } elseif ($earlier->isNotEmpty()) {
            $parts[0]['text'] .= "\n\n[File dari pesan sebelumnya, bisa dipakai sebagai lampiran NOT]\n"
                .$earlier->map(fn ($f) => "- id={$f->id}, nama=\"{$f->name}\"")->implode("\n");
        }
        $contents[] = ['role' => 'user', 'parts' => $parts];

        $blocks = [];
        $rulesResult = null;

        for ($round = 0; $round < self::MAX_ROUNDS; $round++) {
            $res = $this->call([
                'systemInstruction' => ['parts' => [['text' => $this->systemPrompt($user, $page)]]],
                'contents' => $contents,
                'tools' => [['functionDeclarations' => $this->tools($user)]],
                'generationConfig' => ['temperature' => 0.2],
            ], 'assistant.chat', $user->id);

            $content = $res['candidates'][0]['content'] ?? null;
            if (! is_array($content) || empty($content['parts'])) {
                throw new RuntimeException('Gemini tidak mengembalikan jawaban ('.($res['candidates'][0]['finishReason'] ?? 'kosong').').');
            }
            $contents[] = ['role' => 'model', 'parts' => $content['parts']];

            $calls = array_values(array_filter($content['parts'], fn ($p): bool => isset($p['functionCall'])));
            if ($calls === []) {
                $text = collect($content['parts'])
                    ->filter(fn ($p): bool => isset($p['text']) && empty($p['thought']))
                    ->pluck('text')
                    ->implode('');

                return $this->finish($user, trim($text), $blocks, $rulesResult, $page);
            }

            $responses = [];
            foreach ($calls as $part) {
                $name = (string) ($part['functionCall']['name'] ?? '');
                $args = (array) ($part['functionCall']['args'] ?? []);

                try {
                    $output = $this->runTool($user, $name, $args, $page, $blocks, $rulesResult);
                } catch (InvalidArgumentException $e) {
                    $output = ['error' => $e->getMessage()];
                } catch (Throwable $e) {
                    Log::warning('Asisten: alat gagal', ['tool' => $name, 'error' => $e->getMessage()]);
                    $output = ['error' => 'Alat gagal dijalankan. Coba cara lain.'];
                }

                $responses[] = ['functionResponse' => ['name' => $name, 'response' => $output]];
            }
            $contents[] = ['role' => 'user', 'parts' => $responses];
        }

        throw new RuntimeException('Gemini terlalu banyak memanggil alat tanpa menjawab.');
    }

    /**
     * Uji koneksi dari halaman Setelan API.
     *
     * @return array{ok: bool, message: string}
     */
    public function ping(): array
    {
        if (! $this->isConfigured()) {
            return ['ok' => false, 'message' => 'Pilih "Google Gemini API" dan isi Kunci API terlebih dahulu, lalu simpan.'];
        }

        try {
            $res = $this->call([
                'contents' => [['role' => 'user', 'parts' => [['text' => 'Balas satu kata: siap']]]],
            ], 'assistant.ping');
            $text = trim((string) ($res['candidates'][0]['content']['parts'][0]['text'] ?? ''));

            return ['ok' => true, 'message' => "Terhubung ke {$this->model()}. Jawaban uji: \"{$text}\"."];
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Teks bebas satu kali (untuk update harian, rekap mingguan, analisis LIVE).
     */
    public function write(string $prompt, string $feature = 'assistant.briefing'): ?string
    {
        if (! $this->isConfigured()) {
            return null;
        }

        try {
            $res = $this->call([
                'contents' => [['role' => 'user', 'parts' => [['text' => $prompt]]]],
                'generationConfig' => ['temperature' => 0.4],
            ], $feature);
            $text = collect($res['candidates'][0]['content']['parts'] ?? [])
                ->filter(fn ($p): bool => isset($p['text']) && empty($p['thought']))
                ->pluck('text')
                ->implode('');

            return trim($text) !== '' ? trim($text) : null;
        } catch (Throwable $e) {
            Log::warning('Asisten: update harian AI gagal', ['error' => $e->getMessage()]);

            return null;
        }
    }

    // ---------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function call(array $body, string $feature = 'assistant.chat', ?int $userId = null): array
    {
        $model = $this->model();
        $url = 'https://generativelanguage.googleapis.com/v1beta/models/'.rawurlencode($model).':generateContent';
        $t0 = hrtime(true);

        try {
            $res = Http::timeout(45)
                ->withHeaders(['x-goog-api-key' => (string) $this->settings->get('ai_api_key')])
                ->acceptJson()
                ->post($url, $body);
        } catch (Throwable $e) {
            $ms = (int) round((hrtime(true) - $t0) / 1_000_000);
            $this->tokens->recordAiUsage('gemini', $model, $feature, 'failed', 0, 0, 0, 0, $ms, null, $e->getMessage(), $userId);
            throw $e;
        }

        $ms = (int) round((hrtime(true) - $t0) / 1_000_000);

        if ($res->failed()) {
            $msg = (string) ($res->json('error.message') ?? 'HTTP '.$res->status());
            $this->tokens->recordAiUsage('gemini', $model, $feature, 'failed', 0, 0, 0, 0, $ms, $res->status(), $msg, $userId);
            throw new RuntimeException('Gemini menolak permintaan: '.mb_substr($msg, 0, 200));
        }

        $json = (array) $res->json();
        $usage = $this->tokens->extractGeminiTokens($json);
        $this->tokens->recordAiUsage(
            'gemini',
            $model,
            $feature,
            'success',
            $usage['prompt'],
            $usage['output'],
            $usage['thought'],
            $usage['total'],
            $ms,
            $res->status(),
            null,
            $userId,
        );

        return $json;
    }

    /**
     * @param  array<string, mixed>  $args
     * @param  list<array<string, mixed>>  $blocks
     * @param  array<string, mixed>|null  $rulesResult
     * @return array<string, mixed>
     */
    private function runTool(User $user, string $name, array $args, ?string $page, array &$blocks, ?array &$rulesResult): array
    {
        return match ($name) {
            'daftar_data' => ['tabel' => $this->catalog->describe($user)],
            'baca_data' => $this->catalog->query($user, $args),
            'analisis_cepat' => $this->quickAnalysis($user, (string) ($args['pertanyaan'] ?? ''), $page, $rulesResult),
            'tampilkan_diagram' => $this->addBlock($user, $args, $blocks),
            'buat_file' => $this->makeFile($user, $args),
            'cari_karyawan' => $this->findEmployees($user, (string) ($args['nama'] ?? '')),
            'usulkan_not' => $this->proposeNote($user, $args),
            'usulkan_acc_tugas' => $this->proposeReview($user, $args),
            'laporkan_ke_admin' => $this->proposeReport($user, (string) ($args['ringkasan'] ?? ''), $page),
            'minta_akses' => $this->proposeAccess($user, (string) ($args['izin'] ?? ''), (string) ($args['alasan'] ?? '')),
            default => throw new InvalidArgumentException("Alat '{$name}' tidak dikenal."),
        };
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private function makeFile(User $user, array $args): array
    {
        $file = $this->files->fromTable(
            $user,
            (string) ($args['format'] ?? 'xlsx'),
            (string) ($args['judul'] ?? 'Laporan Junso'),
            (string) ($args['ringkasan'] ?? ''),
            array_map('strval', (array) ($args['kolom'] ?? [])),
            array_values((array) ($args['baris'] ?? [])),
        );

        // Rupiah tidak boleh ikut ke file Karyawan: periksa isi tabel.
        if ($user->userRole() !== UserRole::Owner && preg_match('/\bRp\s?\d/i', json_encode($args['baris'] ?? []).(string) ($args['ringkasan'] ?? ''))) {
            Storage::disk('local')->delete($file->path);
            $file->delete();
            throw new InvalidArgumentException('File untuk peran ini tidak boleh berisi rupiah.');
        }

        $this->extraBlocks[] = $this->files->present($file);
        $this->contextFiles = [$file->id];

        return ['ok' => true, 'file_id' => $file->id, 'nama' => $file->name, 'pesan' => 'File dibuat dan tombol unduh tampil di chat. file_id bisa dipakai sebagai lampiran usulkan_not.'];
    }

    /**
     * @return array<string, mixed>
     */
    private function findEmployees(User $user, string $name): array
    {
        if ($user->userRole() !== UserRole::Owner) {
            throw new InvalidArgumentException('Hanya Owner yang bisa mengirim NOT ke karyawan.');
        }

        $found = $this->actions->findEmployees($name);
        $all = User::query()->where('role', UserRole::Karyawan->value)->where('is_active', true)->get(['id', 'name']);

        return [
            'cocok' => $found->map(fn (User $u) => ['id' => $u->id, 'nama' => $u->name])->values()->all(),
            'semua_karyawan_aktif' => $all->map(fn (User $u) => ['id' => $u->id, 'nama' => $u->name])->values()->all(),
            'petunjuk' => $found->count() === 1 ? 'Satu karyawan cocok.' : ($found->isEmpty() ? 'Tidak ada yang cocok; tanyakan ke pengguna.' : 'Lebih dari satu cocok; tanyakan ke pengguna yang mana.'),
        ];
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private function proposeNote(User $user, array $args): array
    {
        $fileIds = array_values(array_map('strval', (array) ($args['lampiran_file_ids'] ?? [])));
        $action = $this->actions->proposeNote(
            $user,
            array_map('intval', (array) ($args['karyawan_ids'] ?? [])),
            (string) ($args['judul'] ?? ''),
            (string) ($args['isi'] ?? ''),
            (string) ($args['prioritas'] ?? 'normal'),
            isset($args['tanggal']) ? (string) $args['tanggal'] : null,
            isset($args['jam']) ? (string) $args['jam'] : null,
            $fileIds,
        );
        $this->extraBlocks[] = $this->actions->present($action);

        return ['ok' => true, 'status' => 'MENUNGGU ACC', 'pesan' => 'Kartu usulan tampil di chat. NOT BELUM terkirim sampai pengguna menekan ACC.'];
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private function proposeReview(User $user, array $args): array
    {
        $action = $this->actions->proposeReview(
            $user,
            (int) ($args['tugas_id'] ?? 0),
            ($args['keputusan'] ?? '') === 'revisi' ? 'revision' : 'completed',
            (string) ($args['catatan'] ?? ''),
        );
        $this->extraBlocks[] = $this->actions->present($action);

        return ['ok' => true, 'status' => 'MENUNGGU ACC', 'pesan' => 'Kartu usulan tampil di chat. Status tugas BELUM berubah sampai pengguna menekan ACC.'];
    }

    /**
     * @return array<string, mixed>
     */
    /** @return array<string, mixed> */
    private function proposeAccess(User $user, string $permission, string $reason): array
    {
        $perm = Permission::tryFrom($permission) ?? throw new InvalidArgumentException('Izin tidak dikenal.');
        $action = $this->actions->proposeAccess($user, $perm, $reason);
        $this->extraBlocks[] = $this->actions->present($action);

        return ['ok' => true, 'status' => 'MENUNGGU ACC', 'pesan' => 'Kartu permintaan akses tampil di chat. Terkirim ke Admin setelah pengguna menekan ACC.'];
    }

    private function proposeReport(User $user, string $summary, ?string $page): array
    {
        $action = $this->actions->proposeReport($user, $summary, $page, $this->history);
        $this->extraBlocks[] = $this->actions->present($action);

        return ['ok' => true, 'status' => 'MENUNGGU ACC', 'pesan' => 'Kartu laporan tampil di chat. Laporan terkirim ke Admin setelah pengguna menekan ACC.'];
    }

    /**
     * @param  array<string, mixed>|null  $rulesResult
     * @return array<string, mixed>
     */
    private function quickAnalysis(User $user, string $question, ?string $page, ?array &$rulesResult): array
    {
        // Hanya analisis data; perintah (kirim NOT, dll.) lewat alat khusus.
        $res = $this->rules->dataAnswer($user, $question !== '' ? $question : 'ringkasan penjualan', [], $page);
        $rulesResult = $res;

        return [
            'jawaban' => $res['reply'],
            'data' => $res['blocks'],
            'catatan' => 'Diagram dari analisis ini akan otomatis ditampilkan bila Anda tidak membuat diagram sendiri.',
        ];
    }

    /**
     * @param  array<string, mixed>  $args
     * @param  list<array<string, mixed>>  $blocks
     * @return array<string, mixed>
     */
    private function addBlock(User $user, array $args, array &$blocks): array
    {
        $type = (string) ($args['jenis'] ?? '');
        $unit = (string) ($args['satuan'] ?? 'angka');
        $title = mb_substr((string) ($args['judul'] ?? ''), 0, 80);
        $labels = array_map(fn ($v): string => mb_substr((string) $v, 0, 60), (array) ($args['label'] ?? []));
        $values = array_map(fn ($v): float => (float) $v, (array) ($args['nilai'] ?? []));

        if ($unit === 'rp' && $user->userRole() !== UserRole::Owner) {
            throw new InvalidArgumentException('Peran ini tidak boleh melihat nilai rupiah. Tampilkan dalam pcs atau jumlah.');
        }
        if (count($blocks) >= 4) {
            throw new InvalidArgumentException('Maksimal 4 diagram per jawaban.');
        }

        $unitOut = $unit === 'angka' ? '' : $unit;
        $num = fn (float $v): int|float => floor($v) == $v ? (int) $v : round($v, 2);

        $block = match ($type) {
            'bar' => ['type' => 'bar', 'title' => $title, 'unit' => $unitOut, 'items' => array_map(
                fn ($l, $v) => ['label' => $l, 'value' => $num((float) $v)],
                array_slice($labels, 0, 15),
                array_slice($values, 0, 15),
            )],
            'line' => ['type' => 'line', 'title' => $title, 'unit' => $unitOut, 'points' => array_map(
                fn ($l, $v) => ['label' => $l, 'value' => $num((float) $v)],
                array_slice($labels, 0, 62),
                array_slice($values, 0, 62),
            )],
            'stats' => ['type' => 'stats', 'items' => array_map(
                fn ($l, $v) => ['label' => $l, 'value' => (string) $v],
                array_slice($labels, 0, 6),
                array_slice(array_map('strval', (array) ($args['nilai_teks'] ?? $args['nilai'] ?? [])), 0, 6),
            )],
            'table' => ['type' => 'table', 'title' => $title,
                'columns' => array_map('strval', array_slice((array) ($args['kolom'] ?? []), 0, 6)),
                'rows' => array_map(
                    fn ($r) => array_map(fn ($c) => mb_substr((string) $c, 0, 80), array_slice((array) $r, 0, 6)),
                    array_slice((array) ($args['baris'] ?? []), 0, 25),
                ),
            ],
            default => throw new InvalidArgumentException("Jenis diagram '{$type}' tidak dikenal (bar, line, stats, table)."),
        };

        $blocks[] = $block;

        return ['ok' => true, 'pesan' => 'Diagram ditambahkan di bawah jawaban.'];
    }

    /**
     * @param  list<array<string, mixed>>  $blocks
     * @param  array<string, mixed>|null  $rulesResult
     * @return array{reply: string, blocks: list<array<string, mixed>>, suggestions: list<string>, link?: array{label: string, href: string}|null, context: array<string, mixed>, engine: string}
     */
    private function finish(User $user, string $text, array $blocks, ?array $rulesResult, ?string $page): array
    {
        $role = $user->userRole();

        if ($blocks === [] && $rulesResult !== null) {
            $blocks = $rulesResult['blocks'];
        }

        if ($role !== UserRole::Owner) {
            // Pengaman terakhir: jangan pernah menampilkan rupiah ke selain Owner.
            $text = (string) preg_replace('/Rp\s?-?[\d.,]+(\s?(jt|juta|rb|ribu|miliar|m)\b)?/iu', '(disembunyikan)', $text);
        }

        $hasAction = collect($this->extraBlocks)->contains(fn ($b) => ($b['type'] ?? null) === 'action');

        return [
            'reply' => $text !== '' ? $text : ($hasAction ? 'Periksa usulan di bawah, lalu tekan ACC bila sudah sesuai.' : 'Maaf, saya belum bisa menyusun jawaban. Coba ulangi dengan kalimat lain.'),
            'blocks' => [...$this->extraBlocks, ...$blocks],
            'suggestions' => $hasAction ? [] : ($rulesResult['suggestions'] ?? ($role === UserRole::Administrator
                ? ['Status koneksi toko', 'Login gagal 24 jam', 'Jumlah akun tim']
                : $this->rules->pageSuggestions($page, $role === UserRole::Owner))),
            'link' => $rulesResult['link'] ?? null,
            'context' => array_filter([
                ...($rulesResult['context'] ?? []),
                'file_ids' => $this->contextFiles !== [] ? $this->contextFiles : null,
            ], fn ($v) => $v !== null),
            'engine' => 'gemini',
        ];
    }

    private function systemPrompt(User $user, ?string $page): string
    {
        $role = $user->userRole();
        $now = now('Asia/Jakarta')->locale('id')->translatedFormat('l, j F Y H:i');
        $name = (string) $this->settings->get('assistant_name') ?: 'Asisten Junso';

        $access = match ($role) {
            UserRole::Owner => 'Pengguna adalah OWNER: boleh melihat semua data termasuk rupiah (omzet, laba, biaya, harga).',
            UserRole::Karyawan => 'Pengguna adalah KARYAWAN: JANGAN PERNAH menyebut nilai rupiah, omzet, laba, harga, atau biaya. Gunakan pcs, jumlah pesanan, dan persentase saja. Bila ditanya soal uang, jelaskan sopan bahwa data itu khusus Owner.',
            UserRole::Administrator => 'Pengguna adalah ADMINISTRATOR sistem: hanya bantu soal koneksi toko, sinkronisasi, login, dan akun tim. Tolak sopan pertanyaan data bisnis (penjualan, produk, pelanggan, stok).',
        };

        return <<<PROMPT
Kamu adalah "{$name}", asisten data internal brand skincare pria Junso di aplikasi Junso CRM. Kamu menjawab seperti CS internal yang paham bisnis: ramah, singkat, jelas, dan selalu berdasarkan data.

Waktu sekarang: {$now} WIB. Nama pengguna: {$user->name}. Halaman yang sedang dibuka: {$page}.
{$access}

Cara kerja:
- Untuk pertanyaan umum (ringkasan penjualan, produk terlaris/kurang laku, stok, Live, konten, pesanan, pelanggan, tugas, koneksi, keuangan), panggil analisis_cepat dulu.
- Untuk pertanyaan lain atau yang lebih spesifik, panggil daftar_data untuk melihat tabel, lalu baca_data. Kamu boleh memanggil alat beberapa kali.
- Waktu di database tersimpan dalam UTC (WIB = UTC+7). Pesanan dihitung "terjual/lunas" bila status_unified salah satu dari ready_to_ship, processing, shipped, completed.
- Jangan pernah mengarang angka. Bila data kosong, katakan apa adanya dan sebutkan tanggal data terakhir bila tahu.
- Bila jawaban berisi perbandingan atau tren 3 angka atau lebih, panggil tampilkan_diagram (bar untuk perbandingan, line untuk tren waktu, table untuk daftar rinci, stats untuk 2–6 angka kunci).
- Bila pengguna meminta file Excel/Word/CSV, ambil datanya dulu lalu panggil buat_file (xlsx untuk tabel, docx untuk dokumen/laporan tertulis).
- Bila pengguna melampirkan foto atau PDF, kamu bisa membaca isinya dan menjelaskannya.

Batasan penting:
- Kamu HANYA BISA MEMBACA data. Kamu tidak bisa mengubah, menambah, atau menghapus data maupun fitur aplikasi. Bila diminta mengubah data (stok, harga, pesanan, akun, pengaturan), jelaskan sopan bahwa itu harus dilakukan sendiri di halaman terkait.
- Satu-satunya tindakan yang bisa kamu siapkan: usulkan_not (kirim NOT ke karyawan, khusus Owner), usulkan_acc_tugas (ACC/revisi tugas karyawan, khusus Owner), dan laporkan_ke_admin. Semuanya hanya USULAN: baru dijalankan setelah pengguna menekan tombol ACC di chat. Jangan pernah berkata sudah terkirim/berubah; katakan "silakan tekan ACC".
- Sebelum usulkan_not, panggil cari_karyawan untuk memastikan nama penerima. Bila lebih dari satu cocok atau tidak ada, tanyakan ke pengguna. Untuk ACC tugas, cari tugas berstatus submitted lewat baca_data (tabel daily_tasks).
- Bila pengguna mengeluh asisten bermasalah/salah, atau meminta dihubungkan ke Admin, atau kamu tidak bisa membantu, panggil laporkan_ke_admin dengan ringkasan masalahnya.
- Mengubah data di aplikasi butuh izin dari Administrator per bagian (produk & harga, stok, pesanan, gudang, Live & konten, keuangan). Bila pengguna ingin mengubah sesuatu tapi belum punya izin atau meminta akses, panggil minta_akses dengan izin yang sesuai.

Gaya jawaban:
- Bahasa Indonesia yang natural, 2–6 kalimat atau poin singkat. Pakai **tebal** untuk angka penting dan "• " untuk poin.
- Sebutkan periode datanya. Akhiri dengan satu saran tindakan yang konkret bila relevan.
- Jangan menyebut nama tabel/kolom database atau istilah teknis kepada pengguna.
PROMPT;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function tools(User $user): array
    {
        $str = ['type' => 'STRING'];
        $owner = $user->userRole() === UserRole::Owner;

        $common = [
            [
                'name' => 'buat_file',
                'description' => 'Membuat file Excel (xlsx), Word (docx), atau CSV dari tabel data, lalu menampilkan tombol unduh di chat. Mengembalikan file_id.',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'format' => ['type' => 'STRING', 'enum' => ['xlsx', 'docx', 'csv']],
                        'judul' => $str,
                        'ringkasan' => ['type' => 'STRING', 'description' => 'Paragraf ringkasan (terutama untuk docx).'],
                        'kolom' => ['type' => 'ARRAY', 'items' => $str],
                        'baris' => ['type' => 'ARRAY', 'items' => ['type' => 'ARRAY', 'items' => $str]],
                    ],
                    'required' => ['format', 'judul', 'kolom', 'baris'],
                ],
            ],
            [
                'name' => 'laporkan_ke_admin',
                'description' => 'Menyiapkan laporan masalah asisten/aplikasi ke Administrator. Pengguna harus menekan ACC untuk mengirim.',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => ['ringkasan' => ['type' => 'STRING', 'description' => 'Ringkasan masalah dalam 1–3 kalimat.']],
                    'required' => ['ringkasan'],
                ],
            ],
            [
                'name' => 'minta_akses',
                'description' => 'Menyiapkan permintaan izin ubah data ke Administrator bila pengguna ingin mengubah data tapi belum punya izin. Pengguna harus menekan ACC untuk mengirim.',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'izin' => ['type' => 'STRING', 'enum' => array_map(fn (Permission $p) => $p->value, Permission::cases())],
                        'alasan' => $str,
                    ],
                    'required' => ['izin'],
                ],
            ],
        ];

        $ownerTools = ! $owner ? [] : [
            [
                'name' => 'cari_karyawan',
                'description' => 'Mencari akun karyawan aktif berdasarkan nama (boleh nama depan/panggilan).',
                'parameters' => ['type' => 'OBJECT', 'properties' => ['nama' => $str], 'required' => ['nama']],
            ],
            [
                'name' => 'usulkan_not',
                'description' => 'Menyiapkan USULAN NOT/tugas untuk karyawan. Tidak terkirim sampai Owner menekan ACC.',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'karyawan_ids' => ['type' => 'ARRAY', 'items' => ['type' => 'INTEGER'], 'description' => 'id dari cari_karyawan.'],
                        'judul' => ['type' => 'STRING', 'description' => 'Judul singkat tugas (maks. 75 karakter).'],
                        'isi' => ['type' => 'STRING', 'description' => 'Detail tugas/pesan.'],
                        'prioritas' => ['type' => 'STRING', 'enum' => ['normal', 'high', 'urgent']],
                        'tanggal' => ['type' => 'STRING', 'description' => 'YYYY-MM-DD, kosongkan untuk hari ini.'],
                        'jam' => ['type' => 'STRING', 'description' => 'Tenggat HH:MM (opsional).'],
                        'lampiran_file_ids' => ['type' => 'ARRAY', 'items' => $str, 'description' => 'id file lampiran pengguna atau hasil buat_file.'],
                    ],
                    'required' => ['karyawan_ids', 'judul'],
                ],
            ],
            [
                'name' => 'usulkan_acc_tugas',
                'description' => 'Menyiapkan USULAN ACC (selesai) atau revisi untuk tugas karyawan. Status tidak berubah sampai Owner menekan ACC.',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'tugas_id' => ['type' => 'INTEGER'],
                        'keputusan' => ['type' => 'STRING', 'enum' => ['selesai', 'revisi']],
                        'catatan' => $str,
                    ],
                    'required' => ['tugas_id', 'keputusan'],
                ],
            ],
        ];

        return [...$this->dataTools($str), ...$common, ...$ownerTools];
    }

    /**
     * @param  array{type: string}  $str
     * @return list<array<string, mixed>>
     */
    private function dataTools(array $str): array
    {
        return [
            [
                'name' => 'analisis_cepat',
                'description' => 'Analisis siap pakai dari mesin data Junso. Isi pertanyaan dalam bahasa Indonesia, misalnya "produk terlaris bulan ini", "analisis sun shield 7 hari", "stok yang hampir habis", "performa live minggu ini", "konten terbaik", "pesanan siap kirim", "profit per kanal". Mengembalikan jawaban dan data angka.',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => ['pertanyaan' => ['type' => 'STRING', 'description' => 'Pertanyaan singkat, sertakan periode bila ada.']],
                    'required' => ['pertanyaan'],
                ],
            ],
            [
                'name' => 'daftar_data',
                'description' => 'Daftar semua tabel data yang boleh dibaca pengguna ini, beserta keterangan, jumlah baris, dan kolomnya.',
            ],
            [
                'name' => 'baca_data',
                'description' => 'Membaca data dari satu tabel (baca-saja, maksimal 100 baris). Bisa memfilter, mengelompokkan, menjumlah, dan mengurutkan. Untuk menggabungkan tabel, baca masing-masing lalu cocokkan id-nya.',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'table' => ['type' => 'STRING', 'description' => 'Nama tabel dari daftar_data.'],
                        'columns' => ['type' => 'ARRAY', 'items' => $str, 'description' => 'Kolom yang ditampilkan (bila tidak mengelompokkan).'],
                        'filters' => ['type' => 'ARRAY', 'items' => [
                            'type' => 'OBJECT',
                            'properties' => [
                                'column' => $str,
                                'op' => ['type' => 'STRING', 'enum' => ['=', '!=', '>', '>=', '<', '<=', 'like', 'in', 'null', 'not_null']],
                                'value' => ['type' => 'STRING', 'description' => 'Nilai. Untuk "in" pisahkan dengan koma. Tanggal format YYYY-MM-DD HH:MM:SS (UTC).'],
                            ],
                            'required' => ['column', 'op'],
                        ]],
                        'group_by' => ['type' => 'ARRAY', 'items' => $str],
                        'group_by_date' => [
                            'type' => 'OBJECT',
                            'description' => 'Kelompokkan per tanggal WIB; hasilnya kolom "periode".',
                            'properties' => [
                                'column' => $str,
                                'unit' => ['type' => 'STRING', 'enum' => ['day', 'month']],
                            ],
                            'required' => ['column'],
                        ],
                        'aggregates' => ['type' => 'ARRAY', 'items' => [
                            'type' => 'OBJECT',
                            'properties' => [
                                'fn' => ['type' => 'STRING', 'enum' => ['count', 'sum', 'avg', 'min', 'max']],
                                'column' => $str,
                                'as' => ['type' => 'STRING', 'description' => 'Nama hasil, huruf kecil dan garis bawah.'],
                            ],
                            'required' => ['fn'],
                        ]],
                        'order_by' => ['type' => 'ARRAY', 'items' => [
                            'type' => 'OBJECT',
                            'properties' => [
                                'column' => $str,
                                'dir' => ['type' => 'STRING', 'enum' => ['asc', 'desc']],
                            ],
                            'required' => ['column'],
                        ]],
                        'limit' => ['type' => 'INTEGER'],
                    ],
                    'required' => ['table'],
                ],
            ],
            [
                'name' => 'tampilkan_diagram',
                'description' => 'Menampilkan diagram atau tabel di bawah jawaban chat. bar = perbandingan, line = tren waktu, stats = 2–6 angka kunci, table = daftar rinci.',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'jenis' => ['type' => 'STRING', 'enum' => ['bar', 'line', 'stats', 'table']],
                        'judul' => $str,
                        'satuan' => ['type' => 'STRING', 'enum' => ['pcs', 'rp', 'angka', 'pcs/jam'], 'description' => 'Untuk bar/line. "rp" hanya untuk Owner.'],
                        'label' => ['type' => 'ARRAY', 'items' => $str, 'description' => 'Label tiap batang/titik/angka kunci.'],
                        'nilai' => ['type' => 'ARRAY', 'items' => ['type' => 'NUMBER'], 'description' => 'Nilai untuk bar/line, urut sesuai label.'],
                        'nilai_teks' => ['type' => 'ARRAY', 'items' => $str, 'description' => 'Untuk stats: nilai yang sudah diformat, misal "12 pcs".'],
                        'kolom' => ['type' => 'ARRAY', 'items' => $str, 'description' => 'Untuk table: judul kolom.'],
                        'baris' => ['type' => 'ARRAY', 'items' => ['type' => 'ARRAY', 'items' => $str], 'description' => 'Untuk table: isi baris.'],
                    ],
                    'required' => ['jenis'],
                ],
            ],
        ];
    }
}
