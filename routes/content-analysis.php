<?php

use App\Http\Controllers\AiMarketingController;
use App\Http\Controllers\ContentLinkAnalysisController;
use Illuminate\Support\Facades\Route;

/*
 * Analisis Link di AI Marketing. Akses dibatasi lagi di ContentLinkAnalysisController:
 * semua akun boleh membuat analisis, melihat hanya milik sendiri kecuali Owner dan Administrator.
 */
Route::middleware(['auth', 'role', 'role:owner,karyawan,administrator'])
    ->prefix('/ai-marketing/analisis-link')
    ->name('ai-marketing.link-analysis.')
    ->group(function (): void {
        Route::post('/', [ContentLinkAnalysisController::class, 'store'])->middleware('throttle:10,1')->name('store');
        // Rekaman layar dikirim per potongan supaya video sampai 200 MB tetap lolos.
        Route::post('/rekaman', [AiMarketingController::class, 'uploadVideoChunk'])->middleware('throttle:240,1')->name('chunk');
        Route::post('/{analysis}/proses', [ContentLinkAnalysisController::class, 'process'])->middleware('throttle:60,1')->name('process');
        Route::post('/{analysis}/ulang', [ContentLinkAnalysisController::class, 'retry'])->middleware('throttle:20,1')->name('retry');
        Route::delete('/{analysis}', [ContentLinkAnalysisController::class, 'destroy'])->middleware('throttle:30,1')->name('destroy');
    });
