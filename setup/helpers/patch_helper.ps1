<#
.SYNOPSIS
System_qat - PowerShell Helper (patch_helper.ps1)
Handles:
- Dynamic tool & project discovery (no hardcoded single drive/path)
- Patch security validation (blocks traversal, reparse points, .env, storage, .git, vendor, node_modules)
- Pre-copy file backup with manifest.json & rollback support
- Dynamic MySQL service detection
- Port availability check & HTTP health check
#>

param(
    [Parameter(Mandatory=$true)][string]$Action,
    [string]$ProjectDir = "",
    [string]$PatchDir = "",
    [string]$BackupDir = "",
    [string]$Url = "http://127.0.0.1:8000",
    [int]$Port = 8000
)

$ErrorActionPreference = "Stop"

function Resolve-SafeFullPath([string]$p) {
    return [System.IO.Path]::GetFullPath($p).TrimEnd('\', '/')
}

switch ($Action) {
    "detect-php" {
        $candidates = New-Object System.Collections.Generic.List[string]
        $wherePhp = Get-Command php -All -ErrorAction SilentlyContinue | Select-Object -ExpandProperty Source -ErrorAction SilentlyContinue
        foreach ($w in $wherePhp) { if ($w) { $candidates.Add($w) } }

        $drives = Get-PSDrive -PSProvider FileSystem | Select-Object -ExpandProperty Root
        foreach ($root in $drives) {
            $drive = $root.TrimEnd('\')
            foreach ($p in @("$drive\xampp\php\php.exe", "$drive\php\php.exe")) {
                if (Test-Path $p) { $candidates.Add($p) }
            }
            foreach ($base in @("$drive\laragon\bin\php", "$drive\wamp64\bin\php", "$drive\wamp\bin\php", "$drive\tools\php")) {
                if (Test-Path $base) {
                    Get-ChildItem -Path $base -Directory -ErrorAction SilentlyContinue | Sort-Object Name -Descending | ForEach-Object {
                        $exe = Join-Path $_.FullName "php.exe"
                        if (Test-Path $exe) { $candidates.Add($exe) }
                    }
                }
            }
        }

        foreach ($exe in ($candidates | Select-Object -Unique)) {
            try {
                $ver = & $exe -r "echo version_compare(PHP_VERSION, '8.2.0', '>=') ? 'OK:' . PHP_VERSION : 'OLD:' . PHP_VERSION;" 2>$null
                if ($ver -like "OK:*") {
                    Write-Output $exe
                    exit 0
                }
            } catch {}
        }
        exit 1
    }

    "detect-tool" {
        # $PatchDir is reused as ToolName ("mysql", "mysqldump", "git", "composer", "npm")
        $tool = $PatchDir
        if ($tool -in @("npm", "composer")) {
            $cmdAll = Get-Command $tool -All -ErrorAction SilentlyContinue | Select-Object -ExpandProperty Source -ErrorAction SilentlyContinue
            $preferred = $cmdAll | Where-Object { $_ -match '\.(cmd|bat|exe)$' } | Select-Object -First 1
            if ($preferred) { Write-Output $preferred; exit 0 }
        } else {
            $cmd = Get-Command $tool -ErrorAction SilentlyContinue | Select-Object -First 1 -ExpandProperty Source
            if ($cmd) { Write-Output $cmd; exit 0 }
        }

        $drives = Get-PSDrive -PSProvider FileSystem | Select-Object -ExpandProperty Root
        foreach ($root in $drives) {
            $drive = $root.TrimEnd('\')
            $paths = @()
            switch ($tool) {
                "mysqldump" {
                    $paths += "$drive\xampp\mysql\bin\mysqldump.exe"
                    foreach ($b in @("$drive\laragon\bin\mysql", "$drive\wamp64\bin\mysql", "$drive\Program Files\MySQL", "$drive\Program Files\MariaDB")) {
                        if (Test-Path $b) {
                            Get-ChildItem $b -Directory -ErrorAction SilentlyContinue | Sort-Object Name -Descending | ForEach-Object {
                                $paths += Join-Path $_.FullName "bin\mysqldump.exe"
                            }
                        }
                    }
                }
                "mysql" {
                    $paths += "$drive\xampp\mysql\bin\mysql.exe"
                    foreach ($b in @("$drive\laragon\bin\mysql", "$drive\wamp64\bin\mysql", "$drive\Program Files\MySQL", "$drive\Program Files\MariaDB")) {
                        if (Test-Path $b) {
                            Get-ChildItem $b -Directory -ErrorAction SilentlyContinue | Sort-Object Name -Descending | ForEach-Object {
                                $paths += Join-Path $_.FullName "bin\mysql.exe"
                            }
                        }
                    }
                }
                "git" {
                    $paths += "$drive\Program Files\Git\cmd\git.exe", "$drive\Program Files (x86)\Git\cmd\git.exe", "$drive\laragon\bin\git\cmd\git.exe"
                }
                "composer" {
                    $paths += "$drive\ProgramData\ComposerSetup\bin\composer.bat", "$env:LOCALAPPDATA\ComposerSetup\bin\composer.bat", "$drive\laragon\bin\composer\composer.bat"
                }
                "npm" {
                    $paths += "$drive\Program Files\nodejs\npm.cmd"
                    if (Test-Path "$drive\laragon\bin\nodejs") {
                        Get-ChildItem "$drive\laragon\bin\nodejs" -Directory -ErrorAction SilentlyContinue | ForEach-Object {
                            $paths += Join-Path $_.FullName "npm.cmd"
                        }
                    }
                }
            }
            foreach ($p in $paths) {
                if (Test-Path $p) { Write-Output $p; exit 0 }
            }
        }
        exit 1
    }

    "detect-project" {
        $drives = Get-PSDrive -PSProvider FileSystem | Select-Object -ExpandProperty Root
        $subBases = @("xampp\htdocs", "laragon\www", "wamp64\www", "wamp\www", "inetpub\wwwroot", "www", "htdocs", "Laravel", "Projects", "projects", "Work", "work", "Dev", "dev", "")

        function Test-ProjectDir([string]$dir) {
            return ((Test-Path (Join-Path $dir "artisan")) -and (Test-Path (Join-Path $dir "composer.json")))
        }

        # Pass 1: <drive>\<common root>\System_qat
        foreach ($root in $drives) {
            $drive = $root.TrimEnd('\')
            foreach ($b in $subBases) {
                $base = if ($b -eq "") { $drive } else { Join-Path $drive $b }
                if (-not (Test-Path $base)) { continue }
                $direct = Join-Path $base "System_qat"
                if (Test-ProjectDir $direct) { Write-Output $direct; exit 0 }
            }
        }

        # Pass 2: one folder deeper, name contains "system" (e.g. C:\Laravel\System_qat\System_qat)
        foreach ($root in $drives) {
            $drive = $root.TrimEnd('\')
            foreach ($b in $subBases) {
                $base = if ($b -eq "") { continue } else { Join-Path $drive $b }
                if (-not (Test-Path $base)) { continue }
                foreach ($child in (Get-ChildItem -Path $base -Directory -ErrorAction SilentlyContinue | Where-Object { $_.Name -like "*ystem*" })) {
                    if (Test-ProjectDir $child.FullName) { Write-Output $child.FullName; exit 0 }
                }
            }
        }
        exit 1
    }

    "validate-and-backup-patch" {
        $projFull = Resolve-SafeFullPath $ProjectDir
        $patchFull = Resolve-SafeFullPath $PatchDir
        $replacedDir = Join-Path $BackupDir "replaced_files"
        New-Item -ItemType Directory -Path $replacedDir -Force | Out-Null

        $protectedRoots = @(".git", "storage", "vendor", "node_modules")
        $files = Get-ChildItem -Path $patchFull -Recurse -Force -ErrorAction Stop
        $backedUp = New-Object System.Collections.Generic.List[object]
        $patchFiles = New-Object System.Collections.Generic.List[string]

        foreach ($item in $files) {
            if ($item.Attributes -band [System.IO.FileAttributes]::ReparsePoint) {
                Write-Error "SECURITY_BLOCK: Symbolic link or junction detected in patch: $($item.FullName)"
                exit 41
            }
            if ($item.PSIsContainer) { continue }

            $rel = $item.FullName.Substring($patchFull.Length).TrimStart('\', '/')
            if ($rel -match '(^|[\\/])\.\.([\\/]|$)') {
                Write-Error "SECURITY_BLOCK: Path traversal detected: $rel"
                exit 42
            }

            $parts = $rel -split '[\\/]'
            $top = $parts[0].ToLowerInvariant()
            $fileName = $parts[-1].ToLowerInvariant()

            if ($protectedRoots -contains $top -or $fileName -eq ".env" -or $fileName -like ".env.*") {
                Write-Error "SECURITY_BLOCK: Patch attempts to modify protected path: $rel"
                exit 43
            }

            $destFull = Resolve-SafeFullPath (Join-Path $projFull $rel)
            if (-not $destFull.StartsWith($projFull + "\", [System.StringComparison]::OrdinalIgnoreCase)) {
                Write-Error "SECURITY_BLOCK: Destination escapes project directory: $rel"
                exit 44
            }

            $patchFiles.Add($rel)
            if (Test-Path $destFull) {
                $bkpPath = Join-Path $replacedDir $rel
                $bkpParent = Split-Path $bkpPath -Parent
                New-Item -ItemType Directory -Path $bkpParent -Force | Out-Null
                Copy-Item -LiteralPath $destFull -Destination $bkpPath -Force
                if (-not (Test-Path $bkpPath)) {
                    Write-Error "BACKUP_FAIL: Could not backup $rel"
                    exit 45
                }
                $hash = (Get-FileHash -LiteralPath $bkpPath -Algorithm SHA256).Hash
                $backedUp.Add([PSCustomObject]@{ path = $rel; existed = $true; sha256 = $hash })
            } else {
                $backedUp.Add([PSCustomObject]@{ path = $rel; existed = $false; sha256 = $null })
            }
        }

        if ($patchFiles.Count -eq 0) {
            Write-Error "EMPTY_PATCH: No files found inside patch folder."
            exit 46
        }

        $manifest = [PSCustomObject]@{
            created_at = (Get-Date).ToString("o")
            project_dir = $projFull
            patch_file_count = $patchFiles.Count
            files = $backedUp
        }
        $manifest | ConvertTo-Json -Depth 5 | Set-Content -Path (Join-Path $BackupDir "manifest.json") -Encoding UTF8
        Write-Output "VALIDATED_COUNT=$($patchFiles.Count)"
        exit 0
    }

    "rollback-files" {
        $manifestPath = Join-Path $BackupDir "manifest.json"
        $replacedDir = Join-Path $BackupDir "replaced_files"
        if (-not (Test-Path $manifestPath)) {
            Write-Error "No manifest.json found for rollback."
            exit 50
        }
        $manifest = Get-Content -Path $manifestPath -Raw -Encoding UTF8 | ConvertFrom-Json
        $projFull = Resolve-SafeFullPath $ProjectDir
        foreach ($entry in $manifest.files) {
            $dest = Join-Path $projFull $entry.path
            if ($entry.existed -eq $true) {
                $src = Join-Path $replacedDir $entry.path
                if (Test-Path $src) {
                    $parent = Split-Path $dest -Parent
                    New-Item -ItemType Directory -Path $parent -Force | Out-Null
                    Copy-Item -LiteralPath $src -Destination $dest -Force
                    Write-Output "RESTORED: $($entry.path)"
                }
            } else {
                if (Test-Path -LiteralPath $dest) {
                    Remove-Item -LiteralPath $dest -Force -ErrorAction SilentlyContinue
                    Write-Output "REMOVED_NEW: $($entry.path)"
                }
            }
        }
        exit 0
    }

    "ensure-mysql-service" {
        $listening = Get-NetTCPConnection -LocalPort $Port -State Listen -ErrorAction SilentlyContinue
        if ($listening) { Write-Output "MYSQL_LISTENING"; exit 0 }

        $svc = Get-Service -ErrorAction SilentlyContinue | Where-Object { $_.Name -match 'mysql|maria' -or $_.DisplayName -match 'MySQL|MariaDB' } | Select-Object -First 1
        if ($svc) {
            if ($svc.Status -ne 'Running') {
                Start-Service -Name $svc.Name -ErrorAction SilentlyContinue
                Start-Sleep -Seconds 3
            }
            $listening = Get-NetTCPConnection -LocalPort $Port -State Listen -ErrorAction SilentlyContinue
            if ($listening) { Write-Output "MYSQL_STARTED:$($svc.Name)"; exit 0 }
        }
        exit 1
    }

    "check-port-free" {
        $listening = Get-NetTCPConnection -LocalPort $Port -State Listen -ErrorAction SilentlyContinue
        if ($listening) {
            Write-Output "PORT_BUSY"
            exit 1
        }
        Write-Output "PORT_FREE"
        exit 0
    }

    "http-health-check" {
        try {
            $resp = Invoke-WebRequest -Uri $Url -UseBasicParsing -TimeoutSec 10
            if ($resp.StatusCode -ge 200 -and $resp.StatusCode -lt 400) {
                Write-Output "HTTP_OK:$($resp.StatusCode)"
                exit 0
            }
            Write-Error "HTTP_BAD_STATUS:$($resp.StatusCode)"
            exit 1
        } catch {
            Write-Error "HTTP_FAIL:$($_.Exception.Message)"
            exit 1
        }
    }
}
