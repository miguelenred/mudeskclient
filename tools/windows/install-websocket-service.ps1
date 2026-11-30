# MuDeskClient - https://miguelenred.es/mudeskclient - Apache License 2.0
#
# Installs MuDeskClient's WebSocket service as a Windows service (services.msc: "MuDeskClient WebSocket"): started with
# Windows, started again by Windows if it fails, stopped cleanly (its sessions end as when their browser leaves). It runs
# as a virtual account of its own (NT SERVICE\MuDeskClientWebSocket), which may read the application and change only its
# data folder. Run it in PowerShell as administrator, from the application's folder:
#
#   powershell -ExecutionPolicy Bypass -File tools\windows\install-websocket-service.ps1 [-Php C:\PHP\php.exe] [-PhpIni C:\PHP\php.ini]
#   powershell -ExecutionPolicy Bypass -File tools\windows\install-websocket-service.ps1 -Uninstall
#
# Then the web server passes <the application>/ws to it (IIS: URL Rewrite and Application Request Routing; Apache: see
# docs/WEBSOCKET.md). Its messages: Event Viewer, Windows Logs, Application, source "MuDeskClient WebSocket".
#Requires -RunAsAdministrator
param(
    [string]$Php = '',
    [string]$PhpIni = '',
    [switch]$Uninstall
)
$ErrorActionPreference = 'Stop'
$name    = 'MuDeskClientWebSocket'
$display = 'MuDeskClient WebSocket'
$source  = 'MuDeskClient WebSocket'
$account = "NT SERVICE\$name"
$root    = (Resolve-Path (Join-Path $PSScriptRoot '..\..')).Path
$exe     = Join-Path $PSScriptRoot "$name.exe"
$server  = Join-Path $root 'tools\ws-server.php'

function Remove-TheService {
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

if ($Uninstall) {
    Remove-TheService
    foreach ($d in @($root) + @(Get-Content (Join-Path $PSScriptRoot "$name.dirs") -ErrorAction SilentlyContinue)) {
        if ($d -and (Test-Path $d)) { & icacls.exe $d /remove:g $account /T /C /Q | Out-Null }
    }
    Remove-Item (Join-Path $PSScriptRoot "$name.dirs"), $exe -ErrorAction SilentlyContinue
    if ([System.Diagnostics.EventLog]::SourceExists($source)) { Remove-EventLog -Source $source }
    Write-Host "$display uninstalled."
    exit 0
}

# PHP: the one given, or the one on the PATH; 8.1 or later with OpenSSL, as the web server's
if (-not $Php) {
    $cmd = Get-Command php.exe -ErrorAction SilentlyContinue
    if (-not $cmd) { throw 'php.exe not found: give its path with -Php (the same PHP the web server runs)' }
    $Php = $cmd.Source
}
$Php = (Resolve-Path $Php).Path
$phpArgs = @()
if ($PhpIni) { $phpArgs = @('-c', (Resolve-Path $PhpIni).Path) }
$check = & $Php @phpArgs -r "echo PHP_VERSION_ID >= 80100 && extension_loaded('openssl') ? 'ok' : 'PHP ' . PHP_VERSION . (extension_loaded('openssl') ? '' : ' without openssl');"
if ($check -ne 'ok') { throw "This PHP cannot run MuDeskClient: $check" }
# the data folder (config.php's data_dir), and whether the service is on there
$boot = ($root -replace '\\', '/') + '/src/bootstrap.php'
$info = & $Php @phpArgs -r "require '$boot'; echo MuDesk\Config::dir(), '|', var_export(MuDesk\Config::get('websocket'), true), '|', MuDesk\Config::get('websocket_listen');"
$data, $on, $listen = $info -split '\|', 3
if (-not $data -or -not (Test-Path $data)) { throw "The data folder ($data) was not found: open the application in the browser once first" }
$data = (Resolve-Path $data).Path
if ($on -eq 'false') { throw "config.php has 'websocket' => false: turn it on first" }

# the service's program, compiled here from its source (tools\windows\MuDeskClientWebSocket.cs) by Windows' own C# compiler
#  (a Windows without it: the compiled program of the release, put next to this script, is used as it is)
$csc = Join-Path $env:WINDIR 'Microsoft.NET\Framework64\v4.0.30319\csc.exe'
if (-not (Test-Path $csc)) { $csc = Join-Path $env:WINDIR 'Microsoft.NET\Framework\v4.0.30319\csc.exe' }
Remove-TheService
if (Test-Path $csc) {
    $out = & $csc /nologo /target:exe /optimize+ "/out:$exe" /reference:System.ServiceProcess.dll (Join-Path $PSScriptRoot "$name.cs") 2>&1
    if ($LASTEXITCODE -ne 0) { throw "The service could not be compiled: $out" }
} elseif (Test-Path $exe) {
    Write-Host "No C# compiler here: the compiled program next to this script is used (SHA-256 $((Get-FileHash $exe -Algorithm SHA256).Hash))."
} else {
    throw "Neither the .NET Framework 4 C# compiler (csc.exe) nor the compiled program ($exe, from the release) was found"
}

if (-not [System.Diagnostics.EventLog]::SourceExists($source)) { New-EventLog -LogName Application -Source $source }
$bin = '"' + $exe + '" "' + $Php + '" "' + $server + '"'
foreach ($a in $phpArgs) { $bin += ' "' + $a + '"' }
# (New-Service keeps the quotes of the program's path; sc.exe then gives it its own account and a delayed start)
New-Service -Name $name -BinaryPathName $bin -DisplayName $display -StartupType Automatic `
    -Description "MuDeskClient's WebSocket service: lower delay and fewer web server processes for remote sessions." | Out-Null
& sc.exe config $name obj= $account start= delayed-auto | Out-Null
if ($LASTEXITCODE -ne 0) { throw "The service's account could not be set (sc.exe: $LASTEXITCODE)" }
# started again by Windows when it fails (also when PHP ends by itself: the service stops with an error then)
& sc.exe failure $name reset= 86400 actions= restart/5000/restart/10000/restart/60000 | Out-Null
& sc.exe failureflag $name 1 | Out-Null

# its account (it exists once the service does): read the application and PHP, change only the data folder
foreach ($g in @(@($root, 'RX', $false), @((Split-Path $Php), 'RX', $false), @($data, 'M', $true))) {
    $a = @($g[0], '/grant', "${account}:(OI)(CI)$($g[1])", '/C', '/Q')
    if ($g[2]) { $a += '/T' }
    $out = & icacls.exe @a 2>&1
    if ($LASTEXITCODE -ne 0) { throw "Permissions for $account on $($g[0]) could not be set: $out" }
}
Set-Content -Path (Join-Path $PSScriptRoot "$name.dirs") -Value @((Split-Path $Php), $data) -Encoding UTF8
Start-Service -Name $name
(Get-Service -Name $name).WaitForStatus('Running', [TimeSpan]::FromSeconds(30))
Start-Sleep -Seconds 2
$hostPort = $listen -split ':'
$ok = $false
try { $c = New-Object Net.Sockets.TcpClient; $ok = $c.ConnectAsync($hostPort[0], [int]$hostPort[-1]).Wait(3000) -and $c.Connected; $c.Close() } catch {}
if ($ok) {
    Write-Host "$display installed and running: listening on $listen."
    Write-Host "Now have the web server pass <the application>/ws to it (docs/WEBSOCKET.md)."
} else {
    Write-Warning "$display is installed but nothing answers on ${listen}: see Event Viewer, Application, source '$source'."
}
