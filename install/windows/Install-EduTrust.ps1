<#
.SYNOPSIS
    Sets up a Windows computer as a school's EduTrust server, without XAMPP.

.DESCRIPTION
    Installs PHP, Apache and MariaDB from their makers as Windows services that
    start with the computer, then EduTrust itself. Every file is checked against
    the checksum its maker publishes. There is no phpMyAdmin, the database
    answers this computer only, and only EduTrust's public folder is served.

    Run it again after a failure: it goes on where it stopped, and never
    touches a school that already has accounts.

.EXAMPLE
    powershell -ExecutionPolicy Bypass -File C:\EduTrust\app\install\windows\Install-EduTrust.ps1

.EXAMPLE
    Fetch the programs at home, and carry them to the school on a USB disk:
    ...\Install-EduTrust.ps1 -DownloadOnly -Downloads E:\edutrust-programs
    ...\Install-EduTrust.ps1 -Downloads E:\edutrust-programs

.EXAMPLE
    Try EduTrust on a laptop, without administrator rights and without services:
    ...\Install-EduTrust.ps1 -Trial -Folder C:\Users\me\edutrust-trial -WebPort 8080 -DatabasePort 3307
    ...\Install-EduTrust.ps1 -StopTrial -Folder C:\Users\me\edutrust-trial
#>
[CmdletBinding()]
param(
    # The address the school's computers will type, such as http://192.168.1.10
    [string] $Address = '',
    # Where the programs, the database and the backups go.
    [string] $Folder = 'C:\EduTrust',
    [int] $WebPort = 80,
    [int] $DatabasePort = 3306,
    # A folder that already holds the downloaded programs, or where to put them.
    [string] $Downloads = '',
    [switch] $DownloadOnly,
    [switch] $Trial,
    [switch] $StopTrial
)

. (Join-Path $PSScriptRoot 'EduTrust.Common.ps1')
trap { Write-Stop $_; exit 1 }

$app = (Resolve-Path -LiteralPath (Join-Path $PSScriptRoot '..\..')).Path.TrimEnd('\')

if (-not [Environment]::Is64BitOperatingSystem) { throw 'EduTrust needs 64-bit Windows.' }
foreach ($program in $Curl, $Tar) { if (-not (Test-Path -LiteralPath $program)) { throw "This Windows is too old: $program is missing. Windows 10 (2018) or newer is needed." } }

if ($DownloadOnly) {
    if (-not $Downloads) { throw 'Say where to put the files: -DownloadOnly -Downloads <folder>' }
    Write-Step 'Fetching the programs'
    Save-Downloads $Downloads | Out-Null
    Write-Good "All here and checked: $Downloads"
    return
}

$Folder = $ExecutionContext.SessionState.Path.GetUnresolvedProviderPathFromPSPath($Folder).TrimEnd('\')
$places = Get-Places $Folder $app

if ($StopTrial) {
    $settings = Read-Settings $places
    if (-not $settings -or -not $settings.trial) { throw "There is no trial in $Folder." }
    Stop-Web $places $settings
    Stop-Database $places $settings
    Write-Good 'The trial is stopped. Start it again with -Trial.'
    return
}

# ------------------------------------------------------------------- checks

Write-Step 'Looking at this computer'

if (-not $Trial -and -not (Test-Administrator)) {
    throw 'Open PowerShell as administrator (right click, Run as administrator) and run this again. To try EduTrust without administrator rights, add -Trial.'
}
if ($Folder -match '[^\x20-\x7E]' -or $app -match '[^\x20-\x7E]') { throw 'Apache and MariaDB need a folder named in plain letters, without accents. Use C:\EduTrust.' }
if ($Folder.Length -le 3) { throw 'Give EduTrust a folder of its own, not a whole disk. Use C:\EduTrust.' }
if ($Folder -eq $app -or $Folder.StartsWith("$app\", 'OrdinalIgnoreCase')) { throw "Install beside the EduTrust code, not inside it: -Folder C:\EduTrust with the code in C:\EduTrust\app." }

if (-not $Trial) {
    foreach ($place in $app, $Folder) {
        if ("$place\".StartsWith("$env:SystemDrive\Users\", 'OrdinalIgnoreCase')) { throw "$place is inside somebody's own folder, which Windows closes to the web server. Put the code in C:\EduTrust\app and run the installer that is in there." }
    }
}

$settings = Read-Settings $places
# A new address, or the port in it, has to reach EduTrust's own settings too.
$moved = $PSBoundParameters.ContainsKey('Address')
if ($settings) {
    if ([bool] $settings.trial -ne [bool] $Trial) { throw "$Folder already holds $(if ($settings.trial) { 'a trial' } else { 'a real installation' }). Use another folder." }
    if ($settings.app -ne $app) { throw "$Folder belongs to the EduTrust in $($settings.app). Run the installer that is in there, or use another folder." }
    if (-not $PSBoundParameters.ContainsKey('WebPort')) { $WebPort = $settings.webPort }
    if (-not $PSBoundParameters.ContainsKey('DatabasePort')) { $DatabasePort = $settings.dbPort }
    if (-not $Address -and $WebPort -eq $settings.webPort) { $Address = $settings.address }
    if ($WebPort -ne $settings.webPort) { $moved = $true }
    if ($DatabasePort -ne $settings.dbPort) { throw "The database of this installation is on port $($settings.dbPort) and stays there." }
} elseif (Test-Path -LiteralPath (Join-Path $app '.env')) {
    throw "The EduTrust in $app already belongs to an installation: it has a .env file. Get a fresh copy of the code for this one. To move a school here from XAMPP, see the README."
}

if (-not $Trial) {
    # The names of the services are always the same. Those of another folder may
    # serve a school at this moment, and what follows would take them from it.
    foreach ($name in $WebService, $DatabaseService) {
        $there = Get-CimInstance Win32_Service -Filter "Name='$name'"
        if ($there -and "$($there.PathName)".IndexOf("$Folder\", [StringComparison]::OrdinalIgnoreCase) -lt 0) {
            throw "This computer already has an EduTrust in another folder: its service $name runs $($there.PathName). One computer holds one; to try another copy, use -Trial. If the other one is no longer used, type: Stop-Service $WebService, $DatabaseService ; sc.exe delete $WebService ; sc.exe delete $DatabaseService , and run this again."
        }
    }
}

New-Item -ItemType Directory -Force -Path $Folder | Out-Null
if (-not $Trial) {
    # A folder made straight on C: can be changed by everybody who signs in to
    # this computer. Here it holds the database, its password and programs that
    # run by themselves, so it is closed to all but administrators, and first
    # of all: the checks below may stop here for a day.
    $roots = @($Folder)
    if (-not $app.StartsWith("$Folder\", 'OrdinalIgnoreCase')) { $roots += $app }
    if (-not $settings) {
        # Whoever made the folder could open it again, and files in it may have
        # been given to others. Not in a later run: the database has a right of
        # its own on its files.
        try {
            foreach ($place in $roots) { Invoke-Program 'icacls.exe' @($place, '/setowner', '*S-1-5-32-544', '/T', '/C', '/Q') "Taking $place over" }
            Invoke-Program 'icacls.exe' @($app, '/reset', '/T', '/C', '/Q') 'Clearing old rights'
        } catch { Write-Care $_.Exception.Message }
    }
    foreach ($place in $roots) {
        Invoke-Program 'icacls.exe' @($place, '/inheritance:r', '/grant:r', '*S-1-5-18:(OI)(CI)F', '*S-1-5-32-544:(OI)(CI)F', '/Q') "Closing $place"
    }
}

$drive = (Get-Item -LiteralPath (Split-Path $Folder -Qualifier)).PSDrive
if ($drive.Free -lt 5GB) { throw "Only $([math]::Round($drive.Free / 1GB, 1)) GB are free on $($drive.Name):. EduTrust and its backups need at least 5 GB." }

foreach ($pair in @(@($WebPort, 'WebPort'), @($DatabasePort, 'DatabasePort'))) {
    $port = $pair[0]
    if (-not (Test-Port $port)) { continue }
    $owner = Get-NetTCPConnection -State Listen -LocalPort $port -ErrorAction SilentlyContinue | Select-Object -First 1
    $name = ''
    if ($owner) { $process = Get-Process -Id $owner.OwningProcess -ErrorAction SilentlyContinue; if ($process) { $name = $process.Name; if ($process.Path) { $name = $process.Path } } }
    # Its own, from an earlier run. Another program may have taken the port since.
    if ($name.StartsWith("$Folder\", 'OrdinalIgnoreCase')) { continue }
    if ($settings -and $name -in 'httpd', 'mariadbd' -and $port -in $settings.webPort, $settings.dbPort) { continue }
    $help = "Stop it first, or choose another port with -$($pair[1])."
    if (-not $name) { $name = 'another program' }
    elseif ($name -like '*xampp*') { $help = 'That is XAMPP. If it holds a school, make a backup in EduTrust first. Then stop Apache and MySQL in the XAMPP Control Panel, and click away the green ticks on their left, so that they do not start again.' }
    elseif ($owner.OwningProcess -eq 4) {
        $name = 'the web service of Windows itself (IIS)'
        $help = "To stop it for good: Stop-Service W3SVC -Force; Set-Service W3SVC -StartupType Disabled. Then run this again. If Windows knows no W3SVC, choose another port with -$($pair[1])."
    }
    throw "Port $port is already used by $name. $help"
}
Write-Good 'Windows, the disk and the ports are fine.'

# A trial answers this computer only.
if (-not $Address -and $Trial) { $Address = "http://localhost:$WebPort" }
if (-not $Address) {
    $card = Get-NetIPConfiguration -ErrorAction SilentlyContinue | Where-Object { $_.IPv4DefaultGateway } | Select-Object -First 1
    $guess = 'http://' + $(if ($card) { @($card.IPv4Address)[0].IPAddress } else { 'localhost' }) + $(if ($WebPort -ne 80) { ":$WebPort" })
    $Address = Read-Host "   What will the school's computers type to open EduTrust? Enter for $guess"
    if (-not $Address) { $Address = $guess }
}
if ($Address -notmatch '^https?://') { $Address = "http://$Address" }
$Address = $Address.TrimEnd('/')

# -------------------------------------------------------- folders and rights

Write-Step 'Making the folders'

foreach ($name in 'Programs', 'Config', 'Private', 'Logs', 'Backups') { New-Item -ItemType Directory -Force -Path $places[$name] | Out-Null }
New-Item -ItemType Directory -Force -Path (Split-Path $places.Data) | Out-Null
foreach ($name in 'storage\app\public', 'storage\app\private', 'storage\app\tmp', 'storage\framework\cache\data', 'storage\framework\sessions', 'storage\framework\views', 'storage\logs', 'bootstrap\cache') {
    New-Item -ItemType Directory -Force -Path (Join-Path $app $name) | Out-Null
}
if (-not $Trial) {
    # The web server and the scheduler run as Local Service, which is no
    # administrator: it reads the programs, and writes where it must.
    foreach ($pair in @(
        @($places.Programs, '(OI)(CI)RX'), @($places.Config, '(OI)(CI)RX'), @($app, '(OI)(CI)RX'),
        @($places.Logs, '(OI)(CI)M'), @($places.Backups, '(OI)(CI)M'), @((Join-Path $app 'storage'), '(OI)(CI)M'), @((Join-Path $app 'bootstrap\cache'), '(OI)(CI)M'))) {
        Invoke-Program 'icacls.exe' @($pair[0], '/grant', "*S-1-5-19:$($pair[1])", '/Q') "Giving the web server its rights on $($pair[0])"
    }
    # Apache, PHP and MariaDB look each folder of an address up in the one above
    # it. This lets them see the names there; what is inside stays closed.
    foreach ($place in $Folder, (Split-Path $places.Data)) {
        Invoke-Program 'icacls.exe' @($place, '/grant', '*S-1-5-19:(RX)', '*S-1-5-80-0:(RX)', '/Q') "Letting the services find what is in $place"
    }
    # The code may lie elsewhere, in a folder that was closed as the README says.
    $above = Split-Path $app
    if ($above.Length -gt 3 -and $above -ne $Folder) {
        try { Invoke-Program 'icacls.exe' @($above, '/grant', '*S-1-5-19:(RX)', '/Q') "Letting the web server find what is in $above" }
        catch { Write-Care $_.Exception.Message }
    }
    # The database runs under an account of its own.
    Invoke-Program 'icacls.exe' @($places.Programs, '/grant', '*S-1-5-80-0:(OI)(CI)RX', '/Q') 'Giving the database its rights'
}
$failed = $false
Start-Transcript -LiteralPath (Join-Path $places.Logs "install-$(Get-Date -Format 'yyyy-MM-dd-HHmmss').log") | Out-Null

function Install-Runtime([string] $Setup) {
    $result = (Start-Process -FilePath $Setup -ArgumentList '/install /quiet /norestart' -Wait -PassThru).ExitCode
    # 1638: a newer one is there. 3010: done, and Windows would like a restart.
    if ($result -notin 0, 1638, 3010) { throw "The Visual C++ libraries could not be installed (exit code $result). Run $Setup by hand, then run this again." }
    if ($result -eq 3010) { Write-Care 'Restart this computer when the installation is finished. If PHP does not start just below, restart it now and run this again.' }
}

try {
    # ------------------------------------------------------------- programs

    $programs = [ordered] @{ php = $places.Php; apache = $places.Apache; mariadb = $places.MariaDb; node = $places.Node }
    $missing = @($programs.Values | Where-Object { -not (Get-InstalledFile $_) }) + @($places.Composer, $places.Cacert | Where-Object { -not (Test-Path -LiteralPath $_) })
    if (-not $missing.Count) {
        Write-Step 'PHP, Apache, MariaDB, Node.js and Composer'
        Write-Good 'Already here. Newer ones come with Update-EduTrust.ps1 -Programs.'
        # Windows was installed anew around them: PHP does not start without these.
        $found = Get-ItemProperty 'HKLM:\SOFTWARE\Microsoft\VisualStudio\14.0\VC\Runtimes\X64' -ErrorAction SilentlyContinue
        # Older ones, which another program brought, are no use either: PHP refuses them.
        if (-not $Trial -and $found) { & (Join-Path $places.Php 'php.exe') -n -v | Out-Null; if ($LASTEXITCODE -ne 0) { $found = $null } }
        if (-not $Trial -and -not $found) {
            Write-Step 'Microsoft Visual C++ libraries'
            $from = $(if ($Downloads) { $Downloads } else { $places.Downloads })
            New-Item -ItemType Directory -Force -Path $from | Out-Null
            Save-Download $Runtime $from
            Install-Runtime (Join-Path $from $Runtime.file)
            Write-Good 'Installed.'
        }
    } else {
        Write-Step 'Fetching PHP, Apache, MariaDB, Node.js and Composer'
        if ($Downloads -and (Test-Path -LiteralPath (Join-Path $Downloads 'downloads.json'))) {
            $list = Read-Downloads $Downloads
            $from = $Downloads
        } else {
            $from = $(if ($Downloads) { $Downloads } else { $places.Downloads })
            $list = Save-Downloads $from
        }
        foreach ($name in 'php', 'apache', 'mariadb', 'node') { $item = Get-Download $list $name; Write-Note "$name $($item.version)" }

        Write-Step 'Microsoft Visual C++ libraries'
        $found = Get-ItemProperty 'HKLM:\SOFTWARE\Microsoft\VisualStudio\14.0\VC\Runtimes\X64' -ErrorAction SilentlyContinue
        $have = [version] '0.0'
        if ($found) { $have = [version] "$($found.Major).$($found.Minor).$($found.Bld)" }
        $setup = Join-Path $from (Get-Download $list 'vcredist').file
        $offered = [version] ((Get-Item -LiteralPath $setup).VersionInfo.FileVersion -replace '^(\d+\.\d+\.\d+).*', '$1')
        if ($have -ge $offered) {
            Write-Good "Already here ($have)."
        } elseif ($Trial) {
            Write-Care "This computer has $have, the newest is $offered. If PHP or Apache does not start, install $setup"
        } else {
            Install-Runtime $setup
            Write-Good "Installed ($offered)."
        }

        Write-Step 'Unpacking'
        foreach ($name in $programs.Keys) {
            $program = $programs[$name]
            # A newer release of a program that is already in use: Update-EduTrust.ps1 -Programs.
            if (Get-InstalledFile $program) { Write-Note "${name}: already here"; continue }
            if (Test-Path -LiteralPath $program) { Remove-Item -LiteralPath $program -Recurse -Force }
            $new = Expand-Program (Join-Path $from (Get-Download $list $name).file) $program (Get-InnerFolder $name)
            if ($name -eq 'php') { Write-PhpIni $places $new }
            Move-Folder $new $program
            Write-Good $name
        }
        Copy-Item -LiteralPath (Join-Path $from 'composer.phar') -Destination $places.Composer -Force
        Copy-Item -LiteralPath (Join-Path $from 'cacert.pem') -Destination $places.Cacert -Force
    }
    Invoke-Program (Join-Path $places.Php 'php.exe') @('-r', 'echo PHP_VERSION, PHP_EOL;') 'Starting PHP'

    $settings = [pscustomobject] @{ app = $app; address = $Address; webPort = $WebPort; dbPort = $DatabasePort; trial = [bool] $Trial }
    Save-Text $places.Settings (ConvertTo-Json $settings)

    # ------------------------------------------------------------- database

    Write-Step 'Setting up the database'
    $ready = Join-Path $places.Data 'mysql'
    $myIni = Join-Path $places.Data 'my.ini'
    $dotEnv = Join-Path $app '.env'
    if (-not (Test-Path -LiteralPath $ready) -or -not (Test-Path -LiteralPath $places.RootCnf)) {
        if (Test-Path -LiteralPath (Join-Path $places.Data 'edutrust')) { throw "The school's database is in $($places.Data), but the file with its master password is not: $($places.RootCnf). Put that file back and run this again. Nothing was changed." }
        # Also when its folder is gone: MariaDB makes no service that is there already.
        if (-not $Trial -and (Get-Service $DatabaseService -ErrorAction SilentlyContinue)) {
            Stop-Service $DatabaseService -ErrorAction SilentlyContinue
            Invoke-Program 'sc.exe' @('delete', $DatabaseService) 'Taking the unfinished database service away'
        }
        if (Test-Path -LiteralPath $places.Data) {
            # Left by a run that stopped half way. Never deleted: put aside.
            Move-Folder $places.Data "$($places.Data)-unfinished-$(Get-Date -Format 'yyyyMMddHHmmss')"
        }
        # The passwords of the one before open nothing in a new database.
        Remove-Item -LiteralPath $places.RootCnf, $places.UserCnf -Force -ErrorAction SilentlyContinue
        if (Test-Path -LiteralPath $dotEnv) { Save-Text $dotEnv ([IO.File]::ReadAllText($dotEnv) -replace '(?m)^DB_PASSWORD=[^\r\n]*', 'DB_PASSWORD=') }

        $root = New-Password
        $make = @("--datadir=$($places.Data)", "--password=$root", "--port=$DatabasePort")
        if (-not $Trial) { $make += "--service=$DatabaseService" }
        Invoke-Program (Join-Path $places.MariaDb 'bin\mariadb-install-db.exe') $make 'Making the database'
        # Last: as long as this file is not there, the database counts as unfinished.
        Save-Text $places.RootCnf "# The master password of the database on this computer. Keep it here.`r`n[client]`r`nuser=root`r`npassword=$root`r`nhost=127.0.0.1`r`nport=$DatabasePort`r`n"
    }

    if ([IO.File]::ReadAllText($myIni) -notmatch '(?m)^# EduTrust') {
        $memory = [math]::Round((Get-CimInstance Win32_ComputerSystem).TotalPhysicalMemory / 1MB)
        $pool = [math]::Max(256, [math]::Min(2048, [math]::Floor($memory / 4 / 128) * 128))
        $own = @"

# EduTrust
[mariadbd]
# This computer only: no other machine has any business with the database.
bind-address=127.0.0.1
character-set-server=utf8mb4
collation-server=utf8mb4_unicode_ci
innodb_buffer_pool_size=${pool}M
max_allowed_packet=64M
"@
        Save-Text $myIni ([IO.File]::ReadAllText($myIni).TrimEnd() + "`r`n" + ($own -replace "`r?`n", "`r`n") + "`r`n")
    }
    if (-not $Trial) {
        if (-not (Get-Service $DatabaseService -ErrorAction SilentlyContinue)) {
            # Windows was installed anew: the database is whole, only its service is gone.
            Invoke-Program (Join-Path $places.MariaDb 'bin\mysqld.exe') @('--install', $DatabaseService, "--defaults-file=$myIni") 'Making the database a Windows service again'
            Invoke-Program 'sc.exe' @('config', $DatabaseService, 'obj=', "NT SERVICE\$DatabaseService") 'Choosing the account of the database'
        }
        Set-Service $DatabaseService -StartupType Automatic
        Invoke-Program 'sc.exe' @('failure', $DatabaseService, 'reset=', '86400', 'actions=', 'restart/10000/restart/30000/restart/60000') 'Making the database start again after a fault'
    }
    Start-Database $places $settings

    if (-not (Test-Path -LiteralPath $places.UserCnf)) {
        $user = New-Password
        # Its own databases only: a fault in EduTrust cannot reach another one.
        $sql = Join-Path $places.Private 'make-user.sql'
        Save-Text $sql @"
CREATE OR REPLACE USER 'edutrust'@'localhost' IDENTIFIED BY '$user';
GRANT ALL PRIVILEGES ON ``edutrust%``.* TO 'edutrust'@'localhost';
DROP DATABASE IF EXISTS test;
"@
        try {
            Invoke-Program (Join-Path $places.MariaDb 'bin\mariadb.exe') @("--defaults-extra-file=$($places.RootCnf)", '-e', "source $(ConvertTo-Slashes $sql)") 'Making the database user of EduTrust'
        } finally { Remove-Item -LiteralPath $sql -Force }
        Save-Text $places.UserCnf "# What EduTrust itself signs in to the database with. The same is in its .env file.`r`n[client]`r`nuser=edutrust`r`npassword=$user`r`nhost=127.0.0.1`r`nport=$DatabasePort`r`n"
    }
    $userPassword = ([regex]::Match([IO.File]::ReadAllText($places.UserCnf), '(?m)^password=(\S+)')).Groups[1].Value
    Write-Good 'The database runs, and answers this computer only.'

    # ----------------------------------------------------------- web server

    Write-Step 'Setting up the web server'
    $httpd = Join-Path $places.Apache 'bin\httpd.exe'
    if (-not $Trial -and -not (Get-Service $WebService -ErrorAction SilentlyContinue)) {
        # Apache opens its port while it makes itself a service. On the network,
        # Windows would ask about its firewall, and a Cancel closes EduTrust to
        # the whole school: for this moment it is this computer only.
        Write-ApacheConf $places $WebPort "127.0.0.1:$WebPort"
        Invoke-Program $httpd @('-k', 'install', '-n', $WebService, '-f', $places.HttpdConf) 'Making the web server a Windows service'
    }
    Write-ApacheConf $places $WebPort $(if ($Trial) { "127.0.0.1:$WebPort" } else { "$WebPort" })
    if (-not $Trial) {
        Invoke-Program 'sc.exe' @('config', $WebService, 'obj=', 'NT AUTHORITY\LocalService', 'start=', 'auto') 'Choosing the account of the web server'
        Invoke-Program 'sc.exe' @('failure', $WebService, 'reset=', '86400', 'actions=', 'restart/10000/restart/30000/restart/60000') 'Making the web server start again after a fault'

        try {
            Get-NetFirewallRule -DisplayName 'EduTrust' -ErrorAction SilentlyContinue | Remove-NetFirewallRule
            Get-RefusingRules $httpd | Remove-NetFirewallRule
            New-NetFirewallRule -DisplayName 'EduTrust' -Direction Inbound -Action Allow -Protocol TCP -LocalPort $WebPort -Profile Domain, Private | Out-Null
        } catch {
            # Where somebody switched the firewall itself off, there is nothing to open.
            Write-Care "The firewall of Windows could not be told to let the school in: $($_.Exception.Message) If other computers cannot open EduTrust, start the service 'Windows Defender Firewall' and run this again."
        }
    }

    # ------------------------------------------------------------- EduTrust

    Write-Step 'Installing EduTrust (this takes a while)'
    Install-Libraries $places
    if (-not (Test-Path -LiteralPath (Join-Path $app 'public\build\manifest.json'))) { Build-Screens $places }

    # Its own programs for the backups, and the backups outside the code.
    if (-not (Test-Path -LiteralPath $dotEnv)) {
        $text = [IO.File]::ReadAllText((Join-Path $app '.env.example')).TrimEnd()
        $text += "`n`nMYSQL_BIN=`"$(ConvertTo-Slashes (Join-Path $places.MariaDb 'bin'))`"`nBACKUP_FOLDER=`"$(ConvertTo-Slashes $places.Backups)`"`n"
        Save-Text $dotEnv $text
    }

    # Its own database from the first question on: the example names the one of
    # XAMPP, and there may be a school in that.
    $text = [IO.File]::ReadAllText($dotEnv)
    if ($text -match '(?m)^DB_PASSWORD=["'']*\s*$') {
        foreach ($pair in @(@('DB_HOST', '127.0.0.1'), @('DB_PORT', $DatabasePort), @('DB_DATABASE', 'edutrust'), @('DB_USERNAME', 'edutrust'), @('DB_PASSWORD', $userPassword))) {
            $text = $text -replace "(?m)^$($pair[0])=[^\r\n]*", "$($pair[0])=$($pair[1])"
        }
        Save-Text $dotEnv $text
    }

    # The web server has to run before the next step, which asks it for .env. It
    # is stopped by what it is, not by its port: that may be a new one.
    if ($Trial -or (Get-Service $WebService).Status -ne 'Stopped') { Stop-Web $places $settings }
    Clear-WebCaches $places
    Start-Web $places $settings
    $said = New-Object Collections.Generic.List[string]
    Push-Location -LiteralPath $app
    try {
        Use-OwnCaches $places { & (Join-Path $places.Php 'php.exe') artisan edutrust:install --no-ansi --no-interaction "--url=$Address" '--db-host=127.0.0.1' "--db-port=$DatabasePort" '--db-database=edutrust' '--db-username=edutrust' "--db-password=$userPassword" | ForEach-Object { $said.Add("$_"); $_ } | Where-Object { $_ -notmatch 'already installed' } | Out-Host }
        $code = $LASTEXITCODE
    } finally { Pop-Location }
    $already = ($said -join ' ') -match 'already installed|already has accounts'
    if ($code -ne 0 -and -not $already) { throw 'EduTrust could not be installed. What went wrong is written just above. Put it right and run this again.' }

    if ($already -and $moved) { Save-Text $dotEnv ([IO.File]::ReadAllText($dotEnv) -replace '(?m)^APP_URL=[^\r\n]*', "APP_URL=$Address") }

    $caches = Get-OwnCaches $places
    $lines = @('@echo off', "rem EduTrust's own commands, from any folder: $Folder\edutrust edutrust:backup", 'setlocal') +
        @($caches.Keys | ForEach-Object { "set `"$_=$($caches[$_])`"" }) +
        @("pushd `"$app`"", "`"$(Join-Path $places.Php 'php.exe')`" artisan %*", 'set said=%errorlevel%', 'popd', 'exit /b %said%', '')
    Save-Text (Join-Path $Folder 'edutrust.cmd') ($lines -join "`r`n")

    # ------------------------------------------------------------ scheduler

    if (-not $Trial) {
        Write-Step 'Setting up the daily work and the backups'
        Resume-Scheduler $places $settings

        # A server that sleeps answers nobody and makes no backup.
        Invoke-Program 'powercfg.exe' @('/change', 'standby-timeout-ac', '0') 'Keeping this computer awake'
        Invoke-Program 'powercfg.exe' @('/change', 'hibernate-timeout-ac', '0') 'Keeping this computer awake'
        Write-Good 'Every minute, also when nobody is signed in. This computer no longer goes to sleep on mains power.'
    }

    # ---------------------------------------------------------------- check

    Write-Step 'Checking'
    $wrong = @(Test-EduTrust $places $settings)
    foreach ($line in $wrong) { Write-Care $line }
    if ($wrong.Count) { throw 'EduTrust is installed, but not everything is in order: see above. Put it right and run this again.' }
    Write-Good 'EduTrust opens, its secrets do not, and everything runs.'

    if (-not $Trial) {
        $public = @(Get-NetConnectionProfile -ErrorAction SilentlyContinue | Where-Object { $_.NetworkCategory -eq 'Public' })
        foreach ($network in $public) {
            Write-Care "Windows takes the network '$($network.Name)' for a public place, so other computers cannot open EduTrust yet. If it is the school's own network: Settings, Network, $($network.Name), Private network."
        }
    }

    Write-Step 'What to do now'
    if ($already) {
        Write-Note "The school is already set up. Open $Address"
    } else {
        Write-Note 'Open the link above, name the school and create the super admin. The link works once.'
    }
    if ($Trial) {
        Write-Note "This is a trial: it answers this computer only, at http://localhost:$WebPort, and does not start with Windows."
        Write-Note "Stop it with: Install-EduTrust.ps1 -StopTrial -Folder `"$Folder`""
    } else {
        Write-Note "Commands: $Folder\edutrust <command>, in PowerShell or Command Prompt as administrator."
        Write-Note "Passwords of the database: $($places.Private) (administrators only)."
        Write-Note 'Then choose a second folder for the backups: System Settings, Backups.'
    }
} catch {
    Write-Stop $_
    $failed = $true
} finally {
    Stop-Transcript | Out-Null
}
if ($failed) { exit 1 }
