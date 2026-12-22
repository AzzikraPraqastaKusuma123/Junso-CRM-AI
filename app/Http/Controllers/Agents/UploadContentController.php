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
use App\Services\ContentPlannerService;
use App\Services\Social\Broadcast\BroadcastMedia;
use App\Services\Social\GoogleSheetsSyncService;
use App\Services\Social\ScheduleSheetService;
use App\Services\Social\UploadPageService;
use App\Services\Social\UploadRules;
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
        $this->authorizeEdit($request->user());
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
        $prefix = "social-uploads/{$user->id}/";
        $items = [];
        foreach ((array) ($data['media'] ?? []) as $m) {
            $path = (string) $m['path'];
            if (! str_starts_with($path, $prefix) || str_contains($path, '..') || ! Storage::disk('local')->exists($path)) {
                return back()->with('error', 'File unggahan tidak ditemukan. Unggah ulang medianya.');
            }
            $isVideo = SocialBroadcast::isVideoPath($path);
            if ($isVideo !== ($m['type'] === 'video')) {
                return back()->with('error', 'Jenis file tidak cocok. Unggah ulang medianya.');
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
        $created = [];
        $item = null;
        try {
            if ($kind === UploadRules::VIDEO) {
                $video = $items[0];
                $item = DB::transaction(function () use ($planner, $data, $user, $platforms, $video, &$created): ContentPlannerItem {
                    $item = $planner->createItem([
                        'title' => mb_substr($data['title'], 0, 180),
                        'caption' => trim((string) ($data['notes'] ?? '')) ?: null,
                        'platforms' => array_values(array_map(fn (string $p): string => SocialPost::PLANNER_NAMES[$p], $platforms)),
                        'content_type' => 'REEL',
                        'status' => 'SCHEDULED',
                        'post_date' => $data['start_date'],
                        'creator_name' => $user->name,
                    ], $user);
                    $ext = strtolower(pathinfo($video['path'], PATHINFO_EXTENSION));
                    $path = "social-videos/{$item->id}/".Str::random(32).'.'.$ext;
                    Storage::disk('local')->move($video['path'], $path);
                    $created[] = $path;
                    ContentPlannerVideo::query()->create([
                        'content_planner_item_id' => $item->id,
                        'path' => $path,
                        'original_name' => mb_substr($video['name'], 0, 180),
                        'mime' => match ($ext) {
                            'mov' => 'video/quicktime',
                            'webm' => 'video/webm',
                            default => 'video/mp4',
                        },
                        'size' => $video['size'],
                        'duration_seconds' => $video['duration'],
                        'width' => $video['width'],
                        'height' => $video['height'],
                        'uploaded_by' => $user->id,
                    ]);

                    return $item;
                });
                $plan = $this->service->draft($item, $platforms, $data['start_date'], $user, null, (string) ($data['notes'] ?? ''), 'video', [], $data['title'], $formats, $meta);
            } else {
                $folder = 'social-broadcasts/plans/'.now()->format('Ym').'/'.Str::random(12);
                $paths = [];
                foreach ($items as $m) {
                    if ($m['type'] === 'image') {
                        $paths[] = $created[] = $media->store(new UploadedFile(Storage::disk('local')->path($m['path']), $m['name'], null, null, true), $folder);
                        Storage::disk('local')->delete($m['path']);
                    } else {
                        $target = $folder.'/'.Str::random(32).'.'.strtolower(pathinfo($m['path'], PATHINFO_EXTENSION));
                        Storage::disk('local')->move($m['path'], $target);
                        $paths[] = $created[] = $target;
                    }
                }
                $plan = $this->service->draft(null, $platforms, $data['start_date'], $user, null, (string) ($data['notes'] ?? ''), $kind, $paths, $data['title'], $formats, $meta);
            }
        } catch (RuntimeException $e) {
            Storage::disk('local')->delete($created);
            $item?->delete();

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
        $tiktok = [];
        $direct = $slot->platform === SocialPost::TIKTOK && $slot->format !== SocialBroadcast::DRAF;
        if ($direct) {
            $tiktok = (array) $request->validate([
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

        try {
            $plan = $slot->plan()->with('item')->firstOrFail();
            if ($plan->media_kind === 'video' && $plan->item !== null && $plan->item->approval_status !== 'APPROVED') {
                $planner->updateStatus($plan->item, ['approval_status' => 'APPROVED'], $user);
            }
            $target = $this->service->approve($slot, $user, $tiktok);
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

    private function authorizeEdit(?User $user): void
    {
        abort_unless(UploadPageService::canEdit($user), 403, 'Hanya Owner atau Karyawan berizin Buat jadwal konten yang bisa mengunggah konten.');
    }
}
