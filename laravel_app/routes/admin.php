<?php

use App\Http\Controllers\Admin\BrandingController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\HeroBannerController;
use App\Http\Controllers\Admin\MemberController;
use App\Http\Controllers\Admin\MembershipController;
use App\Http\Controllers\Admin\OrderController;
use App\Http\Controllers\Admin\PageController;
use App\Http\Controllers\Admin\ProductController;
use App\Http\Controllers\Admin\ReportController;
use App\Http\Controllers\Admin\SettingController;
use App\Http\Controllers\Admin\TestimonialController;
use App\Http\Controllers\Admin\VoucherController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Routes admin — prefix /admin, middleware auth + admin (CLAUDE.md)
|--------------------------------------------------------------------------
| Halaman: Dashboard, Products, Orders, Members, Reports, Settings.
| Saat ini: Dashboard + Pesanan. Modul lain menyusul per fase.
*/

Route::middleware(['auth', 'verified', 'admin'])
    ->prefix('admin')
    ->name('admin.')
    ->group(function () {
        Route::get('/', DashboardController::class)->name('dashboard');

        Route::get('products', [ProductController::class, 'index'])->name('products.index');
        Route::get('products/create', [ProductController::class, 'create'])->name('products.create');
        Route::post('products', [ProductController::class, 'store'])->name('products.store');
        Route::get('products/{product}/edit', [ProductController::class, 'edit'])->name('products.edit');
        Route::post('products/{product}', [ProductController::class, 'update'])->name('products.update');
        Route::delete('products/{product}', [ProductController::class, 'destroy'])->name('products.destroy');

        Route::get('orders', [OrderController::class, 'index'])->name('orders.index');
        Route::get('orders/{order}', [OrderController::class, 'show'])->name('orders.show');
        Route::get('orders/{order}/proof/{proof}', [OrderController::class, 'proof'])->name('orders.proof');
        Route::post('orders/{order}/accept', [OrderController::class, 'acceptPayment'])->name('orders.accept');
        Route::post('orders/{order}/reject', [OrderController::class, 'rejectPayment'])->name('orders.reject');
        Route::post('orders/{order}/ship', [OrderController::class, 'ship'])->name('orders.ship');
        Route::post('orders/{order}/complete', [OrderController::class, 'complete'])->name('orders.complete');
        Route::post('orders/{order}/cancel', [OrderController::class, 'cancel'])->name('orders.cancel');
        Route::get('orders/{order}/label', [OrderController::class, 'label'])->name('orders.label');

        Route::get('members', [MemberController::class, 'index'])->name('members.index');
        Route::get('members/{member}', [MemberController::class, 'show'])->name('members.show');
        Route::post('members/{member}/points', [MemberController::class, 'adjustPoints'])->name('members.points');

        Route::get('memberships', [MembershipController::class, 'index'])->name('memberships.index');
        Route::get('memberships/{membership}', [MembershipController::class, 'show'])->name('memberships.show');
        Route::post('memberships/{membership}/activate', [MembershipController::class, 'activate'])->name('memberships.activate');
        Route::post('memberships/{membership}/reject', [MembershipController::class, 'reject'])->name('memberships.reject');

        // Halaman statis kustom (CMS sederhana) — URL publik di root /{slug}.
        Route::get('pages', [PageController::class, 'index'])->name('pages.index');
        Route::get('pages/create', [PageController::class, 'create'])->name('pages.create');
        Route::post('pages', [PageController::class, 'store'])->name('pages.store');
        Route::get('pages/{page}/edit', [PageController::class, 'edit'])->name('pages.edit');
        Route::post('pages/{page}', [PageController::class, 'update'])->name('pages.update');
        Route::delete('pages/{page}', [PageController::class, 'destroy'])->name('pages.destroy');

        // Testimoni pelanggan (before/after) — tampil di home & halaman Club.
        Route::get('testimonials', [TestimonialController::class, 'index'])->name('testimonials.index');
        Route::get('testimonials/create', [TestimonialController::class, 'create'])->name('testimonials.create');
        Route::post('testimonials', [TestimonialController::class, 'store'])->name('testimonials.store');
        Route::get('testimonials/{testimonial}/edit', [TestimonialController::class, 'edit'])->name('testimonials.edit');
        Route::post('testimonials/{testimonial}', [TestimonialController::class, 'update'])->name('testimonials.update');
        Route::delete('testimonials/{testimonial}', [TestimonialController::class, 'destroy'])->name('testimonials.destroy');

        // Voucher potongan sekali pakai — batch (aturan) + kode di dalamnya.
        Route::get('vouchers', [VoucherController::class, 'index'])->name('vouchers.index');
        Route::get('vouchers/create', [VoucherController::class, 'create'])->name('vouchers.create');
        Route::post('vouchers', [VoucherController::class, 'store'])->name('vouchers.store');
        Route::get('vouchers/{batch}', [VoucherController::class, 'show'])->name('vouchers.show');
        Route::post('vouchers/{batch}', [VoucherController::class, 'update'])->name('vouchers.update');
        Route::delete('vouchers/{batch}', [VoucherController::class, 'destroy'])->name('vouchers.destroy');
        Route::get('vouchers/{batch}/export', [VoucherController::class, 'export'])->name('vouchers.export');
        Route::post('vouchers/{batch}/codes', [VoucherController::class, 'import'])->name('vouchers.import');
        Route::delete('vouchers/{batch}/codes/{voucher}', [VoucherController::class, 'destroyCode'])->name('vouchers.codes.destroy');

        Route::get('reports', [ReportController::class, 'index'])->name('reports.index');
        Route::get('reports/export', [ReportController::class, 'export'])->name('reports.export');

        Route::get('settings', [SettingController::class, 'edit'])->name('settings.edit');
        Route::get('settings/biteship-balance', [SettingController::class, 'biteshipBalance'])->name('settings.biteship-balance');
        Route::post('settings', [SettingController::class, 'update'])->name('settings.update');
        Route::post('settings/branding', [BrandingController::class, 'update'])->name('settings.branding.update');
        Route::post('settings/banners', [HeroBannerController::class, 'update'])->name('settings.banners.update');
    });
