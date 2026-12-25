<#
.SYNOPSIS
    Brings a school's EduTrust up to date.

.DESCRIPTION
    Fetches the new version while the school goes on working, then closes
    EduTrust for some minutes: it makes a backup, puts the new version in place,
    changes the database, builds the screens, and opens it again. If something
    fails half way EduTrust stays closed, so that nobody works on half an
    update: put right what it names and run it again, or go back with -Undo.

    With -Programs it also brings PHP, Apache, MariaDB, Node.js and Composer to
    their newest safe release. Do that a few times a year. A program that does
    not start after its update is put back as it was.

.EXAMPLE
    powershell -ExecutionPolicy Bypass -File C:\EduTrust\app\install\windows\Update-EduTrust.ps1

.EXAMPLE
    powershell -ExecutionPolicy Bypass -File C:\EduTrust\app\install\windows\Update-EduTrust.ps1 -Programs

.EXAMPLE
    An update stopped half way and cannot be finished today: the version and the
    database of before come back, and EduTrust opens.
    powershell -ExecutionPolicy Bypass -File C:\EduTrust\app\install\windows\Update-EduTrust.ps1 -Undo
#>
[CmdletBinding()]
param(
    [string] $Folder = 'C:\EduTrust',
    # Also PHP, Apache, MariaDB, Node.js and Composer.
    [switch] $Programs,
    # A folder that already holds the downloaded programs.
    [string] $Downloads = '',
    # Only the programs: leave EduTrust itself as it is.
    [switch] $ProgramsOnly,
    # Take an update back that stopped half way.
    [switch] $Undo
)

. (Join-Path $PSScriptRoot 'EduTrust.Common.ps1')
$only = $null
trap { Write-Stop $_; if ($only) { $only.Close() }; exit 1 }

$app = (Resolve-Path -LiteralPath (Join-Path $PSScriptRoot '..\..')).Path.TrimEnd('\')
$Folder = $ExecutionContext.SessionState.Path.GetUnresolvedProviderPathFromPSPath($Folder).TrimEnd('\')
$places = Get-Places $Folder $app
$settings = Read-Settings $places
if (-not $settings) { throw "There is no EduTrust in $Folder. Say where it is with -Folder." }
if ($settings.app -ne $app) { throw "$Folder belongs to the EduTrust in $($settings.app). Run the update that is in there." }
if (-not $settings.trial -and -not (Test-Administrator)) { throw 'Open PowerShell as administrator (right click, Run as administrator) and run this again.' }

$git = (Get-Command git.exe -ErrorAction SilentlyContinue | Select-Object -First 1)
if (-not $git -and -not $ProgramsOnly) { throw 'Git is not installed on this computer: the new version cannot be fetched.' }
# Whoever cloned the code may not be the person who updates it. And what git
# keeps for itself goes to the disk at once, for the day the power goes.
$safe = @('-c', "safe.directory=$(ConvertTo-Slashes $app)", '-c', 'core.fsync=all', '-C', $app)

# Held until the end: a backup says nothing for minutes, and somebody opens a second window.
try { $only = [IO.File]::Open((Join-Path $places.Config 'update.lock'), 'OpenOrCreate', 'ReadWrite', 'None') }
catch { throw 'EduTrust is being updated in another window. Let that one finish: a backup with many photos takes a while.' }

# ------------------------------------------------------------ an unfinished one

# What an update has to know when it is run again after a power cut: the version
# before it, the one it was bringing, and the backup made in between. The note
# is there as long as EduTrust is closed for an update.
$note = Join-Path $places.Config 'update-unfinished.json'
$opened = Join-Path $places.Config 'update-opened.json'
$shut = Join-Path $app 'storage\framework\down'
$kept = $null
if (Test-Path -LiteralPath $note) {
    # EduTrust is closed first and the note written after. A closing that is
    # newer means that somebody opened it by hand in between, and people worked.
    if ((Test-Path -LiteralPath $shut) -and (Get-Item -LiteralPath $shut).CreationTimeUtc -le (Get-Item -LiteralPath $note).CreationTimeUtc) {
        # Not Get-Content: it takes the file for the old Windows encoding, and a
        # backup in a folder named with an accent would not be found.
        $kept = [IO.File]::ReadAllText($note) | ConvertFrom-Json
    } else {
        # Its backup is old, so it is no way back any more. But the update still has to be finished.
        Move-Item -LiteralPath $note -Destination $opened -Force
    }
}

# Where EduTrust keeps its backups. Laravel takes the last line of a name.
function Get-BackupFolder {
    # To the quotation mark that opened it: a name like l'ecole has one inside.
    $said = [regex]::Matches([IO.File]::ReadAllText((Join-Path $app '.env')), '(?m)^BACKUP_FOLDER=[ \t]*(?:"(?<v>[^"\r\n]*)"|''(?<v>[^''\r\n]*)''|(?<v>[^#\r\n]*))')
    if ($said.Count) { $value = $said[$said.Count - 1].Groups['v'].Value.Trim(); if ($value) { return $value } }
    return Join-Path $app 'storage\app\backups'
}

# EduTrust itself writes down that it is putting a backup back, before it empties the database.
$state = Join-Path (Get-BackupFolder) 'status.json'
if ((Test-Path -LiteralPath $state) -and [IO.File]::ReadAllText($state) -match '"restore_unfinished":\s*true') {
    if (-not $kept) {
        # The next run has to do the libraries and the screens too, also when somebody brought the code by then.
        if (-not (Test-Path -LiteralPath $opened)) { Save-Text $opened '{}' }
        throw "A backup was being put back and that did not end, so the database is not whole. Put it back first: $Folder\edutrust edutrust:restore `"the address of the backup`" . EduTrust opens by itself when that is done. Then run the update. If putting it back stops at the same place again, bring the newest version first: git -C `"$app`" pull --ff-only , then put the backup back, then run the update."
    }
    if (-not $Undo) { Write-Care 'Going back to the version before was cut off. That is finished first.' }
    $Undo = $true
}

if ($Undo -and -not $kept) {
    if (Test-Path -LiteralPath $opened) { throw 'EduTrust was opened by hand after the update that stopped. Going back now would lose what was recorded since, so nothing was taken back. Run the update again without -Undo: it makes a new backup and finishes.' }
    if (-not (Test-Path -LiteralPath $shut)) { throw 'No update stopped half way here: there is nothing to take back.' }
    # Cut off during the backup, before anything was changed.
    Start-Database $places $settings
    Invoke-Artisan $places @('up') 'Opening EduTrust'
    Write-Good 'No update had changed anything. EduTrust was only closed, and is open again.'
    Resume-Scheduler $places $settings
    $only.Close()
    exit 0
}
if ($kept -and ($Programs -or $ProgramsOnly)) {
    Write-Care 'The last update of EduTrust was not finished. Only that is done now. Run this once more afterwards for the programs.'
    $Programs = $false
    $ProgramsOnly = $false
}

# In place, so that it keeps the time it was made, and at once on the disk: the
# second time is just before the database is changed.
function Save-Note($Kept) {
    $bytes = [Text.Encoding]::UTF8.GetBytes((ConvertTo-Json $Kept))
    $file = [IO.File]::Create($note)
    try { $file.Write($bytes, 0, $bytes.Length); $file.Flush($true) } finally { $file.Close() }
}

# The code of one version, whatever a power cut left of it. Nothing of the
# school is among these files, and the first run saw that nobody had changed them.
# Git goes by its list of files, which may be damaged, and by their size and
# time, which may be right on a file of nothing but zeros: so it gets a new list,
# of both versions, and writes every file again.
function Reset-Code([string] $Version) {
    Remove-Item -LiteralPath (Join-Path $app '.git\index.lock'), (Join-Path $app '.git\index') -Force -ErrorAction SilentlyContinue
    Invoke-Program $git.Source ($safe + @('read-tree', $kept.before)) 'Putting the files in order'
    Invoke-Program $git.Source ($safe + @('reset', '--hard', '--quiet', $kept.target)) 'Putting the files in order'
    if ($Version -ne $kept.target) { Invoke-Program $git.Source ($safe + @('reset', '--hard', '--quiet', $Version)) 'Putting the files in order' }
}

# Composer does not see a damaged library, or trips over it: then all of them come anew.
function Repair-Libraries {
    try { Install-Libraries $places -Fetched; return } catch { Write-Care 'The PHP libraries could not be completed. They are put in place anew.' }
    $vendor = Join-Path $app 'vendor'
    $aside = Join-Path $app 'bootstrap\administrator\vendor'
    Remove-Tree $aside
    if (Test-Path -LiteralPath $vendor) { Move-Folder $vendor $aside }
    try { Install-Libraries $places -Fetched } catch {
        $why = $_
        if (Test-Path -LiteralPath $aside) { Remove-Tree $vendor; Move-Folder $aside $vendor }
        throw $why
    }
    Remove-Tree $aside
}

function Read-Version([string] $Name) {
    $said = [string] (& $git.Source @safe rev-parse --verify --quiet $Name)
    if ($LASTEXITCODE -ne 0) { return '' }
    return $said
}

# The database is behind the code: somebody brought the code by hand.
function Test-Pending {
    Push-Location -LiteralPath $app
    try { Use-OwnCaches $places { & (Join-Path $places.Php 'php.exe') artisan migrate:status --pending=3 --no-ansi | Out-Null } } finally { Pop-Location }
    return $LASTEXITCODE -ne 0
}

# Brings the libraries of the new version into the stores of Composer and npm
# while the school still works. A line that breaks off later stops nothing.
function Save-NextLibraries([string] $Version) {
    $next = Join-Path $places.Downloads 'next'
    $packed = "$next.tar"
    Remove-Tree $next
    New-Item -ItemType Directory -Force -Path $next | Out-Null
    try {
        $wanted = 'composer.json', 'composer.lock', 'package.json', 'package-lock.json', 'packages'
        $there = @(& $git.Source @safe ls-tree --name-only $Version | Where-Object { $_ -in $wanted })
        Invoke-Program $git.Source ($safe + @('archive', '--format=tar', "--output=$packed", $Version) + $there) 'Reading the new version'
        Invoke-Program $Tar @('-xf', $packed, '-C', $next) 'Reading the new version'
        Install-Libraries $places $next @('--no-scripts', '--download-only')
        Invoke-Npm $places @('ci', '--ignore-scripts', '--no-audit', '--no-fund') 'Fetching what the screens are built from' $next
    } finally {
        Remove-Item -LiteralPath $packed -Force -ErrorAction SilentlyContinue
        Remove-Tree $next
    }
}

function Save-Backup {
    Write-Step 'Making a backup'
    Write-Note 'With many photos this takes some minutes, and nothing is written here meanwhile. Leave this window open.'
    # The one that was not there before. By its date it may not be the newest: a clock can be wrong.
    $where = Get-BackupFolder
    $had = @(Get-ChildItem -LiteralPath $where -Filter 'edutrust_*.zip' -File -ErrorAction SilentlyContinue | ForEach-Object { $_.Name })
    Invoke-Artisan $places @('edutrust:backup', '--no-ansi') 'The backup'
    $zip = Get-ChildItem -LiteralPath $where -Filter 'edutrust_*.zip' -File | Where-Object { $_.Name -notin $had } | Select-Object -First 1
    if (-not $zip) { throw "The backup that was just made is not in $where." }
    Write-Good "Kept in $($zip.FullName)"
    return $zip.FullName
}

function Open-EduTrust {
    # The web server has files ready of the version before; they are not this one's.
    Clear-WebCaches $places
    Invoke-Artisan $places @('optimize:clear', '--no-ansi') 'Clearing what was kept ready'
    Invoke-Artisan $places @('up') 'Opening EduTrust'
    Remove-Item -LiteralPath $note, $opened -Force -ErrorAction SilentlyContinue
}

# ------------------------------------------------------------------- programs

function Write-WebConf { Write-ApacheConf $places $settings.webPort $(if ($settings.trial) { "127.0.0.1:$($settings.webPort)" } else { "$($settings.webPort)" }) }

# Puts the newest release in the place of the old one, and the old one back
# when the new one does not work.
function Update-Program($Item, [string] $From, [string] $Program, [scriptblock] $Stop, [scriptblock] $Prepare, [scriptblock] $Start) {
    $has = Get-InstalledFile $Program
    if ($has -eq $Item.file) { Write-Note "$($Item.name) $($Item.version): already the newest"; return }
    $number = [regex]::Match($has, '\d+\.\d+\.\d+').Value
    if ($number -and [version] $number -gt [version] $Item.version) { Write-Note "$($Item.name) $number is newer than the $($Item.version) in that folder: left as it is"; return }

    $new = Expand-Program (Join-Path $From $Item.file) $Program (Get-InnerFolder $Item.name)
    $old = "$Program.old"
    Remove-Tree $old
    if ($Prepare) { & $Prepare $new }

    # A window left open in that folder is enough for Windows to keep it.
    try { & $Stop; Move-Folder $Program $old } catch { & $Start; throw }
    try {
        Move-Folder $new $Program
        & $Start
        $wrong = @(Test-EduTrust $places $settings)
        if ($wrong.Count) { throw ($wrong -join ' ') }
    } catch {
        $why = $_.Exception.Message
        Write-Care "$($Item.name) $($Item.version) does not work here: $why"
        Write-Care 'Putting the one before it back.'
        try { & $Stop } catch { Write-Verbose $_.Exception.Message }
        if (Test-Path -LiteralPath $Program) { Remove-Item -LiteralPath $Program -Recurse -Force }
        Move-Folder $old $Program
        & $Start
        throw "$($Item.name) was not updated. EduTrust runs with the one it had. Send the message above to the makers of EduTrust."
    }
    # Without its mark it is rubbish, also when only half of it can be removed now.
    Remove-Item -LiteralPath (Join-Path $old 'edutrust-installed.txt') -Force -ErrorAction SilentlyContinue
    Remove-Tree $old
    Write-Good "$($Item.name) $($Item.version)"
}

# A power cut between taking the old program away and trying the new one: the
# old one is still there with its mark, and it is the one that is known to work.
function Restore-Programs {
    $back = @($places.Php, $places.Apache, $places.MariaDb, $places.Node | Where-Object { Get-InstalledFile "$_.old" })
    if (-not $back.Count) { return }
    Write-Step 'The last update of the programs was cut off'
    Suspend-Scheduler $places $settings
    try { Stop-Web $places $settings } catch { Write-Verbose $_.Exception.Message }
    if ($back -contains $places.MariaDb) { try { Stop-Database $places $settings } catch { Write-Verbose $_.Exception.Message } }
    foreach ($program in $back) {
        if (Test-Path -LiteralPath $program) { Remove-Item -LiteralPath $program -Recurse -Force }
        Move-Folder "$program.old" $program
        Write-Good "$(Split-Path $program -Leaf): the one before it is back"
    }
    Write-WebConf
    Start-Database $places $settings
    Start-Web $places $settings
}

# ---------------------------------------------------------------------- update

New-Item -ItemType Directory -Force -Path $places.Logs | Out-Null
Start-Transcript -LiteralPath (Join-Path $places.Logs "update-$(Get-Date -Format 'yyyy-MM-dd-HHmmss').log") | Out-Null
$closed = [bool] $kept
$backup = ''
$failed = $false

try {
    Restore-Programs
    Start-Database $places $settings

    if ($Undo) {
        Write-Step "Going back to the version before ($($kept.before.Substring(0, 7)))"
        Suspend-Scheduler $places $settings
        Reset-Code $kept.before
        Repair-Libraries
        if ($kept.changing) {
            Invoke-Artisan $places @('edutrust:restore', $kept.backup, '--replace', '--half-update', '--no-interaction', '--no-ansi') 'Putting the backup back'
            Write-Good 'EduTrust was closed since that backup, so nothing is lost.'
        }
        Build-Screens $places
        Open-EduTrust
        $closed = $false
    }

    # Fetched while the school goes on working: this is what takes long.
    $list = $null
    if (-not $Undo -and ($Programs -or $ProgramsOnly)) {
        Write-Step 'Fetching the programs'
        if ($Downloads) { $list = Read-Downloads $Downloads; $from = $Downloads }
        else { $from = $places.Downloads; $list = Save-Downloads $from }
    }

    if (-not $Undo -and -not $ProgramsOnly) {
        Write-Step 'Looking for a new version'
        if ($kept) {
            Write-Care 'The last update stopped half way. It is finished now.'
            Reset-Code $kept.target
            # Half of the libraries may be missing, and every command needs them.
            Repair-Libraries
        } else {
            $own = @(& $git.Source @safe status --porcelain --untracked-files=no)
            if ($LASTEXITCODE -ne 0) { throw 'Git cannot read the EduTrust folder.' }
            if ($own.Count) {
                throw "Files of EduTrust were changed on this computer: $(($own | ForEach-Object { $_.Trim() }) -join '; '). Nothing was updated. To keep a copy of the changes and take them out: git -C `"$app`" diff HEAD `"--output=$Folder\changes.txt`" , then git -C `"$app`" checkout HEAD -- . , and run the update again."
            }
        }

        try { Invoke-Program $git.Source ($safe + @('fetch', '--quiet')) 'Fetching the new version' }
        catch { if ($kept) { Write-Care 'No newer version could be looked for. Going on with the one that is here.' } else { throw } }
        $now = Read-Version 'HEAD'
        $target = Read-Version '@{upstream}'
        if (-not $target) { throw "The code in $app follows no version of EduTrust. Type git -C `"$app`" switch main , and run the update again." }
        & $git.Source @safe merge-base --is-ancestor HEAD '@{upstream}'
        if ($LASTEXITCODE -ne 0) { throw "The code in $app has changes of its own that the published EduTrust has not. Nothing was updated." }

        if (-not $kept -and $now -eq $target -and -not (Test-Path -LiteralPath $shut) -and -not (Test-Path -LiteralPath $opened) -and -not (Test-Pending)) {
            Write-Good 'EduTrust is already the newest version.'
        } else {
            if ($now -ne $target) {
                Write-Note "From $($now.Substring(0, 7)) to $($target.Substring(0, 7)). Fetching its libraries."
                try { Save-NextLibraries $target }
                catch {
                    if (-not $kept) { throw }
                    Write-Care 'The newer version could not be fetched whole. The one that is here is finished first.'
                    $target = $kept.target
                }
            }

            Write-Step 'Updating EduTrust (it is closed meanwhile)'
            Suspend-Scheduler $places $settings
            Invoke-Artisan $places @('down', '--retry=60') 'Closing EduTrust'
            $closed = $true
            if ($kept) {
                $kept.target = $target
            } else {
                # Made while nobody works in it: going back loses nothing.
                $backup = Save-Backup
                $kept = [pscustomobject] @{ before = $now; target = $target; backup = $backup; changing = $false }
            }
            Save-Note $kept
            # Windows gives a file the age of one with the same name that went away less than 15 seconds before.
            (Get-Item -LiteralPath $note).CreationTimeUtc = [DateTime]::UtcNow

            Write-Step 'Putting the new version in place'
            Invoke-Program $git.Source ($safe + @('merge', '--ff-only', '--quiet', $target)) 'Putting the new version in place'
            Install-Libraries $places -Fetched
            $kept.changing = $true
            Save-Note $kept
            Invoke-Artisan $places @('migrate', '--force', '--no-ansi') 'Changing the database'
            Build-Screens $places
            Open-EduTrust
            $closed = $false
        }
    }

    if ($list) {
        # What was wrong before would be taken for a fault of the new program.
        Start-Web $places $settings
        $wrong = @(Test-EduTrust $places $settings)
        if ($wrong.Count) { throw "EduTrust was not in order before the programs were touched, so none was replaced. $($wrong -join ' ')" }
        if (-not $backup) { $backup = Save-Backup }
        Write-Step 'Updating the programs'
        Suspend-Scheduler $places $settings
        $stopWeb = { Stop-Web $places $settings }
        $startWeb = { Write-WebConf; Start-Web $places $settings }

        # The certificates first: a new PHP is asked for them at once.
        foreach ($pair in @(@('cacert.pem', $places.Cacert), @('composer.phar', $places.Composer))) {
            $file = Get-Item -LiteralPath (Join-Path $from $pair[0])
            if (-not (Test-Path -LiteralPath $pair[1]) -or $file.LastWriteTime -gt (Get-Item -LiteralPath $pair[1]).LastWriteTime) { Copy-Item -LiteralPath $file.FullName -Destination $pair[1] -Force }
        }

        Update-Program (Get-Download $list 'php') $from $places.Php $stopWeb { param($new) Copy-Item -LiteralPath (Join-Path $places.Php 'php.ini') -Destination (Join-Path $new 'php.ini') } $startWeb
        Update-Program (Get-Download $list 'apache') $from $places.Apache $stopWeb $null $startWeb
        Update-Program (Get-Download $list 'mariadb') $from $places.MariaDb { Stop-Database $places $settings } $null {
            Start-Database $places $settings
            Invoke-Program (Join-Path $places.MariaDb 'bin\mariadb-upgrade.exe') @("--defaults-extra-file=$($places.RootCnf)", '--silent') 'Fitting the database to its new release'
        }
        Update-Program (Get-Download $list 'node') $from $places.Node { } $null { }
    }

    Resume-Scheduler $places $settings
    Write-Step 'Checking'
    Start-Web $places $settings
    $wrong = @(Test-EduTrust $places $settings)
    foreach ($line in $wrong) { Write-Care $line }
    if ($wrong.Count) { throw "$(if ($Undo) { 'The version before is back' } else { 'The update is done' }), but not everything is in order: see above." }
    Write-Good $(if ($Undo) { 'The version before is back, and EduTrust is open.' } else { 'EduTrust is up to date and open.' })
} catch {
    Write-Stop $_
    $failed = $true
    if ($closed -and -not (Test-Path -LiteralPath $note)) {
        # Nothing was changed yet: the backup did not work, for example.
        try { Invoke-Artisan $places @('up') 'Opening EduTrust'; Write-Care 'EduTrust was not updated and is open again.' } catch { Write-Care $_.Exception.Message }
    } elseif ($closed) {
        $again = "powershell -ExecutionPolicy Bypass -File `"$PSCommandPath`" -Folder `"$Folder`""
        Write-Care 'EduTrust stays closed: the update is not complete, and nobody should work in half of it.'
        Write-Care 'Put right what is named above and run the update again. It opens by itself when it is done.'
        Write-Care "If that cannot be done today, this puts the version and the database of before back, and opens it: $again -Undo"
    } elseif (Test-Path -LiteralPath $shut) {
        Write-Care "EduTrust is closed, and this run changed nothing. This opens it as it was: $Folder\edutrust up"
    }
} finally {
    try { Resume-Scheduler $places $settings } catch { Write-Care $_.Exception.Message }
    Stop-Transcript | Out-Null
    $only.Close()
}
if ($failed) { exit 1 }
