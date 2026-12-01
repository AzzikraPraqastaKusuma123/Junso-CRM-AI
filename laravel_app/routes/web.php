<?php

use App\Http\Controllers\Account\AddressController;
use App\Http\Controllers\Account\MembershipController;
use App\Http\Controllers\Account\OrderController as AccountOrderController;
use App\Http\Controllers\Account\PointController;
use App\Http\Controllers\Settings\ProfileController;
use App\Http\Controllers\Settings\SecurityController;
use App\Http\Controllers\Shop\CartController;
use App\Http\Controllers\Shop\CatalogController;
use App\Http\Controllers\Shop\CheckoutController;
use App\Http\Controllers\Shop\ClubController;
use App\Http\Controllers\Shop\CustomPageController;
use App\Http\Controllers\Shop\HomeController;
use App\Http\Controllers\Shop\PageController;
use App\Http\Controllers\Shop\PaymentController;
use App\Http\Controllers\Shop\ProductController;
use App\Http\Controllers\Shop\SitemapController;
use App\Http\Controllers\Webhooks\BiteshipWebhookController;
use App\Http\Controllers\Webhooks\DokuWebhookController;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Support\Facades\Route;

Route::get('/', HomeController::class)->name('home');
Route::get('shop', CatalogController::class)->name('shop');
Route::get('products/{product:slug}', ProductController::class)->name('products.show');

// Cart bisa diakses guest (session) maupun member (DB) — business-rules §2.
// Mutasi keranjang ditutup untuk admin (pengelola, bukan pembeli).
Route::get('cart', [CartController::class, 'index'])->name('cart');
Route::middleware('customer')->group(function () {
    Route::post('cart/items', [CartController::class, 'store'])->name('cart.items.store');
    Route::patch('cart/items/{variant}', [CartController::class, 'update'])->name('cart.items.update');
    Route::delete('cart/items/{variant}', [CartController::class, 'destroy'])->name('cart.items.destroy');
});

// Junso Club bisa diakses guest (lihat benefit) maupun member (status & poin).
Route::get('club', ClubController::class)->name('club');

// URL lama dari materi cetak (barcode banner) — sudah telanjur dicetak,
// alihkan permanen agar tidak 404. Jangan hapus.
Route::redirect('junso-club', '/club', 301);

// SEO & halaman statis (konten final dari klien).
Route::get('sitemap.xml', SitemapController::class)->name('sitemap');
Route::get('halaman/{slug}', PageController::class)->name('page');

// Webhook status pengiriman Biteship (server-to-server, tanpa sesi/CSRF —
// dikecualikan di bootstrap/app.php, diamankan token rahasia).
Route::post('webhooks/biteship', BiteshipWebhookController::class)->name('webhooks.biteship');

// Webhook pembayaran DOKU (server-to-server, tanpa sesi/CSRF — dikecualikan
// di bootstrap/app.php, diamankan Signature — lihat DokuWebhookController).
Route::post('webhooks/doku', DokuWebhookController::class)->name('webhooks.doku');

// Area akun pelanggan (riwayat pesanan, alamat, poin) — wajib login.
Route::middleware('auth')->prefix('akun')->name('account.')->group(function () {
    Route::get('pesanan', [AccountOrderController::class, 'index'])->name('orders');
    Route::get('pesanan/{order}', [AccountOrderController::class, 'show'])->name('orders.show');
    Route::get('pesanan/{order}/bukti/{proof}', [AccountOrderController::class, 'proof'])->name('orders.proof');
    Route::post('pesanan/{order}/batal', [AccountOrderController::class, 'cancel'])->name('orders.cancel');

    Route::get('alamat', [AddressController::class, 'index'])->name('addresses');
    Route::get('alamat/cari-area', [AddressController::class, 'searchAreas'])->name('addresses.areas');
    Route::post('alamat', [AddressController::class, 'store'])->name('addresses.store');
    Route::put('alamat/{address}', [AddressController::class, 'update'])->name('addresses.update');
    Route::delete('alamat/{address}', [AddressController::class, 'destroy'])->name('addresses.destroy');
    Route::post('alamat/{address}/utama', [AddressController::class, 'setDefault'])->name('addresses.default');

    Route::get('poin', [PointController::class, 'index'])->name('points');

    // Junso Skin Club — pendaftaran & kartu. Khusus pelanggan (admin diblokir).
    Route::middleware('customer')->group(function () {
        Route::get('membership', [MembershipController::class, 'index'])->name('membership');
        Route::post('membership', [MembershipController::class, 'store'])->name('membership.store');
    });
});

// Profil & keamanan akun (sebelumnya di /settings starter-kit). Nama route
// dipertahankan (profile.*, security.*, user-password.*) agar konsisten.
Route::middleware('auth')->prefix('akun')->group(function () {
    Route::get('profil', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('profil', [ProfileController::class, 'update'])->name('profile.update');

    Route::middleware('verified')->group(function () {
        Route::delete('profil', [ProfileController::class, 'destroy'])->name('profile.destroy');

        Route::get('keamanan', [SecurityController::class, 'edit'])
            ->middleware(RequirePassword::class)
            ->name('security.edit');

        Route::put('keamanan/password', [SecurityController::class, 'update'])
            ->middleware('throttle:6,1')
            ->name('user-password.update');
    });
});

// Checkout wajib login (poin, harga khusus, gratis ongkir butuh akun) —
// business-rules §3. Guest yang menekan checkout diarahkan login, cart merge.
// `customer`: admin tidak dapat checkout (pengelola, bukan pembeli).
Route::middleware(['auth', 'customer'])->group(function () {
    Route::get('checkout', [CheckoutController::class, 'index'])->name('checkout');
    Route::post('checkout', [CheckoutController::class, 'store'])->name('checkout.store');
    Route::post('checkout/alamat', [CheckoutController::class, 'storeAddress'])->name('checkout.address.store');
    Route::get('checkout/{order}/selesai', [CheckoutController::class, 'confirmation'])->name('checkout.confirmation');
    Route::post('checkout/{order}/bukti', [PaymentController::class, 'store'])->name('payment.proof.store');
});

// Path lama starter-kit — alihkan ke area akun pelanggan.
Route::redirect('dashboard', '/akun/pesanan')->name('dashboard');

require __DIR__.'/admin.php';

// Halaman statis kustom (dikelola admin) dengan URL root /{slug}, mis.
// /daftar atau /kebijakan-kami. WAJIB terdaftar PALING AKHIR: hanya menangkap
// satu segmen huruf-kecil/angka/tanda-hubung yang tidak cocok route lain di
// atas. Slug yang menabrak route bawaan dicegah di SavePageRequest::RESERVED.
Route::get('{slug}', CustomPageController::class)
    ->where('slug', '[a-z0-9]+(?:-[a-z0-9]+)*')
    ->name('custom-page');
