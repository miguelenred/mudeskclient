#!/bin/bash
# MuDeskClient - https://miguelenred.es/mudeskclient - Apache License 2.0
# Installs MuDeskClient on a Mac, with its WebSocket service: in Terminal, "bash " and this file dragged there (not as root: it
# asks for the administrator's password itself). It needs Homebrew (https://brew.sh), from which it takes PHP and Apache, and
# puts the rest in /opt/mudeskclient:
#   app/   the code (root's; app/data, the data, only the web server's account's, _www)   etc/  Apache's and PHP's settings
#   tls/   the certificate (a self-signed one; yours: put cert.pem and key.pem there)     logs/ and run/
# Two services of launchd run it as _www, started with the Mac: es.miguelenred.mudeskclient.web (Apache, HTTPS on port 8443) and
# es.miguelenred.mudeskclient.ws (the WebSocket service, on this computer only, behind Apache). The Mac's own Apache and other
# sites of Homebrew's are not touched. Run it again, from a newer MuDeskClient, to update: data/ and config.php stay.
#   bash install.sh [--uninstall]      --uninstall removes it all but the data (/opt/mudeskclient/app/data)
set -euo pipefail
umask 022
case "$(defaults read -g AppleLocale 2> /dev/null || echo "${LANG:-}")" in es*) ES=1 ;; *) ES=0 ;; esac
say() { if [ "$ES" -eq 1 ]; then echo "$1"; else echo "$2"; fi; }
fail() { say "MuDeskClient: $1" "MuDeskClient: $2" >&2; exit 1; }
DEST=/opt/mudeskclient
WEB=es.miguelenred.mudeskclient.web
WS=es.miguelenred.mudeskclient.ws
FROM="$(cd "$(dirname "$0")/../.." && pwd -P)"

[ "$(uname -s)" = Darwin ] || fail "esto es para un Mac" "this is for a Mac"
[ "$(id -u)" -ne 0 ] || fail "ejecútalo sin sudo: él mismo pide la contraseña" "run it without sudo: it asks for the password itself"

# a service of launchd stopped and forgotten (its sessions end as when their browser leaves)
stop() {
    sudo launchctl print "system/$1" > /dev/null 2>&1 || return 0
    sudo launchctl bootout "system/$1" 2> /dev/null || true
    for _ in $(seq 1 90); do sudo launchctl print "system/$1" > /dev/null 2>&1 || return 0; sleep 0.5; done
    fail "no se pudo parar $1" "$1 could not be stopped"
}
# the code there before, all but the data and config.php
clear_app() {
    [ ! -d "${DEST:?}/app" ] || sudo find "${DEST:?}/app" -mindepth 1 -maxdepth 1 ! -name data ! -name config.php -exec rm -rf -- {} +
}
if [ "${1:-}" = --uninstall ]; then
    stop $WS; stop $WEB
    sudo rm -f /Library/LaunchDaemons/es.miguelenred.mudeskclient.web.plist /Library/LaunchDaemons/es.miguelenred.mudeskclient.ws.plist
    sudo rm -rf -- /opt/mudeskclient/etc /opt/mudeskclient/tls /opt/mudeskclient/logs /opt/mudeskclient/run
    clear_app
    say "Quitado. Los datos siguen en $DEST/app/data. PHP y Apache siguen en Homebrew." "Removed. The data stays in $DEST/app/data. PHP and Apache stay in Homebrew."
    exit 0
fi
[ $# -eq 0 ] || fail "opción desconocida: $1" "unknown option: $1"
[ -f "$FROM/public/index.php" ] && [ -f "$FROM/src/bootstrap.php" ] || fail "$FROM no es un MuDeskClient descomprimido" "$FROM is not an unpacked MuDeskClient"
case "$FROM/" in "$DEST"/*) fail "ejecuta el instalador de la versión descargada, no el de $DEST" "run the downloaded version's installer, not the one in $DEST" ;; esac

# ---- PHP and Apache, from Homebrew
BREW=''
for b in brew /opt/homebrew/bin/brew /usr/local/bin/brew; do command -v "$b" > /dev/null && { BREW="$(command -v "$b")"; break; }; done
[ -n "$BREW" ] || fail "falta Homebrew: instálalo con la orden que da https://brew.sh y vuelve a ejecutar esto" "Homebrew is missing: install it with the command at https://brew.sh and run this again"
PREFIX="$("$BREW" --prefix)"
for f in php httpd; do
    [ -d "$PREFIX/opt/$f" ] || { say "Instalando $f con Homebrew..." "Installing $f with Homebrew..."; "$BREW" install "$f"; }
done
PHP="$PREFIX/opt/php/bin/php"
"$PHP" -r 'exit(PHP_VERSION_ID >= 80100 && extension_loaded("openssl") ? 0 : 1);' || fail "hace falta PHP 8.1 o posterior: brew upgrade php" "PHP 8.1 or later is needed: brew upgrade php"
[ -f "$PREFIX/opt/php/lib/httpd/modules/libphp.so" ] || fail "el PHP de Homebrew no trae el módulo de Apache: brew reinstall php" "Homebrew's PHP has no Apache module: brew reinstall php"

say "Instalando MuDeskClient en $DEST (te pedirá la contraseña del Mac)" "Installing MuDeskClient in $DEST (it asks for the Mac's password)"
sudo -v
cd /                                          # (_www may not read the folder this was run from)
sudo -u _www "$PHP" -n -r 'exit(0);' || fail "la cuenta del servidor web (_www) no puede ejecutar $PHP: la carpeta de Homebrew, $PREFIX, tiene que poder leerla cualquiera" \
    "the web server's account (_www) cannot run $PHP: Homebrew's folder, $PREFIX, must be readable by everyone"
if ! sudo launchctl print "system/$WEB" > /dev/null 2>&1 && nc -z 127.0.0.1 8443 2> /dev/null; then
    fail "otro programa usa ya el puerto 8443 (¿MuDeskClient en Docker?): ciérralo y vuelve a ejecutar esto" "another program already uses port 8443 (MuDeskClient in Docker?): stop it and run this again"
fi

# ---- the code (root's), the data (_www's only)
stop $WS; stop $WEB
sudo mkdir -p "$DEST/app" "$DEST/etc/php" "$DEST/tls" "$DEST/logs" "$DEST/run"
clear_app
COPYFILE_DISABLE=1 tar -C "$FROM" --exclude ./config.php --exclude ./data --exclude ./.git -cf - . | sudo tar -C "$DEST/app" -xf -
sudo mkdir -p "$DEST/app/data"
for f in .htaccess web.config .gitignore; do [ ! -f "$FROM/data/$f" ] || sudo cp "$FROM/data/$f" "$DEST/app/data/$f"; done
sudo chown root:wheel "$DEST"
sudo chown -R root:wheel "$DEST/app" "$DEST/etc"
sudo find "$DEST/app" -mindepth 1 -maxdepth 1 ! -name data ! -name config.php -exec chmod -R u=rwX,go=rX {} +
sudo chmod 755 "$DEST" "$DEST/app" "$DEST/etc" "$DEST/etc/php"
sudo chown -R _www:_www "$DEST/app/data" "$DEST/logs" "$DEST/run"
sudo chmod 700 "$DEST/app/data" "$DEST/logs" "$DEST/run"
if [ -f "$DEST/app/config.php" ]; then sudo chown root:_www "$DEST/app/config.php"; sudo chmod 640 "$DEST/app/config.php"; fi

# ---- the certificate: the one there, or a self-signed one, for this Mac's names, made again when it has under two months left
# (825 days: the most macOS takes). Apache does not start as root here, so _www reads its key
NAME="$(scutil --get LocalHostName 2> /dev/null | tr -cd 'A-Za-z0-9-' || true)"
SSL="$PREFIX/opt/openssl@3/bin/openssl"; [ -x "$SSL" ] || SSL=/usr/bin/openssl
if ! sudo test -f "$DEST/tls/cert.pem" || ! sudo test -f "$DEST/tls/key.pem" \
    || { sudo "$SSL" x509 -in "$DEST/tls/cert.pem" -noout -subject | grep -c 'CN *= *MuDeskClient$' > /dev/null \
         && ! sudo "$SSL" x509 -in "$DEST/tls/cert.pem" -noout -checkend 5184000 > /dev/null; }; then
    sudo "$SSL" req -x509 -newkey rsa:2048 -sha256 -days 825 -nodes -subj '/CN=MuDeskClient' -addext "subjectAltName=DNS:localhost,IP:127.0.0.1${NAME:+,DNS:$NAME.local}" \
        -addext 'extendedKeyUsage=serverAuth' -keyout "$DEST/tls/key.pem" -out "$DEST/tls/cert.pem" 2> /dev/null || fail "no se pudo crear el certificado" "the certificate could not be made"
fi
sudo chown -R root:_www "$DEST/tls"
sudo chmod 750 "$DEST/tls"
sudo chmod 640 "$DEST/tls/key.pem" "$DEST/tls/cert.pem"

# ---- Apache's and PHP's settings, and the two services
sed "s|@BREW@|$PREFIX|g" "$FROM/deploy/macos/httpd.conf" | sudo tee "$DEST/etc/httpd.conf" > /dev/null
sudo cp "$FROM/docker/php.ini" "$DEST/etc/php/99-mudesk.ini"
sudo chmod 644 "$DEST/etc/httpd.conf" "$DEST/etc/php/99-mudesk.ini"
# $1 its name, $2 when it is started again, $3 its log, the rest its command. (PHP's settings: Homebrew's, then these. OBJC_...:
# macOS ends a copy of a process, as each of Apache's is, that uses some of its libraries first there)
service() {
    local name="$1" keep="$2" log="$3" a
    shift 3
    {
        echo '<?xml version="1.0" encoding="UTF-8"?>'
        echo '<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">'
        echo "<plist version=\"1.0\"><dict><key>Label</key><string>$name</string><key>ProgramArguments</key><array>"
        for a in "$@"; do echo "<string>$a</string>"; done
        echo "</array><key>UserName</key><string>_www</string><key>GroupName</key><string>_www</string><key>WorkingDirectory</key><string>$DEST/app</string>"
        echo "<key>EnvironmentVariables</key><dict><key>PHP_INI_SCAN_DIR</key><string>:$DEST/etc/php</string><key>OBJC_DISABLE_INITIALIZE_FORK_SAFETY</key><string>YES</string></dict>"
        echo "<key>RunAtLoad</key><true/><key>KeepAlive</key>$keep<key>ThrottleInterval</key><integer>5</integer><key>ExitTimeOut</key><integer>40</integer>"
        echo '<key>SoftResourceLimits</key><dict><key>NumberOfFiles</key><integer>4096</integer><key>Core</key><integer>0</integer></dict>'
        echo '<key>HardResourceLimits</key><dict><key>NumberOfFiles</key><integer>4096</integer><key>Core</key><integer>0</integer></dict>'
        echo "<key>StandardErrorPath</key><string>$log</string></dict></plist>"
    } | sudo tee "/Library/LaunchDaemons/$name.plist" > /dev/null
    sudo chown root:wheel "/Library/LaunchDaemons/$name.plist"
    sudo chmod 644 "/Library/LaunchDaemons/$name.plist"
    sudo launchctl enable "system/$name"
    sudo launchctl bootstrap system "/Library/LaunchDaemons/$name.plist"
}
sudo -u _www env "PHP_INI_SCAN_DIR=:$DEST/etc/php" "$PREFIX/opt/httpd/bin/httpd" -f "$DEST/etc/httpd.conf" -t || fail "Apache no acepta su configuración" "Apache does not take its configuration"
service $WEB '<true/>' "$DEST/logs/web-start.log" "$PREFIX/opt/httpd/bin/httpd" -f "$DEST/etc/httpd.conf" -D FOREGROUND
# (config.php's websocket => false ends it well: not started again)
service $WS '<dict><key>SuccessfulExit</key><false/></dict>' "$DEST/logs/ws.log" "$PHP" "$DEST/app/tools/ws-server.php"

# ---- it answers, and so does the WebSocket through it
URL=https://localhost:8443 HEALTH='' CODE=''
for _ in $(seq 1 30); do HEALTH="$(curl -sk --max-time 5 $URL/health.php || true)"; [ "$HEALTH" = '{"status":"ok"}' ] && break; sleep 1; done
if [ "$HEALTH" != '{"status":"ok"}' ]; then
    for f in web-start.log web.log; do sudo tail -n 20 "$DEST/logs/$f" 2> /dev/null || true; done
    fail "no responde (arriba, su registro)" "it does not answer (its log is above)"
fi
ws() { curl -sk --http1.1 -o /dev/null -w '%{http_code}' --max-time 2 -H 'Connection: Upgrade' -H 'Upgrade: websocket' -H 'Sec-WebSocket-Version: 13' \
    -H 'Sec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==' -H "Origin: $URL" $URL/ws || true; }
for _ in $(seq 1 15); do CODE="$(ws)"; [ "$CODE" = 101 ] && break; sleep 1; done
curl -sk -o /dev/null -H 'Content-Type: application/json' -d '{"action":"state"}' $URL/api.php || true      # (the setup code made)
echo
say "MuDeskClient está instalado: abre $URL/ (el navegador avisa una vez del certificado)" "MuDeskClient is installed: open $URL/ (the browser warns once about the certificate)"
[ -z "$NAME" ] || say "Desde otros equipos de tu red: https://$NAME.local:8443/" "From other computers on your network: https://$NAME.local:8443/"
if sudo test -f "$DEST/app/data/setup-code.php"; then
    say "Código de instalación: $(sudo sed -n 2p "$DEST/app/data/setup-code.php")" "Setup code: $(sudo sed -n 2p "$DEST/app/data/setup-code.php")"
fi
if [ "$CODE" = 101 ]; then say "El servicio WebSocket funciona." "The WebSocket service works."
else say "El servicio WebSocket no responde (todo va por HTTP): mira $DEST/logs/ws.log" "The WebSocket service does not answer (everything goes over HTTP): see $DEST/logs/ws.log"; fi
if /usr/libexec/ApplicationFirewall/socketfilterfw --getglobalstate 2> /dev/null | grep -c 'enabled' > /dev/null; then
    say "El firewall del Mac está activado: para entrar desde otros equipos, añade $PREFIX/opt/httpd/bin/httpd en Ajustes del Sistema → Red → Firewall → Opciones." \
        "The Mac's firewall is on: to open it from other computers, add $PREFIX/opt/httpd/bin/httpd in System Settings → Network → Firewall → Options."
fi
