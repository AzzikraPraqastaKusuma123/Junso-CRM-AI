<?php

use App\Http\Controllers\AttendanceController;
use Illuminate\Support\Facades\Route;

/*
 * Absensi kehadiran karyawan. Semua peran yang login bisa membuka halaman; isi dan aksi
 * dibatasi di AttendanceController: absen untuk akun wajib absen, Tim untuk Owner dan reviewer,
 * Kontrol untuk Administrator dan pemegang izin Kelola Kontrol Absensi.
 */
Route::middleware(['auth', 'role'])->prefix('/absensi')->name('attendance.')->group(function (): void {
    Route::get('/', [AttendanceController::class, 'index'])->middleware('throttle:120,1')->name('index');
    Route::get('/ringkas', [AttendanceController::class, 'summary'])->middleware('throttle:60,1')->name('summary');
    Route::post('/masuk', [AttendanceController::class, 'checkIn'])->middleware('throttle:10,1')->name('check-in');
    Route::post('/pulang', [AttendanceController::class, 'checkOut'])->middleware('throttle:10,1')->name('check-out');
    Route::post('/pengajuan', [AttendanceController::class, 'storeRequest'])->middleware('throttle:10,1')->name('requests.store');
    Route::get('/tantangan', [AttendanceController::class, 'challenge'])->middleware('throttle:30,1')->name('challenge');
    Route::post('/jam-pulang', [AttendanceController::class, 'storeCheckoutFix'])->middleware('throttle:10,1')->name('checkout-fix.store');
    Route::post('/jam-pulang/{checkoutRequest}/putuskan', [AttendanceController::class, 'decideCheckoutFix'])->middleware('throttle:60,1')->name('checkout-fix.decide');
    Route::post('/keamanan/absen/{record}', [AttendanceController::class, 'recordSecurity'])->middleware('throttle:30,1')->name('security.record');
    Route::post('/keamanan/akun/{user}', [AttendanceController::class, 'userSecurity'])->middleware('throttle:30,1')->name('security.user');
    Route::get('/wajah/{user}', [AttendanceController::class, 'facePhoto'])->middleware('throttle:120,1')->name('face');
    Route::post('/pet', [AttendanceController::class, 'updatePet'])->middleware('throttle:30,1')->name('pet.update');
    Route::post('/pet/tetaskan', [AttendanceController::class, 'hatchPet'])->middleware('throttle:15,1')->name('pet.hatch');
    Route::post('/pet/makan', [AttendanceController::class, 'feedPet'])->middleware('throttle:15,1')->name('pet.feed');
    Route::get('/foto/{record}/{kind}', [AttendanceController::class, 'photo'])->whereIn('kind', ['in', 'out'])->middleware('throttle:300,1')->name('photo');
    Route::get('/lampiran/{attendanceRequest}', [AttendanceController::class, 'attachment'])->middleware('throttle:120,1')->name('attachment');
    Route::get('/patokan/{location}', [AttendanceController::class, 'reference'])->middleware('throttle:120,1')->name('reference');

    Route::post('/review/{record}', [AttendanceController::class, 'decideReview'])->middleware('throttle:60,1')->name('review.decide');
    Route::post('/pengajuan/{attendanceRequest}/putuskan', [AttendanceController::class, 'decideRequest'])->middleware('throttle:60,1')->name('requests.decide');
    Route::get('/ekspor', [AttendanceController::class, 'export'])->middleware('throttle:20,1')->name('export');
    Route::get('/ekspor-excel', [AttendanceController::class, 'exportExcel'])->middleware('throttle:20,1')->name('export-excel');
    Route::post('/analisis-ai', [AttendanceController::class, 'insight'])->middleware('throttle:6,1')->name('insight');
    // Titik real time selama jam kerja: HP mengirim paling sering tiap 10 detik, Owner membaca peta tiap 15 detik.
    Route::post('/lokasi-langsung', [AttendanceController::class, 'livePing'])->middleware('throttle:30,1')->name('live.ping');
    Route::get('/peta-langsung', [AttendanceController::class, 'liveBoard'])->middleware('throttle:120,1')->name('live.board');
    Route::get('/story/{user}', [AttendanceController::class, 'story'])->middleware('throttle:120,1')->name('story');
    Route::get('/rekap/{user}', [AttendanceController::class, 'recap'])->middleware('throttle:120,1')->name('recap');

    Route::prefix('/kontrol')->middleware('throttle:60,1')->group(function (): void {
        Route::post('/aturan', [AttendanceController::class, 'updateSettings'])->name('settings.update');
        Route::post('/lokasi', [AttendanceController::class, 'storeLocation'])->name('locations.store');
        Route::post('/lokasi/{location}', [AttendanceController::class, 'updateLocation'])->name('locations.update');
        Route::delete('/lokasi/{location}', [AttendanceController::class, 'destroyLocation'])->name('locations.destroy');
        Route::post('/lokasi/{location}/patokan', [AttendanceController::class, 'addReference'])->name('locations.reference.add');
        Route::delete('/lokasi/{location}/patokan/{index}', [AttendanceController::class, 'removeReference'])->whereNumber('index')->name('locations.reference.remove');
        Route::post('/libur', [AttendanceController::class, 'storeHoliday'])->name('holidays.store');
        Route::delete('/libur/{holiday}', [AttendanceController::class, 'destroyHoliday'])->name('holidays.destroy');
        Route::post('/jadwal-khusus', [AttendanceController::class, 'updateOverride'])->name('overrides.update');
        Route::post('/koreksi', [AttendanceController::class, 'manual'])->name('manual');
        Route::post('/baca-maps', [AttendanceController::class, 'parseMaps'])->middleware('throttle:20,1')->name('parse-maps');
    });
});
