<#
.SYNOPSIS
System_qat - Generate developer update-signing keys (RSA 2048, XML format).

Private key output: setup\keys\update_private_key.xml (never distribute, git-ignored)
Public key output:  setup\update_public_key.xml (distributed inside client package)

Usage:
  powershell -NoProfile -ExecutionPolicy Bypass -File setup\helpers\generate_signing_keys.ps1
  ... -Force   overwrite existing keys
#>
param(
    [string]$SetupDir = "",
    [switch]$Force
)
$ErrorActionPreference = "Stop"
. (Join-Path $PSScriptRoot "common_lib.ps1")
if (-not $SetupDir) { $SetupDir = Split-Path -Parent $PSScriptRoot }
$keysDir = Join-Path $SetupDir "keys"
$privPath = Join-Path $keysDir "update_private_key.xml"
$pubPath = Join-Path $SetupDir "update_public_key.xml"

if ((Test-Path -LiteralPath $privPath) -and -not $Force) {
    Write-Output "Keys already exist: $privPath"
    Write-Output "Use -Force only if you intend to rotate keys and redistribute the new client package."
    exit 2
}
New-Item -ItemType Directory -Force -Path $keysDir | Out-Null
$rsa = New-Object System.Security.Cryptography.RSACryptoServiceProvider(2048)
try {
    $privXml = $rsa.ToXmlString($true)
    $pubXml = $rsa.ToXmlString($false)
} finally {
    $rsa.Dispose()
}
Write-Utf8NoBom -Path $privPath -Content $privXml
Write-Utf8NoBom -Path $pubPath -Content $pubXml
try { & icacls.exe $privPath /inheritance:r /grant:r "$($env:USERNAME):(F)" /grant:r "SYSTEM:(F)" 2>&1 | Out-Null } catch { }
Write-Output "PRIVATE_KEY=$privPath (keep secret, never send to clients)"
Write-Output "PUBLIC_KEY=$pubPath (ship inside client package)"
exit 0
