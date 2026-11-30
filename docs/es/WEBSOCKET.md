# WebSocket: por qué activarlo y cómo

[English](../WEBSOCKET.md)

MuDeskClient trae un servicio WebSocket propio y opcional para servidores con Linux y con Windows. Con él, el flujo de cada sesión y su teclado y ratón van por una sola conexión abierta, en vez de por peticiones HTTP. La página lo prueba al abrirse y lo usa solo si responde; si no, todo va por HTTP como siempre, con las mismas funciones. Este manual explica por qué conviene activarlo y cómo hacerlo según dónde esté instalado MuDeskClient. La referencia técnica está en [HOSTING](HOSTING.md#websocket-opcional).

## Por qué recomiendo activarlo

- **El teclado y el ratón llegan antes.** Por HTTP, cada envío de teclas o de movimientos del ratón es una petición: sus cabeceras, un PHP que arranca con sus comprobaciones y la espera de la respuesta. Por WebSocket van por la conexión ya abierta, en orden, sin nada de eso. Se nota sobre todo al escribir rápido y en conexiones lejanas.
- **Caben más sesiones en el mismo servidor.** Por HTTP, mientras se escribe o se mueve el ratón, cada sesión suma hasta cuatro peticiones a la vez a la de su imagen, y cada una ocupa un proceso PHP del servidor web. Por WebSocket, la sesión mantiene su conexión (con Apache, el proceso que la pasa) y su propio proceso PHP, y nada más mientras se escribe: los procesos PHP del servidor web (como el `pm.max_children` de PHP-FPM o las instancias FastCGI de IIS) dejan de limitar las sesiones.
- **Menos CPU y menos tráfico** por cada tecla y cada movimiento: unos pocos bytes en vez de las cabeceras de una petición y el arranque de PHP.
- **Los límites de tiempo de las peticiones no cortan las sesiones largas:** la sesión no es una petición del servidor web, así que no le afectan límites como el `request_terminate_timeout` de PHP-FPM.
- **El final de una sesión se nota al momento** cuando el navegador se va (se cierra su conexión), sin esperar a la siguiente escritura.
- **Lo que no cambia:** la imagen llega igual (las mismas funciones y las mismas imágenes por segundo); los invitados, los archivos y las grabaciones siguen yendo por HTTP.
- **Seguridad:** el servicio escucha solo en `127.0.0.1` (no se abre ningún puerto hacia fuera), acepta solo conexiones de las páginas del propio sitio (su `Origin`; las demás reciben un 403) y solo arranca una sesión para un navegador con una sesión web válida. Admite 240 conexiones a la vez, 60 de ellas desde una misma dirección; pasado eso, esas sesiones van por HTTP. En Windows funciona con una cuenta propia, que solo puede cambiar la carpeta `data`.

## Qué caso es el tuyo

| Dónde está instalado MuDeskClient | WebSocket | Qué hacer |
|---|---|---|
| La imagen de Docker, el chart de Kubernetes, el contenedor de Proxmox VE o `deploy/lxc/install.sh` | Ya viene activado | Nada; solo revisa el proxy que tengas delante, si tienes uno ([apartado 6](#6-un-proxy-delante)) |
| Un servidor propio con Linux en tu red, o un VPS con acceso root | Se activa a mano | [Apartado 2](#2-servidor-propio-con-linux-o-vps-con-acceso-root) |
| Un servidor administrado (lo gestiona tu proveedor) | Lo activa el proveedor | [Apartado 3](#3-servidor-administrado) |
| Un servidor o equipo con Windows e IIS o XAMPP | Se activa a mano | [Apartado 4](#4-windows-iis-o-xampp) |
| Un hosting compartido | No disponible | Nada: todo funciona por HTTP ([apartado 5](#5-hosting-compartido)) |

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

Si `php` no existe, instálalo con `sudo apt install php-cli`. Si el segundo comando muestra `pcntl` y `posix` (Debian y Ubuntu los traen), cada sesión es una copia del servicio y gasta de 5 a 8 MB menos. Si cambiaste ajustes en el `php.ini` de la web (por ejemplo `memory_limit`), cámbialos también en el de línea de comandos (`php --ini` dice cuál es).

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
TimeoutStopSec=30
SuccessExitStatus=143
PrivateTmp=true
NoNewPrivileges=true

[Install]
WantedBy=multi-user.target
```

Con Nginx y PHP-FPM en vez de Apache: cambia `apache2.service` por el servicio de PHP-FPM (por ejemplo `php8.3-fpm.service`) si `systemctl show -p PrivateTmp php8.3-fpm` dice `PrivateTmp=yes`; si dice `no`, quita las líneas `JoinsNamespaceOf` y `PrivateTmp`. Guarda (Ctrl+O, Intro), sal (Ctrl+X) y arráncalo:

```bash
sudo systemctl daemon-reload
sudo systemctl enable --now mudesk-ws
systemctl status mudesk-ws
```

Debe decir `active (running)`, y `journalctl -u mudesk-ws` debe mostrar `MuDeskClient WebSocket: listening on 127.0.0.1:8091`.

### 2.4 Pasarle `/ws` desde el servidor web

La ruta es **la dirección de la página de MuDeskClient seguida de `ws`**: mira la barra de direcciones del navegador. Si es `https://servidor/mudesk/`, la ruta es `/mudesk/ws`; si MuDeskClient es la raíz del sitio (`https://servidor/`), es `/ws`.

**Apache:** activa los módulos y añade el bloque dentro del `<VirtualHost *:443>` del sitio (en la opción C, `/etc/apache2/sites-available/default-ssl.conf`):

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

**Nginx:** añade esto dentro del bloque `server` con HTTPS (con la ruta de tu página) y recarga con `sudo nginx -t && sudo systemctl reload nginx`:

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

No hay que abrir ningún puerto en el cortafuegos: el servicio solo escucha en `127.0.0.1`, y el navegador llega por el mismo HTTPS de siempre.

### 2.5 Comprobar que funciona

Desde cualquier equipo, con la dirección de tu página en los dos sitios (`-k` acepta un certificado autofirmado; en Windows, escribe `curl.exe` en PowerShell):

```bash
curl -k -i --http1.1 --max-time 3 -H "Connection: Upgrade" -H "Upgrade: websocket" -H "Sec-WebSocket-Version: 13" -H "Sec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==" -H "Origin: https://servidor" https://servidor/mudesk/ws
```

La primera línea debe ser `HTTP/1.1 101 Switching Protocols` (si no, ver el [apartado 8](#8-problemas-frecuentes)). Después, en el navegador: abre una sesión nueva y mira el indicador de calidad de su barra (`fps · ms · KB/s`). Con WebSocket la latencia sale como **«– ms»** (una raya: la entrada no recibe respuestas que medir); por HTTP sale un número. También lo dicen las herramientas del navegador (F12 → *Red*, filtro **WS**: una conexión a `ws` con estado 101).

## 3. Servidor administrado

Si el servidor lo gestiona tu proveedor y no tienes acceso root, el servicio y la regla del proxy los tiene que poner él. Puedes enviarle esto, con tus rutas:

> Necesito un servicio permanente para mi aplicación MuDeskClient:
> 1. Ejecutar `php /RUTA/tools/ws-server.php` como servicio (systemd o similar), que se vuelva a arrancar si falla, con el mismo usuario del sistema y la misma versión de PHP que usa mi sitio. Escucha solo en 127.0.0.1:8091.
> 2. Pasar las conexiones WebSocket de `https://MI-SITIO/RUTA-DE-LA-PAGINA/ws` a `127.0.0.1:8091` (Apache: `mod_proxy_wstunnel` con `ProxyPass ws://127.0.0.1:8091/ws`; Nginx: `proxy_pass` con las cabeceras `Upgrade` y `Connection`), conservando la cabecera `Host`, añadiendo `X-Forwarded-For` y `X-Forwarded-Proto: https`, y con tiempos de espera de horas.
> 3. No hay que abrir ningún puerto: todo va por el HTTPS del sitio. Las instrucciones completas están en docs/es/WEBSOCKET.md.

En los paneles de control cada versión de PHP tiene su propio ejecutable, y PHP suele funcionar con el usuario de tu suscripción, no con `www-data`: el proveedor sabe cuáles son. En Plesk, la regla de Nginx del [apartado 2.4](#24-pasarle-ws-desde-el-servidor-web) puede ir en *Configuración de Apache y nginx → Directivas adicionales de nginx* del dominio, pero el servicio sigue necesitando al proveedor. Si el proveedor no permite procesos permanentes, MuDeskClient sigue funcionando igual por HTTP.

## 4. Windows: IIS o XAMPP

En Windows el servicio funciona como un servicio de Windows de verdad, **MuDeskClient WebSocket**: arranca con Windows, Windows lo vuelve a arrancar si falla, y pararlo termina las sesiones abiertas como si su navegador se fuera. Su programa es pequeño y su código fuente está en el proyecto (`tools/windows/MuDeskClientWebSocket.cs`): el instalador lo compila con el compilador de C# del .NET Framework que Windows ya trae, así que no se descarga nada. Funciona con una cuenta propia (`NT SERVICE\MuDeskClientWebSocket`), que puede leer la aplicación y PHP y cambiar solo la carpeta `data`. Probado en Windows Server 2022 con IIS y en Windows 11 con el Apache de XAMPP.

### 4.1 Instalar el servicio

Desde PowerShell **como administrador**, en la carpeta de MuDeskClient, con la ruta del PHP que usa la web (con XAMPP, `C:\xampp\php\php.exe`):

```powershell
powershell -ExecutionPolicy Bypass -File tools\windows\install-websocket-service.ps1 -Php C:\PHP\php.exe
```

Comprueba que PHP es 8.1 o posterior con OpenSSL, compila el programa, crea el servicio (arranque automático; se vuelve a arrancar 5 s después de un fallo), da a su cuenta sus permisos y lo arranca. Debe terminar con `MuDeskClient WebSocket installed and running: listening on 127.0.0.1:8091`. Si PHP necesita otro `php.ini` que el que está junto a `php.exe`, añade `-PhpIni C:\PHP\php.ini`. Sus mensajes van a *Visor de eventos → Registros de Windows → Aplicación*, origen **MuDeskClient WebSocket**.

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

La regla queda en la configuración propia de IIS (`applicationHost.config`), así que actualizar MuDeskClient no la quita. Activar el proxy de ARR solo afecta a las reglas que mandan una petición a otra dirección, como esta: nada más del servidor cambia. ARR conserva el `Host` que pidió el navegador (el servicio lo compara con la dirección de la página) y da la dirección del cliente en `X-Forwarded-For`: añade `'trusted_proxies' => ['127.0.0.1']` a `config.php` para que las sesiones se auditen con esa dirección y no con `127.0.0.1`.

### 4.3 XAMPP: pasarle `/ws` al servicio

En `C:\xampp\apache\conf\httpd.conf`, quita el `#` delante de `LoadModule proxy_module`, `LoadModule proxy_http_module`, `LoadModule proxy_wstunnel_module` y `LoadModule headers_module`, y añade esto al final (con la ruta de tu página):

```apache
<Location /mudesk/ws>
    ProxyPass ws://127.0.0.1:8091/ws
    ProxyPreserveHost On
    RequestHeader set X-Forwarded-Proto https
</Location>
```

Si MuDeskClient se abre por `http://` sin más (solo en `localhost`), quita la línea `RequestHeader`. Reinicia Apache desde el panel de XAMPP.

### 4.4 Comprobar, actualizar y quitar

- Compruébalo con el `curl` del [apartado 2.5](#25-comprobar-que-funciona) (`curl.exe` en PowerShell) y con el «– ms» del indicador de la sesión.
- *services.msc* lo muestra como **MuDeskClient WebSocket**. Después de actualizar MuDeskClient, `Restart-Service MuDeskClientWebSocket` (lo mismo que en Linux, [apartado 7](#7-actualizar-reiniciar-o-desactivar)).
- Para quitarlo: el mismo script con `-Uninstall` (también quita los permisos de su cuenta y su origen de eventos).
- Cada versión trae además el programa compilado (`MuDeskClientWebSocket.exe`, con su SHA-256). El instalador solo lo usa, puesto junto al script, en un Windows sin el compilador de C#; si no, lo vuelve a compilar desde el código fuente, así que lo que funciona es siempre lo que dice el código.

## 5. Hosting compartido

Un hosting compartido no permite servicios permanentes ni reglas de proxy, así que no se puede activar. No hace falta: todo funciona por HTTP. Si se quedan cortos los procesos a la vez, ver *Procesos y límites* en [HOSTING](HOSTING.md#procesos-y-límites).

## 6. Un proxy delante

Si delante de MuDeskClient hay otro proxy (un CDN, el proxy inverso de un NAS o de un router, un balanceador), también tiene que dejar pasar WebSocket en la ruta `ws` (las cabeceras `Upgrade` y `Connection`) y permitir conexiones de horas. Si no lo hace, la página no lo dice: usa HTTP sin más. Compruébalo con el `curl` del [apartado 2.5](#25-comprobar-que-funciona) contra la dirección pública. Ese proxy debe estar en `trusted_proxies` de `config.php`, como por HTTP (ver *Proxy inverso / CDN* en [HOSTING](HOSTING.md#servidor-web)).

## 7. Actualizar, reiniciar o desactivar

- **Después de actualizar MuDeskClient**, reinicia el servicio (`sudo systemctl restart mudesk-ws`; en Windows, `Restart-Service MuDeskClientWebSocket`), mejor cuando no haya nadie conectado: parar el servicio termina sus sesiones abiertas como si su navegador se fuera, y la página vuelve a conectar sola por HTTP tras una pausa. Sin reiniciarlo funciona igual en Linux, pero cada sesión arranca un PHP nuevo y gasta algo más de memoria; en Windows cada sesión arranca siempre un PHP propio. `install.sh` lo reinicia solo; en Docker, el contenedor nuevo ya lo trae.
- **Para desactivarlo**, pon `'websocket' => false` en `config.php`: la página deja de probarlo y el servicio termina enseguida. Con systemd, además, `sudo systemctl disable --now mudesk-ws`; en Windows, la desinstalación del [apartado 4.4](#44-comprobar-actualizar-y-quitar).
- **Otro puerto:** si el 8091 está ocupado, cámbialo en `websocket_listen` de `config.php` (por ejemplo `'127.0.0.1:8092'`) y en la regla del proxy, y reinicia el servicio.

## 8. Problemas frecuentes

| Lo que pasa | Por qué | Solución |
|---|---|---|
| `curl` da `404` o la página de inicio | La regla del proxy no está, o su ruta no es la de la página | Revisa la ruta del [apartado 2.4](#24-pasarle-ws-desde-el-servidor-web) (IIS: el `match` de la regla del [apartado 4.2](#42-iis-pasarle-ws-al-servicio)) y recarga el servidor web |
| `curl` da `403` | El `Host` no llega igual (falta `ProxyPreserveHost On`, `Host $http_host` o el `preserveHostHeader` de ARR), falta `X-Forwarded-Proto: https`, o el `Origin` no es la dirección de la página | Revisa las líneas del bloque del proxy y el `Origin` del `curl` |
| `curl` da `502` o `503` | El servicio no está en marcha | `systemctl status mudesk-ws` y `journalctl -u mudesk-ws`; en Windows, *services.msc* y el registro de eventos del [apartado 4.1](#41-instalar-el-servicio) |
| El registro dice `cannot listen on 127.0.0.1:8091` | Otro programa usa ese puerto | Otro puerto en `websocket_listen` y en la regla del proxy ([apartado 7](#7-actualizar-reiniciar-o-desactivar)) |
| Errores de permisos en `data` | El servicio funciona con otro usuario | Linux: el usuario del [apartado 2.2](#22-saber-con-qué-usuario-funciona-php) en `User=` y `Group=`; Windows: vuelve a instalarlo (da a su cuenta los permisos) |
| Las sesiones se cortan a los pocos minutos | Un tiempo de espera del proxy | Tiempos de horas (`proxy_read_timeout`, el proxy de delante); el servicio manda una señal cada 2 s, que reinicia la mayoría de esperas por inactividad |
| `curl` contra el servidor da 101, pero las sesiones van por HTTP | Un proxy delante no deja pasar WebSocket (repite el `curl` contra la dirección pública), o hay más de 60 conexiones desde una misma dirección | [Apartado 6](#6-un-proxy-delante); por encima de 60, las sesiones de esa dirección van por HTTP |
