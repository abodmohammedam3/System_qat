<#
.SYNOPSIS
System_qat - Update Package Builder (developer side).

Builds a signed unified update package (ZIP) with update_manifest.json:
  - version / build / release date / min_version / package_id
  - files added or modified with SHA-256 and size
  - deleted files
  - migrations list
  - payload\<project paths>
  - client applier 1_update_patch_dynamic.bat + helpers\
  - update_signature.txt (RSA SHA256 signature of update_manifest.json)

Client side uses the same update engine as GitHub updates.

Usage:
  powershell -NoProfile -ExecutionPolicy Bypass -File setup\helpers\make_patch.ps1
  ... -Base f4476d7 -Version 3.1.0
  ... -Name System_qat_Patch_Fix1 -OutDir D:\delivery -NoExplorer
  ... -RunBuild   (runs npm run build on the developer machine when frontend changed)
#>
param(
    [string]$ProjectDir = "",
    [string]$Base = "",
    [string]$OutDir = "",
    [string]$Name = "",
    [string]$Version = "",
    [string]$MinVersion = "",
    [string]$Build = "",
    [ValidateSet("none", "patch", "minor", "major")]
    [string]$Bump = "patch",
    [string]$PrivateKeyPath = "",
    [switch]$NoExplorer,
    [switch]$RunBuild
)

$ErrorActionPreference = "Stop"
. (Join-Path $PSScriptRoot "common_lib.ps1")

$helpersDir = $PSScriptRoot
$setupDir = Split-Path -Parent $helpersDir
if (-not $ProjectDir) { $ProjectDir = Split-Path -Parent $setupDir }
$ProjectDir = [System.IO.Path]::GetFullPath($ProjectDir).TrimEnd("\")
if (-not $OutDir) { $OutDir = Join-Path $setupDir "dist_updates" }
New-Item -ItemType Directory -Force -Path $OutDir | Out-Null

$releaseCfgPath = Join-Path $ProjectDir "setup\release_config.ini"
if (-not (Test-Path -LiteralPath $releaseCfgPath)) { $releaseCfgPath = Join-Path $setupDir "release_config.ini" }
$releaseCfg = Read-IniFile -Path $releaseCfgPath
$vFile = Join-Path $ProjectDir "VERSION"
$explicitVersion = [bool]$Version
if (-not $Version) {
    if (Test-Path -LiteralPath $vFile) { $Version = (Get-Content -LiteralPath $vFile -Raw).Trim() }
}
if (-not $Version -and $releaseCfg.ContainsKey("Version")) { $Version = $releaseCfg["Version"] }
if (-not $MinVersion) {
    if ($releaseCfg.ContainsKey("MinVersion") -and $releaseCfg["MinVersion"]) { $MinVersion = $releaseCfg["MinVersion"] } else { $MinVersion = "0.0.0" }
}
if (-not $Build -and $releaseCfg.ContainsKey("Build")) { $Build = $releaseCfg["Build"] }
if (-not (Test-SemVer -Version $Version)) {
    Write-Output "[FAILED] Release version is missing or invalid. Set Version= in setup\release_config.ini or pass -Version x.y.z."
    exit 2
}
if (-not (Test-SemVer -Version $MinVersion)) {
    Write-Output "[FAILED] MinVersion is invalid: $MinVersion"
    exit 2
}

$shouldAutoBump = (-not $explicitVersion -and $Bump -ne "none")
if ($shouldAutoBump) {
    Write-Output "[INFO] Auto-bump enabled ($Bump) - current version: $Version"
}

Write-Output "============================================================"
Write-Output "  System_qat - Update Package Builder"
Write-Output "============================================================"
Write-Output "[INFO] Project : $ProjectDir"
Write-Output "[INFO] Version : $Version (min $MinVersion, build $Build)"

$git = Find-GitExe
if (-not $git) { Write-Output "[FAILED] Git is not installed. It is needed only on the developer machine."; exit 2 }
$chk = Invoke-External -FilePath $git -ArgumentList @("-C", $ProjectDir, "rev-parse", "--git-dir")
if ($chk.ExitCode -ne 0) { Write-Output "[FAILED] Not a Git repository: $ProjectDir"; exit 2 }

if (-not $Base) { $Base = "HEAD" }
$verifyBase = Invoke-External -FilePath $git -ArgumentList @("-C", $ProjectDir, "rev-parse", "--verify", $Base)
if ($verifyBase.ExitCode -ne 0) { Write-Output "[FAILED] Unknown Git base: $Base"; exit 2 }
$baseHash = (Invoke-External -FilePath $git -ArgumentList @("-C", $ProjectDir, "rev-parse", "--short", $Base)).StdOut.Trim()
$headHash = (Invoke-External -FilePath $git -ArgumentList @("-C", $ProjectDir, "rev-parse", "--short", "HEAD")).StdOut.Trim()
Write-Output "[OK]   Base    : $Base ($baseHash) | HEAD: $headHash"

$diffOut = Invoke-External -FilePath $git -ArgumentList @("-C", $ProjectDir, "-c", "core.quotePath=false", "diff", "--name-status", "--no-renames", "--diff-filter=ACMDT", $Base)
$changes = [ordered]@{}
foreach ($line in ($diffOut.StdOut -split "`r?`n")) {
    if (-not $line) { continue }
    $tab = $line.IndexOf("`t")
    if ($tab -lt 1) { continue }
    $st = $line.Substring(0, $tab).Trim()
    $p = $line.Substring($tab + 1).Trim()
    if ($p) { $changes[$p.Replace("\", "/")] = $st }
}
$untrackedOut = Invoke-External -FilePath $git -ArgumentList @("-C", $ProjectDir, "-c", "core.quotePath=false", "ls-files", "--others", "--exclude-standard")
foreach ($p in ($untrackedOut.StdOut -split "`r?`n")) {
    if (-not $p) { continue }
    $rel = $p.Replace("\", "/")
    if (-not $changes.Contains($rel)) { $changes[$rel] = "A" }
}
Write-Output "[INFO] Files changed or untracked: $($changes.Count)"

$devDeniedPrefixes = @("setup/dist_updates/", "setup/patch/", "setup/keys/", "fixed.md", ".freebuff/", ".cloud-attachments/", "scripts/")
$composerChanged = $false
$frontendChanged = $false
$deleted = New-Object System.Collections.Generic.List[string]
$fileEntries = New-Object System.Collections.Generic.List[object]
$stageFiles = @{}
$skipped = New-Object System.Collections.Generic.List[string]

foreach ($p in $changes.Keys) {
    $rel = Normalize-RelPath -Rel $p
    if (-not $rel) { continue }
    $lower = $rel.ToLowerInvariant()
    $denyDev = $false
    foreach ($pref in $devDeniedPrefixes) { if ($lower -eq $pref.TrimEnd("/") -or $lower.StartsWith($pref)) { $denyDev = $true; break } }
    if ($denyDev) { $skipped.Add($rel); continue }
    if ($lower -eq "composer.json" -or $lower -eq "composer.lock" -or $lower.StartsWith("vendor/")) { $composerChanged = $true; continue }
    if ($lower.StartsWith("public/build/")) { $frontendChanged = $true; continue }
    if ($lower.StartsWith("resources/js/") -or $lower.StartsWith("resources/css/") -or $lower.StartsWith("resources/sass/") -or $lower -eq "vite.config.js" -or $lower -eq "package.json" -or $lower -eq "package-lock.json") { $frontendChanged = $true }

    $st = $changes[$p]
    $reason = if ($st -eq "D") { Test-DeletePathAllowed -Rel $rel } else { Test-UpdatePathAllowed -Rel $rel }
    if ($reason) {
        if ($st -eq "D" -and $reason -like "critical application file*") { Write-Output "[FAILED] $reason"; exit 2 }
        $skipped.Add("$rel ($reason)")
        continue
    }
    if ($st -eq "D") {
        $deleted.Add($rel)
        continue
    }
    $src = Join-Path $ProjectDir ($rel -replace "/", "\")
    if (-not (Test-Path -LiteralPath $src -PathType Leaf)) { $skipped.Add("$rel (missing)"); continue }
    $stageFiles[$rel] = $src
    $action = if ($st -eq "A") { "added" } else { "modified" }
    $fileEntries.Add([PSCustomObject]@{ path = $rel; sha256 = (Get-Sha256Hex -Path $src); size = [int64](Get-Item -LiteralPath $src).Length; action = $action })
}

if ($composerChanged) {
    Write-Output "[FAILED] composer.json / composer.lock changed."
    Write-Output "         Client computers have no Composer/Node. Deliver a full client package instead: setup\make_client_package.ps1"
    exit 2
}

if ($frontendChanged) {
    if ($RunBuild) {
        $npm = Resolve-ToolPath -SetupDir $setupDir -Tool "npm"
        if (-not $npm) { Write-Output "[FAILED] npm was not found; build frontend on the developer machine (npm run build)."; exit 2 }
        Write-Output "[INFO] Running npm run build on the developer machine..."
        $nb = Invoke-External -FilePath $npm -ArgumentList @("run", "build") -WorkingDirectory $ProjectDir -TimeoutSec 1800
        if ($nb.ExitCode -ne 0) {
            Write-Output "[FAILED] npm run build failed: $(($nb.StdOut + ' ' + $nb.StdErr).Trim())"
            exit 2
        }
        Write-Output "[OK] Frontend assets rebuilt."
    }
    $buildManifest = Join-Path $ProjectDir "public\build\manifest.json"
    if (-not (Test-Path -LiteralPath $buildManifest)) {
        Write-Output "[FAILED] Frontend sources changed, but public\build\manifest.json is missing. Run npm run build first (or pass -RunBuild)."
        exit 2
    }
    if (-not $RunBuild) {
        $newestSource = [datetime]::MinValue
        foreach ($rel in $changes.Keys) {
            $lr = $rel.ToLowerInvariant().Replace("\", "/")
            if ($lr.StartsWith("resources/js/") -or $lr.StartsWith("resources/css/") -or $lr.StartsWith("resources/sass/") -or $lr -eq "vite.config.js" -or $lr -eq "package.json") {
                $fp = Join-Path $ProjectDir ($rel -replace "/", "\")
                if (Test-Path -LiteralPath $fp -PathType Leaf) {
                    $w = (Get-Item -LiteralPath $fp).LastWriteTimeUtc
                    if ($w -gt $newestSource) { $newestSource = $w }
                }
            }
        }
        $bmTime = (Get-Item -LiteralPath $buildManifest).LastWriteTimeUtc
        if ($newestSource -ne [datetime]::MinValue -and $bmTime -lt $newestSource) {
            Write-Output "[FAILED] Frontend sources are newer than public\build\manifest.json. Run 'npm run build' (or pass -RunBuild) before packaging."
            exit 2
        }
    }
    $buildDir = Join-Path $ProjectDir "public\build"
    $buildRefs = Get-ViteReferencedFiles -BuildDir $buildDir
    foreach ($brel in @($buildRefs.Keys | Sort-Object)) {
        $rel = "public/build/" + $brel
        if ($stageFiles.ContainsKey($rel)) { continue }
        $bf = Join-Path $buildDir ($brel -replace "/", "\")
        if (-not (Test-Path -LiteralPath $bf -PathType Leaf)) {
            Write-Output "[FAILED] Vite manifest references a missing asset: $brel"
            exit 2
        }
        $stageFiles[$rel] = $bf
        $fileEntries.Add([PSCustomObject]@{ path = $rel; sha256 = (Get-Sha256Hex -Path $bf); size = [int64](Get-Item -LiteralPath $bf).Length; action = "modified" })
    }
}

if ($fileEntries.Count -eq 0 -and $deleted.Count -eq 0) {
    Write-Output "[STOP] Nothing to package. No change found against $Base."
    exit 3
}

# Bump version ONLY after confirming there are real changes to package.
if ($shouldAutoBump) {
    $vParts = $Version.Split(".") | ForEach-Object { [int]$_ }
    if ($Bump -eq "major") { $vParts[0]++; $vParts[1] = 0; $vParts[2] = 0 }
    elseif ($Bump -eq "minor") { $vParts[1]++; $vParts[2] = 0 }
    else { $vParts[2]++ }
    $oldVersion = $Version
    $Version = "$($vParts[0]).$($vParts[1]).$($vParts[2])"
    $buildNum = 1
    if ($Build -match '^\d+$') { $buildNum = ([int]$Build) + 1 }
    $Build = [string]$buildNum

    Write-Utf8NoBom -Path $vFile -Content ($Version + "`n")
    if (Test-Path -LiteralPath $releaseCfgPath) {
        $rcText = Get-Content -LiteralPath $releaseCfgPath -Raw
        if ($rcText -match '(?m)^Version=.*$') {
            $rcText = [regex]::Replace($rcText, '(?m)^Version=.*$', "Version=$Version")
        } else {
            $rcText = $rcText.TrimEnd() + "`r`nVersion=$Version`r`n"
        }
        if ($rcText -match '(?m)^Build=.*$') {
            $rcText = [regex]::Replace($rcText, '(?m)^Build=.*$', "Build=$Build")
        } else {
            $rcText = $rcText.TrimEnd() + "`r`nBuild=$Build`r`n"
        }
        Write-Utf8NoBom -Path $releaseCfgPath -Content $rcText
    }
    # Refresh SHA-256 and size for VERSION and setup/release_config.ini if already queued for staging,
    # because auto-bump modified them after initial diff hashing.
    foreach ($entry in $fileEntries) {
        $el = $entry.path.ToLowerInvariant()
        if ($el -eq "version" -or $el -eq "setup/release_config.ini") {
            $fp = $stageFiles[$entry.path]
            if ($fp -and (Test-Path -LiteralPath $fp -PathType Leaf)) {
                $entry.sha256 = Get-Sha256Hex -Path $fp
                $entry.size = [int64](Get-Item -LiteralPath $fp).Length
            }
        }
    }
    Write-Output "[AUTO-VERSION] Bumped $oldVersion -> $Version (build $Build) in VERSION and setup\release_config.ini"
}
if ($skipped.Count -gt 0) {
    foreach ($s in $skipped) { Write-Output "[SKIP] $s" }
}

$stageRoot = Join-Path $env:TEMP ("sq_patch_" + [guid]::NewGuid().ToString("N"))
$stamp = Get-Date -Format "yyyyMMdd_HHmm"
if (-not $Name) { $Name = "System_qat_Patch_${Version}_$stamp" }
$stage = Join-Path $stageRoot $Name
New-Item -ItemType Directory -Force -Path (Join-Path $stage "payload") | Out-Null
New-Item -ItemType Directory -Force -Path (Join-Path $stage "helpers") | Out-Null

try {
    $sortedFiles = @($fileEntries | Sort-Object path)
    foreach ($f in $sortedFiles) {
        $src = $stageFiles[$f.path]
        $dst = Join-Path $stage ("payload\" + ($f.path -replace "/", "\"))
        $parentDir = Split-Path -Parent $dst
        if ($parentDir -and -not (Test-Path -LiteralPath $parentDir)) { New-Item -ItemType Directory -Force -Path $parentDir | Out-Null }
        Copy-Item -LiteralPath $src -Destination $dst -Force
        if ((Get-Sha256Hex -Path $dst) -ne $f.sha256) { throw "Hash mismatch after staging: $($f.path)" }
    }
    $migrations = @($sortedFiles | Where-Object { $_.path.StartsWith("database/migrations/") } | ForEach-Object { $_.path })
    $sigLines = @($sortedFiles | ForEach-Object { "$($_.path):$($_.sha256)" }) -join "`n"
    $pkgHash = (Get-TextSha256Hex -Text ("$Version`n$MinVersion`n$sigLines")).Substring(0, 12).ToLowerInvariant()
    $packageId = "sq-$Version-$pkgHash"

    $manifest = [PSCustomObject]@{
        manifest_version     = 1
        product              = "System_qat"
        package_id           = $packageId
        version              = $Version
        build                = [string]$Build
        release_date         = (Get-Date).ToString("o")
        min_version          = $MinVersion
        update_type          = "patch"
        payload_root         = "payload"
        php_min              = "8.2.0"
        composer_changed     = $false
        requires_new_install = $false
        migrations           = @($migrations)
        files                = @($sortedFiles)
        deleted              = @($deleted | ForEach-Object { [PSCustomObject]@{ path = $_ } })
    }
    $manifestPath = Join-Path $stage "update_manifest.json"
    Write-JsonFile -Path $manifestPath -Object $manifest

    if (-not $PrivateKeyPath) {
        $candidate = Join-Path $setupDir "keys\update_private_key.xml"
        if (Test-Path -LiteralPath $candidate) { $PrivateKeyPath = $candidate }
    }
    $signed = $false
    if ($PrivateKeyPath -and (Test-Path -LiteralPath $PrivateKeyPath)) {
        $rsa = New-Object System.Security.Cryptography.RSACryptoServiceProvider
        try {
            $rsa.FromXmlString((Get-Content -LiteralPath $PrivateKeyPath -Raw))
            $bytes = [System.IO.File]::ReadAllBytes($manifestPath)
            $sha = New-Object System.Security.Cryptography.SHA256CryptoServiceProvider
            try { $sig = $rsa.SignData($bytes, $sha) } finally { $sha.Dispose() }
            Write-Utf8NoBom -Path (Join-Path $stage "update_signature.txt") -Content ([Convert]::ToBase64String($sig) + "`n")
            $signed = $true
            Write-Output "[OK] Manifest signed with private key."
        } finally { $rsa.Dispose() }
    }
    if (-not $signed) {
        Write-Output "[WARN] No private signing key found. Package is UNSIGNED (clients with update_public_key.xml will reject it)."
        Write-Output "       Run setup\helpers\generate_signing_keys.ps1 once, keep setup\keys\update_private_key.xml secret."
    }

    $batSrc = Join-Path $setupDir "1_update_patch_dynamic.bat"
    if (-not (Test-Path -LiteralPath $batSrc)) { throw "Missing client applier: $batSrc" }
    Copy-Item -LiteralPath $batSrc -Destination (Join-Path $stage "1_update_patch_dynamic.bat") -Force
    $helperNames = @("common_lib.ps1", "backup_lib.ps1", "backup_manager.ps1", "update_engine.ps1", "patch_helper.ps1", "install_helper.ps1", "db_helper.php", "elevate.ps1", "diagnostics.ps1", "recovery.ps1")
    foreach ($hn in $helperNames) {
        $hs = Join-Path $helpersDir $hn
        if (Test-Path -LiteralPath $hs) { Copy-Item -LiteralPath $hs -Destination (Join-Path $stage "helpers\$hn") -Force }
    }
    $needHelpers = @("common_lib.ps1", "backup_lib.ps1", "backup_manager.ps1", "update_engine.ps1", "patch_helper.ps1", "db_helper.php")
    foreach ($nh in $needHelpers) {
        if (-not (Test-Path -LiteralPath (Join-Path $stage "helpers\$nh"))) { throw "Missing helper for update package: $nh" }
    }
    $backupCfg = Join-Path $setupDir "backup_config.ini"
    if (Test-Path -LiteralPath $backupCfg) { Copy-Item -LiteralPath $backupCfg -Destination (Join-Path $stage "backup_config.ini") -Force }

    $info = @(
        "System_qat - Update Package",
        "===========================",
        "",
        "Package   : $packageId",
        "Version   : $Version",
        "Min ver.  : $MinVersion",
        "Built     : $(Get-Date -Format 'yyyy-MM-dd HH:mm')",
        "Base      : $Base ($baseHash)",
        "HEAD      : $headHash",
        "Signed    : $signed",
        "",
        "Files changed/added : $($sortedFiles.Count)",
        "Files deleted       : $($deleted.Count)",
        "Migrations          : $($migrations.Count)",
        "",
        "How to use:",
        "  1. Extract this whole folder on the client computer.",
        "  2. Double-click 1_update_patch_dynamic.bat",
        "  3. Wait for the SUCCESS message.",
        "",
        "The unified update engine checks the manifest signature and SHA-256 hashes,",
        "creates a verified backup (files + database + settings), stages and verifies",
        "files, enables maintenance mode, deploys, runs migrations/health checks and",
        "rolls back files automatically on failure."
    )
    Write-Utf8NoBom -Path (Join-Path $stage "UPDATE_INFO.txt") -Content (($info -join "`r`n") + "`r`n")

    $zipPath = Join-Path $OutDir ($Name + ".zip")
    if (Test-Path -LiteralPath $zipPath) { Remove-Item -LiteralPath $zipPath -Force }
    Add-Type -AssemblyName System.IO.Compression.FileSystem
    [System.IO.Compression.ZipFile]::CreateFromDirectory($stage, $zipPath, [System.IO.Compression.CompressionLevel]::Optimal, $true)
    if (-not (Test-Path -LiteralPath $zipPath)) { throw "Could not create ZIP package." }

    Write-Utf8NoBom -Path (Join-Path $setupDir ".patch_base.txt") -Content $headHash

    $sizeMb = [math]::Round((Get-Item -LiteralPath $zipPath).Length / 1MB, 2)
    $zipHash = Get-Sha256Hex -Path $zipPath
    Write-Output ""
    Write-Output "============================================================"
    Write-Output "  UPDATE PACKAGE READY"
    Write-Output "  Zip      : $zipPath"
    Write-Output "  Size     : $sizeMb MB"
    Write-Output "  SHA256   : $zipHash"
    Write-Output "  Version  : $Version"
    Write-Output "  Package  : $packageId"
    Write-Output "  Signed   : $signed"
    Write-Output "  Files    : $($sortedFiles.Count) changed, $($deleted.Count) deleted"
    Write-Output "============================================================"
    Write-Output "PATCH_ZIP=$zipPath"
    Write-Output "PATCH_SHA256=$zipHash"
    Write-Output "PATCH_FILES=$($sortedFiles.Count)"
    Write-Output "PATCH_DELETED=$($deleted.Count)"
    if (-not $NoExplorer) { try { Start-Process explorer.exe -ArgumentList "/select,`"$zipPath`"" } catch { } }
    exit 0
} catch {
    Write-Output ("[FAILED] " + $_.Exception.Message)
    exit 5
} finally {
    try { Remove-Item -LiteralPath $stageRoot -Recurse -Force -ErrorAction SilentlyContinue } catch { }
}
