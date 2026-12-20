<#
.SYNOPSIS
System_qat - Windows Installation & Runtime Helper (install_helper.ps1)

Used by:
- setup\0_install_and_run.bat   (first-time machine setup)
- setup\System_qat_Launcher.bat (fast daily start, no prompts)

Actions:
  ensure-xampp          Find XAMPP, or install it silently from setup\installers\*.exe (or download).
  prepare-php           Create/enable php.ini and the required extensions.
  ensure-composer       Find Composer, or install composer.phar + composer.bat.
  ensure-node           Find Node/NPM, or install it (winget, then MSI).
  start-xampp-mysql     Start the MySQL server on port 3306.
  install-worker-tasks  Create queue worker + scheduler scheduled tasks.
  create-shortcut       Create a Desktop shortcut that opens the launcher.
  write-runtime         Write storage\app\runtime\launcher.env + start-server.vbs.
  write-version         Write storage\app\system_version.json.
  preflight             Report SERVER=UP|BUSY|DOWN and MYSQL=UP|DOWN.
  pick-port             First free port starting at -Port.
  start-server          Start php artisan serve in a hidden window.
  wait-http             Wait until the app answers with HTTP 2xx/3xx.
  php-lint              php -l on every .php file of a patch folder.
  apply-deletions       Delete files listed in a patch manifest (patch_deleted.txt).
#>

param(
    [Parameter(Mandatory = $true)][string]$Action,
    [string]$ProjectDir = "",
    [string]$XamppDir = "",
    [string]$TargetDir = "",
    [string]$InstallerDir = "",
    [string]$PhpExe = "",
    [string]$LauncherPath = "",
    [string]$Url = "http://127.0.0.1:8000",
    [string]$ListFile = "",
    [string]$BackupDir = "",
    [string]$PatchDir = "",
    [string]$Version = "0.0.0",
    [string]$Build = "",
    [string]$PackageId = "",
    [string]$DbVersion = "",
    [string]$SourceRef = "",
    [int]$Port = 8000,
    [int]$TimeoutSec = 20,
    [switch]$AutoDownload
)

$ErrorActionPreference = "Stop"

# Candidate versions used only when the machine has no Node.js and winget is absent.
$NodeMsiUrl = "https://nodejs.org/dist/v22.12.0/node-v22.12.0-x64.msi"
$XamppUrl = "https://sourceforge.net/projects/xampp/files/XAMPP%20Windows/8.2.12/xampp-windows-x64-8.2.12-0-VS16-installer.exe/download"

function Test-PortOpen {
    param([int]$PortNumber, [string]$ComputerName = "127.0.0.1")
    $client = New-Object System.Net.Sockets.TcpClient
    try {
        $iar = $client.BeginConnect($ComputerName, $PortNumber, $null, $null)
        if (-not $iar.AsyncWaitHandle.WaitOne(600)) { return $false }
        $client.EndConnect($iar)
        return $true
    } catch {
        return $false
    } finally {
        $client.Close()
    }
}

function Get-XamppDir {
    param([string]$Hint = "")
    $candidates = New-Object System.Collections.Generic.List[string]
    if ($Hint) { $candidates.Add($Hint) }
    if ($env:XAMPP_HOME) { $candidates.Add($env:XAMPP_HOME) }
    foreach ($root in (Get-PSDrive -PSProvider FileSystem | Select-Object -ExpandProperty Root)) {
        $candidates.Add((Join-Path $root.TrimEnd('\') "xampp"))
    }
    foreach ($c in $candidates) {
        if (-not $c) { continue }
        if ((Test-Path (Join-Path $c "php\php.exe")) -and (Test-Path (Join-Path $c "mysql\bin\mysqld.exe"))) {
            return (Resolve-Path $c).Path
        }
    }
    return $null
}

function Invoke-Download {
    param([string]$UrlToGet, [string]$OutFile)
    $old = [Net.ServicePointManager]::SecurityProtocol
    try {
        [Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12
        Invoke-WebRequest -Uri $UrlToGet -OutFile $OutFile -UseBasicParsing -TimeoutSec 1800
    } finally {
        [Net.ServicePointManager]::SecurityProtocol = $old
    }
}

function Read-EnvValue {
    param([string]$ProjectPath, [string]$Key, [string]$Default = "")
    $envPath = Join-Path $ProjectPath ".env"
    if (-not (Test-Path $envPath)) { return $Default }
    foreach ($line in (Get-Content $envPath)) {
        $t = $line.Trim()
        if ($t -eq "" -or $t.StartsWith("#")) { continue }
        $pos = $t.IndexOf("=")
        if ($pos -lt 1) { continue }
        if ($t.Substring(0, $pos).Trim() -eq $Key) {
            $v = $t.Substring($pos + 1).Trim().Trim('"')
            if ($v -eq "") { return $Default }
            return $v
        }
    }
    return $Default
}

function Write-Utf8NoBom {
    param([string]$Path, [string]$Content)
    $enc = New-Object System.Text.UTF8Encoding($false)
    [System.IO.File]::WriteAllText($Path, $Content, $enc)
}

switch ($Action) {

    "detect-xampp" {
        $found = Get-XamppDir $XamppDir
        if ($found) { Write-Output "XAMPP_DIR=$found"; exit 0 }
        exit 1
    }

    "ensure-xampp" {
        $found = Get-XamppDir $XamppDir
        if ($found) { Write-Output "XAMPP_DIR=$found"; exit 0 }

        $dir = $InstallerDir
        if (-not $dir) { $dir = Join-Path (Split-Path -Parent $PSScriptRoot) "installers" }

        $exe = $null
        if (Test-Path $dir) {
            $exe = Get-ChildItem -Path $dir -Filter "xampp*.exe" -File -ErrorAction SilentlyContinue |
                Sort-Object Name -Descending | Select-Object -First 1
        }
        if (-not $exe -and $AutoDownload) {
            $tmp = Join-Path $env:TEMP "xampp-installer.exe"
            try {
                Invoke-Download $XamppUrl $tmp
                $exe = Get-Item $tmp
            } catch {
                Write-Output "DOWNLOAD_FAILED=$($_.Exception.Message)"
            }
        }
        if (-not $exe) {
            Write-Output "XAMPP_INSTALLER_MISSING"
            Write-Output "Put the XAMPP installer (.exe) in: $dir"
            Write-Output "Download: https://www.apachefriends.org/download.html"
            exit 3
        }

        $target = $TargetDir
        if (-not $target) { $target = "C:\xampp" }
        Write-Output "INSTALLING_XAMPP=$($exe.FullName)"
        $proc = Start-Process -FilePath $exe.FullName `
            -ArgumentList @("--mode", "unattended", "--unattendedmodeui", "none", "--prefix", $target) `
            -Wait -PassThru
        if ($proc.ExitCode -ne 0) {
            Write-Output "XAMPP_INSTALL_FAILED=exit $($proc.ExitCode)"
            exit 4
        }
        $found = Get-XamppDir $target
        if (-not $found) { Write-Output "XAMPP_INSTALL_FAILED=not found after install"; exit 5 }
        foreach ($sub in @("mysql\data", "tmp")) {
            $subPath = Join-Path $found $sub
            if (Test-Path -LiteralPath $subPath) {
                & icacls $subPath /grant "*S-1-5-32-545:(OI)(CI)M" /T /C /Q 2>&1 | Out-Null
            }
        }
        Write-Output "XAMPP_DIR=$found"
        exit 0
    }

    "prepare-php" {
        if (-not $PhpExe -or -not (Test-Path $PhpExe)) { Write-Output "PHP_MISSING"; exit 2 }
        $phpRoot = Split-Path $PhpExe -Parent
        $ini = Join-Path $phpRoot "php.ini"
        if (-not (Test-Path $ini)) {
            $dev = Join-Path $phpRoot "php.ini-development"
            if (Test-Path $dev) { Copy-Item $dev $ini -Force }
        }
        if (-not (Test-Path $ini)) { Write-Output "PHP_INI_MISSING"; exit 3 }

        if (-not (Test-Path ($ini + ".sq_backup"))) { Copy-Item $ini ($ini + ".sq_backup") -Force }

        # Native commands can write warnings to stderr (for example "Module already loaded").
        # Do not let Windows PowerShell treat stderr as a terminating error.
        $oldEap = $ErrorActionPreference
        $ErrorActionPreference = "Continue"
        try {
            $modOut = & $PhpExe -m 2>$null
        } finally {
            $ErrorActionPreference = $oldEap
        }
        $loaded = @()
        foreach ($m in @($modOut)) {
            $mv = ("$m").Trim().ToLowerInvariant()
            if ($mv -and $mv -notmatch '^\[' -and $mv -notmatch 'warning') { $loaded += $mv }
        }

        $needed = @("pdo_mysql", "mysqli", "mbstring", "openssl", "curl", "zip", "gd",
            "tokenizer", "xml", "ctype", "json", "bcmath", "fileinfo", "exif")
        $extDir = Join-Path $phpRoot "ext"
        $lines = @(Get-Content -Path $ini)
        $changed = $false
        $enabledNow = @()

        # Only add/enable an extension when PHP does not already provide it.
        foreach ($ext in $needed) {
            if ($loaded -contains $ext.ToLowerInvariant()) { continue }
            $activePattern = '^\s*extension\s*=\s*"?(php_)?' + [regex]::Escape($ext) + '(\.dll)?"?\s*(;.*)?$'
            $hasActive = $false
            for ($i = 0; $i -lt $lines.Count; $i++) {
                if ($lines[$i] -match $activePattern) { $hasActive = $true; break }
            }
            if ($hasActive) { continue }
            $dll = Join-Path $extDir ("php_" + $ext + ".dll")
            if (-not (Test-Path -LiteralPath $dll)) { continue }

            # Prefer a real commented directive (;extension=gd), never the documentation example (;   extension=...).
            $commentPattern = '^\s*;\s?extension\s*=\s*"?(php_)?' + [regex]::Escape($ext) + '(\.dll)?"?\s*(;.*)?$'
            $placed = $false
            for ($i = 0; $i -lt $lines.Count; $i++) {
                if ($lines[$i] -match $commentPattern) {
                    $lines[$i] = "extension=$ext"
                    $placed = $true
                    $changed = $true
                    break
                }
            }
            if (-not $placed) {
                $lines += "extension=$ext"
                $changed = $true
            }
            $enabledNow += $ext
            $loaded += $ext.ToLowerInvariant()
        }
        if (-not ($lines -match '^\s*extension_dir\s*=')) {
            $lines += 'extension_dir="' + $extDir + '"'
            $changed = $true
        }
        if ($changed) { [System.IO.File]::WriteAllLines($ini, $lines) }

        $oldEap = $ErrorActionPreference
        $ErrorActionPreference = "Continue"
        try {
            $modOut2 = & $PhpExe -m 2>$null
        } finally {
            $ErrorActionPreference = $oldEap
        }
        $mods = @()
        foreach ($m in @($modOut2)) {
            $mv = ("$m").Trim()
            if ($mv -and $mv -notmatch '^\[' -and $mv -notmatch 'Warning') { $mods += $mv }
        }
        $missing = @()
        foreach ($ext in @("pdo_mysql", "mbstring", "openssl", "tokenizer", "xml", "ctype", "bcmath", "fileinfo", "curl", "zip", "gd")) {
            if (-not ($mods -match ("^" + [regex]::Escape($ext) + "$"))) { $missing += $ext }
        }
        if ($missing.Count -gt 0) {
            Write-Output ("MISSING_EXTENSIONS=" + ($missing -join ","))
            exit 4
        }
        if ($enabledNow.Count -gt 0) { Write-Output ("EXTENSIONS_ENABLED=" + ($enabledNow -join ",")) }
        Write-Output "PHP_READY=$PhpExe"
        exit 0
    }

    "ensure-composer" {
        $c = Get-Command composer -ErrorAction SilentlyContinue | Select-Object -First 1 -ExpandProperty Source
        if ($c) { Write-Output "COMPOSER_EXE=$c"; exit 0 }
        foreach ($p in @("$env:ProgramData\ComposerSetup\bin\composer.bat",
                "$env:LOCALAPPDATA\ComposerSetup\bin\composer.bat",
                "$env:ProgramData\System_qat\bin\composer.bat")) {
            if (Test-Path $p) { Write-Output "COMPOSER_EXE=$p"; exit 0 }
        }
        if (-not $PhpExe -or -not (Test-Path $PhpExe)) { Write-Output "COMPOSER_NO_PHP"; exit 2 }

        $bin = Join-Path $env:ProgramData "System_qat\bin"
        New-Item -ItemType Directory -Force -Path $bin | Out-Null
        $phar = Join-Path $bin "composer.phar"
        try {
            Invoke-Download "https://getcomposer.org/download/latest-stable/composer.phar" $phar
        } catch {
            Write-Output "COMPOSER_DOWNLOAD_FAILED=$($_.Exception.Message)"
            exit 3
        }
        $bat = Join-Path $bin "composer.bat"
        $content = "@echo off`r`n`"$PhpExe`" `"$phar`" %*`r`n"
        Set-Content -Path $bat -Value $content -Encoding ASCII
        & $PhpExe $phar --version | Out-Null
        if ($LASTEXITCODE -ne 0) { Write-Output "COMPOSER_BROKEN"; exit 4 }
        Write-Output "COMPOSER_EXE=$bat"
        exit 0
    }

    "ensure-node" {
        $npm = Get-Command npm -ErrorAction SilentlyContinue | Select-Object -First 1 -ExpandProperty Source
        if ($npm) { Write-Output "NPM_EXE=$npm"; exit 0 }
        foreach ($p in @("C:\Program Files\nodejs\npm.cmd", "C:\Program Files (x86)\nodejs\npm.cmd")) {
            if (Test-Path $p) { Write-Output "NPM_EXE=$p"; exit 0 }
        }

        if (Get-Command winget -ErrorAction SilentlyContinue) {
            try {
                Start-Process -FilePath "winget" -Wait -WindowStyle Hidden -ArgumentList @(
                    "install", "--id", "OpenJS.NodeJS.LTS", "-e", "--silent",
                    "--accept-package-agreements", "--accept-source-agreements", "--disable-interactivity"
                ) | Out-Null
            } catch {}
        }
        $npm = Get-Command npm -ErrorAction SilentlyContinue | Select-Object -First 1 -ExpandProperty Source
        if (-not $npm -and (Test-Path "C:\Program Files\nodejs\npm.cmd")) { $npm = "C:\Program Files\nodejs\npm.cmd" }
        if ($npm) { Write-Output "NPM_EXE=$npm"; exit 0 }

        $msi = Join-Path $env:TEMP "node-installer.msi"
        try {
            Invoke-Download $NodeMsiUrl $msi
            Start-Process -FilePath "msiexec.exe" -Wait -ArgumentList @("/i", "`"$msi`"", "/qn", "/norestart") | Out-Null
        } catch {
            Write-Output "NODE_DOWNLOAD_FAILED=$($_.Exception.Message)"
            exit 3
        }
        if (Test-Path "C:\Program Files\nodejs\npm.cmd") {
            Write-Output "NPM_EXE=C:\Program Files\nodejs\npm.cmd"
            exit 0
        }
        Write-Output "NODE_INSTALL_FAILED"
        exit 4
    }

    "start-xampp-mysql" {
        if (Test-PortOpen 3306) { Write-Output "MYSQL=UP"; exit 0 }

        $svc = Get-Service -ErrorAction SilentlyContinue |
            Where-Object { $_.Name -match '^(mysql|mariadb)' -or $_.DisplayName -match 'MySQL|MariaDB' } |
            Select-Object -First 1
        if ($svc -and $svc.Status -ne 'Running') {
            try {
                Start-Service -Name $svc.Name -ErrorAction SilentlyContinue
                for ($i = 0; $i -lt 20; $i++) {
                    Start-Sleep -Milliseconds 500
                    if (Test-PortOpen 3306) { Write-Output "MYSQL=UP"; exit 0 }
                }
            } catch {}
        }

        # If a mysqld process already exists (for example a hidden instance from an earlier
        # run that is still starting up), never launch a second copy: it would fail to open
        # ibdata1 and could look like data corruption. Wait for the existing one instead.
        $existing = @()
        try {
            $existing = @(Get-CimInstance Win32_Process -Filter "Name='mysqld.exe'" -ErrorAction SilentlyContinue)
        } catch { }
        if ($existing.Count -gt 0) {
            for ($i = 0; $i -lt 60; $i++) {
                if (Test-PortOpen 3306) { Write-Output "MYSQL=UP"; exit 0 }
                Start-Sleep -Milliseconds 500
            }
            Write-Output "MYSQL=DOWN"
            Write-Output "MYSQL_ALREADY_RUNNING_BUT_NOT_LISTENING"
            exit 1
        }

        $dir = Get-XamppDir $XamppDir
        if (-not $dir) { Write-Output "MYSQL=DOWN"; Write-Output "XAMPP_NOT_FOUND"; exit 1 }
        $mysqld = Join-Path $dir "mysql\bin\mysqld.exe"
        $ini = Join-Path $dir "mysql\bin\my.ini"
        $dataDir = Join-Path $dir "mysql\data"
        if (Test-Path -LiteralPath $dataDir) {
            & icacls $dataDir /grant "*S-1-5-32-545:(OI)(CI)M" /T /C /Q 2>&1 | Out-Null
        }
        $workDir = if (Test-Path -LiteralPath $dataDir) { $dataDir } else { $dir }
        if (Test-Path $mysqld) {
            if (Test-Path $ini) {
                Start-Process -FilePath $mysqld -WorkingDirectory $workDir -ArgumentList @("--defaults-file=`"$ini`"", "--standalone") -WindowStyle Hidden
            } else {
                Start-Process -FilePath $mysqld -WorkingDirectory $workDir -ArgumentList @("--standalone") -WindowStyle Hidden
            }
        }
        for ($i = 0; $i -lt 80; $i++) {
            Start-Sleep -Milliseconds 500
            if (Test-PortOpen 3306) { Write-Output "MYSQL=UP"; exit 0 }
        }
        Write-Output "MYSQL=DOWN"
        exit 1
    }

    "install-worker-tasks" {
        if (-not $ProjectDir -or -not (Test-Path (Join-Path $ProjectDir "artisan"))) { Write-Output "PROJECT_INVALID"; exit 2 }
        if (-not $PhpExe -or -not (Test-Path $PhpExe)) { Write-Output "PHP_MISSING"; exit 2 }

        $workerDir = Join-Path $ProjectDir "storage\app\worker"
        New-Item -ItemType Directory -Force -Path $workerDir | Out-Null

        $dbHost = Read-EnvValue $ProjectDir "DB_HOST" "127.0.0.1"
        $dbPort = Read-EnvValue $ProjectDir "DB_PORT" "3306"
        $logPath = Join-Path $ProjectDir "storage\logs\worker.log"

        $startBat = @"
@echo off
setlocal
REM Single instance: exit if a queue worker is already running.
powershell -NoProfile -Command "if((Get-CimInstance Win32_Process -Filter \"Name='php.exe'\" | Where-Object { `$_.CommandLine -like '*queue:work*' })){exit 1}else{exit 0}"
if errorlevel 1 exit /b 0
cd /d "$ProjectDir"
:wait_mysql
"$PhpExe" -r "exit(@fsockopen('$dbHost', $dbPort) ? 0 : 1);" >nul 2>&1
if errorlevel 1 (
    ping -n 5 127.0.0.1 >nul
    goto wait_mysql
)
:loop
echo [%date% %time%] starting queue worker >> "$logPath"
"$PhpExe" artisan queue:work --queue=backups,default --tries=1 --timeout=3600 --max-time=86400 >> "$logPath" 2>&1
echo [%date% %time%] worker stopped, restarting in 5s >> "$logPath"
ping -n 6 127.0.0.1 >nul
goto loop
"@
        Write-Utf8NoBom (Join-Path $workerDir "start-worker.bat") ($startBat -replace "`n", "`r`n")

        $vbs = @"
Set FSO = CreateObject("Scripting.FileSystemObject")
Set WshShell = CreateObject("WScript.Shell")
scriptDir = FSO.GetParentFolderName(WScript.ScriptFullName)
WshShell.Run "cmd /c """ & scriptDir & "\start-worker.bat""", 0, False
"@
        Write-Utf8NoBom (Join-Path $workerDir "start-hidden.vbs") ($vbs -replace "`n", "`r`n")

        $sched = @"
@echo off
cd /d "$ProjectDir"
"$PhpExe" artisan schedule:run
"@
        Write-Utf8NoBom (Join-Path $workerDir "run-scheduler.bat") ($sched -replace "`n", "`r`n")

        & schtasks.exe /delete /tn "LaravelQueueWorker_ERP_Q" /f 2>&1 | Out-Null
        & schtasks.exe /delete /tn "LaravelScheduler_ERP_Q" /f 2>&1 | Out-Null

        $workerVbs = Join-Path $workerDir 'start-hidden.vbs'
        $workerTr = 'wscript.exe "' + $workerVbs + '"'
        & schtasks.exe /create /tn "LaravelQueueWorker_ERP_Q" /tr $workerTr /sc onstart /delay 0001:00 /ru SYSTEM /rl HIGHEST /f 2>&1 | Out-Null
        if ($LASTEXITCODE -ne 0) { Write-Output "WORKER_TASK_FAILED"; exit 4 }

        $schedulerBat = Join-Path $workerDir 'run-scheduler.bat'
        $schedulerTr = '"' + $schedulerBat + '"'
        & schtasks.exe /create /tn "LaravelScheduler_ERP_Q" /tr $schedulerTr /sc minute /mo 1 /ru SYSTEM /rl HIGHEST /f 2>&1 | Out-Null
        if ($LASTEXITCODE -ne 0) { Write-Output "SCHEDULER_TASK_FAILED"; exit 5 }

        & schtasks.exe /run /tn "LaravelQueueWorker_ERP_Q" 2>&1 | Out-Null
        Write-Output "WORKER_TASKS_OK"
        exit 0
    }

    "create-shortcut" {
        if (-not $LauncherPath -or -not (Test-Path $LauncherPath)) { Write-Output "LAUNCHER_MISSING"; exit 2 }
        # Prefer Public Desktop so the shortcut is visible even when the installer elevated to a different admin account.
        $desktop = [Environment]::GetFolderPath("CommonDesktopDirectory")
        if (-not $desktop -or -not (Test-Path -LiteralPath $desktop)) {
            $desktop = [Environment]::GetFolderPath("Desktop")
        }
        $lnk = Join-Path $desktop "System_qat.lnk"
        $ws = New-Object -ComObject WScript.Shell
        $sc = $ws.CreateShortcut($lnk)
        $sc.TargetPath = $LauncherPath
        if ($ProjectDir) { $sc.WorkingDirectory = $ProjectDir }
        $sc.WindowStyle = 7
        $sc.Description = "System_qat"
        $icon = Join-Path $ProjectDir "public\favicon.ico"
        if (Test-Path $icon) { $sc.IconLocation = "$icon,0" }
        $sc.Save()
        if (-not (Test-Path $lnk)) { Write-Output "SHORTCUT_FAILED"; exit 3 }
        Write-Output "SHORTCUT=$lnk"
        exit 0
    }

    "write-runtime" {
        if (-not $ProjectDir -or -not (Test-Path (Join-Path $ProjectDir "artisan"))) { Write-Output "PROJECT_INVALID"; exit 2 }
        $rtDir = Join-Path $ProjectDir "storage\app\runtime"
        New-Item -ItemType Directory -Force -Path $rtDir | Out-Null

        $xampp = Get-XamppDir $XamppDir
        $lines = @(
            "PROJECT_DIR=$ProjectDir",
            "PHP_EXE=$PhpExe",
            "APP_PORT=$Port",
            "XAMPP_DIR=$xampp"
        )
        Write-Utf8NoBom (Join-Path $rtDir "launcher.env") (($lines -join "`r`n") + "`r`n")

        # Laravel's server.php uses getcwd() as the public folder, so PHP must run with the
        # public folder as the working directory (and -t . as the document root).
        # php -S starts in about 0.7s; artisan serve needs about 4s on Windows.
        $vbs = @"
Set fso = CreateObject("Scripting.FileSystemObject")
Set sh = CreateObject("WScript.Shell")
proj = "$ProjectDir"
pub = proj & "\public"
router = proj & "\vendor\laravel\framework\src\Illuminate\Foundation\resources\server.php"
If fso.FileExists(router) Then
    sh.Run "cmd /c cd /d """ & pub & """ && ""$PhpExe"" -S 127.0.0.1:$Port -t . """ & router & """", 0, False
Else
    sh.Run "cmd /c cd /d """ & proj & """ && ""$PhpExe"" artisan serve --host=127.0.0.1 --port=$Port", 0, False
End If
"@
        Write-Utf8NoBom (Join-Path $rtDir "start-server.vbs") ($vbs -replace "`n", "`r`n")
        Write-Output "RUNTIME_WRITTEN=$rtDir"
        exit 0
    }

    "write-version" {
        if (-not $ProjectDir -or -not (Test-Path (Join-Path $ProjectDir "artisan"))) { Write-Output "PROJECT_INVALID"; exit 2 }
        $dir = Join-Path $ProjectDir "storage\app"
        New-Item -ItemType Directory -Force -Path $dir | Out-Null
        $obj = [PSCustomObject]@{
            product    = "System_qat"
            version    = $Version
            build      = $Build
            package_id = $PackageId
            source     = $SourceRef
            db_version = $DbVersion
            applied_at = (Get-Date).ToString("o")
        }
        $json = $obj | ConvertTo-Json
        Write-Utf8NoBom (Join-Path $dir "system_version.json") $json
        Write-Output "VERSION_FILE=$Version"
        exit 0
    }

    "preflight" {
        $mysqlState = "DOWN"
        if (Test-PortOpen 3306) { $mysqlState = "UP" }

        $serverState = "DOWN"
        if (Test-PortOpen $Port) {
            $serverState = "BUSY"
            try {
                $resp = Invoke-WebRequest -Uri $Url -UseBasicParsing -TimeoutSec 4 -ErrorAction Stop
                if ($resp.StatusCode -ge 200) { $serverState = "UP" }
            } catch {
                # Any HTTP answer (even 302/403/503) means our server owns the port.
                if ($_.Exception.Response) { $serverState = "UP" }
            }
        }
        Write-Output "SERVER=$serverState"
        Write-Output "MYSQL=$mysqlState"
        exit 0
    }

    "pick-port" {
        for ($p = $Port; $p -lt ($Port + 20); $p++) {
            if (-not (Test-PortOpen $p)) { Write-Output "PORT=$p"; exit 0 }
        }
        Write-Output "PORT=$Port"
        exit 1
    }

    "start-server" {
        $vbs = Join-Path $ProjectDir "storage\app\runtime\start-server.vbs"
        if (Test-Path $vbs) {
            Start-Process -FilePath "wscript.exe" -ArgumentList @("`"$vbs`"") -WindowStyle Hidden
        } elseif ($PhpExe -and (Test-Path $PhpExe)) {
            $router = Join-Path $ProjectDir "vendor\laravel\framework\src\Illuminate\Foundation\resources\server.php"
            $publicDir = Join-Path $ProjectDir "public"
            $serveCmd = if (Test-Path $router) {
                "cd /d `"$publicDir`" && `"$PhpExe`" -S 127.0.0.1:$Port -t . `"$router`""
            } else {
                "cd /d `"$ProjectDir`" && `"$PhpExe`" `"$ProjectDir\artisan`" serve --host=127.0.0.1 --port=$Port"
            }
            Start-Process -FilePath "cmd.exe" -WindowStyle Hidden -ArgumentList @("/c", $serveCmd)
        } else {
            Write-Output "SERVER_START_FAILED"
            exit 2
        }
        Write-Output "SERVER_STARTED"
        exit 0
    }

    "wait-http" {
        $sw = [System.Diagnostics.Stopwatch]::StartNew()
        while ($sw.Elapsed.TotalSeconds -lt $TimeoutSec) {
            try {
                $resp = Invoke-WebRequest -Uri $Url -UseBasicParsing -TimeoutSec 3 -ErrorAction Stop
                if ($resp.StatusCode -ge 200 -and $resp.StatusCode -lt 400) {
                    Write-Output "READY_MS=$([int]$sw.Elapsed.TotalMilliseconds)"
                    exit 0
                }
            } catch {
                if ($_.Exception.Response) {
                    $code = [int]$_.Exception.Response.StatusCode
                    if ($code -ge 200 -and $code -lt 400) {
                        Write-Output "READY_MS=$([int]$sw.Elapsed.TotalMilliseconds)"
                        exit 0
                    }
                }
            }
            Start-Sleep -Milliseconds 250
        }
        Write-Output "HTTP_TIMEOUT=$TimeoutSec"
        exit 1
    }

    "php-lint" {
        if (-not $PatchDir -or -not (Test-Path $PatchDir)) { Write-Output "PATCH_MISSING"; exit 2 }
        if (-not $PhpExe -or -not (Test-Path $PhpExe)) { Write-Output "PHP_MISSING"; exit 2 }
        $bad = 0
        Get-ChildItem -Path $PatchDir -Recurse -Filter "*.php" -File | ForEach-Object {
            $out = & $PhpExe -l $_.FullName 2>&1
            if ($LASTEXITCODE -ne 0) {
                $bad++
                Write-Output ("LINT_FAIL:" + $_.FullName.Substring($PatchDir.Length) + " :: " + ($out -join " "))
            }
        }
        if ($bad -gt 0) { exit 1 }
        Write-Output "LINT_OK"
        exit 0
    }

    "apply-deletions" {
        if (-not $ListFile -or -not (Test-Path $ListFile)) { Write-Output "DELETED=0"; exit 0 }
        if (-not $ProjectDir -or -not (Test-Path (Join-Path $ProjectDir "artisan"))) { Write-Output "PROJECT_INVALID"; exit 2 }

        $projFull = [System.IO.Path]::GetFullPath($ProjectDir).TrimEnd('\')
        $removed = 0
        foreach ($line in (Get-Content -Path $ListFile)) {
            $rel = $line.Trim().Replace("/", "\")
            if ($rel -eq "" -or $rel.StartsWith("#")) { continue }
            if ($rel -match '(^|\\)\.\.(\\|$)') {
                Write-Output "SECURITY_BLOCK:traversal:$rel"
                exit 41
            }
            $top = ($rel -split "\\")[0].ToLowerInvariant()
            if ($top -in @(".git", "storage", "vendor", "node_modules", ".env") -or $rel.ToLowerInvariant() -like ".env*") {
                Write-Output "SECURITY_BLOCK:protected:$rel"
                exit 43
            }
            $dest = [System.IO.Path]::GetFullPath((Join-Path $projFull $rel))
            if (-not $dest.StartsWith($projFull + "\", [System.StringComparison]::OrdinalIgnoreCase)) {
                Write-Output "SECURITY_BLOCK:escape:$rel"
                exit 44
            }
            if (Test-Path -LiteralPath $dest) {
                if ($BackupDir) {
                    $bkp = Join-Path (Join-Path $BackupDir "deleted_files") $rel
                    New-Item -ItemType Directory -Force -Path (Split-Path $bkp -Parent) | Out-Null
                    if (-not (Test-Path $dest -PathType Container)) {
                        Copy-Item -LiteralPath $dest -Destination $bkp -Force
                    }
                }
                Remove-Item -LiteralPath $dest -Recurse -Force
                $removed++
            }
        }
        Write-Output "DELETED=$removed"
        exit 0
    }

    default {
        Write-Output "UNKNOWN_ACTION=$Action"
        exit 9
    }
}
