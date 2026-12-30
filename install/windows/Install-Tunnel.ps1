<#
.SYNOPSIS
    Opens a school's EduTrust to the outside world through a Cloudflare Tunnel.

.DESCRIPTION
    For the technician, on the school's computer, in PowerShell opened as
    administrator, after the tunnel and its public hostname were made in the
    Cloudflare dashboard (see the README, "The tunnel").

      1. Checks that EduTrust opens on this computer.
      2. Finds cloudflared, or says where to get it (-InstallCloudflared fetches
         it, with winget when this Windows has it).
      3. Installs the cloudflared Windows service with the tunnel's token, set
         to start with Windows and to start again after a crash.
      4. Writes APP_URL (https://<hostname>/<path>) and TRUSTED_PROXIES in .env,
         keeping a copy of the old one, and clears the saved configuration
         (the same as php artisan config:clear).
      5. Opens https://<hostname>/<path>/login from here and checks it answers
         200 with links in https.

    Safe to run twice: what is already right is left alone. A service with
    another tunnel is only replaced with -Replace.

    EdutrustPay reporting does not need the tunnel: the school sends its reports
    out over ordinary HTTPS.

.EXAMPLE
    powershell -ExecutionPolicy Bypass -File C:\EduTrust\app\install\windows\Install-Tunnel.ps1 -Hostname st-joseph.i-nnovapos.uk

    Asks for the token, which is then not kept in the history of PowerShell.

.EXAMPLE
    ...\Install-Tunnel.ps1 -Hostname st-joseph.i-nnovapos.uk -TestOnly

    Only the checks: is EduTrust reachable on the tunnel, with https links.

.EXAMPLE
    ...\Install-Tunnel.ps1 -Hostname st-joseph.i-nnovapos.uk -Token eyJh... -DryRun

    Says what it would do, and changes nothing.
#>
[CmdletBinding()]
param(
    # The public hostname made in Cloudflare, such as st-joseph.i-nnovapos.uk
    [string] $Hostname = '',
    # The token Cloudflare shows for the tunnel. Asked for when left out.
    [string] $Token = '',
    # Or a text file holding it (deleted by you afterwards).
    [string] $TokenFile = '',
    # The path EduTrust is served at on this computer: '' with the Windows
    # installer, '/edutrustshsm/public' on XAMPP. Found by itself when left out.
    [string] $BasePath = 'auto',
    # Where the tunnel leads on this computer. Found by itself when left out.
    [string] $LocalUrl = '',
    # The folder of EduTrust's code. Found by itself when left out.
    [string] $App = '',
    # Fetch and install cloudflared when it is missing.
    [switch] $InstallCloudflared,
    # Replace a cloudflared service that runs another tunnel.
    [switch] $Replace,
    # Only check that the tunnel works; change nothing.
    [switch] $TestOnly,
    # Say what would be done, change nothing.
    [Alias('WhatIf')]
    [switch] $DryRun,
    # How long to wait for the tunnel to connect after the service starts.
    [int] $WaitSeconds = 90
)

. (Join-Path $PSScriptRoot 'EduTrust.Common.ps1')
trap { Write-Stop $_; exit 1 }

$ServiceName = 'Cloudflared'
$WingetId = 'Cloudflare.cloudflared'
$DownloadPage = 'https://developers.cloudflare.com/cloudflare-one/connections/connect-networks/downloads/'
$MsiUrl = 'https://github.com/cloudflare/cloudflared/releases/latest/download/cloudflared-windows-amd64.msi'

function Write-Would([string] $Text) { Write-Host "   [dry run] would $Text" -ForegroundColor Magenta }

# --------------------------------------------------------------- what is here

# The public hostname alone, whatever was pasted: https://x.y/edutrust/public -> x.y
function ConvertTo-Hostname([string] $Text) {
    $name = $Text.Trim().ToLowerInvariant() -replace '^[a-z]+://', ''
    $name = ($name -split '[/?#]')[0].TrimEnd('.')
    if ($name -notmatch '^(?=.{4,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]$') {
        throw "'$Text' is not a hostname. Give the public hostname made in Cloudflare, such as st-joseph.i-nnovapos.uk"
    }
    return $name
}

# How EduTrust is served here: the Windows installer serves its public folder
# at the root, XAMPP serves the whole folder under htdocs.
function Get-Serving([string] $AppFolder) {
    $folder = Split-Path -Parent $AppFolder
    $settingsFile = Join-Path $folder 'config\install.json'
    if (Test-Path -LiteralPath $settingsFile) {
        $settings = [IO.File]::ReadAllText($settingsFile) | ConvertFrom-Json
        $port = 80
        if ($settings.PSObject.Properties['webPort']) { $port = [int] $settings.webPort }
        $trial = $settings.PSObject.Properties['trial'] -and [bool] $settings.trial
        return @{ Kind = 'installer'; Path = ''; Port = $port; Trial = $trial; Folder = $folder }
    }
    $htdocs = [regex]::Match($AppFolder, '\\htdocs\\(.+)$', 'IgnoreCase')
    if ($htdocs.Success) {
        return @{ Kind = 'xampp'; Path = '/' + $htdocs.Groups[1].Value.Replace('\', '/').Trim('/') + '/public'; Port = 80; Trial = $false; Folder = '' }
    }
    return @{ Kind = 'other'; Path = ''; Port = 80; Trial = $false; Folder = '' }
}

function ConvertTo-BasePath([string] $Path) {
    $path = $Path.Trim().Replace('\', '/').Trim('/')
    if ($path -eq '') { return '' }
    return "/$path"
}

# Answer code and body of a page, with curl: it says plainly what failed.
function Get-Page([string] $Url, [int] $Seconds = 20) {
    $file = [IO.Path]::GetTempFileName()
    try {
        $code = & $Curl -s -o $file -w '%{http_code}' --max-time $Seconds --noproxy 'localhost,127.0.0.1' $Url 2>$null
        $body = ''
        if (Test-Path -LiteralPath $file) { $body = [IO.File]::ReadAllText($file) }
        return @{ Code = [int] "0$code"; Body = $body }
    } finally { Remove-Item -LiteralPath $file -Force -ErrorAction SilentlyContinue }
}

# ---------------------------------------------------------------- cloudflared

function Find-Cloudflared {
    $command = Get-Command cloudflared.exe -ErrorAction SilentlyContinue | Select-Object -First 1
    if ($command) { return $command.Source }
    foreach ($place in "${env:ProgramFiles(x86)}\cloudflared\cloudflared.exe", "$env:ProgramFiles\cloudflared\cloudflared.exe", "$env:LOCALAPPDATA\Microsoft\WinGet\Links\cloudflared.exe") {
        if ($place -and (Test-Path -LiteralPath $place)) { return $place }
    }
    return $null
}

function Install-Cloudflared {
    $winget = Get-Command winget.exe -ErrorAction SilentlyContinue | Select-Object -First 1
    if ($winget) {
        Invoke-Program $winget.Source @('install', '--id', $WingetId, '--exact', '--scope', 'machine', '--silent', '--accept-source-agreements', '--accept-package-agreements') 'Installing cloudflared with winget'
        return
    }
    # No winget (older Windows 10): Cloudflare's own installer, accepted only
    # when it carries Cloudflare's valid signature.
    $msi = Join-Path $env:TEMP 'cloudflared-windows-amd64.msi'
    Invoke-Program $Curl @('-sSL', '--fail', '--retry', '3', '-o', $msi, $MsiUrl) 'Downloading cloudflared'
    $signature = Get-AuthenticodeSignature -FilePath $msi
    if ($signature.Status -ne 'Valid' -or "$($signature.SignerCertificate.Subject)" -notmatch 'Cloudflare') {
        Remove-Item -LiteralPath $msi -Force -ErrorAction SilentlyContinue
        throw "The cloudflared installer downloaded from $MsiUrl is not signed by Cloudflare ($($signature.Status)). It was deleted. Get it by hand from $DownloadPage"
    }
    $run = Start-Process msiexec.exe -ArgumentList @('/i', "`"$msi`"", '/qn', '/norestart') -Wait -PassThru
    if ($run.ExitCode -ne 0 -and $run.ExitCode -ne 3010) { throw "The cloudflared installer stopped with code $($run.ExitCode)." }
}

# What Cloudflare's token holds: account, tunnel id and the tunnel's secret.
# Only the tunnel id is ever shown.
function Read-TunnelToken([string] $Text) {
    $text = ($Text -replace '\s', '')
    if ($text -match '--token(.+)$') { $text = $Matches[1] }
    $text = $text -replace '^(cloudflared(\.exe)?)?(service)?(install)?', ''
    $b64 = $text.Replace('-', '+').Replace('_', '/')
    while ($b64.Length % 4) { $b64 += '=' }
    try {
        $json = [Text.Encoding]::UTF8.GetString([Convert]::FromBase64String($b64)) | ConvertFrom-Json
    } catch {
        throw 'That is not a tunnel token. In the Cloudflare dashboard, open the tunnel, choose Windows, and copy the long text after "service install".'
    }
    foreach ($key in 'a', 't', 's') {
        if (-not $json.PSObject.Properties[$key] -or -not "$($json.$key)") { throw 'That token is incomplete. Copy it again from the Cloudflare dashboard, whole.' }
    }
    return @{ Token = $text; TunnelId = "$($json.t)" }
}

# What cloudflared itself serves, from its own page (127.0.0.1:20241-20245/config):
# $true with a route, $false without one, $null when the page cannot be read.
function Get-TunnelRoute([int] $Seconds = 20) {
    $until = (Get-Date).AddSeconds($Seconds)
    $seen = $false
    do {
        foreach ($port in 20241..20245) {
            try { $page = Invoke-WebRequest -UseBasicParsing -TimeoutSec 3 -Uri "http://127.0.0.1:$port/config" } catch { continue }
            $text = if ($page.Content -is [byte[]]) { [Text.Encoding]::UTF8.GetString($page.Content) } else { [string] $page.Content }
            if ($text -match '"service"\s*:\s*"https?://') { return $true }
            $seen = $true
        }
        if ($seen) { return $false }
        Start-Sleep -Seconds 2
    } while ((Get-Date) -lt $until)
    return $null
}

# A tunnel first made with "cloudflared tunnel create" is managed from its
# computer: the Cloudflare page still gives a token and says Healthy, but has
# no route and refuses one, so everybody gets an empty 503. With the token
# alone the service then needs a small file saying where visitors go. A tunnel
# whose routes are on the Cloudflare page keeps using those. Never prints the
# command: it holds the token.
function Add-LocalRoute([string] $Cloudflared, [int] $Port) {
    $key = "HKLM:\SYSTEM\CurrentControlSet\Services\$ServiceName"
    $command = Get-ServiceCommand
    if (-not $command -or $command -notmatch '--token' -or $command -match '--config') { return $false }
    if (-not ($command -match '^(.*?)(\s+tunnel\s.*)$')) { return $false }
    $file = Join-Path (Split-Path -Parent $Cloudflared) 'route.yml'
    [IO.File]::WriteAllText($file, "ingress:`r`n  - service: http://localhost:$Port`r`n")
    Set-ItemProperty -LiteralPath $key -Name ImagePath -Value "$($Matches[1]) --config=`"$file`"$($Matches[2])"
    Restart-Service -Name $ServiceName
    return $true
}

function Get-ServiceCommand {
    $key = "HKLM:\SYSTEM\CurrentControlSet\Services\$ServiceName"
    if (-not (Test-Path -LiteralPath $key)) { return $null }
    return [string] (Get-ItemProperty -LiteralPath $key -Name ImagePath -ErrorAction SilentlyContinue).ImagePath
}

# ------------------------------------------------------------------------ .env

function Read-EnvValue([string] $Text, [string] $Name) {
    $line = [regex]::Match($Text, "(?m)^$Name=([^\r\n]*)")
    if (-not $line.Success) { return $null }
    return $line.Groups[1].Value.Trim().Trim('"', "'")
}

function Set-EnvValue([string] $Text, [string] $Name, [string] $Value, [string] $Newline) {
    if ([regex]::IsMatch($Text, "(?m)^$Name=")) {
        return [regex]::Replace($Text, "(?m)^$Name=[^\r\n]*", "$Name=$Value")
    }
    return $Text.TrimEnd("`r", "`n") + "$Newline$Name=$Value$Newline"
}

# This computer first, then whatever other proxies were there.
function Join-Proxies([string] $Current) {
    $list = New-Object Collections.Generic.List[string]
    foreach ($item in @('127.0.0.1', '::1') + @("$Current" -split ',')) {
        $item = $item.Trim()
        if ($item -and -not $list.Contains($item)) { $list.Add($item) }
    }
    return ($list -join ',')
}

# --------------------------------------------------------------------- the test

function Test-Tunnel([string] $PublicUrl, [string] $Name, [int] $Seconds) {
    $url = "$PublicUrl/login"
    Write-Note "Opening $url from here (up to $Seconds seconds while the tunnel connects)"
    $until = (Get-Date).AddSeconds([Math]::Max(5, $Seconds))
    do {
        $page = Get-Page $url 20
        if ($page.Code -eq 200) { break }
        Start-Sleep -Seconds 5
    } while ((Get-Date) -lt $until)

    $wrong = @()
    switch ($page.Code) {
        200 { }
        0 { $wrong += "$Name does not answer at all. Is the public hostname made in Cloudflare, and spelled the same? Is this computer on the internet?" }
        404 { $wrong += "$url answers 404. The path is wrong: in Cloudflare the service must be http://localhost:80 (no path), and -BasePath must match how EduTrust opens here." }
        502 { $wrong += 'Cloudflare reaches the tunnel, but the tunnel reaches nothing (502). In the Cloudflare dashboard the service of the public hostname must be HTTP and localhost:80.' }
        530 { $wrong += 'The tunnel is not connected (530 / error 1033). Is the Cloudflared service running? Get-Service Cloudflared. Is the token the one of this tunnel?' }
        default { $wrong += "$url answers $($page.Code), not 200." }
    }

    if ($page.Code -eq 200) {
        $escaped = [regex]::Escape($Name)
        if ($page.Body -match "http://$escaped") {
            $wrong += "The page has links in http://$Name : the browser will block them (mixed content) and forms and payments fail. TRUSTED_PROXIES must hold 127.0.0.1 and ::1, and cloudflared must run on this computer."
        } elseif ($page.Body -notmatch "https://$escaped") {
            $wrong += "The page has no link to https://$Name . Its links lead somewhere else: look at APP_URL and ASSET_URL in .env."
        }
        if ($page.Body -match 'http://(localhost|127\.0\.0\.1|192\.168\.|10\.)') {
            $wrong += 'The page links to an address of the school network, which a parent outside cannot open. Look at ASSET_URL in .env (it should be empty).'
        }
    }
    return $wrong
}

# ======================================================================== start

if ($App) { $App = (Resolve-Path -LiteralPath $App).Path.TrimEnd('\') }
else { $App = (Resolve-Path -LiteralPath (Join-Path $PSScriptRoot '..\..')).Path.TrimEnd('\') }
$dotEnv = Join-Path $App '.env'

Write-Step 'Looking at this computer'

if (-not $Hostname) {
    if ($DryRun) { throw 'Give -Hostname, such as -Hostname st-joseph.i-nnovapos.uk' }
    $Hostname = Read-Host 'The public hostname made in Cloudflare (such as st-joseph.i-nnovapos.uk)'
}
$Hostname = ConvertTo-Hostname $Hostname

$serving = Get-Serving $App
if ($BasePath -eq 'auto') { $BasePath = $serving.Path } else { $BasePath = ConvertTo-BasePath $BasePath }
if (-not $LocalUrl) { $LocalUrl = 'http://localhost' + $(if ($serving.Port -ne 80) { ":$($serving.Port)" } else { '' }) }
$LocalUrl = $LocalUrl.TrimEnd('/')
$publicUrl = "https://$Hostname$BasePath"

Write-Note "EduTrust:        $App ($($serving.Kind))"
Write-Note "On this computer: $LocalUrl$BasePath"
Write-Note "Through the tunnel: $publicUrl"

if ($serving.Trial) { throw 'This is a trial installation: it answers this computer only and has no services. A tunnel needs a real installation.' }
if (-not (Test-Path -LiteralPath $dotEnv)) { throw "$dotEnv is missing: EduTrust is not installed in $App." }
if (-not $DryRun -and -not $TestOnly -and -not (Test-Administrator)) {
    throw 'Open PowerShell as administrator (right click, Run as administrator) and run this again.'
}

$local = Get-Page "$LocalUrl$BasePath/login" 30
if ($local.Code -ne 200 -and $local.Code -ne 302) {
    throw "EduTrust does not open on this computer: $LocalUrl$BasePath/login answered $($local.Code). Put that right first; the tunnel only carries what opens here. If EduTrust opens at another path, give -BasePath."
}
Write-Good "EduTrust opens here ($($local.Code))."

if ($serving.Kind -eq 'xampp') {
    $pma = Get-Page "$LocalUrl/phpmyadmin/" 15
    if ($pma.Code -ne 404 -and $pma.Code -ne 0) {
        Write-Care "phpMyAdmin answers at $LocalUrl/phpmyadmin ($($pma.Code)). Through the tunnel it would open the whole database to the internet. Close it before going on (README, section XAMPP)."
        if (-not $DryRun -and -not $TestOnly) { throw 'phpMyAdmin is open. Close it first (README, section XAMPP), then run this again.' }
    }
}

if ($TestOnly) {
    Write-Step 'Checking the tunnel'
    $wrong = @(Test-Tunnel $publicUrl $Hostname $WaitSeconds)
    if ($wrong.Count -and (Get-TunnelRoute 6) -eq $false) { $wrong += 'cloudflared has no route (its page at 127.0.0.1:20241/config shows none). Run this script again without -TestOnly: it gives the route.' }
    if ($wrong.Count) { foreach ($w in $wrong) { Write-Care $w }; exit 1 }
    Write-Good "$publicUrl/login answers 200, with links in https."
    exit 0
}

# ---------------------------------------------------------------- cloudflared

Write-Step 'cloudflared'
$cloudflared = Find-Cloudflared
if (-not $cloudflared) {
    if (-not $InstallCloudflared) {
        Write-Care 'cloudflared is not installed on this computer. Install it, then run this again:'
        Write-Note "  - with winget:  winget install --id $WingetId --exact --scope machine"
        Write-Note "  - or by hand:   $DownloadPage  (Windows, 64-bit .msi)"
        Write-Note '  - or let this script do it: add -InstallCloudflared'
        if (-not $DryRun) { exit 2 }
    } elseif ($DryRun) {
        Write-Would "install cloudflared ($(if (Get-Command winget.exe -ErrorAction SilentlyContinue) { "winget $WingetId" } else { $MsiUrl }))"
    } else {
        Install-Cloudflared
        $cloudflared = Find-Cloudflared
        if (-not $cloudflared) { throw "cloudflared was installed but cannot be found. Close PowerShell, open it again as administrator, and run this again." }
    }
}
if ($cloudflared) {
    $version = (& $cloudflared --version 2>&1 | Select-Object -First 1)
    Write-Good "Found: $cloudflared ($version)"
}

# ---------------------------------------------------------------- the service

Write-Step 'The tunnel service'
if ($TokenFile) { $Token = [IO.File]::ReadAllText($TokenFile) }
if (-not $Token -and -not $DryRun) {
    $secure = Read-Host 'Paste the token of the tunnel (the long text after "service install")' -AsSecureString
    $Token = [Runtime.InteropServices.Marshal]::PtrToStringAuto([Runtime.InteropServices.Marshal]::SecureStringToBSTR($secure))
}

$tunnel = $null
if ($Token) {
    $tunnel = Read-TunnelToken $Token
    Write-Note "Tunnel: $($tunnel.TunnelId)"
} else {
    Write-Would 'ask for the token of the tunnel'
}

$existing = Get-ServiceCommand
$service = Get-Service -Name $ServiceName -ErrorAction SilentlyContinue
$install = $true
if ($existing) {
    $same = $tunnel -and $existing.Contains($tunnel.Token)
    if ($same) {
        $install = $false
        Write-Good 'The service already runs this tunnel.'
    } elseif (-not $tunnel) {
        $install = $false
        Write-Note "A Cloudflared service exists already: $($existing -replace '--token\s+\S+', '--token ***')"
    } elseif (-not $Replace) {
        throw "This computer already has a Cloudflared service for another tunnel. If that one is no longer used, run this again with -Replace. (It runs: $($existing -replace '--token\s+\S+', '--token ***'))"
    } else {
        if ($DryRun) { Write-Would 'remove the Cloudflared service of the other tunnel' }
        else {
            Write-Note 'Removing the service of the other tunnel'
            if ($service -and $service.Status -ne 'Stopped') { Stop-Service -Name $ServiceName -Force }
            Invoke-Program $cloudflared @('service', 'uninstall') 'Removing the old cloudflared service'
            Start-Sleep -Seconds 2
        }
    }
}

if ($install -and $tunnel) {
    if ($DryRun) { Write-Would 'install the Cloudflared service with the token (cloudflared service install ***)' }
    else {
        # Not through Invoke-Program: its message would repeat the token if it failed.
        $said = & $cloudflared service install $tunnel.Token 2>&1 | ForEach-Object { "$_".Replace($tunnel.Token, '***') }
        $code = $LASTEXITCODE
        $said | Out-Host
        if ($code -ne 0) { throw "cloudflared could not install its service (exit code $code). What it said is just above." }
        Write-Good 'Service installed.'
    }
}

if ($DryRun) {
    Write-Would "set the service $ServiceName to start with Windows, to start again after a crash, and start it"
    Write-Would "check that cloudflared has a route, and give it one to http://localhost:$($serving.Port) only if it has none"
} elseif (Get-Service -Name $ServiceName -ErrorAction SilentlyContinue) {
    Set-Service -Name $ServiceName -StartupType Automatic
    # Started again 5 seconds after a crash, then again, then after a minute.
    & sc.exe failure $ServiceName reset= 86400 actions= restart/5000/restart/5000/restart/60000 | Out-Null
    if ((Get-Service -Name $ServiceName).Status -ne 'Running') { Start-Service -Name $ServiceName }
    Write-Good "The service $ServiceName runs, and starts with Windows."

    # Does cloudflared know where to send visitors? Only when it does not is a
    # route file given (see Add-LocalRoute).
    $route = Get-TunnelRoute
    if ($route -eq $false) {
        if ($cloudflared -and (Add-LocalRoute $cloudflared $serving.Port)) {
            Write-Note "This tunnel has no route on the Cloudflare page (it was made with 'cloudflared tunnel create'). Its route is now in $(Join-Path (Split-Path -Parent $cloudflared) 'route.yml'): visitors go to http://localhost:$($serving.Port)."
            if ((Get-TunnelRoute) -eq $true) { Write-Good 'cloudflared now has its route.' }
            else { Write-Care 'cloudflared still shows no route. Look at the tunnel on the Cloudflare page.' }
        } else {
            Write-Care 'cloudflared has no route: visitors would get an empty 503. Add a public hostname to the tunnel on the Cloudflare page, or make a new tunnel there.'
        }
    } elseif ($route -eq $true) {
        Write-Good 'cloudflared has its route.'
    } else {
        Write-Note "cloudflared's own page (127.0.0.1:20241) did not answer, so its route could not be read. The check at the end still tells."
    }
}

# ------------------------------------------------------------------------ .env

Write-Step 'EduTrust behind the tunnel (.env)'
$text = [IO.File]::ReadAllText($dotEnv)
$newline = if ($text.Contains("`r`n")) { "`r`n" } else { "`n" }
$wanted = [ordered] @{
    APP_URL         = $publicUrl
    TRUSTED_PROXIES = Join-Proxies (Read-EnvValue $text 'TRUSTED_PROXIES')
}
$changed = @()
$after = $text
foreach ($name in $wanted.Keys) {
    $was = Read-EnvValue $text $name
    if ($was -ne $wanted[$name]) {
        $changed += "$name=$($wanted[$name])   (was: $(if ($null -eq $was) { 'not set' } else { $was }))"
        $after = Set-EnvValue $after $name $wanted[$name] $newline
    }
}

$asset = Read-EnvValue $text 'ASSET_URL'
if ($asset -and $asset.StartsWith('http://')) { Write-Care "ASSET_URL=$asset sends the screens' style and scripts over http: through the tunnel the browser blocks them. Empty it in .env unless you know why it is there." }
$secure = Read-EnvValue $text 'SESSION_SECURE_COOKIE'
if ($secure -eq 'true') { Write-Care 'SESSION_SECURE_COOKIE=true: nobody can sign in on the school network at http://... any more. Remove that line unless EduTrust is used through the tunnel only.' }

if (-not $changed.Count) {
    Write-Good 'Already right: APP_URL and TRUSTED_PROXIES.'
} else {
    foreach ($line in $changed) { if ($DryRun) { Write-Would "set $line" } else { Write-Note "Set $line" } }
    if (-not $DryRun) {
        $copy = "$dotEnv.before-tunnel-$(Get-Date -Format 'yyyyMMdd-HHmmss')"
        Copy-Item -LiteralPath $dotEnv -Destination $copy
        Save-Text $dotEnv $after
        Write-Good "Saved. The old one is kept as $copy"
    }
}

# The saved configuration, of the web server and of the installer's own commands.
$caches = @((Join-Path $App 'bootstrap\cache\config.php'), (Join-Path $App 'bootstrap\administrator\config.php')) | Where-Object { Test-Path -LiteralPath $_ }
foreach ($cache in $caches) {
    if ($DryRun) { Write-Would "delete $cache (php artisan config:clear)" }
    else { Remove-Item -LiteralPath $cache -Force; Write-Note "Cleared $cache" }
}
if (-not $caches) { Write-Note 'No saved configuration to clear.' }

# --------------------------------------------------------------------- the test

Write-Step 'Checking the tunnel'
if ($DryRun) {
    Write-Would "open $publicUrl/login and check it answers 200 with links in https://$Hostname"
    Write-Host ''
    Write-Good 'Dry run done. Nothing was changed.'
    exit 0
}

$wrong = @(Test-Tunnel $publicUrl $Hostname $WaitSeconds)
if ($wrong.Count) {
    foreach ($w in $wrong) { Write-Care $w }
    Write-Note 'When it is put right, check again with -TestOnly.'
    exit 1
}

Write-Good "$publicUrl/login answers 200, with links in https."
Write-Host ''
Write-Note "Parents and staff outside the school open: $publicUrl"
Write-Note 'On the school network EduTrust still opens at its usual http address.'
Write-Note 'EdutrustPay reports do not go through the tunnel. To check them: edutrustpay:doctor'
exit 0
