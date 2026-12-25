# Cómo contribuir

[English](CONTRIBUTING.md) · [miguelenred.es/mudeskclient](https://miguelenred.es/mudeskclient)

Gracias por ayudar. Respeta estas normas:

1. **Sin dependencias.** El código del navegador es HTML/CSS/JavaScript sin más (módulos ES); el del servidor es PHP sin más, que solo necesita las extensiones `openssl` y `session` que trae (usa `sockets` en Windows y `pcntl` en Linux cuando están activadas, y funciona sin ellas; solo el instalador del servicio WebSocket para Windows pide `sockets`). Sin dependencias de Composer (`composer.json` solo describe el paquete), sin paquetes de npm al ejecutarse, sin CDN.
2. **PHP 8.1 a 8.6.** El código tiene que funcionar sin cambios en todas las versiones; ejecuta `php tests/run.php` y `php tests/fuzz.php --strict` en cada una que puedas (las extensiones en su `php.ini`, nunca con `-d`: `tests/run.php` se detiene si los PHP que arranca cargarían otras que él), y con Node.js cada `tests/*_unit.mjs` y `node tests/fuzz.mjs --strict` (ver [PRUEBAS](docs/es/PRUEBAS.md)).
3. **Código pequeño y limpio.** Sin variables, funciones ni archivos sin usar; sin archivos temporales olvidados.
4. **Nunca más lento.** Mide antes y después de cualquier cambio que toque la pantalla, la entrada o el transporte, y pon las cifras en la pull request.
5. **Pruebas.** Cada cambio crítico llega con una prueba que falla sin él (`tests/`).
6. **Documentación.** Actualiza el `README`, el `CHANGELOG`, `docs/` y, si le afecta, `SECURITY`, en inglés y en español, en la misma pull request; cada documento tiene las mismas líneas que su par.
7. **Seguridad.** Nunca subas secretos, nombres de equipos reales ni datos personales.
8. **Cabecera de los archivos.** Todo archivo de código (PHP, JavaScript, CSS, Python, C#, PowerShell, scripts de shell, YAML, el Dockerfile) empieza con la línea `MuDeskClient - https://miguelenred.es/mudeskclient - Apache License 2.0` como comentario. También los archivos de configuración del servidor web y de git (`.htaccess`, `web.config` tras su declaración XML, `.gitignore`, `.gitattributes`, `.dockerignore`), y cada documento lleva `miguelenred.es/mudeskclient` junto a su enlace de idioma; `tests/run.php` lo comprueba.

Miguel Sánchez es el autor: la idea del proyecto es suya, organiza el trabajo y fija la forma de trabajar (las normas de arriba son suyas). Ver *Autoría y forma de trabajo* en el [README](README.es.md).

Las contribuciones se aceptan con la licencia Apache 2.0, como el resto del proyecto (sección 5 de la [LICENSE](LICENSE)).

Referencias útiles: [arquitectura](docs/es/ARQUITECTURA.md), [pruebas](docs/es/PRUEBAS.md), [hoja de ruta](docs/es/HOJA-DE-RUTA.md).
