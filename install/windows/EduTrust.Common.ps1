# Shared by Install-EduTrust.ps1 and Update-EduTrust.ps1. Not run by itself.
#
# Plain letters only in these files: Windows PowerShell 5.1 reads a script
# without a byte-order mark in the old Windows encoding.

Set-StrictMode -Version 2
$ErrorActionPreference = 'Stop'
$ProgressPreference = 'SilentlyContinue'

# The branches EduTrust is tested on. Within a branch the newest release is taken.
$PhpBranch = '8.4'
$MariaDbBranch = '11.4'
$NodeBranch = 24

$WebService = 'EduTrustWeb'
$DatabaseService = 'EduTrustDatabase'
$SchedulerTask = 'EduTrust scheduler'

$Curl = Join-Path $env:SystemRoot 'System32\curl.exe'
$Tar = Join-Path $env:SystemRoot 'System32\tar.exe'

function Write-Step([string] $Text) { Write-Host ''; Write-Host "== $Text" -ForegroundColor Cyan }
function Write-Good([string] $Text) { Write-Host "   $Text" -ForegroundColor Green }
function Write-Note([string] $Text) { Write-Host "   $Text" }
function Write-Care([string] $Text) { Write-Host "   ! $Text" -ForegroundColor Yellow }

# What went wrong in plain words, then where, for whoever looks after the scripts.
function Write-Stop($Problem) {
    Write-Host ''
    Write-Host "   STOPPED: $($Problem.Exception.Message)" -ForegroundColor Red
    $at = $Problem.InvocationInfo
    if ($at -and $at.ScriptName) { Write-Host "   ($(Split-Path $at.ScriptName -Leaf), line $($at.ScriptLineNumber))" -ForegroundColor DarkGray }
}

function Test-Administrator {
    $me = New-Object Security.Principal.WindowsPrincipal ([Security.Principal.WindowsIdentity]::GetCurrent())
    return $me.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)
}

# Text files without a byte-order mark: PHP, Apache and MariaDB trip over one.
function Save-Text([string] $Path, [string] $Text) {
    [IO.File]::WriteAllText($Path, $Text, (New-Object Text.UTF8Encoding $false))
}

function ConvertTo-Slashes([string] $Path) { return $Path.Replace('\', '/') }

# Runs a program, shows what it says, and stops when it fails.
function Invoke-Program([string] $File, [string[]] $Arguments, [string] $Doing, [string] $In = '') {
    # Its errors go the same way as the rest, or they would be missing in the log.
    $ErrorActionPreference = 'Continue'
    if ($In) { Push-Location -LiteralPath $In }
    try {
        & $File @Arguments 2>&1 | ForEach-Object { "$_" } | Out-Host
        $code = $LASTEXITCODE
    } finally {
        if ($In) { Pop-Location }
    }
    if ($code -ne 0) { throw "$Doing did not work (exit code $code). What went wrong is written just above." }
}

function New-Password([int] $Length = 28) {
    $letters = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789'
    $random = [Security.Cryptography.RandomNumberGenerator]::Create()
    $byte = New-Object byte[] 1
    $password = ''
    while ($password.Length -lt $Length) {
        $random.GetBytes($byte)
        # Bytes past the last whole round would make some letters likelier.
        if ($byte[0] -lt (256 - (256 % $letters.Length))) { $password += $letters[$byte[0] % $letters.Length] }
    }
    return $password
}

# Everything lives in one folder, so that it can be found, saved and protected.
function Get-Places([string] $Folder, [string] $App) {
    return @{
        Folder    = $Folder
        App       = $App
        Programs  = Join-Path $Folder 'programs'
        Php       = Join-Path $Folder 'programs\php'
        Apache    = Join-Path $Folder 'programs\apache'
        # The name EduTrust's backups look for beside PHP and Apache.
        MariaDb   = Join-Path $Folder 'programs\mysql'
        Node      = Join-Path $Folder 'programs\node'
        Composer  = Join-Path $Folder 'programs\composer.phar'
        Cacert    = Join-Path $Folder 'programs\cacert.pem'
        Config    = Join-Path $Folder 'config'
        HttpdConf = Join-Path $Folder 'config\httpd.conf'
        Settings  = Join-Path $Folder 'config\install.json'
        Private   = Join-Path $Folder 'private'
        RootCnf   = Join-Path $Folder 'private\database-root.cnf'
        UserCnf   = Join-Path $Folder 'private\database-edutrust.cnf'
        Data      = Join-Path $Folder 'data\mysql'
        Backups   = Join-Path $Folder 'backups'
        Logs      = Join-Path $Folder 'logs'
        Downloads = Join-Path $Folder 'downloads'
    }
}

function Read-Settings($Places) {
    if (-not (Test-Path -LiteralPath $Places.Settings)) { return $null }
    return [IO.File]::ReadAllText($Places.Settings) | ConvertFrom-Json
}

# ---------------------------------------------------------------- downloads

function Get-WebText([string] $Url) {
    $lines = & $Curl -sSL --fail --retry 5 --retry-delay 3 --connect-timeout 30 $Url
    if ($LASTEXITCODE -ne 0) { throw "Could not read $Url (curl $LASTEXITCODE). Is this computer on the internet?" }
    return ($lines -join "`n")
}

function Get-Sha256([string] $Path) { return (Get-FileHash -LiteralPath $Path -Algorithm SHA256).Hash.ToLowerInvariant() }

# The first SHA-256 in a text, as the makers publish it beside the file.
function Select-Sha256([string] $Text, [string] $For) {
    foreach ($line in ($Text -split "`n")) {
        if ((-not $For -or $line -like "*$For*") -and $line -match '\b([0-9a-fA-F]{64})\b') { return $Matches[1].ToLowerInvariant() }
    }
    throw "The maker's page gives no SHA-256 for $For."
}

# What to download today: the newest release of each branch, from its maker,
# with the checksum the maker publishes.
function Find-Downloads {
    $list = @()

    $php = (Get-WebText 'https://downloads.php.net/~windows/releases/releases.json' | ConvertFrom-Json).$PhpBranch
    $build = $php.PSObject.Properties | Where-Object { $_.Name -like 'ts-*-x64' } | Select-Object -First 1
    $list += [pscustomobject]@{ name = 'php'; version = $php.version; file = $build.Value.zip.path
        url = 'https://downloads.php.net/~windows/releases/' + $build.Value.zip.path; sha256 = $build.Value.zip.sha256.ToLowerInvariant() }

    $page = Get-WebText 'https://www.apachelounge.com/download/'
    if ($page -notmatch 'href="(/download/[^"]*/(httpd-(2\.4\.\d+)-\d+-Win64-VS\d+\.zip))"') { throw 'No Apache for 64-bit Windows was found on www.apachelounge.com.' }
    $url = 'https://www.apachelounge.com' + $Matches[1]
    $file = $Matches[2]; $version = $Matches[3]
    $list += [pscustomobject]@{ name = 'apache'; version = $version; file = $file; url = $url; sha256 = (Select-Sha256 (Get-WebText "$url.txt") '') }

    $latest = (Get-WebText "https://downloads.mariadb.org/rest-api/mariadb/$MariaDbBranch/latest/" | ConvertFrom-Json).releases
    $release = @($latest.PSObject.Properties)[0].Value
    $zip = $release.files | Where-Object { $_.file_name -match '^mariadb-[\d.]+-winx64\.zip$' } | Select-Object -First 1
    if (-not $zip) { throw "No MariaDB $MariaDbBranch for Windows was found on downloads.mariadb.org." }
    $list += [pscustomobject]@{ name = 'mariadb'; version = $release.release_id; file = $zip.file_name
        url = ($zip.file_download_url -replace '^http:', 'https:'); sha256 = $zip.checksum.sha256sum.ToLowerInvariant() }

    $sums = Get-WebText "https://nodejs.org/dist/latest-v$NodeBranch.x/SHASUMS256.txt"
    if ($sums -notmatch '(node-v([\d.]+)-win-x64\.zip)') { throw 'No Node.js for Windows was found on nodejs.org.' }
    $file = $Matches[1]; $version = $Matches[2]
    $list += [pscustomobject]@{ name = 'node'; version = $version; file = $file
        url = "https://nodejs.org/dist/v$version/$file"; sha256 = (Select-Sha256 $sums $file) }

    $list += [pscustomobject]@{ name = 'composer'; version = 'stable'; file = 'composer.phar'
        url = 'https://getcomposer.org/download/latest-stable/composer.phar'
        sha256 = (Select-Sha256 (Get-WebText 'https://getcomposer.org/download/latest-stable/composer.phar.sha256sum') '') }

    # The certificates PHP trusts: without them no https address opens from it.
    $list += [pscustomobject]@{ name = 'cacert'; version = 'current'; file = 'cacert.pem'
        url = 'https://curl.se/ca/cacert.pem'; sha256 = (Select-Sha256 (Get-WebText 'https://curl.se/ca/cacert.pem.sha256') '') }

    $list += $Runtime

    return $list
}

function Test-Download($Item, [string] $Path) {
    if (-not (Test-Path -LiteralPath $Path)) { return $false }
    if ($Item.sha256) { return (Get-Sha256 $Path) -eq $Item.sha256 }
    $signature = Get-AuthenticodeSignature -LiteralPath $Path
    return $signature.Status -eq 'Valid' -and $signature.SignerCertificate.Subject -match 'O=Microsoft Corporation(,|$)'
}

# A slow line breaks off: what came is kept, and the next try goes on from there.
function Save-Download($Item, [string] $To) {
    $path = Join-Path $To $Item.file
    if (Test-Download $Item $path) { Write-Note "$($Item.file): already here"; return }

    $part = "$path.part"
    Write-Note "$($Item.file)  from  $(([Uri] $Item.url).Host)"
    & $Curl -L --fail --retry 8 --retry-delay 5 --connect-timeout 30 --continue-at - --progress-bar -o $part $Item.url
    $code = $LASTEXITCODE
    if ($code -ne 0) {
        if ($code -eq 22 -or $code -eq 33) { Remove-Item -LiteralPath $part -Force -ErrorAction SilentlyContinue }
        throw "The download of $($Item.file) broke off (curl $code). Run the same command again: it goes on where it stopped."
    }
    if (-not (Test-Download $Item $part)) {
        Remove-Item -LiteralPath $part -Force
        throw "$($Item.file) is not the file its maker published (the check failed), so it was deleted. Run the same command again."
    }
    Move-Item -LiteralPath $part -Destination $path -Force
}

function Save-Downloads([string] $To) {
    New-Item -ItemType Directory -Force -Path $To | Out-Null
    $list = Find-Downloads
    foreach ($item in $list) { Save-Download $item $To }
    Save-Text (Join-Path $To 'downloads.json') (ConvertTo-Json @($list))
    return $list
}

# Files brought on a USB disk: the list that was saved with them says what they must be.
function Read-Downloads([string] $From) {
    $index = Join-Path $From 'downloads.json'
    if (-not (Test-Path -LiteralPath $index)) { throw "No downloads.json in $From. Make that folder with: Install-EduTrust.ps1 -DownloadOnly -Downloads <folder>" }
    # Windows PowerShell 5.1 hands a JSON list over in one piece: unpack it.
    $list = @(Get-Content -LiteralPath $index -Raw | ConvertFrom-Json | ForEach-Object { $_ })
    foreach ($item in $list) {
        if (-not (Test-Download $item (Join-Path $From $item.file))) { throw "$($item.file) in $From is missing or damaged. Copy the folder again." }
    }
    return $list
}

# Microsoft publishes no checksum for it; its signature on the file is checked instead.
$Runtime = [pscustomobject]@{ name = 'vcredist'; version = 'current'; file = 'vc_redist.x64.exe'
    url = 'https://aka.ms/vc14/vc_redist.x64.exe'; sha256 = '' }

function Get-Download($List, [string] $Name) { return $List | Where-Object { $_.name -eq $Name } | Select-Object -First 1 }

# ----------------------------------------------------------------- programs

function Get-InstalledFile([string] $Program) {
    $mark = Join-Path $Program 'edutrust-installed.txt'
    if (Test-Path -LiteralPath $mark) { return (Get-Content -LiteralPath $mark -Raw).Trim() }
    return ''
}

# Unpacks a zip beside the place it is meant for. $Inner is the folder in the
# zip that holds the program, or nothing when the zip holds it directly.
function Expand-Program([string] $Zip, [string] $Program, [string] $Inner) {
    $work = "$Program.unpacking"
    $new = "$Program.new"
    foreach ($left in @($work, $new)) { if (Test-Path -LiteralPath $left) { Remove-Item -LiteralPath $left -Recurse -Force } }
    New-Item -ItemType Directory -Force -Path $work | Out-Null
    Invoke-Program $Tar @('-xf', $Zip, '-C', $work) "Unpacking $(Split-Path $Zip -Leaf)"

    $from = $work
    if ($Inner) {
        $found = Get-ChildItem -LiteralPath $work -Directory | Where-Object { $_.Name -like $Inner } | Select-Object -First 1
        if (-not $found) { throw "$(Split-Path $Zip -Leaf) does not hold a folder $Inner." }
        $from = $found.FullName
    }
    Save-Text (Join-Path $from 'edutrust-installed.txt') (Split-Path $Zip -Leaf)
    Move-Folder $from $new
    if (Test-Path -LiteralPath $work) { Remove-Item -LiteralPath $work -Recurse -Force }
    return $new
}

function Get-InnerFolder([string] $Name) {
    switch ($Name) { 'php' { '' } 'apache' { 'Apache24' } 'mariadb' { 'mariadb-*' } 'node' { 'node-*' } }
}

# ------------------------------------------------------------ configuration

function Write-PhpIni($Places, [string] $Php) {
    $logs = $Places.Logs
    $text = [IO.File]::ReadAllText((Join-Path $Php 'php.ini-production'))
    $text += @"


; ---------------------------------------------------------------------------
; EduTrust. The last value written for a setting is the one that counts.
; ---------------------------------------------------------------------------
extension_dir = "$(Join-Path $Places.Php 'ext')"
extension=curl
extension=fileinfo
extension=gd
extension=intl
extension=mbstring
extension=exif
extension=openssl
extension=pdo_mysql
extension=zip
zend_extension=opcache

date.timezone = Africa/Douala
memory_limit = 512M
max_execution_time = 300
; A mark sheet or the rights of a role is one form with very many boxes; PHP
; would drop everything after the thousandth without a word.
max_input_vars = 10000
upload_max_filesize = 64M
post_max_size = 72M

expose_php = Off
display_errors = Off
log_errors = On
error_log = "$(Join-Path $logs 'php-errors.log')"

curl.cainfo = "$($Places.Cacert)"
openssl.cafile = "$($Places.Cacert)"

opcache.enable = 1
opcache.memory_consumption = 192
opcache.max_accelerated_files = 20000
opcache.revalidate_freq = 2
; Two trials under one Windows account would share one memory, and the second not start.
opcache.cache_id = "$($Places.Folder)"
"@
    Save-Text (Join-Path $Php 'php.ini') ($text -replace "`r?`n", "`r`n")
}

# Inside Apache, PHP does not find the libraries in its own folder, and leaves
# curl and intl out without a word. Apache loads them for it.
function Get-PhpLibraries([string] $Php) {
    $wanted = 'libcrypto-3*.dll', 'libssl-3*.dll', 'nghttp2.dll', 'brotlicommon.dll', 'brotlidec.dll', 'libssh2.dll', 'icudt*.dll', 'icuuc*.dll', 'icuin*.dll', 'icuio*.dll'
    foreach ($name in $wanted) { Get-ChildItem -LiteralPath $Php -Filter $name -File | ForEach-Object { $_.Name } }
}

function Write-ApacheConf($Places, [int] $Port, [string] $Listen) {
    $apache = ConvertTo-Slashes $Places.Apache
    $php = ConvertTo-Slashes $Places.Php
    $logs = ConvertTo-Slashes $Places.Logs
    $public = (ConvertTo-Slashes $Places.App) + '/public'
    $libraries = (Get-PhpLibraries $Places.Php | ForEach-Object { "LoadFile `"$php/$_`"" }) -join "`n"
    $rotate = "|\`"$apache/bin/rotatelogs.exe\`" -n 8 \`"$logs"

    $text = @"
# Written by Install-EduTrust.ps1 and again by each update of the programs.
# Lines of your own go in extra.conf beside this file: that one is kept.

ServerRoot "$apache"
Listen $Listen
ServerName localhost:$Port
ServerAdmin webmaster@localhost

LoadModule authz_core_module modules/mod_authz_core.so
LoadModule authz_host_module modules/mod_authz_host.so
LoadModule deflate_module modules/mod_deflate.so
LoadModule dir_module modules/mod_dir.so
LoadModule env_module modules/mod_env.so
LoadModule expires_module modules/mod_expires.so
LoadModule filter_module modules/mod_filter.so
LoadModule headers_module modules/mod_headers.so
LoadModule log_config_module modules/mod_log_config.so
LoadModule mime_module modules/mod_mime.so
LoadModule negotiation_module modules/mod_negotiation.so
LoadModule reqtimeout_module modules/mod_reqtimeout.so
LoadModule rewrite_module modules/mod_rewrite.so
LoadModule setenvif_module modules/mod_setenvif.so

$libraries
LoadModule php_module "$php/php8apache2_4.dll"
PHPIniDir "$php"

PidFile "$logs/httpd.pid"
ErrorLog "$rotate/apache-errors.log\`" 5M"
LogLevel warn
LogFormat "%h %l %u %t \"%r\" %>s %b \"%{Referer}i\"" school
CustomLog "$rotate/apache-visits.log\`" 10M" school

ServerTokens Prod
ServerSignature Off
TraceEnable Off
Timeout 300
RequestReadTimeout header=20-40,MinRate=500 body=30,MinRate=250
KeepAlive On
AcceptFilter http none
AcceptFilter https none
EnableSendfile Off
EnableMMAP Off
<IfModule mpm_winnt_module>
    ThreadsPerChild 100
    ThreadStackSize 8388608
    MaxConnectionsPerChild 0
</IfModule>

TypesConfig conf/mime.types
AddType image/webp .webp
AddType application/manifest+json .webmanifest
AddType font/woff2 .woff2
AddOutputFilterByType DEFLATE text/html text/css text/plain application/javascript text/javascript application/json image/svg+xml

# Nothing is served but EduTrust's public folder.
<Directory />
    AllowOverride None
    Require all denied
</Directory>

DocumentRoot "$public"
<Directory "$public">
    Options FollowSymLinks
    AllowOverride All
    Require all granted
</Directory>
# The uploads: a .htaccess among them is not obeyed, or it could turn PHP on there.
<Directory "$public/storage">
    AllowOverride None
</Directory>
DirectoryIndex index.php

<FilesMatch "\.php$">
    SetHandler application/x-httpd-php
</FilesMatch>
# The only program in the public folder is EduTrust's own; an uploaded file is never run.
<DirectoryMatch "/public/.+/">
    <FilesMatch "(?i)\.(php\d*|phtml|phar)$">
        Require all denied
    </FilesMatch>
</DirectoryMatch>
<FilesMatch "^\.">
    Require all denied
</FilesMatch>

# File names of the built screens change with their content.
<LocationMatch "^/build/assets/">
    ExpiresActive On
    ExpiresDefault "access plus 1 year"
</LocationMatch>

IncludeOptional "$(ConvertTo-Slashes $Places.Config)/extra.conf"
"@
    Save-Text $Places.HttpdConf ($text -replace "`r?`n", "`r`n")
}

# ----------------------------------------------------- starting and stopping

function Test-Port([int] $Port) {
    $client = New-Object Net.Sockets.TcpClient
    try {
        $wait = $client.BeginConnect('127.0.0.1', $Port, $null, $null)
        return $wait.AsyncWaitHandle.WaitOne(1000) -and $client.Connected
    } catch { return $false } finally { $client.Close() }
}

function Wait-Port([int] $Port, [string] $Name, [int] $Seconds = 90) {
    for ($i = 0; $i -lt $Seconds; $i++) {
        if (Test-Port $Port) { return }
        Start-Sleep -Seconds 1
    }
    throw "$Name did not start within $Seconds seconds. Its messages are in the logs folder, or for the database in the .err file of the data folder."
}

function Wait-PortClosed([int] $Port, [string] $Name, [int] $Seconds = 60) {
    for ($i = 0; $i -lt $Seconds; $i++) {
        if (-not (Test-Port $Port)) { return }
        Start-Sleep -Seconds 1
    }
    throw "$Name is still running after $Seconds seconds."
}

function Start-Hidden([string] $File, [string] $Arguments) {
    return (Start-Process -FilePath $File -ArgumentList $Arguments -WindowStyle Hidden -PassThru).Id
}

# As services on a school's computer; as two ordinary programs on trial.
function Start-Database($Places, $Settings) {
    if (Test-Port $Settings.dbPort) { return }
    if ($Settings.trial) {
        Start-Hidden (Join-Path $Places.MariaDb 'bin\mariadbd.exe') "--defaults-file=`"$(Join-Path $Places.Data 'my.ini')`"" | Out-Null
    } else {
        Start-Service $DatabaseService
    }
    Wait-Port $Settings.dbPort 'The database'
}

function Stop-Database($Places, $Settings) {
    if ($Settings.trial) {
        if (Test-Port $Settings.dbPort) {
            Invoke-Program (Join-Path $Places.MariaDb 'bin\mariadb-admin.exe') @("--defaults-extra-file=$($Places.RootCnf)", 'shutdown') 'Stopping the database'
        }
    } else {
        Stop-Service $DatabaseService
    }
    Wait-PortClosed $Settings.dbPort 'The database'
}

function Start-Web($Places, $Settings) {
    if (Test-Port $Settings.webPort) { return }
    # Says at once what is wrong with a setting or a missing part.
    Invoke-Program (Join-Path $Places.Apache 'bin\httpd.exe') @('-t', '-f', $Places.HttpdConf) 'Checking the web server'
    if ($Settings.trial) {
        Start-Hidden (Join-Path $Places.Apache 'bin\httpd.exe') "-f `"$($Places.HttpdConf)`"" | Out-Null
    } else {
        Start-Service $WebService
    }
    Wait-Port $Settings.webPort 'The web server'
}

function Stop-Web($Places, $Settings) {
    if ($Settings.trial) {
        $file = Join-Path $Places.Logs 'httpd.pid'
        if (Test-Path -LiteralPath $file) {
            $number = [int] (Get-Content -LiteralPath $file -Raw).Trim()
            $own = Join-Path $Places.Apache 'bin\httpd.exe'
            # The number may belong to another program by now.
            Get-Process -Name httpd -ErrorAction SilentlyContinue | Where-Object { $_.Path -eq $own } | Stop-Process -Force
            Write-Verbose "stopped $number"
            Remove-Item -LiteralPath $file -Force -ErrorAction SilentlyContinue
        }
    } else {
        Stop-Service $WebService
    }
    Wait-PortClosed $Settings.webPort 'The web server'
}

# ----------------------------------------------------------------- scheduler

# The task that starts EduTrust's daily work every minute, from $From on.
function Set-Scheduler($Places, [datetime] $From) {
    $action = New-ScheduledTaskAction -Execute (Join-Path $Places.Php 'php.exe') -Argument 'artisan schedule:run' -WorkingDirectory $Places.App
    $trigger = New-ScheduledTaskTrigger -Once -At $From -RepetitionInterval (New-TimeSpan -Minutes 1)
    # Windows would leave the task alone on a laptop's battery, and stop it after three days.
    $how = New-ScheduledTaskSettingsSet -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries -StartWhenAvailable -MultipleInstances Parallel -ExecutionTimeLimit (New-TimeSpan -Hours 6)
    # Local Service by its number: its name changes with the language of Windows.
    $who = New-ScheduledTaskPrincipal -UserId 'S-1-5-19' -LogonType ServiceAccount
    Register-ScheduledTask -TaskName $SchedulerTask -Description 'Backups, reminders and reports of EduTrust. It must run every minute.' -Action $action -Trigger $trigger -Settings $how -Principal $who -Force | Out-Null
}

# The scheduler starts PHP every minute, and a program in use cannot be replaced.
# Put off, not switched off: after a power cut it begins again by itself.
function Suspend-Scheduler($Places, $Settings) {
    if ($Settings.trial) { return }
    Set-Scheduler $Places (Get-Date).AddHours(3)
    # What it started a moment ago is let finish: it may be a backup.
    $own = Join-Path $Places.Php 'php.exe'
    for ($i = 0; $i -lt 900; $i++) {
        if (-not (Get-Process -Name php -ErrorAction SilentlyContinue | Where-Object { $_.Path -eq $own })) { return }
        Start-Sleep -Seconds 1
    }
    throw 'The daily work of EduTrust has been running for more than 15 minutes. Try again when it is done.'
}

function Resume-Scheduler($Places, $Settings) {
    if (-not $Settings.trial) { Set-Scheduler $Places (Get-Date).Date }
}

# A program that was just stopped, or a virus scanner, may hold a file a moment longer.
# Not Move-Item: when a window stands in the folder it moves the files one by one
# as far as it gets, and leaves half here and half there. This moves all or nothing.
function Move-Folder([string] $From, [string] $To) {
    for ($i = 1; ; $i++) {
        try { [IO.Directory]::Move($From, $To); return }
        catch {
            if ($i -ge 30) { throw "$From is still in use. Close every window and program that has it open, and run this again. ($($_.Exception.GetBaseException().Message))" }
            Start-Sleep -Seconds 1
        }
    }
}

# What is left when a file is still in use goes the next time.
function Remove-Tree([string] $Folder) {
    if (-not (Test-Path -LiteralPath $Folder)) { return }
    # Written like this, Windows takes addresses longer than 260 letters too.
    Remove-Item -LiteralPath "\\?\$Folder" -Recurse -Force -ErrorAction SilentlyContinue
}

# ------------------------------------------------------------------ EduTrust

# Laravel keeps PHP files it made itself ready in bootstrap\cache and storage,
# and the web server may write there. An administrator's commands run with every
# right on this computer, so they keep files of their own and never read those.
function Get-OwnCaches($Places) {
    $own = 'bootstrap/administrator'
    return [ordered] @{
        APP_CONFIG_CACHE   = "$own/config.php"
        APP_SERVICES_CACHE = "$own/services.php"
        APP_PACKAGES_CACHE = "$own/packages.php"
        APP_ROUTES_CACHE   = "$own/routes-v7.php"
        APP_EVENTS_CACHE   = "$own/events.php"
        VIEW_COMPILED_PATH = (ConvertTo-Slashes $Places.App) + "/$own/views"
    }
}

# For the time of one command: a web server started from here must not have them.
function Use-OwnCaches($Places, [scriptblock] $Do) {
    New-Item -ItemType Directory -Force -Path (Join-Path $Places.App 'bootstrap\administrator\views') | Out-Null
    $caches = Get-OwnCaches $Places
    foreach ($name in $caches.Keys) { [Environment]::SetEnvironmentVariable($name, $caches[$name]) }
    try { & $Do } finally { foreach ($name in $caches.Keys) { [Environment]::SetEnvironmentVariable($name, $null) } }
}

# Composer and npm keep what they fetched in the folder of whoever is signed in.
# Another administrator would find nothing there on the day the internet is off.
function Use-Store([string] $Name, [string] $Folder, [scriptblock] $Do) {
    $was = [Environment]::GetEnvironmentVariable($Name)
    [Environment]::SetEnvironmentVariable($Name, $Folder)
    try { & $Do } finally { [Environment]::SetEnvironmentVariable($Name, $was) }
}

# What the web server kept ready of the version before.
function Clear-WebCaches($Places) {
    foreach ($folder in 'bootstrap\cache', 'storage\framework\views') {
        Get-ChildItem -LiteralPath (Join-Path $Places.App $folder) -Filter '*.php' -File -ErrorAction SilentlyContinue | Remove-Item -Force -ErrorAction SilentlyContinue
    }
}

function Invoke-Artisan($Places, [string[]] $Arguments, [string] $Doing) {
    Use-OwnCaches $Places { Invoke-Program (Join-Path $Places.Php 'php.exe') (@('artisan') + $Arguments) $Doing $Places.App }
}

# In another folder it only fetches: see Save-NextLibraries. What was fetched there
# was also checked there against the list of harmful libraries, so -Fetched takes it
# from the store: a slow line does not keep the school closed.
function Install-Libraries($Places, [string] $In = $Places.App, [string[]] $More = @('--optimize-autoloader'), [switch] $Fetched) {
    # Composer goes on asking for a GitHub password otherwise.
    $install = @($Places.Composer, 'install', '--no-dev', '--no-interaction', '--no-progress', '--no-ansi') + $More
    $run = { Use-OwnCaches $Places { Invoke-Program (Join-Path $Places.Php 'php.exe') $install 'Fetching the PHP libraries' $In } }
    Use-Store 'COMPOSER_CACHE_DIR' (Join-Path $Places.Downloads 'composer') {
        if ($Fetched) {
            try { Use-Store 'COMPOSER_DISABLE_NETWORK' '1' $run; return } catch { Write-Note 'That did not work with what is on this computer. Trying again with the internet.' }
        }
        & $run
    }
}

function Invoke-Npm($Places, [string[]] $Arguments, [string] $Doing, [string] $In = $Places.App) {
    $before = $env:Path
    $env:Path = "$($Places.Node);$before"
    try {
        Use-Store 'npm_config_cache' (Join-Path $Places.Downloads 'npm') { Invoke-Program (Join-Path $Places.Node 'npm.cmd') ($Arguments + '--no-update-notifier') $Doing $In }
    } finally { $env:Path = $before }
}

function Build-Screens($Places) {
    Invoke-Npm $Places @('ci', '--prefer-offline', '--no-audit', '--no-fund') 'Fetching what the screens are built from'
    Invoke-Npm $Places @('run', 'build') 'Building the screens'
}

# Windows writes such a rule when somebody answers Cancel to its question about
# Apache, and it wins over the one that lets the school in.
function Get-RefusingRules([string] $Program) {
    return Get-NetFirewallApplicationFilter -Program $Program -ErrorAction SilentlyContinue | Get-NetFirewallRule -ErrorAction SilentlyContinue |
        Where-Object { $_.Action -eq 'Block' -and $_.Direction -eq 'Inbound' -and $_.Enabled -eq 'True' }
}

# What the school and the outside world would find. Returns what is wrong.
function Test-EduTrust($Places, $Settings) {
    $wrong = @()
    $at = "http://127.0.0.1:$($Settings.webPort)"
    $ask = {
        param($path)
        $answer = & $Curl -s -o NUL -w '%{http_code}' --noproxy '*' --max-time 60 --path-as-is "$at$path"
        return [int] $answer
    }

    $code = & $ask '/login'
    if ($code -ne 200 -and $code -ne 302) { $wrong += "EduTrust does not open: $at/login answered $code. See $($Places.App)\storage\logs\laravel.log and $($Places.Logs)." }

    foreach ($secret in '/.env', '/../.env', '/.git/HEAD', '/storage/logs/laravel.log', '/composer.json') {
        $code = & $ask $secret
        if ($code -eq 200) { $wrong += "Anybody can open $at$secret. Only the public folder may be served." }
    }

    $manifest = Join-Path $Places.App 'public\build\manifest.json'
    if (Test-Path -LiteralPath $manifest) {
        $built = [regex]::Match([IO.File]::ReadAllText($manifest), 'assets/[^"]+\.css')
        if ($built.Success -and (& $ask "/build/$($built.Value)") -ne 200) { $wrong += 'The screens have no style: the files in public\build are not served.' }
    } else { $wrong += 'The screens were not built: public\build\manifest.json is missing.' }

    # PHP inside Apache is not the PHP of the command line: ask that one.
    $probe = Join-Path $Places.App 'public\edutrust-setup-check.php'
    try {
        Save-Text $probe '<?php echo implode(" ", array_diff(["curl","intl","gd","zip","mbstring","openssl","pdo_mysql","fileinfo","bcmath"], get_loaded_extensions())), "|", PHP_VERSION;'
        $said = [string] (& $Curl -s --noproxy '*' --max-time 30 "$at/edutrust-setup-check.php")
        if ($said -notmatch '^([a-z_ ]*)\|\d') { $wrong += 'PHP does not run inside the web server.' }
        elseif ($Matches[1].Trim()) { $wrong += "PHP inside the web server lacks: $($Matches[1].Trim())." }
    } finally { Remove-Item -LiteralPath $probe -Force -ErrorAction SilentlyContinue }

    $open = @(Get-NetTCPConnection -State Listen -LocalPort $Settings.dbPort -ErrorAction SilentlyContinue | Where-Object { $_.LocalAddress -notin '127.0.0.1', '::1' })
    if ($open.Count) { $wrong += 'The database answers other computers. It must listen on 127.0.0.1 only.' }

    if (-not $Settings.trial) {
        foreach ($name in $WebService, $DatabaseService) {
            $service = Get-CimInstance Win32_Service -Filter "Name='$name'"
            if (-not $service -or $service.State -ne 'Running') { $wrong += "The service $name is not running." }
            elseif ($service.StartMode -ne 'Auto') { $wrong += "The service $name does not start with Windows." }
        }
        $httpd = Join-Path $Places.Apache 'bin\httpd.exe'
        if (@(Get-RefusingRules $httpd).Count) { $wrong += "The firewall of Windows refuses $httpd, so other computers cannot open EduTrust. Run Install-EduTrust.ps1 again: it takes that away." }
        $task = Get-ScheduledTask -TaskName $SchedulerTask -ErrorAction SilentlyContinue
        if (-not $task -or $task.State -eq 'Disabled') { $wrong += 'The scheduler is missing: no daily backup would be made.' }
    }

    return $wrong
}
