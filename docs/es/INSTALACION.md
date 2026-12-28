# Manual de instalación

[English](../INSTALL.md) · [miguelenred.es/mudeskclient](https://miguelenred.es/mudeskclient)

Este manual explica cómo poner MuDeskClient en marcha **sin conocimientos de informática**, paso a paso, en un hosting o en un equipo de tu red local con Apache y PHP. Los problemas frecuentes están en el [apartado 11](#11-problemas-frecuentes).

MuDeskClient es de **copiar y pegar**: no hay que compilar nada, no usa base de datos ni instala programas. Se copia la carpeta en el servidor y se abre en el navegador.

## Resumen para quien ya sabe

1. PHP 8.1–8.6 con `openssl` y `session`, en Apache (o LiteSpeed) con `AllowOverride All` y HTTPS.
2. Copia la carpeta entera en el sitio (por ejemplo, `/mudesk/`) y dale a PHP permiso de escritura en `data/`, la única carpeta del proyecto en la que escribe; la carpeta temporal de PHP también debe tener escritura, y ya la tiene ([3.3](#33-permisos-de-la-carpeta-data)).
3. Abre `https://tu-sitio/mudesk/`, escribe el código de `data/setup-code.php` y crea el administrador.
4. Comprueba que `https://tu-sitio/mudesk/data/web-check.txt` responde 403 o 404.
5. El servidor web tiene que poder conectar con el puerto RDP de cada equipo remoto (3389 por defecto): cortafuegos de salida del hosting, del router y de Windows.

Con Docker, un solo comando y nada más que instalar: [apartado 12](#12-opción-d-docker-para-probarlo-o-en-un-servidor-con-docker). En Kubernetes, un chart de Helm: [apartado 13](#13-opción-e-kubernetes-helm); en Proxmox VE, un contenedor LXC creado con un comando: [apartado 14](#14-opción-f-proxmox-ve-un-contenedor-lxc).

Más detalles técnicos (Nginx, IIS, PHP-FPM, capacidad): [HOSTING](HOSTING.md).

## 1. Qué necesitas

**Un sitio donde instalarlo**, una de estas tres opciones (o Docker, Kubernetes o Proxmox VE: apartados 12 a 14; o un Mac: [WEBSOCKET, apartado 9](WEBSOCKET.md#9-macos)):

| Opción | Para quién | Apartado |
|---|---|---|
| **A. Un hosting** con PHP (cPanel, Plesk, DirectAdmin…) | Para entrar desde cualquier sitio de Internet | [Apartado 3](#3-opción-a-en-un-hosting) |
| **B. Un PC con Windows** de tu red local, con XAMPP | Para usarlo dentro de la oficina o de casa, sin hosting | [Apartado 4](#4-opción-b-en-un-pc-con-windows-de-la-red-local-xampp) |
| **C. Un equipo con Linux** (Ubuntu o Debian) con Apache | Para un servidor propio de la red local | [Apartado 5](#5-opción-c-en-un-equipo-con-linux-ubuntu-o-debian) |

**Y los equipos a los que conectarte**: ordenadores con Windows 10 u 11 **Pro**, Enterprise o Education, o Windows Server, con el Escritorio remoto activado (ver el [apartado 6](#6-preparar-los-equipos-windows-a-los-que-te-vas-a-conectar)). Windows **Home** no admite conexiones de Escritorio remoto.

Requisitos del servidor:

| Elemento | Necesario |
|---|---|
| PHP | 8.1, 8.2, 8.3, 8.4, 8.5 u 8.6 de 64 bits |
| Extensiones de PHP | `openssl` y `session` (vienen activadas en casi todos los PHP); en Windows, también `sockets`, para menos retardo con el teclado y el ratón |
| Servidor web | Apache o LiteSpeed (con ellos todo funciona solo); Nginx, IIS y OpenLiteSpeed necesitan unos ajustes: ver [HOSTING](HOSTING.md) |
| HTTPS | Obligatorio. En un hosting suele ser gratis (Let's Encrypt); en la red local sirve un certificado propio |
| Conexión de salida | Desde el servidor web hasta el puerto RDP de cada equipo remoto |
| OPcache | Recomendable (ver abajo) |

**OPcache** es la caché de código de PHP y viene con PHP. Con OPcache, cada tecla, cada movimiento del ratón y cada confirmación de la pantalla le cuesta al servidor unos 5 ms en vez de 15 (medido en Windows con el servidor integrado de PHP). Para activarlo: en un hosting, en sus ajustes de PHP (en cPanel, *Select PHP Version*, la extensión `opcache`); en XAMPP, en `C:\xampp\php\php.ini`, las líneas `zend_extension=opcache` y `opcache.enable=1` sin `;` delante, y reinicia Apache; en Ubuntu o Debian, `sudo apt install php-opcache` (puede que ya esté instalado; desde PHP 8.5 forma parte de PHP y ese paquete no existe) y `sudo systemctl restart apache2`. La imagen de Docker lo trae activado.

## 2. Descargar MuDeskClient

1. Descarga el ZIP de MuDeskClient desde [miguelenred.es/mudeskclient](https://miguelenred.es/mudeskclient) o desde su página de GitHub (en **Releases**, el archivo `MuDeskClient-` y su versión; o el botón **Code → Download ZIP**).
2. Descomprímelo. Obtendrás una carpeta llamada `MuDeskClient` (o `mudeskclient-main` si viene de **Code → Download ZIP**).
3. Cámbiale el nombre a **`mudesk`**. Es el nombre que se usa en este manual; puedes usar otro, y entonces cambia `mudesk` por tu nombre en todas las direcciones.

Dentro verás las carpetas `public`, `src`, `data`, `deploy`, `docker`, `docs`, `tests`, `tools` y varios archivos. **Hay que copiar la carpeta entera**: solo `public` se ve desde Internet, pero las demás son necesarias.

**Con Composer** (para quien lo use; no hace falta): `composer create-project miguelenred/mudeskclient mudesk` descarga la última versión en la carpeta `mudesk`, lista para usarse igual. MuDeskClient no tiene dependencias: Composer solo comprueba la versión de PHP (8.1 a 8.6) y la extensión OpenSSL, y añade una carpeta `vendor` que la aplicación no usa (las reglas incluidas la dejan fuera de alcance, como las demás carpetas privadas). Para actualizar, sigue el apartado 9 con los archivos de la versión nueva.

## 3. Opción A: en un hosting

### 3.1 Comprobar el hosting

En el panel de control del hosting:

1. **Versión de PHP**: busca *Seleccionar versión de PHP*, *PHP Selector* o *Configuración de PHP* y elige **8.1 a 8.6** (8.3 recomendado).
2. **HTTPS**: busca *SSL/TLS*, *Let's Encrypt* o *AutoSSL* y activa el certificado gratuito para tu dominio. Al abrir `https://tu-dominio` debe verse el candado.

### 3.2 Subir los archivos

Con el **Administrador de archivos** del panel:

1. Entra en la carpeta pública del sitio (normalmente `public_html`, `httpdocs` o `www`).
2. Sube el ZIP de MuDeskClient y usa la opción **Extraer**. Cambia el nombre de la carpeta resultante a `mudesk`.

O con un programa de FTP (por ejemplo FileZilla): copia la carpeta `mudesk` entera dentro de `public_html`.

Al terminar debe quedar así: `public_html/mudesk/public`, `public_html/mudesk/src`, `public_html/mudesk/data`…

### 3.3 Permisos de la carpeta `data`

Carpetas que necesitan permiso de **escritura**:

| Carpeta | PHP necesita |
|---|---|
| `mudesk/data` y todo su contenido | lectura y escritura (la aplicación crea sola sus subcarpetas) |
| Carpeta temporal de PHP (`upload_tmp_dir` en php.ini, o la del sistema) | escritura; ya la tiene en los hostings, en XAMPP (`C:\xampp\tmp`) y en Linux (`/tmp`). PHP guarda allí lo que se envía al servidor de más de 16 KB (archivos que se suben, pegados largos) mientras llega |
| todo lo demás (`public`, `src`, `config.php`…) | solo lectura |

PHP necesita **escribir** en `mudesk/data`. En la mayoría de hostings ya puede. Déjala solo para la cuenta del propio sitio: en el Administrador de archivos selecciona `data`, pulsa **Permisos** y pon `700` (o `770` si al abrir la aplicación ves «No se puede guardar en la carpeta de datos»). Nunca `755` ni `777`: las demás cuentas del servidor podrían entrar en ella.

Si al subir un archivo aparece «PHP no puede escribir en su carpeta temporal», pide al proveedor del hosting que arregle la carpeta temporal de PHP (el registro de errores del servidor dice cuál es).

### 3.4 Primer arranque

1. Abre **`https://tu-dominio/mudesk/`** en el navegador.
2. La pantalla pide un **código de instalación**. Está en el archivo `mudesk/data/setup-code.php`, que se crea en ese momento. Ábrelo con el Administrador de archivos (**Ver** o **Editar**, no lo abras en el navegador: no mostraría nada). La segunda línea es el código, con este aspecto: `1A2B3-C4D5E-F6A7B-8C9D0`. Cópialo.
3. Escribe el código y pulsa **Comprobar el servidor**. MuDeskClient comprueba el servidor paso a paso, cada comprobación en verde, ámbar o rojo con lo que hay que hacer cuando no está en verde: la versión, las funciones y la memoria de PHP, la carpeta de datos (que se pueda escribir y que no se pueda leer desde la web), HTTPS, un proxy delante, cómo llegan el teclado y el ratón a una sesión, OPcache; y después, desde tu navegador, una petición larga como la de una sesión (12 s), cuántas peticiones PHP atiende el servidor a la vez y si responde el servicio WebSocket opcional. Si quieres, escribe la dirección y el puerto de un equipo remoto y pulsa **Probar**: dice si responde, con NLA o TLS, o por qué no (muchas veces un cortafuegos). Las comprobaciones en rojo se pueden arreglar después; hasta entonces MuDeskClient no funcionará bien.
4. Pulsa **Continuar** y escribe el nombre del administrador y una contraseña de **al menos 12 caracteres** (con 4 distintos como mínimo, que no sea una contraseña común ni contenga el nombre), dos veces; después pulsa **Crear administrador**. Si el servidor atiende menos peticiones a la vez de las que necesitan 20 sesiones, una casilla marcada pone *Sesiones RDP a la vez* en lo que admite. El código solo sirve una vez y el archivo se borra al terminar. Sirve durante un día: después otro código ocupa su lugar en el mismo archivo (vuelve a abrirlo).

Este código existe para que nadie más pueda adueñarse de una instalación recién copiada antes que tú.

### 3.5 Comprobar que los datos están protegidos

Abre **`https://tu-dominio/mudesk/data/web-check.txt`**. Debe salir un error **403 (Prohibido)** o **404 (No encontrado)**. Si en cambio ves un texto que empieza por «MuDeskClient data folder», tu hosting no aplica los archivos `.htaccess` y la carpeta de datos se puede descargar. La aplicación también lo detecta, y mientras tanto no funciona (cada página dice «La carpeta de datos se puede descargar»). En ese caso, pide al proveedor que active `AllowOverride` para tu sitio, o usa la distribución B de [HOSTING](HOSTING.md) (solo `public` dentro de la carpeta web).

### 3.6 Comprobar que el hosting llega a tus equipos

Algunos hostings **no dejan salir conexiones** a otros puertos, entre ellos el de Escritorio remoto. El botón **Probar** del primer arranque ([3.4](#34-primer-arranque)) ya lo dice; para comprobarlo antes del primer arranque, o más adelante:

1. Abre `mudesk/tools/check.php` con el editor del Administrador de archivos y cambia `CHANGE-ME` en la línea `const TOKEN = 'CHANGE-ME';` por un secreto tuyo de 16 caracteres o más.
2. Copia ese archivo a la carpeta `mudesk/public/`.
3. Abre `https://tu-dominio/mudesk/public/check.php` (en español o en inglés, el primero de los dos en los idiomas de tu navegador, como la aplicación), escribe tu secreto en *Token* y, en *Conexión RDP saliente*, la dirección de tu equipo remoto y **su puerto** (3389 si no se cambió; si tu equipo usa otro, escribe ese). Pulsa **Probar**.
4. Si dice que no puede conectar, revisa el [apartado 7, cortafuegos](#7-cortafuegos-que-hay-que-dejar-pasar).
5. **Borra `public/check.php` al terminar.** Funciona durante un día desde que se copió, y mientras está allí la administración lo dice en rojo.

## 4. Opción B: en un PC con Windows de la red local (XAMPP)

XAMPP es un paquete gratuito que instala Apache y PHP en Windows con un solo instalador.

### 4.1 Instalar XAMPP

1. Descarga XAMPP para Windows desde [apachefriends.org](https://www.apachefriends.org/) (una versión con PHP 8.1 a 8.6).
2. Instálalo con las opciones por defecto (carpeta `C:\xampp`). Solo hacen falta **Apache** y **PHP**.
3. Abre el **XAMPP Control Panel** y pulsa **Start** junto a **Apache**.
4. Si Windows pregunta por el cortafuegos, permite el acceso en **redes privadas**.
5. Para que Apache arranque solo con Windows, en el Control Panel ejecutado como administrador marca la casilla **Service** de Apache.

### 4.2 Copiar MuDeskClient

Copia la carpeta `mudesk` dentro de **`C:\xampp\htdocs`**. Debe quedar `C:\xampp\htdocs\mudesk\public`, `C:\xampp\htdocs\mudesk\data`…

XAMPP ya trae lo que MuDeskClient necesita: `.htaccess` activados, `mod_rewrite` y HTTPS con un certificado propio. Activa también la extensión `sockets` de PHP: en `C:\xampp\php\php.ini`, la línea `extension=sockets` sin `;` delante, y reinicia Apache. Sin ella, el teclado y el ratón llegan a la sesión por un archivo que se lee cada 20 ms (algo más lento) y las sesiones no se pueden compartir.

### 4.3 Primer arranque

1. En ese mismo PC, abre **`https://localhost/mudesk/`**.
2. El navegador avisará de que el certificado no es de confianza (es el certificado propio de XAMPP). Pulsa **Avanzado** (o *Configuración avanzada*) y después **Continuar** o **Acceder** al sitio. Solo hay que hacerlo una vez en cada navegador.
3. Sigue los pasos del [apartado 3.4](#34-primer-arranque): el código de instalación está en `C:\xampp\htdocs\mudesk\data\setup-code.php`; ábrelo con el Bloc de notas.

Desde **otros ordenadores de la red**, abre `https://IP-DEL-PC/mudesk/` (la IP del PC con XAMPP se ve con el comando `ipconfig`, por ejemplo `192.168.1.20`) y acepta también el aviso del certificado.

Si `data` no tiene permiso de escritura (aparece «No se puede guardar en la carpeta de datos»), ver *Permisos de escritura* en [HOSTING](HOSTING.md): con Apache como servicio, la cuenta del servicio necesita el permiso *Modificar* sobre `data` y sobre `C:\xampp\tmp` (la carpeta temporal de PHP en XAMPP). En un PC en el que entran otras personas, quita también, como explica esa sección, la lectura que `data` hereda para todos los usuarios del equipo.

Opcional, para menos retraso con el teclado y el ratón y menos procesos de Apache: el servicio WebSocket de MuDeskClient. Haz doble clic en `C:\xampp\htdocs\mudesk\tools\windows\INSTALL.cmd` y responde *Sí* y **S**: además activa `sockets` y deja `data` cerrada a los demás usuarios ([manual de WebSocket](WEBSOCKET.md#4-windows-iis-o-xampp)).

## 5. Opción C: en un equipo con Linux (Ubuntu o Debian)

Abre una terminal y escribe estos comandos (pedirá tu contraseña).

### 5.1 Instalar Apache y PHP

```bash
sudo apt update
sudo apt install apache2 php libapache2-mod-php unzip
sudo a2enmod rewrite headers ssl
sudo a2ensite default-ssl
```

`php -v` muestra la versión de PHP: Ubuntu 22.04 trae 8.1, Ubuntu 24.04 trae 8.3, Debian 12 trae 8.2 y Debian 13 trae 8.4; todas sirven.

### 5.2 Activar los archivos `.htaccess`

Ubuntu y Debian los traen desactivados. Abre el archivo de configuración:

```bash
sudo nano /etc/apache2/apache2.conf
```

Busca el bloque `<Directory /var/www/>` y cambia `AllowOverride None` por **`AllowOverride All`**. Guarda (Ctrl+O, Intro) y sal (Ctrl+X). Después:

```bash
sudo systemctl restart apache2
```

### 5.3 Copiar MuDeskClient

Con el ZIP en tu carpeta personal (`MuDeskClient-` y su versión, descargado de las versiones de GitHub: compruébalo antes con el `SHA256SUMS` de esa misma versión, junto a él, con `sha256sum -c --ignore-missing SHA256SUMS`, que tiene que decir `OK`):

```bash
sudo unzip MuDeskClient-*.zip -d /var/www/html/
sudo mv /var/www/html/MuDeskClient /var/www/html/mudesk
sudo chown -R www-data:www-data /var/www/html/mudesk/data
sudo chmod 700 /var/www/html/mudesk/data
```

Si el cortafuegos `ufw` está activado, deja entrar HTTPS: `sudo ufw allow 443/tcp`.

### 5.4 Primer arranque

Abre `https://IP-DEL-EQUIPO/mudesk/` (la IP se ve con `hostname -I`), acepta el aviso del certificado propio y sigue el [apartado 3.4](#34-primer-arranque). El código está en `/var/www/html/mudesk/data/setup-code.php`:

```bash
sudo cat /var/www/html/mudesk/data/setup-code.php
```

Opcional, para menos retraso con el teclado y el ratón y menos procesos de Apache: el servicio WebSocket de MuDeskClient, montado paso a paso como dice el [manual de WebSocket](WEBSOCKET.md) (`deploy/lxc/install.sh`, [apartado 14](#14-opción-f-proxmox-ve-un-contenedor-lxc), lo monta solo, pero es otra forma de instalar, en lugar de este apartado: no usa la carpeta copiada aquí).

## 6. Preparar los equipos Windows a los que te vas a conectar

En cada ordenador al que quieras conectarte:

1. **Activa el Escritorio remoto**: *Configuración → Sistema → Escritorio remoto → Activar*. Windows abre a la vez su cortafuegos para el Escritorio remoto.
2. **La cuenta de Windows debe tener contraseña**: el Escritorio remoto no admite cuentas sin ella.
3. **Anota la dirección** del equipo: su IP (comando `ipconfig`, por ejemplo `192.168.1.30`) o su nombre.
4. **Anota el puerto**: es **3389** salvo que alguien lo haya cambiado. Si se cambió, usa el puerto que tenga ese equipo en la conexión de MuDeskClient y en la prueba de `check.php`.
5. **No lo apagues ni lo suspendas**: un equipo apagado o en suspensión no responde.
6. **Solo si vas a usar el micrófono o la cámara** (la casilla *Micrófono y cámara de este equipo en el remoto*, desmarcada de serie): Windows 10 y 11 los permiten tal como vienen (la cámara desde Windows 10 1803 / Server 2019); en Windows Server arranca su servicio *Audio de Windows* para el micrófono, y si una directiva prohíbe alguno, permítelo. Paso a paso en [HOSTING › Equipos remotos](HOSTING.md#equipos-remotos). El navegador solo da el micrófono y la cámara a páginas abiertas con `https://`.

Para conectarte desde un **hosting de Internet** a un equipo de tu oficina o de tu casa, el router de ese sitio tiene que dejar pasar la conexión: ver el apartado siguiente.

## 7. Cortafuegos que hay que dejar pasar

Entre el servidor de MuDeskClient y cada equipo remoto puede haber varios cortafuegos. **Todos** tienen que dejar pasar la conexión al puerto RDP (3389, o el que use ese equipo):

| Cortafuegos | Qué hacer |
|---|---|
| **El de Windows**, en el equipo remoto | Al activar el Escritorio remoto se abre solo. Si usas otro antivirus o cortafuegos, permite el Escritorio remoto en él |
| **El del router** de la oficina o de casa (si MuDeskClient está en un hosting de Internet) | Crea una regla de *reenvío de puertos* (NAT) del puerto 3389 hacia la IP del equipo. Por seguridad, permite solo la **IP del hosting** como origen; nunca dejes el puerto abierto a todo Internet |
| **El de la red de la empresa** | Pide al responsable de la red que permita al servidor de MuDeskClient llegar al puerto RDP de los equipos |
| **El de salida del hosting** | Algunos proveedores bloquean las conexiones salientes a otros puertos. Compruébalo con `check.php` ([apartado 3.6](#36-comprobar-que-el-hosting-llega-a-tus-equipos)) y, si falla, pide al proveedor que abra la salida a ese puerto |
| **El del propio servidor** de MuDeskClient (red local) | Tiene que dejar **entrar** HTTPS (puerto 443) desde los ordenadores que lo usan: XAMPP lo pregunta al arrancar Apache; en Linux, `sudo ufw allow 443/tcp`. El servicio WebSocket no necesita otro puerto ([Puertos y cortafuegos](WEBSOCKET.md#puertos-y-cortafuegos)) |

Si una conexión falla con «No se puede conectar con el equipo remoto», casi siempre es uno de estos cortafuegos, la dirección o el puerto.

## 8. Primera conexión

1. Entra en MuDeskClient con el administrador.
2. **Conexiones → Nueva conexión**: pon un nombre, la dirección del equipo, su **puerto** y el usuario de Windows. Guarda.
3. Pulsa **Conectar** y escribe la contraseña de Windows. La primera vez se muestran las huellas del certificado del equipo («Primera conexión con este equipo»): compáralas con las del equipo y pulsa **Confiar y conectar** (la casilla *Válida para todos los usuarios* de un administrador la fija para todos).

Para más usuarios: *Administración → Usuarios → Nuevo usuario*. La casilla **Permisos de administrador** convierte al usuario en administrador; puede haber varios. La guía completa está en [USO](USO.md).

## 9. Actualizar a una versión nueva

1. Lee lo que hay que tener en cuenta al actualizar, al principio de la versión nueva en el [CHANGELOG](../../CHANGELOG.es.md), y haz una copia de seguridad de la carpeta `data` (ver abajo).
2. Copia los archivos de la versión nueva encima de los antiguos, **sin borrar la carpeta `data`** ni tu `config.php` si lo tienes. Si tienes instalado el servicio WebSocket, [reinícialo](WEBSOCKET.md#7-actualizar-reiniciar-o-desactivar).
3. Las páginas abiertas avisan de que hay una versión nueva y ofrecen recargar.

Con Docker, Kubernetes o Proxmox VE, actualiza como dicen los apartados 12 a 14.

## 10. Copias de seguridad

Todo lo tuyo está en la carpeta **`data`**: usuarios, conexiones, auditoría, archivos compartidos y la clave del servidor (`data/secret.php`). *Administración → Copia de seguridad* la descarga cifrada con una contraseña que eliges (con las carpetas de los usuarios y las grabaciones si se marcan) y la restaura; o copia la carpeta entera. Hazlo con regularidad, a un lugar seguro. **Sin `secret.php`** los códigos de las aplicaciones de autenticación dejan de servir, las grabaciones no se pueden ver y la auditoría no se puede verificar. Guarda esa copia, y la contraseña de la copia, como algo confidencial.

## 11. Problemas frecuentes

| Lo que ves | Qué hacer |
|---|---|
| «No se puede guardar en la carpeta de datos» | Da permiso de escritura a `data` ([3.3](#33-permisos-de-la-carpeta-data), o [HOSTING](HOSTING.md) en Windows) |
| «PHP no puede escribir en su carpeta temporal» | Da a PHP permiso de escritura en su carpeta temporal ([3.3](#33-permisos-de-la-carpeta-data)); en un hosting, pídeselo al proveedor |
| «Hace falta una conexión segura» | Abre la dirección con `https://`. En un hosting, activa el certificado gratuito; en la red local, XAMPP y Linux ya lo traen |
| «Versión de PHP no admitida» | Elige PHP 8.1 a 8.6 en el panel del hosting |
| «La carpeta de datos se puede descargar», y nada funciona | Tu servidor no aplica `.htaccess`: [3.5](#35-comprobar-que-los-datos-están-protegidos) |
| «Código de instalación incorrecto» | Copia la segunda línea de `data/setup-code.php` entera, con los guiones |
| «No se puede conectar con el equipo remoto» | Equipo encendido, dirección, **puerto** y [cortafuegos](#7-cortafuegos-que-hay-que-dejar-pasar) |
| «Usuario o contraseña remotos incorrectos» | Usuario y contraseña de **Windows** del equipo remoto (no los de MuDeskClient). Para una cuenta local, escribe `.\usuario`; para una de dominio, `DOMINIO\usuario` (un dominio que bloquea NTLM necesita Kerberos: el dominio por su nombre DNS; README, *Limitaciones*) |
| «El servidor solo admite la seguridad RDP antigua (Windows XP, Server 2003, o un Windows posterior…» | Pon la *Seguridad* de la conexión en *Automática* (en *Red y seguridad*); sus riesgos están en [SECURITY](../../SECURITY.es.md) |
| «El servidor no cifra la conexión…» o «El servidor eligió un cifrado de 40 o 56 bits…» | El equipo está configurado para no cifrar nada o para cifrar demasiado poco (MuDeskClient solo acepta 128 bits o FIPS), o alguien en la red se hace pasar por él: revisa su nivel de cifrado ([HOSTING](HOSTING.md#equipos-remotos)) y la red que hay en medio |
| «El equipo usa una versión de CredSSP sin la actualización de seguridad de 2018…» | Actualiza Windows en ese equipo (Windows 7 y Server 2008 R2 sin las actualizaciones de mayo de 2018). Mientras no se pueda, un administrador puede permitirlo con `'credssp_unpatched' => true` en `config.php`, con el riesgo que explica [SECURITY](../../SECURITY.es.md) |
| «Se ha alcanzado el límite de sesiones RDP a la vez de este servidor, que fija el administrador» | Inténtalo más tarde, o sube *Sesiones RDP a la vez (todos los usuarios)* en *Administración → Ajustes* si el hosting lo permite ([HOSTING](HOSTING.md), *Capacidad*) |
| «El administrador no permite conectar a ese equipo» | El equipo no está en *Equipos remotos permitidos* (*Administración → Ajustes*), el servidor no encuentra su nombre, o es el propio servidor de MuDeskClient: con *Todo permitido* a ese no se llega nunca; para conectarte a él, elige *Solo la lista* y pon su dirección con las de los demás |
| La sesión se para un par de segundos cada minuto y medio (vuelve a conectar sola) | Hay un proxy delante (por ejemplo Cloudflare) que corta las conexiones largas: usa una conexión directa |
| «Algo ha fallado», una página en blanco o un error 500 | Mira el registro de errores de PHP del hosting (en XAMPP, `C:\xampp\php\logs\php_error_log`) |

Si nada de esto lo resuelve, el *Modo diagnóstico* de la ventana al conectar guarda una traza técnica de la sesión que el administrador puede descargar ([USO](USO.md)).

## 12. Opción D: Docker (para probarlo, o en un servidor con Docker)

La imagen `ghcr.io/miguelenred/mudeskclient` (la misma en Docker Hub como `miguelenred/mudeskclient`, desde la 1.3.0) trae Apache, PHP 8.6 y MuDeskClient listos, con HTTPS, para procesadores amd64 y arm64. Un solo comando:

```bash
docker run -d --name mudesk --restart unless-stopped --stop-timeout 45 -p 8443:443 -v mudesk-data:/var/www/mudesk/data ghcr.io/miguelenred/mudeskclient
```

(`--stop-timeout 45`: tiempo para terminar sus sesiones en orden; los 10 s de Docker las cortaban.)

1. Abre **`https://localhost:8443`** (o `https://DIRECCIÓN-DEL-SERVIDOR:8443` desde otro equipo) y acepta el aviso del certificado: es uno autofirmado que se crea al primer arranque.
2. El código de instalación: `docker exec mudesk cat /var/www/mudesk/data/setup-code.php` (su segunda línea).
3. Tus datos quedan en el volumen `mudesk-data`. Para actualizar, ejecuta `docker pull ghcr.io/miguelenred/mudeskclient`, detén y borra el contenedor (`docker stop mudesk` y `docker rm mudesk`: `docker rm -f` cortaría sus sesiones sin esperar los 45 s) y vuelve a lanzar el mismo comando.

**Con Docker Compose**: el proyecto trae un `compose.yaml` (en el zip y en el repositorio) con los mismos ajustes: puerto 8443, los datos en el volumen `mudesk-data`, el certificado en `mudesk-tls` y arranque automático. En su carpeta:

```bash
docker compose up -d
```

El código de instalación: `docker compose exec mudesk cat /var/www/mudesk/data/setup-code.php`. `compose.yaml` nombra la imagen de su versión (`ghcr.io/miguelenred/mudeskclient:1.6.0`, por ejemplo), que no cambia sola. Para actualizar: pon allí el número de la nueva versión y después `docker compose pull` y `docker compose up -d`. Usa la imagen publicada; para construir la imagen con el código de esa carpeta, quita el comentario de la línea `build: .` en `compose.yaml` y arráncalo con `docker compose up -d --build`. El nombre del certificado (`MUDESK_HOSTNAME`), tu propio certificado y las opciones de abajo (`MUDESK_WORKERS`, `MUDESK_GATEWAY_OLDER_TRANSPORT`) también se ponen en ese archivo.

Opciones:

- **Tu propio certificado**: monta una carpeta con `cert.pem` y `key.pem` en `/etc/mudesk/tls` (`-v /ruta/a/tls:/etc/mudesk/tls:ro`), con `key.pem` de root y permisos 600 (el registro del contenedor avisa si otros pueden leerlo). Sin él, `-e MUDESK_HOSTNAME=nombre` pone ese nombre en el certificado autofirmado (también como subjectAltName, que los navegadores comprueban). Para conservar el certificado autofirmado al borrar y rehacer el contenedor en una actualización, dale a esa carpeta un volumen con nombre, `-v mudesk-tls:/etc/mudesk/tls` (`compose.yaml` ya lo hace). El código no se puede escribir desde el servidor web (solo `data/`), y OPcache está activado.
- **Detrás de tu proxy inverso** (Nginx, Caddy, Traefik): apúntalo a `https://contenedor:443`. Pon su dirección en `trusted_proxies` de un `config.php` montado en `/var/www/mudesk/config.php`, y deja abiertas las peticiones largas (ver [HOSTING](HOSTING.md)).
- **Una versión**: `ghcr.io/miguelenred/mudeskclient:1.6.0` en lugar de la última.
- **WebSocket**: la imagen ejecuta también el servicio WebSocket de MuDeskClient detrás de su Apache, y la página lo usa cuando responde (menos retraso con el teclado y el ratón, menos procesos de Apache: [HOSTING](HOSTING.md#websocket-opcional)); `'websocket' => false` en un `config.php` montado lo desactiva. Detrás de tu proxy inverso, deja pasar también los WebSocket (Nginx: las cabeceras `Upgrade` y `Connection`) y conserva el `Host` del sitio; si no, la página sigue por HTTP.
- **Conexión a Escritorio remoto a través de MuDeskClient** (desactivada de serie: [RD-GATEWAY](RD-GATEWAY.md)): la imagen ya pasa `/remoteDesktopGateway/` a su servicio WebSocket; para los clientes anteriores a Windows 10, añade `-e MUDESK_GATEWAY_OLDER_TRANSPORT=1`, que deja llegar los cuerpos de las peticiones a cualquier ritmo en todo el sitio.
- **En producción**: la imagen comprueba su propia salud cada 30 s (pide `health.php` desde dentro; `docker ps` muestra *healthy*, y los orquestadores pueden usarlo; con una lista de clientes permitidos, añade `127.0.0.1`). Cuántos procesos de Apache pueden ir a la vez sale del límite de memoria del contenedor, 256 como mínimo (sin límite, de la memoria del equipo, 1024 como máximo; cada sesión ocupa uno, y hasta 4 más mientras se usan su teclado y su ratón, ninguno con el servicio WebSocket; ver [HOSTING](HOSTING.md), *Capacidad*); `-e MUDESK_WORKERS=N` pone otro número, de 10 a 20000. `compose.yaml` rota los registros del contenedor (3 archivos de 10 MB), lo ejecuta con `no-new-privileges` y trae límites de memoria y CPU para quitarles el comentario y ajustarlos a las sesiones que esperes.

El contenedor tiene que llegar al puerto RDP de los equipos remotos; los paquetes de Wake-on-LAN solo salen de él con `--network host` (Linux).

## 13. Opción E: Kubernetes (Helm)

El chart está en `deploy/helm/mudeskclient` (en el zip y en el repositorio). Ejecuta la imagen de Docker en **un solo pod** (cada sesión RDP vive en un proceso PHP de ese pod, y la carpeta de datos se escribe con bloqueos de archivo, así que nunca ejecuta dos), con sus datos en un volumen que se queda al desinstalarlo:

```bash
helm install mudesk deploy/helm/mudeskclient
kubectl port-forward svc/mudesk-mudeskclient 8443:443
kubectl exec deploy/mudesk-mudeskclient -- cat /var/www/mudesk/data/setup-code.php
```

Abre `https://localhost:8443` mientras el puerto está redirigido, lee después el código de instalación en otra terminal (su segunda línea: la página lo crea al abrirse por primera vez) y escríbelo. Los valores (`deploy/helm/mudeskclient/values.yaml`; da los tuyos con `-f tus-valores.yaml`) fijan:

- **Cómo se llega a él**: `service.type` `LoadBalancer` con `service.externalTrafficPolicy: Local` conserva la dirección de cada cliente (la usan los bloqueos de acceso y los clientes permitidos). Con `ingress.enabled` el chart crea un Ingress con lo que una sesión necesita de ingress-nginx (HTTPS hasta el pod, peticiones abiertas durante horas, nada acumulado, cuerpos de hasta 8 MB; los WebSocket pasan tal cual, para el servicio WebSocket de la imagen); entonces pon las direcciones del controlador de ingress en `trusted_proxies`, o todos los clientes cuentan como una sola dirección. La puerta de enlace para Conexión a Escritorio remoto ([RD-GATEWAY](RD-GATEWAY.md)) con clientes anteriores a Windows 10 necesita `olderTransport: true` y, detrás de ingress-nginx, `client-body-timeout: "86400"` en el ConfigMap del controlador (no hay anotación para ello); el segundo Ingress del chart (`<nombre>-gateway`) ya acepta cuerpos de cualquier tamaño.
- **Tu certificado**: `tls.existingSecret`, un secreto de tipo `kubernetes.io/tls`; sin él, se crea un certificado autofirmado al primer arranque (para el nombre de `hostname`) y se guarda en un pequeño volumen propio.
- **`config.php`**: `config`, su texto completo (ver `config.sample.php`).
- **Tamaño**: `resources` (los procesos de Apache a la vez salen de su memoria; `workers` pone otro número) y `persistence.data.size` (ver [HOSTING](HOSTING.md), *Capacidad*); `nodeSelector`, `tolerations`, `affinity` y `podAnnotations` pasan al pod tal como los des.

El pod está listo mientras `health.php` dice que la pasarela funciona (con una lista de clientes permitidos, añade las direcciones de los nodos: el kubelet pregunta desde ellas), y vivo mientras Apache responde, así que una restauración en marcha nunca se corta con un reinicio. Para actualizar, en la carpeta de la versión nueva: `helm upgrade mudesk deploy/helm/mudeskclient -f tus-valores.yaml` (sin `-f` si no diste ninguno). Tiene que llegar al puerto RDP de los equipos remotos; Wake-on-LAN no sale de la red de un pod.

## 14. Opción F: Proxmox VE (un contenedor LXC)

En el host de Proxmox, como root, dentro de un MuDeskClient descomprimido (el zip de una versión, o un clon del repositorio):

```bash
bash deploy/proxmox/create-lxc.sh --hostname mudesk --storage local-lvm --bridge vmbr0
```

Crea un contenedor Debian 12 sin privilegios (2 núcleos, 2 GB y 8 GB de disco por defecto; `--cores`, `--memory`, `--disk`, `--ip 192.168.1.50/24 --gw 192.168.1.1` para una dirección fija, `--template-storage` para el almacenamiento donde se descarga la plantilla de Debian, `local` por defecto, `--id`, `--version`, `--workers`), que arranca con el host, e instala en él MuDeskClient (el mismo desde el que se ejecuta; con `--version`, esa versión de GitHub) con `deploy/lxc/install.sh`: Apache y PHP de Debian, HTTPS con un certificado autofirmado (o el tuyo en `/etc/mudesk/tls`), solo `public/` servido, HTTP sin cifrar enviado a HTTPS, los ajustes de Apache y PHP de la imagen de Docker y el servicio WebSocket (el servicio de systemd `mudesk-ws`). Al terminar muestra la dirección y el código de instalación.

`deploy/lxc/install.sh` también funciona solo, como root, en cualquier Debian 12 o posterior o Ubuntu 22.04 o posterior (otro contenedor LXC, una máquina virtual, un servidor; no en uno que ya tenga otras webs: desactiva el sitio por defecto de Apache y pone el suyo): `bash install.sh` descarga la última versión (`--version X.Y.Z` para otra, `--from CARPETA` para una descomprimida) y comprueba su ZIP con el `SHA256SUMS` publicado con ella (se detiene si no coinciden); `--hostname NOMBRE` es el nombre de su certificado autofirmado, `--workers N` los procesos de Apache a la vez (sin él, según la memoria de la máquina, 256 como mínimo, y 1024 como máximo en un contenedor sin límite de memoria) y `--older-transport` permite a la puerta de enlace para Conexión a Escritorio remoto atender clientes anteriores a Windows 10 ([RD-GATEWAY](RD-GATEWAY.md)). Ejecútalo de nuevo para actualizar: se sustituye el código y se quedan `data/` y `config.php` (en el contenedor creado arriba: `pct exec ID -- bash /root/mudesk-install.sh`; si se creó con la 1.5.0 o una anterior, pon antes en él el script nuevo (el antiguo pone siempre 256 procesos de Apache), desde la carpeta de la versión nueva en el host: `pct push ID deploy/lxc/install.sh /root/mudesk-install.sh`); vuelve a dar `--workers` y `--older-transport`, o recuperan sus valores por defecto.
