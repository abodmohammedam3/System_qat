<#
.SYNOPSIS
System_qat - Patch Builder (developer side)

Collects every file that changed since a Git base into one zip:

  setup\dist_updates\System_qat_Patch_<stamp>\
      1_update_patch_dynamic.bat     (client applier)
      helpers\                       (client helpers)
      patch\<same project paths>     (changed / added files)
      patch_deleted.txt              (removed files and renames)
      PATCH_INFO.txt                 (what is inside, Arabic)

The client extracts the zip and double-clicks 1_update_patch_dynamic.bat.
That tool finds the project, backs up, copies, deletes, migrates, clears caches.

Usage:
  powershell -NoProfile -ExecutionPolicy Bypass -File setup\helpers\make_patch.ps1
  ... -Base f4476d7          compare against a commit or tag
  ... -Name System_qat_Patch_Fix1 -OutDir D:\delivery
  ... -NoExplorer
#>

param(
    [string]$ProjectDir = "",
    [string]$Base = "",
    [string]$OutDir = "",
    [string]$Name = "",
    [switch]$NoExplorer
)

# "Continue": Git and PHP write warnings to stderr. We check $LASTEXITCODE ourselves.
$ErrorActionPreference = "Continue"

$helpersDir = $PSScriptRoot
$setupDir = Split-Path $helpersDir -Parent

if (-not $ProjectDir) { $ProjectDir = Split-Path $setupDir -Parent }
$ProjectDir = [System.IO.Path]::GetFullPath($ProjectDir).TrimEnd('\')
if (-not $OutDir) { $OutDir = Join-Path $setupDir "dist_updates" }

Write-Output "============================================================"
Write-Output "  System_qat - Patch Builder"
Write-Output "============================================================"
Write-Output "[INFO] Project : $ProjectDir"

# --- 1. Git -----------------------------------------------------------------
$git = (Get-Command git -ErrorAction SilentlyContinue | Select-Object -First 1 -ExpandProperty Source)
if (-not $git) {
    $guess = Join-Path $env:ProgramFiles "Git\cmd\git.exe"
    if (Test-Path $guess) { $git = $guess }
}
if (-not $git) { Write-Output "[FAILED] Git is not installed. It is needed only on the developer machine."; exit 2 }

& $git -C $ProjectDir rev-parse --git-dir 2>$null | Out-Null
if ($LASTEXITCODE -ne 0) { Write-Output "[FAILED] Not a Git repository: $ProjectDir"; exit 2 }

if (-not $Base) { $Base = "HEAD" }
& $git -C $ProjectDir rev-parse --verify $Base 2>$null | Out-Null
if ($LASTEXITCODE -ne 0) { Write-Output "[FAILED] Unknown Git base: $Base"; exit 2 }

$baseHash = (& $git -C $ProjectDir rev-parse --short $Base).Trim()
$headHash = (& $git -C $ProjectDir rev-parse --short HEAD).Trim()
$dirty = (& $git -C $ProjectDir status --porcelain).Count
Write-Output "[OK]   Base    : $Base ($baseHash) | HEAD: $headHash | uncommitted lines: $dirty"

# --- 2. Collect changes -----------------------------------------------------
$diffOut = & $git -C $ProjectDir -c core.quotePath=false diff --name-status --no-renames --diff-filter=ACMDT $Base 2>$null
$changes = [ordered]@{}
foreach ($line in $diffOut) {
    if (-not $line) { continue }
    $tab = $line.IndexOf("`t")
    if ($tab -lt 1) { continue }
    $st = $line.Substring(0, $tab).Trim()
    $p = $line.Substring($tab + 1).Trim()
    if ($p) { $changes[$p] = $st }
}

$untracked = & $git -C $ProjectDir -c core.quotePath=false ls-files --others --exclude-standard 2>$null
foreach ($p in $untracked) {
    if (-not $p) { continue }
    if (-not $changes.Contains($p)) { $changes[$p] = "A" }
}
Write-Output "[INFO] Files changed or untracked: $($changes.Count)"

function Test-Denied([string]$rel) {
    if ($rel -eq ".env.example") { return $false }
    if ($rel -match '(^|/)\.env($|\.)') { return $true }
    if ($rel -match '^(vendor|node_modules|storage|tests|\.git|public/storage)/') { return $true }
    if ($rel -match '^setup/(dist_updates|patch)/') { return $true }
    if ($rel -eq 'setup/.patch_base.txt' -or $rel -eq 'setup/update_token.txt') { return $true }
    if ($rel -match '\.log$' -or $rel -match '\.sqlite$' -or $rel -match '\.zip$' -or $rel -match '\.exe$') { return $true }
    if ($rel -eq '.phpunit.result.cache') { return $true }
    return $false
}

# --- 3. Staging folder ------------------------------------------------------
$stamp = Get-Date -Format "yyyyMMdd_HHmm"
if (-not $Name) { $Name = "System_qat_Patch_$stamp" }
New-Item -ItemType Directory -Force -Path $OutDir | Out-Null

$stageRoot = Join-Path $env:TEMP ("sq_patch_" + [guid]::NewGuid().ToString("N"))
$stage = Join-Path $stageRoot $Name
New-Item -ItemType Directory -Force -Path (Join-Path $stage "patch") | Out-Null
New-Item -ItemType Directory -Force -Path (Join-Path $stage "helpers") | Out-Null

$copied = New-Object System.Collections.Generic.List[string]
$deleted = New-Object System.Collections.Generic.List[string]
$skipped = New-Object System.Collections.Generic.List[string]

foreach ($p in $changes.Keys) {
    $rel = ($p -replace '\\', '/')
    if (Test-Denied $rel) { $skipped.Add($rel); continue }
    $src = Join-Path $ProjectDir ($rel -replace '/', '\')
    $st = $changes[$p]

    if ($st -eq 'D') {
        if (Test-Path $src) {
            $skipped.Add("$rel (marked deleted but still on disk)")
        } else {
            $deleted.Add($rel)
        }
        continue
    }

    if (-not (Test-Path $src)) { $skipped.Add("$rel (missing)"); continue }

    $dst = Join-Path $stage ("patch\" + ($rel -replace '/', '\'))
    New-Item -ItemType Directory -Force -Path (Split-Path $dst -Parent) | Out-Null
    Copy-Item $src $dst -Force
    $copied.Add($rel)
}

Write-Output "[OK]   To send : $($copied.Count) changed | $($deleted.Count) deleted | $($skipped.Count) skipped"

if ($copied.Count -eq 0 -and $deleted.Count -eq 0) {
    Write-Output "[STOP] Nothing to send. No change found against $Base."
    Remove-Item $stageRoot -Recurse -Force -ErrorAction SilentlyContinue
    exit 3
}

# --- 4. Deletion list -------------------------------------------------------
if ($deleted.Count -gt 0) {
    $delPath = Join-Path $stage "patch_deleted.txt"
    [System.IO.File]::WriteAllLines($delPath, $deleted, (New-Object System.Text.UTF8Encoding($false)))
}

# --- 5. Client tools --------------------------------------------------------
$applier = Join-Path $setupDir "1_update_patch_dynamic.bat"
if (-not (Test-Path $applier)) {
    Write-Output "[FAILED] Missing $applier"
    Remove-Item $stageRoot -Recurse -Force -ErrorAction SilentlyContinue
    exit 2
}
Copy-Item $applier $stage -Force
foreach ($f in @("db_helper.php", "patch_helper.ps1", "install_helper.ps1", "elevate.ps1")) {
    $src = Join-Path $helpersDir $f
    if (Test-Path $src) { Copy-Item $src (Join-Path $stage "helpers") -Force }
}
foreach ($need in @("db_helper.php", "patch_helper.ps1", "install_helper.ps1")) {
    if (-not (Test-Path (Join-Path $stage "helpers\$need"))) {
        Write-Output "[FAILED] Missing helper: $need"
        Remove-Item $stageRoot -Recurse -Force -ErrorAction SilentlyContinue
        exit 2
    }
}

# --- 6. Info file -----------------------------------------------------------
$info = @(
    "System_qat - Patch Package",
    "==========================",
    "",
    "Package : $Name",
    "Built   : $(Get-Date -Format 'yyyy-MM-dd HH:mm')",
    "Base    : $Base ($baseHash)",
    "HEAD    : $headHash",
    "",
    "Changed or added files : $($copied.Count)",
    "Deleted files          : $($deleted.Count)",
    "",
    "How to use:",
    "  1. Extract this whole folder on the client computer.",
    "  2. Double-click 1_update_patch_dynamic.bat",
    "  3. Wait for the SUCCESS message.",
    "",
    "The tool finds the project by itself, makes a database and file backup,",
    "copies the files, deletes the removed files, runs migrations and clears caches."
)
Set-Content -Path (Join-Path $stage "PATCH_INFO.txt") -Value $info -Encoding UTF8

# --- 7. Zip -----------------------------------------------------------------
$zipPath = Join-Path $OutDir ($Name + ".zip")
if (Test-Path $zipPath) { Remove-Item $zipPath -Force }
$tar = Join-Path $env:SystemRoot "System32\tar.exe"
if (Test-Path $tar) { & $tar -a -c -f $zipPath -C $stageRoot $Name }
if (-not (Test-Path $zipPath)) {
    Add-Type -AssemblyName System.IO.Compression.FileSystem
    [System.IO.Compression.ZipFile]::CreateFromDirectory($stage, $zipPath, [System.IO.Compression.CompressionLevel]::Fastest, $true)
}
if (-not (Test-Path $zipPath)) {
    Write-Output "[FAILED] Could not create the zip."
    Remove-Item $stageRoot -Recurse -Force -ErrorAction SilentlyContinue
    exit 5
}

# --- 8. Remember the base for the next patch --------------------------------
Set-Content -Path (Join-Path $setupDir ".patch_base.txt") -Value $headHash -Encoding ASCII

$sizeMb = [math]::Round((Get-Item $zipPath).Length / 1MB, 2)
$hash = (Get-FileHash -Path $zipPath -Algorithm SHA256).Hash

Remove-Item $stageRoot -Recurse -Force -ErrorAction SilentlyContinue

Write-Output ""
Write-Output "============================================================"
Write-Output "  PATCH READY"
Write-Output "  Zip    : $zipPath"
Write-Output "  Size   : $sizeMb MB"
Write-Output "  SHA256 : $hash"
Write-Output "  Files  : $($copied.Count) changed, $($deleted.Count) deleted"
Write-Output "============================================================"
Write-Output "PATCH_ZIP=$zipPath"
Write-Output "PATCH_SHA256=$hash"
Write-Output "PATCH_FILES=$($copied.Count)"
Write-Output "PATCH_DELETED=$($deleted.Count)"

if (-not $NoExplorer) { Start-Process explorer.exe -ArgumentList "/select,`"$zipPath`"" }
exit 0
