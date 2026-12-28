# WebSocket: why to turn it on, and how

[Español](es/WEBSOCKET.md) · [miguelenred.es/mudeskclient](https://miguelenred.es/mudeskclient)

MuDeskClient brings an optional WebSocket service of its own for Linux, Windows and macOS servers. With it, each session's stream and its keyboard and mouse go over one open connection instead of HTTP requests. The page tries it when it opens and uses it only when it answers; otherwise everything goes over HTTP as always, with the same functions. This manual explains why it is worth turning on and how to do it for each place MuDeskClient can be installed. The technical reference is in [HOSTING](HOSTING.md#websocket-optional).

## Why I recommend turning it on

- **Keyboard and mouse arrive sooner.** Over HTTP, each batch of keys or mouse moves is a request: its headers, a PHP started with its checks, and the wait for the answer. Over WebSocket they go on the connection already open, in order, with none of that. It shows most when typing fast and over distant connections.
- **More sessions fit on the same server.** Over HTTP, while typing or moving the mouse, each session adds up to four requests at a time to the one of its picture, and each takes a PHP process of the web server. Over WebSocket, the session holds its connection (with Apache, the process that passes it on) and its own PHP process, and nothing more while typing: the web server's PHP processes (such as PHP-FPM's `pm.max_children` or IIS's FastCGI instances) no longer limit sessions.
- **Less CPU and less traffic** for each key and each move: a few bytes instead of a request's headers and a PHP start.
- **Nothing in between once the session runs:** the service hands the browser's connection to the session's own PHP (on Linux, its copy of the service; on Windows, with PHP's `sockets` extension, the connection duplicated for it: the service's program still passes its bytes on, unread), which then reads the browser's messages and sends its frames itself. Up to 1.4.0, every frame and every key went through the service's process too (a read, a copy and a write, each time the system woke it). The checks stay the same: the browser's frames are checked as the service checks them, its input token once, and a browser that takes nothing of what waits for it for a while is taken as gone.
- **Request time limits do not cut long sessions:** the session is not a request of the web server, so limits such as PHP-FPM's `request_terminate_timeout` do not apply to it.
- **The end of a session is noticed at once** when the browser leaves (its connection closes), without waiting for the next write.
- **What does not change:** the picture comes the same (the same functions and the same pictures a second); guests, the *Shared folder* and playing recordings still go over HTTP.
- **Security:** the service listens on `127.0.0.1` only (no port is opened to the outside, save the gateway for Remote Desktop Connection's [with OpenLiteSpeed or LiteSpeed Enterprise](#the-gateway-with-openlitespeed-or-litespeed-enterprise), or with `gateway_tls`), takes connections only from the site's own pages (their `Origin`; any other gets a 403) and starts a session only for a browser with a valid web session. On Linux and Windows it has no number of connections of its own: it takes them while the server has memory for them ([section 2.3](#23-create-the-service), [section 4](#4-windows-iis-or-xampp)), 60 of them from one address in each of its processes (each counts its own: once it runs several, one address can have more); past that, those sessions go over HTTP. On Windows it runs as an account of its own, which may change only the `data` folder. It trusts what reaches its port from this computer (the web server gives it the browser's address): run it on a server where only its administrators sign in (see *Known limits* in [SECURITY](../SECURITY.md)).

## Which case is yours

| Where MuDeskClient is installed | WebSocket | What to do |
|---|---|---|
| The Docker image, the Kubernetes chart, the Proxmox VE container or `deploy/lxc/install.sh` | Already on | Nothing; only check the proxy in front of it, if you have one ([section 6](#6-a-proxy-in-front)) |
| A Linux server of your own in your network, or a VPS with root access | Turned on by hand | [Section 2](#2-a-linux-server-of-your-own-or-a-vps-with-root-access) |
| A managed server (your provider runs it) | Turned on by the provider | [Section 3](#3-a-managed-server) |
| A Windows server or computer with IIS or XAMPP | Turned on with a double click | [Section 4](#4-windows-iis-or-xampp): open `tools\windows\INSTALL.cmd` |
| A shared hosting | Not available | Nothing: everything works over HTTP ([section 5](#5-shared-hosting)) |
| A Mac | Already on with `deploy/macos/install.sh` or the Docker image | Nothing else ([section 9](#9-macos): how to install it) |

### By web server

If you already know which web server you have, here is what it needs. It is the same in all of them: the service running, and a rule that passes it the page's `ws` path.

| Web server | Where it is set | The rule | The gateway for Remote Desktop Connection | Tested |
|---|---|---|---|---|
| **Apache** on Linux | The site's `<VirtualHost *:443>` | [Apache](#apache) | [A second block](#the-gateway-for-remote-desktop-connection) in the same place | Apache 2.4.58 |
| **XAMPP's Apache** on Windows | `INSTALL.cmd` does it by itself; by hand, `httpd.conf` | [Section 4](#4-windows-iis-or-xampp), [4.3 by hand](#43-xampp-pass-ws-on-to-the-service) | By hand, [in `httpd.conf`](#43-xampp-pass-ws-on-to-the-service) | XAMPP's Apache 2.4; the gateway, XAMPP 8.2.12 (Apache 2.4.58) |
| **Nginx** | The site's HTTPS `server` block | [Nginx](#nginx) | [A second `location`](#the-gateway-for-remote-desktop-connection) in the same place | nginx 1.24 with PHP-FPM 8.3 |
| **IIS** | `INSTALL.cmd` does it by itself; by hand, PowerShell | [Section 4](#4-windows-iis-or-xampp), [4.2 by hand](#42-iis-pass-ws-on-to-the-service) | By hand, [a rule on the site](#42-iis-pass-ws-on-to-the-service) | IIS 10 (Windows Server 2022) |
| **OpenLiteSpeed** | Its WebAdmin console or `vhconf.conf` | [OpenLiteSpeed](#openlitespeed) | [The service itself, on a port it opens (8443)](#the-gateway-with-openlitespeed-or-litespeed-enterprise) | OpenLiteSpeed 1.9.5 |
| **LiteSpeed Enterprise** | The Apache virtual host it reads | [LiteSpeed Enterprise](#litespeed-enterprise) | [The service itself, on a port it opens (8443)](#the-gateway-with-openlitespeed-or-litespeed-enterprise) | LiteSpeed Enterprise 6.3.8 |

*Tested*: a session in the browser through the service (every screen update over it, none over HTTP) and, through the gateway, Remote Desktop Connection of Windows Server 2022 (its WebSocket transport) and of Windows 8.1 (the older one, as Windows Server 2012 R2's) up to the remote computer's sign-in screen. The gateway is only needed if you turn it on ([RD-GATEWAY](RD-GATEWAY.md)), and its path is its own.

## Ports and firewall

**The WebSocket needs nothing new in the firewall.** The browser comes in through the page's own HTTPS, which already had to be let in without it. The only exception is port 8443 of the gateway for Remote Desktop Connection, and only with OpenLiteSpeed, LiteSpeed Enterprise or `gateway_tls`.

| Port | From where to where | Open it? |
|---|---|---|
| TCP 443, or the page's (8443 with `compose.yaml` and with the Mac's installer) | From the browser to the web server | Yes, incoming: the same as without WebSocket |
| TCP 8091 (`websocket_listen`) | From the web server to the service, inside the same computer (`127.0.0.1`) | **No, never to the outside** |
| Ports taken at random on `127.0.0.1` | Between the service and its own processes, inside the same computer | No |
| TCP 443, the page's | From Remote Desktop Connection to the gateway, with Apache, Nginx, IIS or XAMPP | The same one, nothing more |
| TCP 8443 (`gateway_tls`) | From Remote Desktop Connection to the service, only with OpenLiteSpeed, LiteSpeed Enterprise or `gateway_tls`, and only with the gateway turned on | Yes, incoming |
| TCP 3389, or each computer's | From the server to the remote computers | Outgoing, the same as without WebSocket; never open to the whole Internet ([installation manual](INSTALL.md#7-firewalls-that-must-let-it-through)) |

Neither the WebSocket nor the gateway uses UDP. The web server and the service go on the same computer: the service takes the browser's address and its HTTPS only from a web server of its own computer, and refuses (403) the HTTPS pages passed on by another one, whose sessions then go over HTTP.

| Where MuDeskClient is installed | Is the firewall to be touched? | What to do |
|---|---|---|
| The Docker image or `compose.yaml` | Only for the port you publish | `compose.yaml` publishes 8443 (the container's 443); 8091 stays inside the container. Docker lets published ports in by itself, [without going through `ufw`'s rules](https://docs.docker.com/engine/network/packet-filtering-firewalls/) |
| The Kubernetes chart | Only for the service's or the Ingress's port (443) | Nothing for the WebSocket: 8091 stays inside the pod |
| The Proxmox VE container or `deploy/lxc/install.sh` | Only for 443, if there is a firewall | The script changes no firewall. Port 80 too, if you want `http://` addresses to be sent to HTTPS |
| A Linux server of your own, or a VPS | Only for 443 | The commands below; on a VPS, also in the firewall of your provider's panel. From the Internet to a network of your own, also in its router |
| A managed server | No | If something is missing, your provider does it |
| Windows with IIS or XAMPP | Only for 443 | `INSTALL.cmd` changes no firewall. XAMPP: if Windows asks when Apache starts, allow it on **private networks**. IIS: see that Windows' firewall lets the site's HTTPS port in |
| A shared hosting | No | There is no WebSocket: everything goes over HTTPS as always |
| A Mac | Only if its firewall is on | Add Apache (`httpd`) in *System Settings → Network → Firewall → Options*, as the installer says with its path |

On Linux, with the firewall your distribution brings:

```bash
# Debian and Ubuntu
sudo ufw allow 443/tcp
# AlmaLinux, Rocky Linux and Red Hat
sudo firewall-cmd --permanent --add-service=https && sudo firewall-cmd --reload
```

And **only** for the gateway for Remote Desktop Connection with OpenLiteSpeed, LiteSpeed Enterprise or `gateway_tls`:

```bash
# Debian and Ubuntu
sudo ufw allow 8443/tcp
# AlmaLinux, Rocky Linux and Red Hat
sudo firewall-cmd --permanent --add-port=8443/tcp && sudo firewall-cmd --reload
```

**Is it the firewall?**

- The page does not open from another computer, and it does on the server itself: yes, port 443 (or the page's).
- The page opens, but the WebSocket does not answer (the lightning bolt crossed out): **no**. It is the service or the web server's rule: [section 2.5](#25-check-that-it-works) and [section 8](#8-common-problems).
- The page opens, but Remote Desktop Connection does not reach the gateway at port 8443: yes, that port.

On AlmaLinux, Rocky Linux and Red Hat, **SELinux** can look like a firewall: as it comes, it may keep the web server from connecting to port 8091 and to the remote computers. According to [Red Hat's documentation](https://docs.redhat.com/en/documentation/red_hat_enterprise_linux/7/html/selinux_users_and_administrators_guide/sect-managing_confined_services-the_apache_http_server-booleans), `sudo setsebool -P httpd_can_network_connect on` allows it. MuDeskClient has not been tested with SELinux.

## 1. Docker, Kubernetes, Proxmox VE and `install.sh`: already on

- **Docker:** the image starts the service next to Apache and starts it again when it stops; Apache passes `/ws` to it.
- **Kubernetes (Helm):** the same container; the chart's ingress-nginx passes WebSockets on as they come.
- **Proxmox VE and `deploy/lxc/install.sh`** (on any Debian 12 or later or Ubuntu 22.04 or later): the script installs it as the systemd service `mudesk-ws`, as Apache's user, and restarts it on every update.

On a new VPS used only for MuDeskClient, the simplest way is `install.sh`: it installs Apache, PHP, HTTPS and the WebSocket service at once (see the [installation manual](INSTALL.md#14-option-f-proxmox-ve-an-lxc-container)). Do not use it on a server that already has other websites: it turns off Apache's default site and puts its own.

## 2. A Linux server of your own or a VPS with root access

For a Debian or Ubuntu server where MuDeskClient already works over HTTP (for example, installed as [option C of the installation manual](INSTALL.md#5-option-c-on-a-linux-computer-ubuntu-or-debian) says). The examples use that option's folder, `/var/www/html/mudesk`; change it to yours.

### 2.1 Check PHP's command line

The service uses PHP's command line, which must be **the same version** the website uses (shown in *Administration → Status → Server*, the PHP row):

```bash
php -v
php -m | grep -E '^(pcntl|posix)$'
```

If there is no `php`, install it with `sudo apt install php-cli`. If the second command shows `pcntl` and `posix` (Debian and Ubuntu have them), each session is a copy of the service and takes 5 to 8 MB less; without them, the service is also a single process, of 240 connections at most. If you changed settings in the website's `php.ini` (for example `memory_limit`), change them in the command line's too (`php --ini` says which file it is).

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
TimeoutStopSec=40
SuccessExitStatus=143
PrivateTmp=true
NoNewPrivileges=true
LimitCORE=0
ProtectSystem=full
PrivateDevices=true
ProtectKernelTunables=true
ProtectKernelModules=true
ProtectControlGroups=true
RestrictSUIDSGID=true
RestrictNamespaces=true
LockPersonality=true
RestrictRealtime=true
CapabilityBoundingSet=

[Install]
WantedBy=multi-user.target
```

`LimitCORE=0` keeps it from leaving core files (a process's memory holds the users' cookies, passwords and screens); the lines after it keep it from changing the system's files and from devices, the kernel's settings and privileges. In a container that cannot give those (an LXC one without nesting) the service does not start: remove the lines after `LimitCORE=0`.

With Nginx and PHP-FPM instead of Apache: change `apache2.service` to PHP-FPM's service (for example `php8.3-fpm.service`) if `systemctl show -p PrivateTmp php8.3-fpm` says `PrivateTmp=yes`; if it says `no`, remove the `JoinsNamespaceOf` and `PrivateTmp` lines. Save (Ctrl+O, Enter), exit (Ctrl+X) and start it:

```bash
sudo systemctl daemon-reload
sudo systemctl enable --now mudesk-ws
systemctl status mudesk-ws
```

It must say `active (running)`, and `journalctl -u mudesk-ws` must show `MuDeskClient WebSocket: listening on 127.0.0.1:8091`.

It has no number of connections of its own. Each of its processes takes 240 (what one wait of the system sees), and once each has 60 it starts another on the same port (64 processes at most), so that each one's loop stays short and the work spreads over the processors (one that had none for five minutes stops). While the server, or its container's or service's memory limit, has less than 64 MB (or 2 % of it, the larger) available, new connections are refused as busy and those pages work over HTTP, instead of starting sessions the system would have to end processes to make room for.

### 2.4 Pass `/ws` on from the web server

The path is **the address of MuDeskClient's page followed by `ws`**: look at the browser's address bar. If it is `https://server/mudesk/`, the path is `/mudesk/ws`; if MuDeskClient is the site's root (`https://server/`), it is `/ws`.

Find your web server, add its rule and check it ([section 2.5](#25-check-that-it-works)). No port has to be opened in the firewall: the service listens on `127.0.0.1` only, and the browser comes in through the same HTTPS as always ([Ports and firewall](#ports-and-firewall)).

#### Apache

1. Turn on the modules:

```bash
sudo a2enmod proxy proxy_http proxy_wstunnel headers
```

2. Add this block inside the site's `<VirtualHost *:443>` (in option C, `/etc/apache2/sites-available/default-ssl.conf`), with your page's path:

```apache
<Location /mudesk/ws>
    ProxyPass ws://127.0.0.1:8091/ws retry=0
    ProxyPreserveHost On
    RequestHeader set X-Forwarded-Proto https
</Location>
```

3. Check the configuration and reload Apache:

```bash
sudo apachectl configtest && sudo systemctl reload apache2
```

`retry=0`: the service is tried again at once when it has been restarted (without it, Apache answers 503 for up to a minute after a browser found it stopped).

#### Nginx

1. Add this inside the site's HTTPS `server` block (on Debian and Ubuntu, its file is in `/etc/nginx/sites-available/`), with your page's path: when the site serves the project's whole folder, the address ends in `/mudesk/public/` and the path is `/mudesk/public/ws`.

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

2. Check the configuration and reload Nginx:

```bash
sudo nginx -t && sudo systemctl reload nginx
```

The `Upgrade` and `Connection` headers make Nginx pass the WebSocket on, `Host $http_host` keeps the address the browser asked for (the service compares it with the page's) and the 24-hour times keep it from cutting a long session.

#### OpenLiteSpeed

1. The service runs as OpenLiteSpeed's user (`nobody` by default) with its PHP. In [section 2.3](#23-create-the-service), use this file instead of the one there (change the path and the `lsphp` version):

```ini
[Unit]
Description=MuDeskClient WebSocket service
After=network.target lshttpd.service

[Service]
User=nobody
Group=nogroup
ExecStart=/usr/local/lsws/lsphp83/bin/php /var/www/html/mudesk/tools/ws-server.php
Restart=on-failure
RestartSec=5
KillMode=mixed
TimeoutStopSec=40
SuccessExitStatus=143
NoNewPrivileges=true
LimitCORE=0
ProtectSystem=full
PrivateDevices=true
ProtectKernelTunables=true
ProtectKernelModules=true
ProtectControlGroups=true
RestrictSUIDSGID=true
RestrictNamespaces=true
LockPersonality=true
RestrictRealtime=true
CapabilityBoundingSet=

[Install]
WantedBy=multi-user.target
```

2. In its WebAdmin console (`https://server:7080`), *Virtual Hosts → your site → Web Socket Proxy → Add*: *URI* `/mudesk/ws` (with your page's path) and *Address* `127.0.0.1:8091`. Or the same in the virtual host's `vhconf.conf`:

```
websocket /mudesk/ws {
  address                 127.0.0.1:8091
}
```

3. Save and press *Graceful Restart* (or `sudo systemctl restart lshttpd`).

It passes the `Host`, the client's address and `https` on by itself. Leave *Server Configuration → General Settings → Use Client IP in Header* as it comes, or on *Trusted IP Only*; never on *Yes*: any browser could then say it comes from whatever address it likes, for every page of the server (see [HOSTING](HOSTING.md)). The gateway for Remote Desktop Connection goes on a port of its own: [how](#the-gateway-with-openlitespeed-or-litespeed-enterprise).

#### LiteSpeed Enterprise

It reads Apache's configuration, so the rule goes in the site's Apache virtual host, never in `.htaccess`:

```apache
ProxyPass /mudesk/ws ws://127.0.0.1:8091/ws
```

Tested with LiteSpeed Enterprise 6.3.8 reading Apache's configuration on Ubuntu: a session over the service (every screen update over it, still connected after eight minutes untouched), and the bundled `.htaccess` files leave only `public/` reachable, as in Apache. If `index.php` downloads instead of opening, LiteSpeed has no PHP for Apache's configuration yet: set it up as its documentation says first. On a server with cPanel (not tried: this is what [its documentation](https://docs.litespeedtech.com/lsws/cp/cpanel/websocket-proxy/) says; as root, with your cPanel user and your domain), that line goes in `/etc/apache2/conf.d/userdata/ssl/2_4/USER/DOMAIN/mudesk.conf`, and is applied with:

```bash
/scripts/buildhttpdconf && /usr/local/lsws/bin/lswsctrl restart
```

The service, as in [section 2.3](#23-create-the-service), as the user PHP runs as ([section 2.2](#22-find-the-user-php-runs-as); with cPanel, your account's) and with the command-line PHP of the same version as the web's. Check it with the `curl` of [section 2.5](#25-check-that-it-works): if it does not give 101, the sessions go on working over HTTP. The gateway for Remote Desktop Connection goes on a port of its own, as with OpenLiteSpeed: [how](#the-gateway-with-openlitespeed-or-litespeed-enterprise). On a shared hosting with LiteSpeed it cannot be done ([section 5](#5-shared-hosting)).

#### The gateway for Remote Desktop Connection

Only if you turn it on ([RD-GATEWAY](RD-GATEWAY.md)), and in Apache, Nginx or IIS (the one for IIS is in [section 4.2](#42-iis-pass-ws-on-to-the-service), XAMPP's in [4.3](#43-xampp-pass-ws-on-to-the-service); with OpenLiteSpeed or LiteSpeed Enterprise, [on a port of its own](#the-gateway-with-openlitespeed-or-litespeed-enterprise)). Its path is always `/remoteDesktopGateway/` **at the site's root**, whatever the page's path, because Remote Desktop clients ask for that one. A second block like the first, in Apache:

```apache
<Location /remoteDesktopGateway/>
    ProxyPass ws://127.0.0.1:8091/remoteDesktopGateway/ retry=0
    ProxyPreserveHost On
    RequestHeader set X-Forwarded-Proto https
    SetEnv proxy-prefetch-nonblocking 1
</Location>
```

In Nginx, the same `location` block as above with `location = /remoteDesktopGateway/ {` as its first line, and four more lines inside it: `proxy_buffering off;`, `proxy_request_buffering off;`, `client_max_body_size 0;` and `client_body_timeout 24h;` (Nginx ends a request body that sends nothing for 60 s by default: the older transport's, while the session is idle). The older transport of Windows 7 with RDP 8, Windows 8 and 8.1 sends its packets as the body of a request that does not end, and takes the gateway's as an answer that does not either: without those lines (and Apache's `SetEnv`, which needs `mod_env`, on by default) the web server holds them back. Both were tested with each transport, with Remote Desktop Connection of Windows Server 2022 and of Windows 8.1 up to the remote computer's sign-in screen: Apache 2.4.58 (on Linux, and XAMPP's on Windows) and nginx 1.24. In Apache, the older transport also needs, in the virtual host (not inside `<Location>`, where Apache does not take it): `RequestReadTimeout header=20-40,MinRate=500 body=0` and, on its own line, `Timeout 1200`: Debian's default ends after 10 s a request body slower than 500 bytes a second, as the older transport's is, and Apache's `Timeout` (300 s on Debian, 60 s by default elsewhere) one that sends nothing for that long, as that of a session nobody is typing in may for 15 minutes. The first line takes the limit away from every page of the site, not only the gateway's: a request body sent a byte at a time then holds an Apache process for as long as it goes on (`Timeout` ends only one that sends nothing), and a few hundred of them leave the site without processes. So add them only if clients older than Windows 10 use the gateway (Windows 10 and later, and FreeRDP, use the WebSocket transport, which does not need them), or give the gateway a virtual host of its own (another name or port) with those lines. The Docker image and `deploy/lxc/install.sh` keep Debian's values unless told otherwise: `MUDESK_GATEWAY_OLDER_TRANSPORT=1` (Docker, Compose; `olderTransport: true` in the Helm chart) or `install.sh --older-transport` (given again at each update).

##### The gateway with OpenLiteSpeed or LiteSpeed Enterprise

OpenLiteSpeed and LiteSpeed Enterprise refuse with a 400 the methods Remote Desktop clients use (`RDG_OUT_DATA`, `RDG_IN_DATA`), before any of their settings is looked at. So the WebSocket service (Linux) takes the gateway itself, over HTTPS on a port of its own, 8443, with the site's certificate, and LiteSpeed keeps the page; no other web server is needed. **The port opens by itself** once an administrator has opened the page by its `https://` address with the gateway turned on, and the .rdp files then give the page's name with that port. The service looks for the certificate of that name, and takes only one whose key is its own, in the copy these steps make, in OpenLiteSpeed's configuration, in Apache's (the one LiteSpeed Enterprise reads, also with cPanel) and in `/etc/letsencrypt/live`. One of a trusted authority goes first, and of the others, those in another user's folder last. When the site has one that cannot be read, or whose key cannot, no other that is not trusted is used instead, save the copy these steps make. The service knows that it is the site's by the site's name in its path, with or without `www.` (as certbot and cPanel put it), or, when only the key cannot be read, because a trusted authority gave it. One in a path without that name, or in another user's folder, it cannot tell from the other sites': a self-signed certificate of the site's name, perhaps another customer's of the server, may then be used if it can be read. *Administration → Settings* says under the gateway that the port is open and with which certificate (also when this server does not trust it), or why it cannot be. It does not open by itself with another web server, nor by a visit through a proxy (which does not close it either: who comes straight to the server still uses it), nor with `public_url` or `gateway_url` in `config.php` (the .rdp files give that address: a gateway behind another web server goes on as it was); it closes when the gateway is turned off, or with `'gateway_tls' => false` in `config.php`. What is left to do by hand is to let the service read the key (steps 1 to 4; none of them if *Settings* already says that the port is open) and to open the firewall (step 6):

1. The service must read the site's certificate and its key, which only root can read. A copy of both in one file, which only root and the service read (not the site's PHP), made again at each renewal. As root, a group for it and a script certbot runs after each renewal (the executable files of that folder, once for each certificate it renews, with `RENEWED_LINEAGE` set to its folder: [its documentation](https://eff-certbot.readthedocs.io/en/stable/using.html#renewing-certificates)):

```bash
sudo groupadd --system mudesk-gateway
sudo mkdir -p /etc/letsencrypt/renewal-hooks/deploy
sudo nano /etc/letsencrypt/renewal-hooks/deploy/mudesk-gateway.sh
```

2. Paste this, with your domain in its second line:

```sh
#!/bin/sh
[ "$RENEWED_LINEAGE" = /etc/letsencrypt/live/rdp.example.com ] || exit 0
set -e
umask 027
mkdir -p /etc/mudesk-gateway
cat "$RENEWED_LINEAGE/fullchain.pem" "$RENEWED_LINEAGE/privkey.pem" > /etc/mudesk-gateway/new.pem
chgrp -R mudesk-gateway /etc/mudesk-gateway
mv -f /etc/mudesk-gateway/new.pem /etc/mudesk-gateway/gateway.pem
```

3. Make it executable and run it once now, with your domain:

```bash
sudo chmod 755 /etc/letsencrypt/renewal-hooks/deploy/mudesk-gateway.sh
sudo RENEWED_LINEAGE=/etc/letsencrypt/live/rdp.example.com /etc/letsencrypt/renewal-hooks/deploy/mudesk-gateway.sh
```

4. In the service's file ([OpenLiteSpeed's](#openlitespeed), or [section 2.3](#23-create-the-service)'s with LiteSpeed Enterprise), under `[Service]`, these two lines instead of its `Group=` line, with the group that one had in the second (here OpenLiteSpeed's). That group is then the service's own, which no other program of its user has: so the site's PHP, which runs as that user too, cannot read the key, neither in the file nor in the service's memory (where the system leaves a user's programs read each other's: `kernel.yama.ptrace_scope` 0). On a server where that user can also change the application's files (a cPanel account's), its PHP can change what the service runs: the key is only as safe as that account.

```ini
Group=mudesk-gateway
SupplementaryGroups=nogroup
```

5. Only for another port or certificate, or with `public_url` set (its name is then the one the files give): in MuDeskClient's `config.php`, what it must use (here its key is in the same file). With another port only, `'gateway_tls' => ['listen' => '0.0.0.0:9443']`, the certificate is looked for as above, for the name in `gateway_url` or `public_url` when one is set, and whatever web server serves the page:

```php
'gateway_tls' => ['cert' => '/etc/mudesk-gateway/gateway.pem', 'listen' => '0.0.0.0:8443'],
```

6. Restart the service, and let port 8443 in through the server's firewall ([its commands](#ports-and-firewall)):

```bash
sudo systemctl daemon-reload && sudo systemctl restart mudesk-ws
journalctl -u mudesk-ws -n 5
```

With the gateway turned on, and the page opened by an administrator, it must show `MuDeskClient gateway: HTTPS on 0.0.0.0:8443, to the WebSocket service at 127.0.0.1:8091`; if it says that it finds no certificate, or cannot read it (it names the files), check steps 3 and 4 (the key must have no password): it tries again by itself, every 5 minutes at most. The port must be above 1023 (the service has no privileges to take a lower one) and not LiteSpeed's. The certificate is read again at each connection: a renewed one is used at once, with nothing restarted. With another tool than certbot, have it write the same file after each renewal. If you already put a small Nginx in front of the gateway with `gateway_url` (as MuDeskClient 1.5.0's guide said), it goes on working and no port opens; `gateway_url`, when set, is the address the files give.

Tested with 1.6.0 on OpenLiteSpeed 1.9.5 and on LiteSpeed Enterprise 6.3.8 (with an Apache configuration, as cPanel gives it), each in WSL with PHP 8.3, the steps above as written (step 5 too) and the service as `nobody` with that group (through `setpriv`; the CI runs them under systemd): LiteSpeed itself still answered 400 to `RDG_OUT_DATA`; the page gave the .rdp file with its own name on port 8443, unsigned; FreeRDP 3 went through that port up to the session on Windows Server 2022; and a certificate renewed with the script was served from the next connection, the service's process the same. The port that opens by itself, without step 5, on that OpenLiteSpeed: open 2 s after an administrator turned the gateway on, with the certificate of OpenLiteSpeed's configuration; with a key that only root reads, *Settings* said that it could not be read, and it opened once steps 1 to 4 were done and the service restarted; closed within a second of the gateway being turned off. The same on that LiteSpeed Enterprise, with the configuration its installer gives a cPanel server and an Apache one laid out as cPanel's (each site's certificate and key in one file, other customers' sites in it), but without cPanel itself: open within about 2 s of an administrator turning the gateway on, or opening the page with it already on; FreeRDP 3 went through it, with the page's .rdp file, up to the desktop of Windows Server 2022; a certificate renewed in that file was served from the next connection; and a user who is no administrator did not open it nor change its certificate, with false `Host` and `X-Forwarded-Host` headers either, nor did an administrator's visit through a proxy (Nginx). Remote Desktop Connection of Windows Server 2022 and of Windows 8.1 through that port: in [RD-GATEWAY](RD-GATEWAY.md#a-self-signed-certificate).

### 2.5 Check that it works

From any computer, with your page's address in both places (`-k` accepts a self-signed certificate; on Windows, type `curl.exe` in PowerShell):

```bash
curl -k -i --http1.1 --max-time 3 -H "Connection: Upgrade" -H "Upgrade: websocket" -H "Sec-WebSocket-Version: 13" -H "Sec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==" -H "Origin: https://server" https://server/mudesk/ws
```

The first line must be `HTTP/1.1 101 Switching Protocols` (if not, see [section 8](#8-common-problems)). Then, in the browser: reload the page (it tries the service only when it opens), open a new session and look at the quality indicator of its toolbar (`fps · ms · KB/s`). With WebSocket the latency shows as **“– ms”** (a dash: the input gets no answers to time); over HTTP it shows a number. The browser's tools say so too (F12 → *Network*, filter **WS**: a connection to `ws` with status 101). Administrators see it at the top of every page as well: a lightning bolt, crossed out when this browser's sessions do not go through the service; its text (on hover, or with a click, which checks again) says why.

## 3. A managed server

If your provider runs the server and you have no root access, the service and the proxy rule have to be set up by them. You can send them this, with your paths:

> I need a permanent service for my MuDeskClient application:
> 1. Run `php /PATH/tools/ws-server.php` as a service (systemd or similar), started again when it fails, as the same system user and with the same PHP version my site uses. It listens on 127.0.0.1:8091 only.
> 2. Pass the WebSocket connections of `https://MY-SITE/PAGE-PATH/ws` on to `127.0.0.1:8091` (Apache: `mod_proxy_wstunnel` with `ProxyPass ws://127.0.0.1:8091/ws retry=0`; Nginx: `proxy_pass` with the `Upgrade` and `Connection` headers; OpenLiteSpeed: *Web Socket Proxy*), keeping the `Host` header, adding `X-Forwarded-For` and `X-Forwarded-Proto: https`, with timeouts of hours.
> 3. No port has to be opened: everything goes through the site's HTTPS. The full instructions are in docs/WEBSOCKET.md.

On control panels each PHP version has its own executable, and PHP usually runs as your subscription's user, not `www-data`: the provider knows which. In Plesk, the Nginx rule of [section 2.4](#24-pass-ws-on-from-the-web-server) can go in the domain's *Apache & nginx Settings → Additional nginx directives*, but the service still needs the provider. If the provider allows no permanent processes, MuDeskClient keeps working the same over HTTP.

## 4. Windows: IIS or XAMPP

**The easy way**, with MuDeskClient already working in XAMPP or IIS:

1. In MuDeskClient's folder (`C:\xampp\htdocs\mudesk`, say), open `tools`, then `windows`, and double-click **`INSTALL.cmd`**. Answer *Yes* when Windows asks for permission (if it says that it protected your PC, *More info → Run anyway*).
2. It says what it found and what it will do. Answer **Y**.
3. If you start Apache from the XAMPP panel, it asks you to press *Stop* and *Start* next to Apache.

It ends with *Done: the service works*: reload MuDeskClient's page. That is all. Double-click it again to **update** or **remove** it.

It finds the web server and its PHP by itself, turns on PHP's `sockets` extension, installs the service, adds the web server's rule and checks that the service answers through it. If other users of the computer could change PHP or MuDeskClient, or read its data, it leaves them to the administrators (it says so first; the other projects in `htdocs` stay as they are). A copy of each configuration file it changes stays beside it (`.before-mudeskclient`), and if Apache does not start with the new rule, its configuration is put back. On IIS, the site needs HTTPS and two add-ons of Microsoft's, URL Rewrite and Application Request Routing: when one is missing it gives you its link. It does not cover a rule that sends `X-MuDesk-Proxy` (`data/run/proxy-asked-service` is there, or `config.php` has `proxy_secret`), nor the gateway for Remote Desktop Connection: for those, the sections below.

The rest of this section is what it does, in detail, and how to do it by hand.

On Windows the service runs as a real Windows service, **MuDeskClient WebSocket**: it starts with Windows, Windows starts it again if it fails, and stopping it ends the open sessions as if their browser left. Its program is small and its source is in the project (`tools/windows/MuDeskClientWebSocket.cs`): the installer compiles it with the C# compiler of the .NET Framework that Windows already has, so nothing is downloaded. It runs as an account of its own (`NT SERVICE\MuDeskClientWebSocket`), which may read the application and PHP and change only the `data` folder. Tested as a service on Windows Server 2022 with IIS and with XAMPP's Apache, and in a console on Windows 11 with XAMPP's Apache.

It has no number of connections of its own: it takes them while the computer has memory for them. PHP for Windows waits on 256 sockets at most at once (a limit fixed when PHP is built: no setting of `php.ini` changes it, and it cannot be raised without building PHP itself), so the service runs several PHPs, each with about a hundred connections, and starts another when those it has are filling up (64 PHPs at most, and stops one that had none for five minutes). Each of those PHPs keeps the memory of its connections under its own `memory_limit`: many slow connections at once slow down, they never make it fail. While the computer has less than 256 MB (or 5 %) of its commit limit left, or less than 64 MB (or 2 %) of its memory free, the larger in each case, new connections are refused as busy and those pages work over HTTP. Tested with 250 connections at once.

### 4.1 Install the service

By hand, from PowerShell **as administrator**, in MuDeskClient's folder, with the path of the PHP the website uses (with XAMPP, `C:\xampp\php\php.exe`):

```powershell
powershell -ExecutionPolicy Bypass -File tools\windows\install-websocket-service.ps1 -Php C:\PHP\php.exe
```

First it checks that only the administrators (and Windows itself) can change PHP (its folder, `ext`, its DLLs and `php.ini`) and the application's folders: the service runs what is there, so another account able to change them would run code as the service. What `php.ini` makes PHP load or run is checked the same way, read from the file without running PHP: the folder of extensions (`extension_dir`; when none is set, PHP for Windows takes `C:\php\ext`, which any user may make where there is no `C:\php`, so set it to the `ext` folder of PHP), extensions given by their path, `auto_prepend_file`, `auto_append_file` and `opcache.file_cache`, also in a `php.ini` the computer's `PHPRC` or `PHP_INI_SCAN_DIR` names. One named and not there, or given with a variable (`${...}`), stops it too. If another account can change any of this, it stops and prints the `icacls` commands that fix it (a XAMPP in `C:\xampp`, which every signed-in user may change by default, needs them for `C:\xampp` and `C:\xampp\htdocs` too, and its data folder kept from other users). It also checks that no one but the administrators may rename, delete or take any folder above PHP, the application or the data folder (whoever could would put folders of their own in their place), and that the data folder is not open to every user, every website or another such group (Users, Authenticated Users, Everyone, IIS_IUSRS, IUSR, the domain's users): its `secret.php` holds the keys. On IIS, give the data folder to the application pool's own account, not to IUSR or IIS_IUSRS. With `-Repair -WebAccount <the web server's account>` it fixes those permissions itself, as `INSTALL.cmd` has it do (never through a link, nor in a user's own folder, and never a drive's own permissions). It also checks that PHP is 8.1 or later with OpenSSL and its `sockets` extension (`extension=sockets` in its `php.ini`; PHP for Windows brings it): with it, the ports of this computer the service uses inside are bound so that no other account can share them, and each session takes its browser's connection itself (*Nothing in between once the session runs*, at the start). Then it compiles the program into `%ProgramFiles%\MuDeskClient\WebSocket` (run again to update it, the one already there is stopped only once the new one is made and checked), creates the service (automatic start; started again 5 s after a failure, 10 s after a second one and a minute after the next ones) with no privilege but the basic one and a restricted token (it writes only where its own account may), gives its account its permissions and starts it. It must end with `MuDeskClient WebSocket installed and running: Taking connections on 127.0.0.1:8091, given to its PHPs (...)`. If PHP needs a `php.ini` other than the one next to `php.exe`, add `-PhpIni C:\PHP\php.ini`. If `config.php` sets its own `data_dir`, give that folder with `-DataDir` (the installer does not run the application's PHP as administrator to learn it); it cannot be a link, a share, a drive's root, the application's folder, or one inside Windows or Program Files. Its messages go to *Event Viewer → Windows Logs → Application*, source **MuDeskClient WebSocket**.

### 4.2 IIS: pass `/ws` on to the service

IIS needs three pieces, all from Microsoft:

- The **WebSocket Protocol** feature: `Install-WindowsFeature Web-WebSockets` on Windows Server; on Windows 10 or 11, *Turn Windows features on or off → Internet Information Services → World Wide Web Services → Application Development Features → WebSocket Protocol*.
- **URL Rewrite** and **Application Request Routing**, from iis.net (each is a small installer).

Then, from PowerShell as administrator (change `Default Web Site/mudesk` to your site and application, and `^public/ws$` to `^ws$` if the site points to `public/` itself):

```powershell
Import-Module WebAdministration
$ah = 'MACHINE/WEBROOT/APPHOST'; $app = 'Default Web Site/mudesk'; $r = "system.webServer/rewrite/rules/rule[@name='MuDeskClient WebSocket']"
Set-WebConfigurationProperty -PSPath $ah -Filter system.webServer/proxy -Name enabled -Value True
Set-WebConfigurationProperty -PSPath $ah -Filter system.webServer/proxy -Name preserveHostHeader -Value True
Set-WebConfigurationProperty -PSPath $ah -Filter system.webServer/proxy -Name includePortInXForwardedFor -Value False
Add-WebConfiguration -PSPath $ah -Filter system.webServer/rewrite/allowedServerVariables -Value @{ name = 'HTTP_X_FORWARDED_PROTO' }
Add-WebConfigurationProperty -PSPath $ah -Location $app -Filter system.webServer/rewrite/rules -Name . -Value @{ name = 'MuDeskClient WebSocket'; stopProcessing = 'True' }
Set-WebConfigurationProperty -PSPath $ah -Location $app -Filter "$r/match" -Name url -Value '^public/ws$'
Add-WebConfigurationProperty -PSPath $ah -Location $app -Filter "$r/conditions" -Name . -Value @{ input = '{HTTPS}'; pattern = '^on$' }
Add-WebConfigurationProperty -PSPath $ah -Location $app -Filter "$r/serverVariables" -Name . -Value @{ name = 'HTTP_X_FORWARDED_PROTO'; value = 'https' }
Set-WebConfigurationProperty -PSPath $ah -Location $app -Filter "$r/action" -Name type -Value Rewrite
Set-WebConfigurationProperty -PSPath $ah -Location $app -Filter "$r/action" -Name url -Value 'http://127.0.0.1:8091/ws'
```

For the gateway for Remote Desktop Connection ([RD-GATEWAY](RD-GATEWAY.md)), a second rule on the **site** (its root, not the application), after the commands above:

```powershell
$app = 'Default Web Site'; $r = "system.webServer/rewrite/rules/rule[@name='MuDeskClient RD Gateway']"
Add-WebConfigurationProperty -PSPath $ah -Location $app -Filter system.webServer/rewrite/rules -Name . -Value @{ name = 'MuDeskClient RD Gateway'; stopProcessing = 'True' }
Set-WebConfigurationProperty -PSPath $ah -Location $app -Filter "$r/match" -Name url -Value '^remoteDesktopGateway/$'
Add-WebConfigurationProperty -PSPath $ah -Location $app -Filter "$r/conditions" -Name . -Value @{ input = '{HTTPS}'; pattern = '^on$' }
Add-WebConfigurationProperty -PSPath $ah -Location $app -Filter "$r/serverVariables" -Name . -Value @{ name = 'HTTP_X_FORWARDED_PROTO'; value = 'https' }
Set-WebConfigurationProperty -PSPath $ah -Location $app -Filter "$r/action" -Name type -Value Rewrite
Set-WebConfigurationProperty -PSPath $ah -Location $app -Filter "$r/action" -Name url -Value 'http://127.0.0.1:8091/remoteDesktopGateway/'
```

For the clients of Windows 7, 8 and 8.1 (the older transport, of two connections), one more setting: ARR passes on the gateway's answers as they come (it holds a chunked answer whole by default, for the whole server):

```powershell
Set-WebConfigurationProperty -PSPath $ah -Filter system.webServer/proxy -Name bufferChunkedResponses -Value False
```

Windows 8.1's client sends its packets as one chunked request body, which IIS's limit of 30 MB does not stop (60 MB went through). A client that announced its body's length would be refused by it; should one of Windows 7 or 8 not connect, let the gateway's path take any length:

```powershell
Set-WebConfigurationProperty -PSPath $ah -Location 'Default Web Site/remoteDesktopGateway' -Filter system.webServer/security/requestFiltering/requestLimits -Name maxAllowedContentLength -Value ([uint32]4294967295)
```

Even so, ARR holds the first 10 bytes of the gateway's answer for some 10 s, so those clients take longer to connect than through Apache or nginx: Windows 8.1's sent its second connection 21 to 36 s after its first (the gateway waits up to 60 s for it; measured with 1.5.0, IIS 10 with ARR on Windows Server 2022 and the client of Windows Server 2012 R2, which is Windows 8.1's). Windows 10 and later, and FreeRDP, use the WebSocket transport, which needs none of this. IIS's limit of 120 s for a connection with nothing on it (`connectionTimeout`) cuts neither transport: Remote Desktop Connection sends the gateway a keep-alive every minute (seen with those of Windows Server 2012 R2 and 2022, each left alone for over six minutes).

A server with Windows' own **Remote Desktop Gateway** role cannot have it: that role takes the path for itself, before IIS.

The rules stay in IIS's own configuration (`applicationHost.config`), so updating MuDeskClient does not remove them. Turning on ARR's proxy is for the whole server: any site's rewrite rules may then send requests to other addresses, and `bufferChunkedResponses` (above, only for the older transport) changes how every proxied answer is passed on; on a server with other sites, check their rules. ARR keeps the `Host` the browser asked for (the service compares it with the page's address) and gives the client's address in `X-Forwarded-For`, which the service takes from a proxy on its own computer: nothing to add to `config.php` (`trusted_proxies` is for a proxy in front of IIS). On a server others sign in to (a Remote Desktop server), better leave the service off (see [SECURITY](../SECURITY.md)); if you run it there all the same, have the rules send the text of `data/proxy-service.php`, too, as the server variable `HTTP_X_MUDESK_PROXY`, as `HTTP_X_FORWARDED_PROTO` above (see *Reverse proxy / CDN* in [HOSTING](HOSTING.md#web-server-notes)): without it, any of their programs could connect as this proxy with any address.

### 4.3 XAMPP: pass `/ws` on to the service

In `C:\xampp\apache\conf\httpd.conf`, remove the `#` in front of `LoadModule proxy_module`, `LoadModule proxy_http_module`, `LoadModule proxy_wstunnel_module` and `LoadModule headers_module`, and add this at the end (with your page's path):

```apache
<Location /mudesk/ws>
    ProxyPass ws://127.0.0.1:8091/ws retry=0
    ProxyPreserveHost On
    RequestHeader set X-Forwarded-Proto https
</Location>
```

If MuDeskClient is opened over plain `http://` (only on `localhost`), leave the `RequestHeader` line out. For the gateway for Remote Desktop Connection ([RD-GATEWAY](RD-GATEWAY.md)), add at the end too the `/remoteDesktopGateway/` block of [the gateway's section](#the-gateway-for-remote-desktop-connection), with the line `RequestHeader` (the gateway needs HTTPS) and, only if clients older than Windows 10 use it, `Timeout 1200` on a line of its own after the block: XAMPP comes without `mod_reqtimeout`, so it needs no `RequestReadTimeout` line. If XAMPP's HTTPS is not on port 443, nothing else has to be set: the .rdp files give the page's address with its port. Tested with XAMPP 8.2.12 (Apache 2.4.58) on Windows Server 2022, on a port other than 443: Remote Desktop Connection of Windows Server 2022 and of Windows 8.1 reached the remote computer's sign-in screen through it. Restart Apache from the XAMPP panel.

### 4.4 Check, update and remove

- Check it with the `curl` of [section 2.5](#25-check-that-it-works) (`curl.exe` in PowerShell) and with the “– ms” of the session's indicator.
- *services.msc* shows it as **MuDeskClient WebSocket**. After updating MuDeskClient, `INSTALL.cmd` again, or `Restart-Service MuDeskClientWebSocket` (the same as on Linux, [section 7](#7-updating-restarting-or-turning-it-off)).
- To remove it: `INSTALL.cmd` again (the rule too), or the same script with `-Uninstall` (it also takes its account's permissions and its event source away).
- Each release also brings the program compiled (`MuDeskClientWebSocket.exe`) and its `SHA256SUMS`. The installer uses it only when given with `-Exe` (for a Windows without the C# compiler): with a `SHA256SUMS` beside it (or beside the script), only if it is the program that file names, else it installs nothing; without one, it shows its SHA-256 for you to compare with the release's. Without `-Exe` it compiles it from the source, so what runs is always what the source says.

## 5. Shared hosting

A shared hosting allows no permanent services or proxy rules, so it cannot be turned on. It is not needed: everything works over HTTP. If the processes at once fall short, see *Processes and limits* in [HOSTING](HOSTING.md#processes-and-limits).

## 6. A proxy in front

If there is another proxy in front of MuDeskClient (a CDN, the reverse proxy of a NAS or a router, a load balancer), it must also pass WebSockets on at the `ws` path (the `Upgrade` and `Connection` headers) and allow connections of hours. If it does not, the page simply uses HTTP, and only administrators see it (the crossed-out lightning bolt). Check it with the `curl` of [section 2.5](#25-check-that-it-works) against the public address. That proxy must be in `trusted_proxies` of `config.php`, as over HTTP (see *Reverse proxy / CDN* in [HOSTING](HOSTING.md#web-server-notes)).

## 7. Updating, restarting or turning it off

- **After updating MuDeskClient**, restart the service (`sudo systemctl restart mudesk-ws`; on Windows, `Restart-Service MuDeskClientWebSocket`), best when nobody is connected: stopping the service ends its open sessions as if their browser left, and the page connects again by itself after a pause (over HTTP if the service is not back yet). Without a restart, a service of 1.4.0 or before takes no session (they all go over HTTP); a later one works the same on Linux, but each session starts a new PHP and takes somewhat more memory; on Windows each session always starts a PHP of its own. `install.sh` restarts it by itself; with Docker, the new container already brings it.
- **To turn it off**, set `'websocket' => false` in `config.php`: the page stops trying it, and the service sees it within a second: it takes no new connection, its open sessions end as if their browser left, and then it ends as done (exit code 0: neither systemd nor Windows starts it again). With systemd, also `sudo systemctl disable --now mudesk-ws`; on Windows, the uninstall of [section 4.4](#44-check-update-and-remove).
- **A mistake saved in `config.php`** while the service runs (a value that is not valid, a data folder that is not there) does not stop it: it goes on with the configuration it had and says so in its log. Starting with one, it says what is wrong and ends.
- **Another port:** if 8091 is taken, change it in `websocket_listen` of `config.php` (for example `'127.0.0.1:8092'`) and in the proxy rule, and restart the service.

## 8. Common problems

| What happens | Why | Fix |
|---|---|---|
| `curl` gives `404` or the home page | The proxy rule is missing, or its path is not the page's | Check the path of [section 2.4](#24-pass-ws-on-from-the-web-server) (IIS: the rule's `match` of [section 4.2](#42-iis-pass-ws-on-to-the-service)) and reload the web server |
| `curl` gives `400` | The `Upgrade` and `Connection` headers do not reach the service, or the request reaches it as HTTP/1.0 | Nginx: the `proxy_http_version`, `Upgrade` and `Connection` lines of [section 2.4](#24-pass-ws-on-from-the-web-server); a proxy in front: [section 6](#6-a-proxy-in-front) |
| `curl` gives `403` | The `Host` does not arrive unchanged (`ProxyPreserveHost On`, `Host $http_host` or ARR's `preserveHostHeader` missing), `X-Forwarded-Proto: https` is missing (or its `X-MuDesk-Proxy`: with `proxy_secret` in `config.php`, or once the rule has sent it, `data/run/proxy-asked-service`), or the `Origin` is not the page's address | Check the lines of the proxy block and the `Origin` of the `curl` |
| `curl` gives `502` or `503` | The service is not running (a `503` also while it refuses new connections as busy, with little memory left: [section 2.3](#23-create-the-service), [section 4](#4-windows-iis-or-xampp)) | `systemctl status mudesk-ws` and `journalctl -u mudesk-ws`; on Windows, *services.msc* and the event log of [section 4.1](#41-install-the-service) |
| The log says `websocket_listen (…) must be an address of this computer only` | Another address in `websocket_listen` (Windows) | `127.0.0.1:<port>` in `websocket_listen` |
| The log says `cannot listen on 127.0.0.1:8091` | Another program uses that port (on Windows, the log says which) | Another port in `websocket_listen` and in the proxy rule ([section 7](#7-updating-restarting-or-turning-it-off)) |
| The page does not open from another computer, or Remote Desktop Connection does not reach the gateway at port 8443 | A firewall, not the service | [Ports and firewall](#ports-and-firewall) |
| Permission errors in `data` | The service runs as another user | Linux: the user of [section 2.2](#22-find-the-user-php-runs-as) in `User=` and `Group=`; Windows: install it again (it gives its account the permissions) |
| Sessions are cut after a few minutes | A proxy timeout | Timeouts of hours (`proxy_read_timeout`, the proxy in front); the service sends a keep-alive every 2 s, which resets most idle timers |
| `curl` against the server gives 101, but sessions go over HTTP | A proxy in front does not pass WebSockets on (repeat the `curl` against the public address), or one of the service's processes already has 60 connections from that address, or started 120 sessions from it in the last minute (600 from all addresses) | [Section 6](#6-a-proxy-in-front); past those limits, sessions go over HTTP |

## 9. macOS

Two ways, both with the service already on: pick one.

**Installed on the Mac** (it starts with the Mac):

1. If you do not have Homebrew, install it with the command [brew.sh](https://brew.sh) gives.
2. Download MuDeskClient's zip from its [latest release](https://github.com/miguelenred/mudeskclient/releases/latest) and open it: its folder appears.
3. Open **Terminal**, type `bash` and a space, drag the file `install.sh` of the folder `deploy/macos` onto the window and press Enter. It asks for the Mac's password.

It ends showing the address, `https://localhost:8443/`, and the setup code. To **update**, the same with the new version's zip (your data and `config.php` stay). To **remove** it, the same command with ` --uninstall` at the end (your data stays in `/opt/mudeskclient/app/data`).

It installs PHP and Apache from Homebrew, puts MuDeskClient in `/opt/mudeskclient` and makes two `launchd` services, `es.miguelenred.mudeskclient.web` (an Apache of its own, with HTTPS on port 8443) and `es.miguelenred.mudeskclient.ws` (the WebSocket service), both as the Mac's web server account, `_www`, never as root. The Mac's own Apache and the sites you have are not touched. Its logs are in `/opt/mudeskclient/logs`. Your own certificate: `cert.pem` and `key.pem` in `/opt/mudeskclient/tls`, then run the installer again. With the Mac's firewall on, other computers get in once you add Homebrew's `httpd` to it (the installer says where). On a Mac each session is a PHP started for it instead of a copy of the service, one process takes 240 connections at most, and the memory left is not checked. GitHub's Macs, one with Apple's processor and one with Intel's, install it, use it and remove it with every change of the code.

**With Docker Desktop:**

1. Install [Docker Desktop](https://www.docker.com/products/docker-desktop/), open it and, in *Settings → General*, tick *Start Docker Desktop when you sign in*.
2. In **Terminal**, the command of [option D of the installation manual](INSTALL.md#12-option-d-docker-to-try-it-or-on-a-server-with-docker).
3. Open `https://localhost:8443/`. If macOS asks whether Docker may find devices on your local network, allow it: without it, it does not reach your computers.

With Docker Desktop every browser of the network arrives with the same address, so a list of allowed clients does not tell them apart, nor do the sign-in locks by address. Either way, a Mac that goes to sleep stops the open sessions.
