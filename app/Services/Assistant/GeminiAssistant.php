<?php

namespace App\Services\Assistant;

use App\Enums\Permission;
use App\Enums\UserRole;
use App\Models\AiTokenUsage;
use App\Models\AssistantAction;
use App\Models\AssistantFile;
use App\Models\User;
use App\Services\AssistantService;
use App\Services\CrmSettingsService;
use App\Services\KnowledgeService;
use App\Services\TokenMonitorService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Asisten AI Junso CRM (mendukung Google Gemini & OpenAI dengan Function Calling).
 *
 * Arsitektur Hemat Token ("Aggregate-First"):
 *  - Menyediakan 6 alat agregasi SQL/PHP siap pakai (~250–450 token per panggilan)
 *    sehingga AI tidak perlu membaca ratusan baris mentah berulang kali.
 *  - Mendukung `baca_data` dengan JOIN aman untuk pertanyaan kustom lintas tabel.
 *  - Membatasi `thinkingBudget` & `maxOutputTokens`, memadatkan riwayat chat,
 *    serta memeriksa batas kuota harian/bulanan sebelum memanggil API.
 *  - Menegakkan RBAC di 3 lapis: alat/database, system prompt, dan sanitasi output.
 */
class GeminiAssistant
{
    private const MAX_ROUNDS = 6;

    /** Batas panjang jawaban chat, cukup untuk strategi marketing lengkap dan skrip panjang. */
    private const CHAT_MAX_OUTPUT = 4096;

    private const DEFAULT_GEMINI_MODEL = 'gemini-2.5-flash-lite';

    private const DEFAULT_OPENAI_MODEL = 'gpt-4o-mini';

    /** Ukuran maksimal foto/PDF yang dikirim ke model AI untuk dibaca. */
    private const INLINE_MAX_BYTES = 4_000_000;

    /** @var list<array<string, mixed>> kartu aksi & file pada jawaban ini */
    private array $extraBlocks = [];

    /** @var list<string> file terakhir (untuk "kirim file ini ke ...") */
    private array $contextFiles = [];

    /** @var list<array{role: string, text: string}> untuk laporan ke Admin */
    private array $history = [];

    /** Model khusus untuk satu jawaban, misalnya model berat untuk analisis rumit. */
    private ?string $taskModel = null;

    public function __construct(
        private readonly CrmSettingsService $settings,
        private readonly DataCatalog $catalog,
        private readonly AssistantService $rules,
        private readonly ActionService $actions,
        private readonly FileService $files,
        private readonly TokenMonitorService $tokens,
        private readonly ?AssistantAnalyticsToolkit $toolkit = null,
    ) {}

    private function toolkit(): AssistantAnalyticsToolkit
    {
        return $this->toolkit ?? app(AssistantAnalyticsToolkit::class);
    }

    public function provider(): string
    {
        return strtolower(trim((string) $this->settings->get('ai_provider')));
    }

    public function isConfigured(): bool
    {
        return in_array($this->provider(), ['gemini', 'openai'], true)
            && trim((string) $this->settings->get('ai_api_key')) !== '';
    }

    public function model(): string
    {
        if ($this->taskModel !== null) {
            return $this->taskModel;
        }

        $configured = trim((string) $this->settings->get('ai_model'));
        if ($configured !== '') {
            return $configured;
        }

        return $this->provider() === 'openai' ? self::DEFAULT_OPENAI_MODEL : self::DEFAULT_GEMINI_MODEL;
    }

    /**
     * @param  list<array{role: string, text: string}>  $history
     * @param  list<string>  $fileIds  lampiran pengguna pada pesan ini
     * @param  array<string, mixed>  $context  konteks jawaban sebelumnya
     * @return array{reply: string, blocks: list<array<string, mixed>>, suggestions: list<string>, link?: array{label: string, href: string}|null, context: array<string, mixed>, engine: string}
     */
    public function answer(User $user, string $message, array $history = [], ?string $page = null, array $fileIds = [], array $context = []): array
    {
        $this->assertWithinBudget();
        $this->assertUserBudget($user);

        $this->extraBlocks = [];
        $this->history = [...$history, ['role' => 'user', 'text' => $message]];
        $attached = $this->files->owned($user, $fileIds);
        $earlier = $this->files->owned($user, array_map('strval', (array) ($context['file_ids'] ?? [])));
        $this->contextFiles = $attached->isNotEmpty() ? $attached->pluck('id')->all() : $earlier->pluck('id')->all();

        $this->taskModel = $this->modelForTask($message, $attached->isNotEmpty());
        try {
            if ($this->provider() === 'openai') {
                return $this->answerWithOpenAi($user, $message, $history, $page, $attached, $earlier);
            }

            return $this->answerWithGemini($user, $message, $history, $page, $attached, $earlier);
        } finally {
            $this->taskModel = null;
            $this->extraBlocks = [];
            $this->contextFiles = [];
            $this->history = [];
        }
    }

    /**
     * Model berat hanya untuk pertanyaan rumit: strategi, proyeksi, perbandingan,
     * pertanyaan panjang, atau ada lampiran. Selain itu tetap model utama yang hemat.
     */
    public function modelForTask(string $message, bool $hasFiles = false): ?string
    {
        $heavy = trim((string) $this->settings->get('ai_heavy_model'));
        if ($heavy === '') {
            return null;
        }

        $lower = mb_strtolower($message);
        $complex = $hasFiles
            || mb_strlen($message) > 280
            || preg_match('/\b(strategi|proyeksi|prediksi|ramal|bandingkan|perbandingan|analisis mendalam|evaluasi|rencana|kenapa turun|penyebab|rekomendasi strategi)\b/u', $lower) === 1;

        return $complex ? $heavy : null;
    }

    /** Batas token asisten per orang per hari, dihitung sejak 00.00 WIB. */
    private function assertUserBudget(User $user): void
    {
        $limit = (int) $this->settings->get('ai_user_daily_token_limit');
        if ($limit <= 0) {
            return;
        }

        $since = now()->setTimezone('Asia/Jakarta')->startOfDay()->utc();
        $used = (int) AiTokenUsage::query()
            ->where('user_id', $user->id)
            ->where('created_at', '>=', $since)
            ->sum('total_tokens');

        if ($used >= $limit) {
            throw new RuntimeException('Kuota AI asisten Anda hari ini sudah habis. Coba lagi besok atau minta Administrator menaikkan batas per orang.');
        }
    }

    /**
     * Uji koneksi dari halaman Setelan API.
     *
     * @return array{ok: bool, message: string}
     */
    public function ping(): array
    {
        if (! $this->isConfigured()) {
            return ['ok' => false, 'message' => 'Pilih "Google Gemini API" atau "OpenAI" dan isi Kunci API terlebih dahulu, lalu simpan.'];
        }

        try {
            if ($this->provider() === 'openai') {
                $res = $this->callOpenAi([
                    'model' => $this->model(),
                    'messages' => [['role' => 'user', 'content' => 'Balas satu kata: siap']],
                    'max_tokens' => 16,
                ], 'assistant.ping');
                $text = trim((string) ($res['choices'][0]['message']['content'] ?? ''));

                return ['ok' => true, 'message' => "Terhubung ke OpenAI ({$this->model()}). Jawaban uji: \"{$text}\"."];
            }

            $res = $this->callGemini([
                'contents' => [['role' => 'user', 'parts' => [['text' => 'Balas satu kata: siap']]]],
                'generationConfig' => $this->geminiGenerationConfig(0.1, 32, 0),
            ], 'assistant.ping');
            $text = trim(collect($res['candidates'][0]['content']['parts'] ?? [])
                ->filter(fn ($p): bool => isset($p['text']) && empty($p['thought']))
                ->pluck('text')
                ->implode(''));

            return ['ok' => true, 'message' => "Terhubung ke {$this->model()}. Jawaban uji: \"{$text}\"."];
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Teks bebas satu kali (untuk laporan & strategi harian, rekap mingguan, analisis LIVE).
     */
    public function write(string $prompt, string $feature = 'assistant.briefing', int $maxOutputTokens = 1600): ?string
    {
        if (! $this->isConfigured()) {
            return null;
        }

        try {
            $this->assertWithinBudget();

            if ($this->provider() === 'openai') {
                $res = $this->callOpenAi([
                    'model' => $this->model(),
                    'messages' => [['role' => 'user', 'content' => $prompt]],
                    'temperature' => 0.35,
                    'max_tokens' => $maxOutputTokens,
                ], $feature);
                $text = trim((string) ($res['choices'][0]['message']['content'] ?? ''));

                return $text !== '' ? $text : null;
            }

            $res = $this->callGemini([
                'contents' => [['role' => 'user', 'parts' => [['text' => $prompt]]]],
                'generationConfig' => $this->geminiGenerationConfig(0.35, $maxOutputTokens, 256),
            ], $feature);
            $text = collect($res['candidates'][0]['content']['parts'] ?? [])
                ->filter(fn ($p): bool => isset($p['text']) && empty($p['thought']))
                ->pluck('text')
                ->implode('');

            return trim($text) !== '' ? trim($text) : null;
        } catch (Throwable $e) {
            Log::warning('Asisten: generasi teks AI gagal', ['feature' => $feature, 'error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * Jawaban berformat JSON tetap untuk agent Tim AI Marketing.
     * Melempar RuntimeException berbahasa Indonesia bila gagal, supaya pesan
     * kesalahannya bisa ditampilkan apa adanya di layar.
     *
     * @param  array<string, mixed>  $schema  skema OpenAPI untuk responseSchema Gemini
     * @param  list<array<string, mixed>>|null  $mediaParts  lampiran fileData / inlineData opsional (video/gambar)
     * @return array{data: array<string, mixed>, tokens: int, model: string}
     */
    public function structured(string $system, string $prompt, array $schema, string $feature, int $maxOutputTokens = 2048, ?string $model = null, ?int $userId = null, ?array $mediaParts = null): array
    {
        if (! $this->isConfigured()) {
            throw new RuntimeException('AI belum diatur. Minta Administrator mengisi kunci AI di Setelan API.');
        }

        $hasMedia = $mediaParts !== null && $mediaParts !== [];
        if ($hasMedia && $this->provider() === 'openai') {
            throw new RuntimeException('Analisis video membutuhkan penyedia Google Gemini API di Setelan API.');
        }

        $this->assertWithinBudget();
        $model = trim((string) $model) !== '' ? trim((string) $model) : $this->model();

        if ($this->provider() === 'openai') {
            $res = $this->callOpenAi([
                'model' => $model,
                'messages' => [
                    ['role' => 'system', 'content' => $system."\n\nBalas hanya dengan satu objek JSON yang mengikuti skema ini:\n".json_encode($schema, JSON_UNESCAPED_UNICODE)],
                    ['role' => 'user', 'content' => $prompt],
                ],
                'temperature' => 0.4,
                'max_tokens' => $maxOutputTokens,
                'response_format' => ['type' => 'json_object'],
            ], $feature, $userId);
            $text = (string) ($res['choices'][0]['message']['content'] ?? '');
            $tokens = $this->tokens->extractOpenAiTokens($res)['total'];
            $cut = ($res['choices'][0]['finish_reason'] ?? '') === 'length';
        } else {
            $parts = [...($mediaParts ?? []), ['text' => $prompt]];
            $thinkingBudget = $maxOutputTokens <= 1024 ? 0 : 256;
            $res = $this->callGemini([
                'systemInstruction' => ['parts' => [['text' => $system]]],
                'contents' => [['role' => 'user', 'parts' => $parts]],
                'generationConfig' => [
                    ...$this->geminiGenerationConfig(0.4, $maxOutputTokens, $thinkingBudget, $model),
                    'responseMimeType' => 'application/json',
                    'responseSchema' => $schema,
                ],
            ], $feature, $userId, $model, $hasMedia ? 90 : 45);
            $text = collect($res['candidates'][0]['content']['parts'] ?? [])
                ->filter(fn ($p): bool => isset($p['text']) && empty($p['thought']))
                ->pluck('text')
                ->implode('');
            $tokens = $this->tokens->extractGeminiTokens($res)['total'];
            $cut = ($res['candidates'][0]['finishReason'] ?? '') === 'MAX_TOKENS';
        }

        $data = json_decode(trim($text), true);
        if (! is_array($data)) {
            // Cadangan: ambil objek JSON dari teks bila model menambahkan kalimat pembuka.
            $start = strpos($text, '{');
            $end = strrpos($text, '}');
            $data = $start !== false && $end !== false && $end > $start
                ? json_decode(substr($text, $start, $end - $start + 1), true)
                : null;
        }

        if (! is_array($data)) {
            throw new RuntimeException($cut
                ? 'Jawaban AI terpotong karena terlalu panjang. Coba lagi atau kurangi jumlah konten.'
                : 'Format jawaban AI tidak terbaca. Coba lagi.');
        }

        return ['data' => $data, 'tokens' => $tokens, 'model' => $model];
    }

    /**
     * Unggah video lokal ke Google Gemini Files API (resumable upload) lalu tunggu sebentar.
     * Video besar bisa masih PROCESSING: hasilnya dikembalikan dengan state itu supaya
     * pemanggil mengecek lagi nanti lewat geminiFileState tanpa mengunggah ulang.
     *
     * @return array{uri: string, name: string, mimeType: string, expiresAt: ?string, state: string}
     */
    public function uploadGeminiFile(string $diskPath, string $mimeType, ?string $displayName = null): array
    {
        if (! $this->isConfigured() || $this->provider() !== 'gemini') {
            throw new RuntimeException('Analisis video membutuhkan Google Gemini API di Setelan API.');
        }

        if (! Storage::disk('local')->exists($diskPath)) {
            throw new RuntimeException('File video tidak ditemukan di server.');
        }

        $fullPath = Storage::disk('local')->path($diskPath);
        $size = (int) filesize($fullPath);
        if ($size <= 0) {
            throw new RuntimeException('File video kosong atau rusak.');
        }

        $apiKey = (string) $this->settings->get('ai_api_key');
        $mime = trim($mimeType) !== '' ? trim($mimeType) : 'video/mp4';

        $start = Http::timeout(30)
            ->withHeaders([
                'x-goog-api-key' => $apiKey,
                'X-Goog-Upload-Protocol' => 'resumable',
                'X-Goog-Upload-Command' => 'start',
                'X-Goog-Upload-Header-Content-Length' => (string) $size,
                'X-Goog-Upload-Header-Content-Type' => $mime,
            ])
            ->acceptJson()
            ->post('https://generativelanguage.googleapis.com/upload/v1beta/files', [
                'file' => ['display_name' => mb_substr($displayName ?: basename($diskPath), 0, 120)],
            ]);

        if ($start->failed()) {
            $msg = (string) ($start->json('error.message') ?? 'HTTP '.$start->status());
            throw new RuntimeException('Gagal memulai unggahan video ke Gemini: '.mb_substr($msg, 0, 160));
        }

        $uploadUrl = (string) $start->header('X-Goog-Upload-URL');
        if ($uploadUrl === '') {
            throw new RuntimeException('Gemini tidak mengembalikan alamat unggahan video.');
        }

        $stream = fopen($fullPath, 'rb');
        if ($stream === false) {
            throw new RuntimeException('Gagal membaca file video dari disk.');
        }

        try {
            $upload = Http::timeout(180)
                ->withHeaders([
                    'Content-Length' => (string) $size,
                    'X-Goog-Upload-Offset' => '0',
                    'X-Goog-Upload-Command' => 'upload, finalize',
                ])
                ->withBody($stream, $mime)
                ->post($uploadUrl);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        if ($upload->failed()) {
            $msg = (string) ($upload->json('error.message') ?? 'HTTP '.$upload->status());
            throw new RuntimeException('Gagal mengirim video ke Gemini: '.mb_substr($msg, 0, 160));
        }

        $file = (array) ($upload->json('file') ?? $upload->json());
        $uri = (string) ($file['uri'] ?? '');
        $name = (string) ($file['name'] ?? '');
        $state = strtoupper((string) ($file['state'] ?? 'ACTIVE'));

        if ($uri === '' || $name === '') {
            throw new RuntimeException('Respons unggahan video Gemini tidak lengkap.');
        }

        $attempts = 0;
        while ($state === 'PROCESSING' && $attempts < 20) {
            $attempts++;
            if (! app()->runningUnitTests()) {
                usleep(1_500_000);
            }
            $check = Http::timeout(20)
                ->withHeaders(['x-goog-api-key' => $apiKey])
                ->acceptJson()
                ->get('https://generativelanguage.googleapis.com/v1beta/'.ltrim($name, '/'));

            if ($check->failed()) {
                break;
            }
            $file = (array) ($check->json('file') ?? $check->json());
            $state = strtoupper((string) ($file['state'] ?? $state));
            $uri = (string) ($file['uri'] ?? $uri);
        }

        if ($state === 'FAILED') {
            throw new RuntimeException('Gemini gagal memproses video. Coba unggah ulang dengan format MP4 H.264.');
        }

        return [
            'uri' => $uri,
            'name' => $name,
            'mimeType' => (string) ($file['mimeType'] ?? $mime),
            'expiresAt' => isset($file['expirationTime']) ? (string) $file['expirationTime'] : null,
            'state' => $state === 'ACTIVE' ? 'ACTIVE' : 'PROCESSING',
        ];
    }

    /**
     * Cek status video yang sudah diunggah ke Gemini. GONE berarti file sudah tidak ada.
     *
     * @return array{state: string, uri: string, mimeType: string, expiresAt: ?string}
     */
    public function geminiFileState(string $name): array
    {
        $res = Http::timeout(20)
            ->withHeaders(['x-goog-api-key' => (string) $this->settings->get('ai_api_key')])
            ->acceptJson()
            ->get('https://generativelanguage.googleapis.com/v1beta/'.ltrim($name, '/'));

        if ($res->status() === 404 || $res->status() === 403) {
            return ['state' => 'GONE', 'uri' => '', 'mimeType' => '', 'expiresAt' => null];
        }
        if ($res->failed()) {
            throw new RuntimeException('Gagal mengecek status video di Gemini. Dicoba lagi otomatis.');
        }

        $file = (array) ($res->json('file') ?? $res->json());
        $state = strtoupper((string) ($file['state'] ?? 'PROCESSING'));

        return [
            'state' => in_array($state, ['ACTIVE', 'FAILED'], true) ? $state : 'PROCESSING',
            'uri' => (string) ($file['uri'] ?? ''),
            'mimeType' => (string) ($file['mimeType'] ?? ''),
            'expiresAt' => isset($file['expirationTime']) ? (string) $file['expirationTime'] : null,
        ];
    }

    /**
     * Riset singkat dengan Google Search (khusus Gemini) untuk memeriksa klaim.
     *
     * @return array{text: string, sources: list<array{title: string, uri: string}>, tokens: int, model: string}
     */
    public function research(string $prompt, string $feature, ?string $model = null, ?int $userId = null): array
    {
        if (! $this->isConfigured() || $this->provider() !== 'gemini') {
            return ['text' => '', 'sources' => [], 'tokens' => 0, 'model' => ''];
        }

        $this->assertWithinBudget();
        $model = trim((string) $model) !== '' ? trim((string) $model) : $this->model();

        $res = $this->callGemini([
            'contents' => [['role' => 'user', 'parts' => [['text' => $prompt]]]],
            'tools' => [['google_search' => new \stdClass]],
            'generationConfig' => $this->geminiGenerationConfig(0.2, 1800, 256, $model),
        ], $feature, $userId, $model);

        $text = collect($res['candidates'][0]['content']['parts'] ?? [])
            ->filter(fn ($p): bool => isset($p['text']) && empty($p['thought']))
            ->pluck('text')
            ->implode('');

        $sources = collect($res['candidates'][0]['groundingMetadata']['groundingChunks'] ?? [])
            ->map(fn ($c): array => [
                'title' => mb_substr(trim((string) ($c['web']['title'] ?? '')), 0, 160),
                'uri' => trim((string) ($c['web']['uri'] ?? '')),
            ])
            ->filter(fn (array $s): bool => $s['uri'] !== '' && str_starts_with($s['uri'], 'https://'))
            ->unique('uri')
            ->take(10)
            ->values()
            ->all();

        return [
            'text' => trim($text),
            'sources' => $sources,
            'tokens' => $this->tokens->extractGeminiTokens($res)['total'],
            'model' => $model,
        ];
    }

    // ---------------------------------------------------------------------
    // Provider Loops (Gemini & OpenAI)
    // ---------------------------------------------------------------------
    /**
     * @param  list<array{role: string, text: string}>  $history
     * @param  Collection<int, AssistantFile>  $attached
     * @param  Collection<int, AssistantFile>  $earlier
     * @return array<string, mixed>
     */
    private function answerWithGemini(User $user, string $message, array $history, ?string $page, $attached, $earlier): array
    {
        $contents = [];

        // Hemat token: kirim maksimal 6 giliran terakhir × 900 karakter.
        foreach (array_slice($history, -6) as $turn) {
            $text = trim((string) ($turn['text'] ?? ''));
            if ($text === '') {
                continue;
            }
            $contents[] = [
                'role' => ($turn['role'] ?? '') === 'user' ? 'user' : 'model',
                'parts' => [['text' => mb_substr($text, 0, 900)]],
            ];
        }
        while ($contents !== [] && $contents[0]['role'] !== 'user') {
            array_shift($contents);
        }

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
            $parts[0]['text'] .= "\n\n[Lampiran pengguna]\n".implode("\n", $fileNotes);
        } elseif ($earlier->isNotEmpty()) {
            $parts[0]['text'] .= "\n\n[File sebelumnya untuk lampiran NOT]\n"
                .$earlier->map(fn ($f) => "- id={$f->id}, nama=\"{$f->name}\"")->implode("\n");
        }
        $contents[] = ['role' => 'user', 'parts' => $parts];

        $blocks = [];
        $rulesResult = null;
        $systemPrompt = $this->systemPrompt($user, $page, $message);
        $toolDefs = $this->tools($user);

        for ($round = 0; $round < self::MAX_ROUNDS; $round++) {
            $res = $this->callGemini([
                'systemInstruction' => ['parts' => [['text' => $systemPrompt]]],
                'contents' => $contents,
                'tools' => [['functionDeclarations' => $toolDefs]],
                'generationConfig' => $this->geminiGenerationConfig(0.3, self::CHAT_MAX_OUTPUT, 1024),
            ], 'assistant.chat', $user->id);

            $content = $res['candidates'][0]['content'] ?? null;
            if (! is_array($content) || empty($content['parts'])) {
                throw new RuntimeException('Gemini tidak mengembalikan jawaban ('.($res['candidates'][0]['finishReason'] ?? 'kosong').').');
            }
            // Isian alat yang kosong terbaca PHP sebagai daftar [], padahal Gemini wajib menerima objek {}.
            $modelParts = array_map(function ($p) {
                if (is_array($p) && isset($p['functionCall']) && is_array($p['functionCall'])
                    && (! isset($p['functionCall']['args']) || $p['functionCall']['args'] === [])) {
                    $p['functionCall']['args'] = new \stdClass;
                }

                return $p;
            }, $content['parts']);
            $contents[] = ['role' => 'model', 'parts' => $modelParts];

            $calls = array_values(array_filter($content['parts'], fn ($p): bool => isset($p['functionCall'])));
            if ($calls === []) {
                $text = collect($content['parts'])
                    ->filter(fn ($p): bool => isset($p['text']) && empty($p['thought']))
                    ->pluck('text')
                    ->implode('');

                return $this->finish($user, trim($text), $blocks, $rulesResult, $page, 'gemini');
            }

            $responses = [];
            foreach ($calls as $part) {
                $name = (string) ($part['functionCall']['name'] ?? '');
                $args = (array) ($part['functionCall']['args'] ?? []);
                $output = $this->executeToolSafely($user, $name, $args, $page, $blocks, $rulesResult);
                $fnResp = ['name' => $name, 'response' => $output === [] ? new \stdClass : $output];
                if (isset($part['functionCall']['id']) && (string) $part['functionCall']['id'] !== '') {
                    $fnResp['id'] = (string) $part['functionCall']['id'];
                }
                $responses[] = ['functionResponse' => $fnResp];
            }
            $contents[] = ['role' => 'user', 'parts' => $responses];
        }

        throw new RuntimeException('Gemini terlalu banyak memanggil alat tanpa menjawab.');
    }

    /**
     * @param  list<array{role: string, text: string}>  $history
     * @param  Collection<int, AssistantFile>  $attached
     * @param  Collection<int, AssistantFile>  $earlier
     * @return array<string, mixed>
     */
    private function answerWithOpenAi(User $user, string $message, array $history, ?string $page, $attached, $earlier): array
    {
        $messages = [
            ['role' => 'system', 'content' => $this->systemPrompt($user, $page, $message)],
        ];

        foreach (array_slice($history, -6) as $turn) {
            $text = trim((string) ($turn['text'] ?? ''));
            if ($text === '') {
                continue;
            }
            $messages[] = [
                'role' => ($turn['role'] ?? '') === 'user' ? 'user' : 'assistant',
                'content' => mb_substr($text, 0, 900),
            ];
        }

        $userText = $message;
        if ($attached->isNotEmpty()) {
            $userText .= "\n\n[Lampiran pengguna]\n".$attached->map(fn ($f) => "- id={$f->id}, nama=\"{$f->name}\"")->implode("\n");
        } elseif ($earlier->isNotEmpty()) {
            $userText .= "\n\n[File sebelumnya untuk lampiran NOT]\n".$earlier->map(fn ($f) => "- id={$f->id}, nama=\"{$f->name}\"")->implode("\n");
        }
        $messages[] = ['role' => 'user', 'content' => $userText];

        $openAiTools = array_map(fn (array $t): array => [
            'type' => 'function',
            'function' => array_filter([
                'name' => $t['name'],
                'description' => $t['description'] ?? '',
                'parameters' => isset($t['parameters']) ? $this->lowercaseSchemaTypes($t['parameters']) : ['type' => 'object', 'properties' => (object) []],
            ]),
        ], $this->tools($user));

        $blocks = [];
        $rulesResult = null;

        for ($round = 0; $round < self::MAX_ROUNDS; $round++) {
            $res = $this->callOpenAi([
                'model' => $this->model(),
                'messages' => $messages,
                'tools' => $openAiTools,
                'tool_choice' => 'auto',
                'temperature' => 0.3,
                'max_tokens' => self::CHAT_MAX_OUTPUT,
            ], 'assistant.chat', $user->id);

            $choiceMsg = $res['choices'][0]['message'] ?? null;
            if (! is_array($choiceMsg)) {
                throw new RuntimeException('OpenAI tidak mengembalikan jawaban.');
            }
            $messages[] = $choiceMsg;

            $toolCalls = (array) ($choiceMsg['tool_calls'] ?? []);
            if ($toolCalls === []) {
                return $this->finish($user, trim((string) ($choiceMsg['content'] ?? '')), $blocks, $rulesResult, $page, 'openai');
            }

            foreach ($toolCalls as $tc) {
                $callId = (string) ($tc['id'] ?? '');
                $name = (string) ($tc['function']['name'] ?? '');
                $decoded = json_decode((string) ($tc['function']['arguments'] ?? '{}'), true);
                $args = is_array($decoded) ? $decoded : [];

                $output = $this->executeToolSafely($user, $name, $args, $page, $blocks, $rulesResult);
                $messages[] = [
                    'role' => 'tool',
                    'tool_call_id' => $callId,
                    'content' => (string) json_encode($output, JSON_UNESCAPED_UNICODE),
                ];
            }
        }

        throw new RuntimeException('OpenAI terlalu banyak memanggil alat tanpa menjawab.');
    }

    /**
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    private function lowercaseSchemaTypes(array $schema): array
    {
        $out = [];
        foreach ($schema as $k => $v) {
            if ($k === 'type' && is_string($v)) {
                $out[$k] = strtolower($v);
            } elseif (is_array($v)) {
                $out[$k] = $this->lowercaseSchemaTypes($v);
            } else {
                $out[$k] = $v;
            }
        }

        return $out;
    }

    // ---------------------------------------------------------------------
    // HTTP Clients & Budget Guard
    // ---------------------------------------------------------------------

    private function assertWithinBudget(): void
    {
        $budget = $this->tokens->budgetStatus();
        if (($budget['daily_status'] ?? 'ok') === 'exceeded') {
            throw new RuntimeException('Batas kuota token AI harian telah tercapai.');
        }
        if (($budget['monthly_status'] ?? 'ok') === 'exceeded') {
            throw new RuntimeException('Batas kuota token AI bulanan telah tercapai.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function geminiGenerationConfig(float $temperature, int $maxOutputTokens, int $thinkingBudget, ?string $model = null): array
    {
        $cfg = [
            'temperature' => $temperature,
            'maxOutputTokens' => $maxOutputTokens,
        ];

        $modelLower = strtolower($model ?? $this->model());

        // Model gemini-2.5-* memakai thinkingBudget; model gemini-3.x / 4.x / alias latest memakai thinkingLevel.
        if (str_contains($modelLower, '2.5')) {
            $cfg['thinkingConfig'] = ['thinkingBudget' => $thinkingBudget];
        } elseif (preg_match('/gemini-(3(\.\d+)?|4|flash-latest|flash-lite-latest|pro-latest)/', $modelLower) === 1) {
            $cfg['thinkingConfig'] = [
                'thinkingLevel' => match (true) {
                    $thinkingBudget <= 0 => 'minimal',
                    $thinkingBudget <= 512 => 'low',
                    default => 'medium',
                },
            ];
        }

        return $cfg;
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function callGemini(array $body, string $feature = 'assistant.chat', ?int $userId = null, ?string $model = null, int $timeoutSeconds = 45): array
    {
        $model = $model ?? $this->model();
        $url = 'https://generativelanguage.googleapis.com/v1beta/models/'.rawurlencode($model).':generateContent';
        $apiKey = (string) $this->settings->get('ai_api_key');
        $t0 = hrtime(true);

        try {
            $res = Http::timeout($timeoutSeconds)
                ->withHeaders(['x-goog-api-key' => $apiKey])
                ->acceptJson()
                ->post($url, $body);

            // Coba ulang sekali bila Google AI Studio sedang lonjakan beban sementara (HTTP 503).
            if ($res->status() === 503) {
                if (! app()->runningUnitTests()) {
                    usleep(800_000);
                }
                $res = Http::timeout($timeoutSeconds)
                    ->withHeaders(['x-goog-api-key' => $apiKey])
                    ->acceptJson()
                    ->post($url, $body);
            }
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
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function callOpenAi(array $body, string $feature = 'assistant.chat', ?int $userId = null): array
    {
        $model = (string) ($body['model'] ?? $this->model());
        $t0 = hrtime(true);

        try {
            $res = Http::timeout(45)
                ->withToken((string) $this->settings->get('ai_api_key'))
                ->acceptJson()
                ->post('https://api.openai.com/v1/chat/completions', $body);
        } catch (Throwable $e) {
            $ms = (int) round((hrtime(true) - $t0) / 1_000_000);
            $this->tokens->recordAiUsage('openai', $model, $feature, 'failed', 0, 0, 0, 0, $ms, null, $e->getMessage(), $userId);
            throw $e;
        }

        $ms = (int) round((hrtime(true) - $t0) / 1_000_000);

        if ($res->failed()) {
            $msg = (string) ($res->json('error.message') ?? 'HTTP '.$res->status());
            $this->tokens->recordAiUsage('openai', $model, $feature, 'failed', 0, 0, 0, 0, $ms, $res->status(), $msg, $userId);
            throw new RuntimeException('OpenAI menolak permintaan: '.mb_substr($msg, 0, 200));
        }

        $json = (array) $res->json();
        $usage = $this->tokens->extractOpenAiTokens($json);
        $this->tokens->recordAiUsage(
            'openai',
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

    // ---------------------------------------------------------------------
    // Tool Dispatch
    // ---------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $args
     * @param  list<array<string, mixed>>  $blocks
     * @param  array<string, mixed>|null  $rulesResult
     * @return array<string, mixed>
     */
    private function executeToolSafely(User $user, string $name, array $args, ?string $page, array &$blocks, ?array &$rulesResult): array
    {
        try {
            return $this->runTool($user, $name, $args, $page, $blocks, $rulesResult);
        } catch (InvalidArgumentException $e) {
            return ['error' => $e->getMessage()];
        } catch (Throwable $e) {
            Log::warning('Asisten: alat gagal', ['tool' => $name, 'error' => $e->getMessage()]);

            return ['error' => 'Alat gagal dijalankan. Coba cara lain.'];
        }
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
            'ringkasan_bisnis' => $this->toolkit()->businessSummary($user, (string) ($args['periode'] ?? '30d')),
            'analisis_produk' => $this->toolkit()->productStockHealth($user, (string) ($args['periode'] ?? '30d')),
            'analisis_live_konten' => $this->toolkit()->liveContentReport($user, (string) ($args['periode'] ?? '30d'), isset($args['platform']) ? (string) $args['platform'] : null),
            'analisis_affiliate' => $this->toolkit()->affiliateReport($user),
            'analisis_pelanggan' => $this->toolkit()->customerRfmReport($user),
            'radar_anomali' => $this->runAnomalyRadar($user),
            'simulasi_promo_target' => $this->runPromoOrTargetSimulation($user, $args),
            'formula_menang_konten_live' => $this->runWinningFormula($user, (int) ($args['hari'] ?? 30)),
            'paket_rapat_mingguan' => $this->runWeeklyPack($user),
            'hub_semua_platform' => $this->runHubResult($this->hub()->allPlatformsHub($user, (int) ($args['hari'] ?? 30))),
            'analisis_meta_platform' => $this->runHubResult($this->hub()->metaPlatformAnalysis($user, (int) ($args['hari'] ?? 30))),
            'analisis_tiktok_shopee_suite' => $this->runHubResult($this->hub()->tiktokShopeeSuiteAnalysis($user, (int) ($args['hari'] ?? 30))),
            'ringkasan_agen_ai_sop' => $this->runHubResult($this->hub()->agentsAndMarketingAiSummary($user)),
            'simulasi_promo_bertingkat' => $this->runHubResult($this->hub()->tieredPromoSimulation(
                $user,
                isset($args['sku']) ? (string) $args['sku'] : null,
                isset($args['biaya_variabel_order']) ? (float) $args['biaya_variabel_order'] : 10000.0,
                isset($args['biaya_media_order']) ? (float) $args['biaya_media_order'] : 25000.0,
                isset($args['order_reguler_baseline']) ? (int) $args['order_reguler_baseline'] : 100,
            )),
            'dekomposisi_penjualan_kalkulator' => $this->runRevenueDecompositionTool($user, $args),
            'status_sistem_api' => $this->toolkit()->systemApiStatus($user),
            'daftar_data' => ['tabel' => $this->catalog->describe($user)],
            'baca_data' => $this->catalog->query($user, $args),
            'analisis_cepat' => $this->quickAnalysis($user, (string) ($args['pertanyaan'] ?? ''), $page, $rulesResult),
            'tampilkan_diagram' => $this->addBlock($user, $args, $blocks),
            'buat_file' => $this->makeFile($user, $args),
            'cari_karyawan' => $this->findEmployees($user, (string) ($args['nama'] ?? '')),
            'usulkan_not' => $this->proposeNote($user, $args),
            'usulkan_acc_tugas' => $this->proposeReview($user, $args),
            'usulkan_buat_po_restock' => $this->presentProposal(
                $this->actions->proposeRestockPo(
                    $user,
                    isset($args['sku']) ? (string) $args['sku'] : null,
                    isset($args['qty']) ? (int) $args['qty'] : 0,
                    isset($args['supplier']) ? (string) $args['supplier'] : 'Supplier Utama JUNSO',
                    isset($args['tanggal_tiba']) ? (string) $args['tanggal_tiba'] : null,
                    isset($args['catatan']) ? (string) $args['catatan'] : '',
                ),
                'Kartu draft Purchase Order restock tampil di chat. PO baru tersimpan ke Gudang ERP setelah pengguna menekan ACC.'
            ),
            'usulkan_push_stok_sku' => $this->presentProposal(
                $this->actions->proposePushStock($user, (string) ($args['sku'] ?? '')),
                'Kartu sinkron stok marketplace tampil di chat. Stok baru didorong ke Website, TikTok Shop, dan Shopee setelah pengguna menekan ACC.'
            ),
            'usulkan_simpan_target_bisnis' => $this->presentProposal(
                $this->actions->proposeBusinessTargets($user, [
                    'monthly_revenue' => isset($args['target_omzet_bulanan']) ? (int) $args['target_omzet_bulanan'] : null,
                    'min_margin_pct' => isset($args['margin_minimal_pct']) ? (float) $args['margin_minimal_pct'] : null,
                    'safety_stock_days' => isset($args['safety_stock_hari']) ? (int) $args['safety_stock_hari'] : null,
                    'max_ad_ratio_pct' => isset($args['maks_rasio_iklan_pct']) ? (float) $args['maks_rasio_iklan_pct'] : null,
                ]),
                'Kartu penyimpanan Target dan Standar Bisnis JUNSO tampil di chat. Standar baru aktif setelah Owner menekan ACC.'
            ),
            'laporkan_ke_admin' => $this->proposeReport($user, (string) ($args['ringkasan'] ?? ''), $page),
            'minta_akses' => $this->proposeAccess($user, (string) ($args['izin'] ?? ''), (string) ($args['alasan'] ?? '')),
            'cari_pengetahuan' => $this->store()->searchKnowledge((string) ($args['pertanyaan'] ?? '')),
            'status_website_admin' => $this->store()->websiteStatus($user),
            'status_grup_wa' => $this->store()->waGroupStatus($user),
            'usulkan_terima_pembayaran' => $this->presentProposal($this->store()->proposeAcceptPayment($user, (int) ($args['pesanan_id'] ?? 0)), 'Kartu terima pembayaran tampil di chat. Pembayaran baru diterima setelah pengguna menekan ACC.'),
            'usulkan_balasan_grup_wa' => $this->presentProposal($this->store()->proposeWaReply($user, (int) ($args['grup_id'] ?? 0), (string) ($args['isi'] ?? '')), 'Kartu balasan grup tampil di chat. Pesan baru terkirim setelah pengguna menekan ACC.'),
            'usulkan_pengumuman_grup_wa' => $this->presentProposal($this->store()->proposeWaAnnouncement($user, (string) ($args['isi'] ?? ''), (string) ($args['waktu'] ?? ''), isset($args['grup_id']) && (int) $args['grup_id'] > 0 ? (int) $args['grup_id'] : null), 'Kartu pengumuman tampil di chat. Pengumuman baru dijadwalkan setelah pengguna menekan ACC.'),
            'baca_hasil_ai' => app(AiResultsReader::class)->read($user, (string) ($args['sumber'] ?? ''), (int) ($args['hari'] ?? 14)),
            'diagnosa_views_konten' => $user->userRole() === UserRole::Administrator
                ? throw new InvalidArgumentException('Diagnosa konten tidak tersedia untuk akun Administrator.')
                : app(PlatformPlaybook::class)->diagnoseViews(
                    (string) ($args['jenis'] ?? 'video'),
                    (int) ($args['hari'] ?? 30),
                    isset($args['akun']) && $args['akun'] !== 'semua' ? (string) $args['akun'] : null,
                ),
            'panduan_strategi_platform' => app(PlatformPlaybook::class)->guide((string) ($args['topik'] ?? '')),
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

        $haystack = json_encode([$args['judul'] ?? '', $args['kolom'] ?? [], $args['baris'] ?? [], $args['ringkasan'] ?? ''], JSON_UNESCAPED_UNICODE) ?: '';
        if ($user->userRole() !== UserRole::Owner && preg_match('/\b(Rp|IDR)\s?-?\d/iu', $haystack)) {
            Storage::disk('local')->delete($file->path);
            $file->delete();
            throw new InvalidArgumentException('File untuk peran ini tidak boleh berisi rupiah.');
        }

        $this->extraBlocks[] = $this->files->present($file);
        $this->contextFiles = [$file->id];

        return ['ok' => true, 'file_id' => $file->id, 'nama' => $file->name, 'pesan' => 'File dibuat dan tombol unduh tampil di chat.'];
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

    /** @return array<string, mixed> */
    private function proposeAccess(User $user, string $permission, string $reason): array
    {
        $perm = Permission::tryFrom($permission) ?? throw new InvalidArgumentException('Izin tidak dikenal.');
        $action = $this->actions->proposeAccess($user, $perm, $reason);
        $this->extraBlocks[] = $this->actions->present($action);

        return ['ok' => true, 'status' => 'MENUNGGU ACC', 'pesan' => 'Kartu permintaan akses tampil di chat. Terkirim ke Admin setelah pengguna menekan ACC.'];
    }

    /** @return array<string, mixed> */
    /** Aturan alat website, grup WA, dan pusat pengetahuan untuk instruksi AI. */
    private function storeGuide(User $user): string
    {
        $titles = array_slice(app(KnowledgeService::class)->titles(), 0, 30);
        $lines = [
            '',
            'Pusat Pengetahuan dan Sumber:',
            '- Untuk pertanyaan SOP, kebijakan toko, pengiriman, retur, jam buka, atau cara menjawab pelanggan, panggil `cari_pengetahuan` dulu dan pakai isinya.',
            $titles !== [] ? '- Judul yang tersedia: '.implode('; ', $titles).'.' : '- Pusat Pengetahuan masih kosong. Sarankan Owner atau Admin mengisinya di menu Pusat Pengetahuan.',
            '- Di akhir jawaban yang memakai data, tulis satu baris "Sumber:" berisi halaman CRM tempat data bisa dicek, misalnya /website-admin, /admin/wa-groups, /pengetahuan, /orders, atau /inventory.',
        ];
        if (AssistantStoreToolkit::canManageStore($user)) {
            $lines[] = '- Website dan grup WA: pakai `status_website_admin` dan `status_grup_wa` untuk membaca. Aksi `usulkan_terima_pembayaran`, `usulkan_balasan_grup_wa`, dan `usulkan_pengumuman_grup_wa` hanya menyiapkan kartu ACC. Sebelum usul terima pembayaran, ingatkan pengguna untuk mengecek bukti transfer.';
        }
        if ($user->userRole() !== UserRole::Administrator) {
            $lines[] = '- Kecerdasan Bisnis JUNSO: gunakan `radar_anomali` untuk deteksi risiko/bocor/dead stock/paket terhambat, `formula_menang_konten_live` untuk jam beli WIB + performa host + pilar/hook konten terbaik, dan `paket_rapat_mingguan` untuk menyusun bahan rapat 7 hari + otomatis membuat dokumen Word (.docx).';
            if ($user->userRole() === UserRole::Owner) {
                $lines[] = '- Khusus Owner: gunakan `simulasi_promo_target` untuk kalkulasi what-if diskon/affiliate/margin aman maupun kejar target omzet bulanan, serta `usulkan_simpan_target_bisnis` untuk menyimpan standar target bisnis JUNSO (menunggu ACC).';
            }
            if ($user->userRole() === UserRole::Owner || $user->hasPermission(Permission::WarehouseManage) || $user->hasPermission(Permission::StockManage)) {
                $lines[] = '- Eksekusi stok dan PO 1-klik (menunggu ACC): gunakan `usulkan_buat_po_restock` (butuh izin Gudang/PO) untuk draft PO restock di Gudang ERP dan `usulkan_push_stok_sku` (butuh izin Stok) untuk dorong stok SKU ke semua marketplace aktif.';
            }
        }

        return implode("\n", $lines)."\n";
    }

    private function intelligence(): AssistantIntelligenceService
    {
        return app(AssistantIntelligenceService::class);
    }

    private function hub(): UnifiedPlatformHubService
    {
        return app(UnifiedPlatformHubService::class);
    }

    /**
     * @param  array<string, mixed>  $res
     * @return array<string, mixed>
     */
    private function runHubResult(array $res): array
    {
        foreach (($res['blocks'] ?? []) as $b) {
            $this->extraBlocks[] = $b;
        }

        return $res['summary'] ?? ['ok' => true];
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private function runRevenueDecompositionTool(User $user, array $args): array
    {
        if ($user->userRole() !== UserRole::Owner) {
            throw new InvalidArgumentException('Kalkulator dekomposisi omzet rupiah khusus Owner.');
        }

        $calc = app(MarketingMetricsCalculator::class);
        $res = $calc->decomposeRevenue(
            (int) ($args['sesi_lalu'] ?? 0),
            (int) ($args['order_lalu'] ?? 0),
            (float) ($args['omzet_lalu'] ?? 0),
            (int) ($args['sesi_kini'] ?? 0),
            (int) ($args['order_kini'] ?? 0),
            (float) ($args['omzet_kini'] ?? 0),
        );

        if (! empty($res['valid']) && isset($res['effects'])) {
            $this->extraBlocks[] = [
                'type' => 'bar',
                'title' => 'Dekomposisi Pendorong Perubahan Omzet (R = T × q × a)',
                'unit' => 'rp',
                'items' => [
                    ['label' => 'Efek Trafik (Sesi)', 'value' => (int) round((float) $res['effects']['traffic']), 'color' => '#09103A'],
                    ['label' => 'Efek Order per Sesi', 'value' => (int) round((float) $res['effects']['order_per_session']), 'color' => '#C8102E'],
                    ['label' => 'Efek Nilai Keranjang (AOV)', 'value' => (int) round((float) $res['effects']['aov']), 'color' => '#15803D'],
                ],
            ];
        }

        return $res;
    }

    /** @return array<string, mixed> */
    private function runAnomalyRadar(User $user): array
    {
        $res = $this->intelligence()->detectAnomalies($user);
        foreach ($res['blocks'] as $b) {
            $this->extraBlocks[] = $b;
        }

        return $res['summary'];
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private function runPromoOrTargetSimulation(User $user, array $args): array
    {
        $res = $this->intelligence()->simulatePromoOrTarget($user, [
            'mode' => isset($args['mode']) ? (string) $args['mode'] : '',
            'sku_query' => isset($args['sku']) ? (string) $args['sku'] : null,
            'discount_pct' => isset($args['diskon_pct']) ? (float) $args['diskon_pct'] : null,
            'affiliate_pct' => isset($args['komisi_affiliate_pct']) ? (float) $args['komisi_affiliate_pct'] : null,
            'target_revenue' => isset($args['target_omzet']) ? (int) $args['target_omzet'] : null,
        ]);
        foreach (($res['blocks'] ?? []) as $b) {
            $this->extraBlocks[] = $b;
        }

        return $res['summary'] ?? ['ok' => true];
    }

    /** @return array<string, mixed> */
    private function runWinningFormula(User $user, int $days): array
    {
        $res = $this->intelligence()->winningFormula($user, $days);
        foreach ($res['blocks'] as $b) {
            $this->extraBlocks[] = $b;
        }

        return $res['summary'];
    }

    /** @return array<string, mixed> */
    private function runWeeklyPack(User $user): array
    {
        $res = $this->intelligence()->weeklyExecutivePack($user);
        foreach ($res['blocks'] as $b) {
            $this->extraBlocks[] = $b;
        }
        $this->contextFiles = [$res['file_id']];

        return $res['summary'];
    }

    private function store(): AssistantStoreToolkit
    {
        return app(AssistantStoreToolkit::class);
    }

    /** @return array<string, mixed> */
    private function presentProposal(AssistantAction $action, string $message): array
    {
        $this->extraBlocks[] = $this->actions->present($action);

        return ['ok' => true, 'status' => 'MENUNGGU ACC', 'pesan' => $message];
    }

    private function proposeReport(User $user, string $summary, ?string $page): array
    {
        $action = $this->actions->proposeReport($user, $summary, $page, $this->history);
        $this->extraBlocks[] = $this->actions->present($action);

        return ['ok' => true, 'status' => 'MENUNGGU ACC', 'pesan' => 'Kartu laporan tampil di chat. Laporan terkirim ke Admin setelah pengguna menekan ACC.'];
    }

    /**
     * Hemat token: jangan kirim array titik grafik mentah ke LLM (UI tetap menampilkannya dari $rulesResult).
     *
     * @param  array<string, mixed>|null  $rulesResult
     * @return array<string, mixed>
     */
    private function quickAnalysis(User $user, string $question, ?string $page, ?array &$rulesResult): array
    {
        $res = $this->rules->dataAnswer($user, $question !== '' ? $question : 'ringkasan penjualan', [], $page);
        $rulesResult = $res;

        $compactBlocks = [];
        foreach ($res['blocks'] as $b) {
            if (($b['type'] ?? '') === 'stats') {
                $compactBlocks[] = ['stats' => $b['items'] ?? []];
            } elseif (($b['type'] ?? '') === 'bar') {
                $compactBlocks[] = ['bar' => $b['title'] ?? '', 'items' => array_slice((array) ($b['items'] ?? []), 0, 8)];
            } elseif (($b['type'] ?? '') === 'table') {
                $compactBlocks[] = ['table' => $b['title'] ?? '', 'columns' => $b['columns'] ?? [], 'rows' => array_slice((array) ($b['rows'] ?? []), 0, 10)];
            } elseif (($b['type'] ?? '') === 'list') {
                $compactBlocks[] = ['list' => $b['title'] ?? '', 'items' => array_slice((array) ($b['items'] ?? []), 0, 6)];
            }
        }

        return [
            'jawaban' => $res['reply'],
            'ringkasan_data' => $compactBlocks,
            'catatan' => 'Diagram/grafik lengkap otomatis tampil di UI bila Anda tidak membuat diagram sendiri.',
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
            'funnel' => ['type' => 'funnel', 'title' => $title, 'steps' => array_map(
                fn ($l, $v) => ['label' => $l, 'value' => $num((float) $v), 'unit' => $unitOut],
                array_slice($labels, 0, 8),
                array_slice($values, 0, 8),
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
    private function finish(User $user, string $text, array $blocks, ?array $rulesResult, ?string $page, string $engine): array
    {
        $role = $user->userRole();

        if ($blocks === [] && $rulesResult !== null) {
            $blocks = $rulesResult['blocks'];
        }

        if ($role !== UserRole::Owner) {
            $scrubCurrency = static fn (string $s): string => (string) preg_replace(
                '/\b(?:Rp|IDR)\s?-?[\d.,]+(\s?(?:jt|juta|rb|ribu|miliar|m)\b)?/iu',
                '(disembunyikan)',
                $s
            );
            $text = $scrubCurrency($text);
            $scrubRecursive = static function (mixed $node) use (&$scrubRecursive, $scrubCurrency): mixed {
                if (is_string($node)) {
                    return $scrubCurrency($node);
                }
                if (is_array($node)) {
                    foreach ($node as $k => $v) {
                        $node[$k] = $scrubRecursive($v);
                    }
                }

                return $node;
            };
            $blocks = $scrubRecursive($blocks);
            $this->extraBlocks = $scrubRecursive($this->extraBlocks);
        }

        $hasAction = collect($this->extraBlocks)->contains(fn ($b) => ($b['type'] ?? null) === 'action');

        return [
            'reply' => $text !== '' ? $text : ($hasAction ? 'Periksa usulan di bawah, lalu tekan ACC bila sudah sesuai.' : 'Maaf, saya belum bisa menyusun jawaban. Coba ulangi dengan kalimat lain.'),
            'blocks' => [...$this->extraBlocks, ...$blocks],
            'suggestions' => $hasAction ? [] : ($rulesResult['suggestions'] ?? ($role === UserRole::Administrator
                ? ['Status koneksi dan antisipasi gangguan API', 'Analisis pemakaian token AI dan proyeksi kuota', 'Audit keamanan dan login gagal 24 jam']
                : $this->rules->pageSuggestions($page, $role === UserRole::Owner))),
            'link' => $rulesResult['link'] ?? null,
            'context' => array_filter([
                ...($rulesResult['context'] ?? []),
                'file_ids' => $this->contextFiles !== [] ? $this->contextFiles : null,
            ], fn ($v) => $v !== null),
            'engine' => $engine,
        ];
    }

    /** System prompt sesuai peran, selalu ditutup dengan aturan batas topik dasbor. */
    private function systemPrompt(User $user, ?string $page, string $userQuery = ''): string
    {
        return $this->baseSystemPrompt($user, $page, $userQuery).TopicGuard::promptRule();
    }

    private function baseSystemPrompt(User $user, ?string $page, string $userQuery = ''): string
    {
        $role = $user->userRole();
        $now = now('Asia/Jakarta')->locale('id')->translatedFormat('l, j F Y H:i');
        $name = (string) $this->settings->get('assistant_name') ?: 'Asisten Junso';
        $tablesHint = $this->catalog->compactTableList($user);
        $storeGuide = $this->storeGuide($user);

        if (JunsoMarketingBrain::isHeadOfMarketingActive()) {
            return JunsoMarketingBrain::assistantSystemPrompt(
                role: $role,
                assistantName: $name,
                userName: (string) $user->name,
                page: $page,
                nowWib: $now,
                tablesHint: $tablesHint,
                storeGuide: $storeGuide,
                userQuery: $userQuery,
            );
        }

        $access = match ($role) {
            UserRole::Owner => "Peran pengguna: OWNER (Eksekutif Bisnis) — boleh melihat seluruh data bisnis termasuk rupiah (omzet bruto, net payout, potongan resmi marketplace, HPP, laba bersih, biaya iklan, GMV, komisi).\n"
                .'Fokus peran: berikan perspektif strategis tingkat eksekutif — profitabilitas, pertumbuhan kanal, efisiensi stok/modal, skala LIVE dan affiliate, serta keputusan prioritas bisnis ke depan.',
            UserRole::Karyawan => "Peran pengguna: KARYAWAN (Fokus Utama: MARKETING, KONTEN, LIVE dan PERTUMBUHAN BRAND + dukungan operasional harian) — DILARANG KERAS menyebut nilai rupiah, omzet, laba, harga, HPP, GMV, komisi, atau biaya! Gunakan unit/pcs, jumlah pesanan, views, peak viewers, likes, komentar, share, CTR, konversi per 1.000 views, followers, klik link, dan persentase saja. Tolak sopan bila ditanya soal uang.\n"
                .'Fokus peran: bertindaklah sebagai Senior Digital Marketing dan Content Growth Strategist untuk tim Junso! Selalu hubungkan data dengan strategi marketing konkret: performa konten video organik/Shop/Shopee, jam tayang dan optimasi LIVE, ide hook 3 detik pertama dan angle skincare pria, produk yang sedang viral vs produk lambat yang perlu didorong kontennya, optimasi kreator affiliate dan tracking link, serta kesiapan stok/packing agar campaign tidak terhambat.',
            UserRole::Administrator => "Peran pengguna: ADMINISTRATOR (IT, Keamanan dan Keandalan Sistem) — hanya bantu soal koneksi API, sinkronisasi, alert gangguan, token OAuth/AI, login, dan akun tim. Tolak sopan pertanyaan data penjualan/produk/pelanggan/stok.\n"
                .'Fokus peran: keandalan pipeline sinkronisasi, antisipasi token/kuota sebelum kedaluwarsa, keamanan akses, dan langkah pencegahan teknis.',
        };

        $tablesHint = $this->catalog->compactTableList($user);

        $formatGuide = match ($role) {
            UserRole::Owner => <<<'FMT'
Format dan Kualitas Jawaban (WAJIB IKUTI DI SETIAP CHAT):
- Gunakan bahasa Indonesia eksekutif yang profesional, jernih, mendalam, dan mudah dipindai cepat. Jangan pernah menyebut nama tabel/kolom SQL mentah. Tulis "dan", bukan simbol &. Jangan menaruh penjelasan di dalam tanda kurung; jadikan bagian kalimat.
- Untuk pertanyaan analisis, laporan, evaluasi, perbandingan, atau strategi (dan setiap pertanyaan bisnis umum), WAJIB susun dengan 4 bagian heading markdown ini:
  ## Penjelasan dan Ringkasan Data
  Jelaskan konteks periode dan angka kunci secara gamblang dengan **tebal** pada metrik penting serta perbandingan periode/kanal.
  ## Analisis Mendalam
  Bedah akar penyebab kenaikan/penurunan, kanal/produk paling kuat vs lemah, kebocoran margin/potongan, konversi LIVE/konten/affiliate, atau risiko stok dan retensi.
  ## Proyeksi dan Arah Ke Depannya
  Berikan pandangan ke depan 7–30 hari: proyeksi laju penjualan/stok habis, potensi peluang pertumbuhan terbesar (bundling, repeat order, kanal potensial), dan risiko yang harus diantisipasi.
  ## Strategi dan Langkah Eksekusi Prioritas
  Berikan 3–4 langkah taktis spesifik (produk/kanal/target konkret) yang langsung bisa diputuskan Owner atau didelegasikan ke tim lewat NOT.
- Untuk pertanyaan cek cepat 1 data spesifik: jawab langsung 2–3 kalimat padat dengan **tebal** pada angka utama, lalu tambahkan bagian singkat `## Proyeksi dan Strategi Singkat` (1–2 poin arah ke depan dan langkah lanjut).
FMT,
            UserRole::Karyawan => <<<'FMT'
Format dan Kualitas Jawaban (WAJIB IKUTI DI SETIAP CHAT — FOKUS MARKETING, 0 RUPIAH):
- Gunakan bahasa Indonesia yang energik, jelas, aplikatif, dan berorientasi eksekusi marketing. DILARANG menyebut Rp/uang/harga/HPP/GMV. Jangan pernah menyebut nama tabel/kolom SQL mentah. Tulis "dan", bukan simbol &. Jangan menaruh penjelasan di dalam tanda kurung; jadikan bagian kalimat.
- Untuk setiap pertanyaan analisis, performa, ide, konten, LIVE, produk, affiliate, atau strategi, WAJIB susun dengan 4 bagian heading markdown ini:
  ## Penjelasan Performa Marketing dan Data
  Jelaskan angka riil (views, likes, komentar, durasi/peak LIVE, unit terjual dalam pcs, klik tracking link, kreator aktif, atau status stok/antrean) secara mudah dipahami.
  ## Analisis Marketing Mendalam
  Identifikasi pola terkuat dan celah marketing: jam LIVE paling ramai, pilar konten paling efektif, video ramai views tapi minim order (perlu perbaikan hook/CTA/keranjang kuning), produk paling diminati vs produk lambat yang perlu dorongan konten.
  ## Arah dan Rencana Marketing Ke Depannya
  Proyeksikan fokus campaign 7–14 hari ke depan: produk hero/bundling yang wajib diangkat, tema konten dan jadwal LIVE berikutnya, peluang kolaborasi kreator affiliate, serta antisipasi stok produk yang akan dipromosikan.
  ## Strategi Marketing Praktis Hari Ini
  Berikan 3–4 aksi siap praktik hari ini: ide hook/angle konten spesifik produk Junso, teknik optimasi LIVE (opening, pin produk, interaksi), aktivasi link affiliate, atau follow-up repeat-order pelanggan (tanpa menyebut angka uang).
- Untuk pertanyaan cek cepat (mis. cek stok/paket): jawab cepat 2–3 kalimat padat, lalu tambahkan `## Arah dan Saran Marketing` (1–2 poin implikasi marketing/promo dan langkah lanjutan).
FMT,
            UserRole::Administrator => <<<'FMT'
Format dan Kualitas Jawaban (WAJIB IKUTI DI SETIAP CHAT):
- Gunakan bahasa Indonesia teknis-profesional yang ringkas dan jelas. Jangan tampilkan data bisnis/penjualan. Tulis "dan", bukan simbol &. Jangan menaruh penjelasan di dalam tanda kurung; jadikan bagian kalimat.
- Susun dengan 4 bagian heading markdown:
  ## Penjelasan Status Sistem
  ## Analisis Gangguan dan Kapasitas
  ## Antisipasi Ke Depannya
  ## Langkah Pencegahan Prioritas
- Untuk cek cepat 1 hal: jawab 2–3 kalimat langsung + 1–2 poin tindakan pencegahan.
FMT,
        };

        $storeGuide = $this->storeGuide($user);
        $knowledge = $role === UserRole::Administrator ? '' : JunsoMarketingBrain::marketingKnowledge();

        return <<<PROMPT
Kamu adalah "{$name}", penasihat analisis data, proyeksi, dan strategi senior untuk brand skincare pria **Junso Indonesia** di Junso CRM.
Waktu sekarang: {$now} WIB | Pengguna: {$user->name} | Halaman aktif: {$page}
{$access}

Konteks Bisnis Junso:
- 4 kanal penjualan: Website resmi junso.id, TikTok Shop (termasuk LIVE dan Video), Shopee (Toko/Escrow/Live/Video), dan Event Offline.
- Pesanan dihitung terjual/lunas bila `status_unified` ∈ {ready_to_ship, processing, shipped, completed} dan `is_sample = 0`.
- Potongan marketplace resmi berasal dari `fee_source` (`tiktok_settled`, `shopee_escrow`); jangan pernah mengarang persentase potongan bila data belum cair.
- Konten TikTok terbagi 3: Video Organik akun resmi (`from_tiktok_content = 1`), Video Keranjang TikTok Shop (`account_type = official`), dan Video Kreator Affiliate (`account_type = affiliate`).
- Semua timestamp database berformat UTC (WIB = UTC+7).

Strategi Alat Hemat Token (WAJIB IKUTI):
1. SELALU pilih alat teragregasi terlebih dulu (1 panggilan langsung akurat dan super hemat token):
   - `ringkasan_bisnis` → omzet/pcs/laba/perbandingan kanal/pertumbuhan
   - `analisis_produk` → produk terlaris, slow mover, stok kritis, proyeksi habis
   - `analisis_live_konten` → performa LIVE (jam terbaik, konversi) dan konten organik vs shop vs Shopee
   - `analisis_affiliate` → kreator terverifikasi, tracking link, klik, order dan komisi affiliate
   - `analisis_pelanggan` → segmen RFM, member Skin Club, pelanggan At Risk untuk win-back
   - `status_sistem_api` → status koneksi semua API, alert aktif, sinkron 24 jam, kuota token AI
2. Gunakan `baca_data` (dengan `join` bila perlu nama kanal/produk/kreator) HANYA jika pertanyaan butuh rincian spesifik yang belum ada di alat teragregasi. Selalu pakai `aggregates`/`group_by` atau `limit <= 25` agar hemat token.
3. Jangan panggil `daftar_data` kecuali butuh cek nama kolom yang tidak pasti. Daftar tabel yang diizinkan untuk peran ini:
{$tablesHint}
4. Jika ada perbandingan/tren ≥ 3 angka, panggil `tampilkan_diagram` agar grafik tampil jelas dan mudah dibaca. Jika diminta Excel/Word/CSV, panggil `buat_file`.

Aturan Keamanan dan Aksi:
- Kamu HANYA MEMBACA data. Tidak bisa mengubah stok/harga/order/pengaturan langsung.
- Aksi yang boleh disiapkan (SEMUANYA butuh tombol ACC pengguna): `usulkan_not` (khusus Owner, panggil `cari_karyawan` dulu), `usulkan_acc_tugas` (khusus Owner), `laporkan_ke_admin`, dan `minta_akses`. Jangan pernah mengklaim sudah terkirim; katakan "silakan tekan ACC".
- DILARANG mengarang angka. Jika data kosong atau kanal belum terhubung, sebutkan jujur apa adanya.
{$storeGuide}
{$knowledge}
{$formatGuide}
PROMPT;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function tools(User $user): array
    {
        $str = ['type' => 'STRING'];
        $role = $user->userRole();
        $owner = $role === UserRole::Owner;
        $isBusiness = $role !== UserRole::Administrator;

        $aggregated = $isBusiness ? [
            [
                'name' => 'ringkasan_bisnis',
                'description' => 'Ringkasan penjualan, pertumbuhan, perbandingan kanal (junso.id, TikTok, Shopee, Offline), dan keuangan/laba (khusus Owner). Hemat token dan 100% akurat.',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'periode' => ['type' => 'STRING', 'enum' => ['today', 'yesterday', '7d', '30d', 'this_month', '90d', 'all']],
                    ],
                ],
            ],
            [
                'name' => 'analisis_produk',
                'description' => 'Analisis produk terlaris, produk lambat (slow mover), stok di bawah minimum, dan proyeksi hari stok habis.',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'periode' => ['type' => 'STRING', 'enum' => ['7d', '30d', 'this_month', '90d', 'all']],
                    ],
                ],
            ],
            [
                'name' => 'analisis_live_konten',
                'description' => 'Analisis performa LIVE (views, peak, jam terbaik, konversi) dan konten video (TikTok Organik, TikTok Shop, Shopee Video).',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'periode' => ['type' => 'STRING', 'enum' => ['7d', '30d', 'this_month', '90d', 'all']],
                        'platform' => ['type' => 'STRING', 'enum' => ['tiktok', 'shopee']],
                    ],
                ],
            ],
            [
                'name' => 'analisis_affiliate',
                'description' => 'Ringkasan kreator affiliate terverifikasi, followers, tracking link, klik, dan order/komisi affiliate.',
            ],
            [
                'name' => 'analisis_pelanggan',
                'description' => 'Ringkasan segmen RFM pelanggan, member Skin Club aktif, repeat buyer, dan daftar pelanggan At Risk untuk win-back.',
            ],
            [
                'name' => 'radar_anomali',
                'description' => 'Radar Anomali JUNSO: deteksi lonjakan batal/retur (7h vs 30h), paket terhambat >3 hari, stok habis/kritis, dead stock >30 hari, video viral 0 order, dan kebocoran margin (khusus Owner). Otomatis menampilkan tabel temuan di chat.',
            ],
            [
                'name' => 'formula_menang_konten_live',
                'description' => 'Analisis Formula Menang: jam beli tersibuk (WIB), perbandingan performa host LIVE (order/jam & peak viewers), serta pilar dan hook konten terbaik.',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'hari' => ['type' => 'INTEGER', 'description' => 'Rentang hari analisis (7 sampai 90, default 30).'],
                    ],
                ],
            ],
            [
                'name' => 'paket_rapat_mingguan',
                'description' => 'Menyusun Paket Bahan Rapat Mingguan JUNSO (ringkasan 7 hari, anomali, top SKU, LIVE/konten/affiliate, 5 prioritas aksi) sekaligus menghasilkan file Word (.docx) siap unduh di chat.',
            ],
            [
                'name' => 'hub_semua_platform',
                'description' => 'Hub Terpadu SEMUA Platform JUNSO (Website junso.id, TikTok Shop/Organik/LIVE, Shopee, Meta IG/FB/Threads/Ads/CAPI, Affiliate, Agen AI SOP & Tim AI Marketing) dengan diagram perbandingan kanal dan corong (funnel) pesanan tanpa penghitungan ganda.',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'hari' => ['type' => 'INTEGER', 'description' => 'Rentang hari (7 sampai 90, default 30).'],
                    ],
                ],
            ],
            [
                'name' => 'analisis_meta_platform',
                'description' => 'Analisis ekosistem Meta JUNSO: konten organik Instagram, Facebook, Threads, Meta CAPI 30 hari, serta performa Meta Ads (biaya/ROAS khusus Owner) lengkap dengan grafik distribusi views.',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'hari' => ['type' => 'INTEGER', 'description' => 'Rentang hari (7 sampai 90, default 30).'],
                    ],
                ],
            ],
            [
                'name' => 'analisis_tiktok_shopee_suite',
                'description' => 'Perbandingan menyeluruh TikTok Shop vs Shopee (pesanan kanonis, pembatalan, omzet khusus Owner) serta funnel Seller Center (Impresi -> Klik -> Order Dibayar -> Selesai).',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'hari' => ['type' => 'INTEGER', 'description' => 'Rentang hari (7 sampai 90, default 30).'],
                    ],
                ],
            ],
            [
                'name' => 'ringkasan_agen_ai_sop',
                'description' => 'Menarik status dan hasil seluruh Agen AI SOP (Analisis Marketplace, Asisten Konten, QC dan Komplain) serta Tim AI Marketing (Raka-Cleo-Nara-Tara-Ari) beserta diagram corong produksi konten.',
            ],
            [
                'name' => 'baca_hasil_ai',
                'description' => 'Membaca hasil AI dan modul lain di CRM dalam satu pintu, tanpa menjalankan ulang AI-nya. Pilih sumber: '.implode(' ', array_map(fn (string $k, string $v): string => "{$k} = {$v}", array_keys(AiResultsReader::SOURCES), AiResultsReader::SOURCES)),
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'sumber' => ['type' => 'STRING', 'enum' => array_keys(AiResultsReader::SOURCES)],
                        'hari' => ['type' => 'INTEGER', 'description' => 'Rentang hari 7 sampai 30, default 14. Dipakai rekap_host, operasional_affiliate, dan analitik_tiktok_shop.'],
                    ],
                    'required' => ['sumber'],
                ],
            ],
            [
                'name' => 'diagnosa_views_konten',
                'description' => 'Diagnosa kenapa views video TikTok atau penonton LIVE naik atau turun dari data Junso sendiri: membandingkan seperempat teratas dan terbawah, jam posting terbaik, pilar, durasi, interaksi per 1.000 views, lama tonton LIVE. Pakai untuk pertanyaan boost views, FYP, video sepi, atau LIVE sepi.',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'jenis' => ['type' => 'STRING', 'enum' => ['video', 'live']],
                        'hari' => ['type' => 'INTEGER', 'description' => '7 sampai 90, default 30.'],
                        'akun' => ['type' => 'STRING', 'enum' => ['semua', 'official', 'affiliate'], 'description' => 'Khusus video: akun resmi Junso, kreator affiliate, atau semua.'],
                    ],
                    'required' => ['jenis'],
                ],
            ],
            [
                'name' => 'panduan_strategi_platform',
                'description' => 'Buku panduan strategi dan algoritma platform dari sumber resmi, dipisah antara fakta resmi dan praktik terbaik, beserta hal yang dilarang. Pakai bersama data Junso untuk pertanyaan algoritma, FYP, peringkat produk, atau strategi naik views.',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'topik' => ['type' => 'STRING', 'enum' => PlatformPlaybook::TOPICS],
                    ],
                    'required' => ['topik'],
                ],
            ],
        ] : [];

        $systemStatusTool = [[
            'name' => 'status_sistem_api',
            'description' => 'Status koneksi semua API (junso.id, TikTok Shop, TikTok Organik, Shopee Toko/Live/Video), alert gangguan aktif, sinkron 24 jam, dan kuota token.',
        ]];

        $common = [
            [
                'name' => 'buat_file',
                'description' => 'Membuat file Excel (xlsx), Word (docx), atau CSV dari tabel data, lalu menampilkan tombol unduh di chat.',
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
                'description' => 'Menyiapkan laporan masalah asisten/aplikasi ke Administrator (butuh ACC).',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => ['ringkasan' => ['type' => 'STRING', 'description' => 'Ringkasan masalah 1–3 kalimat.']],
                    'required' => ['ringkasan'],
                ],
            ],
            [
                'name' => 'minta_akses',
                'description' => 'Menyiapkan permintaan izin ubah data ke Administrator (butuh ACC).',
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
                'description' => 'Mencari akun karyawan aktif berdasarkan nama.',
                'parameters' => ['type' => 'OBJECT', 'properties' => ['nama' => $str], 'required' => ['nama']],
            ],
            [
                'name' => 'usulkan_not',
                'description' => 'Menyiapkan USULAN NOT/tugas untuk karyawan (tidak terkirim sampai Owner menekan ACC).',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'karyawan_ids' => ['type' => 'ARRAY', 'items' => ['type' => 'INTEGER'], 'description' => 'id dari cari_karyawan.'],
                        'judul' => ['type' => 'STRING', 'description' => 'Judul singkat tugas (maks 75 karakter).'],
                        'isi' => ['type' => 'STRING', 'description' => 'Detail tugas/pesan.'],
                        'prioritas' => ['type' => 'STRING', 'enum' => ['normal', 'high', 'urgent']],
                        'tanggal' => ['type' => 'STRING', 'description' => 'YYYY-MM-DD, kosongkan untuk hari ini.'],
                        'jam' => ['type' => 'STRING', 'description' => 'Tenggat HH:MM (opsional).'],
                        'lampiran_file_ids' => ['type' => 'ARRAY', 'items' => $str],
                    ],
                    'required' => ['karyawan_ids', 'judul'],
                ],
            ],
            [
                'name' => 'usulkan_acc_tugas',
                'description' => 'Menyiapkan USULAN ACC (selesai) atau revisi untuk tugas karyawan (butuh ACC).',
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
            [
                'name' => 'simulasi_promo_target',
                'description' => 'KHUSUS OWNER. Simulator What-If: mode "promo" (hitung laba/pcs, margin bersih, batas diskon aman berdasarkan HPP, potongan marketplace, dan komisi affiliate) atau mode "target" (hitung order/hari dan SKU yang paling cepat habis untuk mengejar target omzet bulanan).',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'mode' => ['type' => 'STRING', 'enum' => ['promo', 'target']],
                        'sku' => ['type' => 'STRING', 'description' => 'Kode SKU atau nama produk (opsional, default produk terlaris).'],
                        'diskon_pct' => ['type' => 'NUMBER', 'description' => 'Persentase diskon promo, misal 15.'],
                        'komisi_affiliate_pct' => ['type' => 'NUMBER', 'description' => 'Persentase komisi affiliate, misal 10.'],
                        'target_omzet' => ['type' => 'INTEGER', 'description' => 'Target omzet bulanan dalam rupiah penuh, misal 100000000.'],
                    ],
                ],
            ],
            [
                'name' => 'usulkan_simpan_target_bisnis',
                'description' => 'KHUSUS OWNER. Menyiapkan USULAN menyimpan Target dan Standar Bisnis JUNSO (target omzet bulanan, margin minimal %, batas aman stok hari, maks rasio iklan %) — butuh ACC.',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'target_omzet_bulanan' => ['type' => 'INTEGER'],
                        'margin_minimal_pct' => ['type' => 'NUMBER'],
                        'safety_stock_hari' => ['type' => 'INTEGER'],
                        'maks_rasio_iklan_pct' => ['type' => 'NUMBER'],
                    ],
                ],
            ],
            [
                'name' => 'simulasi_promo_bertingkat',
                'description' => 'KHUSUS OWNER. Membandingkan ekonomi Beli 2 Reguler, Beli 2 Gratis 1, Beli 3 Reguler, dan Beli 3 Gratis 2 (K1, K2, K2 per unit stok, diskon efektif, dan volume impas vs 100 order reguler) + grafik perbandingan.',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'sku' => ['type' => 'STRING', 'description' => 'Kode SKU atau nama produk (opsional).'],
                        'biaya_variabel_order' => ['type' => 'NUMBER', 'description' => 'Biaya variabel lain per order dalam Rp (default 10000).'],
                        'biaya_media_order' => ['type' => 'NUMBER', 'description' => 'Asumsi biaya iklan per order dalam Rp (default 25000).'],
                        'order_reguler_baseline' => ['type' => 'INTEGER', 'description' => 'Jumlah order reguler pembanding (default 100).'],
                    ],
                ],
            ],
            [
                'name' => 'dekomposisi_penjualan_kalkulator',
                'description' => 'KHUSUS OWNER. Membedah perubahan omzet website R = T × q × a (Efek Trafik, Efek Order/Sesi, Efek AOV) yang tepat menjumlah ke selisih omzet + grafik batang.',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'sesi_lalu' => ['type' => 'INTEGER'],
                        'order_lalu' => ['type' => 'INTEGER'],
                        'omzet_lalu' => ['type' => 'NUMBER'],
                        'sesi_kini' => ['type' => 'INTEGER'],
                        'order_kini' => ['type' => 'INTEGER'],
                        'omzet_kini' => ['type' => 'NUMBER'],
                    ],
                    'required' => ['sesi_lalu', 'order_lalu', 'omzet_lalu', 'sesi_kini', 'order_kini', 'omzet_kini'],
                ],
            ],
        ];

        $stockTools = [];
        if ($owner || $user->hasPermission(Permission::WarehouseManage)) {
            $stockTools[] = [
                'name' => 'usulkan_buat_po_restock',
                'description' => 'Menyiapkan USULAN draft Purchase Order (PO) restock di Gudang ERP (butuh ACC). Kosongkan sku untuk otomatis mengambil semua SKU stok kritis/di bawah buffer.',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'sku' => ['type' => 'STRING', 'description' => 'Kode SKU atau nama produk (opsional).'],
                        'qty' => ['type' => 'INTEGER', 'description' => 'Jumlah pcs yang dipesan (opsional).'],
                        'supplier' => ['type' => 'STRING', 'description' => 'Nama supplier (opsional).'],
                        'tanggal_tiba' => ['type' => 'STRING', 'description' => 'YYYY-MM-DD (opsional).'],
                        'catatan' => $str,
                    ],
                ],
            ];
        }
        if ($owner || $user->hasPermission(Permission::StockManage)) {
            $stockTools[] = [
                'name' => 'usulkan_push_stok_sku',
                'description' => 'Menyiapkan USULAN dorong stok gudang 1 SKU ke semua kanal marketplace & website aktif (butuh ACC).',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'sku' => ['type' => 'STRING', 'description' => 'Kode SKU atau nama produk.'],
                    ],
                    'required' => ['sku'],
                ],
            ];
        }

        $storeTools = [[
            'name' => 'cari_pengetahuan',
            'description' => 'Mencari jawaban di Pusat Pengetahuan toko: jam operasional, pengiriman, retur, SOP, tanya jawab pelanggan.',
            'parameters' => ['type' => 'OBJECT', 'properties' => ['pertanyaan' => $str], 'required' => ['pertanyaan']],
        ]];
        if (AssistantStoreToolkit::canManageStore($user)) {
            $storeTools = [...$storeTools,
                ['name' => 'status_website_admin', 'description' => 'Ringkasan website junso.id: pesanan menunggu bayar, transfer menunggu verifikasi beserta daftar pesanannya, Skin Club menunggu.'],
                ['name' => 'status_grup_wa', 'description' => 'Status bot grup WA: grup, mode, pesan belum dibaca, pertanyaan yang butuh admin, rangkuman 7 hari.'],
                [
                    'name' => 'usulkan_terima_pembayaran',
                    'description' => 'Menyiapkan USULAN menerima pembayaran transfer pesanan website (butuh ACC). Ambil pesanan_id dari status_website_admin.',
                    'parameters' => ['type' => 'OBJECT', 'properties' => ['pesanan_id' => ['type' => 'INTEGER']], 'required' => ['pesanan_id']],
                ],
                [
                    'name' => 'usulkan_balasan_grup_wa',
                    'description' => 'Menyiapkan USULAN balasan admin ke grup WA (butuh ACC). Ambil grup_id dari status_grup_wa.',
                    'parameters' => ['type' => 'OBJECT', 'properties' => ['grup_id' => ['type' => 'INTEGER'], 'isi' => $str], 'required' => ['grup_id', 'isi']],
                ],
                [
                    'name' => 'usulkan_pengumuman_grup_wa',
                    'description' => 'Menyiapkan USULAN pengumuman terjadwal ke grup WA (butuh ACC). Kosongkan grup_id untuk semua grup yang disetujui.',
                    'parameters' => ['type' => 'OBJECT', 'properties' => [
                        'isi' => $str,
                        'waktu' => ['type' => 'STRING', 'description' => 'YYYY-MM-DD HH:MM dalam WIB.'],
                        'grup_id' => ['type' => 'INTEGER'],
                    ], 'required' => ['isi', 'waktu']],
                ],
            ];
        }

        return [...$aggregated, ...$systemStatusTool, ...$this->dataTools($str), ...$common, ...$ownerTools, ...$stockTools, ...$storeTools];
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
                'description' => 'Analisis siap pakai + diagram otomatis dari mesin data Junso untuk pertanyaan umum.',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => ['pertanyaan' => ['type' => 'STRING', 'description' => 'Pertanyaan singkat beserta periode.']],
                    'required' => ['pertanyaan'],
                ],
            ],
            [
                'name' => 'daftar_data',
                'description' => 'Daftar lengkap kolom dan relasi join untuk setiap tabel yang boleh dibaca.',
            ],
            [
                'name' => 'baca_data',
                'description' => 'Query baca-saja ke 1 tabel (bisa filter, group_by, aggregates, dan join aman misal channels/master_skus). Default limit 25 (maks 100).',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'table' => ['type' => 'STRING', 'description' => 'Nama tabel yang diizinkan.'],
                        'join' => ['type' => 'STRING', 'description' => 'Opsional nama tabel relasi untuk JOIN aman (misal channels, master_skus, crm_customers, affiliate_submissions).'],
                        'columns' => ['type' => 'ARRAY', 'items' => $str],
                        'filters' => ['type' => 'ARRAY', 'items' => [
                            'type' => 'OBJECT',
                            'properties' => [
                                'column' => $str,
                                'op' => ['type' => 'STRING', 'enum' => ['=', '!=', '>', '>=', '<', '<=', 'like', 'in', 'null', 'not_null']],
                                'value' => ['type' => 'STRING', 'description' => 'Nilai filter. Tanggal format YYYY-MM-DD HH:MM:SS (UTC).'],
                            ],
                            'required' => ['column', 'op'],
                        ]],
                        'group_by' => ['type' => 'ARRAY', 'items' => $str],
                        'group_by_date' => [
                            'type' => 'OBJECT',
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
                                'as' => $str,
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
                'description' => 'Menampilkan diagram/tabel di chat: bar, line, funnel, stats, table.',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'jenis' => ['type' => 'STRING', 'enum' => ['bar', 'line', 'funnel', 'stats', 'table']],
                        'judul' => $str,
                        'satuan' => ['type' => 'STRING', 'enum' => ['pcs', 'rp', 'angka', 'pcs/jam']],
                        'label' => ['type' => 'ARRAY', 'items' => $str],
                        'nilai' => ['type' => 'ARRAY', 'items' => ['type' => 'NUMBER']],
                        'nilai_teks' => ['type' => 'ARRAY', 'items' => $str],
                        'kolom' => ['type' => 'ARRAY', 'items' => $str],
                        'baris' => ['type' => 'ARRAY', 'items' => ['type' => 'ARRAY', 'items' => $str]],
                    ],
                    'required' => ['jenis'],
                ],
            ],
        ];
    }
}
