# Contributing

[Español](CONTRIBUTING.es.md) · [miguelenred.es/mudeskclient](https://miguelenred.es/mudeskclient)

Thank you for helping. Please keep these rules:

1. **No dependencies.** Browser code is plain HTML/CSS/JavaScript (ES modules); server code is plain PHP that needs only the bundled `openssl` and `session` extensions (it uses `sockets` on Windows and `pcntl` on Linux where they are on, and works without them; only the WebSocket service's installer for Windows asks for `sockets`). No Composer dependencies (`composer.json` only describes the package), no npm packages at runtime, no CDN.
2. **PHP 8.1 to 8.6.** Code must run unchanged on every version; run `php tests/run.php` and `php tests/fuzz.php --strict` on each one you can (extensions in its `php.ini`, never with `-d`: `tests/run.php` stops when the PHPs it starts would load others than itself), and with Node.js every `tests/*_unit.mjs` and `node tests/fuzz.mjs --strict` (see [TESTING](docs/TESTING.md)).
3. **Small, clean code.** No unused variables, functions or files; no temporary files left behind.
4. **Never slower.** Measure before and after any change that touches the screen, input or transport paths, and include the numbers in the pull request.
5. **Tests.** Every critical change comes with a test that fails without it (`tests/`).
6. **Documentation.** Update the `README`, the `CHANGELOG`, `docs/` and, when it concerns it, `SECURITY`, in English and in Spanish, in the same pull request; each document keeps the same lines as its pair.
7. **Security.** Never commit secrets, real host names or personal data.
8. **File header.** Every code file (PHP, JavaScript, CSS, Python, C#, PowerShell, shell scripts, YAML, the Dockerfile) starts with the line `MuDeskClient - https://miguelenred.es/mudeskclient - Apache License 2.0` as a comment. So do the configuration files of the web server and git (`.htaccess`, `web.config` after its XML declaration, `.gitignore`, `.gitattributes`, `.dockerignore`), and every document carries `miguelenred.es/mudeskclient` next to its language link; `tests/run.php` checks it.

Miguel Sánchez is the author: the idea of the project is his, he organizes the work and he sets the way of working (the rules above are his). See *Authorship and way of working* in the [README](README.md).

Contributions are accepted under the Apache License 2.0, as the rest of the project (section 5 of the [LICENSE](LICENSE)).

Useful references: [architecture](docs/ARCHITECTURE.md), [testing](docs/TESTING.md), [roadmap](docs/ROADMAP.md).
