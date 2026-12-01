<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\ChannelController;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\InventoryController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\SyncLogController;
use App\Http\Controllers\WebhookController;
use Illuminate\Support\Facades\Route;

// Inbound webhooks (CSRF dikecualikan di bootstrap/app.php, divalidasi via HMAC signature).
Route::post('/webhooks/junso', [WebhookController::class, 'junso'])->name('webhooks.junso');
Route::post('/webhooks/shopee', [WebhookController::class, 'shopee'])->name('webhooks.shopee');
Route::post('/webhooks/tiktok', [WebhookController::class, 'tiktok'])->name('webhooks.tiktok');

Route::middleware('guest')->group(function (): void {
    Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
    Route::post('/login', [AuthController::class, 'login'])->name('login.store');
});

Route::middleware('auth')->group(function (): void {
    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');

    Route::get('/', [DashboardController::class, 'index'])->name('dashboard');
    Route::post('/ai-summary', [DashboardController::class, 'aiSummary'])->name('dashboard.ai-summary');
    Route::get('/reports/export', [DashboardController::class, 'exportCsv'])->name('reports.export');

    Route::get('/channels', [ChannelController::class, 'index'])->name('channels.index');
    Route::patch('/channels/{channel}', [ChannelController::class, 'update'])->name('channels.update');
    Route::post('/channels/{channel}/test', [ChannelController::class, 'test'])->name('channels.test');
    Route::post('/channels/{channel}/sync-products', [ChannelController::class, 'syncProducts'])->name('channels.sync-products');
    Route::post('/channels/{channel}/sync-orders', [ChannelController::class, 'syncOrders'])->name('channels.sync-orders');
    Route::post('/channels/{channel}/sync-customers', [ChannelController::class, 'syncCustomers'])->name('channels.sync-customers');
    Route::post('/channels/{channel}/simulate-order', [ChannelController::class, 'simulateOrder'])->name('channels.simulate-order');

    Route::get('/inventory', [InventoryController::class, 'index'])->name('inventory.index');
    Route::post('/inventory/skus', [InventoryController::class, 'storeSku'])->name('inventory.skus.store');
    Route::put('/inventory/skus/{masterSku}', [InventoryController::class, 'updateSku'])->name('inventory.skus.update');
    Route::post('/inventory/skus/{masterSku}/adjust', [InventoryController::class, 'adjustStock'])->name('inventory.skus.adjust');
    Route::post('/inventory/skus/{masterSku}/push', [InventoryController::class, 'pushStock'])->name('inventory.skus.push');
    Route::patch('/inventory/listings/{listing}', [InventoryController::class, 'toggleListing'])->name('inventory.listings.toggle');

    Route::get('/orders', [OrderController::class, 'index'])->name('orders.index');
    Route::post('/orders/sync-all', [OrderController::class, 'syncAll'])->name('orders.sync-all');
    Route::get('/orders/{order}', [OrderController::class, 'show'])->name('orders.show');
    Route::post('/orders/{order}/ship', [OrderController::class, 'ship'])->name('orders.ship');

    Route::get('/customers', [CustomerController::class, 'index'])->name('customers.index');
    Route::post('/customers/recalculate-rfm', [CustomerController::class, 'recalculateRfm'])->name('customers.recalculate-rfm');
    Route::get('/customers/{customer}', [CustomerController::class, 'show'])->name('customers.show');
    Route::post('/customers/{customer}/ai-insight', [CustomerController::class, 'aiInsight'])->name('customers.ai-insight');

    Route::get('/sync-logs', [SyncLogController::class, 'index'])->name('sync-logs.index');

    Route::get('/settings', [SettingsController::class, 'index'])->name('settings.index');
    Route::put('/settings', [SettingsController::class, 'update'])->name('settings.update');
});
