<#
.SYNOPSIS
System_qat - GitHub file updater for the client computer (no Git needed)

Downloads one branch from GitHub as a zip, compares the files with the local
project, copies only the files that differ, then runs the Laravel commands.

Settings:  setup\update_config.ini   (Repo, Branch)
Whitelist: setup\update_files.txt    (empty = every changed file)
Token:     setup\update_token.txt    (only for a private repository)

Usage:
  powershell -NoProfile -ExecutionPolicy Bypass -File setup\helpers\github_update.ps1
  ... -DryRun            show the changes, copy nothing
  ... -Branch update     override the branch in the ini file
  ... -Repo owner/name   override the repository
#>

param(
    [string]$ProjectDir = "",
    [string]$Repo = "",
    [string]$Branch = "",
    [switch]$DryRun
)

# "Continue": php, composer and npm write warnings to stderr. We check $LASTEXITCODE ourselves.
$ErrorActionPreference = "Continue"

$helpersDir = $PSScriptRoot
$setupDir = Split-Path $helpersDir -Parent
if (-not $ProjectDir) { $ProjectDir = Split-Path $setupDir -Parent }
$ProjectDir = [System.IO.Path]::GetFullPath($ProjectDir).TrimEnd('\')

$configPath = Join-Path $setupDir "update_config.ini"
$listPath = Join-Path $setupDir "update_files.txt"
$tokenPath = Join-Path $setupDir "update_token.txt"
$logDir = Join-Path $ProjectDir "storage\logs"
$logPath = Join-Path $logDir "github_update.log"
New-Item -ItemType Directory -Force -Path $logDir | Out-Null

function Log([string]$msg) {
    Write-Output $msg
    try { Add-Content -Path $logPath -Value ("[{0}] {1}" -f (Get-Date -Format "yyyy-MM-dd HH:mm:ss"), $msg) -Encoding UTF8 } catch {}
}
function Fail([string]$msg, [int]$code) {
    Log "[FAILED] $msg"
    exit $code
}

Write-Output "============================================================"
Write-Output "  System_qat - GitHub Update"
Write-Output "============================================================"
Log "[INFO] Project: $ProjectDir"

# --- 1. Settings ------------------------------------------------------------
$cfg = @{}
if (Test-Path $configPath) {
    foreach ($line in (Get-Content -Path $configPath -ErrorAction SilentlyContinue)) {
        $t = $line.Trim()
        if (-not $t -or $t.StartsWith("#")) { continue }
        $idx = $t.IndexOf("=")
        if ($idx -lt 1) { continue }
        $cfg[$t.Substring(0, $idx).Trim()] = $t.Substring($idx + 1).Trim()
    }
}
if (-not $Repo) { $Repo = $cfg["Repo"] }
if (-not $Branch) { $Branch = $cfg["Branch"] }
if (-not $Branch) { $Branch = "update" }

if (-not $Repo -or $Repo -notmatch '^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$') {
    Fail "Repo is missing in setup\update_config.ini. Use this format: owner/repository" 2
}

$token = ""
if (Test-Path $tokenPath) { $token = (Get-Content -Path $tokenPath -Raw -ErrorAction SilentlyContinue).Trim() }

Log "[INFO] Repo: $Repo | Branch: $Branch"

# --- 2. Project and PHP checks ---------------------------------------------
foreach ($need in @("artisan", "vendor\autoload.php", ".env")) {
    if (-not (Test-Path (Join-Path $ProjectDir $need))) { Fail "Missing $need in $ProjectDir. Is this the System_qat folder?" 3 }
}

$phpExe = ""
try { $phpExe = (& (Join-Path $helpersDir "patch_helper.ps1") -Action detect-php) } catch {}
if (-not $phpExe) { Fail "PHP 8.2+ was not found on this computer." 3 }
$phpExe = ("$phpExe").Trim()
Log "[OK] PHP: $phpExe"

function Test-Denied([string]$rel) {
    if ($rel -eq ".env.example") { return $false }
    if ($rel -match '(^|/)\.env($|\.)') { return $true }
    if ($rel -match '^(vendor|node_modules|storage|tests|\.git|public/storage)/') { return $true }
    if ($rel -match '^setup/(dist_updates|patch)/') { return $true }
    if ($rel -eq 'setup/.patch_base.txt' -or $rel -eq 'setup/update_token.txt') { return $true }
    if ($rel -match '\.log$' -or $rel -match '\.sqlite$') { return $true }
    return $false
}

# --- 3. Whitelist -----------------------------------------------------------
$list = @()
if (Test-Path $listPath) {
    $list = @(Get-Content -Path $listPath | ForEach-Object { $_.Trim() } | Where-Object { $_ -and -not $_.StartsWith("#") } | ForEach-Object { $_ -replace '\\', '/' })
}
if ($list.Count -gt 0) { Log "[INFO] Whitelist: $($list.Count) entries in update_files.txt" }
else { Log "[INFO] No whitelist: every changed file will be checked." }

# --- 4. Download ------------------------------------------------------------
[Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12
$tmpRoot = Join-Path $env:TEMP ("sq_gh_" + [guid]::NewGuid().ToString("N"))
New-Item -ItemType Directory -Force -Path $tmpRoot | Out-Null
$zipFile = Join-Path $tmpRoot "branch.zip"

$url = "https://codeload.github.com/$Repo/zip/refs/heads/$Branch"
if ($token) { $url = "https://api.github.com/repos/$Repo/zipball/$Branch" }

Write-Output "[INFO] Downloading $Repo ($Branch)..."
$wc = New-Object System.Net.WebClient
$wc.Headers.Add("User-Agent", "System_qat-Updater")
if ($token) {
    $wc.Headers.Add("Authorization", "Bearer $token")
    $wc.Headers.Add("Accept", "application/vnd.github+json")
}
try {
    $wc.DownloadFile($url, $zipFile)
} catch {
    $msg = $_.Exception.Message
    Remove-Item $tmpRoot -Recurse -Force -ErrorAction SilentlyContinue
    Fail ("Download failed: " + $msg + " | Check: repo name, branch '" + $Branch + "' exists, and internet.") 4
}
Log "[OK] Download finished: $([math]::Round((Get-Item $zipFile).Length/1MB,1)) MB"

# --- 5. Extract -------------------------------------------------------------
$extractRoot = Join-Path $tmpRoot "src"
try {
    Add-Type -AssemblyName System.IO.Compression.FileSystem
    [System.IO.Compression.ZipFile]::ExtractToDirectory($zipFile, $extractRoot)
} catch {
    Remove-Item $tmpRoot -Recurse -Force -ErrorAction SilentlyContinue
    Fail "The downloaded file is not a valid zip archive." 5
}
$branchRoot = Get-ChildItem -Path $extractRoot -Directory | Select-Object -First 1
if (-not $branchRoot) {
    Remove-Item $tmpRoot -Recurse -Force -ErrorAction SilentlyContinue
    Fail "The downloaded archive is empty." 5
}

# --- 6. Compare -------------------------------------------------------------
$files = Get-ChildItem -Path $branchRoot.FullName -Recurse -File -Force
$changedRels = New-Object System.Collections.Generic.List[string]
$newRels = New-Object System.Collections.Generic.List[string]
$sameCount = 0
$skipCount = 0
$branchPrefixLen = $branchRoot.FullName.Length

foreach ($f in $files) {
    $rel = $f.FullName.Substring($branchPrefixLen).TrimStart('\').Replace('\', '/')
    if (Test-Denied $rel) { $skipCount++; continue }

    if ($list.Count -gt 0) {
        $allowed = $false
        foreach ($entry in $list) {
            $e = $entry.TrimEnd('/')
            if ($rel -eq $e -or $rel.StartsWith($e + '/')) { $allowed = $true; break }
        }
        if (-not $allowed) { continue }
    }

    $dest = Join-Path $ProjectDir ($rel -replace '/', '\')
    if (-not (Test-Path $dest)) { $newRels.Add($rel); continue }
    try {
        $h1 = (Get-FileHash -Path $f.FullName -Algorithm SHA256).Hash
        $h2 = (Get-FileHash -Path $dest -Algorithm SHA256).Hash
    } catch { $h1 = "x"; $h2 = "y" }
    if ($h1 -ne $h2) { $changedRels.Add($rel) } else { $sameCount++ }
}

$total = $changedRels.Count + $newRels.Count
Log "[INFO] New: $($newRels.Count) | Changed: $($changedRels.Count) | Same: $sameCount | Skipped: $skipCount"

if ($total -eq 0) {
    Remove-Item $tmpRoot -Recurse -Force -ErrorAction SilentlyContinue
    Write-Output ""
    Write-Output "============================================================"
    Write-Output "  Already up to date (branch $Branch)."
    Write-Output "============================================================"
    Log "[OK] Nothing to update."
    exit 0
}

foreach ($r in $newRels) { Write-Output "  [NEW]     $r" }
foreach ($r in $changedRels) { Write-Output "  [CHANGED] $r" }

if ($DryRun) {
    Remove-Item $tmpRoot -Recurse -Force -ErrorAction SilentlyContinue
    Write-Output ""
    Write-Output "[DRY RUN] Nothing was copied."
    exit 0
}

# --- 7. Backup and copy -----------------------------------------------------
$opId = "github_" + (Get-Date -Format "yyyyMMdd_HHmmss")
$backupRoot = Join-Path $ProjectDir "storage\backups\github_update\$opId"
$replacedDir = Join-Path $backupRoot "replaced_files"
New-Item -ItemType Directory -Force -Path $replacedDir | Out-Null
$manifest = New-Object System.Collections.Generic.List[string]

$allRels = @($newRels) + @($changedRels)
foreach ($rel in $allRels) {
    $dest = Join-Path $ProjectDir ($rel -replace '/', '\')
    if (Test-Path $dest) {
        $bak = Join-Path $replacedDir ($rel -replace '/', '\')
        New-Item -ItemType Directory -Force -Path (Split-Path $bak -Parent) | Out-Null
        Copy-Item $dest $bak -Force
        $manifest.Add($rel)
    }
}
if ($manifest.Count -gt 0) {
    [System.IO.File]::WriteAllLines((Join-Path $backupRoot "replaced_files.txt"), $manifest, (New-Object System.Text.UTF8Encoding($false)))
}
Log "[OK] Backup: $backupRoot"

function Invoke-Artisan([string]$arguments) {
    $out = & $phpExe "artisan" $arguments.Split(' ') 2>&1
    if ($out) { Add-Content -Path $logPath -Value $out -Encoding UTF8 }
    return $LASTEXITCODE
}

Push-Location $ProjectDir
$inMaintenance = $false
try {
    $rc = Invoke-Artisan "down --retry=30"
    if ($rc -ne 0) { throw "artisan down failed (code $rc)" }
    $inMaintenance = $true

    foreach ($rel in $allRels) {
        $dest = Join-Path $ProjectDir ($rel -replace '/', '\')
        $src = Join-Path $branchRoot.FullName ($rel -replace '/', '\')
        New-Item -ItemType Directory -Force -Path (Split-Path $dest -Parent) | Out-Null
        Copy-Item $src $dest -Force
    }
    Log "[OK] Copied $($allRels.Count) files."

    $needsComposer = $false
    $needsFrontend = $false
    foreach ($rel in $allRels) {
        if ($rel -eq "composer.json" -or $rel -eq "composer.lock") { $needsComposer = $true }
        if ($rel -eq "package.json" -or $rel -eq "vite.config.js" -or $rel.StartsWith("resources/")) { $needsFrontend = $true }
    }

    if ($needsComposer) {
        Log "[INFO] composer.lock changed. Installing PHP dependencies..."
        $composerExe = ""
        try { $composerExe = (& (Join-Path $helpersDir "patch_helper.ps1") -Action detect-tool -PatchDir composer) } catch {}
        if ($composerExe) {
            & "$composerExe" install --no-dev --prefer-dist --optimize-autoloader --no-interaction 2>&1 | Add-Content -Path $logPath -Encoding UTF8
            if ($LASTEXITCODE -ne 0) { throw "composer install failed (code $LASTEXITCODE)" }
        } elseif (Test-Path (Join-Path $ProjectDir "composer.phar")) {
            & $phpExe "composer.phar" install --no-dev --prefer-dist --optimize-autoloader --no-interaction 2>&1 | Add-Content -Path $logPath -Encoding UTF8
            if ($LASTEXITCODE -ne 0) { throw "composer install failed (code $LASTEXITCODE)" }
        } else {
            throw "composer.lock changed, but Composer was not found on this computer."
        }
        Log "[OK] PHP dependencies installed."
    }

    if ($needsFrontend) {
        $npmExe = ""
        try { $npmExe = (& (Join-Path $helpersDir "patch_helper.ps1") -Action detect-tool -PatchDir npm) } catch {}
        if ($npmExe) {
            Log "[INFO] Frontend files changed. Building assets..."
            & "$npmExe" install 2>&1 | Add-Content -Path $logPath -Encoding UTF8
            & "$npmExe" run build 2>&1 | Add-Content -Path $logPath -Encoding UTF8
            if ($LASTEXITCODE -ne 0) { throw "npm run build failed (code $LASTEXITCODE)" }
            Log "[OK] Frontend assets built."
        } else {
            Log "[WARN] Frontend files changed, but Node.js/NPM is missing. The page may show old styles."
        }
    }

    $rc = Invoke-Artisan "migrate --force"
    if ($rc -ne 0) { throw "artisan migrate --force failed (code $rc). The app stays in maintenance mode. Backup: $backupRoot" }
    Log "[OK] Migrations done."

    foreach ($cmd in @("optimize:clear", "config:cache", "route:cache", "view:cache")) {
        $rc = Invoke-Artisan $cmd
        if ($rc -ne 0) { throw "artisan $cmd failed (code $rc). The app stays in maintenance mode." }
    }
    Invoke-Artisan "queue:restart" | Out-Null
    Log "[OK] Caches cleared and rebuilt. Queue restart signalled."

    $health = & $phpExe (Join-Path $helpersDir "db_helper.php") "health-check" $ProjectDir 2>&1
    if ($LASTEXITCODE -ne 0) { throw ("Health check failed: " + ($health -join ' ')) }

    $rc = Invoke-Artisan "up"
    if ($rc -ne 0) { throw "artisan up failed (code $rc)" }
    $inMaintenance = $false
    Log "[OK] Maintenance mode is off."
}
catch {
    $err = $_.Exception.Message
    if ($inMaintenance) {
        foreach ($rel in $manifest) {
            $bak = Join-Path $replacedDir ($rel -replace '/', '\')
            $dest = Join-Path $ProjectDir ($rel -replace '/', '\')
            if (Test-Path $bak) { Copy-Item $bak $dest -Force -ErrorAction SilentlyContinue }
        }
        Log "[WARN] Old files were restored from the backup."
        Invoke-Artisan "up" | Out-Null
    }
    Pop-Location
    Remove-Item $tmpRoot -Recurse -Force -ErrorAction SilentlyContinue
    Fail ($err + " | Log: $logPath | Backup: $backupRoot") 6
}

Pop-Location

# --- 8. Record the version --------------------------------------------------
try {
    & (Join-Path $helpersDir "install_helper.ps1") -Action write-version -ProjectDir $ProjectDir -Version "2.0.0" -SourceRef "github:$Branch" | Out-Null
} catch {}

Remove-Item $tmpRoot -Recurse -Force -ErrorAction SilentlyContinue
Copy-Item $logPath (Join-Path $backupRoot "operation.log") -Force -ErrorAction SilentlyContinue

Write-Output ""
Write-Output "============================================================"
Write-Output "  SUCCESS: update from branch '$Branch' is installed."
Write-Output "  Operation : $opId"
Write-Output "  Files     : $($newRels.Count) new, $($changedRels.Count) changed"
Write-Output "  Backup    : $backupRoot"
Write-Output "  Log       : $logPath"
Write-Output "============================================================"
exit 0
