<?php

use App\Http\Controllers\EditorBridgeController;
use Illuminate\Support\Facades\Route;

// Tombol Studio Editor AI di menu CRM dan di AI Marketing. Studio ada di dalam CRM di /studio.
Route::middleware(['auth', 'role'])
    ->get('/editor/buka', [EditorBridgeController::class, 'open'])
    ->middleware('throttle:20,1')
    ->name('editor.open');
