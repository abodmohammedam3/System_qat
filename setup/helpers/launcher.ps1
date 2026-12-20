<#
.SYNOPSIS
System_qat - Launcher (start, stop, restart, status).

- Starts MySQL/XAMPP database if it is down (does not stop shared MySQL on stop).
- Starts the local Laravel server in a hidden window with a PID/runtime file.
- Prevents duplicate servers, detects port conflicts, verifies HTTP before opening the browser.
- Stops only PHP processes that belong to this project.
#>
param(
    [ValidateSet("start", "stop", "restart", "status")]
    [string]$Action = "start",
    [string]$ProjectDir = "",
    [switch]$NoBrowser,
    [switch]$NoUI
)

$ErrorActionPreference = "Stop"
. (Join-Path $PSScriptRoot "common_lib.ps1")

function Show-UiMessage {
    param([string]$Message, [string]$Title = "System_qat")
    if ($NoUI) { return }
    try {
        Add-Type -AssemblyName PresentationFramework
        [System.Windows.MessageBox]::Show($Message, $Title, [System.Windows.MessageBoxButton]::OK, [System.Windows.MessageBoxImage]::Information) | Out-Null
    } catch { }
}

function Get-ServerRuntime {
    param([string]$ProjectPath)
    $rtDir = Join-Path $ProjectPath "storage\app\runtime"
    $info = @{ Running = $false; ProcessId = 0; Port = 0; Url = ""; Process = $null }
    $json = Read-JsonFile -Path (Join-Path $rtDir "server.json")
    if ($json -and $json.pid) {
        $proc = Get-Process -Id ([int]$json.pid) -ErrorAction SilentlyContinue
        if ($proc) {
            $ours = $false
            try {
                $cim = Get-CimInstance Win32_Process -Filter ("ProcessId=" + [int]$json.pid) -ErrorAction Stop
                if ($cim.CommandLine -and $cim.CommandLine.ToLowerInvariant().Replace("/", "\").Contains($ProjectPath.ToLowerInvariant())) { $ours = $true }
            } catch { }
            if ($ours) {
                $info.Running = $true
                $info.ProcessId = [int]$json.pid
                $info.Port = if ($json.port) { [int]$json.port } else { 8000 }
                $info.Url = if ($json.url) { [string]$json.url } else { "http://127.0.0.1:$($info.Port)" }
                $info.Process = $proc
                return $info
            }
        }
    }
    foreach ($p in (Get-ProjectProcesses -ProjectDir $ProjectPath)) {
        $cl = $p.CommandLine.ToLowerInvariant()
        if ($cl.Contains(" -s ") -or $cl.Contains("artisan serve")) {
            $port = 0
            if ($p.CommandLine -match '127\.0\.0\.1:(\d+)') { $port = [int]$Matches[1] }
            if ($port -le 0) { $port = 8000 }
            $info.Running = $true
            $info.ProcessId = $p.ProcessId
            $info.Port = $port
            $info.Url = "http://127.0.0.1:$port"
            $info.Process = Get-Process -Id $p.ProcessId -ErrorAction SilentlyContinue
            return $info
        }
    }
    return $info
}

function Test-AppHttp {
    param([string]$Url, [int]$TimeoutSec = 3)
    try {
        $resp = Invoke-WebRequest -Uri $Url -UseBasicParsing -TimeoutSec $TimeoutSec -MaximumRedirection 3 -ErrorAction Stop
        if ([int]$resp.StatusCode -ge 200 -and [int]$resp.StatusCode -lt 500) { return $true }
    } catch {
        try {
            if ($_.Exception.Response) {
                $code = [int]$_.Exception.Response.StatusCode
                if ($code -ge 200 -and $code -lt 500) { return $true }
            }
        } catch { }
    }
    return $false
}

function Stop-ProjectServers {
    param([string]$ProjectPath)
    $stopped = 0
    $targets = New-Object System.Collections.Generic.List[object]
    $rt = Get-ServerRuntime -ProjectPath $ProjectPath
    if ($rt.Running -and $rt.ProcessId -gt 0) {
        $targets.Add([PSCustomObject]@{ ProcessId = $rt.ProcessId; CommandLine = "pidfile" })
    }
    foreach ($p in (Get-ProjectProcesses -ProjectDir $ProjectPath)) {
        $cl = $p.CommandLine.ToLowerInvariant()
        if ($cl.Contains(" -s ") -or $cl.Contains("artisan serve")) {
            if (-not ($targets | Where-Object { $_.ProcessId -eq $p.ProcessId })) {
                $targets.Add([PSCustomObject]@{ ProcessId = $p.ProcessId; CommandLine = $p.CommandLine })
            }
        }
    }
    $accessDenied = $false
    foreach ($t in $targets) {
        try {
            $proc = Get-Process -Id $t.ProcessId -ErrorAction SilentlyContinue
            if (-not $proc) { continue }
            try { [void]$proc.CloseMainWindow() } catch { }
            Start-Sleep -Milliseconds 300
            if (-not $proc.HasExited) {
                Stop-Process -Id $t.ProcessId -Force -ErrorAction Stop
            }
            $stopped++
            Write-Log "Stopped server process PID=$($t.ProcessId)."
        } catch {
            if ($_.Exception.Message -match 'Access is denied|UnauthorizedAccess') { $accessDenied = $true }
            Write-Log "Could not stop process PID=$($t.ProcessId): $($_.Exception.Message)" "WARN"
        }
    }
    if ($accessDenied -and -not $NoUI) {
        Show-UiMessage "Could not stop an existing server process started as Administrator.`n`nRight-click System_qat_Restart.bat (or System_qat_Stop.bat) and choose 'Run as administrator'."
    }
    $rtDir = Join-Path $ProjectPath "storage\app\runtime"
    foreach ($f in @("server.json", "server.pid")) {
        $fp = Join-Path $rtDir $f
        if (Test-Path -LiteralPath $fp) { Remove-Item -LiteralPath $fp -Force -ErrorAction SilentlyContinue }
    }
    return $stopped
}

try {
    $setupDir = Split-Path -Parent $PSScriptRoot
    $ProjectDir = Find-ProjectDir -Hint $ProjectDir -ScriptDir $PSScriptRoot
    if (-not $ProjectDir) {
        if (-not $NoUI) { Show-UiMessage "System_qat is not installed on this computer yet.`n`nOpen the installation folder and double-click: setup\0_install_and_run.bat" }
        exit 1
    }
    $logDir = Join-Path $ProjectDir "storage\logs"
    if (-not (Test-Path -LiteralPath $logDir)) { New-Item -ItemType Directory -Force -Path $logDir | Out-Null }
    Set-LogFile -Path (Join-Path $logDir "launcher.log")
    Write-Log "Launcher action=$Action project=$ProjectDir"

    if ($Action -eq "stop") {
        $n = Stop-ProjectServers -ProjectPath $ProjectDir
        Write-Log "Stop completed. Server processes stopped: $n"
        Write-Output "SERVER=STOPPED"
        exit 0
    }

    if ($Action -eq "status") {
        $rt = Get-ServerRuntime -ProjectPath $ProjectDir
        $appPort = 8000
        $rtCfg = Read-LauncherEnv -ProjectDir $ProjectDir
        if ($rtCfg.ContainsKey("APP_PORT") -and $rtCfg["APP_PORT"]) { [void][int]::TryParse($rtCfg["APP_PORT"], [ref]$appPort) }
        $dbHost = Read-EnvValue -ProjectDir $ProjectDir -Key "DB_HOST" -Default "127.0.0.1"
        $dbPort = 3306
        [void][int]::TryParse((Read-EnvValue -ProjectDir $ProjectDir -Key "DB_PORT" -Default "3306"), [ref]$dbPort)
        $serverUp = $false
        if ($rt.Running) { $serverUp = $true } elseif (Test-TcpPort -Port $appPort -ComputerName "127.0.0.1") { $serverUp = Test-AppHttp -Url "http://127.0.0.1:$appPort" }
        $mysqlUp = Test-TcpPort -Port $dbPort -ComputerName $dbHost
        Write-Output ("SERVER=" + $(if ($serverUp) { "RUNNING" } else { "STOPPED" }))
        Write-Output ("URL=http://127.0.0.1:" + $(if ($rt.Running -and $rt.Port -gt 0) { $rt.Port } else { $appPort }))
        Write-Output ("PID=" + $rt.ProcessId)
        Write-Output ("MYSQL=" + $(if ($mysqlUp) { "UP" } else { "DOWN" }))
        exit 0
    }

    if ($Action -eq "restart") {
        [void](Stop-ProjectServers -ProjectPath $ProjectDir)
        Start-Sleep -Milliseconds 500
    }

    # START
    $phpExe = Get-ProjectPhpExe -ProjectDir $ProjectDir -SetupDir $setupDir
    if (-not $phpExe) {
        Write-Log "PHP 8.2+ was not found." "FAILED"
        Show-UiMessage "System_qat could not find PHP 8.2+ on this computer.`n`nRun setup\0_install_and_run.bat again or check XAMPP.`n`nLog: storage\logs\launcher.log"
        exit 2
    }
    $rtCfg = Read-LauncherEnv -ProjectDir $ProjectDir
    $appPort = 8000
    if ($rtCfg.ContainsKey("APP_PORT") -and $rtCfg["APP_PORT"]) { [void][int]::TryParse($rtCfg["APP_PORT"], [ref]$appPort) }

    # Already running? just open the browser.
    $rt = Get-ServerRuntime -ProjectPath $ProjectDir
    if ($rt.Running) {
        $url = $rt.Url
        if (Test-AppHttp -Url $url -TimeoutSec 3) {
            Write-Log "Server already running at $url (PID $($rt.ProcessId)). Opening browser."
            if (-not $NoBrowser) { try { Start-Process $url } catch { } }
            exit 0
        } else {
            Write-Log "Server process exists but did not answer HTTP. Restarting it." "WARN"
            [void](Stop-ProjectServers -ProjectPath $ProjectDir)
            Start-Sleep -Milliseconds 500
        }
    }

    # Database must be reachable.
    $dbHost = Read-EnvValue -ProjectDir $ProjectDir -Key "DB_HOST" -Default "127.0.0.1"
    $dbPort = 3306
    [void][int]::TryParse((Read-EnvValue -ProjectDir $ProjectDir -Key "DB_PORT" -Default "3306"), [ref]$dbPort)
    if (-not (Test-TcpPort -Port $dbPort -ComputerName $dbHost)) {
        Write-Log "Database $dbHost`:$dbPort is down. Trying to start MySQL..."
        $installHelper = Join-Path $PSScriptRoot "install_helper.ps1"
        $xamppDir = if ($rtCfg.ContainsKey("XAMPP_DIR")) { $rtCfg["XAMPP_DIR"] } else { "" }
        if (Test-Path -LiteralPath $installHelper) {
            $r = Invoke-External -FilePath "powershell.exe" -ArgumentList @("-NoProfile", "-ExecutionPolicy", "Bypass", "-File", $installHelper, "-Action", "start-xampp-mysql", "-XamppDir", $xamppDir) -TimeoutSec 60
            Write-Log ("start-xampp-mysql: " + (($r.StdOut + " " + $r.StdErr).Trim().Replace("`r", " ").Replace("`n", " "))) "INFO"
        }
        $deadline = (Get-Date).AddSeconds(25)
        while ((Get-Date) -lt $deadline -and -not (Test-TcpPort -Port $dbPort -ComputerName $dbHost)) { Start-Sleep -Milliseconds 500 }
        if (-not (Test-TcpPort -Port $dbPort -ComputerName $dbHost)) {
            Write-Log "Database did not start on $dbHost`:$dbPort." "FAILED"
            Show-UiMessage "System_qat could not start the database server (MySQL).`n`n1. Open the XAMPP Control Panel.`n2. Press Start next to MySQL.`n3. Click the System_qat shortcut again.`n`nLog: storage\logs\launcher.log"
            exit 21
        }
    }
    Write-Log "Database is reachable on $dbHost`:$dbPort."

    # Port conflict belongs to another program? Move to a free port.
    $portSource = "configured"
    if (Test-TcpPort -Port $appPort) {
        $newPort = Find-FreePort -StartPort ($appPort + 1) -MaxTries 30
        Write-Log "Port $appPort is already in use by another program. Using port $newPort." "WARN"
        $appPort = $newPort
        $portSource = "auto"
        $writeRuntime = Join-Path $PSScriptRoot "install_helper.ps1"
        if (Test-Path -LiteralPath $writeRuntime) {
            $xamppDir = if ($rtCfg.ContainsKey("XAMPP_DIR")) { $rtCfg["XAMPP_DIR"] } else { "" }
            [void](Invoke-External -FilePath "powershell.exe" -ArgumentList @("-NoProfile", "-ExecutionPolicy", "Bypass", "-File", $writeRuntime, "-Action", "write-runtime", "-ProjectDir", $ProjectDir, "-PhpExe", $phpExe, "-Port", [string]$appPort, "-XamppDir", $xamppDir) -TimeoutSec 60)
        }
    }

    # Background worker (single-instance guard lives in start-worker.bat).
    $workerVbs = Join-Path $ProjectDir "storage\app\worker\start-hidden.vbs"
    if (Test-Path -LiteralPath $workerVbs) {
        try { Start-Process -FilePath "wscript.exe" -ArgumentList @("`"$workerVbs`"") -WindowStyle Hidden | Out-Null } catch { }
    }

    $url = "http://127.0.0.1:$appPort"
    $rtDir = Join-Path $ProjectDir "storage\app\runtime"
    New-Item -ItemType Directory -Force -Path $rtDir | Out-Null
    $router = Join-Path $ProjectDir "vendor\laravel\framework\src\Illuminate\Foundation\resources\server.php"
    $publicDir = Join-Path $ProjectDir "public"
    $outLog = Join-Path $logDir "server.out.log"
    $errLog = Join-Path $logDir "server.err.log"
    Write-Log "Starting PHP server on port $appPort ($portSource)."
    # Laravel's server.php uses getcwd() as the public folder. PHP must run with public\ as
    # the working directory and -t . as the document root, otherwise it fails with
    # "require_once(.../index.php): Failed to open stream".
    $useRouter = Test-Path -LiteralPath $router
    $workDir = if ($useRouter) { $publicDir } else { $ProjectDir }
    $phpArgs = if ($useRouter) { @("-S", "127.0.0.1:$appPort", "-t", ".", $router) } else { @((Join-Path $ProjectDir "artisan"), "serve", "--host=127.0.0.1", "--port=$appPort") }
    # Spawn detached through WMI so the background server does not inherit console/pipe handles
    # from the launcher process (the launcher must return immediately).
    $routerArg = ""
    if ($useRouter) { $routerArg = ' "' + $router + '"' }
    if ($useRouter) {
        $cmdLine = 'cmd.exe /c ""' + $phpExe + '" -S 127.0.0.1:' + $appPort + ' -t .' + $routerArg + ' >> "' + $outLog + '" 2>> "' + $errLog + '""'
    } else {
        $cmdLine = 'cmd.exe /c ""' + $phpExe + '" "' + (Join-Path $ProjectDir "artisan") + '" serve --host=127.0.0.1 --port=' + $appPort + ' >> "' + $outLog + '" 2>> "' + $errLog + '""'
    }
    $spawned = $false
    try {
        $startupClass = Get-CimClass -ClassName Win32_ProcessStartup -ErrorAction Stop
        $startupInfo = New-CimInstance -CimClass $startupClass -ClientOnly -Property @{ ShowWindow = [uint16]0 } -ErrorAction Stop
        $create = Invoke-CimMethod -ClassName Win32_Process -MethodName Create -Arguments @{
            CommandLine               = $cmdLine
            CurrentDirectory          = $workDir
            ProcessStartupInformation = $startupInfo
        } -ErrorAction Stop
        if ($create.ReturnValue -eq 0) { $spawned = $true }
    } catch { }
    if (-not $spawned) {
        $proc = Start-Process -FilePath $phpExe -ArgumentList $phpArgs -WorkingDirectory $workDir -WindowStyle Hidden -PassThru -RedirectStandardOutput $outLog -RedirectStandardError $errLog
    }

    $ready = $false
    $deadline = (Get-Date).AddSeconds(25)
    while ((Get-Date) -lt $deadline) {
        if (Test-AppHttp -Url $url -TimeoutSec 2) { $ready = $true; break }
        Start-Sleep -Milliseconds 350
    }
    if (-not $ready) {
        $tail = ""
        try { if (Test-Path -LiteralPath $errLog) { $tail = ((Get-Content -LiteralPath $errLog -Tail 8 -ErrorAction SilentlyContinue) -join " | ") } } catch { }
        Write-Log "Server did not answer HTTP at $url. $tail" "FAILED"
        [void](Stop-ProjectServers -ProjectPath $ProjectDir)
        foreach ($f in @("server.json", "server.pid")) { $fp = Join-Path $rtDir $f; if (Test-Path -LiteralPath $fp) { Remove-Item -LiteralPath $fp -Force -ErrorAction SilentlyContinue } }
        Show-UiMessage "System_qat could not start the local server.`n`n1. Open the XAMPP Control Panel and start MySQL.`n2. Click the System_qat shortcut again.`n`nLog: storage\logs\launcher.log"
        exit 1
    }
    $serverPid = 0
    $rtNow = Get-ServerRuntime -ProjectPath $ProjectDir
    if ($rtNow.Running) { $serverPid = $rtNow.ProcessId }
    $serverObj = [PSCustomObject]@{
        pid        = $serverPid
        port       = $appPort
        url        = $url
        started_at = (Get-Date).ToString("o")
        php        = $phpExe
    }
    Write-JsonFile -Path (Join-Path $rtDir "server.json") -Object $serverObj
    Write-Utf8NoBom -Path (Join-Path $rtDir "server.pid") -Content ([string]$serverPid)
    Write-Log "Server ready at $url (PID $serverPid)."
    if (-not $NoBrowser) { try { Start-Process $url } catch { } }
    Write-Output "SERVER=STARTED"
    Write-Output "URL=$url"
    Write-Output "PID=$serverPid"
    exit 0
}
catch {
    Write-Log ("Launcher failed: " + $_.Exception.Message) "FAILED"
    Show-UiMessage ("System_qat could not start.`n`n" + $_.Exception.Message + "`n`nLog: storage\logs\launcher.log")
    exit 1
}
