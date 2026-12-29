# Deploy & update CRM Junso langsung dari CMD / PowerShell ke Hostinger via FTPS (TLS) + auto-migrate.
#
# Persiapan sekali saja:
#   copy .deploy.env.example .deploy.env
#   lalu isi FTP_PASSWORD di dalam .deploy.env (jangan pernah bagikan file .deploy.env).
#
# Pemakaian dari folder Junso-CRM-AI:
#   1) Tes koneksi & cek folder server dulu (tanpa upload):
#      powershell -ExecutionPolicy Bypass -File scripts\deploy-hostinger.ps1 -CheckOnly
#   2) Upload update-crm.zip yang sudah ada & jalankan migrate di server:
#      powershell -ExecutionPolicy Bypass -File scripts\deploy-hostinger.ps1
#   3) Build ulang tampilan (npm run build), kemas update-crm.zip baru, lalu upload & migrate:
#      powershell -ExecutionPolicy Bypass -File scripts\deploy-hostinger.ps1 -Build

param(
    [switch]$CheckOnly,
    [switch]$Build,
    [switch]$AllowInsecureFtp
)

$ErrorActionPreference = 'Stop'
$root = Split-Path -Parent $PSScriptRoot
Set-Location $root

if (-not (Test-Path 'artisan')) {
    throw 'Jalankan skrip ini dari dalam folder Junso-CRM-AI.'
}

$envFile = Join-Path $root '.deploy.env'
if (-not (Test-Path $envFile)) {
    throw 'File .deploy.env belum ada. Jalankan: copy .deploy.env.example .deploy.env lalu isi FTP_PASSWORD.'
}

$cfg = @{}
foreach ($line in Get-Content $envFile) {
    $t = $line.Trim()
    if ($t -eq '' -or $t.StartsWith('#')) { continue }
    $idx = $t.IndexOf('=')
    if ($idx -lt 1) { continue }
    $k = $t.Substring(0, $idx).Trim()
    $v = $t.Substring($idx + 1).Trim().Trim('"').Trim("'")
    $cfg[$k] = $v
}

$ftpHost = if ($cfg['FTP_HOST']) { $cfg['FTP_HOST'] } else { '151.106.116.58' }
$ftpPort = if ($cfg['FTP_PORT']) { $cfg['FTP_PORT'] } else { '21' }
$ftpTlsHost = if ($cfg['FTP_TLS_HOST']) { $cfg['FTP_TLS_HOST'] } else { '' }
$ftpUser = $cfg['FTP_USER']
$ftpPass = $cfg['FTP_PASSWORD']
$remoteDir = $cfg['FTP_REMOTE_DIR']
$tlsSetting = if ($cfg.ContainsKey('FTP_USE_TLS')) { $cfg['FTP_USE_TLS'].ToLowerInvariant() } else { 'true' }
$useTls = -not ($tlsSetting -eq 'false' -or $tlsSetting -eq '0')
$crmUrl = if ($cfg['CRM_URL']) { $cfg['CRM_URL'].TrimEnd('/') } else { 'https://crm.junso.id' }

if (-not $ftpUser -or -not $ftpPass) {
    throw 'FTP_USER atau FTP_PASSWORD di .deploy.env masih kosong.'
}

if (-not $useTls -and -not $AllowInsecureFtp) {
    throw 'FTP tanpa TLS ditolak demi keamanan kredensial. Setel FTP_USE_TLS=true di .deploy.env (atau tambahkan -AllowInsecureFtp hanya untuk darurat).'
}

if (-not $crmUrl.StartsWith('https://')) {
    throw "CRM_URL wajib menggunakan HTTPS (nilai saat ini: $crmUrl)."
}

function Escape-CurlConfig([string]$val) {
    return $val.Replace('\', '\\').Replace('"', '\"')
}

function New-RandomHex([int]$byteCount) {
    $bytes = New-Object byte[] $byteCount
    $rng = [System.Security.Cryptography.RandomNumberGenerator]::Create()
    try {
        $rng.GetBytes($bytes)
    } finally {
        $rng.Dispose()
    }
    return ([System.BitConverter]::ToString($bytes) -replace '-', '').ToLowerInvariant()
}

function Invoke-FtpCurl {
    param(
        [string]$RemotePath,
        [string]$UploadFile = '',
        [switch]$ListOnly
    )
    $cleanPath = '/' + $RemotePath.Trim('/')
    if ($cleanPath -ne '/' -and -not $UploadFile -and -not $cleanPath.EndsWith('/')) {
        $cleanPath += '/'
    }
    $connectHost = if ($useTls -and $ftpTlsHost) { $ftpTlsHost } else { $ftpHost }
    $url = "ftp://${connectHost}:${ftpPort}${cleanPath}"
    $cred = "$(Escape-CurlConfig $ftpUser):$(Escape-CurlConfig $ftpPass)"

    $lines = @(
        "url = `"$url`""
        "user = `"$cred`""
        'silent'
        'show-error'
        'fail-with-body'
        'connect-timeout = 20'
        'max-time = 300'
    )
    if ($useTls) {
        $lines += 'ssl-reqd'
        if ($ftpTlsHost) {
            $lines += "resolve = `"${ftpTlsHost}:${ftpPort}:${ftpHost}`""
        }
    }
    if ($ListOnly) {
        $lines += 'list-only'
    }
    if ($UploadFile -ne '') {
        $lines += "upload-file = `"$(Escape-CurlConfig $UploadFile)`""
    }

    $stdin = ($lines -join "`n") + "`n"
    $tmpCfg = [System.IO.Path]::GetTempFileName()
    $prevErr = $ErrorActionPreference
    $ErrorActionPreference = 'Continue'
    try {
        [System.IO.File]::WriteAllText($tmpCfg, $stdin, (New-Object System.Text.UTF8Encoding($false)))
        $out = & "$env:WINDIR\System32\curl.exe" --config $tmpCfg 2>&1
        $code = $LASTEXITCODE
    } finally {
        $ErrorActionPreference = $prevErr
        Remove-Item $tmpCfg -Force -ErrorAction SilentlyContinue
    }
    return @{ Code = $code; Output = (($out | ForEach-Object { $_.ToString() }) -join "`n") }
}

if ($Build) {
    Write-Host '1/4 Build tampilan terbaru (npm run build)...'
    npm run build
    if ($LASTEXITCODE -ne 0) { throw 'npm run build gagal.' }
    if (Test-Path 'public\hot') { Remove-Item 'public\hot' -Force }

    $paketDir = Join-Path (Split-Path -Parent $root) 'paket-hostinger'
    New-Item -ItemType Directory -Force -Path $paketDir | Out-Null
    $zipOut = Join-Path $paketDir 'update-crm.zip'
    if (Test-Path $zipOut) {
        $arsipDir = Join-Path $paketDir 'arsip'
        New-Item -ItemType Directory -Force -Path $arsipDir | Out-Null
        $stamp = Get-Date -Format 'yyyyMMdd-HHmmss'
        Copy-Item $zipOut (Join-Path $arsipDir "update-crm-$stamp.zip") -Force
    }

    Write-Host '2/4 Mengemas ulang paket-hostinger\update-crm.zip...'
    $phpBuildScript = @'
$root = $argv[1];
$outZip = $argv[2];
$tmpZip = $outZip . '.tmp';
@unlink($tmpZip);
$zip = new ZipArchive();
if ($zip->open($tmpZip, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
    fwrite(STDERR, "Gagal membuat zip\n");
    exit(1);
}
$addDir = function (string $srcDir, string $zipPrefix, array $skipDirs = []) use ($zip, &$addDir): void {
    if (!is_dir($srcDir)) return;
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($srcDir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ($it as $item) {
        $rel = str_replace('\\', '/', substr($item->getPathname(), strlen($srcDir) + 1));
        $skip = false;
        foreach ($skipDirs as $sd) {
            if ($rel === $sd || str_starts_with($rel, $sd . '/')) {
                $skip = true;
                break;
            }
        }
        if ($skip || str_contains($rel, '.env')) continue;
        $entry = $zipPrefix . '/' . $rel;
        if ($item->isDir()) {
            $zip->addEmptyDir($entry);
        } else {
            $zip->addFile($item->getPathname(), $entry);
        }
    }
};
$addDir($root . '/app', 'crm-app/app');
$addDir($root . '/bootstrap', 'crm-app/bootstrap', ['cache']);
$addDir($root . '/config', 'crm-app/config');
$addDir($root . '/database', 'crm-app/database', ['factories']);
$addDir($root . '/resources/views', 'crm-app/resources/views');
$addDir($root . '/resources/android', 'crm-app/resources/android');
$addDir($root . '/routes', 'crm-app/routes');
$crmHtaccess = $root . '/resources/hostinger/crm-app.htaccess';
if (is_file($crmHtaccess)) {
    $zip->addFile($crmHtaccess, 'crm-app/.htaccess');
}
$addDir($root . '/public/build', 'build');
$addDir($root . '/public/icons', 'icons');
foreach (['sw.js', 'not-app.webmanifest', 'manifest.webmanifest', 'offline.html'] as $pubFile) {
    $fullPub = $root . '/public/' . $pubFile;
    if (is_file($fullPub)) {
        $zip->addFile($fullPub, $pubFile);
    }
}
$zip->close();
rename($tmpZip, $outZip);
echo "ZIP OK: " . filesize($outZip) . " bytes\n";
'@
    $tmpPhp = [System.IO.Path]::GetTempFileName()
    try {
        Set-Content -Path $tmpPhp -Value ("<?php`n" + $phpBuildScript) -Encoding UTF8
        php $tmpPhp $root $zipOut
        if ($LASTEXITCODE -ne 0) { throw 'Gagal mengemas update-crm.zip.' }
    } finally {
        Remove-Item $tmpPhp -Force -ErrorAction SilentlyContinue
    }
}

Write-Host "Memeriksa koneksi FTPS (TLS=$useTls) ke ${ftpHost}:${ftpPort} sebagai ${ftpUser}..."
$candidates = if ($remoteDir) {
    @($remoteDir)
} else {
    @('/', '/public_html/crm', '/domains/junso.id/public_html/crm')
}

$targetDir = $null
foreach ($cand in $candidates) {
    $res = Invoke-FtpCurl -RemotePath $cand -ListOnly
    if ($res.Code -ne 0) {
        if ($cand -eq $candidates[0]) {
            throw "Gagal login/terhubung FTP ke ${ftpHost}:${ftpPort}. Detail: $($res.Output)"
        }
        continue
    }
    $entries = $res.Output -split "`r?`n" | ForEach-Object { $_.Trim() } | Where-Object { $_ -ne '' }
    if (($entries -contains 'index.php') -and ($entries -contains 'crm-app')) {
        $targetDir = if ($cand -eq '/') { '/' } else { '/' + $cand.Trim('/') }
        Write-Host "Folder CRM ditemukan di FTP path: $targetDir"
        break
    } elseif ($cand -eq $candidates[-1] -and -not $targetDir) {
        Write-Host "Isi folder '$cand':"
        $entries | ForEach-Object { Write-Host "  - $_" }
    }
}

if (-not $targetDir) {
    throw 'Tidak menemukan index.php dan crm-app/ secara bersamaan di path FTP yang dicek. Isi FTP_REMOTE_DIR di .deploy.env dengan path folder yang benar.'
}

if ($CheckOnly) {
    Write-Host 'CHECK SELESAI: Koneksi FTPS aktif dan folder CRM terverifikasi aman untuk update.'
    exit 0
}

$paketRoot = Join-Path (Split-Path -Parent $root) 'paket-hostinger'
$zipPath = Join-Path $paketRoot 'update-crm.zip'
if (-not (Test-Path $zipPath)) { throw "File tidak ditemukan: $zipPath" }

# Hasilkan nama file pemasang acak + token sekali pakai (header X-Deploy-Token) + masa berlaku 10 menit.
$installerName = 'pasang-update-' + (New-RandomHex 12) + '.php'
$deployToken = New-RandomHex 32
$expiresAt = [DateTimeOffset]::UtcNow.ToUnixTimeSeconds() + 600
$tmpInstaller = [System.IO.Path]::GetTempFileName()

$installerCode = @'
<?php
declare(strict_types=1);

@set_time_limit(300);
header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');

$expectedToken = '__DEPLOY_TOKEN__';
$expiresAt = __EXPIRES_AT__;
$root = __DIR__;
$zipPath = $root.'/update-crm.zip';

$cleanupAndExit = static function (int $status, string $message) use ($zipPath): never {
    http_response_code($status);
    @unlink($zipPath);
    $deleted = @unlink(__FILE__);
    echo $message."\n".($deleted
        ? "File pemasang dan zip sudah dihapus.\n"
        : "PERINGATAN: Hapus manual file pemasang ini dari File Manager Hostinger!\n");
    exit;
};

if (time() > $expiresAt) {
    $cleanupAndExit(410, 'Token pemasang sudah kedaluwarsa.');
}

$givenToken = (string) ($_SERVER['HTTP_X_DEPLOY_TOKEN'] ?? '');
if ($givenToken === '' || ! hash_equals($expectedToken, $givenToken)) {
    http_response_code(403);
    echo "Akses ditolak.\n";
    exit;
}

if (! is_file($zipPath)) {
    $cleanupAndExit(400, 'File update-crm.zip tidak ditemukan di server.');
}

if (! class_exists(ZipArchive::class)) {
    $cleanupAndExit(500, 'Server tidak mendukung ZipArchive.');
}

$zip = new ZipArchive;
if ($zip->open($zipPath) !== true) {
    $cleanupAndExit(400, 'Zip rusak atau tidak bisa dibuka.');
}

for ($i = 0; $i < $zip->numFiles; $i++) {
    $name = (string) $zip->getNameIndex($i);
    $stat = $zip->statIndex($i);
    $extAttr = (int) ($stat['external_attributes'] ?? 0);
    $unixMode = ($extAttr >> 16) & 0170000;
    if ($unixMode === 0120000) {
        $zip->close();
        $cleanupAndExit(400, "Isi zip tidak valid (symlink ditolak): {$name}. Tidak ada yang dipasang.");
    }
    $allowed = str_starts_with($name, 'crm-app/')
        || str_starts_with($name, 'build/')
        || str_starts_with($name, 'icons/')
        || in_array($name, ['sw.js', 'not-app.webmanifest', 'manifest.webmanifest', 'offline.html'], true);
    $badPublicScript = (str_starts_with($name, 'build/') || str_starts_with($name, 'icons/'))
        && (bool) preg_match('/\.(?:php|phtml|phar|htaccess|ini)$/i', $name);
    if (! $allowed || $badPublicScript || str_contains($name, '..') || str_contains($name, chr(92)) || str_contains($name, '/.env')) {
        $zip->close();
        $cleanupAndExit(400, "Isi zip tidak dikenal: {$name}. Tidak ada yang dipasang.");
    }
}

$total = $zip->numFiles;
if (! $zip->extractTo($root)) {
    $zip->close();
    $cleanupAndExit(500, 'Gagal mengekstrak zip.');
}
$zip->close();
echo "1. {$total} file terpasang.\n";

if (function_exists('opcache_reset')) {
    @opcache_reset();
}

require $root.'/crm-app/vendor/autoload.php';
$app = require $root.'/crm-app/bootstrap/app.php';
$app->usePublicPath($root);
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

try {
    $code = $kernel->call('migrate', ['--force' => true]);
    echo "2. Database:\n".trim($kernel->output())."\n";
} catch (Throwable $e) {
    @file_put_contents($root.'/crm-app/storage/logs/laravel.log', '['.date('Y-m-d H:i:s')."] production.ERROR: Update migrate failed: ".$e->getMessage()."\n", FILE_APPEND);
    $cleanupAndExit(500, '2. Migrasi database GAGAL. Cek detail di Log Run Aplikasi (/admin/run-logs).');
}

try {
    $app->make(App\Services\Not\NotGroupService::class)->ensure();
    echo "3. Grup wajib NOT (Asisten Junso dan Masalah Teknis) dipastikan aktif.\n";
} catch (Throwable) {
    // Akan otomatis terbentuk saat /tasks dibuka.
}

try {
    $apkSynced = $app->make(App\Services\AndroidApp\AndroidAppReleaseService::class)->syncBundledRelease();
    echo $apkSynced
        ? "4. APK Android bawaan siap diunduh di /unduh-aplikasi.\n"
        : "4. APK Android sudah tersedia pada versi terbaru.\n";
} catch (Throwable) {
    // Akan otomatis disiapkan saat halaman /unduh-aplikasi dibuka.
}

$kernel->call('optimize:clear');
echo "5. Cache dibersihkan.\n";

$cleanupAndExit($code === 0 ? 200 : 500, $code === 0 ? 'SELESAI. Update berhasil dipasang.' : 'Migrasi selesai dengan peringatan.');
'@
$installerCode = $installerCode.Replace('__DEPLOY_TOKEN__', $deployToken).Replace('__EXPIRES_AT__', [string]$expiresAt)
[System.IO.File]::WriteAllText($tmpInstaller, $installerCode, (New-Object System.Text.UTF8Encoding($false)))

$prefix = if ($targetDir -eq '/') { '/' } else { $targetDir + '/' }

try {
    Write-Host "Mengunggah update-crm.zip ke ${prefix}update-crm.zip..."
    $upZip = Invoke-FtpCurl -RemotePath "${prefix}update-crm.zip" -UploadFile $zipPath
    if ($upZip.Code -ne 0) { throw "Gagal upload update-crm.zip: $($upZip.Output)" }

    Write-Host "Mengunggah pemasang sekali pakai ($installerName) ke ${prefix}${installerName}..."
    $upPhp = Invoke-FtpCurl -RemotePath "${prefix}${installerName}" -UploadFile $tmpInstaller
    if ($upPhp.Code -ne 0) { throw "Gagal upload ${installerName}: $($upPhp.Output)" }

    $triggerUrl = "${crmUrl}/${installerName}"
    Write-Host "Menjalankan update dan migrasi database terautentikasi lewat $triggerUrl..."
    $tmpHeaderCfg = [System.IO.Path]::GetTempFileName()
    $prevErr2 = $ErrorActionPreference
    $ErrorActionPreference = 'Continue'
    try {
        $curlLines = @(
            "url = `"$(Escape-CurlConfig $triggerUrl)`""
            "header = `"X-Deploy-Token: $deployToken`""
            'silent'
            'show-error'
            'fail-with-body'
            'max-time = 180'
        )
        [System.IO.File]::WriteAllText($tmpHeaderCfg, ($curlLines -join "`n") + "`n", (New-Object System.Text.UTF8Encoding($false)))
        $runOut = & "$env:WINDIR\System32\curl.exe" --config $tmpHeaderCfg 2>&1
        $runCode = $LASTEXITCODE
    } finally {
        $ErrorActionPreference = $prevErr2
        Remove-Item $tmpHeaderCfg -Force -ErrorAction SilentlyContinue
    }
    Write-Host (($runOut | ForEach-Object { $_.ToString() }) -join "`n")
    if ($runCode -ne 0) {
        throw "Eksekusi $triggerUrl gagal (exit $runCode). Cek error di atas dan hapus $installerName jika masih ada di server."
    }
} finally {
    Remove-Item $tmpInstaller -Force -ErrorAction SilentlyContinue
}

Write-Host ''
Write-Host "DEPLOY SELESAI. Buka $crmUrl lalu tekan Ctrl+F5 untuk memuat tampilan terbaru."
