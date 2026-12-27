<?php

use App\Http\Controllers\EditorBridgeController;
use App\Http\Controllers\EditorStudioController;
use Illuminate\Support\Facades\Route;

// Studio Editor AI di edit.junso.id.
// Akun CRM yang aktif membuka editor lewat tiket masuk sekali pakai yang berlaku 60 detik.
Route::middleware(['auth', 'role'])
    ->get('/editor/buka', [EditorBridgeController::class, 'open'])
    ->middleware('throttle:20,1')
    ->name('editor.open');

// Server editor menukar tiket menjadi data akun. Tiket langsung hangus setelah dipakai.
Route::post('/api/editor/exchange', [EditorBridgeController::class, 'exchange'])
    ->middleware('throttle:30,1')
    ->name('editor.exchange');

// Dipakai server editor dengan token akses per akun (Bearer). Hanya data produk, tanpa HPP dan tanpa data pelanggan.
Route::middleware('throttle:120,1')->group(function () {
    Route::post('/api/editor/keluar', [EditorBridgeController::class, 'revoke'])->name('editor.revoke');
    Route::get('/api/editor/products', [EditorBridgeController::class, 'products'])->name('editor.products');
    Route::get('/api/editor/products/{product}', [EditorBridgeController::class, 'product'])->whereNumber('product')->name('editor.product');

    // Alur gabungan Tim AI Marketing, Studio Editor, lalu Upload Konten.
    Route::get('/api/editor/ai-jobs', [EditorStudioController::class, 'jobs'])->name('editor.ai-jobs');
    Route::get('/api/editor/ai-jobs/{job}', [EditorStudioController::class, 'job'])->whereNumber('job')->name('editor.ai-job');
    Route::get('/api/editor/ai-jobs/{job}/video', [EditorStudioController::class, 'video'])->whereNumber('job')->name('editor.ai-job.video');
    Route::post('/api/editor/ai-jobs/{job}/status', [EditorStudioController::class, 'status'])->whereNumber('job')->name('editor.ai-job.status');
    Route::post('/api/editor/kirim', [EditorStudioController::class, 'send'])->middleware('throttle:10,1')->name('editor.send');
});

Route::middleware('throttle:900,1')->group(function () {
    Route::post('/api/editor/kirim/chunk', [EditorStudioController::class, 'chunk'])->name('editor.send.chunk');
});
