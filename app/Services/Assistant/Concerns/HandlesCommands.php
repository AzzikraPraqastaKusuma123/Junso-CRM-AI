<?php

namespace App\Services\Assistant\Concerns;

use App\Enums\Permission;
use App\Enums\TaskStatus;
use App\Enums\UserRole;
use App\Models\AssistantFile;
use App\Models\DailyTask;
use App\Models\User;
use App\Services\Assistant\AssistantIntelligenceService;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Perintah di mesin aturan (tanpa AI): kirim NOT, ACC tugas, buat file,
 * dan lapor ke Admin. Semua perintah yang mengubah data hanya menghasilkan
 * kartu usulan dengan tombol ACC; tidak ada yang langsung dijalankan.
 *
 * Dipakai oleh App\Services\AssistantService.
 */
trait HandlesCommands
{
    private const FILE_WORDS = '\b(excel|xlsx|spreadsheet|word|docx|csv)\b';

    /**
     * @param  list<string>  $fileIds
     * @param  list<array{role: string, text: string}>  $history
     * @return array<string, mixed>|null null = bukan perintah
     */
    private function commandAnswer(User $user, string $message, ?string $page, array $fileIds, array $history, array $context = []): ?array
    {
        $t = $this->normalize($message);

        // "kirim file ini ke Budi": pakai file terakhir dari percakapan.
        $refersToFile = $this->has($t, '\b(file|foto|gambar|dokumen|lampiran|excel)\s+(ini|itu|tadi|tersebut)\b');
        if ($fileIds === [] && $refersToFile && ! empty($context['file_ids'])) {
            $fileIds = array_values(array_map('strval', (array) $context['file_ids']));
        }
        $owner = $user->userRole() === UserRole::Owner;

        // "minta akses ubah harga": usulan permintaan izin ke Administrator.
        if ($this->has($t, '\b(minta|ajukan|butuh|perlu|request|mohon)\b.*\b(akses|izin|ijin)\b')
            || $this->has($t, '\b(akses|izin|ijin)\b.*\b(ubah|edit|mengubah|ganti)\b')) {
            return $this->accessProposal($user, $message);
        }

        if ($this->isReportRequest($t)) {
            $action = $this->actions->proposeReport($user, $message, $page, [...$history, ['role' => 'user', 'text' => $message]]);

            return $this->finish([
                'reply' => 'Baik, saya siapkan laporan untuk Administrator. Periksa isinya lalu tekan **ACC** untuk mengirim. Admin akan membalas lewat chat ini.',
                'blocks' => [$this->actions->present($action)],
                'suggestions' => [],
            ], ['intent' => 'report_admin']);
        }

        if ($user->userRole() === UserRole::Administrator) {
            if ($this->has($t, '\b(dorong|push|sinkronkan)\b') && $this->has($t, '\bstok\b')) {
                return $this->pushStockProposal($user, $message, $t);
            }

            return null;
        }

        // Paket Bahan Rapat Mingguan 1-Klik (+ otomatis .docx)
        if ($this->has($t, '\b(bahan rapat|paket rapat|rapat mingguan|executive pack|notulen mingguan)\b')) {
            $pack = app(AssistantIntelligenceService::class)->weeklyExecutivePack($user);

            return $this->finish([
                'reply' => $pack['reply'],
                'blocks' => $pack['blocks'],
                'suggestions' => $pack['suggestions'],
                'link' => ['label' => 'Buka Analitik Penjualan', 'href' => '/sales-analytics'],
            ], ['intent' => 'meeting_pack', 'file_ids' => [$pack['file_id']]]);
        }

        // Usulan simpan Target & Standar Bisnis JUNSO (khusus Owner, menunggu ACC)
        if ($this->has($t, '\b(simpan|atur|setel|tetapkan|ubah)\b')
            && $this->has($t, '\b(target omzet|target bulanan|margin minimal|standar margin|safety stock|batas aman stok|rasio iklan|standar bisnis)\b')) {
            return $this->businessTargetsProposal($user, $message, $t);
        }

        // Usulan buat draft PO restock di Gudang ERP (menunggu ACC)
        if ($this->has($t, '\b(buat|buatkan|siapkan|usulkan|order)\b')
            && $this->has($t, '\b(po|purchase order|restock po|po restock|po gudang)\b')) {
            return $this->restockPoProposal($user, $message, $t);
        }

        // Usulan dorong stok SKU ke marketplace (menunggu ACC)
        if ($this->has($t, '\b(dorong|push|sinkronkan)\b')
            && $this->has($t, '\bstok\b')) {
            return $this->pushStockProposal($user, $message, $t);
        }

        $employees = $this->actions->findEmployees($message);
        $toAll = $this->has($t, '\b(semua|seluruh) (karyawan|staf|tim)\b');

        if ($this->has($t, '\b(acc|approve|setujui|setujuin|terima|revisi|tolak)\b')
            && ($this->has($t, '\b(tugas|not|note|laporan|kerjaan|pekerjaan)\b') || $employees->isNotEmpty())) {
            return $owner ? $this->reviewProposal($user, $t, $employees) : $this->ownerOnly('meng-ACC tugas');
        }

        $verb = $this->has($t, '\b(kirim|kirimkan|kasih|kasihkan|berikan|beri|buat|buatkan|suruh|minta|tugaskan|perintahkan|ingatkan|teruskan)\b');
        $strongVerb = $this->has($t, '\b(suruh|tugaskan|perintahkan|ingatkan|teruskan)\b') || $this->has($t, '\bminta\b');
        $noteWord = $this->has($t, '\b(not|note|tugas|catatan|pesan|pengingat)\b');
        $fileWord = $this->has($t, self::FILE_WORDS);

        if ($verb && ($employees->isNotEmpty() || $toAll) && ($noteWord || $strongVerb || $fileWord || $fileIds !== [] || $this->has($t, '\b(ke|kepada)\b'))) {
            return $owner ? $this->noteProposal($user, $message, $t, $toAll ? $this->allEmployees() : $employees, $fileIds) : $this->ownerOnly('mengirim NOT');
        }

        if ($owner && $refersToFile && $fileIds !== [] && $employees->isEmpty()) {
            return $this->askRecipient($fileIds);
        }

        if ($verb && $noteWord && $this->has($t, '\b(ke|untuk|kepada)\b')) {
            return $owner ? $this->askRecipient() : $this->ownerOnly('mengirim NOT');
        }

        if ($fileWord || $this->has($t, '\b(unduh|download|export|ekspor)\b')
            || ($this->has($t, '\b(buat|buatkan|kasih|minta|kirim|kirimkan)\b') && $this->has($t, '\b(file|dokumen)\b'))) {
            return $this->fileAnswer($user, $t);
        }

        if ($fileIds !== [] && $this->detectIntent($t) === null) {
            return $this->uploadReceived($user, $fileIds);
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function accessProposal(User $user, string $message): array
    {
        $permission = Permission::guess($message);
        $options = Permission::forRole($user->userRole());

        if ($permission === null || ! $permission->eligibleFor($user->userRole())) {
            $mine = $user->grantedPermissions();
            $rows = array_map(fn (Permission $p): array => [
                $p->label(),
                in_array($p, $mine, true) ? 'Sudah punya' : 'Belum',
            ], $options);

            return $this->finish([
                'reply' => $options === []
                    ? 'Peran Anda tidak memerlukan izin ubah data.'
                    : 'Izin apa yang ingin Anda minta? Sebutkan bagiannya, misalnya **"minta akses ubah harga produk"**.',
                'blocks' => $rows === [] ? [] : [['type' => 'table', 'title' => 'Izin ubah data Anda', 'columns' => ['Izin', 'Status'], 'rows' => $rows]],
                'suggestions' => array_slice(array_map(
                    fn (Permission $p): string => 'Minta akses '.mb_strtolower($p->label()),
                    array_values(array_filter($options, fn (Permission $p): bool => ! in_array($p, $mine, true))),
                ), 0, 3),
            ], ['intent' => 'request_access']);
        }

        $reason = trim((string) Str::after($message, ':'));
        try {
            $action = $this->actions->proposeAccess($user, $permission, $reason !== trim($message) ? $reason : '');
        } catch (InvalidArgumentException $e) {
            return $this->finish(['reply' => $e->getMessage(), 'blocks' => [], 'suggestions' => []], []);
        }

        return $this->finish([
            'reply' => "Saya siapkan permintaan izin **{$permission->label()}** untuk Administrator. Tekan **ACC** untuk mengirim. Anda akan mendapat notifikasi saat Admin memutuskan.",
            'blocks' => [$this->actions->present($action)],
            'suggestions' => [],
        ], ['intent' => 'request_access']);
    }

    private function isReportRequest(string $t): bool
    {
        return $this->has($t, '\b(hubungkan|hubungi|sambungkan|panggil|lapor|laporkan|kontak|sampaikan)\b.*\badmin(istrator)?\b')
            || $this->has($t, '\badmin(istrator)?\b.*\b(tolong|bantu|hubungi)\b')
            || $this->has($t, '\b(asisten|ai|bot|chat|jawaban|jawabanmu|kamu)\b.*\b(error|eror|rusak|bermasalah|ngaco|aneh|salah terus|tidak jalan|gak jalan)\b');
    }

    /**
     * @return array<string, mixed>
     */
    private function ownerOnly(string $what): array
    {
        return $this->finish([
            'reply' => "Maaf, hanya Owner yang bisa {$what} lewat asisten. Anda tetap bisa membalas dan melaporkan tugas di halaman NOT.",
            'blocks' => [],
            'suggestions' => ['Tugas saya hari ini', 'Pesanan siap kirim'],
            'link' => ['label' => 'Buka NOT', 'href' => '/tasks'],
        ], []);
    }

    /**
     * @return array<string, mixed>
     */
    private function restockPoProposal(User $user, string $message, string $t): array
    {
        $qty = 0;
        if (preg_match('/\b(\d{1,5})\s*(pcs|unit|buah|botol)\b/i', $message, $m)) {
            $qty = (int) $m[1];
        }

        $product = $this->matchProduct($t);
        $skuQuery = $product['match']?->sku;
        if ($skuQuery === null && preg_match('/\b([A-Z0-9]{2,6}[-_]?[A-Z0-9]{2,12})\b/', $message, $m)) {
            $candidate = strtoupper($m[1]);
            if (! in_array($candidate, ['PO', 'ERP', 'SKU', 'AI', 'CRM', 'WIB'], true)) {
                $skuQuery = $candidate;
            }
        }

        try {
            $action = $this->actions->proposeRestockPo($user, $skuQuery, $qty);
        } catch (InvalidArgumentException $e) {
            return $this->finish([
                'reply' => $e->getMessage(),
                'blocks' => [],
                'suggestions' => ['Cek stok kritis hari ini', 'Cek radar anomali operasional'],
                'link' => ['label' => 'Buka Gudang ERP', 'href' => '/warehouse'],
            ], ['intent' => 'create_restock_po']);
        }

        return $this->finish([
            'reply' => 'Saya sudah menyiapkan usulan **Draft Purchase Order (PO) Restock** di Gudang ERP. Periksa daftar SKU dan jumlahnya, lalu tekan **ACC** untuk menyimpan PO.',
            'blocks' => [$this->actions->present($action)],
            'suggestions' => ['Cek radar anomali stok', 'Dorong stok ke marketplace'],
            'link' => ['label' => 'Buka Gudang ERP', 'href' => '/warehouse'],
        ], ['intent' => 'create_restock_po']);
    }

    /**
     * @return array<string, mixed>
     */
    private function pushStockProposal(User $user, string $message, string $t): array
    {
        $product = $this->matchProduct($t);
        $skuQuery = $product['match']?->sku ?? '';
        if ($skuQuery === '' && preg_match('/\bstok\s+(?:sku\s+)?([A-Za-z0-9\-_]{3,24})\b/i', $message, $m)) {
            $candidate = trim($m[1]);
            if (! in_array(strtolower($candidate), ['ke', 'untuk', 'marketplace', 'shopee', 'tiktok', 'website', 'kritis', 'habis'], true)) {
                $skuQuery = $candidate;
            }
        }

        try {
            $action = $this->actions->proposePushStock($user, $skuQuery);
        } catch (InvalidArgumentException $e) {
            return $this->finish([
                'reply' => $e->getMessage(),
                'blocks' => [],
                'suggestions' => ['Cek stok kritis hari ini', 'Status sinkronisasi API'],
                'link' => ['label' => 'Buka Stok dan Toko', 'href' => '/inventory'],
            ], ['intent' => 'push_marketplace_stock']);
        }

        return $this->finish([
            'reply' => 'Saya siapkan usulan **Dorong Stok Marketplace** dari gudang ke kanal aktif yang bertautan. Tekan **ACC** untuk mengeksekusi sinkronisasi stok.',
            'blocks' => [$this->actions->present($action)],
            'suggestions' => ['Status sinkronisasi API'],
            'link' => ['label' => 'Buka Stok dan Toko', 'href' => '/inventory'],
        ], ['intent' => 'push_marketplace_stock']);
    }

    /**
     * @return array<string, mixed>
     */
    private function businessTargetsProposal(User $user, string $message, string $t): array
    {
        if ($user->userRole() !== UserRole::Owner) {
            return $this->ownerOnly('mengatur Target dan Standar Bisnis JUNSO');
        }

        $targets = [];
        if (preg_match('/(?:omzet|target(?:\s+bulanan)?)\s*(?:rp\.?\s*)?(\d+(?:[.,]\d+)?)\s*(miliar|milyar|juta|jt|ribu|rb)?/i', $message, $m)) {
            $rawNum = str_replace(['.', ','], ['', '.'], $m[1]);
            $val = (float) $rawNum;
            $unit = strtolower((string) ($m[2] ?? ''));
            if (in_array($unit, ['juta', 'jt'], true)) {
                $val *= 1_000_000;
            } elseif (in_array($unit, ['miliar', 'milyar'], true)) {
                $val *= 1_000_000_000;
            } elseif (in_array($unit, ['ribu', 'rb'], true)) {
                $val *= 1_000;
            } elseif (str_contains($m[1], '.')) {
                $val = (float) str_replace('.', '', $m[1]);
            }
            if ($val > 0) {
                $targets['monthly_revenue'] = (int) round($val);
            }
        }
        if (preg_match('/margin(?:\s+minimal)?\s*(\d{1,2}(?:[.,]\d)?)\s*%/i', $message, $m)) {
            $targets['min_margin_pct'] = (float) str_replace(',', '.', $m[1]);
        }
        if (preg_match('/(?:safety\s*stock|stok\s+aman|batas\s+aman\s+stok)\s*(\d{1,3})\s*(?:hari|hr)/i', $message, $m)) {
            $targets['safety_stock_days'] = (int) $m[1];
        }
        if (preg_match('/(?:rasio\s+iklan|iklan\s+maks(?:imal)?)\s*(\d{1,2}(?:[.,]\d)?)\s*%/i', $message, $m)) {
            $targets['max_ad_ratio_pct'] = (float) str_replace(',', '.', $m[1]);
        }

        try {
            $action = $this->actions->proposeBusinessTargets($user, $targets);
        } catch (InvalidArgumentException $e) {
            return $this->finish(['reply' => $e->getMessage(), 'blocks' => [], 'suggestions' => []], []);
        }

        return $this->finish([
            'reply' => 'Saya siapkan pembaruan **Target dan Standar Bisnis JUNSO** yang akan dipakai otomatis oleh Radar Anomali, Simulator Promo, dan Bahan Rapat Mingguan. Tekan **ACC** untuk menyimpan.',
            'blocks' => [$this->actions->present($action)],
            'suggestions' => ['Simulasi target omzet bulan ini', 'Cek radar anomali dan kebocoran margin'],
        ], ['intent' => 'save_business_targets']);
    }

    /**
     * @return Collection<int, User>
     */
    private function allEmployees(): Collection
    {
        return User::query()->where('role', UserRole::Karyawan->value)->where('is_active', true)->get(['id', 'name']);
    }

    /**
     * @return array<string, mixed>
     */
    /**
     * @param  list<string>  $fileIds
     */
    private function askRecipient(array $fileIds = []): array
    {
        $names = $this->allEmployees()->pluck('name');

        return $this->finish([
            'reply' => $names->isEmpty()
                ? 'Belum ada akun karyawan aktif. Minta Administrator membuat akun karyawan terlebih dahulu.'
                : 'NOT ini untuk karyawan siapa? Karyawan aktif: '.$names->implode(', ').'.',
            'blocks' => [],
            'suggestions' => $names->take(4)->map(fn ($n) => $fileIds !== [] ? "Kirim file ini ke {$n}" : "Kirim NOT ke {$n}: ")->all(),
        ], $fileIds !== [] ? ['file_ids' => $fileIds] : []);
    }

    /**
     * @param  Collection<int, User>  $employees
     * @param  list<string>  $fileIds
     * @return array<string, mixed>
     */
    private function noteProposal(User $owner, string $message, string $t, Collection $employees, array $fileIds): array
    {
        $toAll = $this->has($t, '\b(semua|seluruh) (karyawan|staf|tim)\b');
        if (! $toAll && $employees->count() > 1) {
            return $this->finish([
                'reply' => 'Ada beberapa karyawan dengan nama mirip: '.$employees->pluck('name')->implode(', ').'. Maksud Anda yang mana?',
                'blocks' => [],
                'suggestions' => $employees->take(4)->map(fn (User $u) => "Kirim NOT ke {$u->name}: ")->all(),
            ], []);
        }

        $content = $this->extractNoteContent($message, $employees);
        $blocks = [];
        $reply = '';

        // "kirim file ini ke Budi": pakai file yang sudah ada, jangan buat baru.
        $reusesFile = $fileIds !== [] && $this->has($t, '\b(file|foto|gambar|dokumen|lampiran|excel)\s+(ini|itu|tadi|tersebut)\b');
        if ($reusesFile && mb_strlen($content) < 25) {
            $content = 'Mohon dicek lampiran berikut.';
        }

        // "kirim excel stok ke Budi": buat file dulu, lalu lampirkan di NOT.
        if (! $reusesFile && $this->has($t, self::FILE_WORDS)) {
            $file = $this->buildFile($owner, $this->normalize($content));
            $fileIds[] = $file['file']->id;
            $blocks[] = $this->files->present($file['file']);
            if ($this->stripFileWords($this->normalize($content)) === '' || mb_strlen($content) < 60) {
                $content = "Berikut file {$file['title']} dari Owner. Mohon dicek.";
            }
        }

        if (trim($content) === '' && $fileIds === []) {
            $names = $employees->pluck('name')->implode(', ');

            return $this->finish([
                'reply' => "Apa isi NOT untuk **{$names}**? Tulis tugasnya, misalnya: \"Kirim NOT ke {$names}: cek stok Sun Shield sebelum jam 3\".",
                'blocks' => [],
                'suggestions' => [],
            ], []);
        }

        // Tanggal, jam, dan prioritas sudah masuk kolomnya sendiri: buang dari judul/isi.
        $stripped = $this->tidy((string) preg_replace(
            '/\b(?:(?:hari ini|besok|lusa)(?: pagi| siang| sore| malam)?|(?:pukul|jam)\s*\d{1,2}(?:[:.]\d{2})?(?: pagi| siang| sore| malam)?|(?:prioritas\s+)?(?:penting|mendesak|urgent|darurat|segera))\b/iu',
            ' ',
            $content,
        ));
        if ($stripped !== '') {
            $content = Str::ucfirst($stripped);
        } elseif ($fileIds === []) {
            $names = $employees->pluck('name')->implode(', ');

            return $this->finish([
                'reply' => "Jadwalnya sudah saya catat. Apa tugasnya untuk **{$names}**? Contoh: \"Kirim NOT ke {$names}: cek stok Sun Shield besok jam 10\".",
                'blocks' => [],
                'suggestions' => [],
            ], []);
        }

        $firstLine = trim((string) preg_split('/(?<=[.!?])\s|\n/', $content)[0]);
        $title = Str::limit($firstLine !== '' ? $firstLine : 'Lampiran dari Owner', 75, '...');
        $description = mb_strlen($content) > mb_strlen($title) ? $content : '';

        $priority = $this->has($t, '\b(mendesak|urgent|darurat|segera)\b') ? 'urgent' : ($this->has($t, '\b(penting|prioritas)\b') ? 'high' : 'normal');
        $date = $this->has($t, '\blusa\b') ? now('Asia/Jakarta')->addDays(2)->toDateString()
            : ($this->has($t, '\bbesok\b') ? now('Asia/Jakarta')->addDay()->toDateString() : null);
        $due = preg_match('/\bjam (\d{1,2})(?: (\d{2}))?\b/', $t, $m) ? sprintf('%02d:%02d', min(23, (int) $m[1]), (int) ($m[2] ?? 0)) : null;

        try {
            $action = $this->actions->proposeNote($owner, $employees->pluck('id')->all(), $title, $description, $priority, $date, $due, $fileIds);
        } catch (InvalidArgumentException $e) {
            return $this->finish(['reply' => $e->getMessage(), 'blocks' => $blocks, 'suggestions' => []], []);
        }

        $reply = 'Ini draf NOT-nya. Belum terkirim: periksa isinya, lalu tekan **ACC dan kirim**.';

        return $this->finish([
            'reply' => $reply,
            'blocks' => [...$blocks, $this->actions->present($action)],
            'suggestions' => [],
        ], ['intent' => 'send_note']);
    }

    /**
     * Ambil isi NOT dari kalimat perintah, buang kata perintah & nama penerima.
     *
     * @param  Collection<int, User>  $employees
     */
    private function extractNoteContent(string $message, Collection $employees): string
    {
        $c = trim($message);
        if (str_contains($c, ':')) {
            return $this->tidy(Str::after($c, ':'));
        }

        $names = $employees->flatMap(fn (User $u) => preg_split('/\s+/', trim((string) $u->name)) ?: [])
            ->filter(fn ($n) => mb_strlen($n) >= 2)
            ->map(fn ($n) => preg_quote($n, '/'))
            ->implode('|');

        // Buang "ke/untuk Budi Santoso" di mana pun posisinya.
        if ($names !== '') {
            $c = (string) preg_replace('/\b(ke|untuk|kepada|buat)\s+((?:'.$names.')\b[\s,]*)+/iu', ' ', $c);
            $c = (string) preg_replace('/^\s*((?:'.$names.')\b[\s,]*)+/iu', '', $c);
        }
        $c = (string) preg_replace('/\b(ke|untuk|kepada)\s+(semua|seluruh)\s+(karyawan|staf|tim)\b/iu', ' ', $c);

        $prefixes = [
            '/^(tolong|mohon|coba|please)\s+/iu',
            '/^(kirim(kan)?|kasih(kan)?|beri(kan)?|buat(kan)?|suruh|minta|tugaskan|perintahkan|ingatkan|teruskan)\s+/iu',
            '/^(sebuah\s+|satu\s+)?(not|note|tugas|catatan|pesan|pengingat)\s+/iu',
            '/^(ke|untuk|kepada|buat)\s+/iu',
            '/^(file|foto|gambar|dokumen|lampiran|excel)\s+(ini|itu|tadi|tersebut)\s*/iu',
            '/^(untuk|agar|supaya|biar|bahwa|yang|dia|mereka)\s+/iu',
        ];
        for ($i = 0; $i < 6; $i++) {
            $before = $c;
            foreach ($prefixes as $p) {
                $c = (string) preg_replace($p, '', ltrim($c));
            }
            if ($names !== '') {
                $c = (string) preg_replace('/^((?:'.$names.')\b[\s,]*)+/iu', '', ltrim($c));
            }
            if ($c === $before) {
                break;
            }
        }

        return $this->tidy($c);
    }

    private function tidy(string $s): string
    {
        $s = trim((string) preg_replace('/\s+/', ' ', $s), " \t\n\r\0\x0B,.;-");

        return $s === '' ? '' : Str::ucfirst($s).(preg_match('/[.!?]$/', $s) ? '' : '.');
    }

    /**
     * @param  Collection<int, User>  $employees
     * @return array<string, mixed>
     */
    private function reviewProposal(User $owner, string $t, Collection $employees): array
    {
        $decision = $this->has($t, '\b(revisi|tolak)\b') ? 'revision' : 'completed';

        $tasks = DailyTask::query()
            ->with('assignee:id,name')
            ->visibleTo($owner)
            ->where('status', TaskStatus::Submitted->value)
            ->when($employees->isNotEmpty(), fn ($q) => $q->whereIn('assigned_to', $employees->pluck('id')))
            ->latest('submitted_at')
            ->limit(5)
            ->get();

        if ($tasks->isEmpty()) {
            return $this->finish([
                'reply' => 'Tidak ada tugas yang menunggu ACC'.($employees->isNotEmpty() ? ' dari '.$employees->pluck('name')->implode(', ') : '').'. Tugas muncul di sini setelah karyawan menandainya "Dilaporkan Selesai".',
                'blocks' => [],
                'suggestions' => ['Status tugas tim', 'Kirim NOT ke karyawan'],
                'link' => ['label' => 'Buka NOT', 'href' => '/tasks'],
            ], []);
        }

        $blocks = $tasks->map(fn (DailyTask $task) => $this->actions->present(
            $this->actions->proposeReview($owner, $task->id, $decision)
        ))->all();

        return $this->finish([
            'reply' => $tasks->count() === 1
                ? 'Ada 1 tugas yang menunggu keputusan Anda. Tekan ACC untuk menyetujuinya.'
                : "Ada {$tasks->count()} tugas yang menunggu keputusan Anda. ACC satu per satu sesuai yang sudah Anda cek.",
            'blocks' => $blocks,
            'suggestions' => [],
            'link' => ['label' => 'Lihat detail di NOT', 'href' => '/tasks'],
        ], ['intent' => 'review_task']);
    }

    /**
     * "buatkan excel produk terlaris bulan ini".
     *
     * @return array<string, mixed>
     */
    private function fileAnswer(User $user, string $t): array
    {
        $built = $this->buildFile($user, $t);

        return $this->finish([
            'reply' => "File **{$built['file']->name}** siap diunduh.\n\n".$built['data']['reply'],
            'blocks' => [$this->files->present($built['file']), ...$built['data']['blocks']],
            'suggestions' => $user->userRole() === UserRole::Owner ? ['Kirim file ini ke karyawan', ...array_slice($built['data']['suggestions'], 0, 2)] : $built['data']['suggestions'],
        ], ['intent' => 'file', 'file_ids' => [$built['file']->id]]);
    }

    /**
     * @return array{file: AssistantFile, data: array<string, mixed>, title: string}
     */
    private function buildFile(User $user, string $t): array
    {
        $format = $this->has($t, '\b(word|docx|dokumen)\b') ? 'docx' : ($this->has($t, '\bcsv\b') ? 'csv' : 'xlsx');
        $topic = $this->stripFileWords($t);
        $topic = $topic !== '' ? $topic : 'ringkasan penjualan';

        $data = $this->dataAnswer($user, $topic);
        $blocks = $data['blocks'];
        if ($blocks === []) {
            $blocks = [['type' => 'list', 'title' => 'Catatan', 'items' => array_map(
                fn ($p) => ['text' => strip_tags(str_replace('**', '', $p))],
                array_values(array_filter(preg_split('/\n+/', $data['reply']) ?: [])),
            )]];
        }

        $title = 'Laporan '.Str::limit($topic, 50, '');
        $file = $this->files->fromBlocks($user, $format, Str::title($title), str_replace('**', '', $data['reply']), $blocks);

        return ['file' => $file, 'data' => $data, 'title' => $title];
    }

    private function stripFileWords(string $t): string
    {
        $t = (string) preg_replace('/\b(tolong|mohon|buat|buatkan|kasih|kasihkan|minta|kirim|kirimkan|unduh|download|export|ekspor|dalam|bentuk|format|file|dokumen|excel|xlsx|spreadsheet|word|docx|csv|dong|ya|saya|aku|ke|untuk|kepada|data|nya|jadi|versi)\b/', ' ', $t);

        return trim((string) preg_replace('/\s+/', ' ', $t));
    }

    /**
     * @param  list<string>  $fileIds
     * @return array<string, mixed>
     */
    private function uploadReceived(User $user, array $fileIds): array
    {
        $names = $this->files->owned($user, $fileIds)->pluck('name')->implode(', ');

        if ($user->userRole() !== UserRole::Owner) {
            return $this->finish([
                'reply' => "File **{$names}** diterima. Untuk mengirim bukti tugas, buka tugasnya di halaman NOT lalu lampirkan di sana.",
                'blocks' => [],
                'suggestions' => [],
                'link' => ['label' => 'Buka NOT', 'href' => '/tasks'],
            ], []);
        }

        $employees = $this->allEmployees()->take(3);

        return $this->finish([
            'reply' => "File **{$names}** diterima. Mau saya teruskan ke karyawan sebagai NOT? Sebutkan nama dan pesannya, misalnya \"kirim ke "
                .($employees->first()->name ?? 'Budi').': tolong cek ya".',
            'blocks' => [],
            'suggestions' => $employees->map(fn (User $u) => "Kirim file ini ke {$u->name}")->all(),
        ], ['file_ids' => $fileIds]);
    }
}
