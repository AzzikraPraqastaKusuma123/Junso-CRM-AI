<?php

namespace App\Http\Controllers\Studio;

use App\Http\Controllers\Controller;
use App\Models\StudioProject;
use App\Services\Studio\StudioMedia;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Media proyek yang disimpan di server: diunggah dari editor atau dari halaman tautan unggah,
 * lalu bisa dibuka dari browser mana pun oleh pemilik, Owner, atau Administrator.
 */
class MediaController extends Controller
{
    /** Halaman tautan unggah: seret file di browser mana pun, file langsung masuk ke Media proyek. */
    public function page(Request $request, StudioProject $project, StudioMedia $media): Response
    {
        abort_unless($project->isOwnedBy($request->user()), 403, 'Tautan unggah ini hanya untuk pemilik proyek. Login dengan akun CRM pemilik proyek.');
        $assets = array_values(array_filter((array) ($project->data['assets'] ?? []), fn ($a): bool => is_array($a) && str_starts_with((string) ($a['src'] ?? ''), '/studio/media/')));

        return Inertia::render('proyek/unggah', [
            'project' => ['id' => $project->id, 'title' => $project->title, 'aspect' => $project->aspect],
            'media' => array_map(fn (array $a): array => ['id' => $a['id'], 'name' => $a['name'] ?? 'media', 'kind' => $a['kind'] ?? 'video', 'size' => (int) ($a['size'] ?? 0)], $assets),
            'usedBytes' => $media->usage($project),
            'maxFileMb' => StudioMedia::MAX_FILE_MB,
            'maxProjectMb' => StudioMedia::MAX_PROJECT_MB,
        ]);
    }

    /** Satu potongan file media. Bila attach diisi, file langsung ditambahkan ke Media proyek di server. */
    public function chunk(Request $request, StudioProject $project, StudioMedia $media): JsonResponse
    {
        abort_unless($project->isOwnedBy($request->user()), 403);
        $data = $request->validate([
            'asset_id' => ['required', 'string', 'regex:'.StudioMedia::ID_PATTERN],
            'index' => ['required', 'integer', 'min:0', 'max:999'],
            'total' => ['required', 'integer', 'min:1', 'max:1000'],
            'size' => ['required', 'integer', 'min:1'],
            'chunk' => ['required', 'file', 'max:4096'],
            'name' => ['nullable', 'string', 'max:200'],
            'kind' => ['nullable', 'in:video,image,audio'],
            'duration' => ['nullable', 'numeric', 'min:0', 'max:36000'],
            'width' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'height' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'attach' => ['nullable', 'boolean'],
        ]);

        try {
            return response()->json($media->storeChunk($request->user(), $project, $data, $request->file('chunk')));
        } catch (HttpException $e) {
            return response()->json(['ok' => false, 'message' => $e->getMessage()], $e->getStatusCode());
        }
    }

    /** File media proyek. Hak buka dicek setiap kali. */
    public function show(Request $request, StudioProject $project, string $asset, StudioMedia $media): BinaryFileResponse
    {
        abort_unless($project->canBeOpenedBy($request->user()), 403);
        $path = $media->path($project, $asset);
        abort_if($path === null, 404);

        return response()->file(Storage::disk('local')->path($path), [
            'Content-Type' => $media->mime($path),
            'Cache-Control' => 'private, max-age=86400',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
