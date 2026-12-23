<?php

namespace App\Http\Controllers\Agents;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\AiSchedulePlan;
use App\Models\AiScheduleSlot;
use App\Models\ContentPlannerItem;
use App\Models\ContentPlannerVideo;
use App\Models\CrmSetting;
use App\Models\SocialBroadcast;
use App\Models\SocialPost;
use App\Models\User;
use App\Services\Agents\AiScheduleService;
use App\Services\Agents\PostingBellService;
use App\Services\ContentPlannerService;
use App\Services\Social\Broadcast\BroadcastMedia;
use App\Services\Social\GoogleSheetsSyncService;
use App\Services\Social\ScheduleSheetService;
use App\Services\Social\UploadLibraryService;
use App\Services\Social\UploadPageService;
use App\Services\Social\UploadRules;
use App\Services\Social\WeeklyContentReportService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

/**
 * Upload Konten: satu kali upload untuk Facebook, Instagram, Threads, dan TikTok, dengan format,
 * tanggal, jam, dan caption sendiri per platform. AI hanya membuat draf; setiap platform disetujui
 * Owner atau Karyawan berizin Buat jadwal konten, lalu mesin posting yang memposting.
 */
class UploadContentController extends Controller
{
    public const TZ = 'Asia/Jakarta';

    private const VIDEO_EXT = ['mp4', 'mov', 'webm'];

    private const IMAGE_EXT = ['jpg', 'jpeg', 'png', 'webp'];

    public function __construct(private readonly AiScheduleService $service) {}

    /** Upload Konten sudah pindah ke NOT, tab Upload Konten. Alamat lama tetap dibuka ke sana. */
    public function index(): RedirectResponse
    {
        return redirect()->route('tasks.index', ['mode' => 'upload']);
    }

    /**
     * Unggah bertahap per potongan kecil agar video sampai 200 MB tetap lolos batas unggah server.
     * Potongan harus berurutan. Setelah potongan terakhir, isi file dicek lalu disimpan.
     */
    public function chunk(Request $request): JsonResponse
    {
        $this->authorizeUpload($request->user());
        $data = $request->validate([
            'upload_id' => ['required', 'string', 'regex:/^[A-Za-z0-9]{16,40}$/'],
            'index' => ['required', 'integer', 'min:0', 'max:999'],
            'total' => ['required', 'integer', 'min:1', 'max:1000'],
            'name' => ['required', 'string', 'max:191'],
            'size' => ['required', 'integer', 'min:1', 'max:'.(UploadRules::VIDEO_MAX_MB * 1024 * 1024)],
            'chunk' => ['required', 'file', 'max:4096'],
        ]);

        $ext = strtolower(pathinfo($data['name'], PATHINFO_EXTENSION));
        $isVideo = in_array($ext, self::VIDEO_EXT, true);
        if (! $isVideo && ! in_array($ext, self::IMAGE_EXT, true)) {
            return response()->json(['message' => 'Jenis file tidak didukung. Pakai MP4, MOV, WebM, JPG, PNG, atau WebP.'], 422);
        }
        if (! $isVideo && $data['size'] > UploadRules::IMAGE_MAX_MB * 1024 * 1024) {
            return response()->json(['message' => 'Foto maksimal '.UploadRules::IMAGE_MAX_MB.' MB.'], 422);
        }

        $userId = (int) $request->user()->id;
        $key = "upload_chunk:{$userId}:{$data['upload_id']}";
        $part = "upload-tmp/{$userId}/{$data['upload_id']}.part";
        $expected = (int) Cache::get($key, 0);
        if ((int) $data['index'] !== $expected) {
            return response()->json(['message' => 'Urutan unggahan terputus. Unggah ulang file ini.'], 409);
        }

        $disk = Storage::disk('local');
        $bytes = (string) file_get_contents($request->file('chunk')->getRealPath());
        if ($expected === 0) {
            $disk->put($part, $bytes);
        } else {
            $handle = fopen($disk->path($part), 'ab');
            if ($handle === false) {
                return response()->json(['message' => 'File sementara tidak ditemukan. Unggah ulang.'], 409);
            }
            fwrite($handle, $bytes);
            fclose($handle);
        }
        clearstatcache();
        if (filesize($disk->path($part)) > $data['size']) {
            $disk->delete($part);
            Cache::forget($key);

            return response()->json(['message' => 'Ukuran file tidak cocok. Unggah ulang.'], 422);
        }

        if ((int) $data['index'] < (int) $data['total'] - 1) {
            Cache::put($key, $expected + 1, now()->addHours(3));

            return response()->json(['done' => false]);
        }

        Cache::forget($key);
        if (filesize($disk->path($part)) !== (int) $data['size'] || ! $this->looksValid($disk->path($part), $isVideo)) {
            $disk->delete($part);

            return response()->json(['message' => 'Isi file '.$data['name'].' tidak dikenali sebagai '.($isVideo ? 'video' : 'foto').'.'], 422);
        }

        $final = "social-uploads/{$userId}/".now()->format('Ym').'/'.Str::random(32).'.'.($ext === 'jpeg' ? 'jpg' : $ext);
        $disk->move($part, $final);

        return response()->json(['done' => true, 'path' => $final, 'type' => $isVideo ? 'video' : 'image']);
    }

    public function draft(Request $request, BroadcastMedia $media, ContentPlannerService $planner): RedirectResponse
    {
        $this->authorizeEdit($request->user());
        $user = $request->user();
        $data = $request->validate([
            'kind' => ['required', Rule::in(UploadRules::KINDS)],
            'title' => ['required', 'string', 'max:200'],
            'notes' => ['nullable', 'string', 'max:500'],
            'start_date' => ['required', 'date_format:Y-m-d'],
            'platforms' => ['required', 'array', 'min:1'],
            'platforms.*' => [Rule::in(SocialPost::PLATFORMS)],
            'formats' => ['nullable', 'array'],
            'formats.*' => ['string', 'max:12'],
            'media' => ['nullable', 'array', 'max:'.UploadRules::CAROUSEL_MAX],
            'media.*.path' => ['required', 'string', 'max:200'],
            'media.*.type' => ['required', Rule::in(['image', 'video'])],
            'media.*.name' => ['nullable', 'string', 'max:191'],
            'media.*.duration' => ['nullable', 'numeric', 'min:0', 'max:86400'],
            'media.*.width' => ['nullable', 'integer', 'min:0', 'max:20000'],
            'media.*.height' => ['nullable', 'integer', 'min:0', 'max:20000'],
        ], [
            'title.required' => 'Isi judul konten.',
            'platforms.required' => 'Pilih minimal satu platform.',
        ]);

        $kind = $data['kind'];
        $items = $this->collectMedia((array) ($data['media'] ?? []), $user);
        if (is_string($items)) {
            return back()->with('error', $items);
        }

        $platforms = array_values(array_intersect(AiScheduleService::ORDER, $data['platforms']));
        $formats = [];
        $problems = [];
        foreach ($platforms as $p) {
            $formats[$p] = (string) (($data['formats'] ?? [])[$p] ?? '') ?: (string) UploadRules::defaultFormat($kind, $p);
            foreach (UploadRules::problems($kind, $p, $formats[$p], $items) as $problem) {
                if ($problem['level'] === 'error') {
                    $problems[] = SocialPost::PLATFORM_LABELS[$p].': '.$problem['text'];
                }
            }
        }
        if ($problems !== []) {
            return back()->with('error', implode(' ', array_slice(array_unique($problems), 0, 3)));
        }

        $meta = array_map(fn (array $m): array => array_diff_key($m, ['path' => true]), $items);
        $stored = ['item' => null, 'paths' => [], 'created' => []];
        try {
            $stored = $this->storeMedia($items, $user, $kind, $platforms, $data['title'], (string) ($data['notes'] ?? ''), $data['start_date'], $planner, $media);
            $plan = $kind === UploadRules::VIDEO
                ? $this->service->draft($stored['item'], $platforms, $data['start_date'], $user, null, (string) ($data['notes'] ?? ''), 'video', [], $data['title'], $formats, $meta)
                : $this->service->draft(null, $platforms, $data['start_date'], $user, null, (string) ($data['notes'] ?? ''), $kind, $stored['paths'], $data['title'], $formats, $meta);
        } catch (RuntimeException $e) {
            $this->discard($stored);

            return back()->with('error', $e->getMessage());
        }

        if ($plan->status === AiSchedulePlan::COMPOSING) {
            return back()->with('success', 'Video terunggah. AI sedang menonton video lalu menulis caption untuk '.$plan->slots->count().' platform. Lonceng berbunyi saat draf siap.');
        }

        return back()->with('success', 'Draf untuk '.$plan->slots->count().' platform siap'.($plan->ai_engine === 'template' ? ' memakai templat karena AI belum aktif' : '').'. Periksa caption dan jam, lalu setujui per platform.');
    }

    public function updateSlot(Request $request, AiScheduleSlot $slot): RedirectResponse
    {
        $this->authorizeEdit($request->user());
        $data = $request->validate([
            'caption' => ['nullable', 'string', 'max:5000'],
            'date' => ['required', 'date_format:Y-m-d'],
            'time' => ['required', 'date_format:H:i'],
            'first_comment' => ['nullable', 'string', 'max:'.UploadRules::COMMENT_MAX],
            'format' => ['nullable', 'string', 'max:12'],
        ]);

        try {
            $this->service->updateSlot(
                $slot,
                trim((string) ($data['caption'] ?? '')),
                $data['date'],
                $data['time'],
                (string) ($data['first_comment'] ?? ''),
                $data['format'] ?? null,
            );
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Draf '.SocialPost::PLATFORM_LABELS[$slot->platform].' disimpan.');
    }

    /** Setujui satu platform. Untuk video, konten di Content Planner ikut ditandai APPROVED oleh penyetuju yang sama. */
    public function approve(Request $request, AiScheduleSlot $slot, ContentPlannerService $planner): RedirectResponse
    {
        $this->authorizeEdit($request->user());
        $user = $request->user();
        $direct = $slot->platform === SocialPost::TIKTOK && $slot->format !== SocialBroadcast::DRAF;
        $tiktok = $direct ? $this->tiktokSettings($request) : [];

        try {
            $target = $this->approveOne($slot, $user, $tiktok, $planner);
        } catch (ValidationException $e) {
            return back()->with('error', SocialPost::PLATFORM_LABELS[$slot->platform].': '.AiScheduleService::firstError($e));
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        $when = $target->scheduled_at->timezone(self::TZ)->translatedFormat('l, d F Y H.i');
        if ($target instanceof SocialBroadcast && $target->format === SocialBroadcast::DRAF) {
            return back()->with('success', "Draf TikTok dikirim ke aplikasi TikTok pada {$when} WIB. Host menyelesaikan dan memposting dari aplikasi.");
        }

        return back()->with('success', $target->label().' '.UploadRules::formatLabel($slot->format, $slot->platform)." dijadwalkan {$when} WIB.");
    }

    /**
     * Form Buat konten: caption dan jam diisi tim. Posting sekarang dan Jadwalkan langsung menyetujui tiap platform
     * atas nama orang yang menekan tombol. Simpan draf hanya menyimpan, persetujuan menyusul di Kelola konten.
     */
    public function compose(Request $request, BroadcastMedia $media, ContentPlannerService $planner): RedirectResponse
    {
        $this->authorizeUpload($request->user());
        $user = $request->user();
        $data = $request->validate([
            'type' => ['required', Rule::in(array_keys(self::TYPES))],
            'title' => ['nullable', 'string', 'max:200'],
            'platforms' => ['required', 'array', 'min:1'],
            'platforms.*' => [Rule::in(SocialPost::PLATFORMS)],
            'tiktok_format' => ['nullable', Rule::in(['langsung', 'draf'])],
            'captions' => ['nullable', 'array'],
            'captions.*' => ['nullable', 'string', 'max:5000'],
            'comments' => ['nullable', 'array'],
            'comments.*' => ['nullable', 'string', 'max:'.UploadRules::COMMENT_MAX],
            'mode' => ['required', Rule::in(['now', 'schedule', 'draft'])],
            'times' => ['nullable', 'array'],
            'times.*' => ['nullable', 'date_format:Y-m-d H:i'],
            'media' => ['nullable', 'array', 'max:'.UploadRules::CAROUSEL_MAX],
            'media.*.path' => ['required', 'string', 'max:200'],
            'media.*.type' => ['required', Rule::in(['image', 'video'])],
            'media.*.name' => ['nullable', 'string', 'max:191'],
            'media.*.duration' => ['nullable', 'numeric', 'min:0', 'max:86400'],
            'media.*.width' => ['nullable', 'integer', 'min:0', 'max:20000'],
            'media.*.height' => ['nullable', 'integer', 'min:0', 'max:20000'],
        ], [
            'platforms.required' => 'Pilih minimal satu akun tujuan.',
        ]);

        // Karyawan tanpa izin menyetujui hanya bisa mengusulkan. Kontennya masuk draf dan tayang setelah disetujui.
        $approver = UploadPageService::canEdit($user);
        if (! $approver && $data['mode'] !== 'draft') {
            return back()->with('error', 'Konten kamu perlu disetujui dulu. Pilih Kirim untuk disetujui.');
        }

        $items = $this->collectMedia((array) ($data['media'] ?? []), $user);
        if (is_string($items)) {
            return back()->with('error', $items);
        }
        $kind = $this->kindFor($data['type'], $items);
        if (str_starts_with($kind, '!')) {
            return back()->with('error', substr($kind, 1));
        }

        $platforms = array_values(array_intersect(AiScheduleService::ORDER, $data['platforms']));
        $formats = [];
        $problems = [];
        foreach ($platforms as $p) {
            $formats[$p] = $this->formatFor($data['type'], $kind, $p, (string) ($data['tiktok_format'] ?? 'langsung'));
            if ($formats[$p] === null) {
                $problems[] = SocialPost::PLATFORM_LABELS[$p].' tidak menerima '.self::TYPES[$data['type']].'.';

                continue;
            }
            foreach (UploadRules::problems($kind, $p, $formats[$p], $items) as $problem) {
                if ($problem['level'] === 'error') {
                    $problems[] = SocialPost::PLATFORM_LABELS[$p].': '.$problem['text'];
                }
            }
        }
        if ($problems !== []) {
            return back()->with('error', implode(' ', array_slice(array_unique($problems), 0, 3)));
        }

        // Jam dalam WIB. Posting sekarang memakai batas paling cepat aturan jadwal: 6 menit dari sekarang.
        $times = [];
        $soonest = now(self::TZ)->addMinutes(5);
        foreach ($platforms as $p) {
            $raw = (string) (($data['times'] ?? [])[$p] ?? '');
            $times[$p] = match ($data['mode']) {
                'now' => CarbonImmutable::now(self::TZ)->addMinutes(6)->startOfMinute(),
                default => $raw !== '' ? CarbonImmutable::createFromFormat('Y-m-d H:i', $raw, self::TZ) : null,
            };
            if ($data['mode'] === 'schedule' && $times[$p] === null) {
                return back()->with('error', 'Isi tanggal dan jam tayang '.SocialPost::PLATFORM_LABELS[$p].'.');
            }
            if ($times[$p] !== null && $data['mode'] !== 'now' && $times[$p]->lt($soonest)) {
                return back()->with('error', 'Jam tayang '.SocialPost::PLATFORM_LABELS[$p].' minimal 5 menit dari sekarang.');
            }
        }

        $tiktokDirect = in_array(SocialPost::TIKTOK, $platforms, true) && $formats[SocialPost::TIKTOK] !== SocialBroadcast::DRAF;
        $tiktok = $tiktokDirect && $data['mode'] !== 'draft' ? $this->tiktokSettings($request) : [];

        $captions = array_map(fn ($c): string => trim((string) $c), (array) ($data['captions'] ?? []));
        $title = trim((string) ($data['title'] ?? ''));
        if ($title === '') {
            $first = trim((string) strtok((string) collect($captions)->first(fn (string $c): bool => $c !== '', ''), "\n"));
            $title = $first !== '' ? Str::limit($first, 80, '') : self::TYPES[$data['type']].' '.now(self::TZ)->translatedFormat('d F Y H.i');
        }
        $startDate = collect($times)->filter()->min()?->toDateString() ?? now(self::TZ)->toDateString();
        $meta = array_map(fn (array $m): array => array_diff_key($m, ['path' => true]), $items);

        $stored = ['item' => null, 'paths' => [], 'created' => []];
        try {
            $stored = $this->storeMedia($items, $user, $kind, $platforms, $title, (string) collect($captions)->first(fn (string $c): bool => $c !== '', ''), $startDate, $planner, $media);
            $plan = $this->service->draftManual($stored['item'], $kind, $platforms, $kind === UploadRules::VIDEO ? [] : $stored['paths'], $title, $formats, $meta, $captions, $times, (array) ($data['comments'] ?? []), $user, $startDate);
        } catch (RuntimeException $e) {
            $this->discard($stored);

            return back()->with('error', $e->getMessage());
        }

        if ($data['mode'] === 'draft') {
            if (! $approver) {
                app(PostingBellService::class)->uploadSubmitted($plan->id, $user, $plan->title, $plan->slots->count());

                return back()->with('success', 'Konten dikirim untuk disetujui. Owner atau tim yang berizin akan memeriksanya, dan statusnya terlihat di Kalender.');
            }

            return back()->with('success', 'Draf untuk '.$plan->slots->count().' platform disimpan. Setujui per platform di Kelola konten.');
        }

        $done = [];
        $failed = [];
        foreach ($plan->slots as $slot) {
            $label = SocialPost::PLATFORM_LABELS[$slot->platform];
            try {
                $target = $this->approveOne($slot, $user, $slot->platform === SocialPost::TIKTOK ? $tiktok : [], $planner);
                $done[] = $label.' '.$target->scheduled_at->timezone(self::TZ)->format('H.i');
            } catch (ValidationException $e) {
                $failed[] = $label.': '.AiScheduleService::firstError($e);
            } catch (RuntimeException $e) {
                $failed[] = $label.': '.$e->getMessage();
            }
        }

        if ($done === []) {
            return back()->with('error', 'Belum ada yang dijadwalkan. '.implode(' ', $failed).' Draf tersimpan di Kelola konten.');
        }
        $date = $plan->slots->first()?->scheduled_at?->timezone(self::TZ)->translatedFormat('l, d F Y');
        $message = ($data['mode'] === 'now' ? 'Masuk antrean posting. ' : 'Terjadwal. ').implode(', ', $done).' WIB'.($date ? ", {$date}" : '').'.';

        return $failed === []
            ? back()->with('success', $message.' Status tayang terlihat di Kelola konten.')
            : back()->with('error', $message.' Belum terjadwal: '.implode(' ', $failed).' Perbaiki di Kelola konten.');
    }

    /** Tombol Tulis dengan AI di form Buat konten. Hasilnya draf yang masih bisa diubah, tidak langsung diposting. */
    public function aiCaption(Request $request): JsonResponse
    {
        $this->authorizeUpload($request->user());
        $data = $request->validate([
            'title' => ['nullable', 'string', 'max:200'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'type' => ['required', Rule::in(array_keys(self::TYPES))],
            'platforms' => ['required', 'array', 'min:1'],
            'platforms.*' => [Rule::in(SocialPost::PLATFORMS)],
            'images' => ['nullable', 'array', 'max:4'],
            'images.*' => ['string', 'max:200'],
        ]);
        if (trim((string) ($data['title'] ?? '').($data['notes'] ?? '')) === '') {
            return response()->json(['message' => 'Tulis dulu ide singkat atau beberapa kata di kotak caption, lalu tekan Tulis dengan AI.'], 422);
        }
        $prefix = "social-uploads/{$request->user()->id}/";
        $images = array_values(array_filter((array) ($data['images'] ?? []), fn (string $p): bool => str_starts_with($p, $prefix) && ! str_contains($p, '..')));
        $kind = match ($data['type']) {
            'reel' => UploadRules::VIDEO,
            'carousel' => SocialBroadcast::CAROUSEL,
            default => $images !== [] ? SocialBroadcast::FOTO : SocialBroadcast::TEKS,
        };

        try {
            $result = $this->service->suggestCaptions((string) ($data['title'] ?? ''), (string) ($data['notes'] ?? ''), $kind, $data['platforms'], $images);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($result + ['ai' => $result['engine'] !== 'template']);
    }

    /** Saran jam tayang per platform dari data views Junso untuk tanggal yang dipilih. */
    public function suggestTimes(Request $request): JsonResponse
    {
        $this->authorizeUpload($request->user());
        $data = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'platforms' => ['required', 'array', 'min:1'],
            'platforms.*' => [Rule::in(SocialPost::PLATFORMS)],
        ]);
        $out = [];
        foreach ($this->service->proposeTimes(null, $data['platforms'], $data['date']) as $p => $s) {
            $out[$p] = ['date' => $s['at']?->toDateString(), 'time' => $s['at']?->format('H:i'), 'reason' => $s['reason']];
        }

        return response()->json(['times' => $out]);
    }

    /** Pratinjau file unggahan milik sendiri yang belum disimpan, agar draf form tetap tampil setelah halaman dimuat ulang. */
    public function tempMedia(Request $request): BinaryFileResponse
    {
        $this->authorizeUpload($request->user());
        $path = (string) $request->query('path', '');
        abort_unless(str_starts_with($path, "social-uploads/{$request->user()->id}/") && ! str_contains($path, '..') && Storage::disk('local')->exists($path), 404);

        return response()->file(Storage::disk('local')->path($path), [
            'Content-Type' => SocialBroadcast::isVideoPath($path) ? $this->videoMime($path) : (mime_content_type(Storage::disk('local')->path($path)) ?: 'image/jpeg'),
            'Cache-Control' => 'private, max-age=300',
        ]);
    }

    public function spreadsheet(ScheduleSheetService $sheets): BinaryFileResponse
    {
        return $sheets->excel();
    }

    public function saveSheet(Request $request, GoogleSheetsSyncService $sync): RedirectResponse
    {
        $this->authorizeEdit($request->user());
        $data = $request->validate(['sheet' => ['nullable', 'string', 'max:300']]);
        try {
            $sync->setSheet((string) ($data['sheet'] ?? ''));
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }
        if (! $sync->ready()) {
            return back()->with('success', $sync->sheetId() === '' ? 'Sambungan Google Sheets dilepas.' : 'Tautan Google Sheets disimpan. Sheets terisi setelah file kunci akun layanan dipasang di server.');
        }

        return $sync->push()
            ? back()->with('success', 'Google Sheets tersambung dan sudah terisi. Diperbarui otomatis tiap 10 menit.')
            : back()->with('error', 'Tautan disimpan, tapi pengisian gagal: '.($sync->status()['error'] ?? 'tidak diketahui'));
    }

    public function syncSheet(Request $request, GoogleSheetsSyncService $sync): RedirectResponse
    {
        $this->authorizeEdit($request->user());
        if (! $sync->ready()) {
            return back()->with('error', 'Google Sheets belum disambungkan.');
        }

        return $sync->push()
            ? back()->with('success', 'Google Sheets diperbarui.')
            : back()->with('error', 'Gagal memperbarui Google Sheets: '.($sync->status()['error'] ?? 'tidak diketahui'));
    }

    /** Aktifkan izin kirim ke draf TikTok. Berlaku setelah akun TikTok disambungkan ulang. */
    public function tiktokDraft(Request $request): RedirectResponse
    {
        abort_unless(in_array($request->user()?->userRole(), [UserRole::Owner, UserRole::Administrator], true), 403, 'Hanya Owner atau Administrator.');
        $on = $request->boolean('enabled');
        CrmSetting::set('tiktok_inbox_enabled', $on ? '1' : '0');

        return back()->with('success', $on
            ? 'Draf TikTok diaktifkan. Administrator perlu menyambungkan ulang akun TikTok di Setelan API agar izin kirim ke draf diberikan.'
            : 'Draf TikTok dimatikan untuk sambungan berikutnya.');
    }

    /** Kalender Harian, Mingguan, dan Bulanan: jadwal seluruh tim dalam rentang tanggal WIB, paling lama 62 hari. */
    public function calendar(Request $request, UploadPageService $page): JsonResponse
    {
        $this->authorizeView($request->user());
        $data = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $from = CarbonImmutable::createFromFormat('Y-m-d', $data['from'], self::TZ)->startOfDay();
        $to = CarbonImmutable::createFromFormat('Y-m-d', $data['to'], self::TZ)->endOfDay();
        if ($from->diffInDays($to) > 62) {
            return response()->json(['message' => 'Rentang kalender paling lama 62 hari.'], 422);
        }

        return response()->json(['events' => $page->calendar($from, $to, $request->user())]);
    }

    /** Media Library: foto dan video yang pernah diunggah tim dan filenya masih ada. */
    public function library(Request $request, UploadLibraryService $library): JsonResponse
    {
        $this->authorizeView($request->user());
        $type = $request->validate(['type' => ['nullable', Rule::in(['image', 'video'])]])['type'] ?? null;

        return response()->json(['items' => $library->items($type)]);
    }

    /** File asli media library untuk pratinjau. */
    public function libraryFile(Request $request, UploadLibraryService $library): BinaryFileResponse
    {
        $this->authorizeView($request->user());
        $src = $library->resolve((string) $request->query('ref', ''));
        abort_if($src === null, 404);

        return response()->file(Storage::disk('local')->path($src['path']), [
            'Content-Type' => $src['type'] === 'video' ? $this->videoMime($src['path']) : (mime_content_type(Storage::disk('local')->path($src['path'])) ?: 'image/jpeg'),
            'Cache-Control' => 'private, max-age=300',
        ]);
    }

    /** Pakai media library di Buat konten: file disalin ke folder unggahan sementara, tanpa unggah ulang. */
    public function libraryUse(Request $request, UploadLibraryService $library): JsonResponse
    {
        $this->authorizeUpload($request->user());
        $data = $request->validate(['ref' => ['required', 'string', 'max:40']]);
        $copy = $library->copyForUser($data['ref'], $request->user());
        if ($copy === null) {
            return response()->json(['message' => 'File ini sudah tidak tersedia. Unggah ulang medianya.'], 404);
        }

        return response()->json($copy);
    }

    /** Analitik Upload Konten 7, 30, atau 90 hari terakhir. */
    public function analytics(Request $request, UploadLibraryService $library): JsonResponse
    {
        $this->authorizeView($request->user());
        $days = (int) ($request->validate(['days' => ['nullable', Rule::in(['7', '30', '90'])]])['days'] ?? 30);

        return response()->json($library->analytics($days, $request->user()));
    }

    /** Laporan konten mingguan, Senin sampai Minggu WIB. */
    public function report(Request $request, WeeklyContentReportService $weekly): JsonResponse
    {
        $this->authorizeView($request->user());

        return response()->json($weekly->report($weekly->weekStart($this->reportWeek($request))));
    }

    /** Catatan AI untuk laporan mingguan. Hanya draf untuk rapat, tidak mengubah apa pun. */
    public function reportNote(Request $request, WeeklyContentReportService $weekly): JsonResponse
    {
        $this->authorizeUpload($request->user());

        return response()->json(['note' => $weekly->note($weekly->weekStart($this->reportWeek($request)))]);
    }

    public function reportExport(Request $request, WeeklyContentReportService $weekly): BinaryFileResponse
    {
        $this->authorizeView($request->user());

        return $weekly->export($weekly->weekStart($this->reportWeek($request)));
    }

    private function reportWeek(Request $request): ?string
    {
        return $request->validate(['week' => ['nullable', 'date_format:Y-m-d']])['week'] ?? null;
    }

    /** Media rencana untuk pratinjau di halaman, hanya untuk staf yang login. */
    public function planMedia(AiSchedulePlan $plan, int $index): BinaryFileResponse
    {
        $path = ((array) $plan->images)[$index] ?? null;
        abort_unless(is_string($path) && Storage::disk('local')->exists($path), 404);

        return response()->file(Storage::disk('local')->path($path), [
            'Content-Type' => SocialBroadcast::isVideoPath($path) ? $this->videoMime($path) : 'image/jpeg',
            'Cache-Control' => 'private, max-age=300',
        ]);
    }

    /** Jenis konten pada form Buat konten. Jenis sistem ditentukan dari jenis ini dan media yang diunggah. */
    public const TYPES = ['post' => 'Postingan', 'carousel' => 'Carousel', 'reel' => 'Reel', 'story' => 'Story'];

    /** @param  list<array<string, mixed>>  $items  Diawali tanda seru bila tidak cocok, berisi pesan untuk tim. */
    private function kindFor(string $type, array $items): string
    {
        $videos = count(array_filter($items, fn (array $m): bool => $m['type'] === 'video'));
        $count = count($items);

        return match ($type) {
            'post' => match (true) {
                $count === 0 => SocialBroadcast::TEKS,
                $videos > 0 => '!Video diunggah sebagai Reel atau Story.',
                $count > 1 => '!Lebih dari satu media diunggah sebagai Carousel.',
                default => SocialBroadcast::FOTO,
            },
            'carousel' => match (true) {
                $count < UploadRules::CAROUSEL_MIN => '!Carousel butuh '.UploadRules::CAROUSEL_MIN.' sampai '.UploadRules::CAROUSEL_MAX.' foto atau video.',
                $videos > 0 => UploadRules::CAMPURAN,
                default => SocialBroadcast::CAROUSEL,
            },
            'reel' => $count === 1 && $videos === 1 ? UploadRules::VIDEO : '!Reel butuh satu video.',
            'story' => $count === 1 ? ($videos === 1 ? UploadRules::VIDEO : SocialBroadcast::FOTO) : '!Story butuh satu foto atau satu video.',
            default => '!Jenis konten tidak dikenal.',
        };
    }

    /** Format tiap platform dari jenis konten. Null bila platform itu tidak menerima jenis ini. */
    private function formatFor(string $type, string $kind, string $platform, string $tiktokFormat): ?string
    {
        $format = match (true) {
            $platform === SocialPost::TIKTOK => $type === 'story' ? null : $tiktokFormat,
            $type === 'story' => $platform === SocialPost::THREADS ? null : 'story',
            $type === 'reel' => $platform === SocialPost::THREADS ? 'feed' : 'reels',
            default => 'feed',
        };

        return $format !== null && in_array($format, UploadRules::formatsFor($kind, $platform), true) ? $format : null;
    }

    /** @return array<string, mixed> */
    private function tiktokSettings(Request $request): array
    {
        return (array) $request->validate([
            'tiktok.privacy_level' => ['required', 'string', 'max:40'],
            'tiktok.allow_comment' => ['boolean'],
            'tiktok.allow_duet' => ['boolean'],
            'tiktok.allow_stitch' => ['boolean'],
            'tiktok.brand_organic' => ['boolean'],
            'tiktok.brand_content' => ['boolean'],
            'tiktok.consent' => ['accepted'],
        ], [
            'tiktok.privacy_level.required' => 'Pilih siapa yang boleh melihat postingan di TikTok.',
            'tiktok.consent.accepted' => 'Centang persetujuan Music Usage Confirmation TikTok.',
        ])['tiktok'];
    }

    /**
     * Setujui satu platform atas nama orang yang menekan tombol. Untuk video, konten Content Planner ikut ditandai APPROVED.
     *
     * @param  array<string, mixed>  $tiktok
     */
    private function approveOne(AiScheduleSlot $slot, User $user, array $tiktok, ContentPlannerService $planner): SocialPost|SocialBroadcast
    {
        $plan = $slot->plan()->with('item')->firstOrFail();
        if ($plan->media_kind === 'video' && $plan->item !== null && $plan->item->approval_status !== 'APPROVED') {
            $planner->updateStatus($plan->item, ['approval_status' => 'APPROVED'], $user);
        }

        return $this->service->approve($slot, $user, $tiktok);
    }

    /**
     * Media unggahan milik sendiri yang sudah selesai diunggah. Berisi pesan bila ada yang tidak cocok.
     *
     * @param  list<array<string, mixed>>  $media
     * @return list<array<string, mixed>>|string
     */
    private function collectMedia(array $media, User $user): array|string
    {
        $prefix = "social-uploads/{$user->id}/";
        $items = [];
        foreach ($media as $m) {
            $path = (string) $m['path'];
            if (! str_starts_with($path, $prefix) || str_contains($path, '..') || ! Storage::disk('local')->exists($path)) {
                return 'File unggahan tidak ditemukan. Unggah ulang medianya.';
            }
            $isVideo = SocialBroadcast::isVideoPath($path);
            if ($isVideo !== ($m['type'] === 'video')) {
                return 'Jenis file tidak cocok. Unggah ulang medianya.';
            }
            $items[] = [
                'path' => $path,
                'type' => $isVideo ? 'video' : 'image',
                'name' => mb_substr((string) ($m['name'] ?? basename($path)), 0, 191),
                'duration' => isset($m['duration']) ? round((float) $m['duration'], 2) : null,
                'width' => isset($m['width']) ? (int) $m['width'] : null,
                'height' => isset($m['height']) ? (int) $m['height'] : null,
                'size' => (int) Storage::disk('local')->size($path),
            ];
        }

        return $items;
    }

    /**
     * Pindahkan media dari folder unggahan sementara. Video tunggal menjadi konten Content Planner beserta videonya;
     * foto diubah ke JPEG dan video carousel dipindah ke folder siaran.
     *
     * @param  list<array<string, mixed>>  $items
     * @param  list<string>  $platforms
     * @return array{item: ContentPlannerItem|null, paths: list<string>, created: list<string>}
     */
    private function storeMedia(array $items, User $user, string $kind, array $platforms, string $title, string $caption, string $postDate, ContentPlannerService $planner, BroadcastMedia $media): array
    {
        $stored = ['item' => null, 'paths' => [], 'created' => []];
        try {
            if ($kind === UploadRules::VIDEO) {
                $video = $items[0];
                $stored['item'] = DB::transaction(function () use ($planner, $user, $platforms, $video, $title, $caption, $postDate, &$stored): ContentPlannerItem {
                    $item = $planner->createItem([
                        'title' => mb_substr($title, 0, 180),
                        'caption' => $caption !== '' ? mb_substr($caption, 0, 2000) : null,
                        'platforms' => array_values(array_map(fn (string $p): string => SocialPost::PLANNER_NAMES[$p], $platforms)),
                        'content_type' => 'REEL',
                        'status' => 'SCHEDULED',
                        'post_date' => $postDate,
                        'creator_name' => $user->name,
                    ], $user);
                    $ext = strtolower(pathinfo($video['path'], PATHINFO_EXTENSION));
                    $path = "social-videos/{$item->id}/".Str::random(32).'.'.$ext;
                    Storage::disk('local')->move($video['path'], $path);
                    $stored['created'][] = $path;
                    ContentPlannerVideo::query()->create([
                        'content_planner_item_id' => $item->id,
                        'path' => $path,
                        'original_name' => mb_substr($video['name'], 0, 180),
                        'mime' => $this->videoMime($path),
                        'size' => $video['size'],
                        'duration_seconds' => $video['duration'],
                        'width' => $video['width'],
                        'height' => $video['height'],
                        'uploaded_by' => $user->id,
                    ]);

                    return $item;
                });

                return $stored;
            }

            $folder = 'social-broadcasts/plans/'.now()->format('Ym').'/'.Str::random(12);
            foreach ($items as $m) {
                if ($m['type'] === 'image') {
                    $stored['paths'][] = $stored['created'][] = $media->store(new UploadedFile(Storage::disk('local')->path($m['path']), $m['name'], null, null, true), $folder);
                    Storage::disk('local')->delete($m['path']);
                } else {
                    $target = $folder.'/'.Str::random(32).'.'.strtolower(pathinfo($m['path'], PATHINFO_EXTENSION));
                    Storage::disk('local')->move($m['path'], $target);
                    $stored['paths'][] = $stored['created'][] = $target;
                }
            }

            return $stored;
        } catch (RuntimeException $e) {
            $this->discard($stored);

            throw $e;
        }
    }

    /** @param  array{item: ContentPlannerItem|null, paths: list<string>, created: list<string>}  $stored */
    private function discard(array $stored): void
    {
        Storage::disk('local')->delete($stored['created']);
        $stored['item']?->delete();
    }

    /** Cek tanda tangan isi file agar yang tersimpan memang video atau foto. */
    private function looksValid(string $path, bool $video): bool
    {
        $head = (string) file_get_contents($path, false, null, 0, 16);
        if ($video) {
            return substr($head, 4, 4) === 'ftyp' || str_starts_with($head, "\x1A\x45\xDF\xA3");
        }
        try {
            return @getimagesize($path) !== false;
        } catch (Throwable) {
            return false;
        }
    }

    private function videoMime(string $path): string
    {
        return match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
            'mov' => 'video/quicktime',
            'webm' => 'video/webm',
            default => 'video/mp4',
        };
    }

    private function authorizeUpload(?User $user): void
    {
        abort_unless(UploadPageService::canUpload($user), 403, 'Akun ini belum bisa mengunggah konten.');
    }

    private function authorizeView(?User $user): void
    {
        abort_unless($user !== null && $user->is_active, 403);
    }

    private function authorizeEdit(?User $user): void
    {
        abort_unless(UploadPageService::canEdit($user), 403, 'Hanya Owner atau Karyawan berizin Buat jadwal konten yang bisa mengunggah konten.');
    }
}
