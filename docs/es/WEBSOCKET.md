# WebSocket: por qué activarlo y cómo

[English](../WEBSOCKET.md) · [miguelenred.es/mudeskclient](https://miguelenred.es/mudeskclient)

MuDeskClient trae un servicio WebSocket propio y opcional para servidores con Linux, Windows y macOS. Con él, el flujo de cada sesión y su teclado y ratón van por una sola conexión abierta, en vez de por peticiones HTTP. La página lo prueba al abrirse y lo usa solo si responde; si no, todo va por HTTP como siempre, con las mismas funciones. Este manual explica por qué conviene activarlo y cómo hacerlo según dónde esté instalado MuDeskClient. La referencia técnica está en [HOSTING](HOSTING.md#websocket-opcional).

## Por qué recomiendo activarlo

- **El teclado y el ratón llegan antes.** Por HTTP, cada envío de teclas o de movimientos del ratón es una petición: sus cabeceras, un PHP que arranca con sus comprobaciones y la espera de la respuesta. Por WebSocket van por la conexión ya abierta, en orden, sin nada de eso. Se nota sobre todo al escribir rápido y en conexiones lejanas.
- **Caben más sesiones en el mismo servidor.** Por HTTP, mientras se escribe o se mueve el ratón, cada sesión suma hasta cuatro peticiones a la vez a la de su imagen, y cada una ocupa un proceso PHP del servidor web. Por WebSocket, la sesión mantiene su conexión (con Apache, el proceso que la pasa) y su propio proceso PHP, y nada más mientras se escribe: los procesos PHP del servidor web (como el `pm.max_children` de PHP-FPM o las instancias FastCGI de IIS) dejan de limitar las sesiones.
- **Menos CPU y menos tráfico** por cada tecla y cada movimiento: unos pocos bytes en vez de las cabeceras de una petición y el arranque de PHP.
- **Nada en medio cuando la sesión ya va:** el servicio entrega la conexión del navegador al PHP propio de la sesión (en Linux, su copia del servicio; en Windows, con la extensión `sockets` de PHP, la conexión duplicada para él: el programa del servicio sigue pasando sus bytes, sin leerlos), que desde entonces lee los mensajes del navegador y le envía sus imágenes él mismo. Hasta la 1.4.0, cada imagen y cada tecla pasaban también por el proceso del servicio (una lectura, una copia y una escritura, cada vez que el sistema lo despertaba). Las comprobaciones son las mismas: las tramas del navegador se comprueban como las comprueba el servicio, su token de entrada una vez, y un navegador que no recoge nada de lo que le espera durante un rato se da por ido.
- **Los límites de tiempo de las peticiones no cortan las sesiones largas:** la sesión no es una petición del servidor web, así que no le afectan límites como el `request_terminate_timeout` de PHP-FPM.
- **El final de una sesión se nota al momento** cuando el navegador se va (se cierra su conexión), sin esperar a la siguiente escritura.
- **Lo que no cambia:** la imagen llega igual (las mismas funciones y las mismas imágenes por segundo); los invitados, la *Carpeta compartida* y la reproducción de grabaciones siguen yendo por HTTP.
- **Seguridad:** el servicio escucha solo en `127.0.0.1` (no se abre ningún puerto hacia fuera, salvo el de la puerta de enlace para Conexión a Escritorio remoto [con OpenLiteSpeed o LiteSpeed Enterprise](#la-puerta-de-enlace-con-openlitespeed-o-litespeed-enterprise), o con `gateway_tls`), acepta solo conexiones de las páginas del propio sitio (su `Origin`; las demás reciben un 403) y solo arranca una sesión para un navegador con una sesión web válida. En Linux y Windows no tiene un número de conexiones propio: las acepta mientras el servidor tenga memoria para ellas ([apartado 2.3](#23-crear-el-servicio), [apartado 4](#4-windows-iis-o-xampp)), 60 de ellas desde una misma dirección en cada uno de sus procesos (cada uno cuenta las suyas: cuando funcionan varios, una dirección puede tener más); pasado eso, esas sesiones van por HTTP. En Windows funciona con una cuenta propia, que solo puede cambiar la carpeta `data`. Se fía de lo que llega a su puerto desde este equipo (el servidor web le da la dirección del navegador): úsalo en un servidor en el que solo entren sus administradores (ver *Límites conocidos* en [SECURITY](../../SECURITY.es.md)).

## Qué caso es el tuyo

| Dónde está instalado MuDeskClient | WebSocket | Qué hacer |
|---|---|---|
| La imagen de Docker, el chart de Kubernetes, el contenedor de Proxmox VE o `deploy/lxc/install.sh` | Ya viene activado | Nada; solo revisa el proxy que tengas delante, si tienes uno ([apartado 6](#6-un-proxy-delante)) |
| Un servidor propio con Linux en tu red, o un VPS con acceso root | Se activa a mano | [Apartado 2](#2-servidor-propio-con-linux-o-vps-con-acceso-root) |
| Un servidor administrado (lo gestiona tu proveedor) | Lo activa el proveedor | [Apartado 3](#3-servidor-administrado) |
| Un servidor o equipo con Windows e IIS o XAMPP | Se activa con un doble clic | [Apartado 4](#4-windows-iis-o-xampp): abre `tools\windows\INSTALL.cmd` |
| Un hosting compartido | No disponible | Nada: todo funciona por HTTP ([apartado 5](#5-hosting-compartido)) |
| Un Mac | Ya viene activado con `deploy/macos/install.sh` o la imagen de Docker | Nada más ([apartado 9](#9-macos): cómo instalarlo) |

### Por servidor web

Si ya sabes qué servidor web tienes, aquí está lo suyo. En todos es lo mismo: el servicio en marcha, y una regla que le pasa la ruta `ws` de la página.

| Servidor web | Dónde se configura | La regla | La puerta de enlace para Conexión a Escritorio remoto | Probado |
|---|---|---|---|---|
| **Apache** en Linux | El `<VirtualHost *:443>` del sitio | [Apache](#apache) | [Un segundo bloque](#la-puerta-de-enlace-para-conexión-a-escritorio-remoto) en el mismo sitio | Apache 2.4.58 |
| **Apache de XAMPP** en Windows | `INSTALL.cmd` lo hace solo; a mano, `httpd.conf` | [Apartado 4](#4-windows-iis-o-xampp), [4.3 a mano](#43-xampp-pasarle-ws-al-servicio) | A mano, [en `httpd.conf`](#43-xampp-pasarle-ws-al-servicio) | El Apache 2.4 de XAMPP; la puerta de enlace, XAMPP 8.2.12 (Apache 2.4.58) |
| **Nginx** | El bloque `server` con HTTPS del sitio | [Nginx](#nginx) | [Un segundo `location`](#la-puerta-de-enlace-para-conexión-a-escritorio-remoto) en el mismo sitio | nginx 1.24 con PHP-FPM 8.3 |
| **IIS** | `INSTALL.cmd` lo hace solo; a mano, PowerShell | [Apartado 4](#4-windows-iis-o-xampp), [4.2 a mano](#42-iis-pasarle-ws-al-servicio) | A mano, [una regla en el sitio](#42-iis-pasarle-ws-al-servicio) | IIS 10 (Windows Server 2022) |
| **OpenLiteSpeed** | Su consola WebAdmin o `vhconf.conf` | [OpenLiteSpeed](#openlitespeed) | [El propio servicio, en un puerto que abre él (8443)](#la-puerta-de-enlace-con-openlitespeed-o-litespeed-enterprise) | OpenLiteSpeed 1.9.5 |
| **LiteSpeed Enterprise** | El host virtual de Apache que él lee | [LiteSpeed Enterprise](#litespeed-enterprise) | [El propio servicio, en un puerto que abre él (8443)](#la-puerta-de-enlace-con-openlitespeed-o-litespeed-enterprise) | LiteSpeed Enterprise 6.3.8 |

*Probado*: una sesión en el navegador a través del servicio (todas las actualizaciones de pantalla por él, ninguna por HTTP) y, a través de la puerta de enlace, Conexión a Escritorio remoto de Windows Server 2022 (su transporte WebSocket) y de Windows 8.1 (el antiguo, como el de Windows Server 2012 R2) hasta la pantalla de inicio de sesión del equipo remoto. La puerta de enlace solo hace falta si la activas ([RD-GATEWAY](RD-GATEWAY.md)), y su ruta es la suya.

## Puertos y cortafuegos

**El WebSocket no necesita nada nuevo en el cortafuegos.** El navegador entra por el mismo HTTPS de la página, que ya hacía falta dejar entrar sin él. La única excepción es el puerto 8443 de la puerta de enlace para Conexión a Escritorio remoto, y solo con OpenLiteSpeed, LiteSpeed Enterprise o `gateway_tls`.

| Puerto | De dónde a dónde | ¿Se abre? |
|---|---|---|
| TCP 443, o el de la página (8443 con `compose.yaml` y con el instalador del Mac) | Del navegador al servidor web | Sí, de entrada: igual que sin WebSocket |
| TCP 8091 (`websocket_listen`) | Del servidor web al servicio, dentro del mismo equipo (`127.0.0.1`) | **No, nunca hacia fuera** |
| Puertos al azar de `127.0.0.1` | Entre el servicio y sus propios procesos, dentro del mismo equipo | No |
| TCP 443, el de la página | De Conexión a Escritorio remoto a la puerta de enlace, con Apache, Nginx, IIS o XAMPP | El mismo, ninguno más |
| TCP 8443 (`gateway_tls`) | De Conexión a Escritorio remoto al servicio, solo con OpenLiteSpeed, LiteSpeed Enterprise o `gateway_tls`, y solo con la puerta de enlace activada | Sí, de entrada |
| TCP 3389, o el de cada equipo | Del servidor a los equipos remotos | De salida, igual que sin WebSocket; nunca abierto a todo Internet ([manual de instalación](INSTALACION.md#7-cortafuegos-que-hay-que-dejar-pasar)) |

Ni el WebSocket ni la puerta de enlace usan UDP. El servidor web y el servicio van en el mismo equipo: el servicio solo acepta la dirección del navegador y su HTTPS de un servidor web de su propio equipo, y rechaza (403) las páginas HTTPS que le pase otro, cuyas sesiones van entonces por HTTP.

| Dónde está instalado MuDeskClient | ¿Hay que tocar el cortafuegos? | Qué hacer |
|---|---|---|
| La imagen de Docker o `compose.yaml` | Solo por el puerto que publicas | `compose.yaml` publica el 8443 (el 443 del contenedor); el 8091 se queda dentro del contenedor. Docker deja entrar por su cuenta los puertos publicados, [sin pasar por las reglas de `ufw`](https://docs.docker.com/engine/network/packet-filtering-firewalls/) |
| El chart de Kubernetes | Solo por el puerto del servicio o del Ingress (443) | Nada por el WebSocket: el 8091 se queda dentro del pod |
| El contenedor de Proxmox VE o `deploy/lxc/install.sh` | Solo por el 443, si hay cortafuegos | El script no cambia ningún cortafuegos. También el puerto 80, si quieres que las direcciones `http://` lleven a HTTPS |
| Un servidor propio con Linux, o un VPS | Solo por el 443 | Las órdenes de abajo; en un VPS, también en el cortafuegos del panel de tu proveedor. Desde Internet hacia una red propia, también en su router |
| Un servidor administrado | No | Si falta algo, lo hace tu proveedor |
| Windows con IIS o XAMPP | Solo por el 443 | `INSTALL.cmd` no cambia el cortafuegos. XAMPP: si Windows pregunta al arrancar Apache, permítelo en **redes privadas**. IIS: mira que el cortafuegos de Windows deje entrar el puerto HTTPS del sitio |
| Un hosting compartido | No | No hay WebSocket: todo va por HTTPS como siempre |
| Un Mac | Solo si su firewall está activado | Añade Apache (`httpd`) en *Ajustes del Sistema → Red → Firewall → Opciones*, como dice el instalador con su ruta |

En Linux, con el cortafuegos que trae tu distribución:

```bash
# Debian y Ubuntu
sudo ufw allow 443/tcp
# AlmaLinux, Rocky Linux y Red Hat
sudo firewall-cmd --permanent --add-service=https && sudo firewall-cmd --reload
```

Y **solo** para la puerta de enlace para Conexión a Escritorio remoto con OpenLiteSpeed, LiteSpeed Enterprise o `gateway_tls`:

```bash
# Debian y Ubuntu
sudo ufw allow 8443/tcp
# AlmaLinux, Rocky Linux y Red Hat
sudo firewall-cmd --permanent --add-port=8443/tcp && sudo firewall-cmd --reload
```

**¿Es el cortafuegos?**

- La página no se abre desde otro equipo, y en el propio servidor sí: sí, el puerto 443 (o el de la página).
- La página se abre, pero el WebSocket no contesta (el rayo sale tachado): **no**. Es el servicio o la regla del servidor web: [apartado 2.5](#25-comprobar-que-funciona) y [apartado 8](#8-problemas-frecuentes).
- La página se abre, pero Conexión a Escritorio remoto no llega a la puerta de enlace en el puerto 8443: sí, ese puerto.

En AlmaLinux, Rocky Linux y Red Hat, **SELinux** puede parecer un cortafuegos: tal como viene, puede impedir que el servidor web se conecte al puerto 8091 y a los equipos remotos. Se permite, según la [documentación de Red Hat](https://docs.redhat.com/en/documentation/red_hat_enterprise_linux/7/html/selinux_users_and_administrators_guide/sect-managing_confined_services-the_apache_http_server-booleans), con `sudo setsebool -P httpd_can_network_connect on`. MuDeskClient no se ha probado con SELinux.

## 1. Docker, Kubernetes, Proxmox VE e `install.sh`: ya viene activado

- **Docker:** la imagen arranca el servicio junto a Apache y lo vuelve a arrancar si se para; Apache le pasa `/ws`.
- **Kubernetes (Helm):** el mismo contenedor; el ingress-nginx del chart deja pasar WebSocket tal como llega.
- **Proxmox VE y `deploy/lxc/install.sh`** (en cualquier Debian 12 o posterior o Ubuntu 22.04 o posterior): el script lo instala como el servicio `mudesk-ws` de systemd, con el usuario de Apache, y lo reinicia en cada actualización.

En un VPS nuevo dedicado solo a MuDeskClient, lo más sencillo es `install.sh`: instala Apache, PHP, HTTPS y el servicio WebSocket de una vez (ver el [manual de instalación](INSTALACION.md#14-opción-f-proxmox-ve-un-contenedor-lxc)). No lo uses en un servidor que ya tenga otras webs: desactiva el sitio por defecto de Apache y pone el suyo.

## 2. Servidor propio con Linux o VPS con acceso root

Para un servidor con Debian o Ubuntu en el que MuDeskClient ya funciona por HTTP (por ejemplo, instalado como dice la [opción C del manual de instalación](INSTALACION.md#5-opción-c-en-un-equipo-con-linux-ubuntu-o-debian)). Los ejemplos usan la carpeta de esa opción, `/var/www/html/mudesk`; cámbiala por la tuya.

### 2.1 Comprobar PHP de línea de comandos

El servicio usa el PHP de línea de comandos, que debe ser **la misma versión** que usa la web (la ves en *Administración → Estado → Servidor*, fila PHP):

```bash
php -v
php -m | grep -E '^(pcntl|posix)$'
```

Si `php` no existe, instálalo con `sudo apt install php-cli`. Si el segundo comando muestra `pcntl` y `posix` (Debian y Ubuntu los traen), cada sesión es una copia del servicio y gasta de 5 a 8 MB menos; sin ellos, además, el servicio es un solo proceso, de 240 conexiones como mucho. Si cambiaste ajustes en el `php.ini` de la web (por ejemplo `memory_limit`), cámbialos también en el de línea de comandos (`php --ini` dice cuál es).

### 2.2 Saber con qué usuario funciona PHP

El servicio debe funcionar con el mismo usuario que PHP en la web, porque lee y escribe la misma carpeta `data`. Ese usuario es el dueño de la carpeta:

```bash
stat -c %U /var/www/html/mudesk/data
```

Con Apache y `mod_php` en Debian o Ubuntu es `www-data`. Con PHP-FPM es el `user` de su pool.

### 2.3 Crear el servicio

```bash
sudo nano /etc/systemd/system/mudesk-ws.service
```

Pega esto (cambia la ruta y, si no es `www-data`, el usuario):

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

`LimitCORE=0` evita que deje ficheros de volcado de memoria (la memoria de un proceso tiene las cookies, contraseñas y pantallas de los usuarios); las líneas que le siguen le impiden cambiar los ficheros del sistema y usar dispositivos, los ajustes del núcleo y privilegios. En un contenedor que no pueda darlos (uno LXC sin anidamiento) el servicio no arranca: quita las líneas que siguen a `LimitCORE=0`.

Con Nginx y PHP-FPM en vez de Apache: cambia `apache2.service` por el servicio de PHP-FPM (por ejemplo `php8.3-fpm.service`) si `systemctl show -p PrivateTmp php8.3-fpm` dice `PrivateTmp=yes`; si dice `no`, quita las líneas `JoinsNamespaceOf` y `PrivateTmp`. Guarda (Ctrl+O, Intro), sal (Ctrl+X) y arráncalo:

```bash
sudo systemctl daemon-reload
sudo systemctl enable --now mudesk-ws
systemctl status mudesk-ws
```

Debe decir `active (running)`, y `journalctl -u mudesk-ws` debe mostrar `MuDeskClient WebSocket: listening on 127.0.0.1:8091`.

No tiene un número de conexiones propio. Cada uno de sus procesos acepta 240 (lo que ve una espera del sistema), y en cuanto cada uno tiene 60 arranca otro en el mismo puerto (64 procesos como mucho), para que el bucle de cada uno siga siendo corto y el trabajo se reparta entre los procesadores (uno que lleve cinco minutos sin ninguna se para). Mientras el servidor, o el límite de memoria de su contenedor o de su servicio, tenga menos de 64 MB (o el 2 % de ella, lo que sea mayor) disponibles, las conexiones nuevas se rechazan como ocupado y esas páginas funcionan por HTTP, en vez de arrancar sesiones para las que el sistema tendría que terminar procesos.

### 2.4 Pasarle `/ws` desde el servidor web

La ruta es **la dirección de la página de MuDeskClient seguida de `ws`**: mira la barra de direcciones del navegador. Si es `https://servidor/mudesk/`, la ruta es `/mudesk/ws`; si MuDeskClient es la raíz del sitio (`https://servidor/`), es `/ws`.

Busca tu servidor web, pon su regla y compruébala ([apartado 2.5](#25-comprobar-que-funciona)). No hay que abrir ningún puerto en el cortafuegos: el servicio solo escucha en `127.0.0.1`, y el navegador llega por el mismo HTTPS de siempre ([Puertos y cortafuegos](#puertos-y-cortafuegos)).

#### Apache

1. Activa los módulos:

```bash
sudo a2enmod proxy proxy_http proxy_wstunnel headers
```

2. Añade este bloque dentro del `<VirtualHost *:443>` del sitio (en la opción C, `/etc/apache2/sites-available/default-ssl.conf`), con la ruta de tu página:

```apache
<Location /mudesk/ws>
    ProxyPass ws://127.0.0.1:8091/ws retry=0
    ProxyPreserveHost On
    RequestHeader set X-Forwarded-Proto https
</Location>
```

3. Comprueba la configuración y recarga Apache:

```bash
sudo apachectl configtest && sudo systemctl reload apache2
```

`retry=0`: el servicio se vuelve a probar al momento cuando se ha reiniciado (sin ello, Apache responde 503 hasta un minuto después de que un navegador lo encontrara parado).

#### Nginx

1. Añade esto dentro del bloque `server` con HTTPS del sitio (en Debian y Ubuntu, su fichero está en `/etc/nginx/sites-available/`), con la ruta de tu página: si el sitio sirve la carpeta entera del proyecto, la dirección acaba en `/mudesk/public/` y la ruta es `/mudesk/public/ws`.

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

2. Comprueba la configuración y recarga Nginx:

```bash
sudo nginx -t && sudo systemctl reload nginx
```

Las cabeceras `Upgrade` y `Connection` hacen que Nginx pase el WebSocket, `Host $http_host` conserva la dirección que pidió el navegador (el servicio la compara con la de la página) y los tiempos de 24 horas evitan que corte una sesión larga.

#### OpenLiteSpeed

1. El servicio va con el usuario de OpenLiteSpeed (`nobody` por defecto) y con su PHP. En el [apartado 2.3](#23-crear-el-servicio), usa este fichero en vez del de allí (cambia la ruta y la versión de `lsphp`):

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

2. En su consola WebAdmin (`https://servidor:7080`), *Virtual Hosts → tu sitio → Web Socket Proxy → Add*: *URI* `/mudesk/ws` (con la ruta de tu página) y *Address* `127.0.0.1:8091`. O lo mismo en el `vhconf.conf` del host virtual:

```
websocket /mudesk/ws {
  address                 127.0.0.1:8091
}
```

3. Guarda y pulsa *Graceful Restart* (o `sudo systemctl restart lshttpd`).

Él solo pasa el `Host`, la dirección del cliente y el `https`. Deja *Server Configuration → General Settings → Use Client IP in Header* como viene, o en *Trusted IP Only*; nunca en *Yes*: cualquier navegador podría decir que viene de la dirección que quisiera, en todas las páginas del servidor (ver [HOSTING](HOSTING.md)). La puerta de enlace para Conexión a Escritorio remoto va en un puerto propio: [cómo](#la-puerta-de-enlace-con-openlitespeed-o-litespeed-enterprise).

#### LiteSpeed Enterprise

Lee la configuración de Apache, así que la regla va en el host virtual de Apache del sitio, nunca en `.htaccess`:

```apache
ProxyPass /mudesk/ws ws://127.0.0.1:8091/ws
```

Probado con LiteSpeed Enterprise 6.3.8 leyendo la configuración de Apache en Ubuntu: una sesión por el servicio (todas las actualizaciones de pantalla por él, aún conectada tras ocho minutos sin tocarla), y los `.htaccess` que trae el proyecto dejan accesible solo `public/`, como en Apache. Si `index.php` se descarga en vez de abrirse, LiteSpeed aún no tiene PHP para la configuración de Apache: configúralo antes como dice su documentación. En un servidor con cPanel (sin probar: esto es lo que dice [su documentación](https://docs.litespeedtech.com/lsws/cp/cpanel/websocket-proxy/); como root, con tu usuario de cPanel y tu dominio), esa línea va en `/etc/apache2/conf.d/userdata/ssl/2_4/USUARIO/DOMINIO/mudesk.conf`, y se aplica con:

```bash
/scripts/buildhttpdconf && /usr/local/lsws/bin/lswsctrl restart
```

El servicio, como en el [apartado 2.3](#23-crear-el-servicio), con el usuario con el que funciona PHP ([apartado 2.2](#22-saber-con-qué-usuario-funciona-php); con cPanel, el de tu cuenta) y el PHP de línea de comandos de la misma versión que la web. Compruébalo con el `curl` del [apartado 2.5](#25-comprobar-que-funciona): si no da 101, las sesiones siguen funcionando por HTTP. La puerta de enlace para Conexión a Escritorio remoto va en un puerto propio, como con OpenLiteSpeed: [cómo](#la-puerta-de-enlace-con-openlitespeed-o-litespeed-enterprise). En un hosting compartido con LiteSpeed no se puede ([apartado 5](#5-hosting-compartido)).

#### La puerta de enlace para Conexión a Escritorio remoto

Solo si la activas ([RD-GATEWAY](RD-GATEWAY.md)), y en Apache, Nginx o IIS (la de IIS, en el [apartado 4.2](#42-iis-pasarle-ws-al-servicio), la de XAMPP en el [4.3](#43-xampp-pasarle-ws-al-servicio); con OpenLiteSpeed o LiteSpeed Enterprise, [en un puerto propio](#la-puerta-de-enlace-con-openlitespeed-o-litespeed-enterprise)). Su ruta es siempre `/remoteDesktopGateway/` **en la raíz del sitio**, sea cual sea la ruta de la página, porque es la que piden los clientes de Escritorio remoto. Un segundo bloque como el primero, en Apache:

```apache
<Location /remoteDesktopGateway/>
    ProxyPass ws://127.0.0.1:8091/remoteDesktopGateway/ retry=0
    ProxyPreserveHost On
    RequestHeader set X-Forwarded-Proto https
    SetEnv proxy-prefetch-nonblocking 1
</Location>
```

En Nginx, el mismo bloque `location` de arriba con `location = /remoteDesktopGateway/ {` como primera línea, y cuatro líneas más dentro: `proxy_buffering off;`, `proxy_request_buffering off;`, `client_max_body_size 0;` y `client_body_timeout 24h;` (Nginx termina por defecto un cuerpo de petición que no manda nada en 60 s: el del transporte antiguo, mientras la sesión está quieta). El transporte antiguo de Windows 7 con RDP 8, Windows 8 y 8.1 manda sus paquetes como el cuerpo de una petición que no termina, y recibe los de la puerta de enlace como una respuesta que tampoco: sin esas líneas (y el `SetEnv` de Apache, que necesita `mod_env`, activo de serie) el servidor web los retiene. Los dos se probaron con cada transporte, con Conexión a Escritorio remoto de Windows Server 2022 y de Windows 8.1 hasta la pantalla de inicio de sesión del equipo remoto: Apache 2.4.58 (en Linux, y el de XAMPP en Windows) y nginx 1.24. En Apache, el transporte antiguo necesita además, en el host virtual (no dentro de `<Location>`, donde Apache no lo acepta): `RequestReadTimeout header=20-40,MinRate=500 body=0` y, en otra línea, `Timeout 1200`: el ritmo de serie de Debian termina a los 10 s un cuerpo de petición más lento que 500 bytes por segundo, como el del transporte antiguo, y el `Timeout` de Apache (300 s en Debian, 60 s de serie en los demás) uno que no manda nada durante ese tiempo, como puede pasar 15 minutos en una sesión en la que nadie escribe. La primera línea quita el límite a todas las páginas del sitio, no solo a la de la puerta de enlace: un cuerpo de petición enviado byte a byte ocupa entonces un proceso de Apache mientras siga llegando (`Timeout` solo termina uno que no manda nada), y unos cientos dejan el sitio sin procesos. Así que añádelas solo si usan la puerta de enlace clientes anteriores a Windows 10 (Windows 10 y posteriores, y FreeRDP, usan el transporte WebSocket, que no las necesita), o da a la puerta de enlace un host virtual propio (otro nombre u otro puerto) con esas líneas. La imagen Docker y `deploy/lxc/install.sh` mantienen los valores de Debian salvo que se les diga: `MUDESK_GATEWAY_OLDER_TRANSPORT=1` (Docker, Compose; `olderTransport: true` en el chart de Helm) o `install.sh --older-transport` (indicado de nuevo en cada actualización).

##### La puerta de enlace con OpenLiteSpeed o LiteSpeed Enterprise

OpenLiteSpeed y LiteSpeed Enterprise rechazan con un 400 los métodos que usan los clientes de Escritorio remoto (`RDG_OUT_DATA`, `RDG_IN_DATA`), antes de mirar ninguno de sus ajustes. Por eso el propio servicio WebSocket (Linux) atiende la puerta de enlace, por HTTPS en un puerto propio, el 8443, con el certificado del sitio, y LiteSpeed sigue con la página; no hace falta otro servidor web. **El puerto se abre solo** en cuanto un administrador ha abierto la página por su dirección `https://` con la puerta de enlace activada, y los archivos .rdp llevan entonces el nombre de la página con ese puerto. El servicio busca el certificado de ese nombre, y solo usa uno cuya clave sea la suya, en la copia que hacen estos pasos, en la configuración de OpenLiteSpeed, en la de Apache (la que lee LiteSpeed Enterprise, también con cPanel) y en `/etc/letsencrypt/live`. Va primero uno de una autoridad de confianza y, de los demás, los últimos son los de la carpeta de otro usuario. Si el sitio tiene uno que no se puede leer, o cuya clave no se puede leer, no se usa en su lugar otro que no sea de confianza, salvo la copia que hacen estos pasos. El servicio sabe que es el del sitio por el nombre del sitio en su ruta, con `www.` o sin él (como lo ponen certbot y cPanel), o, si lo que no se puede leer es solo la clave, porque lo dio una autoridad de confianza. Uno en una ruta sin ese nombre, o en la carpeta de otro usuario, no lo distingue de los de otros sitios: entonces puede usarse, si se puede leer, un certificado autofirmado con el nombre del sitio, quizá de otro cliente del servidor. *Administración → Ajustes* dice, en la puerta de enlace, que el puerto está abierto y con qué certificado (también si este servidor no confía en él), o por qué no puede estarlo. No se abre solo con otro servidor web, ni por una visita a través de un proxy (que tampoco lo cierra: quien entra directo al servidor lo sigue usando), ni con `public_url` o `gateway_url` en `config.php` (los archivos .rdp dan esa dirección: una puerta de enlace detrás de otro servidor web sigue como estaba); se cierra al desactivar la puerta de enlace, o con `'gateway_tls' => false` en `config.php`. Lo que queda por hacer a mano es dejar que el servicio lea la clave (pasos 1 a 4; ninguno si *Ajustes* ya dice que el puerto está abierto) y abrir el cortafuegos (paso 6):

1. El servicio tiene que leer el certificado del sitio y su clave, que solo puede leer root. Una copia de los dos en un archivo, que solo leen root y el servicio (no el PHP del sitio), hecha de nuevo en cada renovación. Como root, un grupo para ello y un script que certbot ejecuta tras cada renovación (los archivos ejecutables de esa carpeta, una vez por cada certificado que renueva, con `RENEWED_LINEAGE` en su carpeta: [su documentación](https://eff-certbot.readthedocs.io/en/stable/using.html#renewing-certificates)):

```bash
sudo groupadd --system mudesk-gateway
sudo mkdir -p /etc/letsencrypt/renewal-hooks/deploy
sudo nano /etc/letsencrypt/renewal-hooks/deploy/mudesk-gateway.sh
```

2. Pega esto, con tu dominio en su segunda línea:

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

3. Hazlo ejecutable y ejecútalo una vez ahora, con tu dominio:

```bash
sudo chmod 755 /etc/letsencrypt/renewal-hooks/deploy/mudesk-gateway.sh
sudo RENEWED_LINEAGE=/etc/letsencrypt/live/rdp.example.com /etc/letsencrypt/renewal-hooks/deploy/mudesk-gateway.sh
```

4. En el archivo del servicio (el de [OpenLiteSpeed](#openlitespeed), o el del [apartado 2.3](#23-crear-el-servicio) con LiteSpeed Enterprise), bajo `[Service]`, estas dos líneas en lugar de su línea `Group=`, con el grupo que tenía esa en la segunda (aquí el de OpenLiteSpeed). Ese grupo es entonces el propio del servicio, y ningún otro programa de su usuario lo tiene: así el PHP del sitio, que corre también como ese usuario, no puede leer la clave, ni en el archivo ni en la memoria del servicio (donde el sistema deja que los programas de un usuario lean la de los otros: `kernel.yama.ptrace_scope` 0). En un servidor donde ese usuario también puede cambiar los archivos de la aplicación (el de una cuenta de cPanel), su PHP puede cambiar lo que ejecuta el servicio: la clave está tan segura como esa cuenta.

```ini
Group=mudesk-gateway
SupplementaryGroups=nogroup
```

5. Solo para otro puerto u otro certificado, o con `public_url` puesta (los archivos dan entonces su nombre): en el `config.php` de MuDeskClient, lo que tiene que usar (aquí su clave va en el mismo archivo). Solo con otro puerto, `'gateway_tls' => ['listen' => '0.0.0.0:9443']`, el certificado se busca como arriba, para el nombre de `gateway_url` o de `public_url` si hay una puesta, y sea cual sea el servidor web de la página:

```php
'gateway_tls' => ['cert' => '/etc/mudesk-gateway/gateway.pem', 'listen' => '0.0.0.0:8443'],
```

6. Reinicia el servicio, y abre el puerto 8443 en el cortafuegos del servidor ([sus órdenes](#puertos-y-cortafuegos)):

```bash
sudo systemctl daemon-reload && sudo systemctl restart mudesk-ws
journalctl -u mudesk-ws -n 5
```

Con la puerta de enlace activada, y la página abierta por un administrador, tiene que mostrar `MuDeskClient gateway: HTTPS on 0.0.0.0:8443, to the WebSocket service at 127.0.0.1:8091`; si dice que no encuentra un certificado, o que no puede leerlo (nombra los archivos), revisa los pasos 3 y 4 (la clave no puede tener contraseña): lo intenta de nuevo solo, cada 5 minutos como mucho. El puerto tiene que ser mayor que 1023 (el servicio no tiene privilegios para tomar uno menor) y no el de LiteSpeed. El certificado se lee de nuevo en cada conexión: uno renovado se usa enseguida, sin reiniciar nada. Con otra herramienta que no sea certbot, haz que escriba el mismo archivo tras cada renovación. Si ya pusiste un Nginx pequeño delante de la puerta de enlace con `gateway_url` (como decía la guía de MuDeskClient 1.5.0), sigue funcionando y no se abre ningún puerto; `gateway_url`, si está, es la dirección que llevan los archivos.

Probado con la 1.6.0 en OpenLiteSpeed 1.9.5 y en LiteSpeed Enterprise 6.3.8 (con una configuración de Apache, como la da cPanel), cada uno en WSL con PHP 8.3, los pasos de arriba tal cual (también el 5) y el servicio como `nobody` con ese grupo (con `setpriv`; la CI los hace con systemd): LiteSpeed siguió respondiendo 400 a `RDG_OUT_DATA`; la página dio el archivo .rdp con su propio nombre en el puerto 8443, sin firmar; FreeRDP 3 pasó por ese puerto hasta la sesión en Windows Server 2022; y un certificado renovado con el script se sirvió desde la conexión siguiente, con el mismo proceso del servicio. El puerto que se abre solo, sin el paso 5, en ese OpenLiteSpeed: abierto 2 s después de que un administrador activara la puerta de enlace, con el certificado de la configuración de OpenLiteSpeed; con una clave que solo lee root, *Ajustes* dijo que no se podía leer, y se abrió una vez hechos los pasos 1 a 4 y reiniciado el servicio; cerrado en menos de un segundo al apagar la puerta de enlace. Lo mismo en ese LiteSpeed Enterprise, con la configuración que su instalador da a un servidor con cPanel y una de Apache con la disposición de cPanel (el certificado y la clave de cada sitio en un solo archivo, con sitios de otros clientes), pero sin cPanel: abierto en unos 2 s desde que un administrador activó la puerta de enlace, o abrió la página con ella ya activada; FreeRDP 3 pasó por él, con el archivo .rdp de la página, hasta el escritorio de Windows Server 2022; un certificado renovado en ese archivo se sirvió desde la conexión siguiente; y un usuario que no es administrador ni lo abrió ni cambió su certificado, tampoco con cabeceras `Host` y `X-Forwarded-Host` falsas, ni la visita de un administrador a través de un proxy (Nginx). Conexión a Escritorio remoto de Windows Server 2022 y de Windows 8.1 por ese puerto: en [RD-GATEWAY](RD-GATEWAY.md#un-certificado-autofirmado).

### 2.5 Comprobar que funciona

Desde cualquier equipo, con la dirección de tu página en los dos sitios (`-k` acepta un certificado autofirmado; en Windows, escribe `curl.exe` en PowerShell):

```bash
curl -k -i --http1.1 --max-time 3 -H "Connection: Upgrade" -H "Upgrade: websocket" -H "Sec-WebSocket-Version: 13" -H "Sec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==" -H "Origin: https://servidor" https://servidor/mudesk/ws
```

La primera línea debe ser `HTTP/1.1 101 Switching Protocols` (si no, ver el [apartado 8](#8-problemas-frecuentes)). Después, en el navegador: recarga la página (solo prueba el servicio al abrirse), abre una sesión nueva y mira el indicador de calidad de su barra (`fps · ms · KB/s`). Con WebSocket la latencia sale como **«– ms»** (una raya: la entrada no recibe respuestas que medir); por HTTP sale un número. También lo dicen las herramientas del navegador (F12 → *Red*, filtro **WS**: una conexión a `ws` con estado 101). Los administradores lo ven además arriba en todas las páginas: un rayo, tachado cuando las sesiones de este navegador no van por el servicio; su texto (al pasar el ratón, o con un clic, que lo comprueba de nuevo) dice por qué.

## 3. Servidor administrado

Si el servidor lo gestiona tu proveedor y no tienes acceso root, el servicio y la regla del proxy los tiene que poner él. Puedes enviarle esto, con tus rutas:

> Necesito un servicio permanente para mi aplicación MuDeskClient:
> 1. Ejecutar `php /RUTA/tools/ws-server.php` como servicio (systemd o similar), que se vuelva a arrancar si falla, con el mismo usuario del sistema y la misma versión de PHP que usa mi sitio. Escucha solo en 127.0.0.1:8091.
> 2. Pasar las conexiones WebSocket de `https://MI-SITIO/RUTA-DE-LA-PAGINA/ws` a `127.0.0.1:8091` (Apache: `mod_proxy_wstunnel` con `ProxyPass ws://127.0.0.1:8091/ws retry=0`; Nginx: `proxy_pass` con las cabeceras `Upgrade` y `Connection`; OpenLiteSpeed: *Web Socket Proxy*), conservando la cabecera `Host`, añadiendo `X-Forwarded-For` y `X-Forwarded-Proto: https`, y con tiempos de espera de horas.
> 3. No hay que abrir ningún puerto: todo va por el HTTPS del sitio. Las instrucciones completas están en docs/es/WEBSOCKET.md.

En los paneles de control cada versión de PHP tiene su propio ejecutable, y PHP suele funcionar con el usuario de tu suscripción, no con `www-data`: el proveedor sabe cuáles son. En Plesk, la regla de Nginx del [apartado 2.4](#24-pasarle-ws-desde-el-servidor-web) puede ir en *Configuración de Apache y nginx → Directivas adicionales de nginx* del dominio, pero el servicio sigue necesitando al proveedor. Si el proveedor no permite procesos permanentes, MuDeskClient sigue funcionando igual por HTTP.

## 4. Windows: IIS o XAMPP

**La forma fácil**, con MuDeskClient ya funcionando en XAMPP o IIS:

1. En la carpeta de MuDeskClient (por ejemplo `C:\xampp\htdocs\mudesk`), abre `tools`, luego `windows`, y haz doble clic en **`INSTALL.cmd`**. Responde *Sí* cuando Windows pida permiso (si dice que ha protegido tu PC, *Más información → Ejecutar de todas formas*).
2. Dice lo que ha encontrado y lo que va a hacer. Responde **S**.
3. Si arrancas Apache desde el panel de XAMPP, te pide que pulses *Stop* y *Start* al lado de Apache.

Termina con *Listo: el servicio funciona*: recarga la página de MuDeskClient. Eso es todo. Vuelve a hacer doble clic para **actualizarlo** o **quitarlo**.

Encuentra él solo el servidor web y su PHP, activa la extensión `sockets` de PHP, instala el servicio, añade la regla del servidor web y comprueba que el servicio responde a través de él. Si otros usuarios del equipo pudieran cambiar PHP o MuDeskClient, o leer sus datos, los deja solo a los administradores (lo dice antes; los demás proyectos de `htdocs` se quedan como están). Al lado de cada fichero de configuración que cambia queda una copia (`.before-mudeskclient`), y si Apache no arranca con la regla nueva, su configuración vuelve a como estaba. En IIS, el sitio necesita HTTPS y dos complementos de Microsoft, URL Rewrite y Application Request Routing: si falta alguno, te da su enlace. No cubre una regla que envíe `X-MuDesk-Proxy` (está `data/run/proxy-asked-service`, o `config.php` tiene `proxy_secret`) ni la puerta de enlace para Conexión a Escritorio remoto: para eso, los apartados de abajo.

El resto de este apartado es lo que hace, con detalle, y cómo hacerlo a mano.

En Windows el servicio funciona como un servicio de Windows de verdad, **MuDeskClient WebSocket**: arranca con Windows, Windows lo vuelve a arrancar si falla, y pararlo termina las sesiones abiertas como si su navegador se fuera. Su programa es pequeño y su código fuente está en el proyecto (`tools/windows/MuDeskClientWebSocket.cs`): el instalador lo compila con el compilador de C# del .NET Framework que Windows ya trae, así que no se descarga nada. Funciona con una cuenta propia (`NT SERVICE\MuDeskClientWebSocket`), que puede leer la aplicación y PHP y cambiar solo la carpeta `data`. Probado como servicio en Windows Server 2022 con IIS y con el Apache de XAMPP, y en una consola en Windows 11 con el Apache de XAMPP.

No tiene un número de conexiones propio: las acepta mientras el equipo tenga memoria para ellas. PHP para Windows espera a 256 sockets como mucho a la vez (un límite fijado al compilar PHP: ningún ajuste de `php.ini` lo cambia, y no se puede subir sin compilar PHP uno mismo), así que el servicio usa varios PHP, cada uno con un centenar de conexiones, y arranca otro cuando los que tiene se van llenando (64 PHP como mucho, y para uno que lleve cinco minutos sin ninguna). Cada uno de esos PHP mantiene la memoria de sus conexiones por debajo de su propio `memory_limit`: muchas conexiones lentas a la vez van más despacio, nunca lo hacen fallar. Mientras al equipo le queden menos de 256 MB (o el 5 %) de su límite de memoria confirmada, o menos de 64 MB (o el 2 %) de memoria libre, lo que sea mayor en cada caso, las conexiones nuevas se rechazan como ocupado y esas páginas funcionan por HTTP. Probado con 250 conexiones a la vez.

### 4.1 Instalar el servicio

A mano, desde PowerShell **como administrador**, en la carpeta de MuDeskClient, con la ruta del PHP que usa la web (con XAMPP, `C:\xampp\php\php.exe`):

```powershell
powershell -ExecutionPolicy Bypass -File tools\windows\install-websocket-service.ps1 -Php C:\PHP\php.exe
```

Primero comprueba que solo los administradores (y el propio Windows) pueden cambiar PHP (su carpeta, `ext`, sus DLL y su `php.ini`) y las carpetas de la aplicación: el servicio ejecuta lo que hay ahí, así que otra cuenta que pudiera cambiarlos ejecutaría código como el servicio. Lo que `php.ini` hace cargar o ejecutar a PHP se comprueba igual, leído del archivo sin ejecutar PHP: la carpeta de extensiones (`extension_dir`; si no hay ninguna, PHP para Windows usa `C:\php\ext`, que cualquier usuario puede crear donde no hay `C:\php`, así que ponla en la carpeta `ext` de PHP), las extensiones dadas con su ruta, `auto_prepend_file`, `auto_append_file` y `opcache.file_cache`, también en un `php.ini` que nombren `PHPRC` o `PHP_INI_SCAN_DIR` del equipo. Uno nombrado que no existe, o dado con una variable (`${...}`), también lo para. Si otra cuenta puede cambiar algo de esto, se para y muestra los comandos `icacls` que lo arreglan (un XAMPP en `C:\xampp`, que de serie puede cambiar cualquier usuario que entre, los necesita también para `C:\xampp` y `C:\xampp\htdocs`, y su carpeta de datos fuera del alcance de los demás usuarios). Comprueba también que nadie salvo los administradores puede renombrar, borrar o apropiarse de ninguna carpeta por encima de PHP, de la aplicación o de la carpeta de datos (quien pudiera pondría carpetas suyas en su lugar), y que la carpeta de datos no está abierta a todos los usuarios, a todos los sitios web ni a otro grupo así (Usuarios, Usuarios autentificados, Todos, IIS_IUSRS, IUSR, los usuarios del dominio): su `secret.php` guarda las claves. En IIS, da la carpeta de datos a la cuenta propia del grupo de aplicaciones, no a IUSR ni a IIS_IUSRS. Con `-Repair -WebAccount <la cuenta del servidor web>` corrige esos permisos él mismo, como se lo pide `INSTALL.cmd` (nunca a través de un enlace, ni en la carpeta personal de un usuario, ni los permisos de la propia unidad). Comprueba también que PHP es 8.1 o posterior con OpenSSL y su extensión `sockets` (`extension=sockets` en su `php.ini`; PHP para Windows la trae): con ella, los puertos de este equipo que el servicio usa por dentro quedan enlazados de forma que ninguna otra cuenta pueda compartirlos, y cada sesión toma ella misma la conexión de su navegador (*Nada en medio cuando la sesión ya va*, al principio). Después compila el programa en `%ProgramFiles%\MuDeskClient\WebSocket` (si se ejecuta otra vez para actualizarlo, el que ya está solo se para cuando el nuevo está hecho y comprobado), crea el servicio (arranque automático; se vuelve a arrancar 5 s después de un fallo, 10 s después del segundo y un minuto después de los siguientes) sin más privilegio que el básico y con un token restringido (solo escribe donde puede su propia cuenta), da a su cuenta sus permisos y lo arranca. Debe terminar con `MuDeskClient WebSocket installed and running: Taking connections on 127.0.0.1:8091, given to its PHPs (...)`. Si PHP necesita otro `php.ini` que el que está junto a `php.exe`, añade `-PhpIni C:\PHP\php.ini`. Si `config.php` pone su propia `data_dir`, da esa carpeta con `-DataDir` (el instalador no ejecuta el PHP de la aplicación como administrador para saberla); no puede ser un enlace, una carpeta compartida, la raíz de una unidad, la carpeta de la aplicación ni una dentro de Windows o de Archivos de programa. Sus mensajes van a *Visor de eventos → Registros de Windows → Aplicación*, origen **MuDeskClient WebSocket**.

### 4.2 IIS: pasarle `/ws` al servicio

IIS necesita tres piezas, todas de Microsoft:

- La característica **Protocolo WebSocket**: `Install-WindowsFeature Web-WebSockets` en Windows Server; en Windows 10 u 11, *Activar o desactivar las características de Windows → Internet Information Services → Servicios World Wide Web → Características de desarrollo de aplicaciones → Protocolo WebSocket*.
- **URL Rewrite** y **Application Request Routing**, de iis.net (cada una es un instalador pequeño).

Después, desde PowerShell como administrador (cambia `Default Web Site/mudesk` por tu sitio y tu aplicación, y `^public/ws$` por `^ws$` si el sitio apunta a `public/` directamente):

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

Para la puerta de enlace para Conexión a Escritorio remoto ([RD-GATEWAY](RD-GATEWAY.md)), una segunda regla en el **sitio** (su raíz, no la aplicación), después de los comandos de arriba:

```powershell
$app = 'Default Web Site'; $r = "system.webServer/rewrite/rules/rule[@name='MuDeskClient RD Gateway']"
Add-WebConfigurationProperty -PSPath $ah -Location $app -Filter system.webServer/rewrite/rules -Name . -Value @{ name = 'MuDeskClient RD Gateway'; stopProcessing = 'True' }
Set-WebConfigurationProperty -PSPath $ah -Location $app -Filter "$r/match" -Name url -Value '^remoteDesktopGateway/$'
Add-WebConfigurationProperty -PSPath $ah -Location $app -Filter "$r/conditions" -Name . -Value @{ input = '{HTTPS}'; pattern = '^on$' }
Add-WebConfigurationProperty -PSPath $ah -Location $app -Filter "$r/serverVariables" -Name . -Value @{ name = 'HTTP_X_FORWARDED_PROTO'; value = 'https' }
Set-WebConfigurationProperty -PSPath $ah -Location $app -Filter "$r/action" -Name type -Value Rewrite
Set-WebConfigurationProperty -PSPath $ah -Location $app -Filter "$r/action" -Name url -Value 'http://127.0.0.1:8091/remoteDesktopGateway/'
```

Para los clientes de Windows 7, 8 y 8.1 (el transporte antiguo, de dos conexiones), un ajuste más: que ARR pase las respuestas de la puerta de enlace según llegan (por defecto retiene entera una respuesta troceada, en todo el servidor):

```powershell
Set-WebConfigurationProperty -PSPath $ah -Filter system.webServer/proxy -Name bufferChunkedResponses -Value False
```

El cliente de Windows 8.1 manda sus paquetes como un solo cuerpo de petición troceado, que el límite de 30 MB de IIS no detiene (pasaron 60 MB). A un cliente que anunciara la longitud de su cuerpo sí lo rechazaría; si uno de Windows 7 u 8 no conecta, deja que la ruta de la puerta de enlace acepte cualquier longitud:

```powershell
Set-WebConfigurationProperty -PSPath $ah -Location 'Default Web Site/remoteDesktopGateway' -Filter system.webServer/security/requestFiltering/requestLimits -Name maxAllowedContentLength -Value ([uint32]4294967295)
```

Aun así, ARR retiene unos 10 s los primeros 10 bytes de la respuesta de la puerta de enlace, así que esos clientes tardan más en conectar que a través de Apache o nginx: el de Windows 8.1 mandó su segunda conexión de 21 a 36 s después de la primera (la puerta de enlace la espera hasta 60 s; medido con la 1.5.0, IIS 10 con ARR en Windows Server 2022 y el cliente de Windows Server 2012 R2, que es el de Windows 8.1). Windows 10 y posteriores, y FreeRDP, usan el transporte WebSocket, que no necesita nada de esto. El límite de IIS de 120 s para una conexión por la que no pasa nada (`connectionTimeout`) no corta ningún transporte: Conexión a Escritorio remoto manda a la puerta de enlace una señal de vida cada minuto (visto con las de Windows Server 2012 R2 y 2022, cada una más de seis minutos sin tocarla).

Un servidor con el rol **Puerta de enlace de Escritorio remoto** del propio Windows no puede tenerla: ese rol se queda la ruta para él, antes que IIS.

Las reglas quedan en la configuración propia de IIS (`applicationHost.config`), así que actualizar MuDeskClient no las quita. Activar el proxy de ARR es para todo el servidor: las reglas de reescritura de cualquier sitio pueden entonces mandar peticiones a otras direcciones, y `bufferChunkedResponses` (arriba, solo para el transporte antiguo) cambia cómo se pasan todas las respuestas del proxy; en un servidor con otros sitios, revisa sus reglas. ARR conserva el `Host` que pidió el navegador (el servicio lo compara con la dirección de la página) y da la dirección del cliente en `X-Forwarded-For`, que el servicio acepta de un proxy de su propio equipo: no hay nada que añadir a `config.php` (`trusted_proxies` es para un proxy delante de IIS). En un servidor en el que otros inician sesión (un servidor de Escritorio remoto), mejor deja el servicio apagado (mira [SECURITY](../../SECURITY.es.md)); si aun así lo usas ahí, haz también que las reglas envíen el texto de `data/proxy-service.php` en la variable de servidor `HTTP_X_MUDESK_PROXY`, como `HTTP_X_FORWARDED_PROTO` arriba (mira *Proxy inverso / CDN* en [HOSTING](HOSTING.md#servidor-web)): sin él, cualquiera de sus programas podría conectarse como este proxy con cualquier dirección.

### 4.3 XAMPP: pasarle `/ws` al servicio

En `C:\xampp\apache\conf\httpd.conf`, quita el `#` delante de `LoadModule proxy_module`, `LoadModule proxy_http_module`, `LoadModule proxy_wstunnel_module` y `LoadModule headers_module`, y añade esto al final (con la ruta de tu página):

```apache
<Location /mudesk/ws>
    ProxyPass ws://127.0.0.1:8091/ws retry=0
    ProxyPreserveHost On
    RequestHeader set X-Forwarded-Proto https
</Location>
```

Si MuDeskClient se abre por `http://` sin más (solo en `localhost`), quita la línea `RequestHeader`. Para la puerta de enlace para Conexión a Escritorio remoto ([RD-GATEWAY](RD-GATEWAY.md)), añade también al final el bloque `/remoteDesktopGateway/` del [apartado de la puerta de enlace](#la-puerta-de-enlace-para-conexión-a-escritorio-remoto), con la línea `RequestHeader` (la puerta de enlace necesita HTTPS) y, solo si la usan clientes anteriores a Windows 10, `Timeout 1200` en una línea propia después del bloque: XAMPP viene sin `mod_reqtimeout`, así que no necesita la línea `RequestReadTimeout`. Si el HTTPS de XAMPP no está en el puerto 443, no hay que indicar nada más: los archivos .rdp dan la dirección de la página con su puerto. Probado con XAMPP 8.2.12 (Apache 2.4.58) en Windows Server 2022, en un puerto distinto del 443: Conexión a Escritorio remoto de Windows Server 2022 y de Windows 8.1 llegaron a través de él a la pantalla de inicio de sesión del equipo remoto. Reinicia Apache desde el panel de XAMPP.

### 4.4 Comprobar, actualizar y quitar

- Compruébalo con el `curl` del [apartado 2.5](#25-comprobar-que-funciona) (`curl.exe` en PowerShell) y con el «– ms» del indicador de la sesión.
- *services.msc* lo muestra como **MuDeskClient WebSocket**. Después de actualizar MuDeskClient, otra vez `INSTALL.cmd`, o `Restart-Service MuDeskClientWebSocket` (lo mismo que en Linux, [apartado 7](#7-actualizar-reiniciar-o-desactivar)).
- Para quitarlo: otra vez `INSTALL.cmd` (quita también la regla), o el mismo script con `-Uninstall` (también quita los permisos de su cuenta y su origen de eventos).
- Cada versión trae además el programa compilado (`MuDeskClientWebSocket.exe`) y su `SHA256SUMS`. El instalador solo lo usa si se le da con `-Exe` (para un Windows sin el compilador de C#): con un `SHA256SUMS` a su lado (o al lado del script), solo si es el programa que nombra ese archivo, y si no, no instala nada; sin él, muestra su SHA-256 para que lo compares con el de la versión. Sin `-Exe` lo compila desde el código fuente, así que lo que funciona es siempre lo que dice el código.

## 5. Hosting compartido

Un hosting compartido no permite servicios permanentes ni reglas de proxy, así que no se puede activar. No hace falta: todo funciona por HTTP. Si se quedan cortos los procesos a la vez, ver *Procesos y límites* en [HOSTING](HOSTING.md#procesos-y-límites).

## 6. Un proxy delante

Si delante de MuDeskClient hay otro proxy (un CDN, el proxy inverso de un NAS o de un router, un balanceador), también tiene que dejar pasar WebSocket en la ruta `ws` (las cabeceras `Upgrade` y `Connection`) y permitir conexiones de horas. Si no lo hace, la página usa HTTP sin más, y solo lo ven los administradores (el rayo tachado). Compruébalo con el `curl` del [apartado 2.5](#25-comprobar-que-funciona) contra la dirección pública. Ese proxy debe estar en `trusted_proxies` de `config.php`, como por HTTP (ver *Proxy inverso / CDN* en [HOSTING](HOSTING.md#servidor-web)).

## 7. Actualizar, reiniciar o desactivar

- **Después de actualizar MuDeskClient**, reinicia el servicio (`sudo systemctl restart mudesk-ws`; en Windows, `Restart-Service MuDeskClientWebSocket`), mejor cuando no haya nadie conectado: parar el servicio termina sus sesiones abiertas como si su navegador se fuera, y la página vuelve a conectar sola tras una pausa (por HTTP si el servicio aún no ha vuelto). Sin reiniciarlo, un servicio de 1.4.0 o anterior no toma ninguna sesión (van todas por HTTP); uno posterior funciona igual en Linux, pero cada sesión arranca un PHP nuevo y gasta algo más de memoria; en Windows cada sesión arranca siempre un PHP propio. `install.sh` lo reinicia solo; en Docker, el contenedor nuevo ya lo trae.
- **Para desactivarlo**, pon `'websocket' => false` en `config.php`: la página deja de probarlo, y el servicio lo ve en un segundo: no acepta conexiones nuevas, sus sesiones abiertas terminan como si su navegador se fuera, y después acaba como terminado (código de salida 0: ni systemd ni Windows lo vuelven a arrancar). Con systemd, además, `sudo systemctl disable --now mudesk-ws`; en Windows, la desinstalación del [apartado 4.4](#44-comprobar-actualizar-y-quitar).
- **Un error guardado en `config.php`** con el servicio en marcha (un valor que no vale, una carpeta de datos que no está) no lo para: sigue con la configuración que tenía y lo dice en su registro. Si arranca con él, dice qué está mal y termina.
- **Otro puerto:** si el 8091 está ocupado, cámbialo en `websocket_listen` de `config.php` (por ejemplo `'127.0.0.1:8092'`) y en la regla del proxy, y reinicia el servicio.

## 8. Problemas frecuentes

| Lo que pasa | Por qué | Solución |
|---|---|---|
| `curl` da `404` o la página de inicio | La regla del proxy no está, o su ruta no es la de la página | Revisa la ruta del [apartado 2.4](#24-pasarle-ws-desde-el-servidor-web) (IIS: el `match` de la regla del [apartado 4.2](#42-iis-pasarle-ws-al-servicio)) y recarga el servidor web |
| `curl` da `400` | Las cabeceras `Upgrade` y `Connection` no llegan al servicio, o la petición le llega como HTTP/1.0 | Nginx: las líneas `proxy_http_version`, `Upgrade` y `Connection` del [apartado 2.4](#24-pasarle-ws-desde-el-servidor-web); un proxy delante: [apartado 6](#6-un-proxy-delante) |
| `curl` da `403` | El `Host` no llega igual (falta `ProxyPreserveHost On`, `Host $http_host` o el `preserveHostHeader` de ARR), falta `X-Forwarded-Proto: https` (o su `X-MuDesk-Proxy`: con `proxy_secret` en `config.php`, o una vez que la regla lo ha enviado, `data/run/proxy-asked-service`), o el `Origin` no es la dirección de la página | Revisa las líneas del bloque del proxy y el `Origin` del `curl` |
| `curl` da `502` o `503` | El servicio no está en marcha (un `503` también mientras rechaza las conexiones nuevas como ocupado, con poca memoria libre: [apartado 2.3](#23-crear-el-servicio), [apartado 4](#4-windows-iis-o-xampp)) | `systemctl status mudesk-ws` y `journalctl -u mudesk-ws`; en Windows, *services.msc* y el registro de eventos del [apartado 4.1](#41-instalar-el-servicio) |
| El registro dice `websocket_listen (…) must be an address of this computer only` | Otra dirección en `websocket_listen` (Windows) | `127.0.0.1:<puerto>` en `websocket_listen` |
| El registro dice `cannot listen on 127.0.0.1:8091` | Otro programa usa ese puerto (en Windows, el registro dice cuál) | Otro puerto en `websocket_listen` y en la regla del proxy ([apartado 7](#7-actualizar-reiniciar-o-desactivar)) |
| La página no se abre desde otro equipo, o Conexión a Escritorio remoto no llega a la puerta de enlace en el puerto 8443 | Un cortafuegos, no el servicio | [Puertos y cortafuegos](#puertos-y-cortafuegos) |
| Errores de permisos en `data` | El servicio funciona con otro usuario | Linux: el usuario del [apartado 2.2](#22-saber-con-qué-usuario-funciona-php) en `User=` y `Group=`; Windows: vuelve a instalarlo (da a su cuenta los permisos) |
| Las sesiones se cortan a los pocos minutos | Un tiempo de espera del proxy | Tiempos de horas (`proxy_read_timeout`, el proxy de delante); el servicio manda una señal cada 2 s, que reinicia la mayoría de esperas por inactividad |
| `curl` contra el servidor da 101, pero las sesiones van por HTTP | Un proxy delante no deja pasar WebSocket (repite el `curl` contra la dirección pública), o uno de los procesos del servicio ya tiene 60 conexiones desde esa dirección, o ha arrancado 120 sesiones desde ella en el último minuto (600 desde todas) | [Apartado 6](#6-un-proxy-delante); pasados esos límites, las sesiones van por HTTP |

## 9. macOS

Dos formas, las dos con el servicio ya activado: elige una.

**Instalado en el Mac** (arranca con el Mac):

1. Si no tienes Homebrew, instálalo con la orden que da [brew.sh](https://brew.sh).
2. Descarga el zip de MuDeskClient de su [última versión](https://github.com/miguelenred/mudeskclient/releases/latest) y ábrelo: aparece su carpeta.
3. Abre **Terminal**, escribe `bash` y un espacio, arrastra a la ventana el fichero `install.sh` de la carpeta `deploy/macos` y pulsa Intro. Te pide la contraseña del Mac.

Termina mostrando la dirección, `https://localhost:8443/`, y el código de instalación. Para **actualizarlo**, lo mismo con el zip de la versión nueva (tus datos y `config.php` se quedan). Para **quitarlo**, la misma orden con ` --uninstall` al final (tus datos se quedan en `/opt/mudeskclient/app/data`).

Instala PHP y Apache desde Homebrew, pone MuDeskClient en `/opt/mudeskclient` y crea dos servicios de `launchd`, `es.miguelenred.mudeskclient.web` (un Apache propio, con HTTPS en el puerto 8443) y `es.miguelenred.mudeskclient.ws` (el servicio WebSocket), los dos con la cuenta del servidor web del Mac, `_www`, nunca como root. No toca el Apache del propio Mac ni los sitios que tengas. Sus registros están en `/opt/mudeskclient/logs`. Tu propio certificado: `cert.pem` y `key.pem` en `/opt/mudeskclient/tls`, y ejecuta otra vez el instalador. Con el firewall del Mac activado, otros equipos entran cuando le añades el `httpd` de Homebrew (el instalador dice dónde). En un Mac cada sesión es un PHP arrancado para ella en vez de una copia del servicio, un solo proceso acepta 240 conexiones como mucho y no se comprueba la memoria que queda. Los Mac de GitHub, uno con procesador de Apple y otro de Intel, lo instalan, lo usan y lo quitan con cada cambio del código.

**Con Docker Desktop:**

1. Instala [Docker Desktop](https://www.docker.com/products/docker-desktop/), ábrelo y, en *Settings → General*, marca *Start Docker Desktop when you sign in*.
2. En **Terminal**, la orden de la [opción D del manual de instalación](INSTALACION.md#12-opción-d-docker-para-probarlo-o-en-un-servidor-con-docker).
3. Abre `https://localhost:8443/`. Si macOS pregunta si Docker puede buscar dispositivos en tu red local, permítelo: sin eso no llega a tus equipos.

Con Docker Desktop todos los navegadores de la red llegan con la misma dirección, así que una lista de clientes permitidos no los distingue, ni tampoco los bloqueos de inicio de sesión por dirección. De cualquier forma, un Mac que se pone en reposo para las sesiones abiertas.
