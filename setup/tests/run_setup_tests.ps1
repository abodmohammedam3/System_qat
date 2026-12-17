<#
.SYNOPSIS
System_qat - Automated tests for the setup/update/backup/launcher/diagnostics tooling.

Uses a temporary copy of the project and a temporary MariaDB instance (port 3307 by default).
It NEVER touches the real project files or the real database.

Usage:
  powershell -NoProfile -ExecutionPolicy Bypass -File setup\tests\run_setup_tests.ps1
  ... -MysqlPort 3307 -SkipClientPackage
#>
param(
    [int]$MysqlPort = 3307,
    [switch]$SkipClientPackage,
    [switch]$SkipLauncher,
    [string]$ResultFile = ""
)

$ErrorActionPreference = "Stop"
$helpers = Join-Path $PSScriptRoot "..\helpers"
. (Join-Path $helpers "common_lib.ps1")

$projectSource = (Resolve-Path (Join-Path $PSScriptRoot "..\..")).Path
$mysqlBin = "C:\xampp\mysql\bin"
$phpExe = "C:\xampp\php\php.exe"
$tempRoot = Join-Path $env:TEMP ("sq_tests_" + [guid]::NewGuid().ToString("N"))
New-Item -ItemType Directory -Force -Path $tempRoot | Out-Null
$results = New-Object System.Collections.Generic.List[object]
$startedMysqlPid = 0
$mysqlDataDir = ""

function Add-Result {
    param([string]$Name, [bool]$Passed, [string]$Detail = "")
    $results.Add([PSCustomObject]@{ Name = $Name; Passed = $Passed; Detail = $Detail })
    $tag = if ($Passed) { "PASS" } else { "FAIL" }
    Write-Output ("[$tag] $Name :: $Detail")
}
function Run-PS {
    param([string]$Script, [string[]]$Arguments = @(), [int]$TimeoutSec = 300)
    $all = @("-NoProfile", "-ExecutionPolicy", "Bypass", "-File", $Script) + $Arguments
    return (Invoke-External -FilePath "powershell.exe" -ArgumentList $all -TimeoutSec $TimeoutSec)
}
function Run-Git {
    param([string[]]$Arguments)
    return (Invoke-External -FilePath "git" -ArgumentList $Arguments -TimeoutSec 60)
}

try {
    # --- 1. Temporary MySQL/MariaDB ---
    if (-not (Test-TcpPort -Port $MysqlPort)) {
        $mysqlDataDir = Join-Path $tempRoot "mysql_data"
        $init = Invoke-External -FilePath (Join-Path $mysqlBin "mysql_install_db.exe") -ArgumentList @("--datadir=$mysqlDataDir") -TimeoutSec 120
        if ($init.ExitCode -ne 0) { throw "Could not initialize temporary MariaDB: $($init.StdErr) $($init.StdOut)" }
        $errLog = Join-Path $tempRoot "mysqld.err"
        $proc = Start-Process -FilePath (Join-Path $mysqlBin "mysqld.exe") -ArgumentList @("--datadir=$mysqlDataDir", "--port=$MysqlPort", "--bind-address=127.0.0.1", "--console") -PassThru -WindowStyle Hidden -RedirectStandardError $errLog
        $startedMysqlPid = $proc.Id
        $deadline = (Get-Date).AddSeconds(25)
        while ((Get-Date) -lt $deadline -and -not (Test-TcpPort -Port $MysqlPort)) { Start-Sleep -Milliseconds 500 }
        if (-not (Test-TcpPort -Port $MysqlPort)) { throw "Temporary MariaDB did not start on port $MysqlPort" }
    }
    $mysqlExe = Join-Path $mysqlBin "mysql.exe"
    $sql = "CREATE DATABASE IF NOT EXISTS sq_engine_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci; USE sq_engine_test; CREATE TABLE IF NOT EXISTS sq_probe_table (id INT PRIMARY KEY); INSERT IGNORE INTO sq_probe_table VALUES (1);"
    $r = Invoke-External -FilePath $mysqlExe -ArgumentList @("-h", "127.0.0.1", "-P", "$MysqlPort", "-u", "root", "-e", $sql) -TimeoutSec 30
    if ($r.ExitCode -ne 0) { throw "Test database setup failed: $($r.StdErr)" }

    # --- 2. Temporary project copy (no .env, no real data) ---
    $proj = Join-Path $tempRoot "project"
    $rcDirs = @((Join-Path $projectSource ".git"), (Join-Path $projectSource "node_modules"), (Join-Path $projectSource "tests"), (Join-Path $projectSource "scripts"), (Join-Path $projectSource "storage\backups"), (Join-Path $projectSource "storage\logs"), (Join-Path $projectSource "storage\diagnostics"), (Join-Path $projectSource "storage\app\runtime"), (Join-Path $projectSource "storage\app\worker"), (Join-Path $projectSource "bootstrap\cache"), (Join-Path $projectSource "storage\framework\cache"), (Join-Path $projectSource "storage\framework\sessions"), (Join-Path $projectSource "storage\framework\views"), (Join-Path $projectSource "setup\dist_updates"), (Join-Path $projectSource "setup\patch"), (Join-Path $projectSource "setup\keys"), (Join-Path $projectSource ".freebuff"), (Join-Path $projectSource ".cloud-attachments"))
    & robocopy $projectSource $proj /E /COPY:DAT /R:1 /W:1 /NFL /NDL /NP /XJ /XD @rcDirs /XF ".env" ".env.testing" ".phpunit.result.cache" | Out-Null
    if ($LASTEXITCODE -ge 8) { throw "robocopy failed: $LASTEXITCODE" }
    foreach ($d in @("storage\logs", "storage\framework\cache\data", "storage\framework\sessions", "storage\framework\views", "storage\app\private", "storage\app\public", "storage\app\runtime", "bootstrap\cache")) {
        New-Item -ItemType Directory -Force -Path (Join-Path $proj $d) | Out-Null
    }
    $appKeyOut = Invoke-External -FilePath $phpExe -ArgumentList @("-r", "echo 'base64:' . base64_encode(random_bytes(32));") -TimeoutSec 30
    $appKey = $appKeyOut.StdOut.Trim()
    $envLines = Get-Content -LiteralPath (Join-Path $proj ".env.example")
    $overrides = @{
        "APP_ENV" = "local"; "APP_DEBUG" = "true"; "APP_KEY" = $appKey; "APP_URL" = "http://127.0.0.1:8123";
        "DB_CONNECTION" = "mysql"; "DB_HOST" = "127.0.0.1"; "DB_PORT" = "$MysqlPort"; "DB_DATABASE" = "sq_engine_test"; "DB_USERNAME" = "root"; "DB_PASSWORD" = "";
        "SESSION_DRIVER" = "file"; "CACHE_STORE" = "array"; "QUEUE_CONNECTION" = "sync"
    }
    $seen = @{}
    $newEnv = New-Object System.Collections.Generic.List[string]
    foreach ($line in $envLines) {
        $t = $line.Trim()
        if ($t -and -not $t.StartsWith("#") -and $t.Contains("=")) {
            $k = $t.Substring(0, $t.IndexOf("=")).Trim()
            if ($overrides.ContainsKey($k)) { $newEnv.Add("$k=$($overrides[$k])"); $seen[$k] = $true; continue }
        }
        $newEnv.Add($line)
    }
    foreach ($k in $overrides.Keys) { if (-not $seen.ContainsKey($k)) { $newEnv.Add("$k=$($overrides[$k])") } }
    Write-Utf8NoBom -Path (Join-Path $proj ".env") -Content (($newEnv -join "`n") + "`n")
    Write-JsonFile -Path (Join-Path $proj "storage\app\system_version.json") -Object ([PSCustomObject]@{ product = "System_qat"; version = "3.0.0"; source = "test-fixture"; applied_at = (Get-Date).ToString("o") })

    New-Item -ItemType Directory -Force -Path (Join-Path $proj "app") | Out-Null
    Write-Utf8NoBom -Path (Join-Path $proj "app\Probe.php") -Content "<?php`n// old content`n"
    Write-Utf8NoBom -Path (Join-Path $proj "app\ObsoleteProbe.php") -Content "<?php`n// to be deleted`n"

    $mig = Invoke-PhpArtisan -PhpExe $phpExe -ProjectDir $proj -ArtisanArgs @("migrate", "--force") -TimeoutSec 900
    Add-Result -Name "Test fixture: migrations on temporary database" -Passed ($mig.ExitCode -eq 0) -Detail $(if ($mig.ExitCode -eq 0) { "tables ready" } else { (($mig.StdOut + " " + $mig.StdErr).Trim().Substring(0, [Math]::Min(300, (($mig.StdOut + " " + $mig.StdErr).Trim()).Length))) })

    # --- 3. Git fixture and update package ---
    $gitFix = Join-Path $tempRoot "gitfix"
    New-Item -ItemType Directory -Force -Path (Join-Path $gitFix "app") | Out-Null
    Write-Utf8NoBom -Path (Join-Path $gitFix "app\Probe.php") -Content "<?php`n// old content`n"
    Write-Utf8NoBom -Path (Join-Path $gitFix "app\ObsoleteProbe.php") -Content "<?php`n// to be deleted`n"
    [void](Run-Git @("init", "-b", "main", $gitFix))
    [void](Run-Git @("-C", $gitFix, "config", "user.email", "test@local"))
    [void](Run-Git @("-C", $gitFix, "config", "user.name", "Test"))
    [void](Run-Git @("-C", $gitFix, "add", "-A"))
    $cm = Run-Git @("-C", $gitFix, "commit", "-m", "initial")
    $baseHash = (Run-Git @("-C", $gitFix, "rev-parse", "HEAD")).StdOut.Trim()
    Write-Utf8NoBom -Path (Join-Path $gitFix "app\Probe.php") -Content "<?php`n// new content v2`n"
    Remove-Item -LiteralPath (Join-Path $gitFix "app\ObsoleteProbe.php") -Force
    Write-Utf8NoBom -Path (Join-Path $gitFix "app\NewProbe.php") -Content "<?php`n// new file`n"

    $outDir = Join-Path $tempRoot "packages"
    New-Item -ItemType Directory -Force -Path $outDir | Out-Null
    $privKey = Join-Path $projectSource "setup\keys\update_private_key.xml"
    $mk = Run-PS -Script (Join-Path $helpers "make_patch.ps1") -Arguments @("-ProjectDir", $gitFix, "-Base", $baseHash, "-OutDir", $outDir, "-Name", "TestPkg", "-Version", "3.1.0", "-MinVersion", "2.0.0", "-PrivateKeyPath", $privKey, "-NoExplorer") -TimeoutSec 180
    $pkgZip = Join-Path $outDir "TestPkg.zip"
    $mkOk = ($mk.ExitCode -eq 0 -and (Test-Path -LiteralPath $pkgZip))
    Add-Result -Name "Package builder creates signed package" -Passed $mkOk -Detail $(if ($mkOk) { "TestPkg.zip created" } else { (($mk.StdOut + " " + $mk.StdErr).Trim().Substring(0, [Math]::Min(400, (($mk.StdOut + " " + $mk.StdErr).Trim()).Length))) })
    if (-not $mkOk) { throw "Cannot continue without a package." }

    $pkgDir = Join-Path $tempRoot "pkg_extracted"
    Add-Type -AssemblyName System.IO.Compression.FileSystem
    [System.IO.Compression.ZipFile]::ExtractToDirectory($pkgZip, $pkgDir)
    $extractedRoot = Get-ChildItem -LiteralPath $pkgDir -Directory | Select-Object -First 1
    if ($extractedRoot) { $pkgDir = $extractedRoot.FullName }
    $mf = Read-JsonFile -Path (Join-Path $pkgDir "update_manifest.json")
    $manifestOk = ($mf -and $mf.version -eq "3.1.0" -and $mf.min_version -eq "2.0.0" -and $mf.package_id -like "sq-3.1.0-*" -and @($mf.files).Count -eq 2 -and @($mf.deleted).Count -eq 1 -and (Test-Path -LiteralPath (Join-Path $pkgDir "update_signature.txt")))
    Add-Result -Name "Manifest content, hashes and signature file" -Passed ([bool]$manifestOk) -Detail ("files=" + @($mf.files).Count + " deleted=" + @($mf.deleted).Count + " package_id=" + $mf.package_id)

    $engine = Join-Path $helpers "update_engine.ps1"
    $probeFile = Join-Path $proj "app\Probe.php"

    # --- 4. Dry-run valid package ---
    $dr = Run-PS -Script $engine -Arguments @("-Action", "apply-package", "-ProjectDir", $proj, "-PackageDir", $pkgDir, "-DryRun") -TimeoutSec 180
    $drOk = ($dr.ExitCode -eq 0 -and ((Get-Content -LiteralPath $probeFile -Raw) -match "old content") -and ((Get-ProjectVersionInfo -ProjectDir $proj).version -eq "3.0.0"))
    Add-Result -Name "Dry-run validates package and changes nothing" -Passed $drOk -Detail $(if ($drOk) { "exit=0, project untouched" } else { (($dr.StdOut + " " + $dr.StdErr).Trim().Substring(0, [Math]::Min(400, (($dr.StdOut + " " + $dr.StdErr).Trim()).Length))) })

    # --- 5. Tampered payload rejected ---
    $pkgTamper = Join-Path $tempRoot "pkg_tamper"
    Copy-Item -LiteralPath $pkgDir -Destination $pkgTamper -Recurse
    Add-Content -LiteralPath (Join-Path $pkgTamper "payload\app\Probe.php") -Value "// tampered"
    $tp = Run-PS -Script $engine -Arguments @("-Action", "apply-package", "-ProjectDir", $proj, "-PackageDir", $pkgTamper, "-DryRun") -TimeoutSec 120
    $tpOk = ($tp.ExitCode -ne 0 -and ($tp.StdOut -match "SHA-256 mismatch") -and ((Get-Content -LiteralPath $probeFile -Raw) -match "old content"))
    Add-Result -Name "Tampered payload file is rejected" -Passed $tpOk -Detail $(if ($tpOk) { "SHA-256 mismatch detected" } else { (($tp.StdOut + " " + $tp.StdErr).Trim().Substring(0, [Math]::Min(400, (($tp.StdOut + " " + $tp.StdErr).Trim()).Length))) })

    # --- 6. Bad signature rejected ---
    $pkgSig = Join-Path $tempRoot "pkg_badsig"
    Copy-Item -LiteralPath $pkgDir -Destination $pkgSig -Recurse
    Add-Content -LiteralPath (Join-Path $pkgSig "update_manifest.json") -Value " "
    $bs = Run-PS -Script $engine -Arguments @("-Action", "apply-package", "-ProjectDir", $proj, "-PackageDir", $pkgSig, "-DryRun") -TimeoutSec 120
    $bsOk = ($bs.ExitCode -ne 0 -and ($bs.StdOut -match "signature verification failed"))
    Add-Result -Name "Modified manifest fails RSA signature verification" -Passed $bsOk -Detail $(if ($bsOk) { "signature rejected" } else { (($bs.StdOut + " " + $bs.StdErr).Trim().Substring(0, [Math]::Min(400, (($bs.StdOut + " " + $bs.StdErr).Trim()).Length))) })

    # --- 7. Zip Slip rejected ---
    $evilZip = Join-Path $tempRoot "evil.zip"
    $za = [System.IO.Compression.ZipFile]::Open($evilZip, [System.IO.Compression.ZipArchiveMode]::Create)
    try {
        $entry = $za.CreateEntry("../evil.txt")
        $sw = New-Object System.IO.StreamWriter($entry.Open())
        $sw.Write("evil")
        $sw.Dispose()
    } finally { $za.Dispose() }
    $zs = Run-PS -Script $engine -Arguments @("-Action", "apply-zip", "-ProjectDir", $proj, "-PackageZip", $evilZip, "-DryRun") -TimeoutSec 120
    $zsOk = ($zs.ExitCode -ne 0 -and ($zs.StdOut -match "Unsafe path in ZIP"))
    Add-Result -Name "ZIP path traversal (zip slip) is rejected" -Passed $zsOk -Detail $(if ($zsOk) { "unsafe path blocked" } else { (($zs.StdOut + " " + $zs.StdErr).Trim().Substring(0, [Math]::Min(400, (($zs.StdOut + " " + $zs.StdErr).Trim()).Length))) })

    # --- 8. Protected path rejected ---
    $pkgProt = Join-Path $tempRoot "pkg_prot"
    New-Item -ItemType Directory -Force -Path (Join-Path $pkgProt "payload") | Out-Null
    Write-Utf8NoBom -Path (Join-Path $pkgProt "payload\.env") -Content "APP_KEY=evil"
    $protManifest = [PSCustomObject]@{
        manifest_version = 1; product = "System_qat"; package_id = "sq-3.1.0-evil"; version = "3.1.0"; min_version = "2.0.0";
        payload_root = "payload"; php_min = "8.2.0"; composer_changed = $false; requires_new_install = $false;
        migrations = @(); files = @([PSCustomObject]@{ path = ".env"; sha256 = (Get-Sha256Hex -Path (Join-Path $pkgProt "payload\.env")); size = 11; action = "modified" }); deleted = @()
    }
    Write-JsonFile -Path (Join-Path $pkgProt "update_manifest.json") -Object $protManifest
    $pr = Run-PS -Script $engine -Arguments @("-Action", "apply-package", "-ProjectDir", $proj, "-PackageDir", $pkgProt, "-DryRun") -TimeoutSec 120
    $prOk = ($pr.ExitCode -ne 0 -and ($pr.StdOut -match "environment secret file is protected"))
    Add-Result -Name "Protected path (.env) is rejected" -Passed $prOk -Detail $(if ($prOk) { ".env blocked" } else { (($pr.StdOut + " " + $pr.StdErr).Trim().Substring(0, [Math]::Min(400, (($pr.StdOut + " " + $pr.StdErr).Trim()).Length))) })

    # --- 9. Downgrade rejected ---
    $pkgDown = Join-Path $tempRoot "pkg_down"
    Copy-Item -LiteralPath $pkgDir -Destination $pkgDown -Recurse
    $mfDown = Read-JsonFile -Path (Join-Path $pkgDown "update_manifest.json")
    $mfDown.version = "2.9.0"
    Write-JsonFile -Path (Join-Path $pkgDown "update_manifest.json") -Object $mfDown
    $dn = Run-PS -Script $engine -Arguments @("-Action", "apply-package", "-ProjectDir", $proj, "-PackageDir", $pkgDown, "-DryRun") -TimeoutSec 120
    $dnOk = ($dn.ExitCode -ne 0 -and ($dn.StdOut -match "not newer than the installed version"))
    Add-Result -Name "Downgrade version is rejected" -Passed $dnOk -Detail $(if ($dnOk) { "downgrade blocked" } else { (($dn.StdOut + " " + $dn.StdErr).Trim().Substring(0, [Math]::Min(400, (($dn.StdOut + " " + $dn.StdErr).Trim()).Length))) })

    # --- 10. Full apply from ZIP (real backup, deploy, health check) ---
    $ap = Run-PS -Script $engine -Arguments @("-Action", "apply-zip", "-ProjectDir", $proj, "-PackageZip", $pkgZip) -TimeoutSec 600
    $verAfter = Get-ProjectVersionInfo -ProjectDir $proj
    $backupDir = ""
    if ($ap.StdOut -match "Backup\s*:\s*(.+)") { $backupDir = $Matches[1].Trim() }
    $apOk = ($ap.ExitCode -eq 0 -and ((Get-Content -LiteralPath $probeFile -Raw) -match "new content v2") -and (Test-Path -LiteralPath (Join-Path $proj "app\NewProbe.php")) -and -not (Test-Path -LiteralPath (Join-Path $proj "app\ObsoleteProbe.php")) -and $verAfter.version -eq "3.1.0" -and $backupDir -and (Test-Path -LiteralPath (Join-Path $backupDir "database_before.sql")) -and (Test-Path -LiteralPath (Join-Path $backupDir "manifest.json")) -and -not (Test-Path -LiteralPath (Join-Path $proj "storage\framework\down")))
    Add-Result -Name "Full update from ZIP: backup, deploy, health check, version" -Passed $apOk -Detail $(if ($apOk) { "version=$($verAfter.version), backup=$backupDir" } else { (($ap.StdOut + " " + $ap.StdErr).Trim().Substring(0, [Math]::Min(500, (($ap.StdOut + " " + $ap.StdErr).Trim()).Length))) })
    if (-not $apOk) { throw "Full apply test failed; cannot continue." }

    # --- 11. Backup verify, test-restore, manual backup, prune ---
    $bverify = Run-PS -Script (Join-Path $helpers "backup_manager.ps1") -Arguments @("-Action", "verify", "-ProjectDir", $proj, "-BackupDir", $backupDir) -TimeoutSec 120
    Add-Result -Name "Pre-update backup integrity verification" -Passed ($bverify.ExitCode -eq 0 -and ($bverify.StdOut -match "BACKUP_VERIFIED=True")) -Detail "verified"

    $btest = Run-PS -Script (Join-Path $helpers "backup_manager.ps1") -Arguments @("-Action", "test-restore", "-ProjectDir", $proj, "-BackupDir", $backupDir) -TimeoutSec 300
    Add-Result -Name "Backup restore test on temporary test database" -Passed ($btest.ExitCode -eq 0 -and ($btest.StdOut -match "DATABASE_TEST=True")) -Detail $(if ($btest.ExitCode -eq 0) { "test restore OK" } else { (($btest.StdOut + " " + $btest.StdErr).Trim()) })

    $mcreate = Run-PS -Script (Join-Path $helpers "backup_manager.ps1") -Arguments @("-Action", "create", "-ProjectDir", $proj, "-Type", "manual", "-Label", "automated test") -TimeoutSec 300
    $manualBackup = ""
    if ($mcreate.StdOut -match "BACKUP_DIR=(.+)") { $manualBackup = $Matches[1].Trim() }
    Add-Result -Name "Manual backup creation (files + DB + settings)" -Passed ($mcreate.ExitCode -eq 0 -and $manualBackup -and (Test-Path -LiteralPath $manualBackup)) -Detail ("dir=" + $manualBackup)

    $prune = Run-PS -Script (Join-Path $helpers "backup_manager.ps1") -Arguments @("-Action", "prune", "-ProjectDir", $proj) -TimeoutSec 120
    $latestCheck = Run-PS -Script (Join-Path $helpers "backup_manager.ps1") -Arguments @("-Action", "latest", "-ProjectDir", $proj) -TimeoutSec 120
    Add-Result -Name "Backup retention keeps at least one verified backup" -Passed ($prune.ExitCode -eq 0 -and $latestCheck.ExitCode -eq 0) -Detail (($prune.StdOut -replace "`r?`n", " ").Trim())

    # --- 12. Restore files from backup ---
    $rest = Run-PS -Script (Join-Path $helpers "backup_manager.ps1") -Arguments @("-Action", "restore", "-ProjectDir", $proj, "-BackupDir", $backupDir, "-RestoreFiles") -TimeoutSec 180
    $restOk = ($rest.ExitCode -eq 0 -and ((Get-Content -LiteralPath $probeFile -Raw) -match "old content") -and (Test-Path -LiteralPath (Join-Path $proj "app\ObsoleteProbe.php")) -and -not (Test-Path -LiteralPath (Join-Path $proj "app\NewProbe.php")))
    Add-Result -Name "Restore files from pre-update backup (add/modify/delete)" -Passed $restOk -Detail $(if ($restOk) { "files restored to previous state" } else { (($rest.StdOut + " " + $rest.StdErr).Trim()) })

    # --- 13. Migration failure -> rollback + maintenance mode ---
    New-Item -ItemType Directory -Force -Path (Join-Path $gitFix "database\migrations") | Out-Null
    Write-Utf8NoBom -Path (Join-Path $gitFix "database\migrations\2099_01_01_000000_sq_test_fail.php") -Content @"
<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
return new class extends Migration {
    public function up(): void { DB::statement('THIS IS NOT VALID SQL'); }
    public function down(): void { }
};
"@
    Write-Utf8NoBom -Path (Join-Path $gitFix "app\Probe.php") -Content "<?php`n// new content v3 broken migration`n"
    $mk2 = Run-PS -Script (Join-Path $helpers "make_patch.ps1") -Arguments @("-ProjectDir", $gitFix, "-Base", $baseHash, "-OutDir", $outDir, "-Name", "TestPkgBroken", "-Version", "3.1.1", "-MinVersion", "2.0.0", "-PrivateKeyPath", $privKey, "-NoExplorer") -TimeoutSec 180
    $pkgZip2 = Join-Path $outDir "TestPkgBroken.zip"
    if ($mk2.ExitCode -ne 0 -or -not (Test-Path -LiteralPath $pkgZip2)) { throw "Broken migration package build failed: $($mk2.StdOut)" }
    $mfail = Run-PS -Script $engine -Arguments @("-Action", "apply-zip", "-ProjectDir", $proj, "-PackageZip", $pkgZip2) -TimeoutSec 600
    $mfailOk = ($mfail.ExitCode -ne 0 -and ((Get-Content -LiteralPath $probeFile -Raw) -match "old content") -and (Test-Path -LiteralPath (Join-Path $proj "storage\framework\down")) -and ($mfail.StdOut -match "NOT restored automatically"))
    Add-Result -Name "Migration failure: files rolled back and maintenance mode stays on" -Passed $mfailOk -Detail $(if ($mfailOk) { "rolled back, DB backup kept, maintenance on" } else { (($mfail.StdOut + " " + $mfail.StdErr).Trim().Substring(0, [Math]::Min(500, (($mfail.StdOut + " " + $mfail.StdErr).Trim()).Length))) })
    [void](Invoke-PhpArtisan -PhpExe $phpExe -ProjectDir $proj -ArtisanArgs @("up") -TimeoutSec 60)

    # --- 14. Diagnostics redaction ---
    $secretLog = Join-Path $proj "storage\logs\laravel.log"
    Write-Utf8NoBom -Path $secretLog -Content "ERROR test APP_KEY=base64:VERYSECRETKEY12345`nDB_PASSWORD=mysecretpass`nAuthorization: Bearer abcdef123456`nghp_abcdef1234567890`npassword=hello123`n"
    $diagOut = Join-Path $tempRoot "diag"
    $diag = Run-PS -Script (Join-Path $helpers "diagnostics.ps1") -Arguments @("-ProjectDir", $proj, "-OutputDir", $diagOut, "-NoOpen") -TimeoutSec 180
    $diagFile = ""
    if ($diag.StdOut -match "DIAGNOSTIC_REPORT=(.+)") { $diagFile = $Matches[1].Trim() }
    $diagOk = $false
    if ($diag.ExitCode -eq 0 -and $diagFile -and (Test-Path -LiteralPath $diagFile)) {
        $report = Get-Content -LiteralPath $diagFile -Raw
        $diagOk = ($report -notmatch "VERYSECRETKEY12345") -and ($report -notmatch "mysecretpass") -and ($report -notmatch "abcdef123456") -and ($report -notmatch "ghp_abcdef1234567890") -and ($report -notmatch "hello123") -and ($report -match "REDACTED") -and ($report -match "PHP version") -and ($report -match "Application Version")
    }
    Add-Result -Name "Diagnostics report redacts secrets" -Passed $diagOk -Detail ("report=" + $diagFile)

    # --- 15. Recovery repair ---
    $rec = Run-PS -Script (Join-Path $helpers "recovery.ps1") -Arguments @("-Action", "repair", "-ProjectDir", $proj) -TimeoutSec 300
    $recOk = ($rec.ExitCode -eq 0 -and ($rec.StdOut -match "REPAIR_DONE=True"))
    Add-Result -Name "Recovery repair keeps system healthy" -Passed $recOk -Detail $(if ($recOk) { "repair done" } else { (($rec.StdOut + " " + $rec.StdErr).Trim()) })

    # --- 16. Launcher start / duplicate / stop ---
    if (-not $SkipLauncher) {
        $rtDir = Join-Path $proj "storage\app\runtime"
        Write-Utf8NoBom -Path (Join-Path $rtDir "launcher.env") -Content ("PROJECT_DIR=$proj`r`nPHP_EXE=$phpExe`r`nAPP_PORT=8123`r`nXAMPP_DIR=C:\xampp`r`n")
        $lstatus0 = Run-PS -Script (Join-Path $helpers "launcher.ps1") -Arguments @("-Action", "status", "-ProjectDir", $proj, "-NoUI") -TimeoutSec 90
        $lstart = Run-PS -Script (Join-Path $helpers "launcher.ps1") -Arguments @("-Action", "start", "-ProjectDir", $proj, "-NoBrowser", "-NoUI") -TimeoutSec 120
        $lstart2 = Run-PS -Script (Join-Path $helpers "launcher.ps1") -Arguments @("-Action", "start", "-ProjectDir", $proj, "-NoBrowser", "-NoUI") -TimeoutSec 90
        $lstatus1 = Run-PS -Script (Join-Path $helpers "launcher.ps1") -Arguments @("-Action", "status", "-ProjectDir", $proj, "-NoUI") -TimeoutSec 90
        $procCount = @(Get-CimInstance Win32_Process -Filter "Name='php.exe'" | Where-Object { $_.CommandLine -and $_.CommandLine.ToLowerInvariant().Replace("/", "\").Contains($proj.ToLowerInvariant()) -and $_.CommandLine -match ' -S ' }).Count
        $lstop = Run-PS -Script (Join-Path $helpers "launcher.ps1") -Arguments @("-Action", "stop", "-ProjectDir", $proj, "-NoUI") -TimeoutSec 90
        $lstatus2 = Run-PS -Script (Join-Path $helpers "launcher.ps1") -Arguments @("-Action", "status", "-ProjectDir", $proj, "-NoUI") -TimeoutSec 90
        $lOk = ($lstart.ExitCode -eq 0 -and ($lstart.StdOut -match "SERVER=STARTED") -and ($lstart2.ExitCode -eq 0) -and ($lstatus1.StdOut -match "SERVER=RUNNING") -and $procCount -eq 1 -and ($lstop.StdOut -match "SERVER=STOPPED") -and ($lstatus2.StdOut -match "SERVER=STOPPED"))
        Add-Result -Name "Launcher: start, duplicate prevention, status, stop" -Passed $lOk -Detail $(if ($lOk) { "started once, stopped cleanly" } else { ("start=" + $lstart.ExitCode + " status1=" + (($lstatus1.StdOut -replace "`r?`n", " ")) + " count=$procCount stop=" + $lstop.ExitCode + " status2=" + (($lstatus2.StdOut -replace "`r?`n", " "))) })
    }

    # --- 17. Client package builder ---
    if (-not $SkipClientPackage) {
        $clientOut = Join-Path $tempRoot "clientout"
        $instExe = @(Get-ChildItem -LiteralPath (Join-Path $projectSource "setup\installers") -Filter "xampp*.exe" -File -ErrorAction SilentlyContinue)
        $cpArgs = @("-OutDir", $clientOut, "-PackageName", "TestClientPkg", "-Version", "3.1.0")
        if ($instExe.Count -eq 0) { $cpArgs += "-AllowOnlineInstaller" }
        $cp = Run-PS -Script (Join-Path $projectSource "setup\make_client_package.ps1") -Arguments $cpArgs -TimeoutSec 1200
        $clientZip = Join-Path $clientOut "TestClientPkg.zip"
        $cpOk = ($cp.ExitCode -eq 0 -and (Test-Path -LiteralPath $clientZip))
        $cpDetail = ""
        if ($cpOk) {
            $z = [System.IO.Compression.ZipFile]::OpenRead($clientZip)
            try {
                $names = @($z.Entries | ForEach-Object { $_.FullName.Replace("\", "/") })
            } finally { $z.Dispose() }
            $hasEnv = @($names | Where-Object { $_ -eq "System_qat/.env" -or $_ -eq "System_qat/.env.testing" -or $_ -like "System_qat/setup/keys/*" -or $_ -like "System_qat/tests/*" -or $_ -like "System_qat/node_modules/*" -or $_ -like "System_qat/scripts/*" }).Count
            $hasKeyFiles = @($names | Where-Object { $_ -eq "System_qat/artisan" -or $_ -eq "System_qat/vendor/autoload.php" -or $_ -eq "System_qat/public/build/manifest.json" -or $_ -eq "System_qat/setup/helpers/update_engine.ps1" -or $_ -eq "System_qat/setup/update_public_key.xml" }).Count
            $cpOk = ($cpOk -and $hasEnv -eq 0 -and $hasKeyFiles -eq 5)
            $cpDetail = "entries=$($names.Count) forbidden=$hasEnv required=$hasKeyFiles"
        } else {
            $cpDetail = (($cp.StdOut + " " + $cp.StdErr).Trim().Substring(0, [Math]::Min(500, (($cp.StdOut + " " + $cp.StdErr).Trim()).Length)))
        }
        Add-Result -Name "Client package builder: content, exclusions, validation" -Passed ([bool]$cpOk) -Detail $cpDetail
    }
}
catch {
    Add-Result -Name "Test harness error" -Passed $false -Detail $_.Exception.Message
}
finally {
    try {
        foreach ($proc in (Get-CimInstance Win32_Process -Filter "Name='php.exe'" -ErrorAction SilentlyContinue)) {
            if ($proc.CommandLine -and $proc.CommandLine.ToLowerInvariant().Replace("/", "\").Contains($tempRoot.ToLowerInvariant())) {
                try { Stop-Process -Id $proc.ProcessId -Force -ErrorAction SilentlyContinue } catch { }
            }
        }
        foreach ($proc in (Get-CimInstance Win32_Process -Filter "Name='cmd.exe'" -ErrorAction SilentlyContinue)) {
            if ($proc.CommandLine -and $proc.CommandLine.ToLowerInvariant().Replace("/", "\").Contains($tempRoot.ToLowerInvariant())) {
                try { Stop-Process -Id $proc.ProcessId -Force -ErrorAction SilentlyContinue } catch { }
            }
        }
    } catch { }
    if ($startedMysqlPid -gt 0) {
        try { Stop-Process -Id $startedMysqlPid -Force -ErrorAction SilentlyContinue } catch { }
    }
    try { Remove-Item -LiteralPath $tempRoot -Recurse -Force -ErrorAction SilentlyContinue } catch { }
}

$passed = @($results | Where-Object { $_.Passed }).Count
$failed = @($results | Where-Object { -not $_.Passed }).Count
Write-Output ""
Write-Output "============================================================"
Write-Output "  TOTAL=$($results.Count) PASSED=$passed FAILED=$failed"
Write-Output "============================================================"
if ($ResultFile) {
    $obj = [PSCustomObject]@{
        generated_at = (Get-Date).ToString("o")
        os = [System.Environment]::OSVersion.VersionString
        powershell = $PSVersionTable.PSVersion.ToString()
        mysql_port = $MysqlPort
        total = $results.Count
        passed = $passed
        failed = $failed
        tests = $results.ToArray()
    }
    Write-JsonFile -Path $ResultFile -Object $obj
}
if ($failed -gt 0) { exit 1 } else { exit 0 }
