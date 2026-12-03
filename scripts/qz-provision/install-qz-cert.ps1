<#
.SYNOPSIS
    Pre-trusts the PolyBag QZ Tray signing certificate on a Windows workstation.

.DESCRIPTION
    Makes QZ Tray silently trust requests signed by PolyBag, removing the
    "Allow / Block" prompt that otherwise appears the first time each browser
    session talks to QZ Tray.

    Mechanism: downloads PolyBag's signing certificate to override.crt in the
    QZ Tray install directory, which QZ Tray trusts as a signing anchor for all
    users. Applied on QZ Tray restart, and kept across QZ Tray upgrades.

    Must be run as Administrator (writes under Program Files).

.PARAMETER Url
    The PolyBag site base URL, e.g. https://acme.polybag.app
    The signing certificate is fetched from <Url>/qz-certificate.pem

.PARAMETER QzDir
    QZ Tray install directory. Defaults to "C:\Program Files\QZ Tray".

.EXAMPLE
    .\install-qz-cert.ps1 -Url https://acme.polybag.app
#>

[CmdletBinding()]
param(
    # Defaults to the placeholder below; the app bakes the real URL in when the
    # script is downloaded from Workstation Settings. Pass -Url to override.
    [string]$Url = "__POLYBAG_URL__",

    [string]$QzDir = "C:\Program Files\QZ Tray",

    # Skip TLS validation when downloading the certificate. Only for local testing
    # against a self-signed site (e.g. a Valet/.test dev site). Never use in production.
    [switch]$Insecure
)

$ErrorActionPreference = "Stop"

function Write-Info { param($m) Write-Host "[INFO]  $m" -ForegroundColor Cyan }
function Write-Ok   { param($m) Write-Host "[OK]    $m" -ForegroundColor Green }
function Write-Err  { param($m) Write-Host "[ERROR] $m" -ForegroundColor Red }

# Validate by shape, not by the placeholder literal: the app bakes the URL by
# replacing every copy of the placeholder token in this file, so a guard comparing
# against that token would itself be rewritten and always match.
if ($Url -notmatch '^https?://') {
    Write-Err "No PolyBag URL set. Run with -Url https://your-site.example.com"
    Write-Err "(or download this script from the app's Workstation Settings page)."
    exit 1
}

# --- Pre-flight ---------------------------------------------------------------

$isAdmin = ([Security.Principal.WindowsPrincipal] `
    [Security.Principal.WindowsIdentity]::GetCurrent()
).IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)

if (-not $isAdmin) {
    Write-Err "Must be run as Administrator (writes under Program Files)."
    Write-Err "Right-click PowerShell -> Run as administrator, then re-run."
    exit 1
}

if (-not (Test-Path $QzDir)) {
    Write-Err "QZ Tray not found at '$QzDir'. Install QZ Tray first (https://qz.io/download/)"
    Write-Err "or pass -QzDir with the correct path."
    exit 1
}

$certUrl = "$($Url.TrimEnd('/'))/qz-certificate.pem"
$overrideCrt = Join-Path $QzDir "override.crt"
# Download to a temporary file first, so a failed or bad download never replaces
# a working override.crt.
$certPath = Join-Path $env:TEMP "polybag-qz-$([guid]::NewGuid()).crt"

# --- Fetch certificate --------------------------------------------------------

Write-Info "Downloading signing certificate from $certUrl"
if ($Insecure) {
    Write-Info "TLS validation disabled (-Insecure) - local testing only."
    # PowerShell 5.1's Invoke-WebRequest is unreliable against self-signed /
    # private-CA certs (e.g. a Valet .test site) even with a validation callback;
    # curl.exe (ships with Windows 10 1803+) handles them reliably.
    if (-not (Get-Command curl.exe -ErrorAction SilentlyContinue)) {
        Write-Err "curl.exe not found; it is required for -Insecure downloads."
        exit 1
    }
    $curlOut = & curl.exe -fsSL --insecure $certUrl -o $certPath 2>&1
    if ($LASTEXITCODE -ne 0) {
        Write-Err "Failed to download certificate: curl exited ${LASTEXITCODE}: $curlOut"
        exit 1
    }
} else {
    # Enable TLS 1.2 (+1.3 where available); older PS 5.1 defaults can be too old.
    [Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12
    try { [Net.ServicePointManager]::SecurityProtocol = [Net.ServicePointManager]::SecurityProtocol -bor [Net.SecurityProtocolType]::Tls13 } catch {}
    try {
        Invoke-WebRequest -Uri $certUrl -OutFile $certPath -UseBasicParsing
    } catch {
        Write-Err "Failed to download certificate: $($_.Exception.Message)"
        exit 1
    }
}

if ((Get-Content $certPath -Raw) -notmatch "BEGIN CERTIFICATE") {
    Remove-Item $certPath -Force -ErrorAction SilentlyContinue
    Write-Err "Downloaded file is not a PEM certificate. Check the URL: $certUrl"
    exit 1
}

# --- Trust as a signing anchor (override.crt) ---------------------------------

# QZ Tray trusts <install dir>\override.crt as a signing anchor, suppressing its
# Allow/Block prompt for every user. It is the file QZ Tray's own Site Manager
# writes, and QZ Tray upgrades copy over the install directory without deleting
# it. (authcert.override in qz-tray.properties does the same job, but an upgrade
# rewrites that file and drops the line.) Read at QZ Tray startup, so the restart
# below applies it.
if (Test-Path $overrideCrt) {
    Write-Info "Replacing the existing override.crt; QZ Tray will no longer trust the certificate it held."
}
# Copy, not move: a copy takes the install directory's permissions, while a moved
# file keeps the elevated user's TEMP permissions, which QZ Tray cannot read.
Copy-Item -Path $certPath -Destination $overrideCrt -Force
Remove-Item $certPath -Force -ErrorAction SilentlyContinue
Write-Ok "Certificate saved to $overrideCrt"

# --- Restart QZ Tray (applies override.crt) -----------------------------------

Write-Info "Restarting QZ Tray to apply trust..."

# Match QZ Tray by where it runs from, not by process name: the running app is
# the bundled runtime's javaw.exe (<install dir>\runtime\bin), so stopping
# "qz-tray" left it alive and the new trust was never loaded. Wait for the old
# copy to exit before starting.
$qzRoot = [System.IO.Path]::GetFullPath($QzDir).TrimEnd('\') + '\'
function Get-QzProcesses {
    @(Get-Process -ErrorAction SilentlyContinue | Where-Object {
        $_.Path -and $_.Path.StartsWith($qzRoot, [System.StringComparison]::OrdinalIgnoreCase)
    })
}

$running = Get-QzProcesses
if ($running.Count -gt 0) {
    $running | Stop-Process -Force -ErrorAction SilentlyContinue
    $running | Wait-Process -Timeout 20 -ErrorAction SilentlyContinue
}

if ((Get-QzProcesses).Count -gt 0) {
    Write-Info "QZ Tray did not stop. Quit it from the tray icon and start it again to apply trust."
} else {
    $exe = Join-Path $QzDir "qz-tray.exe"
    if (Test-Path $exe) {
        # This script runs elevated. Launching through explorer.exe starts QZ Tray
        # as the signed-in user instead of as Administrator.
        Start-Process -FilePath "explorer.exe" -ArgumentList "`"$exe`""

        $deadline = (Get-Date).AddSeconds(30)
        while ((Get-QzProcesses).Count -eq 0 -and (Get-Date) -lt $deadline) {
            Start-Sleep -Seconds 1
        }

        if ((Get-QzProcesses).Count -gt 0) {
            Write-Ok "QZ Tray restarted."
        } else {
            Write-Info "QZ Tray did not start. Start it from the Start menu to apply trust."
        }
    } else {
        Write-Info "qz-tray.exe not found at '$exe'. Start QZ Tray manually to apply trust."
    }
}

Write-Host ""
Write-Ok "Done. PolyBag is now a trusted signer for this workstation (all users)."
Write-Info "Restart your browser to apply. If the prompt still appears, restart the workstation."
