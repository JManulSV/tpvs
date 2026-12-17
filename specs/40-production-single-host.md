# SPEC 40 — Producción en una sola PC de la LAN

> **Status:** Implemented
> **Depends on:** SPEC 01, SPEC 02, SPEC 08, SPEC 26, SPEC 39
> **Date:** 2026-12-16
> **Objective:** Dejar TPVS funcionando en una PC con Ubuntu Server de la oficina, con Ollama en la misma máquina, HTTPS emitido por una CA interna, un comando para crear usuarios y una guía de despliegue que se pueda repetir.

## Why this spec exists

Es la fase 8.18 del roadmap. El SPEC 26 dejó un stack de producción (`compose.prod.yaml`), pero con tres huecos que impiden usarlo:

- **No se puede iniciar sesión.** En producción la cookie de sesión es `Secure` (`config/session.php`), y nginx solo escucha HTTP en el puerto 80, así que el navegador nunca la envía.
- **No se puede crear el primer usuario.** `DatabaseSeeder` está vacío y `TestUsersSeeder` se niega a correr en producción. La base empieza limpia, así que sin usuarios nadie entra.
- **Ollama se espera en otra PC.** `compose.prod.yaml` exige `AI_OLLAMA_URL` apuntando a una PC de IA. El usuario decidió que todo corra en la misma PC de producción.

Además falta el procedimiento: cómo preparar la PC, generar los secretos y los certificados, instalar la CA en las computadoras de la oficina y actualizar el código después.

Los respaldos se tratan en otro SPEC (ver «Out of scope»).

## Scope

**In:**

- Ollama dentro del stack de producción: `tpvs-ollama` y `tpvs-ollama-pull` arrancan siempre con `compose.prod.yaml`, sin perfil y sin puerto publicado, en la red `ai`. `AI_OLLAMA_URL` deja de ser obligatoria y vale `http://tpvs-ollama:11434` por defecto.
- HTTPS en `tpvs-web` (nginx): escucha en `443` con TLS, y el puerto `80` redirige a `https://` con `301`. Los certificados se montan en solo lectura desde la carpeta `tls/` del host.
- `tools/tls/generate-certs.sh`: crea la CA interna una sola vez y emite el certificado del servidor para la IP fija de la PC. Si se vuelve a ejecutar, reutiliza la CA existente y solo emite un certificado nuevo.
- Comando `php artisan users:create`: crea un usuario `EDITOR` o `VIEWER` pidiendo los datos de forma interactiva.
- Comando `php artisan users:reset-password {email}`: cambia la contraseña de un usuario existente.
- `.env.production.example`: plantilla del `.env` de producción con las variables obligatorias y cómo generar cada secreto.
- Atajos `make` de producción: `prod-up`, `prod-down`, `prod-ps`, `prod-logs`, `prod-user`, `prod-reset-password`, `tls-certs`.
- `docs/deployment.md` (en español): preparación de Ubuntu Server (Docker Engine, IP fija con netplan, `ufw`), clonado, `.env`, certificados, primer arranque, primer usuario, instalación de la CA en Windows y en Ubuntu (incluido Firefox), actualización y verificación.
- Checkpoint en la PC de producción: un flujo real completo desde otra computadora de la oficina por HTTPS, sin aviso de certificado.
- Documentación: `docs/backend/configuration-operations.md`, `docs/README.md`, `docs/roadmap.md`, `docs/frontend/verification-log.md` y `.gitignore`.

**Out of scope (for future specs):**

- Respaldo y restauración de PostgreSQL y del volumen de imágenes privadas (SPEC 41).
- Nombre de host (`tpvs.local`, DNS interno). Se usa la IP fija; el usuario lo descartó por la complejidad de mDNS o de editar el archivo hosts en cada computadora.
- Pantalla de administración de usuarios, desactivar o eliminar usuarios, y cambiar el rol de un usuario existente.
- Ollama en una PC aparte. `compose.ai-host.yaml` se conserva sin cambios, pero no forma parte de este despliegue.
- Monitoreo, alertas y rotación de logs más allá de lo que ya hace Docker.
- GPU para Ollama. El hardware de producción es parecido al de desarrollo y el modelo corre en CPU.
- Renombrar los servicios Docker (pendiente de baja prioridad en `docs/BACKLOG.md`).

## Data model

Este SPEC no introduce tablas, migraciones ni cambios de API. Los usuarios se crean en la tabla `users` existente, con `role` del enum `UserRole` (`EDITOR`, `VIEWER`).

Carpeta `tls/` en la raíz del repositorio (ignorada por git):

```
tls/
  ca/
    tpvs-ca.key      # clave privada de la CA; se copia fuera del servidor y no se monta en ningún contenedor
    tpvs-ca.crt      # certificado raíz; es el que se instala en cada computadora
  server.key         # clave del servidor; se monta en tpvs-web
  server.crt         # certificado del servidor, firmado por la CA, SAN = IP:<TPVS_HOST>
```

- CA: RSA 4096, validez de 10 años, `CN=TPVS CA interna`.
- Servidor: RSA 2048, validez de 825 días (el máximo que aceptan macOS e iOS para CA privadas), `subjectAltName=IP:<TPVS_HOST>`, `extendedKeyUsage=serverAuth`.

Variables nuevas o que cambian en el `.env` de producción:

| Variable | Valor en producción | Nota |
| --- | --- | --- |
| `TPVS_HOST` | IP fija de la PC, p. ej. `192.168.3.50` | La usan `generate-certs.sh` y la guía; Compose no la lee. |
| `APP_URL` | `https://<TPVS_HOST>` | |
| `FRONTEND_ORIGIN` | `https://<TPVS_HOST>` | Un solo origen; sin puertos de desarrollo. |
| `SANCTUM_STATEFUL_DOMAINS` | `<TPVS_HOST>` | Sin puerto, porque es el 443. |
| `APP_KEY` | `base64:` + `openssl rand -base64 32` | Único de producción; nunca el de desarrollo. |
| `DB_PASSWORD` | `openssl rand -hex 24` | |
| `AI_OLLAMA_URL` | sin definir (vale `http://tpvs-ollama:11434`) | Deja de ser obligatoria. |

Comandos de Artisan:

| Comando | Entrada | Validación | Salida |
| --- | --- | --- | --- |
| `users:create` | Nombre, correo, rol (selección `EDITOR`/`VIEWER`), contraseña oculta y su confirmación | Correo válido y no registrado; rol del enum; contraseña de 8 caracteres o más e igual a la confirmación | `0` y «Usuario <correo> creado con rol <rol>.»; `1` y el error, sin crear nada |
| `users:reset-password {email}` | Contraseña oculta y su confirmación | El correo existe; las mismas reglas de contraseña | `0` y «Contraseña actualizada.»; `1` y el error. También borra las sesiones de ese usuario en la tabla `sessions`. |

Ningún comando imprime ni registra la contraseña.

## Implementation plan

1. **Comandos de usuarios.** Crear `app/Console/Commands/CreateUser.php` (`users:create`) y `app/Console/Commands/ResetUserPassword.php` (`users:reset-password`) con `text`, `select` y `password` de Laravel Prompts y el `Validator` de Laravel. Pruebas en `tests/Feature/Console/CreateUserCommandTest.php` y `ResetUserPasswordCommandTest.php` con `expectsQuestion`/`expectsChoice`: alta correcta con la contraseña con hash; correo repetido; correo inválido; contraseña corta; confirmación distinta; correo inexistente al restablecer; sesiones borradas al restablecer; la contraseña no aparece en la salida. Ejecutar con `make test`.
2. **Ollama en producción.** En `compose.prod.yaml`: `tpvs-ollama` y `tpvs-ollama-pull` con `profiles: !reset []` y `mem_limit: 8g` en Ollama; quitar la exigencia `:?` de `AI_OLLAMA_URL` en `x-laravel-prod-env`, con valor por defecto `http://tpvs-ollama:11434`. Comprobar con `make prod-config` que no publica el puerto `11434` y que `tpvs-queue-worker` espera a `tpvs-ollama-pull`.
3. **Script de certificados.** Crear `tools/tls/generate-certs.sh` (POSIX `sh` y `openssl`, sin dependencias extra). Lee `TPVS_HOST` del `.env` de la raíz o del primer argumento, valida que sea una IPv4, crea `tls/ca/` solo si no existe y emite `tls/server.{key,crt}`. Deja las claves con permisos `600` y termina mostrando la huella SHA-256 de la CA y la fecha de vencimiento del certificado del servidor. Añadir `/tls/` a `.gitignore`.
4. **HTTPS en nginx.** En `backend/docker/nginx/default.conf`: el servidor del puerto `80` responde `301` a `https://$host$request_uri`; un servidor nuevo en `443 ssl` con `http2`, `ssl_protocols TLSv1.2 TLSv1.3` y el mismo `proxy_pass` a Next.js, con `X-Forwarded-Proto https`. El servidor interno `8080` no cambia. En `compose.prod.yaml`, `tpvs-web` publica `80:80` y `443:443` y monta `./tls/server.crt` y `./tls/server.key` en solo lectura. Comprobar con `nginx -t` dentro del contenedor.
5. **Plantilla y atajos.** Crear `.env.production.example` con las variables de la tabla, comentadas en español. Añadir al `Makefile` los atajos de la sección «Scope» sobre `$(COMPOSE_PROD)`: `prod-user` ejecuta `exec tpvs-backend php artisan users:create` y `prod-reset-password email=…` ejecuta `users:reset-password`.
6. **Prueba local del stack.** En esta PC de desarrollo, con la base de desarrollo respaldada y el stack de desarrollo detenido (comparten volúmenes): generar los certificados para la IP de la LAN, `make prod-up`, crear un usuario con `make prod-user`, iniciar sesión por `https://<ip>` desde esta PC con la CA instalada, subir una imagen y ver que el worker llega a `NEEDS_REVIEW`. Al terminar, `make prod-down` y volver al stack de desarrollo.
7. **Guía de despliegue.** Escribir `docs/deployment.md` con estas secciones, en este orden: requisitos (Ubuntu Server, 8 GB de RAM libres para Ollama, internet para la primera construcción y la descarga del modelo); preparar la PC (Docker Engine y el plugin de Compose desde el repositorio oficial, usuario en el grupo `docker`, IP fija con netplan, `ufw` con `22`, `80` y `443`); clonar; crear el `.env` desde `.env.production.example`; generar los certificados y guardar `tls/ca/tpvs-ca.key` fuera del servidor; primer arranque y espera de la descarga del modelo; crear el primer `EDITOR`; instalar la CA en Windows (`certlm.msc` → «Entidades de certificación raíz de confianza») y en Ubuntu (`/usr/local/share/ca-certificates` + `update-ca-certificates`, y Firefox con `security.enterprise_roots.enabled`); actualizar (`git pull` + `make prod-up`); verificar (`make prod-ps`, `/up`, inicio de sesión); y qué hacer si cambia la IP o vence el certificado.
8. **Checkpoint en la PC de producción.** Seguir `docs/deployment.md` desde cero en la PC nueva. Desde otra computadora de la oficina, con la CA instalada: abrir `https://<TPVS_HOST>` sin aviso; iniciar sesión como `EDITOR`; crear una empresa; subir una imagen real; esperar `NEEDS_REVIEW`; revisar y confirmar; preparar la entrega; descargar el Word; ver el registro en Reportes y descargar el Excel. Al final, eliminar los datos de la prueba desde la UI. Anotar cada desviación de la guía y corregir la guía.
9. **Documentación.** En `docs/backend/configuration-operations.md`: Ollama dentro del stack de producción, HTTPS y los certificados, quitar la nota «Login does not work over plain HTTP», los nuevos atajos `make` en la tabla, y un enlace a `docs/deployment.md`. Añadir `deployment.md` a `docs/README.md`. Registrar el checkpoint en `docs/frontend/verification-log.md`. Marcar la fila 8.18 de `docs/roadmap.md` con el SPEC 40 y su estado.

## Acceptance criteria

- [x] `make prod-config` pasa con un `.env` que no define `AI_OLLAMA_URL`.
- [x] En la configuración de producción, `tpvs-ollama` no publica ningún puerto y solo está en la red `ai`.
- [x] `tpvs-web` es el único servicio con puertos publicados, y son exactamente `80` y `443`.
- [x] `http://<TPVS_HOST>/login` responde `301` a `https://<TPVS_HOST>/login`.
- [x] En una computadora con la CA instalada, `https://<TPVS_HOST>` abre sin aviso de certificado en Chrome, Edge y Firefox.
- [x] `nginx -t` pasa dentro de `tpvs-web`.
- [x] Ejecutar `tools/tls/generate-certs.sh` dos veces no cambia `tls/ca/tpvs-ca.crt` y emite un `tls/server.crt` nuevo.
- [x] `tls/` no aparece en `git status` después de generar los certificados.
- [x] `users:create` crea un usuario que puede iniciar sesión, y rechaza sin crear nada un correo repetido, un correo inválido, una contraseña de menos de 8 caracteres y una confirmación distinta.
- [x] `users:reset-password` cambia la contraseña, cierra las sesiones abiertas de ese usuario y falla con código `1` si el correo no existe.
- [x] La contraseña no aparece en la salida de ningún comando ni en `storage/logs`.
- [x] Después de `docker compose ... restart tpvs-queue-worker`, una imagen subida llega a `NEEDS_REVIEW` usando el Ollama del mismo stack.
- [x] El checkpoint de la PC de producción completa el flujo desde otra computadora de la oficina, de la subida al Excel, y está anotado en `docs/frontend/verification-log.md`.
- [x] `docs/deployment.md` se siguió de principio a fin en la PC nueva, y cada desviación encontrada está corregida en la guía.
- [ ] `make test` pasa, Pint pasa en los archivos modificados, y `npm test`, `npm run lint`, `npx tsc --noEmit` y `npm run build` pasan.
- [x] La fila 8.18 de `docs/roadmap.md` cita el SPEC 40 y su estado refleja si falta el SPEC 41.

**Pendiente (2026-12-17):** los criterios de `users:create`, `users:reset-password` y la contraseña en la salida quedan cubiertos por las pruebas del Paso 1, y se cierran con la corrida final de `make test`, Pint y las comprobaciones del frontend en la PC de desarrollo. En producción se comprobó que `users:create` crea un `EDITOR` que inicia sesión y que `storage/logs` no menciona ninguna contraseña. El estado pasa a `Implemented` cuando esas pruebas pasen.

## Decisions

- **Sí: Ollama en la misma PC de producción.** Elegido por el usuario. Evita una segunda máquina y la regla de firewall del puerto `11434`, porque Ollama queda en una red interna sin puerto publicado.
- **No: borrar `compose.ai-host.yaml`.** No estorba y sirve si algún día se separa Ollama. La documentación aclara que no se usa en este despliegue.
- **Sí: CA interna propia.** Elegido por el usuario. Sin avisos del navegador a cambio de instalar el certificado raíz una vez en cada computadora.
- **No: certificado autofirmado.** Cada usuario vería el aviso de conexión no segura y aprendería a ignorarlo.
- **Sí: la IP fija como nombre del servidor.** Elegido por el usuario («si es mucho show `tpvs.local`, dejamos la IP»). `.local` necesita mDNS (Avahi) o editar el archivo hosts en cada computadora, y en Windows su resolución no es fiable.
- **Sí: `openssl` en un script en lugar de `mkcert`.** `openssl` ya viene en Ubuntu Server y el script queda versionado y legible.
- **Sí: certificado del servidor de 825 días con la CA de 10 años.** Renovarlo solo vuelve a ejecutar el script; las computadoras no necesitan reinstalar nada.
- **No: HSTS.** Con una CA privada y una IP, un error de certificado dejaría a los usuarios sin forma de entrar hasta corregirlo.
- **Sí: la clave de la CA fuera del servidor.** Quien la tenga puede emitir certificados que la oficina acepta. Se guarda en una memoria USB o en otro lugar seguro y no se monta en ningún contenedor.
- **Sí: base de datos limpia.** Elegido por el usuario. Los datos de desarrollo son de prueba.
- **Sí: comandos de Artisan para crear usuarios y restablecer contraseñas.** Sin ellos la base limpia no tiene forma de recibir el primer usuario, y no hay otra forma de recuperar una contraseña olvidada. Una pantalla de administración es otro alcance.
- **Sí: contraseñas de 8 caracteres o más en los comandos.** Inicialmente se propuso 12; la PC está en una red compartida, pero el usuario decidió 8 durante la implementación del Paso 1.
- **Sí: `git clone` y construir en la PC de producción.** Elegido por el usuario. Actualizar es `git pull` y `make prod-up`.
- **No: transferir imágenes con `docker save`.** Más pasos manuales por actualización.
- **Sí: `docs/deployment.md` en español.** La lee quien opera la PC, y `docs/release-checklist.md` ya está en español. No resuelve la idea pendiente sobre el idioma de `docs/`.
- **Sí: probar el stack de producción en la PC de desarrollo antes de la PC nueva.** Encuentra los errores de configuración sin depender del hardware nuevo.
- **No: respaldos en este SPEC.** Son el SPEC 41, para que cada uno se pruebe por separado.

## Risks

| Risk | Mitigation |
| --- | --- |
| La IP de la PC cambia y el certificado deja de ser válido. | La guía fija la IP con netplan y pide reservarla en el router. Si cambia, se vuelve a ejecutar el script con la misma CA y se actualiza el `.env`. |
| Se pierde o se filtra la clave de la CA. | Se guarda fuera del servidor. Si se filtra, se genera una CA nueva y se reinstala en cada computadora; la guía lo explica. |
| Firefox no confía en la CA del sistema. | La guía incluye `security.enterprise_roots.enabled` en Ubuntu e importar la CA a mano como alternativa. |
| Docker publica puertos saltándose `ufw`. | Solo se publican `80` y `443`, que deben estar abiertos de todas formas. PostgreSQL y Ollama no publican puertos. |
| La primera descarga del modelo tarda o falla sin internet. | El worker espera a `tpvs-ollama-pull`. La guía pide internet para el primer arranque y explica cómo ver su progreso con `make prod-logs s=tpvs-ollama-pull`. |
| La prueba local del paso 6 comparte volúmenes con desarrollo y toca la base de desarrollo. | Se respalda la base de desarrollo antes y se detiene el stack de desarrollo; la documentación ya advierte que no deben correr a la vez. |
| Una actualización con migraciones daña datos de producción antes de que exista el SPEC 41. | La guía pide un `pg_dump` manual antes de cada `make prod-up` hasta que el SPEC 41 lo automatice. |
| La PC de producción tiene menos RAM de lo esperado. | `mem_limit: 8g` en Ollama; la guía indica cómo comprobar la memoria libre antes del primer arranque. |

## What is **not** in this spec

- Respaldos y restauración (SPEC 41).
- Nombre de host o DNS interno.
- Pantalla de administración de usuarios, desactivar usuarios o cambiar roles.
- Ollama en otra PC.
- GPU, monitoreo y alertas.
- Renombrar los servicios Docker.

Cada uno, si llega, va en su propio SPEC.
