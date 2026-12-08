# MuDeskClient - https://miguelenred.es/mudeskclient - Apache License 2.0
#
# Installs MuDeskClient's WebSocket service as a Windows service (services.msc: "MuDeskClient WebSocket"): started with
# Windows, started again by Windows if it fails, stopped cleanly (its sessions end as when their browser leaves). Run it in
# PowerShell as administrator, from anywhere:
#
#   powershell -ExecutionPolicy Bypass -File <MuDeskClient>\tools\windows\install-websocket-service.ps1 -Php C:\PHP\php.exe [-PhpIni C:\PHP\php.ini] [-DataDir D:\mudesk-data]
#   powershell -ExecutionPolicy Bypass -File <MuDeskClient>\tools\windows\install-websocket-service.ps1 -Uninstall
#
# The easy way is INSTALL.cmd, beside it (a double click): it finds the web server and its PHP, runs this with -Repair and
# adds the web server's rule.
#
# Security, as it is set up:
#  - It installs nothing while anyone but the administrators and the system can change what the service runs: PHP (its
#    folder, its extensions, its php.ini), MuDeskClient's code (its folder, src, public, tools, config.php), or rename,
#    delete or take a folder above those or above the data folder (whoever does carries them away and puts others in their
#    place). Otherwise any user of the computer could run code as the service (and, through the installer, as the
#    administrator who runs it). Nor while the data folder is open to every user, every web site or any other such group:
#    it holds the key to every password kept there. It says what to fix; with -Repair (and -WebAccount, the account the web
#    server runs PHP as, a name or a SID) it fixes it itself: PHP's folder and MuDeskClient's left to the administrators
#    (users read them), the data folder to the administrators, the system and that account, and the folders above them no
#    longer renamed, deleted or taken by others, who go on making and changing what is inside.
#  - It runs no code of MuDeskClient as administrator: the data folder is config.php's data_dir, given with -DataDir when
#    config.php sets one (else the application's data folder).
#  - The service's program is compiled here from its source (tools\windows\MuDeskClientWebSocket.cs) by the C# compiler of
#    the .NET Framework that Windows has, into %ProgramFiles%\MuDeskClient\WebSocket (the administrators' only), with every
#    library named by its full path. -Exe takes an already compiled one instead (the release's), copied there.
#  - It runs as a virtual account of its own (NT SERVICE\MuDeskClientWebSocket), with only the privilege of traversing
#    folders and a write-restricted token: it can write only where its own account is allowed to, the data folder (not even
#    where every user can). It may read the application and PHP.
#  - What it installed is kept in the service's own registry key (the administrators' only), which -Uninstall reads.
# Then the web server passes <the application>/ws to it (docs/WEBSOCKET.md). Its messages: Event Viewer, Windows Logs,
# Application, source "MuDeskClient WebSocket".
#Requires -RunAsAdministrator
param(
    [string]$Php = '',
    [string]$PhpIni = '',
    [string]$DataDir = '',
    [string]$Exe = '',
    [switch]$Repair,
    [string]$WebAccount = '',
    [switch]$Uninstall
)
$ErrorActionPreference = 'Stop'
$name    = 'MuDeskClientWebSocket'
$display = 'MuDeskClient WebSocket'
$source  = 'MuDeskClient WebSocket'
$params  = "HKLM:\SYSTEM\CurrentControlSet\Services\$name\Parameters"
$home2   = Join-Path $env:ProgramFiles 'MuDeskClient\WebSocket'
$root    = (Resolve-Path (Join-Path $PSScriptRoot '..\..')).Path

# the virtual account's SID (the same before the service exists and after it is deleted)
$sidLine = (& sc.exe showsid $name) | Where-Object { $_ -match 'S-1-5-80-[0-9-]+' } | Select-Object -First 1
if ($sidLine -notmatch '(S-1-5-80-[0-9-]+)') { throw "The service account's SID could not be known (sc.exe showsid)" }
$sid = $Matches[1]

function Stop-AndDelete {
    $s = Get-Service -Name $name -ErrorAction SilentlyContinue
    if ($s) {
        if ($s.Status -ne 'Stopped') {
            Write-Host "Stopping $display..."
            Stop-Service -Name $name -Force
            (Get-Service -Name $name).WaitForStatus('Stopped', [TimeSpan]::FromSeconds(60))
        }
        & sc.exe delete $name | Out-Null
        for ($i = 0; $i -lt 50 -and (Get-Service -Name $name -ErrorAction SilentlyContinue); $i++) { Start-Sleep -Milliseconds 200 }
    }
}

# (by its SID itself: icacls finds no name for it once the service is deleted, and before, its permissions stayed there)
function Remove-Grants([string[]]$dirs) {
    foreach ($d in $dirs) {
        if ($d -and $d -notmatch '^\\\\' -and (Test-Path -LiteralPath $d -PathType Container)) {
            try {
                $acl = [IO.Directory]::GetAccessControl($d, 'Access')
                $acl.PurgeAccessRules((New-Object System.Security.Principal.SecurityIdentifier($sid)))
                [IO.Directory]::SetAccessControl($d, $acl)
            } catch { Write-Warning "Its permissions on $d could not be removed: $($_.Exception.Message)" }
        }
    }
}

if ($Uninstall) {
    $p = Get-ItemProperty -Path $params -ErrorAction SilentlyContinue
    Stop-AndDelete
    if ($p) { Remove-Grants @($p.AppRoot, $p.PhpDir, $p.DataDir) }
    if (Test-Path $home2) { Remove-Item $home2 -Recurse -Force }
    if ([System.Diagnostics.EventLog]::SourceExists($source)) { Remove-EventLog -Source $source }
    Write-Host "$display uninstalled."
    exit 0
}

# ---- what the service will run, and who could change it
if (-not $Php) { throw 'Give the PHP the web server runs with -Php (for example -Php C:\PHP\php.exe): one found on the PATH is not taken' }
if (-not (Test-Path -LiteralPath $Php -PathType Leaf)) { throw "$Php is not a file" }
$Php    = (Resolve-Path -LiteralPath $Php).Path
$phpDir = Split-Path $Php
if ($PhpIni) {
    if (-not (Test-Path -LiteralPath $PhpIni -PathType Leaf)) { throw "-PhpIni must be the php.ini file itself: $PhpIni" }
    $PhpIni = (Resolve-Path -LiteralPath $PhpIni).Path
}
# those who may change things here: the system, the administrators, TrustedInstaller (and the owner when it is one of them)
$trusted = @('S-1-5-18', 'S-1-5-32-544', 'S-1-5-80-956008885-3418522649-1831038044-1853292631-2271478464')
$writes  = [System.Security.AccessControl.FileSystemRights]'WriteData, AppendData, WriteExtendedAttributes, DeleteSubdirectoriesAndFiles, WriteAttributes, Delete, ChangePermissions, TakeOwnership'
$generic = 0x40000000 -bor 0x10000000                        # GENERIC_WRITE, GENERIC_ALL
function Get-Sid($ref) {
    try { $ref.Translate([System.Security.Principal.SecurityIdentifier]).Value } catch { "$ref" }   # (an account gone: its SID as it is)
}
function Get-Writers([string]$path) {
    $acl  = Get-Acl -LiteralPath $path
    $who  = @()
    $own  = Get-Sid (New-Object System.Security.Principal.NTAccount($acl.Owner))
    if ($trusted -notcontains $own) { $who += "$($acl.Owner) (owner)" }
    foreach ($r in $acl.Access) {
        if ($r.AccessControlType -ne 'Allow') { continue }
        $s = Get-Sid $r.IdentityReference
        if ($trusted -contains $s -or $s -eq 'S-1-3-0') { continue }   # (CREATOR OWNER: only for what one could create)
        if (($r.FileSystemRights -band $writes) -ne 0 -or (([int64]$r.FileSystemRights) -band $generic) -ne 0) { $who += "$($r.IdentityReference)" }
    }
    $who | Select-Object -Unique
}
$data = if ($DataDir) { $DataDir } else {
    # (a key set, not one in a comment: a config.php copied from config.sample.php names it in one, and stopped here before)
    if ((Get-Content -LiteralPath (Join-Path $root 'config.php') -Raw -ErrorAction SilentlyContinue) -match '(?m)^(?!\s*(//|#|\*|/\*)).*[''"]data_dir[''"]\s*=>') {
        throw "config.php sets its own data_dir: give it with -DataDir"
    }
    Join-Path $root 'data'
}
if (-not (Test-Path -LiteralPath $data -PathType Container)) { throw "The data folder $data was not found (open the application in the browser once first)" }
$data = (Resolve-Path -LiteralPath $data).Path
$item = Get-Item -LiteralPath $data -Force
$bad  = @([Environment]::GetFolderPath('Windows'), $env:ProgramFiles, ${env:ProgramFiles(x86)}, $root) | Where-Object { $_ } | ForEach-Object { $_.TrimEnd('\') }
$sys  = @([Environment]::GetFolderPath('Windows'), $env:ProgramFiles, ${env:ProgramFiles(x86)}) | Where-Object { $_ } | ForEach-Object { $_.TrimEnd('\') + '\' }
$under = @($sys | Where-Object { $data.TrimEnd('\').StartsWith($_, [StringComparison]::OrdinalIgnoreCase) })
if ($item.Attributes -band [IO.FileAttributes]::ReparsePoint -or $data -match '^\\\\' -or $data.TrimEnd('\') -match '^[A-Za-z]:$' -or $bad -contains $data.TrimEnd('\') -or $under.Count -gt 0) {
    throw "$data cannot be the data folder (a link, a share, a drive's root, the application's folder, or one of Windows' or Program Files')"
}
$check = @($phpDir, (Join-Path $phpDir 'ext'), $Php)
$check += Get-ChildItem -LiteralPath $phpDir -Filter *.dll -Force -ErrorAction SilentlyContinue | ForEach-Object { $_.FullName }
$check += Get-ChildItem -LiteralPath (Join-Path $phpDir 'ext') -Filter *.dll -Force -ErrorAction SilentlyContinue | ForEach-Object { $_.FullName }
foreach ($f in @($PhpIni, (Join-Path $phpDir 'php.ini'), (Join-Path $phpDir 'php-cli.ini'))) { if ($f -and (Test-Path -LiteralPath $f)) { $check += $f } }
# what its php.ini makes PHP load or run besides PHP's folder: the folder of extensions (none set, PHP for Windows takes
# C:\php\ext, which any user may make where there is no C:\php), extensions and files given by their path, the files run before
# or after every script and opcache's file cache (code it runs), from each php.ini PHP reads (also one the computer's PHPRC or
# PHP_INI_SCAN_DIR names). Read here, not asked of PHP: PHP would load them to answer. Before, only PHP's folder and its ext
# were checked
$iniRead = @()
if ($PhpIni) { $iniRead += $PhpIni } else {
    foreach ($d in @([Environment]::GetEnvironmentVariable('PHPRC', 'Machine'), $phpDir, [Environment]::GetFolderPath('Windows'))) {
        if (-not $d) { continue }
        if (Test-Path -LiteralPath $d -PathType Leaf) { $iniRead += $d; break }
        $f = @('php-cli.ini', 'php.ini') | ForEach-Object { Join-Path $d $_ } | Where-Object { Test-Path -LiteralPath $_ -PathType Leaf } | Select-Object -First 1
        if ($f) { $iniRead += $f; break }
    }
}
foreach ($d in @(([string][Environment]::GetEnvironmentVariable('PHP_INI_SCAN_DIR', 'Machine')) -split ';' | Where-Object { $_ })) {
    if (Test-Path -LiteralPath $d -PathType Container) {
        $check   += $d
        $iniRead += Get-ChildItem -LiteralPath $d -Filter *.ini -File -Force | ForEach-Object { $_.FullName }
    }
}
$extDir  = 'C:\php\ext'
$named   = @()
$iniBad  = @()
foreach ($f in $iniRead) {
    $check += $f
    foreach ($line in Get-Content -LiteralPath $f) {
        if ($line -notmatch '^\s*([A-Za-z0-9_.]+)\s*=\s*(.*)$') { continue }
        $k = $Matches[1].ToLowerInvariant()
        $v = ($Matches[2] -replace '\s*;.*$', '').Trim().Trim('"').Trim("'")
        if (@('extension_dir', 'extension', 'zend_extension', 'auto_prepend_file', 'auto_append_file', 'opcache.file_cache') -notcontains $k -or -not $v) { continue }
        if ($v -match '\$\{') { $iniBad += "  $f : $k = $v (a variable: give the path itself)"; continue }
        if ($k -eq 'extension_dir') { $extDir = $v }
        elseif (@('extension', 'zend_extension') -notcontains $k -or $v -match '[\\/]') { $named += , @($k, $v) }   # (one by name only: in the folder of extensions)
    }
}
# (relative to PHP's folder: the service runs PHP there)
$inPhp  = { param($p) if ([IO.Path]::IsPathRooted($p)) { $p } else { Join-Path $phpDir $p } }
$extDir = & $inPhp $extDir
if (Test-Path -LiteralPath $extDir -PathType Container) {
    $check += $extDir
    $check += Get-ChildItem -LiteralPath $extDir -Filter *.dll -Force -ErrorAction SilentlyContinue | ForEach-Object { $_.FullName }
} else {
    $iniBad += "  $extDir : PHP's folder of extensions (extension_dir in php.ini; none set: this one) is not there: whoever makes it gives PHP what it loads. Set extension_dir to the ext folder of PHP"
}
foreach ($n in $named) {
    $p = & $inPhp $n[1]
    if (Test-Path -LiteralPath $p) { $check += $p } else { $iniBad += "  $p : named in php.ini ($($n[0])) and not there: whoever makes it gives PHP what it runs" }
}
$check += @($root) + (Get-ChildItem -LiteralPath $root -Force | Where-Object { $_.FullName -ne $data } | ForEach-Object { $_.FullName })
foreach ($d in @('src', 'public', 'tools')) {
    $check += Get-ChildItem -LiteralPath (Join-Path $root $d) -Recurse -Force -ErrorAction SilentlyContinue | ForEach-Object { $_.FullName }
}
$problems = @() + $iniBad
foreach ($c in ($check | Select-Object -Unique)) {
    $w = Get-Writers $c
    if ($w) { $problems += "  $c : $($w -join ', ')" }
}
# the folders above them, up to the drive: whoever may rename, delete or take one of them carries the folders inside away with
# it, protected as they are, and puts others in their place with code of their own, which the service then runs. Before,
# only the folders themselves were checked: in a XAMPP in C:\xampp, which every signed-in user may change, renaming htdocs
# carried the protected application away
$above = [System.Security.AccessControl.FileSystemRights]'Delete, DeleteSubdirectoriesAndFiles, ChangePermissions, TakeOwnership'
function Get-Takers([string]$path) {
    $acl = Get-Acl -LiteralPath $path
    $who = @()
    $own = Get-Sid (New-Object System.Security.Principal.NTAccount($acl.Owner))
    if ($trusted -notcontains $own) { $who += "$($acl.Owner) (owner)" }
    foreach ($r in $acl.Access) {
        # (one only for what is inside, InheritOnly, is not the folder's own)
        if ($r.AccessControlType -ne 'Allow' -or ([int]$r.PropagationFlags -band 2) -ne 0) { continue }
        $s = Get-Sid $r.IdentityReference
        if ($trusted -contains $s) { continue }
        if (($r.FileSystemRights -band $above) -ne 0 -or (([int64]$r.FileSystemRights) -band 0x10000000) -ne 0) { $who += "$($r.IdentityReference)" }
    }
    $who | Select-Object -Unique
}
$ancestors = @()
foreach ($p in @($root, $phpDir, $data, $PhpIni, $(if (Test-Path -LiteralPath $extDir) { $extDir }))) {
    if (-not $p) { continue }
    for ($d = Split-Path -Parent $p; $d; $d = Split-Path -Parent $d) { $ancestors += $d }
}
$takers = @()
foreach ($a in ($ancestors | Select-Object -Unique)) {
    $w = Get-Takers $a
    if ($w) { $takers += "  $a : $($w -join ', ')" }
}
# the data folder: the administrators, the system, the service and the web server's account only (it holds the key to every
# password kept there, the users and their second factors). Before, it was not checked, and the commands below for
# MuDeskClient's folder let every user read it
$broad = @('S-1-1-0', 'S-1-2-0', 'S-1-2-1', 'S-1-5-1', 'S-1-5-2', 'S-1-5-3', 'S-1-5-4', 'S-1-5-6', 'S-1-5-7', 'S-1-5-11', 'S-1-5-13', 'S-1-5-14',
           'S-1-5-15', 'S-1-5-17', 'S-1-5-113', 'S-1-5-32-545', 'S-1-5-32-546', 'S-1-5-32-547', 'S-1-5-32-555', 'S-1-5-32-568', 'S-1-15-2-1', 'S-1-15-2-2')
function Get-Groups([string]$path) {
    $acl = Get-Acl -LiteralPath $path
    $who = @()
    $own = Get-Sid (New-Object System.Security.Principal.NTAccount($acl.Owner))
    if ($broad -contains $own) { $who += "$($acl.Owner) (owner)" }
    foreach ($r in $acl.Access) {
        if ($r.AccessControlType -ne 'Allow') { continue }
        $s = Get-Sid $r.IdentityReference
        if ($broad -contains $s -or $s -match '^S-1-5-21-[0-9-]+-51[345]$') { $who += "$($r.IdentityReference)" }   # (the domain's users, guests, computers)
    }
    $who | Select-Object -Unique
}
$open = @()
$inData = @($data) + @(Get-ChildItem -LiteralPath $data -Force -ErrorAction SilentlyContinue | ForEach-Object { $_.FullName }) +
          @(Get-ChildItem -LiteralPath $data -Directory -Recurse -Force -ErrorAction SilentlyContinue | ForEach-Object { $_.FullName })
foreach ($c in ($inData | Select-Object -Unique)) {
    $w = Get-Groups $c
    if ($w) { $open += "  $c : $($w -join ', ')" }
}
$show = {
    param($list)
    $list | Select-Object -First 40 | ForEach-Object { Write-Host $_ }
    if ($list.Count -gt 40) { Write-Host "  ... and $($list.Count - 40) more" }
}

# (the web server's account, when given: it goes on writing the data folder, also when it changed, as Apache's does between
# the XAMPP panel and a service)
$web = $null
if ($WebAccount) {
    $web = if ($WebAccount -match '^S-1-') { New-Object System.Security.Principal.SecurityIdentifier($WebAccount) }
           else { (New-Object System.Security.Principal.NTAccount($WebAccount)).Translate([System.Security.Principal.SecurityIdentifier]) }
    if ($broad -contains $web.Value) { throw "-WebAccount $WebAccount is a group or an account every web site shares: give the web server's own" }
}

# ---- -Repair: what was found put right, then all of it looked at again (this script run anew, without -Repair)
if ($Repair -and ($problems -or $takers -or $open)) {
    if (-not $WebAccount) { throw '-Repair needs -WebAccount: the account the web server runs PHP as (a name or a SID)' }
    $rule = { param($who, $rights, $inherit = 'ContainerInherit, ObjectInherit', $spread = 'None')
        New-Object System.Security.AccessControl.FileSystemAccessRule((New-Object System.Security.Principal.SecurityIdentifier("$who")), $rights, $inherit, $spread, 'Allow') }
    $users = (Get-ItemProperty 'HKLM:\SOFTWARE\Microsoft\Windows NT\CurrentVersion\ProfileList').ProfilesDirectory
    $users = [Environment]::ExpandEnvironmentVariables($users).TrimEnd('\') + '\'
    foreach ($d in @($root, $phpDir, $data)) {
        if (($d.TrimEnd('\') + '\').StartsWith($users, [StringComparison]::OrdinalIgnoreCase)) {
            throw "$d is in a user's own folder, which cannot be left to the administrators: move it (to C:\xampp\htdocs or C:\inetpub, say)"
        }
    }
    # $dir with these permissions and no others, its owner the administrators; what is inside (but $but) as it inherits. Never
    # through a link (a folder of another place put there would have its permissions changed): one found stops it. The
    # folder itself first, so that nobody else adds one meanwhile
    function Set-Only([string]$dir, $rules, [string]$but = '') {
        if ((Get-Item -LiteralPath $dir -Force).Attributes -band [IO.FileAttributes]::ReparsePoint) { throw "$dir is a link: not changed" }
        & icacls.exe $dir /setowner '*S-1-5-32-544' /C /Q | Out-Null
        $acl = New-Object System.Security.AccessControl.DirectorySecurity
        $acl.SetAccessRuleProtection($true, $false)
        foreach ($r in $rules) { $acl.AddAccessRule($r) }
        [IO.Directory]::SetAccessControl($dir, $acl)
        foreach ($c in @(Get-ChildItem -LiteralPath $dir -Force | Where-Object { -not $but -or $_.FullName -ne $but })) {
            $links = @($c) + @(if ($c.PSIsContainer) { Get-ChildItem -LiteralPath $c.FullName -Recurse -Force -ErrorAction SilentlyContinue }) |
                Where-Object { $_.Attributes -band [IO.FileAttributes]::ReparsePoint } | Select-Object -First 1
            if ($links) { throw "$($links.FullName) is a link: remove it and install again" }
            & icacls.exe $c.FullName /setowner '*S-1-5-32-544' /T /C /Q | Out-Null
            & icacls.exe $c.FullName /reset /T /C /Q | Out-Null
        }
    }
    $mine  = { param($d) $at = $d.TrimEnd('\') + '\'; @($problems | Where-Object { $_.TrimStart().StartsWith($at, [StringComparison]::OrdinalIgnoreCase) -or $_.TrimStart().StartsWith("$($d.TrimEnd('\')) :", [StringComparison]::OrdinalIgnoreCase) }).Count -gt 0 }
    $code  = @((& $rule 'S-1-5-18' 'FullControl'), (& $rule 'S-1-5-32-544' 'FullControl'), (& $rule 'S-1-5-32-545' 'ReadAndExecute'), (& $rule 'S-1-5-11' 'ReadAndExecute'))
    $doRoot = & $mine $root
    # (the data folder before the one it may be in: never open to the users meanwhile)
    if ($open -or ($doRoot -and $data.StartsWith($root.TrimEnd('\') + '\', [StringComparison]::OrdinalIgnoreCase))) {
        Set-Only $data @((& $rule 'S-1-5-18' 'FullControl'), (& $rule 'S-1-5-32-544' 'FullControl'), (& $rule $web.Value 'Modify'))
        Write-Host "Fixed: $data (the administrators, Windows and the web server's account only)"
    }
    if ($doRoot) { Set-Only $root $code $data; Write-Host "Fixed: $root (changed by the administrators only)" }
    if (& $mine $phpDir) {
        Set-Only $phpDir $code
        $logs = Join-Path $phpDir 'logs'                      # (XAMPP's PHP writes its errors there)
        if ((Test-Path -LiteralPath $logs -PathType Container) -and $web.Value -ne 'S-1-5-18') {
            $acl = [IO.Directory]::GetAccessControl($logs, 'Access'); $acl.AddAccessRule((& $rule $web.Value 'Modify')); [IO.Directory]::SetAccessControl($logs, $acl)
        }
        Write-Host "Fixed: $phpDir (changed by the administrators only)"
    }
    foreach ($a in ($ancestors | Select-Object -Unique)) {
        if ($a -match '^[A-Za-z]:\\?$' -or -not (Get-Takers $a)) { continue }   # (a drive's own permissions: never changed here)
        if ((Get-Item -LiteralPath $a -Force).Attributes -band [IO.FileAttributes]::ReparsePoint) { throw "$a is a link: not changed" }
        $own = Get-Sid (New-Object System.Security.Principal.NTAccount((Get-Acl -LiteralPath $a).Owner))
        if ($trusted -notcontains $own) { & icacls.exe $a /setowner '*S-1-5-32-544' /C /Q | Out-Null }
        $acl = [IO.Directory]::GetAccessControl($a, 'Access')
        $acl.SetAccessRuleProtection($true, $true)            # (as they are, no longer from the folder above)
        [IO.Directory]::SetAccessControl($a, $acl)
        $acl  = [IO.Directory]::GetAccessControl($a, 'Access')
        $had  = @($acl.GetAccessRules($true, $true, [System.Security.Principal.SecurityIdentifier]) | Where-Object { $_.AccessControlType -eq 'Allow' -and $trusted -notcontains $_.IdentityReference.Value })
        foreach ($g in ($had | Group-Object { $_.IdentityReference.Value })) {
            if (-not @($g.Group | Where-Object { ([int]$_.PropagationFlags -band 2) -eq 0 -and (($_.FileSystemRights -band $above) -ne 0 -or (([int64]$_.FileSystemRights) -band 0x10000000) -ne 0) })) { continue }
            $acl.PurgeAccessRules($g.Group[0].IdentityReference)
            $acl.AddAccessRule((& $rule $g.Name 'ReadAndExecute, CreateFiles, CreateDirectories' 'None'))
            foreach ($r in @($g.Group | Where-Object { [int]$_.InheritanceFlags -ne 0 })) {
                $rights = if (([int64]$r.FileSystemRights) -band 0x10000000) { 'FullControl' } else { $r.FileSystemRights }
                $acl.AddAccessRule((& $rule $g.Name $rights $r.InheritanceFlags 'InheritOnly'))
            }
        }
        [IO.Directory]::SetAccessControl($a, $acl)
        Write-Host "Fixed: $a (others still make and change what is inside, but no longer rename, delete or take the folder itself)"
    }
    $again = @{}
    foreach ($k in $PSBoundParameters.Keys) { if ($k -ne 'Repair') { $again[$k] = $PSBoundParameters[$k] } }
    & $PSCommandPath @again
    exit $LASTEXITCODE
}
if ($problems) {
    Write-Host "Not installed: these can be changed by someone other than the administrators, who could then run code as the service:" -ForegroundColor Red
    & $show $problems
    Write-Host "Leave them to the administrators: for the folder of PHP and that of MuDeskClient, as administrator (users and the web"
    Write-Host "server may then read them only):"
    Write-Host "  icacls <folder> /inheritance:r"
    Write-Host "  icacls <folder> /remove:g *S-1-5-11 *S-1-5-32-545"
    Write-Host "  icacls <folder> /grant `"*S-1-5-18:(OI)(CI)F`" `"*S-1-5-32-544:(OI)(CI)F`" `"*S-1-5-32-545:(OI)(CI)RX`" `"*S-1-5-11:(OI)(CI)RX`""
    Write-Host "  icacls <folder>\* /reset /T"
    Write-Host "Then the data folder: see below."
}
if ($takers) {
    Write-Host "Not installed: someone other than the administrators may rename, delete or take these folders above the application, PHP"
    Write-Host "or the data folder, and so carry those away and put others in their place, with code the service would run:" -ForegroundColor Red
    & $show $takers
    Write-Host "For each, as administrator (<who>: each one named; what is inside stays theirs to change, the folder itself no longer):"
    Write-Host "  icacls <folder> /inheritance:d"
    Write-Host "  icacls <folder> /remove:g `"<who>`""
    Write-Host "  icacls <folder> /grant `"<who>:(RX)`" `"<who>:(OI)(CI)(IO)(M)`""
    Write-Host "  icacls <folder> /setowner *S-1-5-32-544      (when its owner is named)"
}
if ($open -or $problems) {
    if ($open) {
        Write-Host "Not installed: the data folder is open to every user, every web site or another such group (it holds the key to every" -ForegroundColor Red
        Write-Host "password kept there):" -ForegroundColor Red
        & $show $open
    }
    Write-Host "Leave the data folder to the administrators, the system and the account of the web server (IIS: IIS AppPool\<its pool>;"
    Write-Host "XAMPP: the user of Apache), as administrator:"
    Write-Host "  icacls <data> /inheritance:r"
    Write-Host "  icacls <data> /grant `"*S-1-5-18:(OI)(CI)F`" `"*S-1-5-32-544:(OI)(CI)F`" `"<that account>:(OI)(CI)M`""
    Write-Host "  icacls <data>\* /reset /T"
}
if ($problems -or $takers -or $open) {
    Write-Host "See docs/WEBSOCKET.md, section 4."
    exit 1
}

# ---- PHP: 8.1 or later with OpenSSL (php.exe, in a folder only the administrators change, is run to know it)
$phpArgs = @()
if ($PhpIni) { $phpArgs = @('-c', $PhpIni) }
$version = & $Php @phpArgs -r "echo PHP_VERSION_ID >= 80100 && extension_loaded('openssl') ? 'ok' : 'PHP ' . PHP_VERSION . (extension_loaded('openssl') ? '' : ' without openssl');"
if ($version -ne 'ok') { throw "This PHP cannot run MuDeskClient: $version" }
# (PHP for Windows binds every listening socket so that a process of another account of this computer could bind the same
# port and be given some of its connections; with its sockets extension, the service's ports on this computer are its own)
$sockets = & $Php @phpArgs -r "echo extension_loaded('sockets') ? 'yes' : 'no';"
if ($sockets -ne 'yes') {
    throw "PHP's sockets extension is off: turn it on (extension=sockets in its php.ini; PHP for Windows brings it) and install again. Without it, a process of another account of this computer could share the ports the service uses inside."
}

# ---- the service's program, in %ProgramFiles%\MuDeskClient\WebSocket: made ready and checked in a folder of it, and only
# then the service there stopped and replaced (before, it was deleted first: a wrong -Exe left the computer without it)
$ready = Join-Path $home2 'new'
New-Item -ItemType Directory -Force -Path $ready | Out-Null
$program = Join-Path $ready "$name.exe"
if ($Exe) {
    if (-not (Test-Path -LiteralPath $Exe -PathType Leaf)) { throw "$Exe is not a file" }
    $Exe = (Resolve-Path -LiteralPath $Exe).Path             # (a bare name: its SHA256SUMS is looked for beside it)
    Copy-Item -LiteralPath $Exe -Destination $program -Force
    $hash = (Get-FileHash $program -Algorithm SHA256).Hash
    # (its release's SHA256SUMS, beside it or beside this script: the program must be the one it names)
    $sums = @((Join-Path (Split-Path -Parent $Exe) 'SHA256SUMS'), (Join-Path $PSScriptRoot 'SHA256SUMS')) | Where-Object { Test-Path -LiteralPath $_ } | Select-Object -First 1
    if ($sums) {
        $leaf = Split-Path -Leaf $Exe
        $want = Get-Content -LiteralPath $sums | Where-Object { $_ -match '^([0-9a-fA-F]{64})\s+\*?(.+)$' -and (Split-Path -Leaf $Matches[2].Trim()) -eq $leaf } | ForEach-Object { ($_ -split '\s+')[0] } | Select-Object -First 1
        if (-not $want) { Remove-Item -LiteralPath $program -Force; throw "$sums does not name ${leaf}: not installed" }
        if ($want -ne $hash) { Remove-Item -LiteralPath $program -Force; throw "$leaf is not the program its release names ($sums): not installed" }
        Write-Host "The program given is used, the one its release names: SHA-256 $hash"
    } else {
        Write-Host "The program given is used: SHA-256 $hash (no SHA256SUMS beside it: compare it with the release's yourself)" -ForegroundColor Yellow
    }
} else {
    $fw  = Join-Path $env:WINDIR 'Microsoft.NET\Framework64\v4.0.30319'
    if (-not (Test-Path (Join-Path $fw 'csc.exe'))) { $fw = Join-Path $env:WINDIR 'Microsoft.NET\Framework\v4.0.30319' }
    if (-not (Test-Path (Join-Path $fw 'csc.exe'))) { throw 'The .NET Framework 4 C# compiler (csc.exe) was not found: give a compiled program with -Exe' }
    $cs = Join-Path $home2 "$name.cs"
    Copy-Item -LiteralPath (Join-Path $PSScriptRoot "$name.cs") -Destination $cs -Force
    Push-Location $home2                                     # (compiled where only the administrators write)
    try {
        $out = & (Join-Path $fw 'csc.exe') /noconfig /nologo /target:exe /optimize+ "/out:$program" "/reference:$(Join-Path $fw 'System.dll')" "/reference:$(Join-Path $fw 'System.ServiceProcess.dll')" $cs 2>&1
        if ($LASTEXITCODE -ne 0) { throw "The service could not be compiled: $out" }
    } finally { Pop-Location }
}
Stop-AndDelete
Move-Item -LiteralPath $program -Destination (Join-Path $home2 "$name.exe") -Force
Remove-Item -LiteralPath $ready -Recurse -Force
$program = Join-Path $home2 "$name.exe"

# ---- the service: its command line quoted as Windows reads it (a path ending in "\" before a quote is not cut short)
function Quote([string]$a) {
    if ($a -and $a -notmatch '[\s"]') { return $a }
    '"' + ($a -replace '(\\*)"', '$1$1\"' -replace '(\\+)$', '$1$1') + '"'
}
$bin = (Quote $program) + ' ' + (Quote $Php) + ' ' + (Quote (Join-Path $root 'tools\ws-server.php'))
foreach ($a in $phpArgs) { $bin += ' ' + (Quote $a) }
if (-not [System.Diagnostics.EventLog]::SourceExists($source)) { New-EventLog -LogName Application -Source $source }
New-Service -Name $name -BinaryPathName $bin -DisplayName $display -StartupType Automatic `
    -Description "MuDeskClient's WebSocket service: lower delay and fewer web server processes for remote sessions." | Out-Null
# started with Windows itself, not delayed: its port taken before any user's process can take it (a delayed start left
# minutes for one to take it first, and the web server would then have passed it the browsers' connections)
& sc.exe config $name obj= "NT SERVICE\$name" start= auto | Out-Null
# (deleted: New-Service made it as LocalSystem, started with Windows. Before, it was left so, and ran as the system at the next start)
if ($LASTEXITCODE -ne 0) { Stop-AndDelete; throw "The service's account could not be set (sc.exe: $LASTEXITCODE): not installed" }
& sc.exe privs $name SeChangeNotifyPrivilege | Out-Null        # (no other privilege: impersonation, backup... none)
if ($LASTEXITCODE -ne 0) { Stop-AndDelete; throw "The service's privileges could not be limited (sc.exe privs: $LASTEXITCODE): not installed" }
& sc.exe sidtype $name restricted | Out-Null                   # (it writes only where its own account may)
if ($LASTEXITCODE -ne 0) { Stop-AndDelete; throw "The service's token could not be restricted (sc.exe sidtype: $LASTEXITCODE): not installed" }
& sc.exe failure $name reset= 86400 actions= restart/5000/restart/10000/restart/60000 | Out-Null
& sc.exe failureflag $name 1 | Out-Null
New-Item -Path $params -Force | Out-Null
Set-ItemProperty -Path $params -Name AppRoot -Value $root
Set-ItemProperty -Path $params -Name PhpDir -Value $phpDir
Set-ItemProperty -Path $params -Name DataDir -Value $data

# ---- its account: read the application and PHP, change only the data folder (inherited by what is there and what comes)
$grants = @(@($root, 'RX', $sid), @($phpDir, 'RX', $sid), @($data, 'M', $sid))
if ($web -and $web.Value -ne 'S-1-5-18') { $grants += , @($data, 'M', $web.Value) }
foreach ($g in $grants) {
    $out = & icacls.exe $g[0] /grant "*$($g[2]):(OI)(CI)$($g[1])" /C 2>&1
    if ($LASTEXITCODE -ne 0) { Stop-AndDelete; Remove-Grants @($root, $phpDir, $data); throw "Permissions for the service on $($g[0]) could not be set: $out (not installed)" }
}

Start-Service -Name $name
(Get-Service -Name $name).WaitForStatus('Running', [TimeSpan]::FromSeconds(30))
$since = (Get-Date).AddSeconds(-40)
$ok = $null
for ($i = 0; $i -lt 30 -and -not $ok; $i++) {
    Start-Sleep -Milliseconds 500
    $ok = Get-EventLog -LogName Application -Source $source -After $since -ErrorAction SilentlyContinue | Where-Object { $_.Message -match '^Taking connections on' } | Select-Object -First 1
}
if ($ok) {
    Write-Host "$display installed and running: $($ok.Message)"
    Write-Host "Now have the web server pass <the application>/ws to it (docs/WEBSOCKET.md)."
} else {
    Write-Warning "$display is installed but has not said it takes connections: see Event Viewer, Application, source '$source'."
    exit 2
}
exit 0
