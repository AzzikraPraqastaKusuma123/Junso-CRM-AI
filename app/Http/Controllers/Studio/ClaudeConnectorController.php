<?php

namespace App\Http\Controllers\Studio;

use App\Http\Controllers\Controller;
use App\Models\StudioClaudeKey;
use App\Services\Studio\Mcp\StudioTools;
use App\Services\Studio\StudioOauth;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;

/** Halaman Sambungkan Claude: membuat dan memutus kunci connector Claude Desktop. */
class ClaudeConnectorController extends Controller
{
    public function show(Request $request, StudioTools $tools): Response
    {
        $key = StudioClaudeKey::query()->where('user_id', $request->user()->id)->first();
        $grant = app(StudioOauth::class)->activeGrant($request->user());
        $time = fn ($t) => $t === null ? null : Carbon::parse($t)->timezone('Asia/Jakarta')->format('d M Y H.i');
        $url = route('studio.mcp.handle');

        return Inertia::render('claude', [
            'connectorUrl' => $url,
            'publicReady' => str_starts_with($url, 'https://') && ! preg_match('#^https://(localhost|127\.|10\.|192\.168\.)#', $url),
            'connected' => $key !== null || $grant !== null,
            'method' => $grant !== null ? 'login' : ($key !== null ? 'kunci' : null),
            'loginAt' => $time($grant?->created_at),
            'loginUsedAt' => $time($grant?->used_at),
            'status' => StudioClaudeKey::status($request->user()),
            'createdAt' => $key?->created_at?->timezone('Asia/Jakarta')->format('d M Y H.i'),
            'usedAt' => $key?->used_at?->timezone('Asia/Jakarta')->format('d M Y H.i'),
            'tools' => array_map(fn (array $t): array => ['name' => $t['title'], 'description' => $t['description']], $tools->definitions()),
        ]);
    }

    /** Kunci baru tampil sekali saja. Kunci lama langsung tidak berlaku. */
    public function issue(Request $request): JsonResponse
    {
        return response()->json(['key' => StudioClaudeKey::issue($request->user())]);
    }

    public function revoke(Request $request): JsonResponse
    {
        StudioClaudeKey::revoke($request->user());

        return response()->json(['ok' => true]);
    }
}
