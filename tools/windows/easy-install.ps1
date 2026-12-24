# MuDeskClient - https://miguelenred.es/mudeskclient - Apache License 2.0
#
# The WebSocket service installed the easy way, with XAMPP's Apache or IIS: INSTALL.cmd (a double click) runs this as
# administrator. It finds the web server this MuDeskClient is in and its PHP, says what it will change, asks once, and then:
#   1. turns on PHP's sockets extension in its php.ini, if it is off;
#   2. installs the Windows service (install-websocket-service.ps1 -Repair: the permissions put right where they are open);
#   3. adds the rule that passes <the page>/ws to the service (XAMPP: conf\extra\mudeskclient-websocket.conf, included from
#      httpd.conf; IIS: URL Rewrite and ARR, in its own configuration);
#   4. has the web server read it, and asks for /ws through it: 101 is the service's answer.
# Run again it updates or removes it. A copy of each file it changes stays beside it (*.before-mudeskclient).
# -Yes: no questions. -Remove: removes it. -NoPause: the window is not kept open at the end.
param([switch]$Yes, [switch]$Remove, [switch]$NoPause)
$ErrorActionPreference = 'Stop'
$es = (Get-UICulture).TwoLetterISOLanguageName -eq 'es'
function T([string]$spanish, [string]$english) { if ($es) { $spanish } else { $english } }
function Finish([int]$code) {
    if (-not $NoPause) { Write-Host ''; Read-Host (T 'Pulsa Intro para cerrar' 'Press Enter to close') | Out-Null }
    exit $code
}
function Stop-With([string]$text) { Write-Host ''; Write-Host $text -ForegroundColor Yellow; Finish 1 }
$name  = 'MuDeskClientWebSocket'
$root  = (Resolve-Path (Join-Path $PSScriptRoot '..\..')).ProviderPath.TrimEnd('\')
$shell = Join-Path $env:SystemRoot 'System32\WindowsPowerShell\v1.0\powershell.exe'
$latin = [Text.Encoding]::GetEncoding(28591)                  # (a byte is a letter: files written back as they were)
$ruleWs = 'MuDeskClient WebSocket'

# the service's own installer, in a PowerShell of its own; its last lines said when it fails
function Invoke-Service([string[]]$more) {
    $was = $ErrorActionPreference; $ErrorActionPreference = 'Continue'
    $out = & $shell -NoProfile -ExecutionPolicy Bypass -File (Join-Path $PSScriptRoot 'install-websocket-service.ps1') @more 2>&1 | ForEach-Object { "$_" }
    $code = $LASTEXITCODE; $ErrorActionPreference = $was
    $out | Where-Object { $_ -match '^Fixed: ' } | ForEach-Object { Write-Host "   $_" -ForegroundColor DarkGray }
    if ($code -ne 0) {
        Write-Host ''
        $out | Where-Object { $_.Trim() } | Select-Object -Last 45 | ForEach-Object { Write-Host "   $_" }
        Stop-With (T 'El servicio no ha quedado en marcha: arriba está el motivo.' 'The service is not running: the reason is above.')
    }
}
function Keep-Copy([string]$file) {
    if (-not (Test-Path -LiteralPath "$file.before-mudeskclient")) { Copy-Item -LiteralPath $file -Destination "$file.before-mudeskclient" }
}
# the first line of the answer to a WebSocket opening for $path at this computer's $port, with TLS or not ('' = no answer)
function Ask-Ws([int]$port, [bool]$tls, [string]$hostName, [string]$path) {
    $c = New-Object Net.Sockets.TcpClient
    try {
        if (-not $c.ConnectAsync('127.0.0.1', $port).Wait(3000)) { return '' }
        $s = $c.GetStream(); $s.ReadTimeout = $s.WriteTimeout = 8000
        if ($tls) {                                            # (this computer itself, its certificate often self-signed)
            $s = New-Object Net.Security.SslStream($s, $false, ([Net.Security.RemoteCertificateValidationCallback] { $true }))
            $s.AuthenticateAsClient($hostName, $null, [Security.Authentication.SslProtocols]::Tls12, $false)
        }
        $at = $hostName + $(if ($port -ne $(if ($tls) { 443 } else { 80 })) { ":$port" })
        $q  = "GET $([Uri]::EscapeUriString($path)) HTTP/1.1`r`nHost: $at`r`nOrigin: $(if ($tls) { 'https' } else { 'http' })://$at`r`nConnection: Upgrade`r`nUpgrade: websocket`r`n" +
              "Sec-WebSocket-Version: 13`r`nSec-WebSocket-Key: $([Convert]::ToBase64String([Guid]::NewGuid().ToByteArray()))`r`n`r`n"
        $b  = [Text.Encoding]::UTF8.GetBytes($q); $s.Write($b, 0, $b.Length); $s.Flush()
        $b  = New-Object byte[] 512; $n = $s.Read($b, 0, 512)
        return ([Text.Encoding]::ASCII.GetString($b, 0, $n) -split "`r`n")[0]
    } catch { return '' } finally { $c.Close() }
}

try {
    $me = New-Object Security.Principal.WindowsPrincipal([Security.Principal.WindowsIdentity]::GetCurrent())
    if (-not $me.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) { Stop-With (T 'Ábrelo con INSTALL.cmd: hacen falta permisos de administrador.' 'Open it with INSTALL.cmd: it needs administrator rights.') }
    Write-Host ''
    Write-Host (T 'Servicio WebSocket de MuDeskClient' "MuDeskClient's WebSocket service") -ForegroundColor Cyan
    if ($root -match '^\\\\') { Stop-With (T "MuDeskClient está en una carpeta de red ($root): instálalo en este equipo." "MuDeskClient is in a network folder ($root): install it on this computer.") }

    # ---- the web server it is in, and its PHP
    $xampp = $null
    for ($d = Split-Path -Parent $root; $d; $d = Split-Path -Parent $d) {
        if ((Test-Path -LiteralPath "$d\apache\bin\httpd.exe") -and (Test-Path -LiteralPath "$d\php\php.exe") -and "$root\".StartsWith("$($d.TrimEnd('\'))\htdocs\", [StringComparison]::OrdinalIgnoreCase)) { $xampp = $d.TrimEnd('\'); break }
    }
    $cfg  = [string](Get-Content -LiteralPath (Join-Path $root 'config.php') -Raw -ErrorAction SilentlyContinue)
    $port = if ($cfg -match '(?m)^(?!\s*(//|#|\*|/\*)).*[''"]websocket_listen[''"]\s*=>\s*[''"][^''"]*:(\d+)[''"]') { $Matches[2] } else { '8091' }
    $dataArg = @()
    if ($cfg -match '(?m)^(?!\s*(//|#|\*|/\*)).*[''"]data_dir[''"]\s*=>\s*(.*)$') {
        if ($Matches[2] -notmatch '^[''"]([A-Za-z]:[^''"$]+)[''"]\s*,?\s*(//.*|#.*)?\s*$') { Stop-With (T 'config.php dice dónde está la carpeta de datos de una forma que este instalador no sabe leer: instálalo como dice docs\es\WEBSOCKET.md, apartado 4.' 'config.php says where the data folder is in a way this installer cannot read: install it as docs\WEBSOCKET.md says, section 4.') }
        $dataArg = @('-DataDir', $Matches[1].Replace('\\', '\').Replace('/', '\'))
    }
    if ($cfg -match '(?m)^(?!\s*(//|#|\*|/\*)).*[''"]proxy_secret[''"]\s*=>\s*[''"][^''"]') { Stop-With (T 'config.php tiene proxy_secret, que la regla del servidor web tiene que enviar: instálalo como dice docs\es\WEBSOCKET.md, apartado 4.' 'config.php has proxy_secret, which the web server''s rule must send: install it as docs\WEBSOCKET.md says, section 4.') }
    $dataDir = if ($dataArg) { $dataArg[1] } else { Join-Path $root 'data' }
    if (Test-Path -LiteralPath (Join-Path $dataDir 'run\proxy-asked-service')) { Stop-With (T 'La regla del servidor web tiene que enviar el texto de data\proxy-service.php, que ya se le pide: instálalo como dice docs\es\WEBSOCKET.md, apartado 4, o borra data\run\proxy-asked-service y vuelve a abrir este instalador.' 'The web server''s rule must send the text of data\proxy-service.php, already asked of it: install it as docs\WEBSOCKET.md says, section 4, or delete data\run\proxy-asked-service and open this installer again.') }
    if ($cfg -match '(?m)^(?!\s*(//|#|\*|/\*)).*[''"]websocket[''"]\s*=>\s*false') { Stop-With (T "config.php tiene 'websocket' => false, que apaga el servicio: quita esa línea y vuelve a abrir este instalador." "config.php has 'websocket' => false, which turns the service off: remove that line and open this installer again.") }

    $iisApp = $null
    if (-not $xampp) {
        if (Get-Service W3SVC -ErrorAction SilentlyContinue) {
            Import-Module WebAdministration -ErrorAction SilentlyContinue
            # the site or application whose folder is the nearest above public\ (or public\ itself)
            $want = "$root\public\"
            $all  = @(Get-ChildItem IIS:\Sites | ForEach-Object {
                $site = $_
                [pscustomobject]@{ Path = $site.Name; Dir = $site.physicalPath; Pool = $site.applicationPool; Site = $site; Url = '/' }
                Get-WebApplication -Site $site.Name | ForEach-Object { [pscustomobject]@{ Path = $site.Name + $_.path; Dir = $_.PhysicalPath; Pool = $_.applicationPool; Site = $site; Url = $_.path + '/' } }
            })
            foreach ($a in $all) { $a.Dir = [Environment]::ExpandEnvironmentVariables("$($a.Dir)").TrimEnd('\') + '\' }
            $iisApp = $all | Where-Object { $want.StartsWith($_.Dir, [StringComparison]::OrdinalIgnoreCase) } | Sort-Object { $_.Dir.Length } -Descending | Select-Object -First 1
        }
        if (-not $iisApp) { Stop-With (T "No encuentro el servidor web: esta carpeta ($root) no está en htdocs de XAMPP ni en ningún sitio de IIS. Cópiala allí y abre INSTALL.cmd de la copia." "The web server was not found: this folder ($root) is not in XAMPP's htdocs nor in a site of IIS. Copy it there and open the copy's INSTALL.cmd.") }
    }

    $there = Get-Service $name -ErrorAction SilentlyContinue
    if ($there -and -not $Yes -and -not $Remove) {
        $a = Read-Host (T 'Ya está instalado. ¿Qué quieres hacer? [A]ctualizarlo, [Q]uitarlo o [N]ada' 'It is already installed. What do you want? [U]pdate it, [R]emove it or [N]othing')
        if ($a -match $(if ($es) { '^\s*q' } else { '^\s*r' })) { $Remove = $true } elseif ($a -notmatch $(if ($es) { '^\s*a' } else { '^\s*u' })) { Finish 0 }
        $Yes = $true
    }

    if ($xampp) {
        $conf    = "$xampp\apache\conf\httpd.conf"
        $extra   = "$xampp\apache\conf\extra\mudeskclient-websocket.conf"
        $include = 'Include "conf/extra/mudeskclient-websocket.conf"'
        $httpd   = "$xampp\apache\bin\httpd.exe"
        $apache  = Get-CimInstance Win32_Service | Where-Object { "$($_.PathName)".Replace('/', '\').IndexOf($httpd, [StringComparison]::OrdinalIgnoreCase) -ge 0 } | Select-Object -First 1
        $running = { @(Get-CimInstance Win32_Process -Filter "Name='httpd.exe'" | Where-Object { "$($_.ExecutablePath)" -eq $httpd }) }
        $restart = {                                           # as a service, by itself; started from the panel, only its user can
            if ($apache) { Restart-Service $apache.Name -Force }
            else {
                Write-Host ''
                Write-Host (T 'Ahora, en el panel de XAMPP, pulsa Stop y después Start al lado de Apache.' 'Now, in the XAMPP panel, press Stop and then Start next to Apache.') -ForegroundColor Yellow
                if (-not $NoPause) { Read-Host (T 'Cuando Apache esté otra vez en marcha, pulsa Intro aquí' 'When Apache is running again, press Enter here') | Out-Null }
            }
        }
    }

    if ($Remove) {
        if ($xampp) {
            $t = $latin.GetString([IO.File]::ReadAllBytes($conf))
            $n = [regex]::Replace($t, '(?m)^[ \t]*' + [regex]::Escape($include) + '[ \t]*\r?\n?', '')
            if ($n -ne $t) { [IO.File]::WriteAllBytes($conf, $latin.GetBytes($n)) }
            if (Test-Path -LiteralPath $extra) { Remove-Item -LiteralPath $extra }
            Invoke-Service @('-Uninstall')
            if ($n -ne $t) { & $restart }
        } else {
            if (Get-WebConfigurationProperty -PSPath 'MACHINE/WEBROOT/APPHOST' -Location $iisApp.Path -Filter "system.webServer/rewrite/rules/rule[@name='$ruleWs']" -Name name -ErrorAction SilentlyContinue) {
                Clear-WebConfiguration -PSPath 'MACHINE/WEBROOT/APPHOST' -Location $iisApp.Path -Filter "system.webServer/rewrite/rules/rule[@name='$ruleWs']"
            }
            Invoke-Service @('-Uninstall')
        }
        Write-Host ''
        Write-Host (T 'Quitado. MuDeskClient sigue funcionando por HTTP, como antes.' 'Removed. MuDeskClient goes on working over HTTP, as before.') -ForegroundColor Green
        Finish 0
    }

    # ---- who the web server runs PHP as, and what is missing
    if ($xampp) {
        $php = "$xampp\php\php.exe"; $ini = "$xampp\php\php.ini"; $server = T 'Apache de XAMPP' "XAMPP's Apache"
        $sid = $null
        if ($apache) {
            $who = "$($apache.StartName)"
            $sid = if ($who -eq 'LocalSystem') { 'S-1-5-18' } else { (New-Object Security.Principal.NTAccount($who -replace '^\.\\', "$env:COMPUTERNAME\")).Translate([Security.Principal.SecurityIdentifier]).Value }
        }
        while (-not $sid) {
            $p = & $running | Select-Object -First 1
            if ($p) { $sid = (Invoke-CimMethod -InputObject $p -MethodName GetOwnerSid).Sid; break }
            if ($Yes) { Stop-With (T 'Apache no está en marcha: arráncalo y vuelve a abrir este instalador.' 'Apache is not running: start it and open this installer again.') }
            Read-Host (T 'Arranca Apache en el panel de XAMPP (Start) y pulsa Intro aquí' 'Start Apache in the XAMPP panel (Start) and press Enter here') | Out-Null
        }
    } else {
        $ah  = 'MACHINE/WEBROOT/APPHOST'
        $cgi = Get-WebConfiguration -PSPath "IIS:\Sites\$($iisApp.Path.Replace('/', '\'))" -Filter 'system.webServer/handlers/add' | Where-Object { $_.modules -eq 'FastCgiModule' -and $_.path -match 'php' -and $_.scriptProcessor } | Select-Object -First 1
        if (-not $cgi) { Stop-With (T "IIS no tiene PHP en $($iisApp.Path): primero haz funcionar MuDeskClient." "IIS has no PHP in $($iisApp.Path): first get MuDeskClient working.") }
        $phpDir = Split-Path -Parent ([Environment]::ExpandEnvironmentVariables(($cgi.scriptProcessor -split '\|')[0].Trim('"')))
        $php = Join-Path $phpDir 'php.exe'; $ini = Join-Path $phpDir 'php.ini'; $server = "IIS ($($iisApp.Path))"
        if (-not (Test-Path -LiteralPath $php)) { Stop-With (T "Falta $php, que el servicio necesita." "$php is missing, and the service needs it.") }
        $ext = 'HKLM:\SOFTWARE\Microsoft\IIS Extensions'
        $miss = @()
        if (-not (Test-Path "$ext\URL Rewrite")) { $miss += 'URL Rewrite:                  https://www.iis.net/downloads/microsoft/url-rewrite' }
        if (-not (Test-Path "$ext\Application Request Routing")) { $miss += 'Application Request Routing:  https://www.iis.net/downloads/microsoft/application-request-routing' }
        if ($miss) {
            Write-Host ''
            Write-Host (T 'IIS necesita estos complementos de Microsoft. Instálalos y vuelve a abrir INSTALL.cmd:' 'IIS needs these add-ons of Microsoft''s. Install them and open INSTALL.cmd again:') -ForegroundColor Yellow
            $miss | ForEach-Object { Write-Host "   $_" }
            Finish 1
        }
        if (-not @($iisApp.Site.bindings.Collection | Where-Object { $_.protocol -eq 'https' })) { Stop-With (T "El sitio $($iisApp.Site.Name) no tiene HTTPS: ponle un enlace https en IIS y vuelve a abrir INSTALL.cmd." "The site $($iisApp.Site.Name) has no HTTPS: give it an https binding in IIS and open INSTALL.cmd again.") }
        $pool = Get-ItemProperty "IIS:\AppPools\$($iisApp.Pool)" -Name processModel
        $sid  = switch ("$($pool.identityType)") {
            'LocalSystem'    { 'S-1-5-18' }
            'LocalService'   { 'S-1-5-19' }
            'NetworkService' { 'S-1-5-20' }
            'SpecificUser'   { (New-Object Security.Principal.NTAccount($pool.userName -replace '^\.\\', "$env:COMPUTERNAME\")).Translate([Security.Principal.SecurityIdentifier]).Value }
            default          { (New-Object Security.Principal.NTAccount("IIS AppPool\$($iisApp.Pool)")).Translate([Security.Principal.SecurityIdentifier]).Value }
        }
    }
    if (-not (Test-Path -LiteralPath $ini)) { Stop-With (T "PHP no tiene su php.ini ($ini): copia php.ini-production con ese nombre, activa en él lo que necesita MuDeskClient y vuelve a abrir este instalador." "PHP has no php.ini ($ini): copy php.ini-production to that name, turn on in it what MuDeskClient needs and open this installer again.") }
    $iniText = $latin.GetString([IO.File]::ReadAllBytes($ini))
    $sockets = $iniText -match '(?m)^[ \t]*extension[ \t]*=[ \t]*"?(php_)?sockets(\.dll)?"?[ \t]*(;.*)?\r?$'
    # (PHP run with the rights of the anonymous user, IUSR, the same for every site: the data folder cannot be left to it alone)
    $iusr = $iisApp -and $iniText -match '(?m)^[ \t]*fastcgi\.impersonate[ \t]*=[ \t]*"?(1|on|true|yes)' -and
        "$((Get-WebConfigurationProperty -PSPath $ah -Location $iisApp.Path -Filter system.webServer/security/authentication/anonymousAuthentication -Name userName).Value)" -ne ''
    $account = try { (New-Object Security.Principal.SecurityIdentifier($sid)).Translate([Security.Principal.NTAccount]).Value } catch { $sid }

    Write-Host ''
    Write-Host ((T 'Servidor web:  ' 'Web server:  ') + $server)
    Write-Host "PHP:  $php"
    Write-Host ''
    Write-Host (T 'Se va a hacer esto:' 'This is what will be done:')
    if (-not $sockets) { Write-Host (T " - Activar la extensión sockets en $ini" " - Turn on the sockets extension in $ini") }
    Write-Host (T " - Si otros usuarios de este equipo pueden cambiarlas, dejar solo a los administradores las carpetas $(Split-Path -Parent $php) y $root (los demás las leen), y la de datos solo a Windows, los administradores y $account" `
                  " - If other users of this computer can change them, leave the folders $(Split-Path -Parent $php) and $root to the administrators only (others read them), and the data folder to Windows, the administrators and $account only")
    if ($iusr) { Write-Host (T " - Que IIS atienda $($iisApp.Path) con la cuenta de su grupo de aplicaciones, no con IUSR, que comparten todos los sitios" " - Have IIS serve $($iisApp.Path) with its application pool's account, not IUSR, which every site shares") }
    Write-Host (T ' - Instalar el servicio de Windows «MuDeskClient WebSocket», que arranca con Windows' ' - Install the Windows service "MuDeskClient WebSocket", which starts with Windows')
    if ($xampp) { Write-Host (T ' - Añadir a Apache la regla que le pasa las conexiones' ' - Add to Apache the rule that passes the connections on to it') }
    else { Write-Host (T ' - Añadir a IIS la regla que le pasa las conexiones y encender su proxy (ARR), que es de todo el servidor' ' - Add to IIS the rule that passes the connections on to it and turn on its proxy (ARR), which is for the whole server') }
    if (-not $Yes -and (Read-Host (T '¿Continuar? (S/N)' 'Go on? (Y/N)')) -notmatch '^\s*[sy]') { Finish 0 }
    Write-Host ''

    # ---- 1. PHP's sockets extension
    if (-not $sockets) {
        if (-not (Test-Path -LiteralPath (Join-Path (Split-Path -Parent $php) 'ext\php_sockets.dll'))) { Stop-With (T 'A este PHP le falta ext\php_sockets.dll.' 'This PHP lacks ext\php_sockets.dll.') }
        Keep-Copy $ini
        $off = [regex]'(?m)^[ \t]*;[ \t]*(extension[ \t]*=[ \t]*"?(php_)?sockets(\.dll)?"?)'
        $iniText = if ($off.IsMatch($iniText)) { $off.Replace($iniText, '$1', 1) } else { $iniText.TrimEnd() + "`r`nextension=sockets`r`n" }
        [IO.File]::WriteAllBytes($ini, $latin.GetBytes($iniText))
        Write-Host (T '1. Extensión sockets activada.' '1. The sockets extension is on.')
    } else { Write-Host (T '1. La extensión sockets ya estaba activada.' '1. The sockets extension was already on.') }

    # ---- 2. the service
    if ($iusr) { Set-WebConfigurationProperty -PSPath $ah -Location $iisApp.Path -Filter system.webServer/security/authentication/anonymousAuthentication -Name userName -Value '' }
    Write-Host (T '2. Instalando el servicio (puede tardar un minuto)...' '2. Installing the service (it may take a minute)...')
    Invoke-Service (@('-Php', $php, '-Repair', '-WebAccount', $sid) + $dataArg)

    # ---- 3. the web server's rule, and 4. the question asked through it
    Write-Host (T '3. Poniendo la regla en el servidor web...' "3. Adding the web server's rule...")
    $answer = ''
    if ($xampp) {
        $rel  = $root.Substring("$xampp\htdocs".Length).Replace('\', '/')
        $text = "# The WebSocket connections of MuDeskClient's page passed on to its service (made by tools\windows\INSTALL.cmd)`r`n"
        foreach ($u in "$rel/ws", "$rel/public/ws") {          # (both share one worker, which takes retry=0 once)
            $text += "<Location `"$u`">`r`n    ProxyPass ws://127.0.0.1:$port/ws$(if ($u -eq "$rel/ws") { ' retry=0' })`r`n    ProxyPreserveHost On`r`n" +
                     "    RequestHeader unset X-Forwarded-Proto`r`n    RequestHeader set X-Forwarded-Proto https `"expr=%{HTTPS} == 'on'`"`r`n</Location>`r`n"
        }
        $old = [IO.File]::ReadAllBytes($conf); $t = $latin.GetString($old)
        foreach ($m in 'proxy_module', 'proxy_http_module', 'proxy_wstunnel_module', 'headers_module') {
            if ($t -notmatch "(?m)^[ \t]*LoadModule[ \t]+$m[ \t]") { $t = ([regex]"(?m)^[ \t]*#[ \t]*(LoadModule[ \t]+$m[ \t])").Replace($t, '$1', 1) }
        }
        if ($t -notmatch ('(?m)^[ \t]*' + [regex]::Escape($include))) { $t = $t.TrimEnd() + "`r`n`r`n$include`r`n" }
        Keep-Copy $conf
        [IO.File]::WriteAllText($extra, $text, (New-Object Text.UTF8Encoding($false)))
        [IO.File]::WriteAllBytes($conf, $latin.GetBytes($t))
        try { & $restart } catch { Write-Host "   $($_.Exception.Message)" }
        for ($i = 0; $i -lt 20 -and $answer -notmatch ' 101 '; $i++) {
            if ($i) { Start-Sleep -Milliseconds 1000 }
            $pids = @(& $running | ForEach-Object { $_.ProcessId })
            foreach ($l in @(Get-NetTCPConnection -State Listen -ErrorAction SilentlyContinue | Where-Object { $pids -contains $_.OwningProcess } | Select-Object -ExpandProperty LocalPort -Unique)) {
                $a = Ask-Ws $l $true 'localhost' "$rel/ws"; if (-not $a) { $a = Ask-Ws $l $false 'localhost' "$rel/ws" }
                if ($a) { $answer = $a }
                if ($a -match ' 101 ') { break }
            }
        }
        if (-not (& $running)) {                               # (Apache did not start with it: as it was before)
            [IO.File]::WriteAllBytes($conf, $old)
            if ($apache) { try { Start-Service $apache.Name } catch { } }
            Stop-With (T 'Apache no ha arrancado con la regla nueva, así que su configuración está otra vez como antes (si lo usas desde el panel de XAMPP, pulsa Start). Mira apache\logs\error.log.' 'Apache did not start with the new rule, so its configuration is as it was again (if you run it from the XAMPP panel, press Start). Look at apache\logs\error.log.')
        }
    } else {
        if (Get-Command Install-WindowsFeature -ErrorAction SilentlyContinue) { if (-not (Get-WindowsFeature Web-WebSockets).Installed) { Install-WindowsFeature Web-WebSockets | Out-Null } }
        elseif ((Get-WindowsOptionalFeature -Online -FeatureName IIS-WebSockets).State -ne 'Enabled') { Enable-WindowsOptionalFeature -Online -FeatureName IIS-WebSockets -All -NoRestart | Out-Null }
        $r = "system.webServer/rewrite/rules/rule[@name='$ruleWs']"; $app = $iisApp.Path
        foreach ($v in @('enabled', 'True'), @('preserveHostHeader', 'True'), @('includePortInXForwardedFor', 'False')) { Set-WebConfigurationProperty -PSPath $ah -Filter system.webServer/proxy -Name $v[0] -Value $v[1] }
        if (-not (Get-WebConfiguration -PSPath $ah -Filter "system.webServer/rewrite/allowedServerVariables/add[@name='HTTP_X_FORWARDED_PROTO']")) { Add-WebConfiguration -PSPath $ah -Filter system.webServer/rewrite/allowedServerVariables -Value @{ name = 'HTTP_X_FORWARDED_PROTO' } }
        if (Get-WebConfigurationProperty -PSPath $ah -Location $app -Filter $r -Name name -ErrorAction SilentlyContinue) { Clear-WebConfiguration -PSPath $ah -Location $app -Filter $r }
        $sub = $want.Substring($iisApp.Dir.Length).Replace('\', '/')      # (public/ from the application's folder; '' when it is public\ itself)
        Add-WebConfigurationProperty -PSPath $ah -Location $app -Filter system.webServer/rewrite/rules -Name . -Value @{ name = $ruleWs; stopProcessing = 'True' }
        Set-WebConfigurationProperty -PSPath $ah -Location $app -Filter "$r/match" -Name url -Value ('^' + [regex]::Escape($sub) + 'ws$')
        Add-WebConfigurationProperty -PSPath $ah -Location $app -Filter "$r/conditions" -Name . -Value @{ input = '{HTTPS}'; pattern = '^on$' }
        Add-WebConfigurationProperty -PSPath $ah -Location $app -Filter "$r/serverVariables" -Name . -Value @{ name = 'HTTP_X_FORWARDED_PROTO'; value = 'https' }
        Set-WebConfigurationProperty -PSPath $ah -Location $app -Filter "$r/action" -Name type -Value Rewrite
        Set-WebConfigurationProperty -PSPath $ah -Location $app -Filter "$r/action" -Name url -Value "http://127.0.0.1:$port/ws"
        if (-not $sockets -or $iusr) { Restart-WebAppPool $iisApp.Pool }
        for ($i = 0; $i -lt 15 -and $answer -notmatch ' 101 '; $i++) {
            if ($i) { Start-Sleep -Milliseconds 1000 }
            foreach ($b in @($iisApp.Site.bindings.Collection | Where-Object { $_.protocol -eq 'https' })) {
                $at = $b.bindingInformation -split ':'
                $a  = Ask-Ws ([int]$at[-2]) $true $(if ($at[-1]) { $at[-1] } else { 'localhost' }) ($iisApp.Url + $sub + 'ws')
                if ($a) { $answer = $a }
                if ($a -match ' 101 ') { break }
            }
        }
    }
    Write-Host ''
    if ($answer -match ' 101 ') {
        Write-Host (T 'Listo: el servicio funciona.' 'Done: the service works.') -ForegroundColor Green
        Write-Host (T 'Recarga la página de MuDeskClient. Un administrador verá arriba el rayo sin tachar.' 'Reload the MuDeskClient page. An administrator sees the lightning bolt at the top, not crossed out.')
        Finish 0
    }
    Stop-With ((T 'El servicio está instalado, pero el servidor web aún no le pasa las conexiones. Respuesta: ' 'The service is installed, but the web server does not pass the connections on to it yet. Answer: ') + $(if ($answer) { $answer } else { T 'ninguna' 'none' }) +
        (T '. MuDeskClient sigue funcionando por HTTP. Mira docs\es\WEBSOCKET.md, apartado 8.' '. MuDeskClient goes on working over HTTP. See docs\WEBSOCKET.md, section 8.'))
} catch {
    Write-Host ''
    Write-Host $_.Exception.Message -ForegroundColor Red
    Write-Host "   $($_.InvocationInfo.PositionMessage)" -ForegroundColor DarkGray
    Finish 1
}
