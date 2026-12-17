<#
.SYNOPSIS
Compatibility shim: forwards github_update.ps1 calls to the unified update engine.
#>
param(
    [string]$ProjectDir = "",
    [string]$Repo = "",
    [string]$Branch = "",
    [switch]$DryRun
)
$ErrorActionPreference = "Stop"
$engine = Join-Path $PSScriptRoot "update_engine.ps1"
$argsList = @("-NoProfile", "-ExecutionPolicy", "Bypass", "-File", $engine, "-Action", "apply-github")
if ($ProjectDir) { $argsList += @("-ProjectDir", $ProjectDir) }
if ($Repo) { $argsList += @("-Repo", $Repo) }
if ($Branch) { $argsList += @("-Branch", $Branch) }
if ($DryRun) { $argsList += "-DryRun" }
& powershell.exe @argsList
exit $LASTEXITCODE
