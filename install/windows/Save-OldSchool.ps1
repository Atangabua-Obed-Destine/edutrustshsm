<#
.SYNOPSIS
    Saves a school from an old EduTrust on XAMPP: its database, its pictures
    and documents, and its settings. Also when that computer no longer works.

.DESCRIPTION
    Only reads the old installation. With -Old (the XAMPP folder of an old
    drive connected to this computer, by USB or in a second bay) the old
    database folder is first copied to this computer and opened there, on a
    port of its own: nothing is ever written on the old drive.

    It leaves, in the folder given with -To:
      database.sql   the whole database, checked to its last line
      storage-app    pictures, logos, receipts and documents
      env.txt        the old settings (.env): passwords and the key
    Then, on the new installation:
      C:\EduTrust\edutrust edutrust:pack-old "<To>\database.sql" --files="<To>\storage-app"
      C:\EduTrust\edutrust edutrust:restore "<the zip it names>" --last-receipt=<number>
    (README, section 9.)

.EXAMPLE
    The old computer still starts, XAMPP's MySQL runs:
    powershell -ExecutionPolicy Bypass -File Save-OldSchool.ps1 -To E:\school-save

.EXAMPLE
    The old drive is connected to this computer as F: (as administrator):
    powershell -ExecutionPolicy Bypass -File Save-OldSchool.ps1 -To E:\school-save -Old F:\xampp
#>
[CmdletBinding()]
param(
    # Where to save. A USB disk or a folder on this computer; not the old drive.
    [Parameter(Mandatory = $true)] [string] $To,
    # The XAMPP folder of an old drive connected to this computer.
    [string] $Old = '',
    # The XAMPP of this computer, when it is the old one and still runs.
    [string] $Xampp = 'C:\xampp',
    # The EduTrust folder in htdocs, when it cannot be found.
    [string] $App = '',
    # The port the copy of an old database is opened on.
    [int] $Port = 3395
)

. (Join-Path $PSScriptRoot 'EduTrust.Common.ps1')
trap { Write-Stop $_; exit 1 }

function Read-OldEnv([string] $File, [string] $Key) {
    $value = ''
    foreach ($line in [IO.File]::ReadAllLines($File)) {
        if ($line -match "^\s*$Key\s*=(.*)$") { $value = $Matches[1].Trim().Trim('"').Trim("'") }
    }
    return $value
}

# The last few thousand characters of a file that may be very big.
function Read-Tail([string] $File) {
    $stream = [IO.File]::OpenRead($File)
    try {
        $length = [Math]::Min(4096, $stream.Length)
        [void] $stream.Seek(-$length, [IO.SeekOrigin]::End)
        $bytes = New-Object byte[] $length
        [void] $stream.Read($bytes, 0, $length)
        return [Text.Encoding]::UTF8.GetString($bytes)
    } finally { $stream.Close() }
}

# An EduTrust folder: a Laravel project with EduTrust's own parts.
function Test-EduTrustFolder([string] $Folder) {
    return (Test-Path -LiteralPath (Join-Path $Folder 'artisan')) -and (Test-Path -LiteralPath (Join-Path $Folder '.env')) -and
        ((Test-Path -LiteralPath (Join-Path $Folder 'app\Services\Backup\SchoolBackup.php')) -or
         (Test-Path -LiteralPath (Join-Path $Folder 'resources\views\admin\report-cards')))
}

$base = $(if ($Old) { $Old } else { $Xampp }).TrimEnd('\')
$To = $ExecutionContext.SessionState.Path.GetUnresolvedProviderPathFromPSPath($To).TrimEnd('\')

# ------------------------------------------------------------------ checks

Write-Step 'Looking at the old installation'
# As administrator, files are read whatever their old Windows allowed (/B).
$asAdmin = Test-Administrator
$readAll = @(if ($asAdmin) { '/B' })
if (-not (Test-Path -LiteralPath (Join-Path $base 'mysql\bin\mysqldump.exe'))) { throw "No XAMPP in $base (no mysql\bin\mysqldump.exe). Is it the right letter? Look in This PC for the old drive, then give its XAMPP folder: -Old F:\xampp" }
if ($Old -and -not (Test-Path -LiteralPath (Join-Path $base 'mysql\data\ibdata1'))) { throw "No database in $base\mysql\data. Is it the right drive?" }

if (-not $App) {
    $found = @(Get-ChildItem -LiteralPath (Join-Path $base 'htdocs') -Directory -ErrorAction SilentlyContinue | Where-Object { Test-EduTrustFolder $_.FullName })
    if ($found.Count -eq 0) { throw "No EduTrust found in $base\htdocs. Give its folder: -App $base\htdocs\<name>" }
    if ($found.Count -gt 1) { throw "More than one EduTrust in $base\htdocs ($(($found | ForEach-Object Name) -join ', ')). Say which: -App $base\htdocs\<name>" }
    $App = $found[0].FullName
}
$App = $App.TrimEnd('\')
if (-not (Test-EduTrustFolder $App)) { throw "$App is not an EduTrust folder (no artisan or .env)." }
if ($To -eq $base -or $To.StartsWith("$base\", 'OrdinalIgnoreCase') -or $To.StartsWith("$App\", 'OrdinalIgnoreCase')) { throw "Save somewhere else than the old installation ($To). Use a USB disk or a folder on this computer, such as C:\school-save." }
Write-Good "EduTrust: $App"

$envFile = Join-Path $App '.env'
$database = Read-OldEnv $envFile 'DB_DATABASE'
if (-not $database) { throw "The old .env names no database (DB_DATABASE)." }
New-Item -ItemType Directory -Force -Path $To | Out-Null
if (Test-Path -LiteralPath (Join-Path $To 'database.sql')) { throw "$To already holds a database.sql. Give an empty folder, or move the old one away." }

Write-Step 'Settings (.env)'
Copy-Item -LiteralPath $envFile -Destination (Join-Path $To 'env.txt')
Write-Good 'Saved as env.txt. It holds passwords and the key: keep it private.'

# ---------------------------------------------------------------- database

$bin = Join-Path $base 'mysql\bin'
$work = Join-Path $env:SystemDrive 'edutrust-old-database'
$server = $null
$sql = Join-Path $To 'database.sql'
$dumpOptions = @('--single-transaction', '--quick', '--skip-lock-tables', '--no-tablespaces', '--hex-blob', '--default-character-set=utf8mb4', '--max-allowed-packet=512M', "--result-file=$sql")

if ($Old) {
    Write-Step 'The old database: copied to this computer'
    if (Test-Port $Port) { throw "Port $Port is in use on this computer. Choose another: -Port 3396" }
    # Read only; nothing is written on the old drive.
    & robocopy.exe (Join-Path $base 'mysql\data') (Join-Path $work 'data') /MIR @readAll /R:2 /W:2 /NFL /NDL /NJH /NP | Out-Host
    if ($LASTEXITCODE -ge 8) {
        if (-not $asAdmin) { throw 'Some database files of the old drive cannot be read (listed above). Open PowerShell as administrator and run this again.' }
        throw 'Some database files of the old drive cannot be read (listed above). Do not go on, and keep the old drive: send a photo of this screen to support.'
    }
    & attrib.exe -R (Join-Path $work 'data\*') /S | Out-Null
    & robocopy.exe $bin (Join-Path $work 'bin') /MIR /R:2 /W:2 /NFL /NDL /NJH /NJS /NP | Out-Null
    if (Test-Path -LiteralPath (Join-Path $base 'mysql\share')) { & robocopy.exe (Join-Path $base 'mysql\share') (Join-Path $work 'share') /MIR /R:2 /W:2 /NFL /NDL /NJH /NJS /NP | Out-Null }
    $bin = Join-Path $work 'bin'

    if (-not (Test-Path -LiteralPath (Join-Path $env:SystemRoot 'System32\vcruntime140.dll'))) {
        Write-Note 'The Visual C++ libraries are needed first (from the internet)...'
        $setup = Join-Path $env:TEMP $Runtime.file
        Invoke-Program $Curl @('-sSL', '--fail', '--retry', '3', '-o', $setup, $Runtime.url) 'Downloading the Visual C++ libraries'
        $result = (Start-Process -FilePath $setup -ArgumentList '/install /quiet /norestart' -Wait -PassThru).ExitCode
        if ($result -notin 0, 1638, 3010) { throw "The Visual C++ libraries could not be installed (exit code $result)." }
    }

    # The sizes the old MySQL was made with, from its my.ini.
    $extra = @()
    $ini = Join-Path $base 'mysql\bin\my.ini'
    if (Test-Path -LiteralPath $ini) {
        foreach ($line in [IO.File]::ReadAllLines($ini)) {
            if ($line -match '^\s*(innodb_data_file_path|innodb_log_file_size|innodb_page_size)\s*=\s*(\S+)') { $extra += "--$($Matches[1].Replace('_', '-'))=$($Matches[2])" }
        }
    }

    Write-Step "The old database: opened on port $Port"
    $arguments = @('--no-defaults', "--basedir=`"$work`"", "--datadir=`"$work\data`"", "--port=$Port", '--bind-address=127.0.0.1',
        '--skip-grant-tables', '--skip-name-resolve', '--max-allowed-packet=512M', "--log-error=`"$work\opened.log`"") + $extra
    $up = $false
    foreach ($try in 1..4) {
        # After a power cut it may stop once while it repairs; opened again, it carries on.
        $server = Start-Process -FilePath (Join-Path $bin 'mysqld.exe') -ArgumentList ($arguments -join ' ') -WindowStyle Hidden -PassThru
        for ($i = 0; $i -lt 300 -and -not $server.HasExited; $i++) {
            if (Test-Port $Port) { $up = $true; break }
            Start-Sleep -Seconds 1
        }
        if ($up) { break }
        if (-not $server.HasExited) { $server.Kill(); $server.WaitForExit() }
    }
    if (-not $up) {
        if (Test-Path -LiteralPath "$work\opened.log") { Get-Content -LiteralPath "$work\opened.log" -Tail 15 | Out-Host }
        throw 'The old database does not open (its messages are just above). The old drive was not changed: keep it, and send a photo of this screen to support.'
    }
    Write-Good 'Opened.'
    $dumpOptions = @('--no-defaults', '-h', '127.0.0.1', '-P', "$Port", '-u', 'root') + $dumpOptions
} else {
    Write-Step 'The database (XAMPP''s MySQL must be running)'
    $dbPort = Read-OldEnv $envFile 'DB_PORT'
    if (-not $dbPort) { $dbPort = '3306' }
    if (-not (Test-Port ([int] $dbPort))) { throw "MySQL does not answer on port $dbPort. Start it in the XAMPP Control Panel and run this again. If it does not start, connect this drive to another computer and use -Old." }
    $env:MYSQL_PWD = Read-OldEnv $envFile 'DB_PASSWORD'
    $dumpOptions = @('-h', '127.0.0.1', '-P', $dbPort, '-u', (Read-OldEnv $envFile 'DB_USERNAME')) + $dumpOptions
}

try {
    Write-Step "Saving the database $database"
    Invoke-Program (Join-Path $bin 'mysqldump.exe') ($dumpOptions + @($database)) 'Saving the database'
} finally {
    $env:MYSQL_PWD = $null
    if ($server -and -not $server.HasExited) {
        & (Join-Path $bin 'mysqladmin.exe') --no-defaults -h 127.0.0.1 -P $Port -u root shutdown 2>&1 | Out-Null
        if (-not $server.WaitForExit(60000)) { $server.Kill() }
    }
}
if ((Read-Tail $sql) -notmatch 'Dump completed') { throw 'The database file is not complete. Do NOT remove the old drive.' }
Write-Good ("Saved: database.sql, {0:N1} MB, complete." -f ((Get-Item -LiteralPath $sql).Length / 1MB))

# ------------------------------------------------------------------- files

Write-Step 'Pictures, logos, receipts and documents'
$storage = Join-Path $App 'storage\app'
if (Test-Path -LiteralPath $storage) {
    # Old backups and leftovers are not the school's files.
    & robocopy.exe $storage (Join-Path $To 'storage-app') /E @readAll /R:1 /W:1 /XD backups tmp livewire-tmp /NFL /NDL /NJH /NP | Out-Host
    if ($LASTEXITCODE -ge 8) { Write-Care 'Some files could not be read (listed above). The rest is saved.' }
    else { Write-Good 'Saved in storage-app.' }
} else {
    Write-Care "No folder ${storage}: there are no uploaded files to save."
}

Write-Host ''
Write-Good "SAVED in $To"
Write-Note 'Copy this folder to a second disk before you touch the old drive. It holds passwords and private data: keep it safe.'
Write-Note 'Next, on the new installation (README, section 9):'
Write-Note "  C:\EduTrust\edutrust edutrust:pack-old `"$sql`" --files=`"$To\storage-app`""
if ($Old) { Write-Note "When the new EduTrust is checked, delete the folder $work." }
exit 0
