# WebSocket: why to turn it on, and how

[Español](es/WEBSOCKET.md)

MuDeskClient brings an optional WebSocket service of its own for Linux servers. With it, each session's stream and its keyboard and mouse go over one open connection instead of HTTP requests. The page tries it when it opens and uses it only when it answers; otherwise everything goes over HTTP as always, with the same functions. This manual explains why it is worth turning on and how to do it for each place MuDeskClient can be installed. The technical reference is in [HOSTING](HOSTING.md#websocket-optional).

## Why I recommend turning it on

- **Keyboard and mouse arrive sooner.** Over HTTP, each batch of keys or mouse moves is a request: its headers, a PHP started with its checks, and the wait for the answer. Over WebSocket they go on the connection already open, in order, with none of that. It shows most when typing fast and over distant connections.
- **More sessions fit on the same server.** Over HTTP, while typing or moving the mouse, each session adds up to four requests at a time to the one of its picture, and each takes a PHP process of the web server. Over WebSocket, the session holds its connection (with Apache, the process that passes it on) and its own PHP process, and nothing more while typing: the web server's PHP processes (such as PHP-FPM's `pm.max_children`) no longer limit sessions.
- **Less CPU and less traffic** for each key and each move: a few bytes instead of a request's headers and a PHP start.
- **Request time limits do not cut long sessions:** the session is not a request of the web server, so limits such as PHP-FPM's `request_terminate_timeout` do not apply to it.
- **The end of a session is noticed at once** when the browser leaves (its connection closes), without waiting for the next write.
- **What does not change:** the picture comes the same (the same functions and the same pictures a second); guests, files and recordings still go over HTTP.
- **Security:** the service listens on `127.0.0.1` only (no port is opened to the outside), takes connections only from the site's own pages (their `Origin`; any other gets a 403) and starts a session only for a browser with a valid web session. It takes 240 connections at once, 60 of them from one address; past that, those sessions go over HTTP.

## Which case is yours

| Where MuDeskClient is installed | WebSocket | What to do |
|---|---|---|
| The Docker image, the Kubernetes chart, the Proxmox VE container or `deploy/lxc/install.sh` | Already on | Nothing; only check the proxy in front of it, if you have one ([section 5](#5-a-proxy-in-front)) |
| A Linux server of your own in your network, or a VPS with root access | Turned on by hand | [Section 2](#2-your-own-server-or-a-vps-with-root-access) |
| A managed server (your provider runs it) | Turned on by the provider | [Section 3](#3-a-managed-server) |
| A shared hosting, or Windows (XAMPP, IIS) | Not available | Nothing: everything works over HTTP ([section 4](#4-shared-hosting-and-windows)) |

## 1. Docker, Kubernetes, Proxmox VE and `install.sh`: already on

- **Docker:** the image starts the service next to Apache and starts it again when it stops; Apache passes `/ws` to it.
- **Kubernetes (Helm):** the same container; the chart's ingress-nginx passes WebSockets on as they come.
- **Proxmox VE and `deploy/lxc/install.sh`** (on any Debian 12 or later or Ubuntu 22.04 or later): the script installs it as the systemd service `mudesk-ws`, as Apache's user, and restarts it on every update.

On a new VPS used only for MuDeskClient, the simplest way is `install.sh`: it installs Apache, PHP, HTTPS and the WebSocket service at once (see the [installation manual](INSTALL.md#14-option-f-proxmox-ve-an-lxc-container)). Do not use it on a server that already has other websites: it turns off Apache's default site and puts its own.

## 2. Your own server or a VPS with root access

For a Debian or Ubuntu server where MuDeskClient already works over HTTP (for example, installed as [option C of the installation manual](INSTALL.md#5-option-c-on-a-linux-computer-ubuntu-or-debian) says). The examples use that option's folder, `/var/www/html/mudesk`; change it to yours.

### 2.1 Check PHP's command line

The service uses PHP's command line, which must be **the same version** the website uses (shown in *Administration → Status → Server*, the PHP row):

```bash
php -v
php -m | grep -E '^(pcntl|posix)$'
```

If there is no `php`, install it with `sudo apt install php-cli`. If the second command shows `pcntl` and `posix` (Debian and Ubuntu have them), each session is a copy of the service and takes 5 to 8 MB less. If you changed settings in the website's `php.ini` (for example `memory_limit`), change them in the command line's too (`php --ini` says which file it is).

### 2.2 Find the user PHP runs as

The service must run as the same user as PHP on the website, because it reads and writes the same `data` folder. That user owns the folder:

```bash
stat -c %U /var/www/html/mudesk/data
```

With Apache and `mod_php` on Debian or Ubuntu it is `www-data`. With PHP-FPM it is its pool's `user`.

### 2.3 Create the service

```bash
sudo nano /etc/systemd/system/mudesk-ws.service
```

Paste this (change the path and, if it is not `www-data`, the user):

```ini
[Unit]
Description=MuDeskClient WebSocket service
After=network.target apache2.service
JoinsNamespaceOf=apache2.service

[Service]
User=www-data
Group=www-data
ExecStart=/usr/bin/php /var/www/html/mudesk/tools/ws-server.php
Restart=on-failure
RestartSec=5
KillMode=mixed
TimeoutStopSec=30
SuccessExitStatus=143
PrivateTmp=true
NoNewPrivileges=true

[Install]
WantedBy=multi-user.target
```

With Nginx and PHP-FPM instead of Apache: change `apache2.service` to PHP-FPM's service (for example `php8.3-fpm.service`) if `systemctl show -p PrivateTmp php8.3-fpm` says `PrivateTmp=yes`; if it says `no`, remove the `JoinsNamespaceOf` and `PrivateTmp` lines. Save (Ctrl+O, Enter), exit (Ctrl+X) and start it:

```bash
sudo systemctl daemon-reload
sudo systemctl enable --now mudesk-ws
systemctl status mudesk-ws
```

It must say `active (running)`, and `journalctl -u mudesk-ws` must show `MuDeskClient WebSocket: listening on 127.0.0.1:8091`.

### 2.4 Pass `/ws` on from the web server

The path is **the address of MuDeskClient's page followed by `ws`**: look at the browser's address bar. If it is `https://server/mudesk/`, the path is `/mudesk/ws`; if MuDeskClient is the site's root (`https://server/`), it is `/ws`.

**Apache:** turn on the modules and add the block inside the site's `<VirtualHost *:443>` (in option C, `/etc/apache2/sites-available/default-ssl.conf`):

```bash
sudo a2enmod proxy proxy_http proxy_wstunnel headers
```

```apache
<Location /mudesk/ws>
    ProxyPass ws://127.0.0.1:8091/ws
    ProxyPreserveHost On
    RequestHeader set X-Forwarded-Proto https
</Location>
```

```bash
sudo apachectl configtest && sudo systemctl reload apache2
```

**Nginx:** add this inside the HTTPS `server` block (with your page's path) and reload with `sudo nginx -t && sudo systemctl reload nginx`:

```nginx
location = /mudesk/ws {
    proxy_pass http://127.0.0.1:8091;
    proxy_http_version 1.1;
    proxy_set_header Upgrade $http_upgrade;
    proxy_set_header Connection "upgrade";
    proxy_set_header Host $http_host;
    proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
    proxy_set_header X-Forwarded-Proto $scheme;
    proxy_read_timeout 24h;
    proxy_send_timeout 24h;
}
```

No port has to be opened in the firewall: the service listens on `127.0.0.1` only, and the browser comes in through the same HTTPS as always.

### 2.5 Check that it works

From any computer, with your page's address in both places (`-k` accepts a self-signed certificate; on Windows, type `curl.exe` in PowerShell):

```bash
curl -k -i --http1.1 --max-time 3 -H "Connection: Upgrade" -H "Upgrade: websocket" -H "Sec-WebSocket-Version: 13" -H "Sec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==" -H "Origin: https://server" https://server/mudesk/ws
```

The first line must be `HTTP/1.1 101 Switching Protocols` (if not, see [section 7](#7-common-problems)). Then, in the browser: open a new session and look at the quality indicator of its toolbar (`fps · ms · KB/s`). With WebSocket the latency shows as **“– ms”** (a dash: the input gets no answers to time); over HTTP it shows a number. The browser's tools say so too (F12 → *Network*, filter **WS**: a connection to `ws` with status 101).

## 3. A managed server

If your provider runs the server and you have no root access, the service and the proxy rule have to be set up by them. You can send them this, with your paths:

> I need a permanent service for my MuDeskClient application:
> 1. Run `php /PATH/tools/ws-server.php` as a service (systemd or similar), started again when it fails, as the same system user and with the same PHP version my site uses. It listens on 127.0.0.1:8091 only.
> 2. Pass the WebSocket connections of `https://MY-SITE/PAGE-PATH/ws` on to `127.0.0.1:8091` (Apache: `mod_proxy_wstunnel` with `ProxyPass ws://127.0.0.1:8091/ws`; Nginx: `proxy_pass` with the `Upgrade` and `Connection` headers), keeping the `Host` header, adding `X-Forwarded-For` and `X-Forwarded-Proto: https`, with timeouts of hours.
> 3. No port has to be opened: everything goes through the site's HTTPS. The full instructions are in docs/WEBSOCKET.md.

On control panels each PHP version has its own executable, and PHP usually runs as your subscription's user, not `www-data`: the provider knows which. In Plesk, the Nginx rule of [section 2.4](#24-pass-ws-on-from-the-web-server) can go in the domain's *Apache & nginx Settings → Additional nginx directives*, but the service still needs the provider. If the provider allows no permanent processes, MuDeskClient keeps working the same over HTTP.

## 4. Shared hosting and Windows

- **Shared hosting:** it allows no permanent services or proxy rules, so it cannot be turned on. It is not needed: everything works over HTTP. If the processes at once fall short, see *Processes and limits* in [HOSTING](HOSTING.md#processes-and-limits).
- **Windows (XAMPP, IIS):** the service is for Linux; MuDeskClient works over HTTP.

## 5. A proxy in front

If there is another proxy in front of MuDeskClient (a CDN, the reverse proxy of a NAS or a router, a load balancer), it must also pass WebSockets on at the `ws` path (the `Upgrade` and `Connection` headers) and allow connections of hours. If it does not, the page does not say so: it simply uses HTTP. Check it with the `curl` of [section 2.5](#25-check-that-it-works) against the public address. That proxy must be in `trusted_proxies` of `config.php`, as over HTTP (see *Reverse proxy / CDN* in [HOSTING](HOSTING.md#web-server-notes)).

## 6. Updating, restarting or turning it off

- **After updating MuDeskClient**, restart the service (`sudo systemctl restart mudesk-ws`), best when nobody is connected: stopping the service ends its open sessions as if their browser left, and the page connects again by itself over HTTP after a pause. Without a restart it works the same, but each session starts a new PHP and takes somewhat more memory. `install.sh` restarts it by itself; with Docker, the new container already brings it.
- **To turn it off**, set `'websocket' => false` in `config.php`: the page stops trying it and the service ends at once. With systemd, also `sudo systemctl disable --now mudesk-ws`.
- **Another port:** if 8091 is taken, change it in `websocket_listen` of `config.php` (for example `'127.0.0.1:8092'`) and in the proxy rule, and restart the service.

## 7. Common problems

| What happens | Why | Fix |
|---|---|---|
| `curl` gives `404` or the home page | The proxy rule is missing, or its path is not the page's | Check the path of [section 2.4](#24-pass-ws-on-from-the-web-server) and reload the web server |
| `curl` gives `403` | The `Host` does not arrive unchanged (`ProxyPreserveHost On` or `Host $http_host` missing), `X-Forwarded-Proto: https` is missing, or the `Origin` is not the page's address | Check the lines of the proxy block and the `Origin` of the `curl` |
| `curl` gives `502` or `503` | The service is not running | `systemctl status mudesk-ws` and `journalctl -u mudesk-ws` |
| The log says `cannot listen on 127.0.0.1:8091` | Another program uses that port | Another port in `websocket_listen` and in the proxy rule ([section 6](#6-updating-restarting-or-turning-it-off)) |
| Permission errors in `data` | The service runs as another user | The user of [section 2.2](#22-find-the-user-php-runs-as) in `User=` and `Group=` |
| Sessions are cut after a few minutes | A proxy timeout | Timeouts of hours (`proxy_read_timeout`, the proxy in front); the service sends a keep-alive every 2 s, which resets most idle timers |
| `curl` against the server gives 101, but sessions go over HTTP | A proxy in front does not pass WebSockets on (repeat the `curl` against the public address), or there are more than 60 connections from one address | [Section 5](#5-a-proxy-in-front); above 60, that address's sessions go over HTTP |
