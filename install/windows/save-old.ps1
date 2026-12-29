<#
  EduTrust on Windows, part 1: saves everything of a school on XAMPP before its drive or computer is changed.
  The same approach as I-NNOVA POS (posinnova deploy/windows/save-old.ps1).
  Run in PowerShell as administrator:   powershell -ExecutionPolicy Bypass -File save-old.ps1 -To E:\edutrust-save
  It only reads the old installation. Then, on the new computer:  setup.ps1 -From E:\edutrust-save
  The old drive is already out of its computer? Connect it (USB case or second bay), note its letter, and give its XAMPP folder:
     powershell -ExecutionPolicy Bypass -File save-old.ps1 -To E:\edutrust-save -Old F:\xampp
#>
param(
    [Parameter(Mandatory = $true)][string]$To,
    [string]$App = '',            # the EduTrust folder (found by itself in htdocs\edutrustshsm or htdocs\edutrust)
    [string]$Mysql = 'C:\xampp\mysql\bin',
    [string]$Old = ''   # the XAMPP folder on an old drive connected to this computer
)
$ErrorActionPreference = 'Stop'
function Say($t) { Write-Host "`n== $t" -ForegroundColor Cyan }
function Die($t) { Write-Host "`nSTOP: $t" -ForegroundColor Red; exit 1 }
function EnvOf($file, $key) { $l = Select-String -Path $file -Pattern "^\s*$key\s*=(.*)$" | Select-Object -Last 1; if ($l) { $l.Matches[0].Groups[1].Value.Trim().Trim('"').Trim("'") } else { '' } }

$xampp = 'C:\xampp'
if ($Old) {
    $Old = $Old.TrimEnd('\'); $xampp = $Old
    if (-not (Test-Path "$Old\mysql\data\ibdata1")) { Die "No database in $Old\mysql\data. Is it the right letter? Look in This PC for the old drive." }
    if ($Mysql -eq 'C:\xampp\mysql\bin') { $Mysql = "$Old\mysql\bin" }
}
if (-not $App) { $App = @("$xampp\htdocs\edutrustshsm", "$xampp\htdocs\edutrust") | Where-Object { Test-Path "$_\.env" } | Select-Object -First 1 }
if (-not $App -or -not (Test-Path "$App\.env")) { Die "No EduTrust found in $xampp\htdocs. Give its folder: -App C:\...\edutrustshsm" }
if (-not (Test-Path "$Mysql\mysqldump.exe")) { Die "No mysqldump.exe in $Mysql. Give its folder: -Mysql C:\...\bin" }
New-Item -ItemType Directory -Force $To | Out-Null
Write-Host "EduTrust found in $App"

Say 'Settings (.env)'
Copy-Item "$App\.env" "$To\env.txt" -Force

$work = "$env:SystemDrive\edutrust-old-database"; $server = $null
if ($Old) {
    # The old database is copied to this computer and opened there: nothing is written on the old drive.
    Say 'The old database: copied to this computer'
    robocopy "$Old\mysql\data" "$work\data" /MIR /R:2 /W:2 /NFL /NDL /NJH /NP | Out-Host
    if ($LASTEXITCODE -ge 8) { Die 'Some database files of the old drive cannot be read (listed above). Do not go on: send a photo of this screen to support.' }
    attrib -R "$work\data\*" /S
    robocopy $Mysql "$work\bin" /MIR /R:2 /W:2 /NFL /NDL /NJH /NJS /NP | Out-Null
    if (Test-Path "$Mysql\..\share") { robocopy "$Mysql\..\share" "$work\share" /MIR /R:2 /W:2 /NFL /NDL /NJH /NJS /NP | Out-Null }
    $Mysql = "$work\bin"
    if (-not (Test-Path "$env:SystemRoot\System32\vcruntime140.dll")) {
        Write-Host '   Microsoft Visual C++ is needed first (internet)...'
        curl.exe -fL --retry 5 -sS -o "$env:TEMP\vc_redist.exe" https://aka.ms/vs/17/release/vc_redist.x64.exe
        if ($LASTEXITCODE -ne 0) { Die 'No internet: connect this computer, then run this again.' }
        Start-Process "$env:TEMP\vc_redist.exe" '/install /quiet /norestart' -Wait
    }
}

Say $(if ($Old) { 'Database' } else { 'Database (MySQL must be running)' })
$db = EnvOf "$App\.env" 'DB_DATABASE'; $user = EnvOf "$App\.env" 'DB_USERNAME'; $port = EnvOf "$App\.env" 'DB_PORT'; if (-not $port) { $port = '3306' }
if ($Old) {
    $port = '3399'
    $a = "--no-defaults --basedir=`"$work`" --datadir=`"$work\data`" --port=$port --bind-address=127.0.0.1 --skip-grant-tables --innodb-data-file-path=ibdata1:10M:autoextend --max-allowed-packet=512M --log-error=`"$work\opened.log`""
    $up = $false
    foreach ($try in 1..4) {
        # it may stop once while it repairs what a power cut left: opened again, it carries on
        $server = Start-Process "$Mysql\mysqld.exe" $a -WindowStyle Hidden -PassThru
        Start-Sleep 8
        foreach ($i in 1..300) { if ($server.HasExited) { break }; & cmd /c "`"$Mysql\mysqladmin.exe`" --no-defaults -h 127.0.0.1 -P $port -u root ping >nul 2>&1"; if ($LASTEXITCODE -eq 0 -and -not $server.HasExited) { $up = $true; break }; Start-Sleep 1 }
        if ($up) { break }
        if (-not $server.HasExited) { $server.Kill(); $server.WaitForExit() }
    }
    if (-not $up) { if (Test-Path "$work\opened.log") { Get-Content "$work\opened.log" -Tail 15 | Out-Host }; Die 'The old database does not open. The old drive was not changed: keep it, and send a photo of this screen to support.' }
}
$env:MYSQL_PWD = EnvOf "$App\.env" 'DB_PASSWORD'
& "$Mysql\mysqldump.exe" -h 127.0.0.1 -P $port -u $user --single-transaction --quick --no-tablespaces --triggers --routines --hex-blob --max-allowed-packet=512M --default-character-set=utf8mb4 "--result-file=$To\database.sql" $db
$code = $LASTEXITCODE; $env:MYSQL_PWD = $null
if ($server) { & cmd /c "`"$Mysql\mysqladmin.exe`" --no-defaults -h 127.0.0.1 -P $port -u root shutdown >nul 2>&1"; if (-not $server.WaitForExit(60000)) { $server.Kill() } }
if ($code -ne 0) { Die 'The database could not be saved completely (see the message above). Do NOT remove the old drive.' }
if (-not ((Get-Content "$To\database.sql" -Tail 3) -match 'Dump completed')) { Die 'The database file is not complete. Do NOT remove the old drive.' }

Say 'Photos, logos and documents'
if (Test-Path "$App\storage\app") {
    # The old backups stay where they are: the database was just saved.
    robocopy "$App\storage\app" "$To\storage-app" /E /R:1 /W:1 /NFL /NDL /NJH /NP /XD backups | Out-Host
    if ($LASTEXITCODE -ge 8) { Write-Host 'Some files could not be read (listed above). The rest is saved.' -ForegroundColor Yellow }
}

Say 'Remote access (cloudflared)'
$svc = (Get-ItemProperty 'HKLM:\SYSTEM\CurrentControlSet\Services\Cloudflared' -ErrorAction SilentlyContinue).ImagePath
$places = @("$env:USERPROFILE\.cloudflared", "$env:SystemRoot\System32\config\systemprofile\.cloudflared", 'C:\cloudflared', 'C:\ProgramData\cloudflared')
if ($Old) {
    # the same, on the Windows of the old drive
    $d = Split-Path $Old -Qualifier; $svc = $null
    $places = @(Get-ChildItem "$d\Users" -Directory -Force -ErrorAction SilentlyContinue | ForEach-Object { "$($_.FullName)\.cloudflared" }) + @("$d\Windows\System32\config\systemprofile\.cloudflared", "$d\cloudflared", "$d\ProgramData\cloudflared")
    try {
        New-Item -ItemType Directory -Force "$work\win" | Out-Null
        robocopy "$d\Windows\System32\config" "$work\win" SYSTEM /B /R:1 /W:1 /NFL /NDL /NJH /NJS /NP | Out-Null
        if (Test-Path "$work\win\SYSTEM") {
            & cmd /c "reg load HKLM\EduTrustOld `"$work\win\SYSTEM`" >nul 2>&1"
            if ($LASTEXITCODE -eq 0) {
                foreach ($c in 'ControlSet001', 'ControlSet002') { if (-not $svc) { $svc = (Get-ItemProperty "HKLM:\EduTrustOld\$c\Services\Cloudflared" -ErrorAction SilentlyContinue).ImagePath } }
                [gc]::Collect(); & cmd /c 'reg unload HKLM\EduTrustOld >nul 2>&1'
            }
        }
    } catch { }
}
if ($svc) { Set-Content "$To\cloudflared-service.txt" $svc -Encoding ASCII }
$n = 0
foreach ($d in $places) {
    if (Test-Path $d -ErrorAction SilentlyContinue) {
        $n++; New-Item -ItemType Directory -Force "$To\cloudflared\$n" | Out-Null
        Get-ChildItem $d -File | Where-Object { $_.Extension -in '.yml', '.yaml', '.json', '.pem' } | Copy-Item -Destination "$To\cloudflared\$n" -Force
    }
}
if ($svc -match '--token') { Write-Host 'Tunnel key found and saved.' }
elseif ($n) { Write-Host 'Tunnel settings found and saved.' }
else { Write-Host 'No tunnel found on this computer: have the tunnel key (Cloudflare dashboard) ready.' -ForegroundColor Yellow }

$mb = [math]::Round((Get-Item "$To\database.sql").Length / 1MB, 1)
Write-Host "`nSAVED in $To  (database: $mb MB, complete)." -ForegroundColor Green
Write-Host 'Copy this folder to a second disk before you touch the old computer. It holds passwords and private data: keep it safe.'
if ($Old) { Write-Host "When the new system is checked, delete the folder $work." }
exit 0
