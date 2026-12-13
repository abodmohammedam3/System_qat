<#
.SYNOPSIS
System_qat - Client Distribution Package Builder

Builds ONE zip file for a client machine:
  System_qat\
    START_HERE.txt
    setup\0_install_and_run.bat  (+ helpers, installers, worker, tools)
    ... the full project (vendor + public\build included, so no internet is needed)

Excluded: .git, node_modules, tests, storage\backups, storage\logs, .env files, *.log, *.zip

Usage:
  powershell -NoProfile -ExecutionPolicy Bypass -File setup\make_client_package.ps1
  powershell -NoProfile -ExecutionPolicy Bypass -File setup\make_client_package.ps1 -OutDir D:\delivery
#>

param(
    [string]$OutDir = "",
    [string]$PackageName = "",
    [switch]$SkipVendor
)

$ErrorActionPreference = "Stop"

$setupDir = $PSScriptRoot
$proj = Split-Path $setupDir -Parent

if (-not $PackageName) { $PackageName = "System_qat_Client_" + (Get-Date -Format "yyyyMMdd") }
if (-not $OutDir) { $OutDir = Join-Path $setupDir "dist_updates" }
New-Item -ItemType Directory -Force -Path $OutDir | Out-Null

foreach ($f in @("artisan", "composer.json", "composer.lock", ".env.example")) {
    if (-not (Test-Path (Join-Path $proj $f))) {
        Write-Error "Missing required file: $f in $proj"
        exit 2
    }
}
if (-not (Test-Path (Join-Path $proj "public\build\manifest.json"))) {
    Write-Warning "public\build\manifest.json is missing. The client will need Node.js and internet to build the frontend."
}

$stagingRoot = Join-Path $env:TEMP ("sq_pkg_" + [guid]::NewGuid().ToString("N"))
$staging = Join-Path $stagingRoot "System_qat"
New-Item -ItemType Directory -Force -Path $staging | Out-Null

$excludeDirs = @(
    (Join-Path $proj ".git"),
    (Join-Path $proj ".freebuff"),
    (Join-Path $proj "node_modules"),
    (Join-Path $proj "tests"),
    (Join-Path $proj "storage\backups"),
    (Join-Path $proj "storage\logs"),
    (Join-Path $proj "setup\dist_updates"),
    (Join-Path $proj "setup\patch"),
    (Join-Path $proj ".phpunit.cache")
)
if ($SkipVendor) { $excludeDirs += (Join-Path $proj "vendor") }

$excludeFiles = @("*.log", ".env", ".env.testing", ".env.backup*", ".phpunit.result.cache", "*.sqlite", ".patch_base.txt", "update_token.txt")
# Nested archives of the setup tools are rebuilt below; keep only the real installer.
$excludeFiles += "System_qat_*.zip"

Write-Output "[1/5] Copying project files..."
$rcArgs = @($proj, $staging, "/E", "/COPY:DAT", "/R:1", "/W:1", "/NFL", "/NDL", "/NP", "/XJ", "/XD") + $excludeDirs + @("/XF") + $excludeFiles
& robocopy @rcArgs | Out-Null
if ($LASTEXITCODE -ge 8) {
    Write-Error "robocopy failed with code $LASTEXITCODE"
    exit 3
}

Write-Output "[2/5] Cleaning machine-specific runtime files..."
# Config/route caches and runtime paths belong to THIS machine. Never ship them.
foreach ($c in @("bootstrap\cache", "storage\framework")) {
    $dir = Join-Path $staging $c
    if (Test-Path $dir) {
        Get-ChildItem $dir -Recurse -File -Force | Where-Object { $_.Name -ne ".gitignore" } | Remove-Item -Force -ErrorAction SilentlyContinue
    }
}
foreach ($d in @("storage\app\runtime", "storage\app\worker", "storage\app\private", "storage\app\public")) {
    $dir = Join-Path $staging $d
    if (Test-Path $dir) { Remove-Item $dir -Recurse -Force -ErrorAction SilentlyContinue }
}
$hot = Join-Path $staging "public\hot"
if (Test-Path $hot) { Remove-Item $hot -Force -ErrorAction SilentlyContinue }
Write-Output "[2/5] Adding START_HERE.txt and the XAMPP installer path..."
$startHere = Join-Path $setupDir "client_START_HERE.txt"
if (Test-Path $startHere) {
    Copy-Item $startHere (Join-Path $staging "START_HERE.txt") -Force
} else {
    Write-Warning "client_START_HERE.txt is missing."
}

$instDir = Join-Path $staging "setup\installers"
New-Item -ItemType Directory -Force -Path $instDir | Out-Null
$marker = @"
ضع ملف مثبّت XAMPP في هذا المجلد بالضبط:

  setup\installers\

الاسم يجب أن يبدأ بـ xampp وينتهي بـ .exe
مثال: xampp-windows-x64-8.2.12-0-VS16-installer.exe

مطلوب PHP 8.2 أو أحدث:
https://www.apachefriends.org/download.html
"@
Set-Content -Path (Join-Path $instDir "PUT_XAMPP_INSTALLER_HERE.txt") -Value $marker -Encoding UTF8

Write-Output "[3/5] Checking the package content..."
$checks = @(
    "artisan",
    "composer.json",
    ".env.example",
    "vendor\autoload.php",
    "setup\0_install_and_run.bat",
    "setup\System_qat_Launcher.bat",
    "setup\helpers\install_helper.ps1",
    "setup\helpers\db_helper.php",
    "setup\helpers\patch_helper.ps1",
    "setup\installers\README.md",
    "setup\worker\install-backup-worker.bat",
    "setup\make_patch.bat",
    "setup\helpers\make_patch.ps1",
    "setup\4_update_from_github.bat",
    "setup\helpers\github_update.ps1",
    "setup\update_config.ini",
    "setup\update_files.txt",
    "setup\1_update_patch_dynamic.bat"
)
$missing = @()
foreach ($c in $checks) {
    if (-not (Test-Path (Join-Path $staging $c))) { $missing += $c }
}
if ($missing.Count -gt 0) {
    Write-Error ("Package is incomplete. Missing: " + ($missing -join ", "))
    exit 4
}

$installer = Get-ChildItem -Path $instDir -Filter "xampp*.exe" -File -ErrorAction SilentlyContinue | Select-Object -First 1
if ($installer) {
    $instMb = [math]::Round($installer.Length / 1MB, 1)
    Write-Output ("[INFO] XAMPP installer in the package: " + $installer.Name + " (" + $instMb + " MB)")
    if ($instMb -lt 140) {
        Write-Warning "The XAMPP installer looks incomplete (140 MB expected). Download it again before you send the package."
    }
} else {
    Write-Warning "No xampp*.exe in setup\installers. The client will need internet for XAMPP."
}

Write-Output "[4/5] Compressing..."
$zipPath = Join-Path $OutDir ($PackageName + ".zip")
if (Test-Path $zipPath) { Remove-Item $zipPath -Force }
$tar = Join-Path $env:SystemRoot "System32\tar.exe"
if (Test-Path $tar) {
    # bsdtar is about 10x faster than ZipFile for 9000 small vendor files.
    & $tar -a -c -f $zipPath -C $stagingRoot "System_qat"
    if ($LASTEXITCODE -ne 0) { Write-Warning "tar failed, falling back to ZipFile." }
}
if (-not (Test-Path $zipPath)) {
    Add-Type -AssemblyName System.IO.Compression.FileSystem
    [System.IO.Compression.ZipFile]::CreateFromDirectory($staging, $zipPath, [System.IO.Compression.CompressionLevel]::Fastest, $true)
}
if (-not (Test-Path $zipPath)) { Write-Error "Package was not created."; exit 5 }

Write-Output "[5/5] Done."
$sizeMb = [math]::Round((Get-Item $zipPath).Length / 1MB, 1)
$hash = (Get-FileHash -Path $zipPath -Algorithm SHA256).Hash
Write-Output "PACKAGE_ZIP=$zipPath"
Write-Output "PACKAGE_MB=$sizeMb"
Write-Output "SHA256=$hash"

Remove-Item $stagingRoot -Recurse -Force -ErrorAction SilentlyContinue
exit 0
