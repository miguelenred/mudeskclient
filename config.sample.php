<?php
// MuDeskClient - https://miguelenred.es/mudeskclient - Apache License 2.0
// Copy to config.php and adjust. Every key is optional.
return [
    // Folder for JSON data, sessions and shared folders (best outside the web root).
    // 'data_dir' => __DIR__ . '/data',

    // Reject plain HTTP (localhost is always allowed, unless it is a proxy listed in trusted_proxies).
    // 'force_https' => true,

    // The first connection to a computer (or gateway) never seen shows its certificate's fingerprints for the user to
    // confirm before anything is sent; false trusts it at once, as before 1.2: whoever answers that first connection (someone
    // in the middle too) is taken for the computer, without asking. Keep it on (SECURITY.md, Known limits).
    // 'confirm_new_certificates' => true,

    // NLA with a computer whose CredSSP lacks the May 2018 update (such as Windows 7 or Server 2012 R2 not updated): refused, as
    // Windows' own client does (CVE-2018-0886); true allows it, at the risk that someone in the middle taken for that
    // computer misuses the session's key against it. Only while such a computer cannot be updated.
    // 'credssp_unpatched' => false,

    // The optional WebSocket service (Docker and the installers in deploy/ start it; on a server of your own, tools/ws-server.php as a
    // service behind a proxy rule for <public>/ws, see docs/WEBSOCKET.md): the page tries it and uses it when it answers,
    // else HTTP as always; the gateway for Remote Desktop Connection needs it. false: never tried, and the service does
    // not start (one running ends its sessions as when their browser goes, then stops). websocket_listen: where the
    // service listens (the proxy rule's destination; on Windows 127.0.0.1 or [::1] only).
    // 'websocket' => true,
    // 'websocket_listen' => '127.0.0.1:8091',

    // Remote sessions one user may start in a minute, reconnections included (0: no limit). Past it, "You opened too many
    // sessions in a short time": an account taken over cannot open and close its sessions in a loop.
    // 'session_starts_per_minute' => 60,

    // Reverse proxies whose X-Forwarded-For / X-Forwarded-Proto headers are trusted: only the exact addresses of your own
    // proxies (a range or a name stops the site with a page that says so): whoever sends from one of them can pass any
    // address and get past the allowed clients and the sign-in locks.
    // 'trusted_proxies' => ['127.0.0.1'],

    // The text those proxies (and the web server in front of the WebSocket service) send as the X-MuDesk-Proxy header: then
    // X-Forwarded-For / X-Forwarded-Proto are believed only on requests that carry it. Not needed: one is made for them in
    // data/proxy-site.php (and data/proxy-service.php), to put in their rules where others sign in or run programs (a Remote
    // Desktop server): any of their programs could connect as the proxy (docs/HOSTING.md). One set here, a long random text,
    // is used instead, always asked for. It only helps while they cannot read it, here or in the proxy's configuration. Not in the Docker image or the LXC
    // container: no one else signs in there, and their web server does not send it.
    // 'proxy_secret' => 'a long random text',

    // The site's public address (where index.php is). Not needed: its name comes from each request's Host header, or from the
    // X-Forwarded-Host of one of trusted_proxies that does not pass it on. When it is set, signing in with OpenID Connect and
    // passkeys and the .rdp files of the gateway for Remote Desktop Connection use it instead, whatever name the page was
    // opened with, and the data folder's check its port (without it, 443 or 80: a site on another port is then checked by
    // the browsers only).
    // 'public_url' => 'https://mudesk.example.com',

    // The address the .rdp files give for that gateway when it is on another layout than the page's: a port of its own
    // behind another web server. Only its name and port are used.
    // 'gateway_url' => 'https://mudesk.example.com:8443',

    // (Linux and macOS) The WebSocket service takes the gateway itself over HTTPS on a port of its own (tools/ws-tls.php,
    // which it starts), and the .rdp files give the page's name on that port. With OpenLiteSpeed and LiteSpeed, which refuse
    // those clients' requests, it opens 8443 by itself while the gateway is on, with the site's certificate that it finds
    // (docs/WEBSOCKET.md); false: never. Only for another port, ['listen' => '0.0.0.0:9443'], or another certificate: its
    // files in PEM, the key without a password, which the service's user can read (read at each connection: a renewed one is
    // used from the next). 'listen': 0.0.0.0:8443 when not given.
    // 'gateway_tls' => ['cert' => '/etc/ssl/certs/mudesk.example.com.pem', 'key' => '/etc/ssl/private/mudesk.example.com.key', 'listen' => '0.0.0.0:8443'],

    // How short requests reach the running session: 'auto' (a Unix socket; on Windows a TCP port of this computer, with PHP's
    // sockets extension; the queue file when neither can be opened) or 'file' (always the queue file: restricted hostings).
    // 'ipc' => 'auto',

    // Copy/fill drawing commands and caches instead of bitmaps (less bandwidth). Validated with xrdp and Windows 11.
    // 'drawing_orders' => true,
    // 'remoteapp_graphics' => true,   // RemoteApp with the graphics pipeline (its windows on surfaces, H.264); false: bitmaps
    // 'bulk_compression' => 'rdp61', // highest bulk compression offered: 'rdp61' (RDP 6.1, XCRUSH), 'rdp6' (NCRUSH), 'mppc' or false

    // Largest session recording, in MB (each one: a connection always recorded, or one started in the session); past it the
    // rest is not kept.
    // 'record_max_mb' => 2048,

    // What the recordings a user makes in the page (started in the session) may take together, in MB; past it no new one
    // starts for that user, and one being made stops. 0: no limit
    // 'record_user_max_mb' => 0,

    // Kerberos (Active Directory) for NLA and the Remote Desktop Gateway, tried before NTLM when the domain is known by its
    // DNS name (domain, user@domain or the computer's full name). The domain controllers are found in the DNS
    // (_kerberos._tcp SRV records); give them here when this server cannot find them (TCP port 88 must be reachable).
    // 'kerberos' => false, // never: NTLM only
    // 'kerberos_kdc' => ['EMPRESA.LOCAL' => ['dc1.empresa.local', 'dc2.empresa.local:88']],
    // 'kerberos_dns' => false, // the DNS not asked: only the KDCs above
];
