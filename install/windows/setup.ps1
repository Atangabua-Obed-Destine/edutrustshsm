<#
  EduTrust on Windows: sets up a school's computer from nothing, without XAMPP. The database (MariaDB), the web server (Apache
  with PHP) and the tunnel (cloudflared) are Windows services: they start with the computer, before anybody signs in.
  The same approach as I-NNOVA POS (posinnova deploy/windows/setup.ps1), proven on a real computer on 27 December 2026.

  A NEW school, with no old data:          powershell -ExecutionPolicy Bypass -File setup.ps1 -New
     It ends with a link, good for one use, where the school is named and its super admin is made.
  A school saved from XAMPP (save-old.ps1): powershell -ExecutionPolicy Bypass -File setup.ps1 -From E:\edutrust-save
  It can be run again: what is done is kept.
#>
param(
    [string]$From = '',
    [switch]$New,            # a new school, no old data
    [string]$Url = '',       # the address the school's computers will use (this computer's own address if not given)
    [string]$Hostname = '',  # the school's internet address through the tunnel, e.g. st-johns-college.example.com
    [string]$Root = 'C:\edutrust',
    [string]$TunnelToken = '',
    [string]$Branch = 'main',
    [string]$Repo = 'https://github.com/Atangabua-Obed-Destine/edutrustshsm.git',
    [int]$WebPort = 80,
    [int]$DbPort = 3306,
    # The school's area in the cloud (Cloudflare R2): asked for when not given and not in the settings yet.
    [string]$CloudAccount = '',
    [string]$CloudBucket = '',
    [string]$CloudKey = '',
    [string]$CloudSecret = '',
    [switch]$Rehearse   # tries everything without services, in another folder and on other ports
)
$ErrorActionPreference = 'Stop'; $ProgressPreference = 'SilentlyContinue'
[Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12
$MariaV = '10.11.11'; $PhpV = '8.2.29'
$dl = "$Root\downloads"; $maria = "$Root\mariadb"; $data = "$Root\data"; $php = "$Root\php"; $apache = "$Root\apache"; $app = "$Root\www\edutrustshsm"; $bk = "$Root\backups"
$r = $Root -replace '\\', '/'
$path = '/edutrustshsm/public'

function Say($t) { Write-Host "`n== $t" -ForegroundColor Cyan }
function Die($t) { Write-Host "`nSTOP: $t" -ForegroundColor Red; exit 1 }
function Must($what) { if ($LASTEXITCODE -ne 0) { Die "$what did not work (see the message above). Fix it, then run this again." } }
function Get-File($urls, $file) {
    if ((Test-Path $file) -and (Get-Item $file).Length -gt 1000) { return }
    foreach ($u in $urls) {
        Write-Host "   $u"
        curl.exe -fL --retry 5 --retry-delay 3 -A 'Mozilla/5.0' -sS -o "$file.part" $u
        if ($LASTEXITCODE -eq 0) { Move-Item "$file.part" $file -Force; return }
    }
    Die "Could not download $([IO.Path]::GetFileName($file)). Check the internet connection, then run this again."
}
function Write-Text($file, $text) { [IO.File]::WriteAllText($file, $text, (New-Object Text.UTF8Encoding $false)) }
function New-Password { $b = New-Object byte[] 18; [Security.Cryptography.RandomNumberGenerator]::Create().GetBytes($b); ([Convert]::ToBase64String($b) -replace '[^A-Za-z0-9]', 'x') }
function EnvOf($file, $key) { $l = Select-String -Path $file -Pattern "^\s*$key\s*=(.*)$" | Select-Object -Last 1; if ($l) { $l.Matches[0].Groups[1].Value.Trim().Trim('"').Trim("'") } else { '' } }
function Set-EnvKey($file, $key, $value) {
    $lines = @([IO.File]::ReadAllLines($file) | Where-Object { $_ -notmatch "^\s*$key\s*=" }) + "$key=$value"
    Write-Text $file (($lines -join "`r`n") + "`r`n")
}
# The command of a tunnel service that has only its key, with the file that says where visitors go; '' = nothing to change.
function With-Route($cmd, $file) {
    if ($cmd -match '--token' -and $cmd -notmatch '--config' -and $cmd -match '^(.*?)(\s+tunnel\s.*)$') { "$($Matches[1]) --config=`"$file`"$($Matches[2])" } else { '' }
}
function Set-ServiceCommand($name, $cmd) {
    $c = 1; try { $c = (Get-CimInstance Win32_Service -Filter "Name='$name'" | Invoke-CimMethod -MethodName Change -Arguments @{ PathName = $cmd }).ReturnValue } catch { }
    if ($c -ne 0) { Set-ItemProperty "HKLM:\SYSTEM\CurrentControlSet\Services\$name" ImagePath $cmd }
}
function Sql($q) {
    $env:MYSQL_PWD = $rootPw; $out = & "$maria\bin\mysql.exe" -h 127.0.0.1 -P $DbPort -u root -N -B -e $q; $c = $LASTEXITCODE; $env:MYSQL_PWD = $null
    if ($c -ne 0) { Die 'The database refused (see the message above).' }
    $out
}
# Whether the school is there: somebody has an account (the one-time link was used).
function School-Exists($db) {
    $has = Sql "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$db' AND table_name='users'"
    [int]$has -and [int](Sql "SELECT COUNT(*) FROM $db.users") -gt 0
}

if (-not $Rehearse) {
    $me = New-Object Security.Principal.WindowsPrincipal([Security.Principal.WindowsIdentity]::GetCurrent())
    if (-not $me.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) { Die 'Open PowerShell with "Run as administrator", then run this again.' }
}
if ($Root -match '\s') { Die 'The folder must have no space in its name.' }
if ($New -and $From) { Die 'Choose one: -From for a saved school, -New for a new school.' }
if (-not $New -and -not $From) { Die 'Say what to install: -From E:\edutrust-save for a saved school, or -New for a new school.' }
if ($New -and (Test-Path "$Root\data-is-in.txt")) { Die "This computer already holds a saved school in $Root. -New is only for a computer without one." }
if ($From -and (Test-Path "$Root\new-school.txt")) { Die "This computer was set up for a new school in $Root. A saved school cannot be put over it." }
if ($From -and -not (Test-Path "$From\database.sql")) { Die "No database.sql in $From." }
if ($From -and -not (Test-Path "$From\env.txt")) { Die "No env.txt in $From (the old .env)." }
New-Item -ItemType Directory -Force $dl, $bk, "$Root\www", "$Root\web", "$Root\logs" | Out-Null

Say '1/9  Microsoft Visual C++ and Git'
if (-not $Rehearse) {
    Get-File @('https://aka.ms/vs/17/release/vc_redist.x64.exe') "$dl\vc_redist.exe"
    $p = Start-Process "$dl\vc_redist.exe" '/install /quiet /norestart' -Wait -PassThru
    if ($p.ExitCode -notin 0, 1638, 3010) { Die "Visual C++ could not be installed (code $($p.ExitCode))." }
}
if (-not (Get-Command git -ErrorAction SilentlyContinue) -and -not (Test-Path 'C:\Program Files\Git\cmd\git.exe')) {
    Get-File @('https://github.com/git-for-windows/git/releases/download/v2.47.1.windows.1/Git-2.47.1-64-bit.exe') "$dl\git.exe"
    Start-Process "$dl\git.exe" '/VERYSILENT /NORESTART /SUPPRESSMSGBOXES' -Wait
}
$env:Path = "$php;$maria\bin;C:\Program Files\Git\cmd;$env:Path"

Say '2/9  Database (MariaDB)'
if (-not (Test-Path "$maria\bin\mysqld.exe")) {
    Get-File @("https://archive.mariadb.org/mariadb-$MariaV/winx64-packages/mariadb-$MariaV-winx64.zip") "$dl\mariadb.zip"
    Expand-Archive "$dl\mariadb.zip" "$Root\tmp-maria" -Force
    Move-Item "$Root\tmp-maria\mariadb-$MariaV-winx64" $maria; Remove-Item "$Root\tmp-maria" -Recurse -Force
}
$pwFile = "$Root\database-root-password.txt"
if (-not (Test-Path $pwFile)) { Write-Text $pwFile (New-Password) }
$rootPw = [IO.File]::ReadAllText($pwFile).Trim()
if (-not (Test-Path "$data\my.ini")) {
    $a = @("--datadir=$data", "--password=$rootPw", "--port=$DbPort"); if (-not $Rehearse) { $a += '--service=EduTrustDB' }
    & "$maria\bin\mysql_install_db.exe" @a; Must 'Preparing the database'
    $ram = (Get-CimInstance Win32_ComputerSystem).TotalPhysicalMemory / 1GB
    $pool = if ($Rehearse) { '256M' } elseif ($ram -ge 14) { '3G' } elseif ($ram -ge 7) { '1G' } else { '384M' }
    # Every payment is on the disk before the screen says so (flush 1, doublewrite): what a power cut must not take away.
    # EduTrust runs in strict mode, as it was built and tested.
    Write-Text "$data\my.ini" @"
[mysqld]
datadir=$r/data
port=$DbPort
bind-address=127.0.0.1
character-set-server=utf8mb4
collation-server=utf8mb4_unicode_ci
sql_mode=STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION
innodb_buffer_pool_size=$pool
innodb_flush_log_at_trx_commit=1
innodb_doublewrite=1
max_allowed_packet=512M
max_connections=150
log_error=database.log
[client]
port=$DbPort
"@
}
if ($Rehearse) {
    if (-not (Get-NetTCPConnection -LocalPort $DbPort -State Listen -ErrorAction SilentlyContinue)) { Start-Process "$maria\bin\mysqld.exe" "--defaults-file=$data\my.ini" -WindowStyle Hidden }
} else {
    Set-Service EduTrustDB -StartupType Automatic
    sc.exe failure EduTrustDB reset= 86400 actions= restart/5000/restart/15000/restart/60000 | Out-Null
    Start-Service EduTrustDB
}
$up = $false; $env:MYSQL_PWD = $rootPw
foreach ($i in 1..60) { & cmd /c "`"$maria\bin\mysqladmin.exe`" -h 127.0.0.1 -P $DbPort -u root ping >nul 2>&1"; if ($LASTEXITCODE -eq 0) { $up = $true; break }; Start-Sleep 1 }
$env:MYSQL_PWD = $null
if (-not $up) { Die "The database did not start. See $data\database.log" }
$v = Sql 'SELECT VERSION()'; Write-Host "   $v"
if ($v -notmatch 'MariaDB') { Die "Another database already uses port $DbPort on this computer." }

Say '3/9  PHP'
if (-not (Test-Path "$php\php.exe")) {
    $z = "php-$PhpV-Win32-vs16-x64.zip"
    Get-File @("https://downloads.php.net/~windows/releases/archives/$z", "https://windows.php.net/downloads/releases/archives/$z", "https://windows.php.net/downloads/releases/$z") "$dl\php.zip"
    Expand-Archive "$dl\php.zip" $php -Force
}
Get-File @('https://curl.se/ca/cacert.pem') "$dl\cacert.pem"; Copy-Item "$dl\cacert.pem" "$php\cacert.pem" -Force
Write-Text "$php\php.ini" ([IO.File]::ReadAllText("$php\php.ini-production") + @"

; EduTrust
extension_dir="$php\ext"
extension=bz2
extension=curl
extension=fileinfo
extension=gd
extension=gettext
extension=intl
extension=mbstring
extension=exif
extension=mysqli
extension=openssl
extension=pdo_mysql
extension=sodium
extension=zip
zend_extension=opcache
opcache.enable=1
opcache.memory_consumption=192
opcache.max_accelerated_files=30000
; its own cache: with another program on the same PHP version in this computer, the second one would not start
opcache.cache_id="$r"
memory_limit=1024M
max_execution_time=300
max_input_vars=5000
post_max_size=128M
upload_max_filesize=64M
date.timezone=Africa/Douala
curl.cainfo="$php\cacert.pem"
openssl.cafile="$php\cacert.pem"
error_log="$Root\logs\php.log"
"@)
Write-Text "$Root\logs\php-check.php" "<?php foreach (['bcmath','ctype','curl','dom','fileinfo','gd','iconv','intl','mbstring','openssl','pdo_mysql','simplexml','sodium','tokenizer','xml','xmlreader','xmlwriter','zip','zlib'] as `$e) { if (! extension_loaded(`$e)) { echo 'missing: '.`$e.PHP_EOL; exit(1); } } echo '   PHP '.PHP_VERSION.PHP_EOL;"
& "$php\php.exe" "$Root\logs\php-check.php"; Must 'PHP'

Say '4/9  The program (several minutes)'
$git = (Get-Command git).Source
if (-not (Test-Path "$app\artisan")) { & $git clone --quiet --branch $Branch $Repo $app; Must 'Getting the program' }
if (-not $Rehearse) { & $git config --system --add safe.directory ($app -replace '\\', '/') }   # updates may be run by any administrator
Get-File @('https://getcomposer.org/download/latest-stable/composer.phar') "$php\composer.phar"
Write-Text "$php\composer.bat" "@php `"%~dp0composer.phar`" %*`r`n"
Push-Location $app
if (-not (Test-Path "$app\vendor\autoload.php")) { & "$php\php.exe" -d memory_limit=-1 "$php\composer.phar" install --no-dev --no-interaction --optimize-autoloader --no-scripts --quiet; Must 'Getting the libraries' }
if (-not (Test-Path "$app\public\build\manifest.json")) { Die 'The screens are missing from the program (public\build). Get the newest version of EduTrust, then run this again.' }
function Get-Address { (Get-NetIPAddress -AddressFamily IPv4 | Where-Object { $_.IPAddress -match '^(192\.168|10\.|172\.)' } | Select-Object -First 1).IPAddress }
$link = ''; $envFile = "$app\.env"
# What every school's settings hold on this computer: the backups, and where mysqldump is.
$own = @(@('MYSQL_BIN', "$r/mariadb/bin"), @('BACKUP_FOLDER', "$r/backups"))

if ($New) {
    $db = 'edutrust'; $mark = "$Root\new-school.txt"
    Say '5/9  Settings'
    $dbPw = if ((Test-Path $envFile) -and (EnvOf $envFile 'DB_USERNAME') -eq 'edutrust' -and (EnvOf $envFile 'DB_PASSWORD')) { EnvOf $envFile 'DB_PASSWORD' } else { New-Password }
    Sql "CREATE DATABASE IF NOT EXISTS $db CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
    foreach ($h in 'localhost', '127.0.0.1') { Sql "CREATE USER IF NOT EXISTS 'edutrust'@'$h'; ALTER USER 'edutrust'@'$h' IDENTIFIED BY '$dbPw'; GRANT ALL ON $db.* TO 'edutrust'@'$h'" }
    Write-Text $mark (Get-Date).ToString()
    if (Test-Path $envFile) { foreach ($x in $own) { Set-EnvKey $envFile $x[0] $x[1] } }
    & "$php\php.exe" artisan package:discover --quiet; Must 'Preparing the program'
    if (School-Exists $db) {
        Say '6/9  The school is already there: kept as it is'
        & "$php\php.exe" artisan edutrust:update --no-pull; Must 'Updating the school'
    } else {
        Say '6/9  A new, empty school (several minutes)'
        if (-not $Url) { $ip = Get-Address; if (-not $ip) { $ip = 'localhost' }; $Url = "http://$ip$(if ($WebPort -ne 80) { ":$WebPort" })$path" }
        & "$php\php.exe" artisan edutrust:install "--url=$Url" --db-host=127.0.0.1 "--db-port=$DbPort" "--db-database=$db" --db-username=edutrust "--db-password=$dbPw" --no-interaction | Tee-Object -Variable out | Out-Host
        $c = $LASTEXITCODE
        if ($c -ne 0) { Die 'The installation did not finish (see the message above). Run this again.' }
        $link = [regex]::Match(($out -join "`n"), 'https?://\S+/install/[A-Za-z0-9]+').Value
    }
    Say '7/9  Backups'
    foreach ($x in $own) { Set-EnvKey $envFile $x[0] $x[1] }
    & "$php\php.exe" artisan config:clear --quiet
}

if ($From) {
    Say '5/9  Settings'
    if (-not (Test-Path $envFile)) { Copy-Item "$From\env.txt" $envFile }
    $db = EnvOf "$From\env.txt" 'DB_DATABASE'
    $dbPw = if ((EnvOf $envFile 'DB_USERNAME') -eq 'edutrust' -and (EnvOf $envFile 'DB_PASSWORD')) { EnvOf $envFile 'DB_PASSWORD' } else { New-Password }
    foreach ($x in @(@('DB_HOST', '127.0.0.1'), @('DB_PORT', $DbPort), @('DB_USERNAME', 'edutrust'), @('DB_PASSWORD', $dbPw), @('APP_ENV', 'production'), @('APP_DEBUG', 'false')) + $own) { Set-EnvKey $envFile $x[0] $x[1] }
    # On XAMPP the folder may have been called edutrust: here it is edutrustshsm.
    $old = EnvOf $envFile 'APP_URL'
    if ($old -match '/edutrust/public/?$') { Set-EnvKey $envFile 'APP_URL' ($old -replace '/edutrust/public/?$', $path) }
    Sql "CREATE DATABASE IF NOT EXISTS $db CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
    foreach ($h in 'localhost', '127.0.0.1') { Sql "CREATE USER IF NOT EXISTS 'edutrust'@'$h'; ALTER USER 'edutrust'@'$h' IDENTIFIED BY '$dbPw'; GRANT ALL ON $db.* TO 'edutrust'@'$h'" }

    Say '6/9  The data (this can take several minutes)'
    if (Test-Path "$Root\data-is-in.txt") { Write-Host '   Already there: kept as it is.' }
    else {
        # Anything here is an import that stopped half-way: nobody ever worked in it.
        Sql "DROP DATABASE $db; CREATE DATABASE $db CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
        Write-Text "$Root\logs\import.cmd" "@`"$maria\bin\mysql.exe`" -h 127.0.0.1 -P $DbPort -u root --max-allowed-packet=512M --default-character-set=utf8mb4 $db < `"$From\database.sql`"`r`n"
        $env:MYSQL_PWD = $rootPw; & cmd /c "$Root\logs\import.cmd"; $c = $LASTEXITCODE; $env:MYSQL_PWD = $null
        if ($c -ne 0) { Die 'The data could not be read completely (see the message above). The saved folder is untouched.' }
        Write-Text "$Root\data-is-in.txt" (Get-Date).ToString()
    }
    if (Test-Path "$From\storage-app") { robocopy "$From\storage-app" "$app\storage\app" /E /R:1 /W:1 /NFL /NDL /NJH /NJS /NP /XD backups | Out-Null }

    Say '7/9  Bringing the data up to the present version'
    foreach ($f in 'config', 'routes-v7', 'packages', 'services') { Remove-Item "$app\bootstrap\cache\$f.php" -ErrorAction SilentlyContinue }
    & "$php\php.exe" artisan package:discover --quiet; Must 'Preparing the program'
    & "$php\php.exe" artisan edutrust:update --no-pull; Must 'Updating the data'
    if (-not (Test-Path "$app\public\storage")) { & "$php\php.exe" artisan storage:link }
}
Pop-Location

Say '8/9  Web server (Apache)'
if (-not (Test-Path "$apache\bin\httpd.exe")) {
    if (-not (Test-Path "$dl\apache.zip")) {
        # Its site keeps only the newest version, so the address is asked there, and to Windows' own installer.
        $u = @()
        $page = (curl.exe -fsSL -A 'Mozilla/5.0' https://www.apachelounge.com/download/) -join "`n"
        $u += @([regex]::Matches($page, '/download/VS\d+/binaries/httpd-[\d.]+-\d+-[Ww]in64-VS\d+\.zip') | ForEach-Object { 'https://www.apachelounge.com' + $_.Value } | Select-Object -Unique)
        if (Get-Command winget -ErrorAction SilentlyContinue) { $u += @(winget show --id ApacheLounge.httpd -e --accept-source-agreements --disable-interactivity | Select-String 'https://\S+[Ww]in64\S+\.zip' | ForEach-Object { $_.Matches[0].Value }) }
        if (-not $u) { Die "Download the Win64 zip of Apache from www.apachelounge.com/download by hand, save it as $dl\apache.zip, then run this again." }
        Get-File $u "$dl\apache.zip"
    }
    Expand-Archive "$dl\apache.zip" "$Root\tmp-apache" -Force
    Move-Item "$Root\tmp-apache\Apache24" $apache; Remove-Item "$Root\tmp-apache" -Recurse -Force
}
# Only the public folder is served, at the address the computers and the tunnel use.
Write-Text "$Root\web\index.html" "<!doctype html><meta http-equiv=`"refresh`" content=`"0;url=$path/`">"
# A service does not search PHP's folder: what curl, intl and sodium need is loaded by name (without it: error 500).
$libs = foreach ($n in 'libcrypto-*', 'libssl-*', 'libssh2', 'nghttp2', 'icudt*', 'icuuc*', 'icuin*', 'icuio*', 'libsodium', 'php8ts') { Get-ChildItem "$php\$n.dll" | ForEach-Object { "LoadFile `"$r/php/$($_.Name)`"" } }
$libs = $libs -join "`r`n"
Write-Text "$apache\conf\httpd.conf" @"
ServerRoot "$r/apache"
Listen $WebPort
ServerName localhost
LoadModule access_compat_module modules/mod_access_compat.so
LoadModule alias_module modules/mod_alias.so
LoadModule authz_core_module modules/mod_authz_core.so
LoadModule authz_host_module modules/mod_authz_host.so
LoadModule deflate_module modules/mod_deflate.so
LoadModule dir_module modules/mod_dir.so
LoadModule env_module modules/mod_env.so
LoadModule filter_module modules/mod_filter.so
LoadModule headers_module modules/mod_headers.so
LoadModule log_config_module modules/mod_log_config.so
LoadModule mime_module modules/mod_mime.so
LoadModule negotiation_module modules/mod_negotiation.so
LoadModule rewrite_module modules/mod_rewrite.so
LoadModule setenvif_module modules/mod_setenvif.so
$libs
LoadModule php_module "$r/php/php8apache2_4.dll"
PHPIniDir "$r/php"
AddHandler application/x-httpd-php .php
TypesConfig conf/mime.types
AddType application/manifest+json .webmanifest
AddOutputFilterByType DEFLATE text/html text/css text/plain application/javascript text/javascript application/json image/svg+xml
ServerTokens Prod
ServerSignature Off
TraceEnable Off
Timeout 300
KeepAlive On
AcceptFilter http none
EnableSendfile Off
EnableMMAP Off
DirectoryIndex index.php index.html
<IfModule mpm_winnt_module>
    ThreadsPerChild 150
    ThreadStackSize 8388608
</IfModule>
ErrorLog "|bin/rotatelogs.exe -n 7 $r/logs/web-error.log 20M"
LogLevel warn
<Directory />
    AllowOverride None
    Require all denied
</Directory>
DocumentRoot "$r/web"
<Directory "$r/web">
    Require all granted
</Directory>
Alias $path "$r/www/edutrustshsm/public"
<Directory "$r/www/edutrustshsm/public">
    Options FollowSymLinks
    AllowOverride All
    Require all granted
    RewriteEngine On
    RewriteBase $path/
</Directory>
<Directory "$r/www/edutrustshsm/storage/app/public">
    Require all granted
</Directory>
<FilesMatch "^\.">
    Require all denied
</FilesMatch>
"@
& "$apache\bin\httpd.exe" -t; Must 'The web server settings'
if ($Rehearse) {
    # started as Windows starts a service: without PHP's folder in the path
    $was = $env:Path; $env:Path = "$env:SystemRoot\System32;$env:SystemRoot"; Start-Process "$apache\bin\httpd.exe" -WindowStyle Hidden; $env:Path = $was
}
else {
    if (-not (Get-Service EduTrustWeb -ErrorAction SilentlyContinue)) { & "$apache\bin\httpd.exe" -k install -n EduTrustWeb }
    if (-not (Get-Service EduTrustWeb -ErrorAction SilentlyContinue)) { Die 'The web server service could not be made.' }
    Set-Service EduTrustWeb -StartupType Automatic
    sc.exe config EduTrustWeb depend= Tcpip/Afd/EduTrustDB | Out-Null
    sc.exe failure EduTrustWeb reset= 86400 actions= restart/5000/restart/15000/restart/60000 | Out-Null
    try { Restart-Service EduTrustWeb } catch { Die "The web server did not start. Another program may use port $WebPort (XAMPP's Apache?). See $Root\logs" }
}

Say '9/9  Every day by itself: backups, reminders, reports to EduTrustPay, start with Windows, remote access'
if (-not $Rehearse) {
    # EduTrust's own scheduler makes the daily backup (System Settings > Backups chooses a second folder, a USB disk),
    # sends the fee reminders and the reports to the body's EduTrustPay console.
    $who = New-ScheduledTaskPrincipal -UserId 'SYSTEM' -LogonType ServiceAccount -RunLevel Highest
    $set = New-ScheduledTaskSettingsSet -StartWhenAvailable -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries -MultipleInstances IgnoreNew -ExecutionTimeLimit (New-TimeSpan -Hours 1)
    $act = New-ScheduledTaskAction -Execute "$php\php.exe" -Argument 'artisan schedule:run' -WorkingDirectory $app
    $tr = New-ScheduledTaskTrigger -Once -At (Get-Date).Date -RepetitionInterval (New-TimeSpan -Minutes 1)
    Register-ScheduledTask 'EduTrust every minute' -Action $act -Trigger $tr -Principal $who -Settings $set -Force | Out-Null
    if (-not (Get-NetFirewallRule -DisplayName 'EduTrust' -ErrorAction SilentlyContinue)) { New-NetFirewallRule -DisplayName 'EduTrust' -Direction Inbound -Protocol TCP -LocalPort $WebPort -Action Allow -Profile Any | Out-Null }
    powercfg /change standby-timeout-ac 0; powercfg /change hibernate-timeout-ac 0; powercfg /hibernate off
    try { Add-MpPreference -ExclusionPath $data } catch { Write-Host "Exclude this folder from the antivirus by hand: $data" -ForegroundColor Yellow }
    # The passwords, the settings and the backups are for administrators only.
    icacls $pwFile /inheritance:r /grant '*S-1-5-32-544:F' '*S-1-5-18:F' | Out-Null
    icacls $envFile /inheritance:r /grant '*S-1-5-32-544:F' '*S-1-5-18:F' | Out-Null
    icacls $bk /inheritance:r /grant '*S-1-5-32-544:(OI)(CI)F' '*S-1-5-18:(OI)(CI)F' | Out-Null
    $mp = [Environment]::GetEnvironmentVariable('Path', 'Machine'); foreach ($x in $php, "$maria\bin") { if (($mp -split ';') -notcontains $x) { $mp = "$mp;$x" } }; [Environment]::SetEnvironmentVariable('Path', $mp, 'Machine')

    $cfd = "$Root\cloudflared"; $cf = "$cfd\cloudflared.exe"; New-Item -ItemType Directory -Force $cfd | Out-Null
    Get-File @('https://github.com/cloudflare/cloudflared/releases/latest/download/cloudflared-windows-amd64.exe') $cf
    if (-not (Get-Service Cloudflared -ErrorAction SilentlyContinue)) {
        if (-not $TunnelToken -and $From -and (Test-Path "$From\cloudflared-service.txt") -and ((Get-Content "$From\cloudflared-service.txt" -Raw) -match '--token[\s=]+"?([A-Za-z0-9_\-=]+)')) { $TunnelToken = $Matches[1] }
        $yml = if ($From -and (Test-Path "$From\cloudflared")) { Get-ChildItem "$From\cloudflared" -Recurse -Include *.yml, *.yaml | Select-Object -First 1 }
        if (-not $TunnelToken -and -not $yml) { $TunnelToken = (Read-Host 'Tunnel key from the Cloudflare dashboard (Enter = later)').Trim() }
        if ($TunnelToken -match '(eyJ[A-Za-z0-9_\-=]+)') { $TunnelToken = $Matches[1] }   # the whole command was pasted
        if ($TunnelToken) { & $cf service install $TunnelToken; Must 'The tunnel' }
        elseif ($yml) {
            Copy-Item "$($yml.DirectoryName)\*" $cfd -Force; $c = "$cfd\$($yml.Name)"; $t = [IO.File]::ReadAllText($c)
            if ($t -match '(?m)^\s*credentials-file:\s*(.+?)\s*$') { $t = $t.Replace($Matches[1], "$r/cloudflared/" + [IO.Path]::GetFileName($Matches[1].Trim('"', "'"))) }
            Write-Text $c $t
            & $cf service install; Must 'The tunnel'
            Set-ServiceCommand Cloudflared "`"$cf`" --config=`"$c`" tunnel run"
        }
    }
    # A tunnel made from a computer has no route on the Cloudflare page: with its key alone it answers 503 to everybody.
    # This file gives the route. A tunnel that has routes on the Cloudflare page uses those instead.
    # Not $new: PowerShell names are not case-sensitive, so that would be the -New switch.
    $routed = With-Route (Get-ItemProperty 'HKLM:\SYSTEM\CurrentControlSet\Services\Cloudflared' -ErrorAction SilentlyContinue).ImagePath "$cfd\route.yml"
    if ($routed) { Write-Text "$cfd\route.yml" "ingress:`r`n  - service: http://localhost:$WebPort`r`n"; Set-ServiceCommand Cloudflared $routed }
    if (Get-Service Cloudflared -ErrorAction SilentlyContinue) {
        Set-Service Cloudflared -StartupType Automatic
        sc.exe failure Cloudflared reset= 86400 actions= restart/5000/restart/15000/restart/60000 | Out-Null
        Restart-Service Cloudflared
        # Links in messages to parents and the console's links into this school use the internet address.
        if (-not $Hostname) {
            $now = EnvOf $envFile 'APP_URL'
            if ($now -match '^https://([^/]+)') { $Hostname = $Matches[1] }
            else { $Hostname = (Read-Host "The school's internet address on the tunnel, for example st-johns-college.example.com (Enter = later)").Trim() }
        }
    } else { Write-Host "No tunnel yet. Later:  $cf service install THE-KEY" -ForegroundColor Yellow }
}
if ($Hostname) {
    $Hostname = ($Hostname -replace '^https?://', '' -replace '/.*$', '').Trim()
    Set-EnvKey $envFile 'APP_URL' "https://$Hostname$path"
    Push-Location $app; & "$php\php.exe" artisan config:clear --quiet; Pop-Location
}

# The school's area in the cloud: the backups and every uploaded file go up to it. Kept in the settings only.
if (-not $Rehearse) {
    Say 'The cloud (backups off the computer)'
    if (-not $CloudBucket -and -not (EnvOf $envFile 'CLOUD_BACKUP_BUCKET')) {
        $CloudBucket = (Read-Host "The name of this school's area in the cloud, for example edutrust-st-johns (Enter = later)").Trim()
        if ($CloudBucket) {
            if (-not $CloudAccount) { $CloudAccount = (Read-Host 'The account ID (Cloudflare, R2 page)').Trim() }
            if (-not $CloudKey) { $CloudKey = (Read-Host 'The Access Key ID of this school').Trim() }
            if (-not $CloudSecret) { $CloudSecret = [Runtime.InteropServices.Marshal]::PtrToStringAuto([Runtime.InteropServices.Marshal]::SecureStringToBSTR((Read-Host 'The Secret Access Key of this school' -AsSecureString))).Trim() }
        }
    }
    foreach ($x in @(@('CLOUD_BACKUP_ACCOUNT', $CloudAccount), @('CLOUD_BACKUP_BUCKET', $CloudBucket), @('CLOUD_BACKUP_KEY', $CloudKey), @('CLOUD_BACKUP_SECRET', $CloudSecret))) {
        if ($x[1]) { Set-EnvKey $envFile $x[0] $x[1] }
    }
    Push-Location $app; & "$php\php.exe" artisan config:clear --quiet; Pop-Location
    if (-not (EnvOf $envFile 'CLOUD_BACKUP_BUCKET')) { Write-Host '   Not set up: the backups stay on this computer. Later: run this again with -CloudBucket, -CloudAccount, -CloudKey and -CloudSecret.' -ForegroundColor Yellow }
}

Say 'Check'
Start-Sleep 3
$script:bad = 0
function Check($name, $ok) { if ($ok) { Write-Host "   OK    $name" -ForegroundColor Green } else { Write-Host "   NOT   $name" -ForegroundColor Red; $script:bad++ } }
$base = "http://127.0.0.1:$WebPort$path"
$school = School-Exists $db
if ($school) {
    $code = curl.exe -s -o "$Root\logs\check.html" -w '%{http_code}' -m 90 "$base/login"
    Check 'the sign-in page opens' ($code -eq '200' -and (Select-String -Path "$Root\logs\check.html" -Pattern 'type="password"' -Quiet))
    Check "pupils in the database: $(Sql "SELECT COUNT(*) FROM $db.students")" $true
} else {
    $code = curl.exe -s -o "$Root\logs\check.html" -w '%{http_code}' -m 90 "$base/login"
    Check 'EduTrust answers (it waits for the school to be named)' ($code -in '200', '302')
}
Check 'the settings cannot be read from outside' ((curl.exe -s -o NUL -w '%{http_code}' "http://127.0.0.1:$WebPort/edutrustshsm/.env") -in '403', '404')
if (-not $Rehearse) {
    foreach ($s in 'EduTrustDB', 'EduTrustWeb', 'Cloudflared') {
        if ($s -eq 'Cloudflared' -and -not (Get-Service $s -ErrorAction SilentlyContinue)) { Write-Host '   --    no tunnel yet: works inside the school only' -ForegroundColor Yellow; continue }
        $v = Get-Service $s -ErrorAction SilentlyContinue; Check "$s runs and starts with Windows" ($v -and $v.Status -eq 'Running' -and $v.StartType -eq 'Automatic')
    }
    if (Get-Service Cloudflared -ErrorAction SilentlyContinue) {
        $route = $false
        foreach ($i in 1..10) { foreach ($m in 20241..20245) { if ((curl.exe -s -m 3 "http://127.0.0.1:$m/config") -match '"service":"https?://') { $route = $true } }; if ($route) { break }; Start-Sleep 2 }
        Check 'the tunnel leads visitors to this system' $route
        if ($Hostname) {
            $code = curl.exe -s -o NUL -w '%{http_code}' -m 30 "https://$Hostname$path/login"
            Check "the school opens from the internet: https://$Hostname$path" ($code -in '200', '302')
        }
    }
    $task = Get-ScheduledTask 'EduTrust every minute' -ErrorAction SilentlyContinue
    Check 'the scheduler runs every minute (backups, reminders, EduTrustPay)' ($task -and $task.State -ne 'Disabled')
}
if ($school) {
    Push-Location $app
    & "$php\php.exe" artisan edutrust:backup --no-ansi | Out-Host
    Check 'a backup was made' ($LASTEXITCODE -eq 0)
    if (EnvOf $envFile 'CLOUD_BACKUP_BUCKET') {
        & "$php\php.exe" artisan edutrust:cloud --check --no-ansi | Out-Host
        Check 'the cloud takes this school''s backups' ($LASTEXITCODE -eq 0)
        & "$php\php.exe" artisan edutrust:cloud --seconds=60 --no-ansi | Out-Host
    }
    Write-Host "`n   EduTrustPay:" -ForegroundColor Cyan
    & "$php\php.exe" artisan edutrustpay:doctor --no-ansi | Out-Host
    if ($LASTEXITCODE -ne 0) { Write-Host '   Not reporting yet: see "Connect the school to EduTrustPay" in the guide (README, section 2).' -ForegroundColor Yellow }
    Pop-Location
}
if (-not $Rehearse) { $ip = Get-Address; Write-Host "`n   In the school:  http://$ip$(if ($WebPort -ne 80) { ":$WebPort" })$path" }
Write-Host "   Address in the settings:  $(EnvOf $envFile 'APP_URL')"
if ($link) {
    Write-Host "`nLAST STEP: open this link in the browser of this computer, name the school and make its super admin." -ForegroundColor Cyan
    Write-Host "   $link"
    Write-Host '   It works once. Lost? Run this again: it gives a new one, until the school exists.'
    Write-Host '   Then: System Settings > EdutrustPay Reporting, to connect the school to its body (README, section 2).'
}
if ($script:bad) { Write-Host "`n$($script:bad) thing(s) to look at, above. Send a photo of this screen to support." -ForegroundColor Yellow; exit 1 }
Write-Host "`nREADY. Restart the computer once and check that it all comes back by itself." -ForegroundColor Green
