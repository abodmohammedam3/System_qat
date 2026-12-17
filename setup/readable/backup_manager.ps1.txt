<#
.SYNOPSIS
System_qat - Backup Manager CLI (create, verify, restore, prune, list, test-restore, latest).

Examples:
  powershell -NoProfile -ExecutionPolicy Bypass -File setup\helpers\backup_manager.ps1 -Action create -Type manual -Label "Before change"
  powershell -NoProfile -ExecutionPolicy Bypass -File setup\helpers\backup_manager.ps1 -Action verify -BackupDir "C:\...\storage\backups\updates\update_..."
  powershell -NoProfile -ExecutionPolicy Bypass -File setup\helpers\backup_manager.ps1 -Action restore -BackupDir "..." -RestoreFiles
  powershell -NoProfile -ExecutionPolicy Bypass -File setup\helpers\backup_manager.ps1 -Action restore -BackupDir "..." -RestoreDatabase -ConfirmDatabaseRestore
#>
param(
    [Parameter(Mandatory = $true)]
    [ValidateSet("create", "verify", "restore", "prune", "list", "test-restore", "latest")]
    [string]$Action,
    [string]$ProjectDir = "",
    [string]$SetupDir = "",
    [string]$BackupDir = "",
    [string]$Type = "manual",
    [string]$Label = "",
    [switch]$NoDatabase,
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
    if (-not $ProjectDir) { throw "System_qat project folder was not found. Pass -ProjectDir." }
    $phpExe = Get-ProjectPhpExe -ProjectDir $ProjectDir -SetupDir $SetupDir
    if (-not $phpExe) { throw "PHP 8.2+ was not found." }

    switch ($Action) {
        "create" {
            if ($Type -eq "manual" -or $Type -eq "full") {
                $r = New-FullBackup -ProjectDir $ProjectDir -SetupDir $SetupDir -PhpExe $phpExe -Type $Type -Label $Label -IncludeDatabase (-not $NoDatabase)
            } else {
                throw "Unsupported backup type for CLI: $Type"
            }
            Write-Output "BACKUP_DIR=$($r.BackupDir)"
            Write-Output "BACKUP_VERIFIED=$($r.Manifest.verified)"
            Write-Output "BACKUP_FILES=$($r.Manifest.files.file_count)"
            if ($r.Manifest.database.included) { Write-Output "BACKUP_DATABASE=$($r.Manifest.database.file)" }
            exit 0
        }
        "verify" {
            if (-not $BackupDir) { throw "-BackupDir is required." }
            $r = Test-BackupIntegrity -BackupDir $BackupDir
            if ($r.Verified) { Write-Output "BACKUP_VERIFIED=True" } else { Write-Output "BACKUP_VERIFIED=False"; foreach ($e in $r.Errors) { Write-Output "ERROR=$e" } }
            if ($r.Verified) { exit 0 } else { exit 1 }
        }
        "test-restore" {
            if (-not $BackupDir) {
                $latest = Get-LatestValidBackup -ProjectDir $ProjectDir
                if (-not $latest) { throw "No backup found." }
                $BackupDir = $latest.BackupDir
            }
            $r = Test-BackupRestore -ProjectDir $ProjectDir -SetupDir $SetupDir -PhpExe $phpExe -BackupDir $BackupDir
            Write-Output "RESTORE_TEST_VERIFIED=$($r.Verified)"
            Write-Output "FILES_TEST=$($r.FilesTest)"
            Write-Output "DATABASE_TEST=$($r.DatabaseTest)"
            foreach ($e in $r.Errors) { Write-Output "ERROR=$e" }
            if ($r.Verified) { exit 0 } else { exit 1 }
        }
        "restore" {
            if (-not $BackupDir) { throw "-BackupDir is required." }
            if (-not $RestoreFiles -and -not $RestoreDatabase) { throw "Choose -RestoreFiles and/or -RestoreDatabase. Database restore also needs -ConfirmDatabaseRestore." }
            Write-Output "WARNING: Database restore replaces current data with the backup snapshot and discards newer transactions."
            if ($RestoreFiles) {
                $r = Restore-FilesFromBackup -ProjectDir $ProjectDir -BackupDir $BackupDir -DryRun:$DryRun
                Write-Output "FILES_RESTORED=$(@($r.Restored).Count)"
                Write-Output "FILES_REMOVED=$(@($r.Removed).Count)"
                if ($DryRun) { Write-Output "DRY_RUN=True" }
            }
            if ($RestoreDatabase) {
                $r = Restore-DatabaseFromBackup -ProjectDir $ProjectDir -SetupDir $SetupDir -PhpExe $phpExe -BackupDir $BackupDir -ConfirmDatabaseRestore:$ConfirmDatabaseRestore -DryRun:$DryRun
                Write-Output "DATABASE_RESTORED=$(-not $r.DryRun)"
                if ($DryRun) { Write-Output "DRY_RUN=True" }
            }
            exit 0
        }
        "prune" {
            $r = Invoke-BackupPrune -ProjectDir $ProjectDir -SetupDir $SetupDir
            Write-Output "KEPT=$($r.Kept)"
            Write-Output "DELETED=$(@($r.Deleted).Count)"
            foreach ($d in $r.Deleted) { Write-Output "DELETED_DIR=$d" }
            exit 0
        }
        "list" {
            foreach ($b in @(Get-BackupList -ProjectDir $ProjectDir)) {
                Write-Output ("{0} | {1} | {2} | verified={3} | db={4}" -f $b.CreatedAt, $b.Type, $b.BackupDir, $b.Verified, $b.HasDatabase)
            }
            exit 0
        }
        "latest" {
            $b = Get-LatestValidBackup -ProjectDir $ProjectDir
            if (-not $b) { Write-Output "NO_BACKUP"; exit 1 }
            Write-Output "LATEST_BACKUP=$($b.BackupDir)"
            exit 0
        }
    }
} catch {
    $msg = $_.Exception.Message
    Write-Output "[FAILED] $msg"
    exit 1
}
