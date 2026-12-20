<#
.SYNOPSIS
System_qat - Recovery Tool (repair, restore-latest, restore-backup, status).

repair          Recreates missing runtime folders, storage link, clears caches and checks health.
                Non-destructive: does not overwrite .env, files or database.
restore-latest  Restores the newest verified backup (files by default).
restore-backup  Restores a specific backup folder (-BackupDir).
Database restore always requires -RestoreDatabase -ConfirmDatabaseRestore and warns that
transactions made after the backup will be lost.
#>
param(
    [Parameter(Mandatory = $true)]
    [ValidateSet("repair", "restore-latest", "restore-backup", "status")]
    [string]$Action,
    [string]$ProjectDir = "",
    [string]$SetupDir = "",
    [string]$BackupDir = "",
    [switch]$RestoreFiles,
    [switch]$RestoreDatabase,
    [switch]$ConfirmDatabaseRestore,
    [switch]$DryRun
)

$ErrorActionPreference = "Stop"
. (Join-Path $PSScriptRoot "common_lib.ps1")
. (Join-Path $PSScriptRoot "backup_lib.ps1")

try {
    if (-not $SetupDir) { $SetupDir = Split-Path -Parent $PSScriptRoot }
    $ProjectDir = Find-ProjectDir -Hint $ProjectDir -ScriptDir $PSScriptRoot
    if (-not $ProjectDir) { throw "System_qat project folder was not found." }
    $phpExe = Get-ProjectPhpExe -ProjectDir $ProjectDir -SetupDir $SetupDir
    if (-not $phpExe) { throw "PHP 8.2+ was not found." }
    if ($DryRun) {
        # Dry run must not create files or folders inside the project.
        Set-LogFile -Path (Join-Path $env:TEMP ("sq_recovery_dryrun_" + (Get-Date -Format "yyyyMMdd_HHmmss") + ".log"))
    } else {
        $logDir = Join-Path $ProjectDir "storage\logs"
        if (-not (Test-Path -LiteralPath $logDir)) { New-Item -ItemType Directory -Force -Path $logDir | Out-Null }
        Set-LogFile -Path (Join-Path $logDir "recovery.log")
    }

    switch ($Action) {
        "status" {
            $vi = Get-ProjectVersionInfo -ProjectDir $ProjectDir
            Write-Output "VERSION=$($vi.version)"
            Write-Output "PROJECT=$ProjectDir"
            $health = Invoke-External -FilePath $phpExe -ArgumentList @((Join-Path $PSScriptRoot "db_helper.php"), "health-check", $ProjectDir) -WorkingDirectory $ProjectDir -TimeoutSec 60
            Write-Output ("HEALTH=" + $(if ($health.ExitCode -eq 0) { "OK" } else { "FAILED: " + (($health.StdOut + " " + $health.StdErr).Trim()) }))
            $latest = Get-LatestValidBackup -ProjectDir $ProjectDir
            if ($latest) { Write-Output "LATEST_BACKUP=$($latest.BackupDir)" } else { Write-Output "LATEST_BACKUP=none" }
            exit 0
        }
        "repair" {
            Write-Log "Recovery repair started for $ProjectDir"
            if ($DryRun) { Write-Log "DRY RUN: repair actions planned only." }
            $dirs = @("storage\logs", "storage\framework\cache\data", "storage\framework\sessions", "storage\framework\views", "storage\app\private", "storage\app\public", "storage\app\runtime", "bootstrap\cache")
            foreach ($d in $dirs) {
                $full = Join-Path $ProjectDir $d
                if (-not (Test-Path -LiteralPath $full)) {
                    Write-Log "Creating missing folder: $d"
                    if (-not $DryRun) { New-Item -ItemType Directory -Force -Path $full | Out-Null }
                }
                if (-not $DryRun -and -not (Test-WritableDirectory -Path $full)) { Write-Log "Folder is not writable: $d" "WARN" }
            }
            $envFile = Join-Path $ProjectDir ".env"
            $envExample = Join-Path $ProjectDir ".env.example"
            if (-not (Test-Path -LiteralPath $envFile)) {
                if (Test-Path -LiteralPath $envExample) {
                    Write-Log "Creating .env from .env.example (local defaults)."
                    if (-not $DryRun) {
                        Copy-Item -LiteralPath $envExample -Destination $envFile -Force
                        $helper = Join-Path $PSScriptRoot "db_helper.php"
                        [void](Invoke-External -FilePath $phpExe -ArgumentList @($helper, "init-local-env", $ProjectDir, "root", "", "8000") -WorkingDirectory $ProjectDir -TimeoutSec 60)
                    }
                } else { Write-Log ".env and .env.example are both missing." "WARN" }
            }
            if (-not $DryRun) {
                $hasKey = $true
                $st = Invoke-External -FilePath $phpExe -ArgumentList @((Join-Path $PSScriptRoot "db_helper.php"), "get-safe-info", $ProjectDir) -WorkingDirectory $ProjectDir -TimeoutSec 30
                if ($st.ExitCode -eq 0) {
                    foreach ($line in ($st.StdOut -split "`r?`n")) {
                        if ($line -match '^HAS_APP_KEY=0$') { $hasKey = $false }
                    }
                }
                if (-not $hasKey) {
                    $r = Invoke-PhpArtisan -PhpExe $phpExe -ProjectDir $ProjectDir -ArtisanArgs @("key:generate", "--force") -TimeoutSec 120
                    if ($r.ExitCode -ne 0) { Write-Log "key:generate failed: $(($r.StdOut + ' ' + $r.StdErr).Trim())" "WARN" }
                }
                $link = Join-Path $ProjectDir "public\storage"
                if (-not (Test-Path -LiteralPath $link)) {
                    $r = Invoke-PhpArtisan -PhpExe $phpExe -ProjectDir $ProjectDir -ArtisanArgs @("storage:link") -TimeoutSec 120
                    Write-Log "storage:link exit code $($r.ExitCode)"
                }
                foreach ($cmd in @("optimize:clear", "config:cache", "view:cache")) {
                    $r = Invoke-PhpArtisan -PhpExe $phpExe -ProjectDir $ProjectDir -ArtisanArgs @($cmd) -TimeoutSec 300
                    Write-Log "artisan $cmd exit code $($r.ExitCode)"
                }
                $health = Invoke-External -FilePath $phpExe -ArgumentList @((Join-Path $PSScriptRoot "db_helper.php"), "health-check", $ProjectDir) -WorkingDirectory $ProjectDir -TimeoutSec 60
                if ($health.ExitCode -eq 0) { Write-Log "Health check: OK" } else { Write-Log ("Health check failed: " + (($health.StdOut + " " + $health.StdErr).Trim())) "FAILED" }
            }
            Write-Output "REPAIR_DONE=True"
            exit 0
        }
        "restore-latest" {
            $latest = Get-LatestValidBackup -ProjectDir $ProjectDir
            if (-not $latest) { throw "No verified backup was found." }
            $BackupDir = $latest.BackupDir
        }
    }

    if ($Action -eq "restore-backup" -or $Action -eq "restore-latest") {
        if (-not $BackupDir) { throw "-BackupDir is required for restore-backup." }
        $doFiles = $RestoreFiles.IsPresent
        if (-not $doFiles -and -not $RestoreDatabase) { $doFiles = $true }
        if ($DryRun) { Write-Output "DRY_RUN=True" }
        if ($doFiles) {
            $r = Restore-FilesFromBackup -ProjectDir $ProjectDir -BackupDir $BackupDir -DryRun:$DryRun
            Write-Output "FILES_RESTORED=$(@($r.Restored).Count)"
            Write-Output "FILES_REMOVED=$(@($r.Removed).Count)"
        }
        if ($RestoreDatabase) {
            $r = Restore-DatabaseFromBackup -ProjectDir $ProjectDir -SetupDir $SetupDir -PhpExe $phpExe -BackupDir $BackupDir -ConfirmDatabaseRestore:$ConfirmDatabaseRestore -DryRun:$DryRun
            Write-Output "DATABASE_RESTORED=$(-not $r.DryRun)"
        }
        exit 0
    }
} catch {
    Write-Output ("[FAILED] " + $_.Exception.Message)
    exit 1
}
