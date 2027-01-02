<?php

namespace App\Http\Controllers;

use App\Enums\UserRole;
use App\Models\AttendanceCheckoutRequest;
use App\Models\AttendanceHoliday;
use App\Models\AttendanceLocation;
use App\Models\AttendancePet;
use App\Models\AttendanceProfile;
use App\Models\AttendanceRecord;
use App\Models\AttendanceRequest;
use App\Models\AttendanceWarning;
use App\Models\User;
use App\Services\Assistant\GeminiAssistant;
use App\Services\Attendance\AttendanceException;
use App\Services\Attendance\AttendanceExcelExportService;
use App\Services\Attendance\AttendanceInsightService;
use App\Services\Attendance\AttendanceLiveService;
use App\Services\Attendance\AttendancePetService;
use App\Services\Attendance\AttendancePhotoAiService;
use App\Services\Attendance\AttendanceSecurityService;
use App\Services\Attendance\AttendanceService;
use App\Services\Attendance\AttendanceSettings;
use App\Services\Attendance\AttendanceStoryService;
use App\Support\CsvSafe;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Halaman Absensi untuk tiga peran: Absen Saya untuk karyawan, Tim untuk Owner dan reviewer,
 * Kontrol untuk Administrator dan pemegang izin Kelola Kontrol Absensi.
 */
class AttendanceController extends Controller
{
    public function __construct(
        private readonly AttendanceService $attendance,
        private readonly AttendanceSettings $settings,
        private readonly AttendanceInsightService $insight,
        private readonly AttendancePhotoAiService $photoAi,
        private readonly AttendanceLiveService $live,
        private readonly AttendanceStoryService $story,
        private readonly AttendancePetService $pet,
        private readonly AttendanceExcelExportService $excel,
    ) {}

    public function index(Request $request): Response
    {
        $user = $request->user();
        $canReview = $this->attendance->canReview($user);
        $canViewTeam = $this->attendance->canViewTeam($user);
        $canManage = $this->attendance->canManage($user);
        $isSubject = $this->attendance->isSubject($user);

        $tabs = array_values(array_filter([
            $isSubject ? 'saya' : null,
            $canViewTeam ? 'tim' : null,
            $canManage ? 'kontrol' : null,
        ]));
        $tab = in_array($request->query('tab'), $tabs, true) ? (string) $request->query('tab') : ($tabs[0] ?? 'saya');
        $month = $this->monthParam($request);

        return Inertia::render('attendance/index', [
            'tab' => $tab,
            'tabs' => $tabs,
            'month' => $month->format('Y-m'),
            'serverNow' => $this->attendance->now()->toIso8601String(),
            'access' => ['review' => $canReview, 'team' => $canViewTeam, 'manage' => $canManage, 'subject' => $isSubject, 'admin' => $this->attendance->isAdmin($user)],
            'rules' => $this->publicRules(),
            'me' => $isSubject && $tab === 'saya' ? $this->mine($user, $month) : null,
            'team' => $canViewTeam && $tab === 'tim' ? $this->team($request, $month) : null,
            'control' => $canManage && $tab === 'kontrol' ? $this->control($request) : null,
        ]);
    }

    /** Ringkasan untuk kartu cepat di Beranda dan menu HP. */
    public function summary(Request $request): JsonResponse
    {
        $user = $request->user();
        $owner = $this->attendance->canDecideRequest($user) ? $this->ownerAlerts() : null;
        if (! $this->attendance->isSubject($user)) {
            return response()->json(['required' => false, 'owner' => $owner]);
        }
        $today = $this->attendance->today();
        $record = $this->attendance->recordFor($user, $today);
        $leave = $this->attendance->approvedRequestOn($user, $today);

        return response()->json([
            'required' => true,
            'owner' => $owner,
            'alert' => $this->attendance->alertState($user),
            'alert_at' => $this->attendance->lateAlertAt($user, $today)->format('H.i'),
            'live' => $this->live->activeRecord($user) !== null,
            'live_interval' => AttendanceLiveService::INTERVAL_SECONDS,
            'workday' => $this->attendance->isWorkday($today),
            'holiday' => $this->attendance->holiday($today)?->name,
            'schedule' => $this->attendance->scheduleFor($user),
            'leave' => $leave !== null ? AttendanceRequest::TYPES[$leave->type] : null,
            'record' => $record !== null ? $this->recordView($record, false) : null,
        ]);
    }

    public function checkIn(Request $request): JsonResponse
    {
        $data = $request->validate([
            'photo' => ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'max:4096'],
            'lat' => ['nullable', 'numeric', 'between:-90,90'],
            'lng' => ['nullable', 'numeric', 'between:-180,180'],
            'accuracy' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'mock' => ['nullable', 'in:0,1,true,false'],
            'source' => ['nullable', 'in:android,browser'],
            'mode' => ['nullable', 'in:office,field,wfh'],
            'reason' => ['nullable', 'string', 'max:300'],
            'device' => ['nullable', 'string', 'max:64'],
            'as_user' => ['nullable', 'integer'],
        ], [
            'photo.required' => 'Foto absen wajib diambil dari kamera.',
            'photo.mimes' => 'Foto harus berupa gambar JPG, PNG, atau WEBP.',
            'photo.max' => 'Foto terlalu besar. Coba ambil ulang.',
        ]);

        if (($switched = $this->accountSwitched($request)) !== null) {
            return $switched;
        }

        $data['in_app'] = str_contains((string) $request->userAgent(), 'JunsoNotAndroid/');
        $data['device_label'] = AttendanceSecurityService::deviceLabel($request->userAgent(), $data['in_app'] ? 'android' : (string) ($data['source'] ?? 'browser'));
        try {
            $record = $this->attendance->checkIn($request->user(), $data, $request->file('photo'), $request->ip());
        } catch (AttendanceException $e) {
            return response()->json(['message' => $e->getMessage(), 'reason' => $e->reason, 'context' => $e->context], 422);
        }

        $view = $this->recordView($record, false);
        $message = match (true) {
            $record->review_status === 'pending' => 'Absen masuk tersimpan pukul '.$view['check_in'].' WIB dan menunggu dicek Owner atau Admin.',
            $record->status === AttendanceRecord::LATE => 'Absen masuk tersimpan pukul '.$view['check_in'].' WIB. Terlambat '.$record->late_minutes.' menit.',
            default => 'Absen masuk tersimpan pukul '.$view['check_in'].' WIB. Tepat waktu.',
        }.match (true) {
            $view['evidence'] === null => '',
            $view['evidence']['score'] >= 100 => ' Skor bukti 100%: lokasi dan tulisan kantor sesuai.',
            default => ' Skor bukti '.$view['evidence']['score'].'%.'.($view['evidence']['text'] === 0 ? ' Tulisan kantor belum terbaca di foto.' : ''),
        };

        return response()->json(['message' => $message, 'record' => $view, 'live' => $this->live->activeRecord($request->user()) !== null]);
    }

    public function checkOut(Request $request): JsonResponse
    {
        $data = $request->validate([
            'photo' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp', 'max:4096'],
            'lat' => ['nullable', 'numeric', 'between:-90,90'],
            'lng' => ['nullable', 'numeric', 'between:-180,180'],
            'accuracy' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'as_user' => ['nullable', 'integer'],
        ]);
        if (($switched = $this->accountSwitched($request)) !== null) {
            return $switched;
        }
        try {
            $record = $this->attendance->checkOut($request->user(), $data, $request->file('photo'));
        } catch (AttendanceException $e) {
            return response()->json(['message' => $e->getMessage(), 'reason' => $e->reason], 422);
        }
        $view = $this->recordView($record, false);
        $extra = match (true) {
            $record->early_leave_minutes > 0 => ' Pulang '.$record->early_leave_minutes.' menit lebih awal.',
            $record->overtime_minutes > 0 => ' Lembur '.$record->overtime_minutes.' menit.',
            default => '',
        };

        if ($record->mode === 'office' && $record->check_out_zone === 'out') {
            $extra .= ' Lokasi pulang di luar zona kantor, Owner sudah diberi tahu.';
        }

        return response()->json(['message' => 'Absen pulang tersimpan pukul '.$view['check_out'].' WIB.'.$extra, 'record' => $view, 'live' => false]);
    }

    /**
     * Halaman absen menyebut akun yang sedang tampil. Bila sesi di HP ini ternyata sudah milik akun lain,
     * misalnya setelah keluar lalu masuk akun lain, absen ditolak supaya tidak tercatat di akun yang salah.
     */
    private function accountSwitched(Request $request): ?JsonResponse
    {
        $shown = $request->input('as_user');
        if ($shown === null || $shown === '' || (int) $shown === (int) $request->user()->id) {
            return null;
        }

        return response()->json([
            'message' => 'Akun yang masuk di HP ini sudah berganti, jadi absen belum disimpan. Halaman dimuat ulang, cek nama akun lalu absen lagi.',
            'reason' => 'akun_berganti',
        ], 409);
    }

    /** Tantangan gerakan acak untuk foto absen masuk, diambil setiap kali kamera dibuka. */
    public function challenge(Request $request): JsonResponse
    {
        abort_unless($this->attendance->isSubject($request->user()), 403);

        return response()->json(['text' => $this->security()->issueChallenge($request->user())]);
    }

    /** Karyawan mengajukan jam pulang untuk hari yang lupa absen pulang. */
    public function storeCheckoutFix(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'record_id' => ['required', 'integer'],
            'check_out' => ['required', 'date_format:H:i'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ], [
            'check_out.required' => 'Isi jam pulang.',
            'check_out.date_format' => 'Jam pulang tidak valid.',
            'reason.min' => 'Tulis alasan minimal 5 huruf.',
        ]);
        try {
            $this->security()->submitCheckoutFix($request->user(), (int) $data['record_id'], $data['check_out'], $data['reason']);
        } catch (AttendanceException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Pengajuan jam pulang terkirim ke Owner.');
    }

    public function decideCheckoutFix(Request $request, AttendanceCheckoutRequest $checkoutRequest): RedirectResponse
    {
        abort_unless($this->attendance->canDecideRequest($request->user()), 403, 'Pengajuan jam pulang hanya bisa diputuskan Owner.');
        $data = $request->validate(['decision' => ['required', 'in:approve,reject'], 'note' => ['nullable', 'string', 'max:500']]);
        try {
            $this->security()->decideCheckoutFix($checkoutRequest, $data['decision'], $request->user(), $data['note'] ?? null);
        } catch (AttendanceException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', $data['decision'] === 'approve' ? 'Jam pulang disetujui dan tersimpan.' : 'Pengajuan jam pulang ditolak.');
    }

    /** Dari satu absen: daftarkan HP-nya sebagai HP absen, atau jadikan fotonya foto acuan wajah. Owner dan Administrator. */
    public function recordSecurity(Request $request, AttendanceRecord $record): RedirectResponse
    {
        abort_unless($this->canSecure($request->user()), 403, 'Hanya Owner atau Administrator.');
        $data = $request->validate(['action' => ['required', 'in:register_device,set_face']]);
        try {
            if ($data['action'] === 'register_device') {
                $this->security()->registerDeviceFromRecord($record, $request->user());
            } else {
                $this->security()->setFaceFromRecord($record, $request->user());
            }
        } catch (AttendanceException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', $data['action'] === 'register_device' ? 'HP ini sekarang menjadi HP absen '.$record->user?->name.'.' : 'Foto ini sekarang menjadi foto acuan wajah '.$record->user?->name.'.');
    }

    /** Reset HP absen atau hapus foto acuan wajah satu karyawan. Owner dan Administrator. */
    public function userSecurity(Request $request, User $user): RedirectResponse
    {
        abort_unless($this->canSecure($request->user()), 403, 'Hanya Owner atau Administrator.');
        $data = $request->validate(['action' => ['required', 'in:reset_device,clear_face']]);
        try {
            if ($data['action'] === 'reset_device') {
                $this->security()->resetDevice($user, $request->user());
            } else {
                $this->security()->clearFace($user, $request->user());
            }
        } catch (AttendanceException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', $data['action'] === 'reset_device' ? 'HP absen '.$user->name.' direset. HP yang dipakai absen berikutnya otomatis terdaftar.' : 'Foto acuan wajah '.$user->name.' dihapus.');
    }

    /** Foto acuan wajah: pemiliknya, Owner, dan reviewer. */
    public function facePhoto(Request $request, User $user): BinaryFileResponse
    {
        abort_unless((int) $user->id === (int) $request->user()->id || $this->attendance->canViewTeam($request->user()), 403);

        return $this->file($this->security()->facePath($user));
    }

    public function storeRequest(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'type' => ['required', 'in:'.implode(',', array_keys(AttendanceRequest::TYPES))],
            'start_date' => ['required', 'date_format:Y-m-d'],
            'end_date' => ['required', 'date_format:Y-m-d'],
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
            'attachment' => ['nullable', 'required_if:type,sick', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
        ], [
            'reason.min' => 'Tulis alasan minimal 5 huruf.',
            'attachment.required_if' => 'Pengajuan Sakit wajib melampirkan surat sakit dari dokter atau klinik, berupa foto atau PDF.',
            'attachment.mimes' => 'Surat atau lampiran harus berupa foto JPG, PNG, WEBP, atau PDF.',
            'attachment.max' => 'Lampiran paling besar 5 MB.',
        ]);
        if (! $this->attendance->isSubject($request->user())) {
            return back()->with('error', 'Akun ini tidak termasuk daftar wajib absen.');
        }
        try {
            $this->attendance->submitRequest($request->user(), $data, $request->file('attachment'));
        } catch (AttendanceException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Pengajuan terkirim dan langsung masuk ke Owner untuk disetujui.');
    }

    /** Pecahkan telur misteri: pilih hewan unik berbeda tiap karyawan dan mulai kumpulkan poin. */
    public function hatchPet(Request $request): RedirectResponse
    {
        if (! $this->pet->enabled()) {
            return back()->with('error', 'Fitur Teman Kerja dan poin disiplin sedang dimatikan Administrator.');
        }
        if (! $this->attendance->isSubject($request->user())) {
            return back()->with('error', 'Akun ini tidak termasuk daftar wajib absen.');
        }
        try {
            $result = $this->pet->hatch($request->user());
        } catch (AttendanceException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', $result['message']);
    }

    /** Ubah nama atau pasang/buka aksesori khas hewan peliharaan dengan koin disiplin. */
    public function updatePet(Request $request): RedirectResponse
    {
        if (! $this->pet->enabled()) {
            return back()->with('error', 'Fitur Teman Kerja dan poin disiplin sedang dimatikan Administrator.');
        }
        if (! $this->attendance->isSubject($request->user())) {
            return back()->with('error', 'Akun ini tidak termasuk daftar wajib absen.');
        }
        $data = $request->validate([
            'pet_name' => ['nullable', 'string', 'min:1', 'max:40'],
            'accessory' => ['nullable', 'string', 'max:32'],
        ]);
        try {
            $message = $this->pet->updatePet(
                $request->user(),
                $data['pet_name'] ?? null,
                $data['accessory'] ?? null,
            );
        } catch (AttendanceException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', $message);
    }

    /** Beri makan peliharaan 1 kali sehari (harian gratis bila tepat waktu, porsi spesial, atau bubur hangat saat sakit). */
    public function feedPet(Request $request): RedirectResponse
    {
        if (! $this->pet->enabled()) {
            return back()->with('error', 'Fitur Teman Kerja dan poin disiplin sedang dimatikan Administrator.');
        }
        if (! $this->attendance->isSubject($request->user())) {
            return back()->with('error', 'Akun ini tidak termasuk daftar wajib absen.');
        }
        $data = $request->validate([
            'meal' => ['nullable', 'in:daily,feast,porridge'],
        ]);
        try {
            $message = $this->pet->feed($request->user(), (string) ($data['meal'] ?? 'daily'));
        } catch (AttendanceException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', $message);
    }

    /** Foto absen: pemilik absen dan reviewer saja. */
    public function photo(Request $request, AttendanceRecord $record, string $kind): BinaryFileResponse
    {
        $user = $request->user();
        abort_unless((int) $record->user_id === (int) $user->id || $this->attendance->canViewTeam($user), 403);
        $path = $kind === 'out' ? $record->check_out_photo_path : $record->check_in_photo_path;

        return $this->file($path);
    }

    public function attachment(Request $request, AttendanceRequest $attendanceRequest): BinaryFileResponse
    {
        $user = $request->user();
        abort_unless((int) $attendanceRequest->user_id === (int) $user->id || $this->attendance->canReview($user), 403);

        return $this->file($attendanceRequest->attachment_path);
    }

    public function reference(Request $request, AttendanceLocation $location): BinaryFileResponse
    {
        abort_unless($this->attendance->canManage($request->user()) || $this->attendance->canViewTeam($request->user()), 403);
        $paths = $location->referencePaths();

        return $this->file($paths[max(0, $request->integer('i'))] ?? null);
    }

    // ---------------------------------------------------------------- review

    public function decideReview(Request $request, AttendanceRecord $record): RedirectResponse
    {
        abort_unless($this->attendance->canReview($request->user()), 403);
        $data = $request->validate(['decision' => ['required', 'in:approve,reject'], 'note' => ['nullable', 'string', 'max:500']]);
        if ($data['decision'] === 'reject' && trim((string) ($data['note'] ?? '')) === '') {
            return back()->with('error', 'Tulis alasan bila menolak absen.');
        }
        try {
            $this->attendance->decideReview($record, $data['decision'], $request->user(), $data['note'] ?? null);
        } catch (AttendanceException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', $data['decision'] === 'approve' ? 'Absen disetujui.' : 'Absen ditolak dan dihitung Alpha.');
    }

    public function decideRequest(Request $request, AttendanceRequest $attendanceRequest): RedirectResponse
    {
        abort_unless($this->attendance->canDecideRequest($request->user()), 403, 'Pengajuan hanya bisa disetujui atau ditolak Owner.');
        $data = $request->validate(['decision' => ['required', 'in:approve,reject'], 'note' => ['nullable', 'string', 'max:500']]);
        try {
            $this->attendance->decideRequest($attendanceRequest, $data['decision'], $request->user(), $data['note'] ?? null);
        } catch (AttendanceException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', $data['decision'] === 'approve' ? 'Pengajuan disetujui.' : 'Pengajuan ditolak.');
    }

    public function export(Request $request): StreamedResponse
    {
        abort_unless($this->attendance->canViewTeam($request->user()), 403);
        $month = $this->monthParam($request);
        $userId = $request->integer('user') ?: null;
        $records = AttendanceRecord::query()->with(['user:id,name', 'location:id,name'])
            ->whereDate('attendance_date', '>=', $month->copy()->startOfMonth()->toDateString())
            ->whereDate('attendance_date', '<=', $month->copy()->endOfMonth()->toDateString())
            ->when($userId !== null, fn ($q) => $q->where('user_id', $userId))
            ->orderBy('attendance_date')->orderBy('user_id')->get();
        $stats = $this->insight->monthStats($month, $userId !== null ? User::query()->whereKey($userId)->get()->all() : null);

        $name = 'absensi-'.$month->format('Y-m').($userId !== null ? '-'.$userId : '').'.csv';

        return response()->streamDownload(function () use ($records, $stats): void {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['Rekap bulanan']);
            fputcsv($out, ['Nama', 'Skor disiplin', 'Hari kerja', 'Tepat waktu', 'Terlambat', 'Rata-rata telat (menit)', 'Total telat (menit)', 'Dinas luar', 'Izin, sakit, cuti', 'Alpha', 'Lupa absen pulang', 'Lembur (menit)', 'Beruntun tepat waktu']);
            foreach ($stats as $s) {
                fputcsv($out, CsvSafe::row([$s['name'], $s['score'] ?? '-', $s['workdays'], $s['on_time'], $s['late'], $s['avg_late_minutes'], $s['total_late_minutes'], $s['field'], $s['off'], $s['absent'], $s['missing_checkout'], $s['overtime_minutes'], $s['streak']]));
            }
            fputcsv($out, []);
            fputcsv($out, ['Rincian harian']);
            fputcsv($out, ['Tanggal', 'Nama', 'Status', 'Mode', 'Jam masuk WIB', 'Jam pulang WIB', 'Telat (menit)', 'Jam kerja (menit)', 'Pulang awal (menit)', 'Lembur (menit)', 'Lokasi', 'Jarak (m)', 'Zona', 'Hasil AI', 'Skor AI', 'Review', 'Koreksi manual', 'Catatan']);
            foreach ($records as $r) {
                fputcsv($out, CsvSafe::row([
                    $r->attendance_date->toDateString(),
                    $r->user?->name,
                    AttendanceRecord::STATUS_LABELS[$r->status] ?? $r->status,
                    $r->mode,
                    $r->check_in_at?->copy()->setTimezone(AttendanceService::TZ)->format('H:i:s'),
                    $r->check_out_at?->copy()->setTimezone(AttendanceService::TZ)->format('H:i:s'),
                    $r->late_minutes,
                    $r->work_minutes,
                    $r->early_leave_minutes,
                    $r->overtime_minutes,
                    $r->location?->name,
                    $r->check_in_distance_m,
                    $r->check_in_zone,
                    $r->ai_status,
                    $r->ai_score,
                    $r->review_status,
                    $r->is_manual ? 'ya' : '',
                    $r->note ?? $r->review_note,
                ]));
            }
            fclose($out);
        }, $name, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * Ekspor Excel (.xlsx) 3 sheet mengikuti format payroll perusahaan (ABSEN, REKAP ABSEN, MASTER DATA).
     * - Admin (canManage) selalu bisa mengunduh untuk pratinjau sebelum memunculkan ke Owner/Karyawan.
     * - Owner hanya bisa mengunduh bila Admin sudah mengaktifkan "Munculkan Ekspor Excel di Owner".
     * - Karyawan hanya bisa mengunduh data dirinya sendiri bila Admin sudah mengaktifkan "Munculkan Ekspor Excel di Karyawan".
     */
    public function exportExcel(Request $request): BinaryFileResponse
    {
        $viewer = $request->user();
        $canManage = $this->attendance->canManage($viewer);
        $canReview = $this->attendance->canViewTeam($viewer);
        $isSubject = $this->attendance->isSubject($viewer);
        $cfg = $this->settings->all();

        $singleUser = null;
        if ($canManage) {
            $userId = $request->integer('user') ?: null;
            if ($userId !== null) {
                $target = User::query()->findOrFail($userId);
                $users = [$target];
                $singleUser = $target;
            } else {
                $users = $this->attendance->subjects()->all();
            }
        } elseif ($canReview) {
            abort_unless((bool) ($cfg['excel_export_owner'] ?? false), 403, 'Ekspor Excel belum dimunculkan oleh Administrator di Kontrol Absensi.');
            $userId = $request->integer('user') ?: null;
            if ($userId !== null) {
                $target = User::query()->findOrFail($userId);
                $users = [$target];
                $singleUser = $target;
            } else {
                $users = $this->attendance->subjects()->all();
            }
        } elseif ($isSubject) {
            abort_unless((bool) ($cfg['excel_export_employee'] ?? false), 403, 'Ekspor Excel belum dimunculkan oleh Administrator di Kontrol Absensi.');
            $users = [$viewer];
            $singleUser = $viewer;
        } else {
            abort(403);
        }

        $month = $this->monthParam($request);
        $mode = $request->query('mode') === 'month' ? 'month' : 'cutoff';
        $period = $this->excel->resolvePeriod(
            $month,
            is_string($request->query('dari')) ? (string) $request->query('dari') : null,
            is_string($request->query('sampai')) ? (string) $request->query('sampai') : null,
            $mode,
        );

        return $this->excel->download($users, $period['from'], $period['to'], $singleUser);
    }

    public function insight(Request $request): JsonResponse
    {
        abort_unless($this->attendance->canReview($request->user()), 403);
        try {
            $result = $this->insight->aiSummary($this->monthParam($request), $request->user(), $request->boolean('fresh'));
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($result);
    }

    // ---------------------------------------------------------------- real time dan story

    /** Titik karyawan dari HP selama jam kerja: dari aplikasi Android, juga saat layar terkunci, atau dari browser yang terbuka. */
    public function livePing(Request $request): JsonResponse
    {
        $data = $request->validate([
            'lat' => ['required', 'numeric', 'between:-90,90'],
            'lng' => ['required', 'numeric', 'between:-180,180'],
            'accuracy' => ['required', 'numeric', 'min:0', 'max:100000'],
            'mock' => ['nullable', 'in:0,1,true,false'],
            'source' => ['nullable', 'in:android,background,browser'],
        ]);
        try {
            return response()->json($this->live->ping($request->user(), $data));
        } catch (AttendanceException $e) {
            return response()->json(['message' => $e->getMessage(), 'tracking' => true], 422);
        }
    }

    /** Peta langsung semua karyawan untuk Owner dan reviewer, diperbarui halaman tiap 15 detik. */
    public function liveBoard(Request $request): JsonResponse
    {
        abort_unless($this->attendance->canViewTeam($request->user()), 403);

        return response()->json($this->live->board());
    }

    /** Rekap absen datang dan pulang satu karyawan per hari dalam satu bulan, untuk story di Akun Tim. */
    public function recap(Request $request, User $user): JsonResponse
    {
        $viewer = $request->user();
        abort_unless((int) $viewer->id === (int) $user->id || $this->attendance->canViewTeam($viewer), 403);
        $month = $this->attendance->today()->startOfMonth();
        if (is_string($request->query('bulan')) && preg_match('/^\d{4}-\d{2}$/', (string) $request->query('bulan')) === 1) {
            $month = Carbon::createFromFormat('Y-m-d', $request->query('bulan').'-01', AttendanceService::TZ)->startOfDay();
        }

        return response()->json($this->story->recap($user, $month));
    }

    /** Story absensi satu karyawan satu hari. Karyawan hanya boleh melihat story miliknya sendiri. */
    public function story(Request $request, User $user): JsonResponse
    {
        $viewer = $request->user();
        abort_unless((int) $viewer->id === (int) $user->id || $this->attendance->canViewTeam($viewer), 403);
        $date = $this->attendance->today();
        if (is_string($request->query('tanggal')) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $request->query('tanggal')) === 1) {
            $date = Carbon::parse((string) $request->query('tanggal'), AttendanceService::TZ)->startOfDay();
        }

        return response()->json($this->story->story($user, $date));
    }

    /** Tambah satu foto patokan, paling banyak delapan per lokasi: pintu kantor dan depan ruko. */
    public function addReference(Request $request, AttendanceLocation $location): RedirectResponse
    {
        $this->authorizeManage($request);
        $request->validate(['photo' => ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'max:4096']], ['photo.required' => 'Pilih atau ambil foto patokan dulu.']);
        $paths = $location->referencePaths();
        if (count($paths) >= AttendanceLocation::MAX_REFERENCES) {
            return back()->with('error', 'Foto patokan sudah '.AttendanceLocation::MAX_REFERENCES.'. Hapus salah satu dulu.');
        }
        $paths[] = $this->attendance->storePhoto($request->file('photo'), 'attendance/reference', 'lokasi-'.$location->id);
        $location->forceFill(['reference_photos' => $paths, 'reference_photo_path' => $paths[0]])->save();

        return back()->with('success', 'Foto patokan ke-'.count($paths).' disimpan. AI membandingkan foto absen dengan semua foto patokan.');
    }

    public function removeReference(Request $request, AttendanceLocation $location, int $index): RedirectResponse
    {
        $this->authorizeManage($request);
        $paths = $location->referencePaths();
        if (! isset($paths[$index])) {
            return back()->with('error', 'Foto patokan itu tidak ada.');
        }
        Storage::disk('local')->delete($paths[$index]);
        array_splice($paths, $index, 1);
        $location->forceFill(['reference_photos' => $paths === [] ? null : $paths, 'reference_photo_path' => $paths[0] ?? null])->save();

        return back()->with('success', 'Foto patokan dihapus.');
    }

    // ---------------------------------------------------------------- kontrol

    public function updateSettings(Request $request): RedirectResponse
    {
        $this->authorizeManage($request);
        $data = $request->validate([
            'start_time' => ['required', 'date_format:H:i'],
            'end_time' => ['required', 'date_format:H:i', 'after:start_time'],
            'grace_minutes' => ['required', 'integer', 'min:0', 'max:120'],
            'work_days' => ['required', 'array', 'min:1'],
            'work_days.*' => ['integer', 'between:1,7'],
            'require_gps' => ['boolean'],
            'max_accuracy_m' => ['required', 'integer', 'min:10', 'max:500'],
            'gray_zone_review' => ['boolean'],
            'allow_field_mode' => ['boolean'],
            'office_ips' => ['nullable', 'string', 'max:600'],
            'require_logo_ai' => ['boolean'],
            'ai_pass_score' => ['required', 'integer', 'min:1', 'max:100'],
            'ai_review_score' => ['required', 'integer', 'min:0', 'max:99', 'lt:ai_pass_score'],
            'ai_fail_action' => ['required', 'in:reject,review'],
            'anti_spoof' => ['boolean'],
            'marker_rule' => ['nullable', 'in:any,all'],
            'evidence_min_score' => ['nullable', 'in:60,100'],
            'require_face' => ['boolean'],
            'checkout_photo' => ['boolean'],
            'checkout_ai' => ['boolean'],
            'notify_enabled' => ['boolean'],
            'reminder_in' => ['required', 'date_format:H:i'],
            'recap_time' => ['required', 'date_format:H:i'],
            'reminder_out' => ['required', 'date_format:H:i'],
            'photo_retention_days' => ['required', 'in:'.implode(',', AttendanceSettings::RETENTION_CHOICES)],
            'late_alert_minutes' => ['nullable', 'integer', 'min:5', 'max:240'],
            'late_warning_limit' => ['nullable', 'integer', 'min:1', 'max:30'],
            'live_tracking' => ['boolean'],
            'ai_strict' => ['boolean'],
            'photo_match_min' => ['nullable', 'integer', 'min:50', 'max:100'],
            'gamification_enabled' => ['boolean'],
            'device_lock' => ['boolean'],
            'face_match' => ['boolean'],
            'liveness_challenge' => ['boolean'],
            'mock_action' => ['nullable', 'in:reject,review'],
            'require_app' => ['boolean'],
            'out_zone_alert_minutes' => ['nullable', 'integer', 'min:0', 'max:240'],
            'gps_off_alert_minutes' => ['nullable', 'integer', 'min:0', 'max:240'],
            'field_monthly_limit' => ['nullable', 'integer', 'min:0', 'max:31'],
            'excel_export_owner' => ['boolean'],
            'excel_export_employee' => ['boolean'],
            'excel_cutoff_start_day' => ['nullable', 'integer', 'min:1', 'max:28'],
            'excel_cutoff_end_day' => ['nullable', 'integer', 'min:1', 'max:31'],
            'fine_late_per_hour' => ['nullable', 'integer', 'min:0', 'max:5000000'],
            'fine_absent_per_day' => ['nullable', 'integer', 'min:0', 'max:5000000'],
        ], [
            'end_time.after' => 'Jam pulang harus setelah jam masuk.',
            'ai_review_score.lt' => 'Batas Perlu Review harus lebih kecil dari batas Lolos Otomatis.',
        ]);
        foreach (explode(',', (string) ($data['office_ips'] ?? '')) as $ip) {
            $ip = trim($ip);
            if ($ip !== '' && filter_var(explode('/', $ip)[0], FILTER_VALIDATE_IP) === false) {
                return back()->with('error', "Alamat IP Wi-Fi kantor tidak valid: {$ip}");
            }
        }
        $this->settings->save($data);

        return back()->with('success', 'Aturan absensi disimpan.');
    }

    public function storeLocation(Request $request): RedirectResponse
    {
        $this->authorizeManage($request);
        $data = $this->validateLocation($request);
        $location = AttendanceLocation::query()->create([...$data, 'created_by' => $request->user()->id]);
        $this->saveReference($request, $location);

        return back()->with('success', 'Lokasi absen ditambahkan.');
    }

    public function updateLocation(Request $request, AttendanceLocation $location): RedirectResponse
    {
        $this->authorizeManage($request);
        $location->update($this->validateLocation($request));
        $this->saveReference($request, $location);

        return back()->with('success', 'Lokasi absen disimpan.');
    }

    public function destroyLocation(Request $request, AttendanceLocation $location): RedirectResponse
    {
        $this->authorizeManage($request);
        foreach (array_unique([...$location->referencePaths(), (string) $location->reference_photo_path]) as $path) {
            if ($path !== '') {
                Storage::disk('local')->delete($path);
            }
        }
        $location->delete();

        return back()->with('success', 'Lokasi absen dihapus. Catatan absen lama tetap tersimpan.');
    }

    public function storeHoliday(Request $request): RedirectResponse
    {
        $this->authorizeManage($request);
        $data = $request->validate([
            'holiday_date' => ['required', 'date_format:Y-m-d', 'unique:attendance_holidays,holiday_date'],
            'name' => ['required', 'string', 'max:120'],
        ], ['holiday_date.unique' => 'Tanggal itu sudah ada di daftar libur.']);
        AttendanceHoliday::query()->create([...$data, 'created_by' => $request->user()->id]);

        return back()->with('success', 'Hari libur ditambahkan.');
    }

    public function destroyHoliday(Request $request, AttendanceHoliday $holiday): RedirectResponse
    {
        $this->authorizeManage($request);
        $holiday->delete();

        return back()->with('success', 'Hari libur dihapus.');
    }

    public function updateOverride(Request $request): RedirectResponse
    {
        $this->authorizeManage($request);
        $data = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'required' => ['nullable', 'in:default,yes,no'],
            'start' => ['nullable', 'date_format:H:i'],
            'end' => ['nullable', 'date_format:H:i'],
            'fine_late_per_hour' => ['nullable', 'integer', 'min:0', 'max:5000000'],
            'fine_absent_per_day' => ['nullable', 'integer', 'min:0', 'max:5000000'],
        ]);
        $target = User::query()->findOrFail($data['user_id']);
        if ($target->userRole() === UserRole::Administrator) {
            return back()->with('error', 'Administrator tidak memakai absensi.');
        }
        if (! empty($data['start']) && ! empty($data['end']) && $data['end'] <= $data['start']) {
            return back()->with('error', 'Jam pulang khusus harus setelah jam masuk khusus.');
        }
        $required = match ($data['required'] ?? 'default') {
            'yes' => true,
            'no' => false,
            default => null,
        };
        $this->settings->saveOverride(
            (int) $target->id,
            $required,
            $data['start'] ?? null,
            $data['end'] ?? null,
            isset($data['fine_late_per_hour']) ? (int) $data['fine_late_per_hour'] : null,
            isset($data['fine_absent_per_day']) ? (int) $data['fine_absent_per_day'] : null,
        );

        return back()->with('success', 'Jadwal dan denda khusus '.$target->name.' disimpan.');
    }

    public function manual(Request $request): RedirectResponse
    {
        $this->authorizeManage($request);
        $data = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'date' => ['required', 'date_format:Y-m-d'],
            'status' => ['required', 'in:'.implode(',', array_keys(AttendanceRecord::STATUS_LABELS))],
            'check_in' => ['nullable', 'date_format:H:i'],
            'check_out' => ['nullable', 'date_format:H:i'],
            'reason' => ['required', 'string', 'min:5', 'max:300'],
        ], ['reason.required' => 'Alasan koreksi wajib diisi.', 'reason.min' => 'Tulis alasan koreksi minimal 5 huruf.']);
        $target = User::query()->findOrFail($data['user_id']);
        try {
            $this->attendance->manualSave($request->user(), $target, $data['date'], $data, $data['reason']);
        } catch (AttendanceException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Koreksi absensi '.$target->name.' disimpan dan tercatat di Riwayat Aktivitas.');
    }

    /** Baca titik dari link Google Maps, termasuk link pendek maps.app.goo.gl. */
    public function parseMaps(Request $request): JsonResponse
    {
        $this->authorizeManage($request);
        $url = trim((string) $request->validate(['url' => ['required', 'string', 'max:2000']])['url']);
        $point = $this->pointFromText($url);
        if ($point === null && preg_match('#^https://(maps\.app\.goo\.gl|goo\.gl)/#i', $url) === 1) {
            $point = $this->pointFromShortLink($url);
        }
        if ($point === null) {
            return response()->json(['message' => 'Titik lokasi tidak terbaca dari link itu. Di Google Maps, tekan lama titik kantor lalu salin angka koordinatnya, atau pakai tombol Ambil lokasi saya.'], 422);
        }

        return response()->json(['lat' => $point[0], 'lng' => $point[1]]);
    }

    // ---------------------------------------------------------------- data halaman

    /** @return array<string, mixed> */
    private function publicRules(): array
    {
        $s = $this->settings->all();

        return [
            'start_time' => $s['start_time'],
            'end_time' => $s['end_time'],
            'grace_minutes' => $s['grace_minutes'],
            'require_gps' => $s['require_gps'],
            'max_accuracy_m' => $s['max_accuracy_m'],
            'allow_field_mode' => $s['allow_field_mode'],
            'checkout_photo' => $s['checkout_photo'],
            'require_logo_ai' => $s['require_logo_ai'],
            'marker_rule' => $s['marker_rule'],
            'evidence_min_score' => $s['evidence_min_score'],
            'require_face' => $s['require_face'],
            'late_alert_minutes' => $s['late_alert_minutes'],
            'late_warning_limit' => $s['late_warning_limit'],
            'live_tracking' => $s['live_tracking'],
            'gamification_enabled' => $s['gamification_enabled'],
            'liveness_challenge' => $s['liveness_challenge'],
            'require_app' => $s['require_app'],
            'field_monthly_limit' => $s['field_monthly_limit'],
            'locations' => AttendanceLocation::query()->where('is_active', true)->orderBy('name')->get()
                ->map(fn (AttendanceLocation $l): array => ['id' => $l->id, 'name' => $l->name, 'lat' => $l->latitude, 'lng' => $l->longitude, 'radius' => $l->radius_meters, 'marker' => $l->required_visual_marker, 'text' => $l->required_text, 'alt_texts' => $l->altParts(), 'alt_min' => $l->altMin(), 'address' => $l->address])->all(),
        ];
    }

    /** @return array<string, mixed> */
    private function mine(User $user, Carbon $month): array
    {
        $today = $this->attendance->today();
        $record = $this->attendance->recordFor($user, $today);
        $leave = $this->attendance->approvedRequestOn($user, $today);
        $history = AttendanceRecord::query()->where('user_id', $user->id)
            ->whereDate('attendance_date', '>=', $month->copy()->startOfMonth()->toDateString())
            ->whereDate('attendance_date', '<=', $month->copy()->endOfMonth()->toDateString())
            ->orderByDesc('attendance_date')->get();

        $stat = $this->insight->monthStats($month, [$user])[0] ?? null;
        $gamified = $this->pet->enabled();

        return [
            'today' => $record !== null ? $this->recordView($record, false) : null,
            'today_label' => $today->translatedFormat('l, d F Y'),
            'workday' => $this->attendance->isWorkday($today),
            'holiday' => $this->attendance->holiday($today)?->name,
            'leave' => $leave !== null ? AttendanceRequest::TYPES[$leave->type] : null,
            'schedule' => $this->attendance->scheduleFor($user),
            'stats' => $stat,
            'pet' => $gamified ? $this->pet->profile($user, $month, $stat) : null,
            'leaderboard' => $gamified ? $this->pet->leaderboard($month) : [],
            'alert' => $this->attendance->alertState($user),
            'alert_at' => $this->attendance->lateAlertAt($user, $today)->format('H.i'),
            'live' => $this->live->activeRecord($user) !== null,
            'warnings' => AttendanceWarning::query()->where('user_id', $user->id)->where('period', $month->format('Y-m'))->orderByDesc('count')->limit(10)->get()
                ->map(fn (AttendanceWarning $w): array => $this->warningView($w))->all(),
            'history' => $history->map(fn (AttendanceRecord $r): array => $this->recordView($r, false))->all(),
            'requests' => AttendanceRequest::query()->where('user_id', $user->id)->latest()->limit(20)->get()
                ->map(fn (AttendanceRequest $r): array => $this->requestView($r))->all(),
            'checkout_fixes' => $this->security()->checkoutCandidates($user),
            'excel_export' => $this->excelMeta($month, $user, isEmployeeView: true),
        ];
    }

    /** @return array<string, mixed> */
    private function team(Request $request, Carbon $month): array
    {
        $date = $this->attendance->today();
        if (is_string($request->query('tanggal')) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $request->query('tanggal')) === 1) {
            $date = Carbon::parse((string) $request->query('tanggal'), AttendanceService::TZ)->startOfDay();
        }
        $isToday = $date->isSameDay($this->attendance->today());
        $people = $this->attendance->subjects()->keyBy('id');
        $petsByUser = $this->pet->enabled()
            ? AttendancePet::query()->whereIn('user_id', $people->keys()->all())->whereNotNull('hatched_at')->get()->keyBy('user_id')
            : collect();
        $board = array_map(function (array $row) use ($isToday, $people, $petsByUser): array {
            $record = $row['record'];
            unset($row['record']);
            $person = $people->get($row['user_id']);
            $alert = $isToday && $record === null && $person !== null ? $this->attendance->alertState($person) : null;
            /** @var AttendancePet|null $pet */
            $pet = $petsByUser->get($row['user_id']);
            $petBadge = $pet !== null ? [
                'species' => $pet->species,
                'species_label' => AttendancePet::SPECIES[$pet->species]['label'] ?? 'Teman Kerja',
                'accessory' => array_key_exists($pet->accessory, AttendancePet::accessoriesFor($pet->species)) ? $pet->accessory : 'none',
                'pet_name' => $pet->pet_name,
            ] : null;

            return [
                ...$row,
                'avatar_url' => $person?->avatarUrl(),
                'avatar_preset' => $person?->resolvedAvatarPreset(),
                'pet_badge' => $petBadge,
                'alert' => $alert,
                'record' => $record !== null ? $this->recordView($record, true) : null,
            ];
        }, $this->attendance->board($date));

        $reviewer = $this->attendance->canReview($request->user());
        $pending = AttendanceRecord::query()->with(['user:id,name', 'location:id,name'])->where('review_status', 'pending')
            ->orderByDesc('attendance_date')->limit(50)->get();
        $requests = AttendanceRequest::query()->with('user:id,name')->where('status', 'pending')->orderBy('start_date')->limit(50)->get();
        $recentRequests = AttendanceRequest::query()->with(['user:id,name', 'decider:id,name'])->where('status', '!=', 'pending')->latest('decided_at')->limit(15)->get();

        return [
            'date' => $date->toDateString(),
            'date_label' => $date->translatedFormat('l, d F Y'),
            'workday' => $this->attendance->isWorkday($date),
            'holiday' => $this->attendance->holiday($date)?->name,
            'board' => $board,
            'recap' => $this->attendance->dailyRecapText($date),
            // Pemegang izin Lihat absensi tim tidak melihat antrean keputusan.
            'pending' => $reviewer ? $pending->map(fn (AttendanceRecord $r): array => $this->recordView($r, true))->all() : [],
            'requests' => $reviewer ? $requests->map(fn (AttendanceRequest $r): array => $this->requestView($r))->all() : [],
            'can_review' => $reviewer,
            'recent_requests' => $recentRequests->map(fn (AttendanceRequest $r): array => $this->requestView($r))->all(),
            'stats' => $this->insight->monthStats($month),
            'patterns' => $this->insight->patterns($month),
            'ai_summary' => Cache::get('attendance:ai-summary:'.$month->format('Y-m')),
            'ai_ready' => $this->photoAi->available() || app(GeminiAssistant::class)->isConfigured(),
            'weights' => AttendanceInsightService::WEIGHTS,
            'can_decide' => $this->attendance->canDecideRequest($request->user()),
            'late_alert_minutes' => (int) $this->settings->get('late_alert_minutes'),
            'late_warning_limit' => (int) $this->settings->get('late_warning_limit'),
            'live_tracking' => (bool) $this->settings->get('live_tracking'),
            'accumulation' => $this->story->accumulation($month),
            'warnings' => AttendanceWarning::query()->with('user:id,name')->where('period', $month->format('Y-m'))->orderByDesc('id')->limit(30)->get()
                ->map(fn (AttendanceWarning $w): array => $this->warningView($w))->all(),
            'leaderboard' => $this->pet->enabled() ? $this->pet->leaderboard($month) : [],
            'focus_user' => $request->integer('karyawan') ?: null,
            'checkout_fixes' => $reviewer ? $this->security()->pendingCheckoutFixes() : [],
            'can_secure' => $this->canSecure($request->user()),
            'excel_export' => $this->excelMeta($month, $request->user(), isEmployeeView: false),
        ];
    }

    /** @return array<string, mixed> */
    private function warningView(AttendanceWarning $w): array
    {
        return [
            'id' => $w->id,
            'user_id' => $w->user_id,
            'user' => $w->user?->name,
            'period' => $w->period,
            'count' => $w->count,
            'threshold' => $w->threshold,
            'total_minutes' => $w->total_minutes,
            'message' => $w->message,
            'ai_summary' => $w->ai_summary,
            'at' => $w->created_at?->copy()->setTimezone(AttendanceService::TZ)->translatedFormat('d M H.i'),
        ];
    }

    /** Angka merah di menu Absensi untuk Owner: pengajuan menunggu dan karyawan yang lewat jam peringatan belum absen. */
    private function ownerAlerts(): array
    {
        $now = $this->attendance->now();
        $missing = 0;
        foreach ($this->attendance->subjects() as $u) {
            if ($this->attendance->alertState($u, $now) === 'late_missing') {
                $missing++;
            }
        }
        $requests = AttendanceRequest::query()->where('status', 'pending')->count();

        return ['requests' => $requests, 'missing' => $missing, 'count' => $requests + $missing];
    }

    /** @return array<string, mixed> */
    private function control(Request $request): array
    {
        $overrides = $this->settings->overrides();
        $people = User::query()->where('is_active', true)->whereIn('role', [UserRole::Karyawan->value, UserRole::Owner->value])->orderBy('name')->get();

        return [
            'settings' => [...$this->settings->all(), 'office_ips' => implode(', ', $this->settings->officeIps())],
            'locations' => AttendanceLocation::query()->orderByDesc('is_active')->orderBy('name')->get()->map(fn (AttendanceLocation $l): array => [
                'id' => $l->id, 'name' => $l->name, 'address' => $l->address, 'lat' => $l->latitude, 'lng' => $l->longitude,
                'radius' => $l->radius_meters, 'marker' => $l->required_visual_marker, 'text' => $l->required_text, 'alt_texts' => $l->altParts(), 'alt_min' => $l->altMin(), 'is_active' => $l->is_active,
                'reference_url' => $l->reference_photo_path ? route('attendance.reference', $l).'?v='.substr(md5((string) $l->reference_photo_path), 0, 8) : null,
                'references' => array_map(fn (string $p, int $i): array => ['index' => $i, 'url' => route('attendance.reference', $l).'?i='.$i.'&v='.substr(md5($p), 0, 8)], $l->referencePaths(), array_keys($l->referencePaths())),
            ])->all(),
            'holidays' => AttendanceHoliday::query()->whereDate('holiday_date', '>=', $this->attendance->today()->subDays(60)->toDateString())
                ->orderBy('holiday_date')->get()->map(fn (AttendanceHoliday $h): array => ['id' => $h->id, 'date' => $h->holiday_date->toDateString(), 'label' => $h->holiday_date->translatedFormat('l, d M Y'), 'name' => $h->name])->all(),
            'people' => $people->map(fn (User $u): array => [
                'id' => $u->id,
                'name' => $u->name,
                'role' => $u->userRole()->label(),
                'subject' => $this->attendance->isSubject($u),
                'required' => match ($overrides[$u->id]['required'] ?? null) {
                    true => 'yes',
                    false => 'no',
                    default => 'default',
                },
                'start' => $overrides[$u->id]['start'] ?? null,
                'end' => $overrides[$u->id]['end'] ?? null,
                'fine_late_per_hour' => $overrides[$u->id]['fine_late_per_hour'] ?? null,
                'fine_absent_per_day' => $overrides[$u->id]['fine_absent_per_day'] ?? null,
            ])->all(),
            'excel_period' => $this->excelMeta($this->attendance->today()->startOfMonth(), $request->user(), isEmployeeView: false),
            'security' => $this->securityPeople($people),
            'disk_bytes' => $this->attendance->diskUsageBytes(),
            'ai_available' => $this->photoAi->available(),
            'my_ip' => $request->ip(),
            'retention_choices' => AttendanceSettings::RETENTION_CHOICES,
            'statuses' => AttendanceRecord::STATUS_LABELS,
        ];
    }

    /**
     * Metadata tombol & periode Ekspor Excel sesuai kontrol Admin.
     *
     * @return array{enabled: bool, owner_enabled: bool, employee_enabled: bool, period_label: string, from: string, to: string}
     */
    private function excelMeta(Carbon $month, User $viewer, bool $isEmployeeView): array
    {
        $cfg = $this->settings->all();
        $ownerEnabled = (bool) ($cfg['excel_export_owner'] ?? false);
        $employeeEnabled = (bool) ($cfg['excel_export_employee'] ?? false);
        $canManage = $this->attendance->canManage($viewer);
        $period = $this->excel->resolvePeriod($month);

        return [
            'enabled' => $isEmployeeView
                ? $employeeEnabled
                : ($canManage || $ownerEnabled),
            'owner_enabled' => $ownerEnabled,
            'employee_enabled' => $employeeEnabled,
            'period_label' => $period['label'],
            'from' => $period['from']->toDateString(),
            'to' => $period['to']->toDateString(),
        ];
    }

    /** @return array<string, mixed> */
    private function recordView(AttendanceRecord $r, bool $withUser): array
    {
        $tz = AttendanceService::TZ;

        return [
            'id' => $r->id,
            'user' => $withUser ? $r->user?->name : null,
            'user_id' => $r->user_id,
            'date' => $r->attendance_date->toDateString(),
            'date_label' => $r->attendance_date->translatedFormat('D, d M'),
            'status' => $r->status,
            'status_label' => AttendanceRecord::STATUS_LABELS[$r->status] ?? $r->status,
            'mode' => $r->mode,
            'check_in' => $r->check_in_at?->copy()->setTimezone($tz)->format('H.i.s'),
            'check_out' => $r->check_out_at?->copy()->setTimezone($tz)->format('H.i.s'),
            'late_minutes' => $r->late_minutes,
            'work_minutes' => $r->work_minutes,
            'early_leave_minutes' => $r->early_leave_minutes,
            'overtime_minutes' => $r->overtime_minutes,
            'distance' => $r->check_in_distance_m,
            'accuracy' => $r->check_in_accuracy_m,
            'zone' => $r->check_in_zone,
            'mock' => $r->check_in_mock,
            'source' => $r->check_in_source,
            'office_network' => $r->check_in_office_network,
            'location' => $r->location?->name,
            'point' => $r->check_in_lat !== null && $r->check_in_lng !== null ? ['lat' => (float) $r->check_in_lat, 'lng' => (float) $r->check_in_lng] : null,
            'office' => $r->location ? ['name' => $r->location->name, 'lat' => (float) $r->location->latitude, 'lng' => (float) $r->location->longitude, 'radius' => (int) $r->location->radius_meters] : null,
            'ai_status' => $r->ai_status,
            'ai_score' => $r->ai_score,
            'ai_logo' => $r->ai_logo_detected,
            'ai_face' => $r->ai_face_detected,
            'ai_spoof' => $r->ai_spoof_suspected,
            'ai_summary' => $r->ai_summary,
            'ai_text_required' => ($r->ai_raw_json ?? [])['required_text'] ?? null,
            'ai_text_read' => ($r->ai_raw_json ?? [])['text_read'] ?? null,
            'ai_text_match' => ($r->ai_raw_json ?? [])['text_match'] ?? null,
            'ai_marker_used' => ($r->ai_raw_json ?? [])['marker_used'] ?? null,
            'ai_alt_found' => ($r->ai_raw_json ?? [])['alt_found'] ?? null,
            'ai_alt_min' => ($r->ai_raw_json ?? [])['alt_min'] ?? null,
            'evidence' => isset(($r->ai_raw_json ?? [])['evidence_score']) ? [
                'score' => (int) $r->ai_raw_json['evidence_score'],
                'location' => (int) ($r->ai_raw_json['evidence_location'] ?? 0),
                'text' => (int) ($r->ai_raw_json['evidence_text'] ?? 0),
            ] : null,
            'ai_photo_match' => ($r->ai_raw_json ?? [])['photo_match'] ?? null,
            'ai_photo_min' => isset(($r->ai_raw_json ?? [])['photo_match_min']) ? (int) $r->ai_raw_json['photo_match_min'] : null,
            'ai_strict' => (bool) (($r->ai_raw_json ?? [])['strict'] ?? false),
            'references' => $withUser && $r->location ? array_map(fn (string $p, int $i): string => route('attendance.reference', $r->location).'?i='.$i.'&v='.substr(md5($p), 0, 8), $r->location->referencePaths(), array_keys($r->location->referencePaths())) : [],
            'late_heavy' => $r->status === AttendanceRecord::LATE && $r->late_minutes >= (int) $this->settings->get('late_alert_minutes'),
            'live' => $withUser && $r->live_at !== null && $r->live_lat !== null ? [
                'lat' => (float) $r->live_lat, 'lng' => (float) $r->live_lng, 'zone' => $r->live_zone, 'distance' => $r->live_distance_m,
                'accuracy' => $r->live_accuracy_m, 'at' => $r->live_at->copy()->setTimezone($tz)->format('H.i'),
            ] : null,
            'failed_attempts' => (int) (($r->ai_raw_json ?? [])['failed_attempts'] ?? 0),
            'device_state' => ($r->ai_raw_json ?? [])['device_state'] ?? null,
            'device_label' => ($r->ai_raw_json ?? [])['device_label'] ?? null,
            'device_shared_with' => $withUser ? array_values((array) (($r->ai_raw_json ?? [])['device_shared_with'] ?? [])) : [],
            'has_device' => $withUser && strlen((string) $r->check_in_device) === 64,
            'device_registered' => isset(($r->ai_raw_json ?? [])['device_registered_at']),
            'face_set' => isset(($r->ai_raw_json ?? [])['face_reference_set_at']),
            'face_same' => ($r->ai_raw_json ?? [])['face_same'] ?? null,
            'challenge' => ($r->ai_raw_json ?? [])['challenge'] ?? null,
            'gesture_done' => ($r->ai_raw_json ?? [])['gesture_done'] ?? null,
            'checkout_zone' => $r->check_out_zone,
            'checkout_distance' => $r->check_out_distance_m,
            'out_zone_minutes' => (int) $r->out_zone_minutes,
            'gps_off_minutes' => (int) $r->gps_off_minutes,
            'review_status' => $r->review_status,
            'review_reasons' => $r->review_reasons ?? [],
            'review_note' => $r->review_note,
            'note' => $r->note,
            'is_manual' => $r->is_manual,
            'photo_in' => $r->check_in_photo_path ? route('attendance.photo', [$r, 'in']) : null,
            'photo_out' => $r->check_out_photo_path ? route('attendance.photo', [$r, 'out']) : null,
        ];
    }

    /** @return array<string, mixed> */
    private function requestView(AttendanceRequest $r): array
    {
        return [
            'id' => $r->id,
            'user' => $r->user?->name,
            'user_id' => $r->user_id,
            'type' => $r->type,
            'attachment_kind' => $r->attachment_path ? (str_ends_with(strtolower((string) $r->attachment_path), '.pdf') ? 'pdf' : 'image') : null,
            'created_at' => $r->created_at?->copy()->setTimezone(AttendanceService::TZ)->translatedFormat('d M H.i'),
            'type_label' => AttendanceRequest::TYPES[$r->type] ?? $r->type,
            'start_date' => $r->start_date->toDateString(),
            'end_date' => $r->end_date->toDateString(),
            'range_label' => $r->start_date->equalTo($r->end_date) ? $r->start_date->translatedFormat('d M Y') : $r->start_date->translatedFormat('d M').' sampai '.$r->end_date->translatedFormat('d M Y'),
            'reason' => $r->reason,
            'status' => $r->status,
            'decider' => $r->decider?->name,
            'decision_note' => $r->decision_note,
            'attachment_url' => $r->attachment_path ? route('attendance.attachment', $r) : null,
        ];
    }

    // ---------------------------------------------------------------- bantuan

    private function security(): AttendanceSecurityService
    {
        return app(AttendanceSecurityService::class);
    }

    /** Owner dan pengatur absensi boleh mengganti HP absen dan foto acuan wajah karyawan. */
    private function canSecure(User $user): bool
    {
        return $this->attendance->canDecideRequest($user) || $this->attendance->canManage($user);
    }

    /**
     * @param  Collection<int, User>  $people
     * @return list<array<string, mixed>>
     */
    private function securityPeople($people): array
    {
        $profiles = AttendanceProfile::query()->whereIn('user_id', $people->pluck('id'))->get()->keyBy('user_id');
        $tz = AttendanceService::TZ;

        return $people->filter(fn (User $u): bool => $this->attendance->isSubject($u))->map(function (User $u) use ($profiles, $tz): array {
            /** @var AttendanceProfile|null $p */
            $p = $profiles->get($u->id);
            $face = $p?->face_photo_path !== null && Storage::disk('local')->exists((string) $p->face_photo_path);

            return [
                'id' => (int) $u->id,
                'name' => (string) $u->name,
                'device_label' => $p?->device_hash !== null ? ($p->device_label ?: 'HP terdaftar') : null,
                'device_at' => $p?->device_set_at?->copy()->setTimezone($tz)->translatedFormat('d M Y'),
                'face_url' => $face ? route('attendance.face', $u).'?v='.substr(md5((string) $p->face_photo_path), 0, 8) : null,
                'face_at' => $face ? $p->face_set_at?->copy()->setTimezone($tz)->translatedFormat('d M Y') : null,
            ];
        })->values()->all();
    }

    private function authorizeManage(Request $request): void
    {
        abort_unless($this->attendance->canManage($request->user()), 403, 'Hanya Administrator atau pemegang izin Kelola Kontrol Absensi.');
    }

    private function monthParam(Request $request): Carbon
    {
        $m = (string) $request->query('bulan', $request->input('bulan', ''));
        if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $m) === 1) {
            return Carbon::parse($m.'-01', AttendanceService::TZ)->startOfMonth();
        }

        return $this->attendance->today()->startOfMonth();
    }

    private function file(?string $path): BinaryFileResponse
    {
        abort_if($path === null || $path === '' || ! Storage::disk('local')->exists($path), 404, 'File sudah dihapus karena melewati batas simpan.');

        return response()->file(Storage::disk('local')->path($path), [
            'Cache-Control' => 'private, max-age=600',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** @return array<string, mixed> */
    private function validateLocation(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'address' => ['nullable', 'string', 'max:500'],
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'radius_meters' => ['required', 'integer', 'min:20', 'max:1000'],
            'required_visual_marker' => ['required', 'string', 'max:120'],
            'required_text' => ['nullable', 'string', 'max:120'],
            'alt_texts' => ['nullable', 'array', 'max:5'],
            'alt_texts.*' => ['nullable', 'string', 'max:60'],
            'alt_min_parts' => ['nullable', 'integer', 'min:1', 'max:5'],
            'is_active' => ['boolean'],
            'reference_photo' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp', 'max:4096'],
        ]);
        unset($data['reference_photo']);
        if (array_key_exists('alt_texts', $data) || $request->has('alt_min_parts')) {
            $alt = array_values(array_filter(array_map(fn ($t): string => trim((string) $t), (array) ($data['alt_texts'] ?? [])), fn (string $t): bool => $t !== ''));
            $data['alt_texts'] = $alt === [] ? null : $alt;
            $data['alt_min_parts'] = max(1, min(max(1, count($alt)), (int) ($data['alt_min_parts'] ?? 2)));
        }

        return $data;
    }

    private function saveReference(Request $request, AttendanceLocation $location): void
    {
        if (! $request->hasFile('reference_photo')) {
            return;
        }
        $paths = $location->referencePaths();
        $path = $this->attendance->storePhoto($request->file('reference_photo'), 'attendance/reference', 'lokasi-'.$location->id);
        if (count($paths) >= AttendanceLocation::MAX_REFERENCES) {
            Storage::disk('local')->delete(array_shift($paths));
        }
        $paths[] = $path;
        $location->forceFill(['reference_photos' => $paths, 'reference_photo_path' => $paths[0]])->save();
    }

    /** @return array{0: float, 1: float}|null */
    private function pointFromText(string $text): ?array
    {
        $text = rawurldecode($text);
        $patterns = [
            '/!3d(-?\d{1,2}\.\d+)!4d(-?\d{1,3}\.\d+)/',
            '/@(-?\d{1,2}\.\d+),\s*(-?\d{1,3}\.\d+)/',
            '/[?&](?:q|query|ll|destination|center)=(-?\d{1,2}\.\d+),\s*(-?\d{1,3}\.\d+)/',
            '/^\s*(-?\d{1,2}\.\d+)\s*,\s*(-?\d{1,3}\.\d+)\s*$/',
        ];
        foreach ($patterns as $p) {
            if (preg_match($p, $text, $m) === 1) {
                $lat = (float) $m[1];
                $lng = (float) $m[2];
                if (abs($lat) <= 90 && abs($lng) <= 180) {
                    return [round($lat, 7), round($lng, 7)];
                }
            }
        }

        return null;
    }

    /** Ikuti pengalihan link pendek Google Maps, hanya ke alamat Google, paling banyak 5 kali. */
    private function pointFromShortLink(string $url): ?array
    {
        try {
            for ($i = 0; $i < 5; $i++) {
                $host = strtolower((string) parse_url($url, PHP_URL_HOST));
                $allowed = $host === 'maps.app.goo.gl' || $host === 'goo.gl' || $host === 'maps.google.com' || $host === 'google.com' || Str::endsWith($host, '.google.com');
                if (! $allowed || ! Str::startsWith($url, 'https://')) {
                    return null;
                }
                $res = Http::timeout(6)->withOptions(['allow_redirects' => false])->get($url);
                $next = $res->header('Location');
                if ($next === '') {
                    return $this->pointFromText($url) ?? $this->pointFromText(mb_substr((string) $res->body(), 0, 200000));
                }
                if ($point = $this->pointFromText($next)) {
                    return $point;
                }
                $url = $next;
            }
        } catch (Throwable) {
            return null;
        }

        return null;
    }
}
