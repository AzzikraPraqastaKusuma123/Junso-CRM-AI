<?php

use App\Http\Controllers\Agents\AffiliateAgentController;
use App\Http\Controllers\Agents\ContentAgentController;
use App\Http\Controllers\Agents\DataReminderController;
use App\Http\Controllers\Agents\LiveNoticeController;
use App\Http\Controllers\Agents\MarketplaceAgentController;
use App\Http\Controllers\Agents\QcAgentController;
use App\Http\Controllers\Agents\ScheduleAgentController;
use App\Http\Controllers\Agents\UploadContentController;
use Illuminate\Support\Facades\Route;

/*
 * SOP Zikra: tiga agen AI dan QC Pesanan dan Komplain. Dimuat di dalam grup
 * auth di web.php, jadi semua peran yang login bisa membuka. Agen hanya memberi
 * draf dan peringatan: tidak meloloskan QC, tidak refund, tidak mengirim pesan,
 * tidak posting, dan tidak mengubah harga atau iklan.
 */
Route::prefix('/agen')->middleware('throttle:120,1')->group(function (): void {
    Route::get('/marketplace', [MarketplaceAgentController::class, 'index'])->name('agents.marketplace');
    Route::post('/marketplace/import', [MarketplaceAgentController::class, 'import'])->middleware('throttle:20,1')->name('agents.marketplace.import');
    Route::post('/marketplace/summary', [MarketplaceAgentController::class, 'summary'])->middleware('throttle:10,1')->name('agents.marketplace.summary');
    Route::get('/marketplace/template', [MarketplaceAgentController::class, 'template'])->name('agents.marketplace.template');
    Route::get('/marketplace/report', [MarketplaceAgentController::class, 'report'])->name('agents.marketplace.report');

    Route::get('/operasional', [AffiliateAgentController::class, 'index'])->name('agents.operations');
    Route::post('/operasional/contacts', [AffiliateAgentController::class, 'store'])->middleware('throttle:60,1')->name('agents.operations.store');
    Route::post('/operasional/contacts/{contact}/responded', [AffiliateAgentController::class, 'responded'])->name('agents.operations.responded');
    Route::post('/operasional/contacts/{contact}/follow-up', [AffiliateAgentController::class, 'followUp'])->name('agents.operations.follow-up');
    Route::patch('/operasional/contacts/{contact}', [AffiliateAgentController::class, 'update'])->name('agents.operations.update');
    Route::delete('/operasional/contacts/{contact}', [AffiliateAgentController::class, 'destroy'])->name('agents.operations.destroy');
    Route::post('/operasional/contacts/{contact}/draft', [AffiliateAgentController::class, 'draft'])->middleware('throttle:20,1')->name('agents.operations.draft');
    Route::get('/operasional/report', [AffiliateAgentController::class, 'report'])->name('agents.operations.report');
    Route::post('/operasional/screen', [AffiliateAgentController::class, 'screen'])->middleware('throttle:10,1')->name('agents.operations.screen');
    Route::post('/operasional/forms/creator-screenshot', [AffiliateAgentController::class, 'addCreatorShot'])->middleware('throttle:5,1')->name('agents.operations.creator-shot');
    Route::post('/operasional/screenings/{screening}/decide', [AffiliateAgentController::class, 'decide'])->name('agents.operations.decide');
    Route::post('/operasional/screenings/{screening}/message', [AffiliateAgentController::class, 'screeningMessage'])->middleware('throttle:20,1')->name('agents.operations.message');

    Route::get('/konten', [ContentAgentController::class, 'index'])->name('agents.content');
    Route::post('/konten/generate', [ContentAgentController::class, 'generate'])->middleware('throttle:15,1')->name('agents.content.generate');
    Route::post('/konten', [ContentAgentController::class, 'store'])->name('agents.content.store');
    Route::put('/konten/{brief}', [ContentAgentController::class, 'update'])->name('agents.content.update');
    Route::post('/konten/{brief}/status', [ContentAgentController::class, 'advance'])->name('agents.content.advance');
    Route::delete('/konten/{brief}', [ContentAgentController::class, 'destroy'])->name('agents.content.destroy');

    Route::get('/qc', [QcAgentController::class, 'index'])->name('agents.qc');
    Route::post('/qc/packages', [QcAgentController::class, 'store'])->name('agents.qc.store');
    Route::post('/qc/packages/{package}/start', [QcAgentController::class, 'start'])->name('agents.qc.start');
    Route::post('/qc/packages/{package}/check', [QcAgentController::class, 'check'])->name('agents.qc.check');
    Route::post('/qc/packages/{package}/pass', [QcAgentController::class, 'pass'])->name('agents.qc.pass');
    Route::post('/qc/import', [QcAgentController::class, 'importOrders'])->middleware('throttle:10,1')->name('agents.qc.import');
    Route::post('/qc/packages/{package}/assign', [QcAgentController::class, 'assign'])->name('agents.qc.assign');
    Route::post('/qc/packages/{package}/hold', [QcAgentController::class, 'hold'])->name('agents.qc.hold');
    Route::post('/qc/packages/{package}/label', [QcAgentController::class, 'label'])->name('agents.qc.label');
    Route::post('/qc/packages/{package}/handover', [QcAgentController::class, 'handover'])->name('agents.qc.handover');
    Route::get('/qc/packages/{package}/proof', [QcAgentController::class, 'proof'])->name('agents.qc.proof');
    Route::post('/qc/complaints', [QcAgentController::class, 'storeComplaint'])->name('agents.qc.complaints.store');
    Route::patch('/qc/complaints/{complaint}', [QcAgentController::class, 'updateComplaint'])->name('agents.qc.complaints.update');
    Route::post('/qc/demo', [QcAgentController::class, 'seedDemo'])->middleware('throttle:6,1')->name('agents.qc.demo');
    Route::delete('/qc/demo', [QcAgentController::class, 'clearDemo'])->name('agents.qc.demo.clear');
    Route::post('/qc/settings', [QcAgentController::class, 'settings'])->name('agents.qc.settings');
    Route::get('/qc/report', [QcAgentController::class, 'report'])->name('agents.qc.report');

    // Upload Konten: satu upload untuk Meta dan TikTok dengan format, tanggal, dan jam per platform.
    Route::get('/upload', [UploadContentController::class, 'index'])->name('agents.upload');
    // Potongan unggahan punya hitungan sendiri: video 200 MB bisa lebih dari 100 potongan per menit.
    Route::post('/upload/chunk', [UploadContentController::class, 'chunk'])->withoutMiddleware('throttle:120,1')->middleware('throttle:900,1,upload-chunk')->name('agents.upload.chunk');
    Route::post('/upload/draft', [UploadContentController::class, 'draft'])->middleware('throttle:10,1,upload-draft')->name('agents.upload.draft');
    // Form Buat konten: caption dan jam diisi tim, tombol Tulis dengan AI, dan saran jam dari data views.
    Route::post('/upload/compose', [UploadContentController::class, 'compose'])->middleware('throttle:10,1,upload-compose')->name('agents.upload.compose');
    Route::post('/upload/ai-caption', [UploadContentController::class, 'aiCaption'])->middleware('throttle:12,1,upload-ai')->name('agents.upload.ai-caption');
    Route::get('/upload/suggest-times', [UploadContentController::class, 'suggestTimes'])->middleware('throttle:30,1,upload-suggest')->name('agents.upload.suggest-times');
    Route::get('/upload/calendar', [UploadContentController::class, 'calendar'])->middleware('throttle:60,1,upload-calendar')->name('agents.upload.calendar');
    Route::get('/upload/library', [UploadContentController::class, 'library'])->middleware('throttle:60,1,upload-library')->name('agents.upload.library');
    Route::get('/upload/library/file', [UploadContentController::class, 'libraryFile'])->withoutMiddleware('throttle:120,1')->middleware('throttle:600,1,upload-library-file')->name('agents.upload.library.file');
    Route::post('/upload/library/use', [UploadContentController::class, 'libraryUse'])->middleware('throttle:30,1,upload-library-use')->name('agents.upload.library.use');
    Route::get('/upload/analytics', [UploadContentController::class, 'analytics'])->middleware('throttle:30,1,upload-analytics')->name('agents.upload.analytics');
    // Pengingat isi data di Beranda: fitur yang datanya masih kosong.
    Route::get('/pengingat-data', DataReminderController::class)->middleware('throttle:30,1,data-reminder')->name('agents.data-reminders');
    // Laporan konten mingguan: data, catatan AI berupa draf, dan unduhan Excel.
    Route::get('/upload/report', [UploadContentController::class, 'report'])->middleware('throttle:30,1,upload-report')->name('agents.upload.report');
    Route::post('/upload/report/note', [UploadContentController::class, 'reportNote'])->middleware('throttle:6,1,upload-report-note')->name('agents.upload.report.note');
    Route::get('/upload/report/export', [UploadContentController::class, 'reportExport'])->middleware('throttle:10,1,upload-report-export')->name('agents.upload.report.export');
    Route::get('/upload/temp', [UploadContentController::class, 'tempMedia'])->withoutMiddleware('throttle:120,1')->middleware('throttle:300,1,upload-temp')->name('agents.upload.temp');
    Route::put('/upload/slots/{slot}', [UploadContentController::class, 'updateSlot'])->name('agents.upload.slot.update');
    Route::post('/upload/slots/{slot}/approve', [UploadContentController::class, 'approve'])->middleware('throttle:30,1')->name('agents.upload.slot.approve');
    Route::get('/upload/plans/{plan}/media/{index}', [UploadContentController::class, 'planMedia'])->whereNumber('index')->name('agents.upload.media');
    Route::get('/upload/spreadsheet', [UploadContentController::class, 'spreadsheet'])->middleware('throttle:20,1')->name('agents.upload.spreadsheet');
    Route::post('/upload/sheets', [UploadContentController::class, 'saveSheet'])->middleware('throttle:10,1')->name('agents.upload.sheets');
    Route::post('/upload/sheets/sync', [UploadContentController::class, 'syncSheet'])->middleware('throttle:10,1')->name('agents.upload.sheets.sync');
    Route::post('/upload/tiktok-draft', [UploadContentController::class, 'tiktokDraft'])->name('agents.upload.tiktok-draft');

    // Jadwal AI: draf caption dan jam per platform, disetujui tim, diposting mesin Content Planner.
    Route::get('/jadwal', [ScheduleAgentController::class, 'index'])->name('agents.schedule');
    Route::post('/jadwal/draft', [ScheduleAgentController::class, 'draft'])->middleware('throttle:10,1')->name('agents.schedule.draft');
    Route::get('/jadwal/suggest', [ScheduleAgentController::class, 'suggest'])->middleware('throttle:60,1')->name('agents.schedule.suggest');
    Route::get('/jadwal/tiktok-creator', [ScheduleAgentController::class, 'tiktokCreator'])->middleware('throttle:15,1')->name('agents.schedule.tiktok');
    Route::put('/jadwal/slots/{slot}', [ScheduleAgentController::class, 'updateSlot'])->name('agents.schedule.slot.update');
    Route::post('/jadwal/slots/{slot}/approve', [ScheduleAgentController::class, 'approve'])->middleware('throttle:30,1')->name('agents.schedule.slot.approve');
    Route::post('/jadwal/slots/{slot}/reject', [ScheduleAgentController::class, 'reject'])->name('agents.schedule.slot.reject');
    Route::post('/jadwal/plans/{plan}/stats', [ScheduleAgentController::class, 'stats'])->middleware('throttle:10,1')->name('agents.schedule.stats');
    Route::get('/jadwal/plans/{plan}/images/{index}', [ScheduleAgentController::class, 'planImage'])->whereNumber('index')->name('agents.schedule.plan.image');
    Route::post('/jadwal/broadcasts/{broadcast}/retry', [LiveNoticeController::class, 'retryBroadcast'])->middleware('throttle:20,1')->name('agents.broadcast.retry');
    Route::post('/jadwal/broadcasts/{broadcast}/cancel', [LiveNoticeController::class, 'cancelBroadcast'])->name('agents.broadcast.cancel');

    // Pengumuman LIVE ke pengikut: 3 jam sebelum, 30 menit sebelum, dan saat LIVE dimulai.
    Route::post('/jadwal/live/{schedule}/draft', [LiveNoticeController::class, 'draft'])->middleware('throttle:10,1')->name('agents.live.draft');
    Route::put('/jadwal/live-notices/{notice}', [LiveNoticeController::class, 'update'])->name('agents.live.update');
    Route::post('/jadwal/live-notices/{notice}/poster', [LiveNoticeController::class, 'poster'])->middleware('throttle:20,1')->name('agents.live.poster.upload');
    Route::get('/jadwal/live-notices/{notice}/poster', [LiveNoticeController::class, 'posterImage'])->name('agents.live.poster');
    Route::post('/jadwal/live-notices/{notice}/approve', [LiveNoticeController::class, 'approve'])->middleware('throttle:20,1')->name('agents.live.approve');
    Route::post('/jadwal/live-notices/{notice}/announce', [LiveNoticeController::class, 'announce'])->middleware('throttle:10,1')->name('agents.live.announce');
    Route::post('/jadwal/live-notices/{notice}/cancel', [LiveNoticeController::class, 'cancel'])->name('agents.live.cancel');

    // Sambungan Threads: khusus Administrator, sama seperti sambungan Meta.
    Route::middleware('role:administrator')->group(function (): void {
        Route::get('/jadwal/threads/connect', [ScheduleAgentController::class, 'connectThreads'])->name('threads.connect');
        Route::get('/jadwal/threads/callback', [ScheduleAgentController::class, 'threadsCallback'])->name('threads.callback');
        Route::delete('/jadwal/threads', [ScheduleAgentController::class, 'disconnectThreads'])->name('threads.disconnect');
    });
});

// Server Threads mengambil video lewat tautan bertanda tangan yang berlaku 3 jam, tanpa login.
Route::get('/media/threads/{socialPost}', [ScheduleAgentController::class, 'threadsVideo'])
    ->withoutMiddleware(['auth', 'role'])
    ->middleware(['signed', 'throttle:30,1'])
    ->name('threads.video');

// Server Instagram, Facebook, Threads, dan TikTok mengambil gambar postingan lewat tautan bertanda tangan, tanpa login.
Route::get('/media/siaran/{socialBroadcast}/{index}', [ScheduleAgentController::class, 'broadcastImage'])
    ->whereNumber('index')
    ->withoutMiddleware(['auth', 'role'])
    ->middleware(['signed', 'throttle:60,1'])
    ->name('broadcast.image');
