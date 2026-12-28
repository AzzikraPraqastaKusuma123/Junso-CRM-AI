<?php

use App\Http\Controllers\Studio\McpController;
use App\Http\Controllers\Studio\OauthController;
use Illuminate\Support\Facades\Route;

/*
| Connector Claude Desktop ke Studio Editor AI, di luar grup web: tanpa sesi, tanpa cookie, tanpa token CSRF.
| Setiap permintaan wajib membawa kunci pribadi akun di header Authorization. Dibatasi 120 permintaan per menit.
*/
Route::prefix('studio')->name('studio.')->middleware('throttle:120,1')->group(function (): void {
    Route::post('/mcp', [McpController::class, 'handle'])->name('mcp.handle');
    Route::get('/mcp', [McpController::class, 'stream'])->name('mcp.stream');
});

// Unggah potongan media proyek otomatis dari jembatan lokal Claude Desktop (tanpa sesi/CSRF, memakai Bearer key/OAuth).
Route::post('/studio/mcp/media/chunk', [McpController::class, 'uploadChunk'])
    ->middleware('throttle:900,1')
    ->name('studio.mcp.media.chunk');

/*
| Login OAuth untuk connector Claude, juga di luar grup web: Claude memanggilnya dari servernya sendiri.
| Halaman Izinkan ada di routes/studio.php karena butuh login CRM.
*/
Route::middleware('throttle:60,1')->group(function (): void {
    Route::get('/.well-known/oauth-protected-resource/{path?}', [OauthController::class, 'protectedResource'])->where('path', '.*')->name('studio.oauth.resource');
    Route::get('/.well-known/oauth-authorization-server/{path?}', [OauthController::class, 'authorizationServer'])->where('path', '.*')->name('studio.oauth.server');
    Route::post('/studio/oauth/token', [OauthController::class, 'token'])->name('studio.oauth.token');
});
Route::post('/studio/oauth/register', [OauthController::class, 'register'])->middleware('throttle:10,1')->name('studio.oauth.register');
