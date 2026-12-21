<?php

namespace App\Http\Controllers;

use App\Services\RecordHistoryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Riwayat satu baris data: siapa membuat, mengubah, dan menghapus. */
class RecordHistoryController extends Controller
{
    public function __construct(private RecordHistoryService $history) {}

    public function show(Request $request, string $type, int $id): JsonResponse
    {
        abort_unless($this->history->canSeeType($request->user(), $type), 404);

        return response()->json(['items' => $this->history->forRecord($request->user(), $type, $id)]);
    }
}
