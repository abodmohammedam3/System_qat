# System_qat - Shared helper library for setup, update, backup, launcher and diagnostics.
# ASCII-only on purpose: Windows PowerShell 5.1 reads BOM-less scripts as ANSI.

$ErrorActionPreference = "Stop"
$script:CommonLogFile = ""

function Set-LogFile {
    param([string]$Path)
    $script:CommonLogFile = $Path
    if ($Path) {
        $dir = Split-Path -Parent $Path
        if ($dir -and -not (Test-Path -LiteralPath $dir)) {
            New-Item -ItemType Directory -Force -Path $dir | Out-Null
        }
    }
}

function Write-Log {
    param([string]$Message, [string]$Level = "INFO")
    $line = "[$(Get-Date -Format 'yyyy-MM-dd HH:mm:ss')] [$Level] $Message"
    # Write-Host keeps function return values clean (Write-Output would be captured by callers).
    Write-Host $line
    if ($script:CommonLogFile) {
        try { Add-Content -LiteralPath $script:CommonLogFile -Value $line -Encoding UTF8 } catch { }
    }
}

function Write-Utf8NoBom {
    param([string]$Path, [string]$Content)
    $dir = Split-Path -Parent $Path
    if ($dir -and -not (Test-Path -LiteralPath $dir)) {
        New-Item -ItemType Directory -Force -Path $dir | Out-Null
    }
    $enc = New-Object System.Text.UTF8Encoding($false)
    [System.IO.File]::WriteAllText($Path, $Content, $enc)
}

function Write-JsonFile {
    param([string]$Path, $Object)
    $json = $Object | ConvertTo-Json -Depth 12
    Write-Utf8NoBom -Path $Path -Content ($json + "`r`n")
}

function Read-JsonFile {
    param([string]$Path)
    if (-not (Test-Path -LiteralPath $Path)) { return $null }
    try {
        $raw = Get-Content -LiteralPath $Path -Raw -Encoding UTF8
        if (-not $raw -or $raw.Trim() -eq "") { return $null }
        return ($raw | ConvertFrom-Json)
    } catch {
        return $null
    }
}

function Read-IniFile {
    param([string]$Path)
    $cfg = @{}
    if (-not $Path -or -not (Test-Path -LiteralPath $Path)) { return $cfg }
    foreach ($line in (Get-Content -LiteralPath $Path -ErrorAction SilentlyContinue)) {
        $t = $line.Trim()
        if (-not $t -or $t.StartsWith("#") -or $t.StartsWith(";")) { continue }
        $idx = $t.IndexOf("=")
        if ($idx -lt 1) { continue }
        $key = $t.Substring(0, $idx).Trim()
        $val = $t.Substring($idx + 1).Trim().Trim('"')
        if ($key) { $cfg[$key] = $val }
    }
    return $cfg
}

function Read-EnvValue {
    param([string]$ProjectDir, [string]$Key, [string]$Default = "")
    $envPath = Join-Path $ProjectDir ".env"
    if (-not (Test-Path -LiteralPath $envPath)) { return $Default }
    try {
        foreach ($line in (Get-Content -LiteralPath $envPath -ErrorAction Stop)) {
            $t = $line.Trim()
            if ($t -eq "" -or $t.StartsWith("#")) { continue }
            if ($t.StartsWith("export ")) { $t = $t.Substring(7).Trim() }
            $pos = $t.IndexOf("=")
            if ($pos -lt 1) { continue }
            if ($t.Substring(0, $pos).Trim() -eq $Key) {
                $v = $t.Substring($pos + 1).Trim()
                if ($v.Length -ge 2 -and (($v[0] -eq '"' -and $v[$v.Length - 1] -eq '"') -or ($v[0] -eq "'" -and $v[$v.Length - 1] -eq "'"))) {
                    $v = $v.Substring(1, $v.Length - 2)
                }
                if ($v -eq "") { return $Default }
                return $v
            }
        }
    } catch { }
    return $Default
}

function Read-LauncherEnv {
    param([string]$ProjectDir)
    $rt = Join-Path $ProjectDir "storage\app\runtime\launcher.env"
    return (Read-IniFile -Path $rt)
}

function Get-Sha256Hex {
    param([string]$Path)
    if (-not (Test-Path -LiteralPath $Path -PathType Leaf)) { return $null }
    return (Get-FileHash -LiteralPath $Path -Algorithm SHA256).Hash.ToUpperInvariant()
}

function Get-TextSha256Hex {
    param([string]$Text)
    $sha = [System.Security.Cryptography.SHA256]::Create()
    try {
        $bytes = [System.Text.Encoding]::UTF8.GetBytes($Text)
        $hash = $sha.ComputeHash($bytes)
        return (($hash | ForEach-Object { $_.ToString("X2") }) -join "")
    } finally {
        $sha.Dispose()
    }
}

function Normalize-RelPath {
    param([string]$Rel)
    if (-not $Rel) { return $null }
    $r = $Rel.Trim().Replace("\", "/").TrimEnd("/")
    while ($r.StartsWith("./")) { $r = $r.Substring(2) }
    return $r
}

function Test-UnsafeRelPath {
    param([string]$Rel)
    $r = Normalize-RelPath -Rel $Rel
    if (-not $r) { return @{ Safe = $false; Reason = "empty path"; Normalized = "" } }
    if ($r.Contains(":")) { return @{ Safe = $false; Reason = "drive or stream separator not allowed: $r"; Normalized = $r } }
    if ($r.StartsWith("/")) { return @{ Safe = $false; Reason = "absolute path not allowed: $r"; Normalized = $r } }
    if ($r.StartsWith("~")) { return @{ Safe = $false; Reason = "home path not allowed: $r"; Normalized = $r } }
    $parts = $r.Split("/")
    foreach ($p in $parts) {
        if ($p -eq "" -or $p -eq "." -or $p -eq "..") {
            return @{ Safe = $false; Reason = "path traversal or empty segment not allowed: $r"; Normalized = $r }
        }
        if ($p.IndexOfAny([char[]]@('<', '>', '"', '|', '?', '*')) -ge 0) {
            return @{ Safe = $false; Reason = "invalid path character in: $r"; Normalized = $r }
        }
    }
    return @{ Safe = $true; Reason = ""; Normalized = $r }
}

function Test-ProtectedPath {
    param([string]$Rel)
    $norm = Normalize-RelPath -Rel $Rel
    if (-not $norm) { return "empty path" }
    $lower = $norm.ToLowerInvariant()
    $parts = $lower.Split("/")
    $first = $parts[0]

    if ($lower -eq ".env" -or ($lower.StartsWith(".env.") -and $lower -ne ".env.example")) {
        return "environment secret file is protected: $norm"
    }
    if ($first -in @(".git", "storage", "vendor", "node_modules", "tests", "scripts")) {
        return "protected root folder: $first"
    }
    if ($lower -eq "public/storage" -or $lower.StartsWith("public/storage/")) {
        return "public/storage link is protected"
    }
    if ($lower.StartsWith("bootstrap/cache/")) {
        return "bootstrap cache is protected"
    }
    if ($lower.StartsWith("setup/dist_updates/") -or $lower.StartsWith("setup/patch/")) {
        return "setup working folder is protected"
    }
    if ($lower.StartsWith("setup/keys/")) {
        return "signing keys folder is protected"
    }
    if ($lower -eq "setup/update_token.txt" -or $lower -eq "setup/.patch_base.txt" -or $lower -eq "setup/install_log.txt" -or $lower -eq "setup/patch_update_log.txt") {
        return "setup secret/log file is protected"
    }
    if ($lower -eq "composer.json" -or $lower -eq "composer.lock" -or $lower.StartsWith("vendor/")) {
        return "PHP dependency files require a full client package: $norm"
    }
    if ($lower -match '\.(sqlite|log|sql)$') {
        return "database/log file is protected: $norm"
    }
    if ($lower -eq ".env.example") { return $null }

    $ext = [System.IO.Path]::GetExtension($lower)
    if ($ext -in @(".exe", ".msi", ".dll", ".com", ".scr", ".pif", ".lnk", ".cpl", ".msc", ".sys", ".drv", ".jar", ".reg")) {
        return "executable/native binary is not allowed in updates: $norm"
    }
    if ($ext -in @(".bat", ".cmd", ".ps1", ".vbs")) {
        if (-not $lower.StartsWith("setup/")) {
            return "script file outside setup/ is not allowed: $norm"
        }
    }
    if ($ext -in @(".vbe", ".jse", ".wsf", ".wsh")) {
        return "script type is not allowed in updates: $norm"
    }
    return $null
}

function Test-UpdatePathAllowed {
    param([string]$Rel)
    $unsafe = Test-UnsafeRelPath -Rel $Rel
    if (-not $unsafe.Safe) { return $unsafe.Reason }
    $prot = Test-ProtectedPath -Rel $unsafe.Normalized
    if ($prot) { return $prot }
    return $null
}

function Test-DeletePathAllowed {
    param([string]$Rel)
    $reason = Test-UpdatePathAllowed -Rel $Rel
    if ($reason) { return $reason }
    $norm = (Normalize-RelPath -Rel $Rel).ToLowerInvariant()
    if ($norm -eq "artisan" -or $norm -eq "public/index.php" -or $norm -eq "vite.config.js" -or $norm -eq "package.json" -or $norm -eq ".env.example" -or $norm -eq "version") {
        return "critical application file cannot be deleted by an update: $norm"
    }
    if ($norm.StartsWith("setup/helpers/") -or $norm.StartsWith("setup/worker/")) {
        return "setup runtime tooling cannot be deleted by an update: $norm"
    }
    return $null
}

function Quote-Arg {
    param([string]$Arg)
    if ($null -eq $Arg) { return '""' }
    if ($Arg -eq "") { return '""' }
    if ($Arg -notmatch '[\s"]') { return $Arg }
    $s = $Arg -replace '(\\*)"', '$1$1\"'
    $s = $s -replace '(\\+)$', '$1$1'
    return '"' + $s + '"'
}

function Invoke-External {
    param(
        [Parameter(Mandatory = $true)][string]$FilePath,
        [string[]]$ArgumentList = @(),
        [string]$WorkingDirectory = "",
        [int]$TimeoutSec = 0
    )
    $resolved = $FilePath
    if (-not (Test-Path -LiteralPath $FilePath)) {
        $cmd = $null
        try { $cmd = Get-Command -Name $FilePath -ErrorAction SilentlyContinue | Select-Object -First 1 } catch { }
        if ($cmd -and $cmd.Source -and (Test-Path -LiteralPath $cmd.Source)) {
            $resolved = $cmd.Source
        } else {
            return [PSCustomObject]@{ ExitCode = 127; StdOut = ""; StdErr = "File not found: $FilePath"; TimedOut = $false }
        }
    }
    $psi = New-Object System.Diagnostics.ProcessStartInfo
    $psi.FileName = $resolved
    $quoted = @()
    foreach ($a in $ArgumentList) { $quoted += (Quote-Arg -Arg ([string]$a)) }
    $psi.Arguments = ($quoted -join " ")
    $psi.UseShellExecute = $false
    $psi.CreateNoWindow = $true
    $psi.RedirectStandardOutput = $true
    $psi.RedirectStandardError = $true
    if ($WorkingDirectory) { $psi.WorkingDirectory = $WorkingDirectory }
    $p = New-Object System.Diagnostics.Process
    $p.StartInfo = $psi
    try {
        [void]$p.Start()
        $outTask = $p.StandardOutput.ReadToEndAsync()
        $errTask = $p.StandardError.ReadToEndAsync()
        $timedOut = $false
        if ($TimeoutSec -gt 0) {
            if (-not $p.WaitForExit($TimeoutSec * 1000)) {
                $timedOut = $true
                try { $p.Kill() } catch { }
            }
        } else {
            $p.WaitForExit()
        }
        $stdout = ""
        $stderr = ""
        try { $stdout = $outTask.Result } catch { }
        try { $stderr = $errTask.Result } catch { }
        $code = 1
        if ($timedOut) { $code = 124 } else { try { $code = $p.ExitCode } catch { $code = 1 } }
        return [PSCustomObject]@{ ExitCode = $code; StdOut = $stdout; StdErr = $stderr; TimedOut = $timedOut }
    } catch {
        return [PSCustomObject]@{ ExitCode = 126; StdOut = ""; StdErr = $_.Exception.Message; TimedOut = $false }
    } finally {
        try { $p.Dispose() } catch { }
    }
}

function Test-TcpPort {
    param([int]$Port, [string]$ComputerName = "127.0.0.1", [int]$TimeoutMs = 700)
    $client = New-Object System.Net.Sockets.TcpClient
    try {
        $iar = $client.BeginConnect($ComputerName, $Port, $null, $null)
        if (-not $iar.AsyncWaitHandle.WaitOne($TimeoutMs)) { return $false }
        $client.EndConnect($iar)
        return $true
    } catch {
        return $false
    } finally {
        try { $client.Close() } catch { }
    }
}

function Find-FreePort {
    param([int]$StartPort = 8000, [int]$MaxTries = 20)
    for ($p = $StartPort; $p -lt ($StartPort + $MaxTries); $p++) {
        if (-not (Test-TcpPort -Port $p)) { return $p }
    }
    return $StartPort
}

function Compare-VersionStrings {
    param([string]$A, [string]$B)
    if (-not $A) { $A = "0.0.0" }
    if (-not $B) { $B = "0.0.0" }
    $aMain = ($A -replace '^v', '').Split('-')[0].Split('+')[0]
    $bMain = ($B -replace '^v', '').Split('-')[0].Split('+')[0]
    $ap = @($aMain.Split('.'))
    $bp = @($bMain.Split('.'))
    $max = [Math]::Max($ap.Count, $bp.Count)
    for ($i = 0; $i -lt $max; $i++) {
        $x = 0; $y = 0
        if ($i -lt $ap.Count) { [void][int]::TryParse($ap[$i], [ref]$x) }
        if ($i -lt $bp.Count) { [void][int]::TryParse($bp[$i], [ref]$y) }
        if ($x -lt $y) { return -1 }
        if ($x -gt $y) { return 1 }
    }
    $aPre = ($A -replace '^v', '')
    $bPre = ($B -replace '^v', '')
    $aHasPre = $aPre.Contains("-")
    $bHasPre = $bPre.Contains("-")
    if ($aHasPre -and -not $bHasPre) { return -1 }
    if (-not $aHasPre -and $bHasPre) { return 1 }
    return 0
}

function Test-SemVer {
    param([string]$Version)
    if (-not $Version) { return $false }
    return ($Version -match '^\d+\.\d+\.\d+([0-9A-Za-z\.\-\+]+)?$')
}

function Get-ProjectVersionInfo {
    param([string]$ProjectDir)
    $path = Join-Path $ProjectDir "storage\app\system_version.json"
    $obj = Read-JsonFile -Path $path
    if ($obj -and $obj.version) {
        return [PSCustomObject]@{
            version    = [string]$obj.version
            build      = if ($obj.build) { [string]$obj.build } else { "" }
            package_id = if ($obj.package_id) { [string]$obj.package_id } else { "" }
            source     = if ($obj.source) { [string]$obj.source } else { "" }
            applied_at = if ($obj.applied_at) { [string]$obj.applied_at } else { "" }
            db_version = if ($obj.db_version) { [string]$obj.db_version } else { "" }
            exists     = $true
        }
    }
    $versionFile = Join-Path $ProjectDir "VERSION"
    if (Test-Path -LiteralPath $versionFile) {
        $v = (Get-Content -LiteralPath $versionFile -Raw -ErrorAction SilentlyContinue).Trim()
        if (Test-SemVer -Version $v) {
            return [PSCustomObject]@{ version = $v; build = ""; package_id = ""; source = ""; applied_at = ""; db_version = ""; exists = $true }
        }
    }
    return [PSCustomObject]@{ version = "0.0.0"; build = ""; package_id = ""; source = ""; applied_at = ""; db_version = ""; exists = $false }
}

function Get-FreeSpaceBytes {
    param([string]$Path)
    try {
        $full = [System.IO.Path]::GetFullPath($Path)
        $root = [System.IO.Path]::GetPathRoot($full)
        $di = New-Object System.IO.DriveInfo($root)
        return [int64]$di.AvailableFreeSpace
    } catch {
        return [int64]0
    }
}

function Resolve-ToolPath {
    param([string]$SetupDir, [string]$Tool)
    $helper = Join-Path $SetupDir "helpers\patch_helper.ps1"
    if (Test-Path -LiteralPath $helper) {
        $r = Invoke-External -FilePath "powershell.exe" -ArgumentList @("-NoProfile", "-ExecutionPolicy", "Bypass", "-File", $helper, "-Action", "detect-tool", "-PatchDir", $Tool) -TimeoutSec 60
        if ($r.ExitCode -eq 0 -and $r.StdOut) {
            $line = ($r.StdOut -split "`r?`n" | Where-Object { $_.Trim() -ne "" } | Select-Object -First 1)
            if ($line -and (Test-Path -LiteralPath $line.Trim())) { return $line.Trim() }
        }
    }
    $fallback = @()
    if ($Tool -eq "mysqldump") {
        $fallback = @("C:\xampp\mysql\bin\mysqldump.exe")
    } elseif ($Tool -eq "mysql") {
        $fallback = @("C:\xampp\mysql\bin\mysql.exe")
    } elseif ($Tool -eq "composer") {
        $fallback = @("C:\ProgramData\ComposerSetup\bin\composer.bat", "$env:LOCALAPPDATA\ComposerSetup\bin\composer.bat")
    } elseif ($Tool -eq "npm") {
        $fallback = @("C:\Program Files\nodejs\npm.cmd")
    }
    foreach ($f in $fallback) {
        if ($f -and (Test-Path -LiteralPath $f)) { return $f }
    }
    return $null
}

function Get-ProjectPhpExe {
    param([string]$ProjectDir, [string]$SetupDir)
    $candidates = @()
    if ($ProjectDir) {
        $rt = Read-LauncherEnv -ProjectDir $ProjectDir
        if ($rt.ContainsKey("PHP_EXE")) { $candidates += $rt["PHP_EXE"] }
    }
    if ($SetupDir) {
        $helper = Join-Path $SetupDir "helpers\patch_helper.ps1"
        if (Test-Path -LiteralPath $helper) {
            $r = Invoke-External -FilePath "powershell.exe" -ArgumentList @("-NoProfile", "-ExecutionPolicy", "Bypass", "-File", $helper, "-Action", "detect-php") -TimeoutSec 60
            if ($r.ExitCode -eq 0 -and $r.StdOut) {
                $line = ($r.StdOut -split "`r?`n" | Where-Object { $_.Trim() -ne "" } | Select-Object -First 1)
                if ($line) { $candidates += $line.Trim() }
            }
        }
    }
    $candidates += @("C:\xampp\php\php.exe")
    foreach ($exe in ($candidates | Select-Object -Unique)) {
        if (-not $exe -or -not (Test-Path -LiteralPath $exe)) { continue }
        $r = Invoke-External -FilePath $exe -ArgumentList @("-r", "echo PHP_VERSION;") -TimeoutSec 15
        if ($r.ExitCode -eq 0 -and $r.StdOut) {
            $ver = $r.StdOut.Trim()
            if ([version]$ver -ge [version]"8.2.0") { return $exe }
        }
    }
    return $null
}

function Find-ProjectDir {
    param([string]$Hint = "", [string]$ScriptDir = "")
    $candidates = @()
    if ($Hint) { $candidates += $Hint }
    if ($ScriptDir) {
        $candidates += $ScriptDir
        $candidates += (Split-Path -Parent $ScriptDir)
        $grand = Split-Path -Parent (Split-Path -Parent $ScriptDir)
        if ($grand) { $candidates += $grand }
    }
    foreach ($c in $candidates) {
        if (-not $c) { continue }
        try { $full = [System.IO.Path]::GetFullPath($c) } catch { continue }
        if ((Test-Path -LiteralPath (Join-Path $full "artisan")) -and (Test-Path -LiteralPath (Join-Path $full "composer.json"))) {
            return $full
        }
    }
    if ($ScriptDir) {
        $setupCandidate = Split-Path -Parent $ScriptDir
        $helper = Join-Path $ScriptDir "patch_helper.ps1"
        if (-not (Test-Path -LiteralPath $helper)) { $helper = Join-Path $setupCandidate "helpers\patch_helper.ps1" }
        if (Test-Path -LiteralPath $helper) {
            $r = Invoke-External -FilePath "powershell.exe" -ArgumentList @("-NoProfile", "-ExecutionPolicy", "Bypass", "-File", $helper, "-Action", "detect-project") -TimeoutSec 90
            if ($r.ExitCode -eq 0 -and $r.StdOut) {
                $line = ($r.StdOut -split "`r?`n" | Where-Object { $_.Trim() -ne "" } | Select-Object -First 1)
                if ($line) {
                    $p = $line.Trim()
                    if ((Test-Path -LiteralPath (Join-Path $p "artisan")) -and (Test-Path -LiteralPath (Join-Path $p "composer.json"))) { return $p }
                }
            }
        }
    }
    return $null
}

function Get-ProjectProcesses {
    param([string]$ProjectDir, [string[]]$NameFilter = @("php.exe", "php-win.exe"))
    $result = @()
    if (-not $ProjectDir) { return $result }
    $norm = ([System.IO.Path]::GetFullPath($ProjectDir)).TrimEnd("\").ToLowerInvariant()
    try {
        foreach ($proc in (Get-CimInstance Win32_Process -ErrorAction Stop)) {
            if (-not $proc.CommandLine) { continue }
            if ($NameFilter -notcontains $proc.Name.ToLowerInvariant()) { continue }
            $cmd = $proc.CommandLine.ToLowerInvariant().Replace("/", "\")
            if ($cmd.Contains($norm)) {
                $result += [PSCustomObject]@{ ProcessId = [int]$proc.ProcessId; Name = $proc.Name; CommandLine = $proc.CommandLine }
            }
        }
    } catch { }
    return $result
}

function Test-WritableDirectory {
    # Checks writability without creating the target folder (no side effects).
    param([string]$Path)
    if (-not $Path) { return $false }
    $probeDir = $Path
    if (-not (Test-Path -LiteralPath $probeDir -PathType Container)) {
        # Walk up to the nearest existing parent folder.
        $cur = $probeDir
        while ($cur -and -not (Test-Path -LiteralPath $cur -PathType Container)) {
            $parent = Split-Path -Parent $cur
            if (-not $parent -or $parent -eq $cur) { $cur = ""; break }
            $cur = $parent
        }
        if (-not $cur) { return $false }
        $probeDir = $cur
        # Another process could create the target between checks; never create it ourselves.
    }
    $probe = Join-Path $probeDir (".sq_writable_" + [guid]::NewGuid().ToString("N") + ".tmp")
    try {
        [System.IO.File]::WriteAllText($probe, "ok")
        Remove-Item -LiteralPath $probe -Force -ErrorAction SilentlyContinue
        return $true
    } catch {
        return $false
    }
}

function Get-ViteReferencedFiles {
    # Returns a hashtable of files referenced by public\build\manifest.json (keys are
    # paths relative to public\build, forward slashes). Always includes manifest.json.
    param([Parameter(Mandatory = $true)][string]$BuildDir)
    $set = @{}
    $manifestPath = Join-Path $BuildDir "manifest.json"
    if (-not (Test-Path -LiteralPath $manifestPath -PathType Leaf)) { return $set }
    $set["manifest.json"] = $true
    $obj = Read-JsonFile -Path $manifestPath
    if (-not $obj) { return $set }
    foreach ($prop in $obj.PSObject.Properties) {
        $v = $prop.Value
        if ($null -eq $v) { continue }
        $names = @()
        try { $names = @($v.PSObject.Properties.Name) } catch { $names = @() }
        if ($names -contains "file" -and $v.file) { $set[([string]$v.file).Replace("\", "/")] = $true }
        if ($names -contains "css") { foreach ($c in @($v.css)) { if ($c) { $set[([string]$c).Replace("\", "/")] = $true } } }
        if ($names -contains "assets") { foreach ($a in @($v.assets)) { if ($a) { $set[([string]$a).Replace("\", "/")] = $true } } }
    }
    return $set
}

function Invoke-PhpArtisan {
    param(
        [Parameter(Mandatory = $true)][string]$PhpExe,
        [Parameter(Mandatory = $true)][string]$ProjectDir,
        [Parameter(Mandatory = $true)][string[]]$ArtisanArgs,
        [int]$TimeoutSec = 300
    )
    $args = @("artisan") + $ArtisanArgs
    return (Invoke-External -FilePath $PhpExe -ArgumentList $args -WorkingDirectory $ProjectDir -TimeoutSec $TimeoutSec)
}

function Find-GitExe {
    $g = Get-Command git -ErrorAction SilentlyContinue | Select-Object -First 1 -ExpandProperty Source -ErrorAction SilentlyContinue
    if ($g -and (Test-Path -LiteralPath $g)) { return $g }
    foreach ($p in @("C:\Program Files\Git\cmd\git.exe", "C:\Program Files (x86)\Git\cmd\git.exe")) {
        if (Test-Path -LiteralPath $p) { return $p }
    }
    return $null
}
