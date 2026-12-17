<#
.SYNOPSIS
System_qat - Unified Update Engine.

One pipeline for local ZIP packages and GitHub updates:
fetch -> validate version/compat/zip/paths/space -> backup (files + DB + settings)
-> stage -> verify staged files -> maintenance mode -> deploy -> cleanup stale assets
-> migrations -> cache refresh -> health checks -> exit maintenance -> record version/log.

Actions:
  apply-package   Apply an extracted update package folder (contains update_manifest.json + payload\).
  apply-zip       Validate and apply an update package ZIP file.
  apply-github    Download the configured GitHub branch (or signed package inside it) and apply it.

Use -DryRun to run all checks and show the plan without changing anything.
#>
param(
    [Parameter(Mandatory = $true)]
    [ValidateSet("apply-package", "apply-zip", "apply-github")]
    [string]$Action,
    [string]$ProjectDir = "",
    [string]$SetupDir = "",
    [string]$PackageDir = "",
    [string]$PackageZip = "",
    [string]$Repo = "",
    [string]$Branch = "",
    [string]$Token = "",
    [switch]$DryRun,
    [switch]$NoHttpCheck,
    [switch]$KeepTemp,
    [string]$PublicKeyPath = "",
    [string]$LogFile = ""
)

$ErrorActionPreference = "Stop"
$requestedProjectDir = $ProjectDir
$requestedSetupDir = $SetupDir
. (Join-Path $PSScriptRoot "common_lib.ps1")
. (Join-Path $PSScriptRoot "backup_lib.ps1")

Add-Type -AssemblyName System.IO.Compression
Add-Type -AssemblyName System.IO.Compression.FileSystem

$script:OpId = "update_" + (Get-Date -Format "yyyyMMdd_HHmmss") + "_" + ([guid]::NewGuid().ToString("N").Substring(0, 6))
$script:TempRoot = Join-Path $env:TEMP ("sq_update_" + [guid]::NewGuid().ToString("N"))
$script:ProjectDir = ""
$script:SetupDir = $requestedSetupDir
$script:PhpExe = ""
$script:LogPath = ""
$script:BackupDir = ""
$script:MaintenanceOn = $false
$script:DeployedChanges = $false
$script:MigrationStarted = $false
$script:Manifest = $null
$script:SourceLabel = ""

function Get-EngineSetupDir {
    if ($script:SetupDir) { return $script:SetupDir }
    return (Split-Path -Parent $PSScriptRoot)
}

function Expand-ZipValidated {
    param([Parameter(Mandatory = $true)][string]$ZipPath, [Parameter(Mandatory = $true)][string]$DestDir)
    if (-not (Test-Path -LiteralPath $ZipPath -PathType Leaf)) { throw "Package ZIP not found: $ZipPath" }
    New-Item -ItemType Directory -Force -Path $DestDir | Out-Null
    $destFull = [System.IO.Path]::GetFullPath($DestDir)
    $maxEntries = 150000
    $maxBytes = [int64](6GB)
    $zip = $null
    try {
        $zip = [System.IO.Compression.ZipFile]::OpenRead($ZipPath)
        if ($zip.Entries.Count -gt $maxEntries) { throw "Package ZIP has too many entries ($($zip.Entries.Count))." }
        $total = [int64]0
        foreach ($entry in $zip.Entries) {
            $name = $entry.FullName.Replace("\", "/")
            if ($name.EndsWith("/")) { continue }
            $check = Test-UnsafeRelPath -Rel $name
            if (-not $check.Safe) { throw "Unsafe path in ZIP: $name ($($check.Reason))" }
            $mode = [int](($entry.ExternalAttributes -shr 16) -band 0xFFFF)
            if (($mode -band 0xF000) -eq 0xA000) { throw "Symbolic link entry is not allowed in ZIP: $name" }
            $total += [int64]$entry.Length
            if ($total -gt $maxBytes) { throw "Package ZIP expands beyond the allowed size limit." }
            $outPath = [System.IO.Path]::GetFullPath((Join-Path $destFull ($check.Normalized -replace "/", "\")))
            if (-not $outPath.StartsWith($destFull.TrimEnd("\") + "\", [System.StringComparison]::OrdinalIgnoreCase)) {
                throw "ZIP entry escapes extraction folder: $name"
            }
            $parent = Split-Path -Parent $outPath
            if ($parent -and -not (Test-Path -LiteralPath $parent)) { New-Item -ItemType Directory -Force -Path $parent | Out-Null }
            [System.IO.Compression.ZipFileExtensions]::ExtractToFile($entry, $outPath, $true)
        }
    } finally {
        if ($zip) { $zip.Dispose() }
    }
}

function Get-PackageRoot {
    param([string]$ExtractDir)
    if (Test-Path -LiteralPath (Join-Path $ExtractDir "update_manifest.json")) { return $ExtractDir }
    $children = @(Get-ChildItem -LiteralPath $ExtractDir -Directory -Force -ErrorAction SilentlyContinue)
    if ($children.Count -eq 1) {
        $c = $children[0].FullName
        if (Test-Path -LiteralPath (Join-Path $c "update_manifest.json")) { return $c }
    }
    foreach ($d in (Get-ChildItem -LiteralPath $ExtractDir -Recurse -Depth 2 -Filter "update_manifest.json" -File -ErrorAction SilentlyContinue)) {
        return $d.DirectoryName
    }
    return $null
}

function Test-Signature {
    param([string]$ManifestPath, [string]$SignaturePath, [string]$KeyPath)
    if (-not (Test-Path -LiteralPath $KeyPath)) { return @{ Configured = $false; Valid = $false; Reason = "no public key configured" } }
    if (-not (Test-Path -LiteralPath $SignaturePath)) { return @{ Configured = $true; Valid = $false; Reason = "update_signature.txt is missing but a public key is configured." } }
    try {
        $rsa = New-Object System.Security.Cryptography.RSACryptoServiceProvider
        $rsa.FromXmlString((Get-Content -LiteralPath $KeyPath -Raw))
        $manifestBytes = [System.IO.File]::ReadAllBytes($ManifestPath)
        $sigText = (Get-Content -LiteralPath $SignaturePath -Raw).Trim()
        $sigBytes = [Convert]::FromBase64String($sigText)
        $sha = New-Object System.Security.Cryptography.SHA256CryptoServiceProvider
        try {
            $ok = $rsa.VerifyData($manifestBytes, $sha, $sigBytes)
            return @{ Configured = $true; Valid = [bool]$ok; Reason = if ($ok) { "signature valid" } else { "signature verification failed" } }
        } finally { $sha.Dispose(); $rsa.Dispose() }
    } catch {
        return @{ Configured = $true; Valid = $false; Reason = ("signature check error: " + $_.Exception.Message) }
    }
}

function Get-SyntheticGithubManifest {
    param([string]$BranchRoot, [string]$ProjectDir, [string[]]$Whitelist)
    $version = ""
    $minVersion = "0.0.0"
    $build = ""
    $vFile = Join-Path $BranchRoot "VERSION"
    if (Test-Path -LiteralPath $vFile) { $version = (Get-Content -LiteralPath $vFile -Raw).Trim() }
    $relCfg = Join-Path $BranchRoot "setup\release_config.ini"
    if (Test-Path -LiteralPath $relCfg) {
        $rc = Read-IniFile -Path $relCfg
        if (-not $version -and $rc.ContainsKey("Version")) { $version = $rc["Version"] }
        if ($rc.ContainsKey("MinVersion") -and $rc["MinVersion"]) { $minVersion = $rc["MinVersion"] }
        if ($rc.ContainsKey("Build")) { $build = $rc["Build"] }
    }
    if (-not (Test-SemVer -Version $version)) {
        throw "The GitHub branch has no valid VERSION file (and no signed update_manifest.json). Cannot verify the update version."
    }
    $whitelistNorm = @()
    foreach ($w in @($Whitelist)) {
        $n = Normalize-RelPath -Rel $w
        if ($n) { $whitelistNorm += $n.TrimEnd("/") }
    }
    $files = New-Object System.Collections.Generic.List[object]
    $skipped = 0
    $baseLen = $BranchRoot.TrimEnd("\").Length
    foreach ($f in (Get-ChildItem -LiteralPath $BranchRoot -Recurse -File -Force -ErrorAction SilentlyContinue)) {
        $rel = $f.FullName.Substring($baseLen).TrimStart("\").Replace("\", "/")
        $reason = Test-UpdatePathAllowed -Rel $rel
        if ($reason) { $skipped++; continue }
        if ($whitelistNorm.Count -gt 0) {
            $allowed = $false
            foreach ($e in $whitelistNorm) {
                if ($rel -eq $e -or $rel.StartsWith($e + "/")) { $allowed = $true; break }
            }
            if (-not $allowed) { continue }
        }
        $local = Join-Path $ProjectDir ($rel -replace "/", "\")
        $hash = Get-Sha256Hex -Path $f.FullName
        $action = "added"
        if (Test-Path -LiteralPath $local -PathType Leaf) {
            $localHash = Get-Sha256Hex -Path $local
            if ($localHash -eq $hash) { continue }
            $action = "modified"
        }
        $files.Add([PSCustomObject]@{ path = $rel; sha256 = $hash; size = [int64]$f.Length; action = $action })
    }
    if ($files.Count -eq 0) { throw "The GitHub branch contains no changed files for this installation." }
    $sigLines = @($files | Sort-Object path | ForEach-Object { "$($_.path):$($_.sha256)" }) -join "`n"
    $pkgId = "github-" + (Get-TextSha256Hex -Text ("$version`n$minVersion`n$sigLines")).Substring(0, 16).ToLowerInvariant()
    $migrations = @($files | Where-Object { $_.path -like "database/migrations/*" } | ForEach-Object { $_.path })
    $manifest = [PSCustomObject]@{
        manifest_version  = 1
        product           = "System_qat"
        package_id        = $pkgId
        version           = $version
        build             = $build
        release_date      = (Get-Date).ToString("o")
        min_version       = $minVersion
        update_type       = "github-branch"
        payload_root      = "."
        php_min           = "8.2.0"
        composer_changed  = $false
        requires_new_install = $false
        migrations        = @($migrations)
        files             = $files.ToArray()
        deleted           = @()
    }
    return [PSCustomObject]@{ Manifest = $manifest; PayloadRootAbs = $BranchRoot; UnsignedBranch = $true; Skipped = $skipped }
}

function Read-PackageForAction {
    $setup = Get-EngineSetupDir
    switch ($Action) {
        "apply-package" {
            if (-not $PackageDir) {
                # The package bat passes no folder: use the parent of helpers\ when manifest sits there.
                $candidate = Split-Path -Parent $PSScriptRoot
                if (Test-Path -LiteralPath (Join-Path $candidate "update_manifest.json")) { $PackageDir = $candidate }
            }
            if (-not $PackageDir) { throw "-PackageDir is required for apply-package." }
            if (-not (Test-Path -LiteralPath $PackageDir)) { throw "Package folder not found: $PackageDir" }
            $root = [System.IO.Path]::GetFullPath($PackageDir)
            $manifestPath = Join-Path $root "update_manifest.json"
            if (-not (Test-Path -LiteralPath $manifestPath)) { throw "update_manifest.json is missing in the update package. Rebuild the package with make_patch.bat." }
            $manifest = Read-JsonFile -Path $manifestPath
            if (-not $manifest) { throw "update_manifest.json is not valid JSON." }
            $payloadRoot = if ($manifest.payload_root) { [string]$manifest.payload_root } else { "payload" }
            $payloadAbs = if ($payloadRoot -eq ".") { $root } else { [System.IO.Path]::GetFullPath((Join-Path $root $payloadRoot)) }
            $script:SourceLabel = "zip-package:" + [string]$manifest.version
            return @{ Root = $root; ManifestPath = $manifestPath; Manifest = $manifest; PayloadAbs = $payloadAbs; UnsignedBranch = $false }
        }
        "apply-zip" {
            if (-not $PackageZip) { throw "-PackageZip is required for apply-zip." }
            $extract = Join-Path $script:TempRoot "zip"
            Expand-ZipValidated -ZipPath $PackageZip -DestDir $extract
            $root = Get-PackageRoot -ExtractDir $extract
            if (-not $root) { throw "update_manifest.json was not found inside the ZIP package." }
            $manifestPath = Join-Path $root "update_manifest.json"
            $manifest = Read-JsonFile -Path $manifestPath
            if (-not $manifest) { throw "update_manifest.json is not valid JSON." }
            $payloadRoot = if ($manifest.payload_root) { [string]$manifest.payload_root } else { "payload" }
            $payloadAbs = if ($payloadRoot -eq ".") { $root } else { [System.IO.Path]::GetFullPath((Join-Path $root $payloadRoot)) }
            $script:SourceLabel = "zip:" + (Split-Path -Leaf $PackageZip)
            return @{ Root = $root; ManifestPath = $manifestPath; Manifest = $manifest; PayloadAbs = $payloadAbs; UnsignedBranch = $false }
        }
        "apply-github" {
            $cfg = @{}
            foreach ($p in @((Join-Path $script:ProjectDir "setup\update_config.ini"), (Join-Path $setup "update_config.ini"))) {
                if (Test-Path -LiteralPath $p) { $cfg = Read-IniFile -Path $p; break }
            }
            if (-not $Repo -and $cfg.ContainsKey("Repo")) { $Repo = $cfg["Repo"] }
            if (-not $Branch -and $cfg.ContainsKey("Branch")) { $Branch = $cfg["Branch"] }
            if (-not $Branch) { $Branch = "update" }
            if (-not $Repo -or $Repo -notmatch '^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$') {
                throw "Repo is missing or invalid in setup\update_config.ini (expected owner/repository)."
            }
            if (-not $Token) {
                foreach ($tp in @((Join-Path $script:ProjectDir "setup\update_token.txt"), (Join-Path $setup "update_token.txt"))) {
                    if (Test-Path -LiteralPath $tp) { $Token = (Get-Content -LiteralPath $tp -Raw).Trim(); break }
                }
            }
            $listFile = ""
            foreach ($lp in @((Join-Path $script:ProjectDir "setup\update_files.txt"), (Join-Path $setup "update_files.txt"))) {
                if (Test-Path -LiteralPath $lp) { $listFile = $lp; break }
            }
            $whitelist = @()
            if ($listFile) {
                $whitelist = @(Get-Content -LiteralPath $listFile | ForEach-Object { $_.Trim() } | Where-Object { $_ -and -not $_.StartsWith("#") } | ForEach-Object { $_ -replace "\\", "/" })
            }
            Write-Log "Downloading GitHub branch $Repo @ $Branch ..."
            try { [Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12 } catch { }
            $zipPath = Join-Path $script:TempRoot "github.zip"
            $url = "https://codeload.github.com/$Repo/zip/refs/heads/$Branch"
            if ($Token) { $url = "https://api.github.com/repos/$Repo/zipball/$Branch" }
            $wc = New-Object System.Net.WebClient
            $wc.Headers.Add("User-Agent", "System_qat-Updater")
            if ($Token) {
                $wc.Headers.Add("Authorization", "Bearer $Token")
                $wc.Headers.Add("Accept", "application/vnd.github+json")
            }
            try {
                $wc.DownloadFile($url, $zipPath)
            } catch {
                throw ("GitHub download failed: " + $_.Exception.Message + " | Check internet, repository name, branch '$Branch', and token for private repos.")
            }
            Write-Log ("Download finished: " + [math]::Round((Get-Item -LiteralPath $zipPath).Length / 1MB, 2) + " MB")
            $extract = Join-Path $script:TempRoot "gh"
            Expand-ZipValidated -ZipPath $zipPath -DestDir $extract
            $branchRoot = $null
            $children = @(Get-ChildItem -LiteralPath $extract -Directory -Force)
            if ($children.Count -ge 1) { $branchRoot = $children[0].FullName } else { throw "GitHub archive is empty." }
            $manifestFound = Get-PackageRoot -ExtractDir $branchRoot
            if ($manifestFound) {
                $manifestPath = Join-Path $manifestFound "update_manifest.json"
                $manifest = Read-JsonFile -Path $manifestPath
                if (-not $manifest) { throw "update_manifest.json inside the branch is not valid JSON." }
                $payloadRoot = if ($manifest.payload_root) { [string]$manifest.payload_root } else { "payload" }
                $payloadAbs = if ($payloadRoot -eq ".") { $manifestFound } else { [System.IO.Path]::GetFullPath((Join-Path $manifestFound $payloadRoot)) }
                $script:SourceLabel = "github-package:$Repo@$Branch"
                return @{ Root = $manifestFound; ManifestPath = $manifestPath; Manifest = $manifest; PayloadAbs = $payloadAbs; UnsignedBranch = $false }
            }
            $syn = Get-SyntheticGithubManifest -BranchRoot $branchRoot -ProjectDir $script:ProjectDir -Whitelist $whitelist
            $script:SourceLabel = "github:$Repo@$Branch"
            $synManifestPath = Join-Path $script:TempRoot "synthetic_manifest.json"
            Write-JsonFile -Path $synManifestPath -Object $syn.Manifest
            return @{ Root = $branchRoot; ManifestPath = $synManifestPath; Manifest = $syn.Manifest; PayloadAbs = $syn.PayloadRootAbs; UnsignedBranch = $true }
        }
    }
}

function Test-PackageBeforeApply {
    param($PkgData)
    $errors = New-Object System.Collections.Generic.List[string]
    $manifest = $PkgData.Manifest
    $payloadAbs = $PkgData.PayloadAbs
    $root = $PkgData.Root
    $props = $manifest.PSObject.Properties.Name

    if (-not ($props -contains "manifest_version") -or [int]$manifest.manifest_version -ne 1) { $errors.Add("Unsupported or missing manifest_version (expected 1).") }
    if (-not ($props -contains "product") -or [string]$manifest.product -ne "System_qat") { $errors.Add("Manifest product is not System_qat.") }
    if (-not ($props -contains "package_id") -or -not ([string]$manifest.package_id -match '^[A-Za-z0-9_.:-]+$')) { $errors.Add("Manifest package_id is missing or invalid.") }
    if (-not (Test-SemVer -Version ([string]$manifest.version))) { $errors.Add("Manifest version is missing or not semver: $($manifest.version)") }
    $minVersion = if ($props -contains "min_version" -and $manifest.min_version) { [string]$manifest.min_version } else { "0.0.0" }
    if (-not (Test-SemVer -Version $minVersion)) { $errors.Add("Manifest min_version is invalid: $minVersion") }

    $installed = Get-ProjectVersionInfo -ProjectDir $script:ProjectDir
    if ($installed.exists -and $installed.version -ne "0.0.0") {
        if ((Compare-VersionStrings -A ([string]$manifest.version) -B $installed.version) -le 0) {
            $errors.Add("This update version ($($manifest.version)) is not newer than the installed version ($($installed.version)). Downgrades and duplicate versions are blocked.")
        }
        if ((Compare-VersionStrings -A $installed.version -B $minVersion) -lt 0) {
            $errors.Add("This update requires System_qat $minVersion or newer. Installed version: $($installed.version).")
        }
    }

    $phpMin = if ($props -contains "php_min" -and $manifest.php_min) { [string]$manifest.php_min } else { "8.2.0" }
    $phpVerResult = Invoke-External -FilePath $script:PhpExe -ArgumentList @("-r", "echo PHP_VERSION;") -TimeoutSec 15
    $phpVer = $phpVerResult.StdOut.Trim()
    if ($phpVerResult.ExitCode -ne 0 -or -not $phpVer) {
        $errors.Add("Could not read PHP version.")
    } elseif ((Compare-VersionStrings -A $phpVer -B $phpMin) -lt 0) {
        $errors.Add("PHP $phpMin or newer is required. Found: $phpVer")
    }

    if ([bool]$manifest.requires_new_install -eq $true) {
        $errors.Add("This package requires a full new client installation.")
    }
    if ([bool]$manifest.composer_changed -eq $true) {
        $errors.Add("This update changes PHP dependencies (Composer). Deliver a full client package instead.")
    }

    # Signature trust: public key lives in the installed project setup folder (trust anchor).
    $keyPath = $PublicKeyPath
    if (-not $keyPath) {
        $candidate = Join-Path $script:ProjectDir "setup\update_public_key.xml"
        if (Test-Path -LiteralPath $candidate) { $keyPath = $candidate }
    }
    if (-not $PkgData.UnsignedBranch) {
        $sigPath = Join-Path $root "update_signature.txt"
        if (Test-Path -LiteralPath $keyPath) {
            $sig = Test-Signature -ManifestPath $PkgData.ManifestPath -SignaturePath $sigPath -KeyPath $keyPath
            if (-not $sig.Valid) { $errors.Add("Package signature verification failed: $($sig.Reason)") }
        } elseif (Test-Path -LiteralPath $sigPath) {
            Write-Log "WARNING: package is signed but no public key was found in setup\update_public_key.xml; signature was not verified." "WARN"
        } else {
            Write-Log "WARNING: update package is unsigned and no public key is configured." "WARN"
        }
    } else {
        Write-Log "GitHub branch mode: transport is HTTPS and every file hash is verified locally (signed update package inside the branch is preferred)." "WARN"
    }

    if (-not (Test-Path -LiteralPath $payloadAbs -PathType Container)) {
        $errors.Add("Payload folder is missing: $payloadAbs")
        return $errors
    }

    $fileObjs = @()
    if ($props -contains "files") { $fileObjs = @($manifest.files) }
    $delObjs = @()
    if ($props -contains "deleted") { $delObjs = @($manifest.deleted) }
    if (($fileObjs.Count + $delObjs.Count) -eq 0) { $errors.Add("Manifest lists no files and no deletions.") }

    $fileMap = @{}
    $totalBytes = [int64]0
    foreach ($f in $fileObjs) {
        if (-not ($f.PSObject.Properties.Name -contains "path")) { $errors.Add("Manifest file entry has no path."); continue }
        $rel = Normalize-RelPath -Rel ([string]$f.path)
        $reason = Test-UpdatePathAllowed -Rel $rel
        if ($reason) { $errors.Add("File rejected: $rel ($reason)"); continue }
        $key = $rel.ToLowerInvariant()
        if ($fileMap.ContainsKey($key)) { $errors.Add("Duplicate manifest path: $rel"); continue }
        $fileMap[$key] = $f
        $src = Join-Path $payloadAbs ($rel -replace "/", "\")
        if (-not (Test-Path -LiteralPath $src -PathType Leaf)) {
            $errors.Add("File listed in manifest is missing from payload: $rel")
            continue
        }
        if (-not ($f.PSObject.Properties.Name -contains "sha256") -or -not $f.sha256) {
            $errors.Add("Manifest file entry has no sha256: $rel")
            continue
        }
        $actual = Get-Sha256Hex -Path $src
        if ($actual -ne ([string]$f.sha256).ToUpperInvariant()) {
            $errors.Add("SHA-256 mismatch for payload file: $rel")
        }
        $totalBytes += (Get-Item -LiteralPath $src).Length
    }

    foreach ($d in $delObjs) {
        if (-not ($d.PSObject.Properties.Name -contains "path")) {
            if ($d -is [string]) { $rel = Normalize-RelPath -Rel $d } else { $errors.Add("Deleted entry has no path."); continue }
        } else { $rel = Normalize-RelPath -Rel ([string]$d.path) }
        $reason = Test-DeletePathAllowed -Rel $rel
        if ($reason) { $errors.Add("Deleted path rejected: $rel ($reason)") }
    }

    if ($props -contains "migrations") {
        foreach ($m in @($manifest.migrations)) {
            $mrel = Normalize-RelPath -Rel ([string]$m)
            if (-not $mrel.StartsWith("database/migrations/")) { $errors.Add("Migration entry outside database/migrations: $mrel"); continue }
            if (-not $fileMap.ContainsKey($mrel.ToLowerInvariant())) { $errors.Add("Migration is not included in manifest files: $mrel") }
        }
    }

    $payloadRoot = if ($props -contains "payload_root" -and $manifest.payload_root) { [string]$manifest.payload_root } else { "payload" }
    if ($payloadRoot -ne ".") {
        $baseLen = $payloadAbs.TrimEnd("\").Length
        foreach ($pf in (Get-ChildItem -LiteralPath $payloadAbs -Recurse -File -Force -ErrorAction SilentlyContinue)) {
            $prel = $pf.FullName.Substring($baseLen).TrimStart("\").Replace("\", "/")
            if (-not $fileMap.ContainsKey($prel.ToLowerInvariant())) {
                $errors.Add("Unexpected file in package payload (not listed in manifest): $prel")
            }
        }
    }

    $freeBytes = Get-FreeSpaceBytes -Path $script:ProjectDir
    $needed = $totalBytes * 2 + 200MB
    if ($freeBytes -gt 0 -and $freeBytes -lt $needed) {
        $errors.Add("Not enough free disk space. Need at least $([math]::Round($needed/1MB,1)) MB, free: $([math]::Round($freeBytes/1MB,1)) MB.")
    }

    foreach ($req in @("artisan", "composer.json", "vendor\autoload.php", ".env")) {
        if (-not (Test-Path -LiteralPath (Join-Path $script:ProjectDir $req))) { $errors.Add("Required project file is missing: $req") }
    }
    if (-not (Test-WritableDirectory -Path (Join-Path $script:ProjectDir "storage\logs"))) { $errors.Add("storage\logs is not writable.") }

    $ver = Invoke-PhpArtisan -PhpExe $script:PhpExe -ProjectDir $script:ProjectDir -ArtisanArgs @("--version") -TimeoutSec 60
    if ($ver.ExitCode -ne 0) { $errors.Add("php artisan --version failed: $(($ver.StdOut + ' ' + $ver.StdErr).Trim())") }

    return $errors
}

function Get-NewBuildReferencedFiles {
    param([string]$ManifestPath)
    $set = @{}
    if (-not (Test-Path -LiteralPath $ManifestPath)) { return $set }
    try {
        $obj = Read-JsonFile -Path $ManifestPath
        if (-not $obj) { return $set }
        $queue = New-Object System.Collections.Generic.Queue[object]
        $queue.Enqueue($obj)
        $visited = @{}
        while ($queue.Count -gt 0) {
            $cur = $queue.Dequeue()
            if ($null -eq $cur) { continue }
            if ($cur -is [string]) { $set[$cur.Replace("\", "/")] = $true; continue }
            foreach ($prop in $cur.PSObject.Properties) {
                $name = $prop.Name
                $val = $prop.Value
                if ($name -eq "file" -and $val -is [string]) {
                    if (-not $visited.ContainsKey($val)) { $visited[$val] = $true; $set[$val.Replace("\", "/")] = $true }
                } elseif ($name -in @("css", "assets")) {
                    if ($val -is [string]) { $set[$val.Replace("\", "/")] = $true }
                    elseif ($val) { foreach ($v in @($val)) { if ($v -is [string]) { $set[$v.Replace("\", "/")] = $true } } }
                } elseif ($name -eq "imports") {
                    foreach ($imp in @($val)) {
                        if ($imp -and ($imp.PSObject.Properties.Name -contains "file")) {
                            $f = [string]$imp.file
                            if ($f -and -not $visited.ContainsKey($f)) { $visited[$f] = $true; $queue.Enqueue($f) }
                        }
                    }
                }
            }
        }
    } catch { }
    return $set
}

function Invoke-HealthChecks {
    param([string]$ManifestShaSource)
    $errors = New-Object System.Collections.Generic.List[string]
    $setup = Get-EngineSetupDir
    $helper = Join-Path $PSScriptRoot "db_helper.php"
    if (-not (Test-Path -LiteralPath $helper)) { $helper = Join-Path $setup "helpers\db_helper.php" }
    $hc = Invoke-External -FilePath $script:PhpExe -ArgumentList @($helper, "health-check", $script:ProjectDir) -WorkingDirectory $script:ProjectDir -TimeoutSec 120
    if ($hc.ExitCode -ne 0) { $errors.Add("DB/assets health check failed: $(($hc.StdOut + ' ' + $hc.StdErr).Trim())") }
    $ver = Invoke-PhpArtisan -PhpExe $script:PhpExe -ProjectDir $script:ProjectDir -ArtisanArgs @("--version") -TimeoutSec 60
    if ($ver.ExitCode -ne 0) { $errors.Add("Laravel boot check failed: $(($ver.StdOut + ' ' + $ver.StdErr).Trim())") }

    $manifest = $script:Manifest
    foreach ($f in @($manifest.files)) {
        $rel = Normalize-RelPath -Rel ([string]$f.path)
        $dest = Join-Path $script:ProjectDir ($rel -replace "/", "\")
        if (-not (Test-Path -LiteralPath $dest -PathType Leaf)) { $errors.Add("Deployed file missing: $rel"); continue }
        if ((Get-Sha256Hex -Path $dest) -ne ([string]$f.sha256).ToUpperInvariant()) { $errors.Add("Deployed file hash mismatch: $rel") }
    }
    $buildManifest = Join-Path $script:ProjectDir "public\build\manifest.json"
    if (Test-Path -LiteralPath $buildManifest) {
        $refs = Get-NewBuildReferencedFiles -ManifestPath $buildManifest
        foreach ($r in $refs.Keys) {
            $asset = Join-Path $script:ProjectDir ("public\build\" + ($r -replace "/", "\"))
            if (-not (Test-Path -LiteralPath $asset -PathType Leaf)) { $errors.Add("Vite manifest references missing asset: $r") }
        }
    }
    return $errors
}

function Add-UpdateHistory {
    param([string]$Status, [string]$Message, [int]$FilesCount = 0, [int]$DeletedCount = 0)
    try {
        $dir = Join-Path $script:ProjectDir "storage\app"
        if (-not (Test-Path -LiteralPath $dir)) { New-Item -ItemType Directory -Force -Path $dir | Out-Null }
        $entry = [ordered]@{
            op_id      = $script:OpId
            timestamp  = (Get-Date).ToString("o")
            status     = $Status
            source     = $script:SourceLabel
            version    = if ($script:Manifest) { [string]$script:Manifest.version } else { "" }
            package_id = if ($script:Manifest) { [string]$script:Manifest.package_id } else { "" }
            files      = $FilesCount
            deleted    = $DeletedCount
            backup_dir = $script:BackupDir
            message    = $Message
        }
        $line = ($entry | ConvertTo-Json -Compress -Depth 5)
        Add-Content -LiteralPath (Join-Path $dir "update_history.jsonl") -Value $line -Encoding UTF8
    } catch { }
}

try {
    New-Item -ItemType Directory -Force -Path $script:TempRoot | Out-Null
    $resolvedProject = Find-ProjectDir -Hint $requestedProjectDir -ScriptDir $PSScriptRoot
    if (-not $resolvedProject) { throw "System_qat project folder was not found. Pass -ProjectDir or run from the project setup folder." }
    $script:ProjectDir = $resolvedProject
    if (-not $script:SetupDir) { $script:SetupDir = Get-EngineSetupDir }

    if ($LogFile) {
        $script:LogPath = $LogFile
    } else {
        $script:LogPath = Join-Path $script:ProjectDir ("storage\logs\updates\" + $script:OpId + ".log")
    }
    Set-LogFile -Path $script:LogPath

    Write-Log "System_qat Unified Update Engine started (op=$($script:OpId), action=$Action, dryrun=$([bool]$DryRun))"
    Write-Log "Project: $($script:ProjectDir)"

    $script:PhpExe = Get-ProjectPhpExe -ProjectDir $script:ProjectDir -SetupDir $script:SetupDir
    if (-not $script:PhpExe) { throw "PHP 8.2+ was not found on this computer." }
    Write-Log "PHP: $($script:PhpExe)"

    $pkg = Read-PackageForAction
    $script:Manifest = $pkg.Manifest
    $manifest = $script:Manifest
    Write-Log ("Package: id=$($manifest.package_id) version=$($manifest.version) min_version=$($manifest.min_version) source=$($script:SourceLabel)")

    $errors = Test-PackageBeforeApply -PkgData $pkg
    if ($errors.Count -gt 0) {
        foreach ($e in $errors) { Write-Log "VALIDATION: $e" "FAILED" }
        throw "Update package validation failed with $($errors.Count) error(s). Nothing was changed."
    }
    Write-Log "Validation passed: version, compatibility, signature, paths, hashes, disk space and project checks."

    $manifestFiles = @($manifest.files)
    $manifestDeleted = @($manifest.deleted)
    $existingAffected = New-Object System.Collections.Generic.List[string]
    $newFiles = New-Object System.Collections.Generic.List[string]
    $seen = @{}
    $buildUpdated = $false
    foreach ($f in $manifestFiles) {
        $rel = Normalize-RelPath -Rel ([string]$f.path)
        if ($rel.StartsWith("public/build/")) { $buildUpdated = $true }
        $dest = Join-Path $script:ProjectDir ($rel -replace "/", "\")
        $key = $rel.ToLowerInvariant()
        if ($seen.ContainsKey($key)) { continue }
        $seen[$key] = $true
        if (Test-Path -LiteralPath $dest -PathType Leaf) { $existingAffected.Add($rel) } else { $newFiles.Add($rel) }
    }
    foreach ($d in $manifestDeleted) {
        $rel = if ($d -is [string]) { Normalize-RelPath -Rel $d } else { Normalize-RelPath -Rel ([string]$d.path) }
        $key = $rel.ToLowerInvariant()
        if ($seen.ContainsKey($key)) { continue }
        $seen[$key] = $true
        $dest = Join-Path $script:ProjectDir ($rel -replace "/", "\")
        if (Test-Path -LiteralPath $dest -PathType Leaf) { $existingAffected.Add($rel) }
    }
    if ($buildUpdated) {
        $buildDir = Join-Path $script:ProjectDir "public\build"
        if (Test-Path -LiteralPath $buildDir) {
            $baseLen = $buildDir.TrimEnd("\").Length
            foreach ($bf in (Get-ChildItem -LiteralPath $buildDir -Recurse -File -Force -ErrorAction SilentlyContinue)) {
                $rel = "public/build/" + $bf.FullName.Substring($baseLen).TrimStart("\").Replace("\", "/")
                $key = $rel.ToLowerInvariant()
                if (-not $seen.ContainsKey($key)) { $seen[$key] = $true; $existingAffected.Add($rel) }
            }
        }
    }

    $needMigrations = (@($manifest.migrations).Count -gt 0) -or (@($manifestFiles | Where-Object { ([string]$_.path).StartsWith("database/migrations/") }).Count -gt 0)

    Write-Log ("Plan: files={0} (existing={1}, new={2}), deleted={3}, migrations={4}, build_update={5}" -f $manifestFiles.Count, $existingAffected.Count, $newFiles.Count, $manifestDeleted.Count, $needMigrations, $buildUpdated)
    if ($DryRun) {
        foreach ($f in $manifestFiles) { Write-Log ("  [{0}] {1}" -f [string]$f.action, [string]$f.path) }
        foreach ($d in $manifestDeleted) { $r = if ($d -is [string]) { $d } else { [string]$d.path }; Write-Log ("  [DELETE] {0}" -f $r) }
        Write-Log "DRY RUN completed. Nothing was changed."
        Add-UpdateHistory -Status "dry-run" -Message "Validation only" -FilesCount $manifestFiles.Count -DeletedCount $manifestDeleted.Count
        exit 0
    }

    # Step 8: mandatory backup before touching the project.
    Write-Log "Creating mandatory backup (files + settings + database)..."
    $backup = New-UpdateBackup -ProjectDir $script:ProjectDir -SetupDir $script:SetupDir -PhpExe $script:PhpExe -OperationId $script:OpId -AffectedExisting @($existingAffected) -NewFiles @($newFiles) -Reason "update:$($script:SourceLabel)" -Version ([string]$manifest.version) -IncludeDatabase $true
    $script:BackupDir = $backup.BackupDir
    Write-Log "Backup verified at: $($script:BackupDir)"

    # Step 9-10: staging copy, hash verification, PHP lint.
    $stageDir = Join-Path $script:TempRoot "stage"
    New-Item -ItemType Directory -Force -Path $stageDir | Out-Null
    foreach ($f in $manifestFiles) {
        $rel = Normalize-RelPath -Rel ([string]$f.path)
        $src = Join-Path $pkg.PayloadAbs ($rel -replace "/", "\")
        $dst = Join-Path $stageDir ($rel -replace "/", "\")
        Copy-FilePreserve -Source $src -Dest $dst
        $h = Get-Sha256Hex -Path $dst
        if ($h -ne ([string]$f.sha256).ToUpperInvariant()) { throw "Staging hash mismatch for: $rel" }
        if ($rel.ToLowerInvariant().EndsWith(".php")) {
            $lint = Invoke-External -FilePath $script:PhpExe -ArgumentList @("-l", $dst) -TimeoutSec 60
            if ($lint.ExitCode -ne 0) { throw "PHP syntax error in staged file $rel : $(($lint.StdOut + ' ' + $lint.StdErr).Trim())" }
        }
    }
    Write-Log "Staging verified: $($manifestFiles.Count) files passed hash and PHP lint checks."

    # Step 11: maintenance mode.
    $down = Invoke-PhpArtisan -PhpExe $script:PhpExe -ProjectDir $script:ProjectDir -ArtisanArgs @("down", "--retry=30") -TimeoutSec 120
    if ($down.ExitCode -ne 0) { throw "Could not enable maintenance mode: $(($down.StdOut + ' ' + $down.StdErr).Trim())" }
    $script:MaintenanceOn = $true
    Write-Log "Maintenance mode enabled."

    # Step 12: deploy files.
    $script:DeployedChanges = $true
    foreach ($f in $manifestFiles) {
        $rel = Normalize-RelPath -Rel ([string]$f.path)
        $src = Join-Path $stageDir ($rel -replace "/", "\")
        $dest = Join-Path $script:ProjectDir ($rel -replace "/", "\")
        Copy-FilePreserve -Source $src -Dest $dest
    }
    Write-Log "Deployed $($manifestFiles.Count) file(s)."
    foreach ($d in $manifestDeleted) {
        $rel = if ($d -is [string]) { Normalize-RelPath -Rel $d } else { Normalize-RelPath -Rel ([string]$d.path) }
        $dest = Join-Path $script:ProjectDir ($rel -replace "/", "\")
        if (Test-Path -LiteralPath $dest -PathType Leaf) {
            Remove-Item -LiteralPath $dest -Force
            Write-Log "Deleted: $rel"
        }
    }

    if ($buildUpdated) {
        $newBuildManifest = Join-Path $script:ProjectDir "public\build\manifest.json"
        $refs = Get-NewBuildReferencedFiles -ManifestPath $newBuildManifest
        $buildDir = Join-Path $script:ProjectDir "public\build"
        if (Test-Path -LiteralPath $buildDir) {
            $baseLen = $buildDir.TrimEnd("\").Length
            foreach ($bf in (Get-ChildItem -LiteralPath $buildDir -Recurse -File -Force -ErrorAction SilentlyContinue)) {
                $relToBuild = $bf.FullName.Substring($baseLen).TrimStart("\").Replace("\", "/")
                if ($relToBuild -eq "manifest.json") { continue }
                if (-not $refs.ContainsKey($relToBuild)) {
                    Remove-Item -LiteralPath $bf.FullName -Force
                    Write-Log "Removed stale build file: public/build/$relToBuild"
                }
            }
        }
    }

    # Step 13: migrations.
    if ($needMigrations) {
        Write-Log "Running database migrations..."
        $script:MigrationStarted = $true
        $mig = Invoke-PhpArtisan -PhpExe $script:PhpExe -ProjectDir $script:ProjectDir -ArtisanArgs @("migrate", "--force") -TimeoutSec 1800
        if ($mig.ExitCode -ne 0) {
            throw "Database migration failed: $(($mig.StdOut + ' ' + $mig.StdErr).Trim())"
        }
        Write-Log "Migrations completed."
    } else {
        Write-Log "No new migrations in this update."
    }

    # Step 14: caches + health checks.
    Write-Log "Refreshing Laravel caches..."
    foreach ($cmd in @("optimize:clear", "config:cache", "route:cache", "view:cache")) {
        $c = Invoke-PhpArtisan -PhpExe $script:PhpExe -ProjectDir $script:ProjectDir -ArtisanArgs @($cmd) -TimeoutSec 300
        if ($c.ExitCode -ne 0) { throw "artisan $cmd failed: $(($c.StdOut + ' ' + $c.StdErr).Trim())" }
    }
    $qr = Invoke-PhpArtisan -PhpExe $script:PhpExe -ProjectDir $script:ProjectDir -ArtisanArgs @("queue:restart") -TimeoutSec 60
    Write-Log "Caches rebuilt. Queue restart signalled (code $($qr.ExitCode))."

    $healthErrors = Invoke-HealthChecks
    if ($healthErrors.Count -gt 0) {
        foreach ($he in $healthErrors) { Write-Log "HEALTH: $he" "FAILED" }
        throw "Post-update health checks failed."
    }
    Write-Log "Health checks passed."

    # Step 15-16: exit maintenance and optional HTTP check.
    $up = Invoke-PhpArtisan -PhpExe $script:PhpExe -ProjectDir $script:ProjectDir -ArtisanArgs @("up") -TimeoutSec 120
    if ($up.ExitCode -ne 0) { throw "artisan up failed: $(($up.StdOut + ' ' + $up.StdErr).Trim())" }
    $script:MaintenanceOn = $false
    Write-Log "Maintenance mode disabled."

    if (-not $NoHttpCheck) {
        $appUrl = Read-EnvValue -ProjectDir $script:ProjectDir -Key "APP_URL" -Default "http://127.0.0.1:8000"
        try {
            $uri = [Uri]$appUrl
            $port = if ($uri.IsDefaultPort) { if ($uri.Scheme -eq "https") { 443 } else { 80 } } else { $uri.Port }
            if (Test-TcpPort -Port $port -ComputerName $uri.Host -TimeoutMs 800) {
                $resp = Invoke-WebRequest -Uri $appUrl -UseBasicParsing -TimeoutSec 8 -MaximumRedirection 3 -ErrorAction Stop
                if ([int]$resp.StatusCode -ge 500) { throw "HTTP $($resp.StatusCode) from $appUrl" }
                Write-Log "HTTP health check passed at $appUrl (status $([int]$resp.StatusCode))."
            } else {
                Write-Log "Local server is not running at $appUrl; HTTP check skipped. Start System_qat Launcher to load the page." "WARN"
            }
        } catch {
            $code = 0
            try { if ($_.Exception.Response) { $code = [int]$_.Exception.Response.StatusCode } } catch { }
            if ($code -ge 500) { throw "Post-update HTTP check failed at $appUrl (status $code)." }
            elseif ($code -ge 200 -and $code -lt 400) { Write-Log "HTTP health check passed at $appUrl (status $code)." }
            else { Write-Log "HTTP check skipped/failed soft: $($_.Exception.Message)" "WARN" }
        }
    }

    # Step 17-18: record version and operation result.
    $installHelper = Join-Path $PSScriptRoot "install_helper.ps1"
    $oldInfo = Get-ProjectVersionInfo -ProjectDir $script:ProjectDir
    $verObj = [PSCustomObject]@{
        product    = "System_qat"
        version    = [string]$manifest.version
        build      = if ($manifest.build) { [string]$manifest.build } else { "" }
        package_id = [string]$manifest.package_id
        source     = $script:SourceLabel
        applied_at = (Get-Date).ToString("o")
        db_version = if ($oldInfo.db_version) { $oldInfo.db_version } else { "" }
    }
    Write-JsonFile -Path (Join-Path $script:ProjectDir "storage\app\system_version.json") -Object $verObj
    try { [System.IO.File]::WriteAllText((Join-Path $script:ProjectDir "VERSION"), ([string]$manifest.version + "`n"), (New-Object System.Text.UTF8Encoding($false))) } catch { }
    Add-UpdateHistory -Status "success" -Message "Update applied and verified" -FilesCount $manifestFiles.Count -DeletedCount $manifestDeleted.Count
    Write-Log "Version recorded: $($manifest.version) (package $($manifest.package_id))."

    try {
        Copy-Item -LiteralPath $script:LogPath -Destination (Join-Path $script:BackupDir "operation.log") -Force
    } catch { }
    try {
        $prune = Invoke-BackupPrune -ProjectDir $script:ProjectDir -SetupDir $script:SetupDir
        Write-Log "Backup retention: kept $($prune.Kept) valid backup(s), removed $(@($prune.Deleted).Count) old backup(s)."
    } catch { Write-Log "Backup retention warning: $($_.Exception.Message)" "WARN" }

    Write-Output ""
    Write-Output "============================================================================"
    Write-Output "  SUCCESS: System_qat updated to version $($manifest.version)"
    Write-Output "  Operation : $($script:OpId)"
    Write-Output "  Source    : $($script:SourceLabel)"
    Write-Output "  Files     : $($manifestFiles.Count) applied, $($manifestDeleted.Count) deleted"
    Write-Output "  Backup    : $($script:BackupDir)"
    Write-Output "  Log       : $($script:LogPath)"
    Write-Output "============================================================================"
    exit 0
}
catch {
    $errMsg = $_.Exception.Message
    Write-Log "UPDATE FAILED: $errMsg" "FAILED"
    try {
        $stackLine = (($_.ScriptStackTrace -split "`r?`n") | Select-Object -First 4) -join " | "
        if ($stackLine) { Write-Log ("STACK: " + $stackLine) "FAILED" }
    } catch { }
    if ($script:BackupDir -and $script:DeployedChanges) {
        try {
            $rb = Restore-FilesFromBackup -ProjectDir $script:ProjectDir -BackupDir $script:BackupDir
            Write-Log ("Rollback: restored {0} file(s), removed {1} new file(s)." -f @($rb.Restored).Count, @($rb.Removed).Count) "WARN"
        } catch {
            Write-Log ("Rollback FAILED: " + $_.Exception.Message) "CRITICAL"
        }
    }
    if ($script:MigrationStarted) {
        Write-Log "Database migration had started. The database was NOT restored automatically to avoid losing newer data. The application is left in maintenance mode." "CRITICAL"
        Write-Log "Review the database backup, then restore manually if needed:" "CRITICAL"
        Write-Log "  powershell -NoProfile -ExecutionPolicy Bypass -File `"setup\helpers\backup_manager.ps1`" -Action restore -BackupDir `"$($script:BackupDir)`" -RestoreFiles -RestoreDatabase -ConfirmDatabaseRestore" "CRITICAL"
    } else {
        if ($script:MaintenanceOn) {
            try { Invoke-PhpArtisan -PhpExe $script:PhpExe -ProjectDir $script:ProjectDir -ArtisanArgs @("up") -TimeoutSec 60 | Out-Null } catch { }
            $script:MaintenanceOn = $false
        }
        if ($script:BackupDir) { Write-Log "Previous version is active. Backup kept at: $($script:BackupDir)" "WARN" }
    }
    if ($script:ProjectDir) { Add-UpdateHistory -Status "failed" -Message $errMsg }
    if ($script:BackupDir -and $script:LogPath) {
        try { Copy-Item -LiteralPath $script:LogPath -Destination (Join-Path $script:BackupDir "operation.log") -Force } catch { }
    }
    Write-Output ""
    Write-Output "============================================================================"
    Write-Output "  FAILED: Update stopped safely."
    Write-Output "  Reason : $errMsg"
    if ($script:BackupDir) { Write-Output "  Backup : $($script:BackupDir)" }
    if ($script:LogPath) { Write-Output "  Log    : $($script:LogPath)" }
    Write-Output "============================================================================"
    exit 1
}
finally {
    if (-not $KeepTemp) {
        try { Remove-Item -LiteralPath $script:TempRoot -Recurse -Force -ErrorAction SilentlyContinue } catch { }
    }
}
