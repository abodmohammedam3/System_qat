<#
.SYNOPSIS
System_qat - Client Distribution Package Builder.

Builds ONE standalone ZIP for a client machine:
  System_qat\
    START_HERE.txt
    USER_GUIDE.md
    VERSION / Release_Info.json
    setup\ (installer, launcher, updater, backup, diagnostics, recovery, installers\xampp*.exe)
    application files + vendor + public\build

Validation (fails the build on problems):
  - vendor\autoload.php and public\build\manifest.json exist and all referenced assets exist
  - XAMPP installer present and not truncated (offline requirement, override with -AllowOnlineInstaller)
  - no .env, tokens, private signing keys, logs, databases, tests, node_modules, .git, scripts
  - all required runtime tools exist
  - writes Release_Info.json and storage\app\system_version.json with the package version
#>
param(
    [string]$OutDir = "",
    [string]$PackageName = "",
    [string]$Version = "",
    [switch]$SkipVendor,
    [switch]$AllowOnlineInstaller
)

$ErrorActionPreference = "Stop"
. (Join-Path $PSScriptRoot "helpers\common_lib.ps1")

$setupDir = $PSScriptRoot
$proj = Split-Path -Parent $setupDir

$releaseCfg = Read-IniFile -Path (Join-Path $setupDir "release_config.ini")
if (-not $Version) {
    $vFile = Join-Path $proj "VERSION"
    if (Test-Path -LiteralPath $vFile) { $Version = (Get-Content -LiteralPath $vFile -Raw).Trim() }
}
if (-not $Version -and $releaseCfg.ContainsKey("Version")) { $Version = $releaseCfg["Version"] }
if (-not (Test-SemVer -Version $Version)) {
    Write-Error "Release version is missing or invalid. Set Version= in setup\release_config.ini or pass -Version x.y.z."
    exit 2
}
$minVersion = if ($releaseCfg.ContainsKey("MinVersion") -and $releaseCfg["MinVersion"]) { $releaseCfg["MinVersion"] } else { "2.0.0" }
$build = if ($releaseCfg.ContainsKey("Build")) { $releaseCfg["Build"] } else { "1" }

if (-not $PackageName) { $PackageName = "System_qat_Client_${Version}_" + (Get-Date -Format "yyyyMMdd") }
if (-not $OutDir) { $OutDir = Join-Path $setupDir "dist_updates" }
New-Item -ItemType Directory -Force -Path $OutDir | Out-Null

$failures = New-Object System.Collections.Generic.List[string]
foreach ($f in @("artisan", "composer.json", "composer.lock", ".env.example")) {
    if (-not (Test-Path -LiteralPath (Join-Path $proj $f))) { $failures.Add("Missing required file: $f") }
}
if (-not $SkipVendor -and -not (Test-Path -LiteralPath (Join-Path $proj "vendor\autoload.php"))) {
    $failures.Add("vendor\autoload.php is missing. Run composer install --no-dev before packaging.")
}
$buildManifest = Join-Path $proj "public\build\manifest.json"
if (-not (Test-Path -LiteralPath $buildManifest)) {
    $failures.Add("public\build\manifest.json is missing. Run npm run build on the developer machine before packaging.")
} else {
    try {
        $refs = Get-ViteReferencedFiles -BuildDir (Join-Path $proj "public\build")
        foreach ($r in $refs.Keys) {
            if ($r -eq "manifest.json") { continue }
            $ap = Join-Path $proj ("public\build\" + ($r -replace "/", "\"))
            if (-not (Test-Path -LiteralPath $ap -PathType Leaf)) { $failures.Add("Vite manifest references missing asset: $r") }
        }
    } catch { $failures.Add("public\build\manifest.json is unreadable.") }
}

$installersDir = Join-Path $setupDir "installers"
$installerExe = $null
if (Test-Path -LiteralPath $installersDir) {
    $installerExe = Get-ChildItem -LiteralPath $installersDir -Filter "xampp*.exe" -File -ErrorAction SilentlyContinue | Sort-Object Name -Descending | Select-Object -First 1
}
if (-not $installerExe) {
    if (-not $AllowOnlineInstaller) {
        $failures.Add("Offline package requirement: XAMPP installer (xampp*.exe) is missing in setup\installers. Put it there or pass -AllowOnlineInstaller.")
    }
} else {
    $instMb = [math]::Round($installerExe.Length / 1MB, 1)
    if ($instMb -lt 140) { $failures.Add("XAMPP installer looks incomplete ($instMb MB): $($installerExe.Name)") }
}
if ($failures.Count -gt 0) {
    foreach ($f in $failures) { Write-Output "[FAILED] $f" }
    exit 2
}

$stagingRoot = Join-Path $env:TEMP ("sq_pkg_" + [guid]::NewGuid().ToString("N"))
$staging = Join-Path $stagingRoot "System_qat"
New-Item -ItemType Directory -Force -Path $staging | Out-Null

$excludeDirs = @(
    (Join-Path $proj ".git"),
    (Join-Path $proj ".freebuff"),
    (Join-Path $proj ".cloud-attachments"),
    (Join-Path $proj "node_modules"),
    (Join-Path $proj "tests"),
    (Join-Path $proj "scripts"),
    (Join-Path $proj "storage\backups"),
    (Join-Path $proj "storage\logs"),
    (Join-Path $proj "storage\diagnostics"),
    (Join-Path $proj "storage\app\runtime"),
    (Join-Path $proj "storage\app\worker"),
    (Join-Path $proj "storage\app\private"),
    (Join-Path $proj "storage\app\public"),
    (Join-Path $proj "storage\app\update_staging"),
    (Join-Path $proj "storage\framework\cache"),
    (Join-Path $proj "storage\framework\sessions"),
    (Join-Path $proj "storage\framework\views"),
    (Join-Path $proj "bootstrap\cache"),
    (Join-Path $proj "setup\dist_updates"),
    (Join-Path $proj "setup\patch"),
    (Join-Path $proj "setup\keys"),
    (Join-Path $proj "setup\tests"),
    (Join-Path $proj "setup\readable"),
    (Join-Path $proj ".phpunit.cache")
)
if ($SkipVendor) { $excludeDirs += (Join-Path $proj "vendor") }

$excludeFiles = @(
    "*.log", "*.sql", "*.sqlite", "*.zip", ".env", ".env.testing", ".env.backup*", ".env.production", ".env.local",
    ".phpunit.result.cache", ".patch_base.txt", "update_token.txt", "System_qat_*.zip", "*.bak", "*.backup",
    "fixed.md", "SETUP_*.md", "AI_ACCEPTANCE_TEST_PLAN.md", "CLIENT_DELIVERY_AND_UPDATE_GUIDE.md", "WORKFLOW_GUIDE.md"
)

Write-Output "[1/5] Copying project files..."
$rcArgs = @($proj, $staging, "/E", "/COPY:DAT", "/R:1", "/W:1", "/NFL", "/NDL", "/NP", "/XJ", "/XD") + $excludeDirs + @("/XF") + $excludeFiles
& robocopy @rcArgs | Out-Null
if ($LASTEXITCODE -ge 8) {
    Remove-Item -LiteralPath $stagingRoot -Recurse -Force -ErrorAction SilentlyContinue
    Write-Error "robocopy failed with code $LASTEXITCODE"
    exit 3
}

Write-Output "[2/5] Cleaning machine-specific runtime files..."
foreach ($dirRel in @("bootstrap\cache", "storage\framework\cache", "storage\framework\sessions", "storage\framework\views", "storage\logs", "storage\app\runtime", "storage\app\worker", "storage\app\private", "storage\app\public", "storage\app\update_staging", "storage\backups", "storage\diagnostics")) {
    $dir = Join-Path $staging $dirRel
    if (Test-Path -LiteralPath $dir) {
        Get-ChildItem -LiteralPath $dir -Force -ErrorAction SilentlyContinue | Remove-Item -Recurse -Force -ErrorAction SilentlyContinue
    }
}
foreach ($keepDir in @("storage\logs", "storage\framework\cache\data", "storage\framework\sessions", "storage\framework\views", "storage\app\private", "storage\app\public", "storage\app\runtime", "bootstrap\cache")) {
    New-Item -ItemType Directory -Force -Path (Join-Path $staging $keepDir) | Out-Null
}
$hot = Join-Path $staging "public\hot"
if (Test-Path -LiteralPath $hot) { Remove-Item -LiteralPath $hot -Force -ErrorAction SilentlyContinue }

Write-Output "[3/5] Adding version, guide and setup runtime checks..."
$startHere = Join-Path $setupDir "client_START_HERE.txt"
if (Test-Path -LiteralPath $startHere) { Copy-Item -LiteralPath $startHere -Destination (Join-Path $staging "START_HERE.txt") -Force }
$userGuide = Join-Path $proj "SETUP_USER_GUIDE.md"
if (Test-Path -LiteralPath $userGuide) { Copy-Item -LiteralPath $userGuide -Destination (Join-Path $staging "USER_GUIDE.md") -Force }

$releaseInfo = [PSCustomObject]@{
    product     = "System_qat"
    version     = $Version
    build       = $build
    min_version = $minVersion
    created_at  = (Get-Date).ToString("o")
    type        = "client-package"
}
Write-JsonFile -Path (Join-Path $staging "Release_Info.json") -Object $releaseInfo
Write-Utf8NoBom -Path (Join-Path $staging "VERSION") -Content ($Version + "`n")

foreach ($chk in @("artisan", "composer.json", ".env.example", "vendor\autoload.php", "public\build\manifest.json")) {
    if (-not (Test-Path -LiteralPath (Join-Path $staging $chk))) { Write-Error "Package staging is missing: $chk"; exit 4 }
}
if (Test-Path -LiteralPath $buildManifest) {
    $bm2 = Read-JsonFile -Path (Join-Path $staging "public\build\manifest.json")
    if (-not $bm2) { Write-Error "Staged Vite manifest is unreadable."; exit 4 }
}

$installHelper = Join-Path $setupDir "helpers\install_helper.ps1"
$wr = Invoke-External -FilePath "powershell.exe" -ArgumentList @("-NoProfile", "-ExecutionPolicy", "Bypass", "-File", $installHelper, "-Action", "write-version", "-ProjectDir", $staging, "-Version", $Version, "-Build", $build, "-PackageId", "client-$Version-$build", "-SourceRef", "client-package") -TimeoutSec 60
if ($wr.ExitCode -ne 0) { Remove-Item -LiteralPath $stagingRoot -Recurse -Force -ErrorAction SilentlyContinue; Write-Error "Failed to write version file into package staging."; exit 4 }

$required = @(
    "setup\0_install_and_run.bat",
    "setup\System_qat_Launcher.bat",
    "setup\System_qat_Stop.bat",
    "setup\System_qat_Restart.bat",
    "setup\Create_Diagnostics_Report.bat",
    "setup\System_qat_Recovery.bat",
    "setup\System_qat_Uninstall.bat",
    "setup\1_update_patch_dynamic.bat",
    "setup\4_update_from_github.bat",
    "setup\make_patch.bat",
    "setup\helpers\install_helper.ps1",
    "setup\helpers\db_helper.php",
    "setup\helpers\patch_helper.ps1",
    "setup\helpers\common_lib.ps1",
    "setup\helpers\backup_lib.ps1",
    "setup\helpers\backup_manager.ps1",
    "setup\helpers\update_engine.ps1",
    "setup\helpers\launcher.ps1",
    "setup\helpers\diagnostics.ps1",
    "setup\helpers\recovery.ps1",
    "setup\helpers\make_patch.ps1",
    "setup\helpers\github_update.ps1",
    "setup\worker\install-backup-worker.bat",
    "setup\update_config.ini",
    "setup\update_files.txt",
    "setup\update_public_key.xml",
    "setup\release_config.ini",
    "setup\backup_config.ini"
)
$missing = @()
foreach ($c in $required) { if (-not (Test-Path -LiteralPath (Join-Path $staging $c))) { $missing += $c } }
if ($missing.Count -gt 0) {
    Remove-Item -LiteralPath $stagingRoot -Recurse -Force -ErrorAction SilentlyContinue
    Write-Error ("Package is incomplete. Missing: " + ($missing -join ", "))
    exit 4
}

# Forbidden secret / developer artifact scan.
$forbidden = @()
if (Test-Path -LiteralPath (Join-Path $staging ".env")) { $forbidden += ".env" }
if (Test-Path -LiteralPath (Join-Path $staging ".env.testing")) { $forbidden += ".env.testing" }
if (Test-Path -LiteralPath (Join-Path $staging "setup\update_token.txt")) { $forbidden += "setup\update_token.txt" }
if (Test-Path -LiteralPath (Join-Path $staging "setup\.patch_base.txt")) { $forbidden += "setup\.patch_base.txt" }
if (Test-Path -LiteralPath (Join-Path $staging "setup\keys")) { $forbidden += "setup\keys" }
if (Test-Path -LiteralPath (Join-Path $staging "setup\tests")) { $forbidden += "setup\tests" }
if (Test-Path -LiteralPath (Join-Path $staging "setup\readable")) { $forbidden += "setup\readable" }
foreach ($envF in (Get-ChildItem -LiteralPath $staging -File -Force -Filter ".env.*" -ErrorAction SilentlyContinue)) {
    if ($envF.Name -ne ".env.example") { $forbidden += $envF.Name }
}
if (Test-Path -LiteralPath (Join-Path $staging "scripts")) { $forbidden += "scripts" }
if (Test-Path -LiteralPath (Join-Path $staging "tests")) { $forbidden += "tests" }
if (Test-Path -LiteralPath (Join-Path $staging "node_modules")) { $forbidden += "node_modules" }
if (Test-Path -LiteralPath (Join-Path $staging ".git")) { $forbidden += ".git" }
foreach ($bad in (Get-ChildItem -LiteralPath (Join-Path $staging "setup") -Recurse -File -Force -ErrorAction SilentlyContinue | Where-Object { $_.Name -match 'private.*key|\.pem$' })) {
    $forbidden += $bad.FullName.Substring($staging.Length).TrimStart("\")
}
if ($forbidden.Count -gt 0) {
    Remove-Item -LiteralPath $stagingRoot -Recurse -Force -ErrorAction SilentlyContinue
    Write-Error ("Package contains forbidden files: " + ($forbidden -join ", "))
    exit 5
}

if ($installerExe) {
    $instMb = [math]::Round($installerExe.Length / 1MB, 1)
    Write-Output ("[INFO] XAMPP installer in the package: " + $installerExe.Name + " (" + $instMb + " MB)")
} else {
    Write-Warning "No xampp*.exe in setup\installers. The client will need internet for XAMPP (-AllowOnlineInstaller was used)."
}

Write-Output "[4/5] Compressing..."
$zipPath = Join-Path $OutDir ($PackageName + ".zip")
if (Test-Path -LiteralPath $zipPath) {
    # An existing file with the SAME NAME could be an older build; refuse to
    # overwrite silently so the developer never ships a stale package by mistake.
    $oldHash = Get-Sha256Hex -Path $zipPath
    $oldTime = (Get-Item -LiteralPath $zipPath).LastWriteTime.ToString("yyyy-MM-dd HH:mm:ss")
    Write-Warning "A package with the SAME NAME already exists: $zipPath"
    Write-Warning "Built at: $oldTime | SHA256: $oldHash"
    Write-Warning "Delete or rename the old file if it is obsolete, then run again."
    Remove-Item -LiteralPath $stagingRoot -Recurse -Force -ErrorAction SilentlyContinue
    exit 7
}
$tar = Join-Path $env:SystemRoot "System32\tar.exe"
if (Test-Path -LiteralPath $tar) {
    & $tar -a -c -f $zipPath -C $stagingRoot "System_qat"
    if ($LASTEXITCODE -ne 0) { Write-Warning "tar failed, falling back to ZipFile." }
}
if (-not (Test-Path -LiteralPath $zipPath)) {
    Add-Type -AssemblyName System.IO.Compression.FileSystem
    [System.IO.Compression.ZipFile]::CreateFromDirectory($staging, $zipPath, [System.IO.Compression.CompressionLevel]::Fastest, $true)
}
Remove-Item -LiteralPath $stagingRoot -Recurse -Force -ErrorAction SilentlyContinue
if (-not (Test-Path -LiteralPath $zipPath)) { Write-Error "Package was not created."; exit 5 }

Write-Output "[5/5] Verifying archive..."
Add-Type -AssemblyName System.IO.Compression.FileSystem
$zipCheck = [System.IO.Compression.ZipFile]::OpenRead($zipPath)
try {
    $entryNames = @($zipCheck.Entries | ForEach-Object { $_.FullName })
} finally { $zipCheck.Dispose() }
$mustHaveSuffixes = @(
    "System_qat/artisan",
    "System_qat/vendor/autoload.php",
    "System_qat/public/build/manifest.json",
    "System_qat/setup/0_install_and_run.bat",
    "System_qat/setup/helpers/update_engine.ps1",
    "System_qat/USER_GUIDE.md",
    "System_qat/Release_Info.json"
)
$missingZip = @()
foreach ($m in $mustHaveSuffixes) { if (-not ($entryNames | Where-Object { $_.Replace("\", "/") -eq $m })) { $missingZip += $m } }
if ($missingZip.Count -gt 0) {
    Write-Error ("Archive verification failed; missing: " + ($missingZip -join ", "))
    exit 6
}

$sizeMb = [math]::Round((Get-Item -LiteralPath $zipPath).Length / 1MB, 1)
$hash = Get-Sha256Hex -Path $zipPath
$validationPath = Join-Path $OutDir ($PackageName + ".validation.txt")
$vlines = @(
    "System_qat Client Package Validation",
    "====================================",
    "Package    : $zipPath",
    "Version    : $Version",
    "Size MB    : $sizeMb",
    "SHA256     : $hash",
    "Entries    : $($entryNames.Count)",
    "Built at   : $(Get-Date -Format 'yyyy-MM-dd HH:mm:ss')",
    "Checks     : vendor OK, build manifest+assets OK, XAMPP installer $(if ($installerExe) { 'OK' } else { 'online fallback' }), no secrets/secrets dirs OK, required tools OK"
)
Write-Utf8NoBom -Path $validationPath -Content (($vlines -join "`r`n") + "`r`n")

Write-Output "PACKAGE_ZIP=$zipPath"
Write-Output "PACKAGE_MB=$sizeMb"
Write-Output "SHA256=$hash"
Write-Output "ENTRIES=$($entryNames.Count)"
Write-Output "VALIDATION=$validationPath"
exit 0
