<#
.SYNOPSIS
System_qat - Diagnostics Report Builder.

Collects environment, services, database status, disk space, storage, build assets,
last update results and recent errors. Redacts secrets before writing the report
(no APP_KEY, passwords, tokens, customer/accounting data from the database).
#>
param(
    [string]$ProjectDir = "",
    [string]$OutputDir = "",
    [switch]$NoOpen
)

$ErrorActionPreference = "Continue"
. (Join-Path $PSScriptRoot "common_lib.ps1")

function Protect-SecretText {
    param([string]$Text)
    if (-not $Text) { return "" }
    $t = $Text
    $t = $t -replace '(?i)(APP_KEY|APP_SECRET|DB_PASSWORD|DB_PASS|MAIL_PASSWORD|SYNC_TOKEN|PASSWORD|SECRET|API_KEY|ACCESS_TOKEN|AUTH_TOKEN|PRIVATE KEY)\s*[=:]\s*\S+', '$1=[REDACTED]'
    $t = $t -replace '(?i)(Authorization\s*:\s*)(Bearer\s+)?\S+', '$1[REDACTED]'
    $t = $t -replace '(?i)Bearer\s+[A-Za-z0-9._\-]+', 'Bearer [REDACTED]'
    $t = $t -replace '(?i)base64:[A-Za-z0-9+/=]+', 'base64:[REDACTED]'
    $t = $t -replace 'ghp_[A-Za-z0-9]+', '[REDACTED_GH_TOKEN]'
    $t = $t -replace 'github_pat_[A-Za-z0-9_]+', '[REDACTED_GH_TOKEN]'
    $t = $t -replace '(?i)(mysql:host=[^;\s]+;.*?password=)[^;\s]*', '$1[REDACTED]'
    return $t
}

function Read-SafeTail {
    param([string]$Path, [int]$MaxLines = 60)
    if (-not (Test-Path -LiteralPath $Path -PathType Leaf)) { return @() }
    try {
        $lines = @(Get-Content -LiteralPath $Path -Tail $MaxLines -ErrorAction SilentlyContinue)
        return @($lines | ForEach-Object { Protect-SecretText -Text $_ })
    } catch { return @("(could not read log)") }
}

try {
    $setupDir = Split-Path -Parent $PSScriptRoot
    $ProjectDir = Find-ProjectDir -Hint $ProjectDir -ScriptDir $PSScriptRoot
    if (-not $ProjectDir) { Write-Output "[FAILED] System_qat project folder was not found."; exit 1 }
    if (-not $OutputDir) { $OutputDir = Join-Path $ProjectDir "storage\diagnostics" }
    New-Item -ItemType Directory -Force -Path $OutputDir | Out-Null
    $stamp = Get-Date -Format "yyyyMMdd_HHmmss"
    $reportPath = Join-Path $OutputDir ("System_qat_Diagnostics_$stamp.txt")
    $phpExe = Get-ProjectPhpExe -ProjectDir $ProjectDir -SetupDir $setupDir
    $lines = New-Object System.Collections.Generic.List[string]
    function Add-Line([string]$s = "") { $lines.Add((Protect-SecretText -Text $s)) }

    Add-Line "System_qat Diagnostic Report"
    Add-Line "============================"
    Add-Line ("Generated at : " + (Get-Date).ToString("yyyy-MM-dd HH:mm:ss"))
    Add-Line ("Project dir  : " + $ProjectDir)
    Add-Line ""

    Add-Line "[System]"
    try { Add-Line ("OS           : " + ([System.Environment]::OSVersion.VersionString)) } catch { }
    try {
        $os = Get-CimInstance Win32_OperatingSystem -ErrorAction Stop
        Add-Line ("Windows      : " + $os.Caption + " | Version " + $os.Version + " | Build " + $os.BuildNumber)
        $freeRam = [math]::Round($os.FreePhysicalMemory / 1024, 1)
        $totalRam = [math]::Round($os.TotalVisibleMemorySize / 1024, 1)
        Add-Line ("Memory       : $freeRam MB free of $totalRam MB")
    } catch { }
    Add-Line ("PowerShell   : " + $PSVersionTable.PSVersion.ToString())
    Add-Line ""

    $verInfo = Get-ProjectVersionInfo -ProjectDir $ProjectDir
    Add-Line "[Application Version]"
    Add-Line ("Version      : " + $verInfo.version)
    Add-Line ("Build        : " + $verInfo.build)
    Add-Line ("Package ID   : " + $verInfo.package_id)
    Add-Line ("Source       : " + $verInfo.source)
    Add-Line ("Applied at   : " + $verInfo.applied_at)
    Add-Line ""

    Add-Line "[PHP]"
    if ($phpExe) {
        Add-Line ("PHP exe      : " + $phpExe)
        $pv = Invoke-External -FilePath $phpExe -ArgumentList @("-r", "echo PHP_VERSION;") -TimeoutSec 15
        Add-Line ("PHP version  : " + $pv.StdOut.Trim())
        $pm = Invoke-External -FilePath $phpExe -ArgumentList @("-m") -TimeoutSec 15
        $mods = @($pm.StdOut -split "`r?`n" | ForEach-Object { $_.Trim() } | Where-Object { $_ })
        $required = @("pdo_mysql", "mbstring", "openssl", "tokenizer", "xml", "ctype", "json", "bcmath", "fileinfo", "curl", "zip")
        $missing = @($required | Where-Object { $mods -notcontains $_ })
        Add-Line ("Required extensions missing : " + $(if ($missing.Count -eq 0) { "none" } else { $missing -join ", " }))
    } else {
        Add-Line "PHP 8.2+ was not found."
    }
    Add-Line ""

    Add-Line "[Database]"
    $dbHost = Read-EnvValue -ProjectDir $ProjectDir -Key "DB_HOST" -Default "127.0.0.1"
    $dbPort = Read-EnvValue -ProjectDir $ProjectDir -Key "DB_PORT" -Default "3306"
    Add-Line ("DB target    : $dbHost`:$dbPort (credentials hidden)")
    $dbPortNum = 3306; [void][int]::TryParse($dbPort, [ref]$dbPortNum)
    Add-Line ("DB port open : " + $(if (Test-TcpPort -Port $dbPortNum -ComputerName $dbHost) { "yes" } else { "no" }))
    if ($phpExe) {
        $helper = Join-Path $PSScriptRoot "db_helper.php"
        $dbi = Invoke-External -FilePath $phpExe -ArgumentList @($helper, "db-info", $ProjectDir) -WorkingDirectory $ProjectDir -TimeoutSec 20
        if ($dbi.ExitCode -eq 0) {
            foreach ($l in ($dbi.StdOut -split "`r?`n")) { if ($l.Trim()) { Add-Line ("  " + (Protect-SecretText -Text $l.Trim())) } }
        } else {
            Add-Line ("  DB connection failed: " + (Protect-SecretText -Text (($dbi.StdOut + " " + $dbi.StdErr).Trim())))
        }
    }
    try {
        foreach ($svc in @(Get-Service -ErrorAction SilentlyContinue | Where-Object { $_.Name -match 'mysql|maria' })) {
            Add-Line ("Service      : " + $svc.Name + " = " + $svc.Status)
        }
    } catch { }
    Add-Line ""

    Add-Line "[Services / Launcher]"
    $appPort = 8000
    $rtCfg = Read-LauncherEnv -ProjectDir $ProjectDir
    if ($rtCfg.ContainsKey("APP_PORT") -and $rtCfg["APP_PORT"]) { [void][int]::TryParse($rtCfg["APP_PORT"], [ref]$appPort) }
    $procs = @(Get-ProjectProcesses -ProjectDir $ProjectDir)
    Add-Line ("Project PHP processes : " + $procs.Count)
    foreach ($p in $procs) { Add-Line ("  PID $($p.ProcessId) : " + (Protect-SecretText -Text $p.CommandLine)) }
    Add-Line ("App port $appPort open : " + $(if (Test-TcpPort -Port $appPort) { "yes" } else { "no" }))
    Add-Line ""

    Add-Line "[Disk & Storage]"
    try {
        $free = Get-FreeSpaceBytes -Path $ProjectDir
        Add-Line ("Project drive free : " + [math]::Round($free / 1GB, 2) + " GB")
    } catch { }
    foreach ($d in @("storage\logs", "storage\framework\cache\data", "storage\framework\sessions", "storage\framework\views", "storage\app\private", "storage\backups", "bootstrap\cache")) {
        $full = Join-Path $ProjectDir $d
        $w = Test-WritableDirectory -Path $full
        $exists = Test-Path -LiteralPath $full
        Add-Line ("  $d : exists=$exists writable=$w")
    }
    Add-Line ""

    Add-Line "[Core Files & Build]"
    foreach ($f in @("artisan", "composer.json", "composer.lock", ".env", ".env.example", "vendor\autoload.php", "public\build\manifest.json", "VERSION", "storage\app\system_version.json", "setup\helpers\update_engine.ps1", "setup\helpers\backup_manager.ps1")) {
        Add-Line ("  " + $f + " : " + $(if (Test-Path -LiteralPath (Join-Path $ProjectDir $f)) { "OK" } else { "MISSING" }))
    }
    $bmPath = Join-Path $ProjectDir "public\build\manifest.json"
    if (Test-Path -LiteralPath $bmPath) {
        try {
            $bm = Read-JsonFile -Path $bmPath
            $entryCount = 0
            $missingAssets = 0
            $refs = New-Object System.Collections.Generic.HashSet[string]
            foreach ($prop in $bm.PSObject.Properties) {
                $entryCount++
                $v = $prop.Value
                if ($v.PSObject.Properties.Name -contains "file" -and $v.file) { [void]$refs.Add([string]$v.file) }
                if ($v.PSObject.Properties.Name -contains "css") { foreach ($c in @($v.css)) { if ($c) { [void]$refs.Add([string]$c) } } }
                if ($v.PSObject.Properties.Name -contains "assets") { foreach ($a in @($v.assets)) { if ($a) { [void]$refs.Add([string]$a) } } }
            }
            foreach ($r in $refs) {
                $ap = Join-Path $ProjectDir ("public\build\" + ($r -replace "/", "\"))
                if (-not (Test-Path -LiteralPath $ap)) { $missingAssets++ }
            }
            Add-Line ("  Vite manifest entries : $entryCount | missing referenced files : $missingAssets")
        } catch { Add-Line "  Vite manifest unreadable." }
    } else {
        Add-Line "  public\build\manifest.json is MISSING."
    }
    Add-Line ""

    Add-Line "[Latest Updates]"
    $histPath = Join-Path $ProjectDir "storage\app\update_history.jsonl"
    if (Test-Path -LiteralPath $histPath) {
        foreach ($l in (Get-Content -LiteralPath $histPath -Tail 8)) { Add-Line ("  " + (Protect-SecretText -Text $l)) }
    } else { Add-Line "  No update history yet." }
    $updLogDir = Join-Path $ProjectDir "storage\logs\updates"
    if (Test-Path -LiteralPath $updLogDir) {
        foreach ($lf in (Get-ChildItem -LiteralPath $updLogDir -Filter "*.log" -File | Sort-Object LastWriteTime -Descending | Select-Object -First 3)) {
            Add-Line ("  Log: " + $lf.Name)
        }
    }
    Add-Line ""

    Add-Line "[Recent Errors (redacted)]"
    $logFiles = @(
        (Join-Path $ProjectDir "storage\logs\launcher.log"),
        (Join-Path $ProjectDir "storage\logs\server.err.log"),
        (Join-Path $ProjectDir "storage\logs\github_update.log"),
        (Join-Path $ProjectDir "storage\logs\laravel.log"),
        (Join-Path $ProjectDir "setup\install_log.txt"),
        (Join-Path $ProjectDir "patch_update_log.txt")
    )
    $foundLog = $false
    foreach ($lf in $logFiles) {
        if (-not (Test-Path -LiteralPath $lf)) { continue }
        $foundLog = $true
        Add-Line ("--- " + (Split-Path -Leaf $lf) + " (tail) ---")
        foreach ($l in (Read-SafeTail -Path $lf -MaxLines 40)) { Add-Line ("  " + $l) }
    }
    if (-not $foundLog) { Add-Line "  No log files found." }

    Write-Utf8NoBom -Path $reportPath -Content (($lines -join "`r`n") + "`r`n")
    Write-Output "DIAGNOSTIC_REPORT=$reportPath"
    Write-Output "REPORT_LINES=$($lines.Count)"
    if (-not $NoOpen) { try { Start-Process notepad.exe -ArgumentList @("`"$reportPath`"") | Out-Null } catch { } }
    exit 0
} catch {
    Write-Output ("[FAILED] Diagnostics failed: " + $_.Exception.Message)
    exit 1
}
