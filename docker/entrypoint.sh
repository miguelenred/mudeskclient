#!/bin/sh
# MuDeskClient - https://miguelenred.es/mudeskclient - Apache License 2.0
# The certificate for HTTPS: cert.pem and key.pem mounted in /etc/mudesk/tls, or a self-signed one made now (for
# MUDESK_HOSTNAME, localhost by default; the browser warns once), with a minimal OpenSSL configuration of its own (the image
# may have none). A new data volume belongs to root: given to Apache's user.
set -e
if [ ! -f /etc/mudesk/tls/cert.pem ] || [ ! -f /etc/mudesk/tls/key.pem ]; then
    # (the name also as subjectAltName: browsers check that one; the folder is a volume, so the certificate stays with updates)
    trap 'rm -f /tmp/mudesk-openssl.cnf' EXIT          # (also when making it fails: set -e ends the script before the rm)
    printf '[req]\ndistinguished_name = dn\n[dn]\n[san]\nsubjectAltName = DNS:%s\n' "$(printf '%s' "${MUDESK_HOSTNAME:-localhost}" | tr -cd 'A-Za-z0-9.-')" > /tmp/mudesk-openssl.cnf
    php -r '$o = ["config" => "/tmp/mudesk-openssl.cnf", "private_key_bits" => 2048, "private_key_type" => OPENSSL_KEYTYPE_RSA, "digest_alg" => "sha256"];
        $k = openssl_pkey_new($o);
        $n = substr(getenv("MUDESK_HOSTNAME") ?: "localhost", 0, 64);
        $r = openssl_csr_new(["commonName" => $n], $k, $o);
        $c = $r ? openssl_csr_sign($r, null, $k, 3650, $o + ["x509_extensions" => "san"]) : false;
        if (!$c || !openssl_x509_export_to_file($c, "/etc/mudesk/tls/cert.pem") || !openssl_pkey_export_to_file($k, "/etc/mudesk/tls/key.pem", null, $o)) {
            fwrite(STDERR, "MuDeskClient: the certificate could not be made\n"); exit(1);
        }'
    rm -f /tmp/mudesk-openssl.cnf
    trap - EXIT
    chmod 600 /etc/mudesk/tls/key.pem
    echo "MuDeskClient: self-signed certificate made for ${MUDESK_HOSTNAME:-localhost}"
fi
# the key readable by root alone (Apache reads it before it becomes www-data): one mounted readable by others, as files often
# come, could be read by the sessions' PHP too. One on a mount that cannot be changed (read only): said so
if [ -n "$(find -L /etc/mudesk/tls/key.pem \( ! -user root -o -perm /077 \) 2> /dev/null)" ]; then
    { chown root:root /etc/mudesk/tls/key.pem && chmod 600 /etc/mudesk/tls/key.pem; } 2> /dev/null \
        || echo "MuDeskClient: /etc/mudesk/tls/key.pem can be read by others and could not be changed (a read-only mount?): give it to root, mode 600"
fi
chown -R www-data:www-data /var/www/mudesk/data
# Apache processes at once (docker/apache.conf): a whole number from 10 to 20000, else 256
case "${MUDESK_WORKERS:-}" in
    ''|*[!0-9]*) MUDESK_WORKERS=256 ;;
esac
if [ "${#MUDESK_WORKERS}" -gt 5 ] || [ "$MUDESK_WORKERS" -lt 10 ] || [ "$MUDESK_WORKERS" -gt 20000 ]; then
    echo "MuDeskClient: MUDESK_WORKERS must be from 10 to 20000; 256 taken"
    MUDESK_WORKERS=256
fi
export MUDESK_WORKERS
echo "MuDeskClient: up to $MUDESK_WORKERS Apache processes at once"
# a request's body at Debian's pace (docker/apache.conf), unless the gateway's older transport (clients before Windows 10:
# a body that lasts the whole session) is turned on, which takes that limit away from the whole site
case "${MUDESK_GATEWAY_OLDER_TRANSPORT:-}" in
    1|true|yes)
        case "${1:-}" in
            apache2-foreground|-*) set -- "$@" -D MUDESK_OLDER_TRANSPORT ;;   # (another command: run as it is, below)
        esac
        echo "MuDeskClient: the gateway's older transport on: request bodies at any pace on the whole site" ;;
esac
set +e                                                  # (from here on, a command that fails is handled where it matters)
# the optional WebSocket service (tools/ws-server.php), as Apache's user, behind Apache (docker/apache.conf, /ws): started
# again when it ends otherwise; config.php's websocket => false (at its start or while it runs) ends it with 0, for good.
# Its PHP is this loop's own child (setpriv starts nothing in between), told to stop when the loop is (TERM: see below).
# Before, runuser stood in between, and nothing told the service when the container stopped: its sessions were ended with
# no end audited
(
    trap 'STOP=1; [ -n "$PID" ] && kill -TERM "$PID" 2> /dev/null' TERM
    STOP=0 PID='' CODE=1
    while :; do
        setpriv --reuid=www-data --regid=www-data --init-groups php /var/www/mudesk/tools/ws-server.php &
        PID=$!
        [ "$STOP" -eq 1 ] && kill -TERM "$PID" 2> /dev/null   # (told while it was being started)
        # (a signal cuts wait short: waited for again while it runs)
        until wait "$PID"; CODE=$?; [ "$CODE" -le 128 ] || ! kill -0 "$PID" 2> /dev/null; do :; done
        PID=''
        if [ "$CODE" -eq 0 ] || [ "$STOP" -eq 1 ]; then
            break
        fi
        sleep 5
    done
) &
WS=$!
if [ -f /var/www/mudesk/data/setup-code.php ]; then
    echo "MuDeskClient: first run; the setup code is the second line of /var/www/mudesk/data/setup-code.php"
fi
# Apache, as the image runs it (another command given: run as it is, as before). Stopped (docker stop: TERM, see the
# Dockerfile's STOPSIGNAL), the WebSocket service first, whose sessions then end in order (audited, their files removed;
# 30 s at most), then Apache as its image stops it (graceful: the requests under way may end). Before, Apache alone was
# told (it was this process), and the service ended with the container
case "${1:-}" in
    apache2-foreground|-*) ;;
    *) exec docker-php-entrypoint "$@" ;;
esac
docker-php-entrypoint "$@" &
APACHE=$!
STOP=0
trap 'STOP=1' TERM INT
until wait "$APACHE"; CODE=$?; [ "$STOP" -eq 1 ] || ! kill -0 "$APACHE" 2> /dev/null; do :; done
if [ "$STOP" -eq 1 ]; then
    kill -TERM "$WS" 2> /dev/null
    until wait "$WS"; ! kill -0 "$WS" 2> /dev/null; do :; done
    kill -WINCH "$APACHE" 2> /dev/null
    until wait "$APACHE"; CODE=$?; ! kill -0 "$APACHE" 2> /dev/null; do :; done
fi
exit "$CODE"
