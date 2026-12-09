# Membuat paket zip CRM Junso yang siap diunggah ke Hostinger.
#
# Cara pakai, dari folder Junso-CRM-AI:
#   powershell -ExecutionPolicy Bypass -File scripts\buat-paket-hostinger.ps1
#
# Isi paket: kode aplikasi dan tampilan yang sudah di-build.
# Tidak ikut: .env, vendor, node_modules, tes, log, sesi, cache, file backup,
# dan rekaman debug. Folder vendor dipasang di server lewat composer.

$ErrorActionPreference = 'Stop'
$root = Split-Path -Parent $PSScriptRoot
Set-Location $root

if (-not (Test-Path 'artisan')) {
    throw 'Jalankan skrip ini dari dalam folder Junso-CRM-AI.'
}

Write-Host '1/3 Build tampilan (npm run build)...'
npm run build
if ($LASTEXITCODE -ne 0) { throw 'Build tampilan gagal. Paket tidak dibuat.' }

if (Test-Path 'public\hot') {
    Remove-Item 'public\hot' -Force
}

$outDir = Join-Path (Split-Path -Parent $root) 'paket-hostinger'
New-Item -ItemType Directory -Force -Path $outDir | Out-Null
$stamp = Get-Date -Format 'yyyyMMdd-HHmm'
$zip = Join-Path $outDir "junso-crm-$stamp.zip"

Write-Host '2/3 Menyusun paket zip...'
$excludes = @(
    '.env', '.env.backup', '.env.production', '*.log',
    'node_modules', 'vendor', 'tests', '.phpunit.cache', '.phpunit.result.cache',
    'storage/logs/*', 'storage/framework/sessions/*', 'storage/framework/views/*',
    'storage/framework/cache/data/*', 'storage/framework/testing',
    'storage/app/private/*', 'storage/inertia-devtools', 'public/hot',
    'bootstrap/cache/*.php'
)
$tarArgs = @('-a', '-c', '-f', $zip)
foreach ($e in $excludes) { $tarArgs += "--exclude=$e" }
$tarArgs += @(
    'app', 'bootstrap', 'config', 'database', 'public', 'resources', 'routes',
    'storage', 'artisan', 'composer.json', 'composer.lock', '.env.production.example'
)
& "$env:WINDIR\System32\tar.exe" @tarArgs
if ($LASTEXITCODE -ne 0) { throw 'Pembuatan zip gagal.' }

Write-Host '3/3 Memeriksa isi paket...'
$list = & "$env:WINDIR\System32\tar.exe" -t -f $zip
$bocor = $list | Where-Object { $_ -match '(^|/)\.env$' -or $_ -match '^vendor/' -or $_ -match '^storage/app/private/.' }
if ($bocor) {
    Remove-Item $zip -Force
    throw "Paket dibatalkan karena berisi file yang tidak boleh ikut: $($bocor -join ', ')"
}

$size = [math]::Round((Get-Item $zip).Length / 1MB, 1)
Write-Host ''
Write-Host "Selesai: $zip ($size MB, $($list.Count) file)"
Write-Host 'Langkah berikutnya ada di PANDUAN-HOSTING.md bagian Hostinger.'
