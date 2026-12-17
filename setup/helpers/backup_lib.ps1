# System_qat - Backup/Restore library. Dot-source common_lib.ps1 before this file.

Add-Type -AssemblyName System.IO.Compression
Add-Type -AssemblyName System.IO.Compression.FileSystem

function New-BackupOperationId {
    param([string]$Prefix = "backup")
    $stamp = Get-Date -Format "yyyyMMdd_HHmmss"
    $rand = [guid]::NewGuid().ToString("N").Substring(0, 6)
    return "${Prefix}_${stamp}_${rand}"
}

function Get-BackupConfig {
    param([string]$ProjectDir, [string]$SetupDir = "")
    $cfg = @{ RetentionDays = "30"; MaxBackups = "10" }
    $paths = @()
    if ($SetupDir) { $paths += (Join-Path $SetupDir "backup_config.ini") }
    if ($ProjectDir) { $paths += (Join-Path $ProjectDir "setup\backup_config.ini") }
    foreach ($p in $paths) {
        if (Test-Path -LiteralPath $p) {
            $ini = Read-IniFile -Path $p
            foreach ($k in @("RetentionDays", "MaxBackups")) {
                if ($ini.ContainsKey($k) -and $ini[$k]) { $cfg[$k] = $ini[$k] }
            }
        }
    }
    $days = 30; $max = 10
    [void][int]::TryParse([string]$cfg.RetentionDays, [ref]$days)
    [void][int]::TryParse([string]$cfg.MaxBackups, [ref]$max)
    if ($days -lt 1) { $days = 30 }
    if ($max -lt 1) { $max = 1 }
    return [PSCustomObject]@{ RetentionDays = $days; MaxBackups = $max }
}

function Get-BackupRoot {
    param([string]$ProjectDir)
    return (Join-Path $ProjectDir "storage\backups")
}

function Invoke-DbBackupFile {
    param(
        [Parameter(Mandatory = $true)][string]$ProjectDir,
        [Parameter(Mandatory = $true)][string]$SetupDir,
        [Parameter(Mandatory = $true)][string]$PhpExe,
        [Parameter(Mandatory = $true)][string]$OutFile
    )
    $helper = Join-Path $SetupDir "helpers\db_helper.php"
    if (-not (Test-Path -LiteralPath $helper)) { $helper = Join-Path $ProjectDir "setup\helpers\db_helper.php" }
    if (-not (Test-Path -LiteralPath $helper)) { throw "db_helper.php not found for database backup." }
    $mysqldump = Resolve-ToolPath -SetupDir $SetupDir -Tool "mysqldump"
    if (-not $mysqldump) { throw "mysqldump.exe not found. Database backup is mandatory before an update." }
    $outDir = Split-Path -Parent $OutFile
    if ($outDir -and -not (Test-Path -LiteralPath $outDir)) { New-Item -ItemType Directory -Force -Path $outDir | Out-Null }
    $r = Invoke-External -FilePath $PhpExe -ArgumentList @($helper, "backup-db", $ProjectDir, $mysqldump, $OutFile) -WorkingDirectory $ProjectDir -TimeoutSec 1800
    if ($r.ExitCode -ne 0) {
        $msg = (($r.StdOut + " " + $r.StdErr).Trim())
        throw "Database backup failed (code $($r.ExitCode)): $msg"
    }
    if (-not (Test-Path -LiteralPath $OutFile)) { throw "Database backup file was not created: $OutFile" }
    $len = (Get-Item -LiteralPath $OutFile).Length
    if ($len -lt 64) { throw "Database backup file is too small ($len bytes): $OutFile" }
    $head = Get-Content -LiteralPath $OutFile -TotalCount 80 -ErrorAction SilentlyContinue
    $joined = ($head -join "`n")
    if ($joined -notmatch 'MySQL dump|MariaDB dump|CREATE TABLE|INSERT INTO') {
        throw "Database backup file does not look like a valid SQL dump: $OutFile"
    }
    return [PSCustomObject]@{
        file    = (Split-Path -Leaf $OutFile)
        path    = $OutFile
        bytes   = [int64]$len
        sha256  = (Get-Sha256Hex -Path $OutFile)
        verified = $true
    }
}

function Copy-FilePreserve {
    param([string]$Source, [string]$Dest)
    $parent = Split-Path -Parent $Dest
    if ($parent -and -not (Test-Path -LiteralPath $parent)) { New-Item -ItemType Directory -Force -Path $parent | Out-Null }
    Copy-Item -LiteralPath $Source -Destination $Dest -Force
}

function New-UpdateBackup {
    param(
        [Parameter(Mandatory = $true)][string]$ProjectDir,
        [Parameter(Mandatory = $true)][string]$SetupDir,
        [Parameter(Mandatory = $true)][string]$PhpExe,
        [Parameter(Mandatory = $true)][string]$OperationId,
        [string[]]$AffectedExisting = @(),
        [string[]]$NewFiles = @(),
        [string]$Reason = "update",
        [string]$Version = "",
        [bool]$IncludeDatabase = $true
    )
    $backupRoot = Join-Path (Get-BackupRoot -ProjectDir $ProjectDir) "updates"
    $backupDir = Join-Path $backupRoot $OperationId
    $replacedDir = Join-Path $backupDir "replaced_files"
    New-Item -ItemType Directory -Force -Path $replacedDir | Out-Null

    $entries = New-Object System.Collections.Generic.List[object]
    $seen = @{}
    foreach ($relRaw in @($AffectedExisting)) {
        $norm = Normalize-RelPath -Rel $relRaw
        if (-not $norm) { continue }
        $key = $norm.ToLowerInvariant()
        if ($seen.ContainsKey($key)) { continue }
        $seen[$key] = $true
        $src = Join-Path $ProjectDir ($norm -replace "/", "\")
        if (Test-Path -LiteralPath $src -PathType Leaf) {
            $dst = Join-Path $replacedDir ($norm -replace "/", "\")
            Copy-FilePreserve -Source $src -Dest $dst
            if (-not (Test-Path -LiteralPath $dst)) { throw "Backup failed for file: $norm" }
            $h1 = Get-Sha256Hex -Path $src
            $h2 = Get-Sha256Hex -Path $dst
            if ($h1 -ne $h2) { throw "Backup hash mismatch for file: $norm" }
            $entries.Add([PSCustomObject]@{ path = $norm; existed = $true; sha256 = $h2 })
        } else {
            $entries.Add([PSCustomObject]@{ path = $norm; existed = $false; sha256 = $null })
        }
    }
    foreach ($relRaw in @($NewFiles)) {
        $norm = Normalize-RelPath -Rel $relRaw
        if (-not $norm) { continue }
        $key = $norm.ToLowerInvariant()
        if ($seen.ContainsKey($key)) { continue }
        $seen[$key] = $true
        $entries.Add([PSCustomObject]@{ path = $norm; existed = $false; sha256 = $null })
    }

    $dbInfo = [PSCustomObject]@{ included = $false; file = ""; bytes = 0; sha256 = ""; verified = $false }
    if ($IncludeDatabase) {
        $sqlOut = Join-Path $backupDir "database_before.sql"
        $db = Invoke-DbBackupFile -ProjectDir $ProjectDir -SetupDir $SetupDir -PhpExe $PhpExe -OutFile $sqlOut
        $dbInfo = [PSCustomObject]@{ included = $true; file = $db.file; bytes = $db.bytes; sha256 = $db.sha256; verified = $db.verified }
    }

    $envBackupRel = ""
    $envHash = ""
    $envFile = Join-Path $ProjectDir ".env"
    if (Test-Path -LiteralPath $envFile -PathType Leaf) {
        $settingsDir = Join-Path $backupDir "settings"
        New-Item -ItemType Directory -Force -Path $settingsDir | Out-Null
        $envDst = Join-Path $settingsDir "env.backup"
        Copy-Item -LiteralPath $envFile -Destination $envDst -Force
        $envHash = Get-Sha256Hex -Path $envDst
        $envBackupRel = "settings\env.backup"
        try {
            $user = $env:USERNAME
            if ($user) {
                & icacls.exe $envDst /inheritance:r /grant:r "${user}:(F)" /grant:r "SYSTEM:(F)" 2>&1 | Out-Null
            }
        } catch { }
    }

    $verified = $true
    foreach ($e in $entries) {
        if ($e.existed -eq $true) {
            $p = Join-Path $replacedDir ($e.path -replace "/", "\")
            if (-not (Test-Path -LiteralPath $p)) { $verified = $false }
            elseif ((Get-Sha256Hex -Path $p) -ne $e.sha256) { $verified = $false }
        }
    }
    if ($IncludeDatabase -and -not $dbInfo.verified) { $verified = $false }

    $manifest = [PSCustomObject]@{
        manifest_version = 1
        op_id            = $OperationId
        type             = "pre-update"
        reason           = $Reason
        created_at       = (Get-Date).ToString("o")
        version          = $Version
        project_dir      = $ProjectDir
        status           = if ($verified) { "complete" } else { "failed" }
        verified         = $verified
        location         = $backupDir
        database         = $dbInfo
        settings         = [PSCustomObject]@{ env_backup = $envBackupRel; env_sha256 = $envHash }
        files            = [PSCustomObject]@{ mode = "replaced_files"; replaced_count = @($entries | Where-Object { $_.existed -eq $true }).Count; new_count = @($entries | Where-Object { $_.existed -eq $false }).Count; entries = $entries.ToArray(); verified = $verified }
    }
    Write-JsonFile -Path (Join-Path $backupDir "manifest.json") -Object $manifest
    if (-not $verified) { throw "Backup verification failed. Backup folder: $backupDir" }
    return [PSCustomObject]@{ BackupDir = $backupDir; Manifest = $manifest; ManifestPath = (Join-Path $backupDir "manifest.json") }
}

function Get-ZipReferencedFilesFromManifest {
    param([string]$ManifestPath)
    $result = New-Object System.Collections.Generic.List[string]
    $obj = Read-JsonFile -Path $ManifestPath
    if (-not $obj) { return $result }
    $visited = @{}
    $queue = New-Object System.Collections.Queue
    $queue.Enqueue($obj)
    while ($queue.Count -gt 0) {
        $cur = $queue.Dequeue()
        if ($null -eq $cur) { continue }
        if ($cur -is [string]) {
            if ($cur -and -not $visited.ContainsKey($cur)) {
                $visited[$cur] = $true
                $result.Add(($cur -replace "\\", "/"))
            }
            continue
        }
        if ($cur -is [System.Collections.IEnumerable] -and -not ($cur -is [string]) -and -not ($cur -is [System.Management.Automation.PSCustomObject])) {
            foreach ($item in $cur) { $queue.Enqueue($item) }
            continue
        }
        foreach ($prop in @("file", "css", "assets")) {
            if ($cur.PSObject.Properties.Name -contains $prop) {
                $val = $cur.$prop
                if ($val -is [string]) {
                    if ($val -and -not $visited.ContainsKey($val)) {
                        $visited[$val] = $true
                        $result.Add(($val -replace "\\", "/"))
                    }
                } elseif ($val) {
                    foreach ($v in $val) { $queue.Enqueue($v) }
                }
            }
        }
        foreach ($prop in @("imports")) {
            if ($cur.PSObject.Properties.Name -contains $prop) {
                foreach ($imp in $cur.$prop) {
                    if ($imp.PSObject.Properties.Name -contains "file") {
                        $f = $imp.file
                        if ($f -and -not $visited.ContainsKey($f)) {
                            $visited[$f] = $true
                            $result.Add(($f -replace "\\", "/"))
                        }
                    }
                }
            }
        }
    }
    return $result
}

function New-FullBackup {
    param(
        [Parameter(Mandatory = $true)][string]$ProjectDir,
        [Parameter(Mandatory = $true)][string]$SetupDir,
        [Parameter(Mandatory = $true)][string]$PhpExe,
        [string]$Type = "manual",
        [string]$Label = "",
        [bool]$IncludeDatabase = $true,
        [string]$OperationId = ""
    )
    if (-not $OperationId) { $OperationId = New-BackupOperationId -Prefix $Type }
    $backupRoot = Join-Path (Get-BackupRoot -ProjectDir $ProjectDir) $Type
    $backupDir = Join-Path $backupRoot $OperationId
    New-Item -ItemType Directory -Force -Path $backupDir | Out-Null

    $excludeTopDirs = @(".git", ".freebuff", ".cloud-attachments", "node_modules", "vendor", "storage", "tests", "scripts")
    $excludeAnyDirs = @("setup\dist_updates", "setup\patch", "setup\keys", "bootstrap\cache", "public\storage", "node_modules")
    $excludeFileNames = @(".env", ".env.testing", ".env.backup", ".env.production", "update_token.txt", ".patch_base.txt", ".phpunit.result.cache")

    $files = New-Object System.Collections.Generic.List[string]
    $stack = New-Object System.Collections.Stack
    $stack.Push($ProjectDir)
    while ($stack.Count -gt 0) {
        $dir = $stack.Pop()
        $relDir = ""
        if ($dir.Length -gt $ProjectDir.Length) { $relDir = $dir.Substring($ProjectDir.Length).TrimStart("\", "/") }
        try {
            foreach ($d in (Get-ChildItem -LiteralPath $dir -Directory -Force -ErrorAction SilentlyContinue)) {
                if ($d.Attributes -band [System.IO.FileAttributes]::ReparsePoint) { continue }
                $relD = if ($relDir) { "$relDir\$($d.Name)" } else { $d.Name }
                $relDLower = $relD.ToLowerInvariant().Replace("/", "\")
                if ($excludeAnyDirs -contains $relDLower) { continue }
                if (-not $relDir -and ($excludeTopDirs -contains $d.Name.ToLowerInvariant())) { continue }
                $stack.Push($d.FullName)
            }
            foreach ($f in (Get-ChildItem -LiteralPath $dir -File -Force -ErrorAction SilentlyContinue)) {
                $rel = if ($relDir) { "$relDir\$($f.Name)" } else { $f.Name }
                $relLower = $rel.ToLowerInvariant()
                if ($excludeFileNames -contains $f.Name.ToLowerInvariant()) { continue }
                if ($relLower -match '\.(log|sqlite|zip|exe|msi)$') { continue }
                if ($relLower -match '^setup[\\/]install_log\.txt$' -or $relLower -match '^setup[\\/]patch_update_log\.txt$' -or $relLower -match '^setup[\\/]setup_launch_log\.txt$') { continue }
                $files.Add($rel)
            }
        } catch { }
    }

    $zipPath = Join-Path $backupDir "files.zip"
    $zip = [System.IO.Compression.ZipFile]::Open($zipPath, [System.IO.Compression.ZipArchiveMode]::Create)
    try {
        foreach ($rel in $files) {
            $src = Join-Path $ProjectDir $rel
            $entryName = $rel.Replace("\", "/")
            [void][System.IO.Compression.ZipFileExtensions]::CreateEntryFromFile($zip, $src, $entryName, [System.IO.Compression.CompressionLevel]::Optimal)
        }
    } finally {
        $zip.Dispose()
    }

    $zipVerified = $false
    try {
        $zr = [System.IO.Compression.ZipFile]::OpenRead($zipPath)
        $entryCount = 0
        try {
            foreach ($e in $zr.Entries) {
                $stream = $e.Open()
                try {
                    $buf = New-Object byte[] 65536
                    while ($stream.Read($buf, 0, $buf.Length) -gt 0) { }
                } finally { $stream.Dispose() }
                $entryCount++
            }
        } finally { $zr.Dispose() }
        if ($entryCount -eq $files.Count) { $zipVerified = $true }
    } catch { $zipVerified = $false }

    $dbInfo = [PSCustomObject]@{ included = $false; file = ""; bytes = 0; sha256 = ""; verified = $false }
    if ($IncludeDatabase) {
        $sqlOut = Join-Path $backupDir "database.sql"
        $db = Invoke-DbBackupFile -ProjectDir $ProjectDir -SetupDir $SetupDir -PhpExe $PhpExe -OutFile $sqlOut
        $dbInfo = [PSCustomObject]@{ included = $true; file = $db.file; bytes = $db.bytes; sha256 = $db.sha256; verified = $db.verified }
    }

    $envBackupRel = ""
    $envHash = ""
    $envFile = Join-Path $ProjectDir ".env"
    if (Test-Path -LiteralPath $envFile -PathType Leaf) {
        $settingsDir = Join-Path $backupDir "settings"
        New-Item -ItemType Directory -Force -Path $settingsDir | Out-Null
        $envDst = Join-Path $settingsDir "env.backup"
        Copy-Item -LiteralPath $envFile -Destination $envDst -Force
        $envHash = Get-Sha256Hex -Path $envDst
        $envBackupRel = "settings\env.backup"
        try {
            $user = $env:USERNAME
            if ($user) { & icacls.exe $envDst /inheritance:r /grant:r "${user}:(F)" /grant:r "SYSTEM:(F)" 2>&1 | Out-Null }
        } catch { }
    }

    $versionInfo = Get-ProjectVersionInfo -ProjectDir $ProjectDir
    $verified = ($zipVerified -and ((-not $IncludeDatabase) -or $dbInfo.verified))
    $manifest = [PSCustomObject]@{
        manifest_version = 1
        op_id            = $OperationId
        type             = $Type
        label            = $Label
        created_at       = (Get-Date).ToString("o")
        version          = $versionInfo.version
        project_dir      = $ProjectDir
        status           = if ($verified) { "complete" } else { "failed" }
        verified         = $verified
        location         = $backupDir
        files            = [PSCustomObject]@{ mode = "zip"; archive = "files.zip"; file_count = $files.Count; bytes = (Get-Item -LiteralPath $zipPath).Length; sha256 = (Get-Sha256Hex -Path $zipPath); verified = $zipVerified }
        database         = $dbInfo
        settings         = [PSCustomObject]@{ env_backup = $envBackupRel; env_sha256 = $envHash }
    }
    Write-JsonFile -Path (Join-Path $backupDir "manifest.json") -Object $manifest
    if (-not $verified) { throw "Backup verification failed. Backup folder: $backupDir" }
    return [PSCustomObject]@{ BackupDir = $backupDir; Manifest = $manifest; ManifestPath = (Join-Path $backupDir "manifest.json") }
}

function Test-BackupIntegrity {
    param([Parameter(Mandatory = $true)][string]$BackupDir)
    $manifestPath = Join-Path $BackupDir "manifest.json"
    $errors = New-Object System.Collections.Generic.List[string]
    if (-not (Test-Path -LiteralPath $manifestPath)) {
        return [PSCustomObject]@{ Verified = $false; Errors = @("manifest.json not found"); Manifest = $null }
    }
    $manifest = Read-JsonFile -Path $manifestPath
    if (-not $manifest) { return [PSCustomObject]@{ Verified = $false; Errors = @("manifest.json is unreadable"); Manifest = $null } }

    if ($manifest.database -and $manifest.database.included -eq $true) {
        $sqlPath = Join-Path $BackupDir ([string]$manifest.database.file)
        if (-not (Test-Path -LiteralPath $sqlPath)) {
            $errors.Add("database backup file missing")
        } else {
            $len = (Get-Item -LiteralPath $sqlPath).Length
            if ($len -lt 64) { $errors.Add("database backup file too small") }
            elseif ($manifest.database.sha256 -and ((Get-Sha256Hex -Path $sqlPath) -ne [string]$manifest.database.sha256)) {
                $errors.Add("database backup sha256 mismatch")
            }
            $head = (Get-Content -LiteralPath $sqlPath -TotalCount 80 -ErrorAction SilentlyContinue) -join "`n"
            if ($head -notmatch 'MySQL dump|MariaDB dump|CREATE TABLE|INSERT INTO') { $errors.Add("database backup is not a valid SQL dump") }
        }
    }

    if ($manifest.settings -and $manifest.settings.env_backup) {
        $envBackup = Join-Path $BackupDir ([string]$manifest.settings.env_backup)
        if (-not (Test-Path -LiteralPath $envBackup)) {
            $errors.Add("settings env backup missing")
        } elseif ($manifest.settings.env_sha256 -and ((Get-Sha256Hex -Path $envBackup) -ne [string]$manifest.settings.env_sha256)) {
            $errors.Add("settings env backup sha256 mismatch")
        }
    }

    if ($manifest.files) {
        if ($manifest.files.mode -eq "replaced_files") {
            foreach ($entry in $manifest.files.entries) {
                if ($entry.existed -eq $true) {
                    $p = Join-Path (Join-Path $BackupDir "replaced_files") ([string]$entry.path -replace "/", "\")
                    if (-not (Test-Path -LiteralPath $p)) { $errors.Add("missing replaced file: $($entry.path)") }
                    elseif ((Get-Sha256Hex -Path $p) -ne [string]$entry.sha256) { $errors.Add("replaced file hash mismatch: $($entry.path)") }
                }
            }
        } elseif ($manifest.files.mode -eq "zip") {
            $archive = Join-Path $BackupDir ([string]$manifest.files.archive)
            if (-not (Test-Path -LiteralPath $archive)) {
                $errors.Add("files archive missing")
            } else {
                if ($manifest.files.sha256 -and ((Get-Sha256Hex -Path $archive) -ne [string]$manifest.files.sha256)) {
                    $errors.Add("files archive sha256 mismatch")
                }
                try {
                    $zr = [System.IO.Compression.ZipFile]::OpenRead($archive)
                    $count = 0
                    try {
                        foreach ($e in $zr.Entries) {
                            $s = $e.Open()
                            try { $buf = New-Object byte[] 65536; while ($s.Read($buf, 0, $buf.Length) -gt 0) { } } finally { $s.Dispose() }
                            $count++
                        }
                    } finally { $zr.Dispose() }
                    if ($manifest.files.file_count -and $count -ne [int]$manifest.files.file_count) { $errors.Add("files archive entry count mismatch") }
                } catch {
                    $errors.Add("files archive is corrupt: $($_.Exception.Message)")
                }
            }
        }
    }

    return [PSCustomObject]@{ Verified = ($errors.Count -eq 0); Errors = $errors.ToArray(); Manifest = $manifest }
}

function Get-BackupList {
    param([Parameter(Mandatory = $true)][string]$ProjectDir)
    $root = Get-BackupRoot -ProjectDir $ProjectDir
    $list = New-Object System.Collections.Generic.List[object]
    if (-not (Test-Path -LiteralPath $root)) { return $list }
    foreach ($mf in (Get-ChildItem -LiteralPath $root -Recurse -Filter "manifest.json" -File -ErrorAction SilentlyContinue)) {
        $obj = Read-JsonFile -Path $mf.FullName
        if (-not $obj) { continue }
        $list.Add([PSCustomObject]@{
            BackupDir  = $mf.DirectoryName
            CreatedAt  = [string]$obj.created_at
            Type       = [string]$obj.type
            Version    = [string]$obj.version
            Verified   = [bool]$obj.verified
            Status     = [string]$obj.status
            HasDatabase = [bool]($obj.database -and $obj.database.included -eq $true)
            Manifest   = $obj
        })
    }
    return @($list | Sort-Object -Property CreatedAt -Descending)
}

function Invoke-BackupPrune {
    param([Parameter(Mandatory = $true)][string]$ProjectDir, [string]$SetupDir = "")
    $cfg = Get-BackupConfig -ProjectDir $ProjectDir -SetupDir $SetupDir
    $all = @(Get-BackupList -ProjectDir $ProjectDir)
    $valid = @($all | Where-Object { $_.Verified -eq $true -and $_.Status -eq "complete" })
    $deleted = New-Object System.Collections.Generic.List[string]
    if ($valid.Count -le 1) { return [PSCustomObject]@{ Deleted = @(); Kept = $valid.Count; RetentionDays = $cfg.RetentionDays; MaxBackups = $cfg.MaxBackups } }
    $cutoff = (Get-Date).AddDays(-$cfg.RetentionDays)
    $kept = 0
    foreach ($b in $valid) {
        $kept++
        $tooMany = ($kept -gt $cfg.MaxBackups)
        $old = $false
        try { if ([datetime]$b.CreatedAt -lt $cutoff) { $old = $true } } catch { }
        if (-not ($tooMany -or $old)) { continue }
        if ($kept -ge $valid.Count) { continue }
        $integrity = Test-BackupIntegrity -BackupDir $b.BackupDir
        if (-not $integrity.Verified) { continue }
        try {
            Remove-Item -LiteralPath $b.BackupDir -Recurse -Force -ErrorAction Stop
            $deleted.Add($b.BackupDir)
        } catch { }
    }
    return [PSCustomObject]@{ Deleted = $deleted.ToArray(); Kept = $valid.Count; RetentionDays = $cfg.RetentionDays; MaxBackups = $cfg.MaxBackups }
}

function Restore-FilesFromBackup {
    param(
        [Parameter(Mandatory = $true)][string]$ProjectDir,
        [Parameter(Mandatory = $true)][string]$BackupDir,
        [switch]$DryRun
    )
    $integrity = Test-BackupIntegrity -BackupDir $BackupDir
    if (-not $integrity.Verified) { throw ("Backup integrity check failed: " + ($integrity.Errors -join "; ")) }
    $manifest = $integrity.Manifest
    $restored = New-Object System.Collections.Generic.List[string]
    $removed = New-Object System.Collections.Generic.List[string]

    if ($manifest.files -and $manifest.files.mode -eq "replaced_files") {
        $replacedDir = Join-Path $BackupDir "replaced_files"
        foreach ($entry in $manifest.files.entries) {
            $rel = Normalize-RelPath -Rel ([string]$entry.path)
            $dest = Join-Path $ProjectDir ($rel -replace "/", "\")
            if ($entry.existed -eq $true) {
                $src = Join-Path $replacedDir ($rel -replace "/", "\")
                if ($DryRun) { $restored.Add($rel); continue }
                Copy-FilePreserve -Source $src -Dest $dest
                if ((Get-Sha256Hex -Path $dest) -ne [string]$entry.sha256) { throw "Restore hash mismatch for: $rel" }
                $restored.Add($rel)
            } else {
                if ($DryRun) { $removed.Add($rel); continue }
                if (Test-Path -LiteralPath $dest -PathType Leaf) { Remove-Item -LiteralPath $dest -Force }
                $removed.Add($rel)
            }
        }
    } elseif ($manifest.files -and $manifest.files.mode -eq "zip") {
        $archive = Join-Path $BackupDir ([string]$manifest.files.archive)
        $tmp = Join-Path $env:TEMP ("sq_restore_" + [guid]::NewGuid().ToString("N"))
        New-Item -ItemType Directory -Force -Path $tmp | Out-Null
        try {
            [System.IO.Compression.ZipFile]::ExtractToDirectory($archive, $tmp)
            foreach ($f in (Get-ChildItem -LiteralPath $tmp -Recurse -File -Force)) {
                $rel = $f.FullName.Substring($tmp.Length).TrimStart("\").Replace("\", "/")
                $reason = Test-UpdatePathAllowed -Rel $rel
                if ($reason) { throw "Backup contains a protected path: $rel ($reason)" }
                $restored.Add($rel)
                if ($DryRun) { continue }
                $dest = Join-Path $ProjectDir ($rel -replace "/", "\")
                Copy-FilePreserve -Source $f.FullName -Dest $dest
            }
        } finally {
            Remove-Item -LiteralPath $tmp -Recurse -Force -ErrorAction SilentlyContinue
        }
    } else {
        throw "Unsupported backup format for file restore."
    }
    return [PSCustomObject]@{ Restored = $restored.ToArray(); Removed = $removed.ToArray(); DryRun = [bool]$DryRun }
}

function Restore-DatabaseFromBackup {
    param(
        [Parameter(Mandatory = $true)][string]$ProjectDir,
        [Parameter(Mandatory = $true)][string]$SetupDir,
        [Parameter(Mandatory = $true)][string]$PhpExe,
        [Parameter(Mandatory = $true)][string]$BackupDir,
        [switch]$ConfirmDatabaseRestore,
        [switch]$DryRun,
        [string]$TargetDatabase = ""
    )
    if (-not $ConfirmDatabaseRestore -and -not $DryRun) {
        throw "Database restore is destructive. Re-run with -ConfirmDatabaseRestore after reviewing the warning."
    }
    $integrity = Test-BackupIntegrity -BackupDir $BackupDir
    if (-not $integrity.Verified) { throw ("Backup integrity check failed: " + ($integrity.Errors -join "; ")) }
    $manifest = $integrity.Manifest
    if (-not ($manifest.database -and $manifest.database.included -eq $true)) { throw "This backup does not contain a database dump." }
    $sqlFile = Join-Path $BackupDir ([string]$manifest.database.file)
    $mysqlExe = Resolve-ToolPath -SetupDir $SetupDir -Tool "mysql"
    if (-not $mysqlExe) { throw "mysql.exe not found." }
    $helper = Join-Path $SetupDir "helpers\db_helper.php"
    if (-not (Test-Path -LiteralPath $helper)) { $helper = Join-Path $ProjectDir "setup\helpers\db_helper.php" }
    if ($DryRun) {
        return [PSCustomObject]@{ DryRun = $true; SqlFile = $sqlFile; TargetDatabase = $TargetDatabase; Verified = $true }
    }
    if (-not $TargetDatabase) {
        $stamp = Get-Date -Format "yyyyMMdd_HHmmss"
        $safety = Join-Path $BackupDir "pre_restore_database_$stamp.sql"
        [void](Invoke-DbBackupFile -ProjectDir $ProjectDir -SetupDir $SetupDir -PhpExe $PhpExe -OutFile $safety)
    }
    $args = @($helper, "restore-db", $ProjectDir, $mysqlExe, $sqlFile)
    if ($TargetDatabase) { $args += $TargetDatabase }
    $r = Invoke-External -FilePath $PhpExe -ArgumentList $args -WorkingDirectory $ProjectDir -TimeoutSec 3600
    if ($r.ExitCode -ne 0) {
        throw ("Database restore failed (code $($r.ExitCode)): " + (($r.StdOut + " " + $r.StdErr).Trim()))
    }
    $out = (($r.StdOut + " " + $r.StdErr).Trim())
    return [PSCustomObject]@{ DryRun = $false; SqlFile = $sqlFile; TargetDatabase = $TargetDatabase; Verified = ($out -match "RESTORE_OK"); Output = $out }
}

function Test-BackupRestore {
    param(
        [Parameter(Mandatory = $true)][string]$ProjectDir,
        [Parameter(Mandatory = $true)][string]$SetupDir,
        [Parameter(Mandatory = $true)][string]$PhpExe,
        [Parameter(Mandatory = $true)][string]$BackupDir
    )
    $integrity = Test-BackupIntegrity -BackupDir $BackupDir
    if (-not $integrity.Verified) {
        return [PSCustomObject]@{ Verified = $false; Errors = @($integrity.Errors); DatabaseTest = $false; FilesTest = $false }
    }
    $manifest = $integrity.Manifest
    $errors = New-Object System.Collections.Generic.List[string]
    $dbTest = $false
    $filesTest = $true

    if ($manifest.files -and $manifest.files.mode -eq "zip") {
        try {
            $tmp = Join-Path $env:TEMP ("sq_test_restore_" + [guid]::NewGuid().ToString("N"))
            New-Item -ItemType Directory -Force -Path $tmp | Out-Null
            try {
                [System.IO.Compression.ZipFile]::ExtractToDirectory((Join-Path $BackupDir ([string]$manifest.files.archive)), $tmp)
                $cnt = @(Get-ChildItem -LiteralPath $tmp -Recurse -File -Force).Count
                if ($manifest.files.file_count -and $cnt -ne [int]$manifest.files.file_count) { $errors.Add("extracted file count mismatch") }
            } finally { Remove-Item -LiteralPath $tmp -Recurse -Force -ErrorAction SilentlyContinue }
        } catch { $errors.Add("file restore test failed: $($_.Exception.Message)"); $filesTest = $false }
    }

    if ($manifest.database -and $manifest.database.included -eq $true) {
        $mysqlExe = Resolve-ToolPath -SetupDir $SetupDir -Tool "mysql"
        $helper = Join-Path $SetupDir "helpers\db_helper.php"
        if (-not (Test-Path -LiteralPath $helper)) { $helper = Join-Path $ProjectDir "setup\helpers\db_helper.php" }
        if (-not $mysqlExe) {
            $errors.Add("mysql.exe not found for restore test")
        } else {
            $testDb = "sq_restore_test_" + (Get-Date -Format "yyyyMMddHHmmss") + "_" + ([guid]::NewGuid().ToString("N").Substring(0, 4))
            try {
                $rc = Invoke-External -FilePath $PhpExe -ArgumentList @($helper, "create-db-named", $ProjectDir, $testDb) -WorkingDirectory $ProjectDir -TimeoutSec 120
                if ($rc.ExitCode -ne 0) { throw "create test database failed: $($rc.StdErr)" }
                $sqlFile = Join-Path $BackupDir ([string]$manifest.database.file)
                $rr = Invoke-External -FilePath $PhpExe -ArgumentList @($helper, "restore-db", $ProjectDir, $mysqlExe, $sqlFile, $testDb) -WorkingDirectory $ProjectDir -TimeoutSec 1800
                if ($rr.ExitCode -ne 0) { throw "import into test database failed: $(($rr.StdOut + ' ' + $rr.StdErr).Trim())" }
                $tr = Invoke-External -FilePath $PhpExe -ArgumentList @($helper, "table-count-named", $ProjectDir, $testDb) -WorkingDirectory $ProjectDir -TimeoutSec 120
                if ($tr.ExitCode -ne 0) { throw "table count failed: $($tr.StdErr)" }
                $tables = 0
                foreach ($line in ($tr.StdOut -split "`r?`n")) {
                    if ($line -match '^TABLE_COUNT=(\d+)') { [void][int]::TryParse($Matches[1], [ref]$tables) }
                }
                if ($tables -lt 1) { throw "test database has 0 tables after restore" }
                $dbTest = $true
            } catch {
                $errors.Add($_.Exception.Message)
            } finally {
                try { Invoke-External -FilePath $PhpExe -ArgumentList @($helper, "drop-db-named", $ProjectDir, $testDb) -WorkingDirectory $ProjectDir -TimeoutSec 120 | Out-Null } catch { }
            }
        }
    }
    return [PSCustomObject]@{ Verified = ($errors.Count -eq 0); Errors = $errors.ToArray(); DatabaseTest = $dbTest; FilesTest = $filesTest; Manifest = $manifest }
}

function Get-LatestValidBackup {
    param([Parameter(Mandatory = $true)][string]$ProjectDir)
    $list = @(Get-BackupList -ProjectDir $ProjectDir)
    foreach ($b in ($list | Where-Object { $_.Verified -eq $true -and $_.Status -eq "complete" })) {
        $check = Test-BackupIntegrity -BackupDir $b.BackupDir
        if ($check.Verified) { return $b }
    }
    return $null
}
