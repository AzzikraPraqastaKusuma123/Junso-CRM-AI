# Deploy & update CRM Junso langsung dari CMD / PowerShell ke Hostinger via FTP + auto-migrate.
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
    [switch]$Build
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
$ftpUser = $cfg['FTP_USER']
$ftpPass = $cfg['FTP_PASSWORD']
$remoteDir = $cfg['FTP_REMOTE_DIR']
$useTls = ($cfg['FTP_USE_TLS'] -eq 'true' -or $cfg['FTP_USE_TLS'] -eq '1')
$crmUrl = if ($cfg['CRM_URL']) { $cfg['CRM_URL'].TrimEnd('/') } else { 'https://crm.junso.id' }

if (-not $ftpUser -or -not $ftpPass) {
    throw 'FTP_USER atau FTP_PASSWORD di .deploy.env masih kosong.'
}

function Escape-CurlConfig([string]$val) {
    return $val.Replace('\', '\\').Replace('"', '\"')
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
    $url = "ftp://${ftpHost}:${ftpPort}${cleanPath}"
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
$addDir($root . '/routes', 'crm-app/routes');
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

Write-Host "Memeriksa koneksi FTP ke ${ftpHost}:${ftpPort} sebagai ${ftpUser}..."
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
    Write-Host 'CHECK SELESAI: Koneksi FTP aktif dan folder CRM terverifikasi aman untuk update.'
    exit 0
}

$paketRoot = Join-Path (Split-Path -Parent $root) 'paket-hostinger'
$zipPath = Join-Path $paketRoot 'update-crm.zip'
$installerName = 'pasang-update-d85a021b7cfb03c4.php'
$installerPath = Join-Path $paketRoot $installerName

if (-not (Test-Path $zipPath)) { throw "File tidak ditemukan: $zipPath" }
if (-not (Test-Path $installerPath)) { throw "File tidak ditemukan: $installerPath" }

$prefix = if ($targetDir -eq '/') { '/' } else { $targetDir + '/' }

Write-Host "Mengunggah update-crm.zip ke ${prefix}update-crm.zip..."
$upZip = Invoke-FtpCurl -RemotePath "${prefix}update-crm.zip" -UploadFile $zipPath
if ($upZip.Code -ne 0) { throw "Gagal upload update-crm.zip: $($upZip.Output)" }

Write-Host "Mengunggah $installerName ke ${prefix}${installerName}..."
$upPhp = Invoke-FtpCurl -RemotePath "${prefix}${installerName}" -UploadFile $installerPath
if ($upPhp.Code -ne 0) { throw "Gagal upload ${installerName}: $($upPhp.Output)" }

$triggerUrl = "${crmUrl}/${installerName}"
Write-Host "Menjalankan update & migrasi database lewat $triggerUrl..."
$prevErr2 = $ErrorActionPreference
$ErrorActionPreference = 'Continue'
try {
    $runOut = & "$env:WINDIR\System32\curl.exe" -sS --fail-with-body --max-time 180 $triggerUrl 2>&1
    $runCode = $LASTEXITCODE
} finally {
    $ErrorActionPreference = $prevErr2
}
Write-Host (($runOut | ForEach-Object { $_.ToString() }) -join "`n")
if ($runCode -ne 0) {
    throw "Eksekusi $triggerUrl gagal (exit $runCode). Cek error di atas dan hapus $installerName jika masih ada di server."
}

Write-Host ''
Write-Host "DEPLOY SELESAI. Buka $crmUrl lalu tekan Ctrl+F5 untuk memuat tampilan terbaru."
