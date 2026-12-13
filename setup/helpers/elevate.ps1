<#
.SYNOPSIS
Restart a script with Administrator rights (UAC prompt).
No console window is opened twice: the caller exits after this script returns.
#>

param(
    [Parameter(Mandatory = $true)][string]$Target,
    [string]$WorkingDirectory = ""
)

if (-not (Test-Path $Target)) {
    Write-Output "TARGET_MISSING=$Target"
    exit 2
}
if (-not $WorkingDirectory) { $WorkingDirectory = Split-Path -Parent $Target }

try {
    $args = @("/c", "`"`"$Target`"`"")
    Start-Process -FilePath "cmd.exe" -ArgumentList $args -WorkingDirectory $WorkingDirectory -Verb RunAs | Out-Null
    Write-Output "ELEVATED_STARTED"
    exit 0
} catch {
    Write-Output "ELEVATION_CANCELLED"
    exit 1
}
