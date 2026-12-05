<?php

use App\Http\Controllers\AdminDashboardController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\ChannelController;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\DailyTaskController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\FinanceErpController;
use App\Http\Controllers\InventoryController;
use App\Http\Controllers\KaryawanDashboardController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\SalesAnalyticsController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\SyncLogController;
use App\Http\Controllers\UserManagementController;
use App\Http\Controllers\WarehouseErpController;
use App\Http\Controllers\WebhookController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// Inbound webhooks (CSRF dikecualikan di bootstrap/app.php, divalidasi via HMAC signature).
Route::post('/webhooks/junso', [WebhookController::class, 'junso'])->name('webhooks.junso');
Route::post('/webhooks/shopee', [WebhookController::class, 'shopee'])->name('webhooks.shopee');
Route::post('/webhooks/tiktok', [WebhookController::class, 'tiktok'])->name('webhooks.tiktok');

// Gambar CAPTCHA sekali pakai untuk halaman login.
Route::get('/auth/captcha', [AuthController::class, 'captcha'])->name('auth.captcha');

Route::middleware('guest')->group(function (): void {
    Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
    Route::post('/login', [AuthController::class, 'login'])->name('login.store');
});

Route::middleware(['auth', 'role'])->group(function (): void {
    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');

    // Arahkan otomatis ke halaman khusus tiap role (/admin, /owner, /karyawan).
    Route::get('/', function (Request $request) {
        return redirect()->route($request->user()->userRole()->homeRouteName());
    })->name('dashboard');

    Route::get('/account/security', [UserManagementController::class, 'security'])->name('account.security');
    Route::post('/account/profile', [UserManagementController::class, 'updateOwnProfile'])->name('account.profile');
    Route::put('/account/password', [UserManagementController::class, 'updateOwnPassword'])->name('account.password');
    Route::get('/users/{user}/avatar', [UserManagementController::class, 'showAvatar'])->name('users.avatar.show');

    // ------------------------------------------------------------------
    // 1. WORKSPACE ADMINISTRATOR (IT, Keamanan, User, API Key & Webhook)
    // ------------------------------------------------------------------
    Route::middleware('role:administrator')->group(function (): void {
        Route::get('/admin', [AdminDashboardController::class, 'index'])->name('admin.dashboard');

        Route::get('/users', [UserManagementController::class, 'index'])->name('users.index');
        Route::post('/users', [UserManagementController::class, 'store'])->name('users.store');
        Route::patch('/users/{user}', [UserManagementController::class, 'update'])->name('users.update');
        Route::post('/users/{user}/reset-password', [UserManagementController::class, 'resetPassword'])->name('users.reset-password');
        Route::delete('/users/{user}', [UserManagementController::class, 'destroy'])->name('users.destroy');

        Route::get('/settings', [SettingsController::class, 'index'])->name('settings.index');
        Route::put('/settings', [SettingsController::class, 'update'])->name('settings.update');

        Route::get('/channels', [ChannelController::class, 'index'])->name('channels.index');
        Route::get('/channels/shopee/callback', [ChannelController::class, 'shopeeCallback'])->name('channels.shopee.callback');
        Route::get('/channels/tiktok/callback', [ChannelController::class, 'tiktokCallback'])->name('channels.tiktok.callback');
        Route::post('/channels/sync-all', [ChannelController::class, 'syncAll'])->name('channels.sync-all');
        Route::patch('/channels/{channel}', [ChannelController::class, 'update'])->name('channels.update');
        Route::post('/channels/{channel}/test', [ChannelController::class, 'test'])->name('channels.test');
        Route::post('/channels/{channel}/refresh-token', [ChannelController::class, 'refreshToken'])->name('channels.refresh-token');
        Route::post('/channels/{channel}/sync-products', [ChannelController::class, 'syncProducts'])->name('channels.sync-products');
        Route::post('/channels/{channel}/sync-orders', [ChannelController::class, 'syncOrders'])->name('channels.sync-orders');
        Route::post('/channels/{channel}/sync-customers', [ChannelController::class, 'syncCustomers'])->name('channels.sync-customers');
        Route::post('/channels/{channel}/push-stock', [ChannelController::class, 'pushStock'])->name('channels.push-stock');
        Route::post('/channels/{channel}/simulate-order', [ChannelController::class, 'simulateOrder'])->name('channels.simulate-order');

        Route::get('/sync-logs', [SyncLogController::class, 'index'])->name('sync-logs.index');
    });

    // ------------------------------------------------------------------
    // 2. WORKSPACE OWNER (Laporan Omzet Harian/Bulanan/Tahunan, Diagram, AI & Delegasi)
    // ------------------------------------------------------------------
    Route::middleware('role:owner')->group(function (): void {
        Route::get('/owner', [DashboardController::class, 'index'])->name('owner.dashboard');
        Route::post('/ai-summary', [DashboardController::class, 'aiSummary'])->name('dashboard.ai-summary');
        Route::get('/reports/export', [DashboardController::class, 'exportCsv'])->name('reports.export');
        Route::get('/owner/audit', [UserManagementController::class, 'ownerAudit'])->name('owner.audit');

        Route::post('/tasks', [DailyTaskController::class, 'store'])->name('tasks.store');
        Route::post('/tasks/{dailyTask}/repeat-today', [DailyTaskController::class, 'duplicateToday'])->name('tasks.repeat-today');
        Route::patch('/tasks/{dailyTask}/pin', [DailyTaskController::class, 'togglePin'])->name('tasks.pin');
        Route::delete('/tasks/{dailyTask}', [DailyTaskController::class, 'destroy'])->name('tasks.destroy');
        Route::post('/inventory/skus', [InventoryController::class, 'storeSku'])->name('inventory.skus.store');
        Route::put('/inventory/skus/{masterSku}', [InventoryController::class, 'updateSku'])->name('inventory.skus.update');
        Route::get('/inventory/export-accurate', [InventoryController::class, 'exportAccurateCsv'])->name('inventory.accurate.export');
        Route::post('/inventory/import-accurate', [InventoryController::class, 'importAccurateCsv'])->name('inventory.accurate.import');
        Route::post('/inventory/skus/{masterSku}/listings', [InventoryController::class, 'linkListing'])->name('inventory.listings.store');
        Route::patch('/inventory/listings/{listing}', [InventoryController::class, 'toggleListing'])->name('inventory.listings.toggle');
        Route::post('/inventory/push-all-web', [InventoryController::class, 'pushAllWeb'])->name('inventory.push-all-web');

        Route::get('/finance', [FinanceErpController::class, 'index'])->name('finance.index');
        Route::post('/finance/expenses', [FinanceErpController::class, 'storeExpense'])->name('finance.expenses.store');
        Route::delete('/finance/expenses/{expense}', [FinanceErpController::class, 'destroyExpense'])->name('finance.expenses.destroy');
        Route::put('/finance/sku-costs', [FinanceErpController::class, 'updateSkuCosts'])->name('finance.sku-costs.update');

        Route::post('/warehouse/purchase-orders', [WarehouseErpController::class, 'storePo'])->name('warehouse.po.store');
        Route::patch('/warehouse/purchase-orders/{purchaseOrder}/cancel', [WarehouseErpController::class, 'cancelPo'])->name('warehouse.po.cancel');
        Route::post('/warehouse/opnames', [WarehouseErpController::class, 'storeOpname'])->name('warehouse.opname.store');
        Route::post('/warehouse/opnames/{stockOpname}/approve', [WarehouseErpController::class, 'approveOpname'])->name('warehouse.opname.approve');

        Route::post('/orders/manual', [OrderController::class, 'storeManual'])->name('orders.manual.store');
        Route::post('/orders/import-csv', [OrderController::class, 'importCsv'])->name('orders.import-csv');
        Route::get('/orders/template-csv', [OrderController::class, 'exportOrderTemplate'])->name('orders.template-csv');
        Route::post('/orders/channels/{channel}/simulate', [OrderController::class, 'simulateMarketplaceOrder'])->name('orders.channels.simulate');
        Route::post('/sales-analytics/tasks', [SalesAnalyticsController::class, 'createTask'])->name('sales-analytics.tasks.store');

        Route::post('/orders/channels/{channel}/link-skus', [OrderController::class, 'linkChannelSkus'])->name('orders.channels.link-skus');
    });

    // ------------------------------------------------------------------
    // 3. WORKSPACE KARYAWAN (Operasional Harian, Packing, Stok & CRM tanpa Omzet)
    // ------------------------------------------------------------------
    Route::middleware('role:karyawan')->group(function (): void {
        Route::get('/karyawan', [KaryawanDashboardController::class, 'index'])->name('karyawan.dashboard');
    });

    // Modul Tugas Harian & Operasional Lapangan bersama Owner & Karyawan (diblokir untuk Administrator).
    Route::middleware('role:owner,karyawan')->group(function (): void {
        Route::get('/tasks', [DailyTaskController::class, 'index'])->name('tasks.index');
        Route::patch('/tasks/{dailyTask}/status', [DailyTaskController::class, 'updateStatus'])->name('tasks.status');
        Route::post('/tasks/{dailyTask}/messages', [DailyTaskController::class, 'storeMessage'])->name('tasks.messages.store');
        Route::post('/tasks/{dailyTask}/read', [DailyTaskController::class, 'markRead'])->name('tasks.read');
        Route::get('/tasks/{dailyTask}/messages/{message}/attachment', [DailyTaskController::class, 'showAttachment'])->name('tasks.attachments.show');

        Route::get('/orders', [OrderController::class, 'index'])->name('orders.index');
        Route::post('/orders/sync-all', [OrderController::class, 'syncAll'])->name('orders.sync-all');
        Route::get('/orders/{order}', [OrderController::class, 'show'])->name('orders.show');
        Route::post('/orders/{order}/ship', [OrderController::class, 'ship'])->name('orders.ship');

        Route::get('/inventory', [InventoryController::class, 'index'])->name('inventory.index');
        Route::post('/inventory/skus/{masterSku}/adjust', [InventoryController::class, 'adjustStock'])->name('inventory.skus.adjust');
        Route::post('/inventory/skus/{masterSku}/push', [InventoryController::class, 'pushStock'])->name('inventory.skus.push');

        Route::get('/warehouse', [WarehouseErpController::class, 'index'])->name('warehouse.index');
        Route::post('/warehouse/purchase-orders/{purchaseOrder}/receive', [WarehouseErpController::class, 'receivePo'])->name('warehouse.po.receive');
        Route::post('/warehouse/opnames/{stockOpname}/submit', [WarehouseErpController::class, 'submitOpname'])->name('warehouse.opname.submit');

        // Analisis Penjualan, Live & Konten (rupiah hanya untuk Owner, diatur di controller).
        Route::get('/sales-analytics', [SalesAnalyticsController::class, 'index'])->name('sales-analytics.index');
        Route::get('/sales-analytics/template/{type}', [SalesAnalyticsController::class, 'template'])->name('sales-analytics.template');
        Route::post('/sales-analytics/import', [SalesAnalyticsController::class, 'import'])->name('sales-analytics.import');
        Route::post('/sales-analytics/live', [SalesAnalyticsController::class, 'storeLive'])->name('sales-analytics.live.store');
        Route::put('/sales-analytics/live/{liveSession}', [SalesAnalyticsController::class, 'updateLive'])->name('sales-analytics.live.update');
        Route::delete('/sales-analytics/live/{liveSession}', [SalesAnalyticsController::class, 'destroyLive'])->name('sales-analytics.live.destroy');
        Route::post('/sales-analytics/content', [SalesAnalyticsController::class, 'storeContent'])->name('sales-analytics.content.store');
        Route::put('/sales-analytics/content/{contentPost}', [SalesAnalyticsController::class, 'updateContent'])->name('sales-analytics.content.update');
        Route::delete('/sales-analytics/content/{contentPost}', [SalesAnalyticsController::class, 'destroyContent'])->name('sales-analytics.content.destroy');

        Route::get('/customers', [CustomerController::class, 'index'])->name('customers.index');
        Route::post('/customers/recalculate-rfm', [CustomerController::class, 'recalculateRfm'])->name('customers.recalculate-rfm');
        Route::get('/customers/{customer}', [CustomerController::class, 'show'])->name('customers.show');
        Route::post('/customers/{customer}/ai-insight', [CustomerController::class, 'aiInsight'])->name('customers.ai-insight');
    });
});
