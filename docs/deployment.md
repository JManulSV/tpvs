# Despliegue en la PC de la oficina

Guía para dejar TPVS funcionando en **una sola PC con Ubuntu Server** de la oficina: la aplicación, PostgreSQL y Ollama corren en la misma máquina, y las computadoras de la oficina entran por HTTPS a la IP fija de la PC.

Los comandos se ejecutan en la PC de producción, salvo que se indique otra cosa. Cada paso se puede repetir.

Los respaldos todavía no están automatizados: están previstos para un SPEC posterior (ver [`BACKLOG.md`](BACKLOG.md)). Mientras tanto, hacer la copia manual del paso 9 antes de cada actualización.

## 1. Requisitos

- **Ubuntu Server** (LTS) instalado, con acceso SSH.
- **8 GB de RAM libres** para Ollama, además de lo que usan la aplicación y PostgreSQL.
- **Internet** para la primera construcción de las imágenes y la descarga del modelo de IA (unos 3 GB). Después, la PC puede quedarse en la LAN.
- Una cuenta con permisos de `sudo`.

## 2. Preparar la PC

### 2.1 Docker Engine y el plugin de Compose

Instalar desde el repositorio oficial de Docker, no desde el paquete `docker.io` de Ubuntu. El primer bloque también instala `git`, `make` y `openssl`, que se usan en el resto de la guía (Ubuntu Server no incluye `make`):

```bash
sudo apt-get update
sudo apt-get install -y ca-certificates curl git make openssl
sudo install -m 0755 -d /etc/apt/keyrings
sudo curl -fsSL https://download.docker.com/linux/ubuntu/gpg -o /etc/apt/keyrings/docker.asc
sudo chmod a+r /etc/apt/keyrings/docker.asc
echo "deb [arch=$(dpkg --print-architecture) signed-by=/etc/apt/keyrings/docker.asc] https://download.docker.com/linux/ubuntu $(. /etc/os-release && echo "${UBUNTU_CODENAME:-$VERSION_CODENAME}") stable" | sudo tee /etc/apt/sources.list.d/docker.list > /dev/null
sudo apt-get update
sudo apt-get install -y docker-ce docker-ce-cli containerd.io docker-buildx-plugin docker-compose-plugin
```

Agregar el usuario al grupo `docker` y cerrar sesión para que surta efecto:

```bash
sudo usermod -aG docker "$USER"
exit   # volver a entrar por SSH
```

Comprobar:

```bash
docker compose version
docker run --rm hello-world
```

### 2.2 IP fija con netplan

La IP de la PC es la dirección a la que se conectan las computadoras de la oficina, y va en el certificado. Debe ser fija.

Consultar el nombre de la interfaz de red (`ip -br addr`) y editar un archivo de netplan. Reemplazar los valores entre `< >`:

```yaml
# /etc/netplan/01-tpvs.yaml
network:
  version: 2
  ethernets:
    <interfaz>:
      dhcp4: false
      addresses:
        - <ip-fija>/<prefijo>        # p. ej. 192.168.3.50/24
      routes:
        - to: default
          via: <puerta-de-enlace>    # p. ej. 192.168.3.1
      nameservers:
        addresses: [<dns>]           # p. ej. 192.168.3.1
```

Aplicar con confirmación. Si la conexión se pierde, netplan vuelve a la configuración anterior:

```bash
sudo chmod 600 /etc/netplan/01-tpvs.yaml
sudo netplan try
```

Anotar la IP: será `TPVS_HOST`.

### 2.3 Firewall (ufw)

Permitir SSH **antes** de activar el firewall, para no quedar fuera de la PC:

```bash
sudo ufw allow 22/tcp
sudo ufw allow 80/tcp
sudo ufw allow 443/tcp
sudo ufw enable
sudo ufw status
```

El puerto 11434 de Ollama no se abre: Ollama solo está disponible dentro de Docker.

## 3. Clonar el repositorio

```bash
git clone https://github.com/JManulSV/tpvs.git
cd tpvs
git checkout v1.0.0      # la versión a instalar; producción usa tags, no main
```

## 4. Crear el `.env` de producción

```bash
cp .env.production.example .env
```

Editar `.env` y reemplazar cada valor marcado con `< >`:

| Variable | Qué poner |
| --- | --- |
| `TPVS_HOST` | La IP fija de la PC. Lo usan `make tls-certs` y las URLs. |
| `APP_KEY` | Generar una vez: `echo "base64:$(openssl rand -base64 32)"`. |
| `APP_URL`, `FRONTEND_ORIGIN` | `https://<TPVS_HOST>`. |
| `SANCTUM_STATEFUL_DOMAINS` | `<TPVS_HOST>`, sin puerto. |
| `DB_PASSWORD` | Generar una: `openssl rand -hex 24`. |

**Generar `DB_PASSWORD` antes del primer arranque.** PostgreSQL toma la contraseña solo al crear su volumen. Si se cambia después, la base no la adopta, y hay que borrar el volumen para cambiarla (lo que elimina los datos).

El `.env` no se sube a git. Proteger el archivo:

```bash
chmod 600 .env
```

## 5. Generar los certificados

```bash
make tls-certs
```

El comando lee `TPVS_HOST` del `.env` y hace lo siguiente:

- Crea la **CA interna** (`tls/ca/tpvs-ca.key` y `tls/ca/tpvs-ca.crt`) solo la primera vez.
- Emite el certificado del servidor (`tls/server.crt` y `tls/server.key`) para la IP. Se puede volver a ejecutar.

Al terminar muestra la **huella SHA-256 de la CA** y la fecha de vencimiento del certificado del servidor. Anotar la huella: sirve para comprobar que la CA instalada en las otras computadoras es la misma.

**Guardar `tls/ca/tpvs-ca.key` fuera del servidor**, por ejemplo en un disco o un gestor de contraseñas. Quien tenga esa clave puede emitir certificados que el navegador acepte. Después de copiarla, borrarla del servidor:

```bash
rm tls/ca/tpvs-ca.key   # solo después de guardar una copia fuera del servidor
```

Si se borra, no se puede emitir un certificado nuevo firmado por la misma CA, y habría que crear una CA nueva e instalarla otra vez en todas las computadoras.

## 6. Primer arranque

```bash
make prod-up
```

La primera vez construye las imágenes y arranca todo, incluido Ollama. El servicio `tpvs-ollama-pull` descarga el modelo `qwen2.5vl:3b` (unos 3 GB) y termina cuando está listo. Puede tardar varios minutos según la conexión.

Esperar a que todo esté sano:

```bash
make prod-ps
```

Deben verse `tpvs-backend`, `tpvs-frontend`, `tpvs-ollama` y `tpvs-web` como `healthy`, y `tpvs-migrate` y `tpvs-ollama-pull` como `Exited (0)`. Si `tpvs-web` no arranca, revisar `make prod-logs s=tpvs-web`.

## 7. Crear el primer usuario

No hay usuarios al inicio. Crear el primer `EDITOR` de forma interactiva:

```bash
make prod-user
```

El comando pide nombre, correo, rol (`EDITOR` o `VIEWER`), y la contraseña dos veces. La contraseña debe tener **al menos 8 caracteres**. Si algo no es válido, el comando lo indica y no crea nada.

Para cambiar la contraseña de un usuario existente (también cierra sus sesiones abiertas):

```bash
make prod-reset-password email=<correo>
```

## 8. Instalar la CA en las computadoras de la oficina

Copiar `tls/ca/tpvs-ca.crt` a cada computadora que va a abrir TPVS. Es el **certificado** de la CA (`.crt`), no la clave: el archivo `tpvs-ca.key` nunca se copia a estas computadoras.

**Usar siempre el archivo de la PC de producción.** Cada PC donde se ejecuta `make tls-certs` crea su propia CA, y todas se llaman **TPVS CA interna**. Si se instala la de la PC de desarrollo, aparece en la lista con el nombre correcto, pero el navegador sigue mostrando el aviso. Solo la huella las distingue.

Consultar la huella de la CA en la PC de producción:

```bash
openssl x509 -in tls/ca/tpvs-ca.crt -noout -fingerprint -sha256   # la misma que mostró make tls-certs
openssl x509 -in tls/ca/tpvs-ca.crt -noout -fingerprint -sha1     # la que muestra Windows
```

### 8.1 Windows

Abrir PowerShell **como administrador**.

1. Copiar la CA desde la PC de producción (o desde una memoria USB), cambiando `<usuario>`, `<TPVS_HOST>` y la ruta del repositorio:

   ```powershell
   scp <usuario>@<TPVS_HOST>:<ruta-del-repositorio>/tls/ca/tpvs-ca.crt "$HOME\Downloads\tpvs-ca.crt"
   ```

2. Comprobar la huella. Debe ser igual a la SHA-1 de la PC de producción (Windows la muestra sin los dos puntos):

   ```powershell
   (Get-PfxCertificate "$HOME\Downloads\tpvs-ca.crt").Thumbprint
   ```

3. Instalarla en **Entidades de certificación raíz de confianza** del equipo:

   ```powershell
   certutil -addstore -f Root "$HOME\Downloads\tpvs-ca.crt"
   ```

4. Cerrar todas las ventanas de los navegadores y abrir `https://<TPVS_HOST>`.

También se puede instalar sin comandos: `Win + R` → `certlm.msc` → **Entidades de certificación raíz de confianza** → clic derecho en **Certificados** → **Todas las tareas** → **Importar**. No instalarla con doble clic en el archivo: Windows puede guardarla en otro almacén.

Chrome y Edge usan este almacén. Firefox puede necesitar la opción `security.enterprise_roots.enabled` (ver 8.2) si sigue mostrando el aviso.

### 8.2 Ubuntu (y Firefox)

En Ubuntu, instalar la CA en el almacén del sistema:

```bash
sudo cp tpvs-ca.crt /usr/local/share/ca-certificates/tpvs-ca.crt
sudo update-ca-certificates
```

Firefox no usa el almacén del sistema por defecto. Para que lo use:

1. Abrir `about:config` y aceptar la advertencia.
2. Buscar `security.enterprise_roots.enabled` y poner **true**.
3. Reiniciar Firefox.

## 9. Actualizar la aplicación

Antes de actualizar, guardar una copia de la base de datos. Las migraciones se aplican solas, y hasta que existan respaldos automáticos esta copia es la única forma de volver atrás:

```bash
cd tpvs
mkdir -p ~/respaldos && chmod 700 ~/respaldos
docker compose -f compose.yaml -f compose.prod.yaml exec -T tpvs-postgres \
  sh -c 'pg_dump -U "$POSTGRES_USER" -Fc "$POSTGRES_DB"' > ~/respaldos/tpvs-$(date +%F-%H%M).dump
ls -lh ~/respaldos   # el archivo nuevo no debe medir 0
```

Después, actualizar a la versión publicada (un tag `vX.Y.Z`, ver [`CHANGELOG.md`](../CHANGELOG.md)), no a la punta de `main`:

```bash
git fetch --tags
git checkout vX.Y.Z      # por ejemplo, v1.0.0
cat VERSION              # debe coincidir con el tag
make prod-up
```

`make prod-up` reconstruye las imágenes que cambiaron. `tpvs-migrate` aplica las migraciones nuevas antes de que arranque el backend. Revisar después con `make prod-ps`.

Git avisa de *detached HEAD* tras el `checkout` de un tag: es lo esperado, la PC de producción no hace commits.

Para volver a la versión anterior: restaurar la copia de la base hecha antes de actualizar (las migraciones nuevas pueden haber cambiado el esquema), hacer `git checkout` del tag anterior y `make prod-up`.

## 10. Verificar

En la PC de producción:

```bash
make prod-ps                                                     # todos healthy
docker compose -f compose.yaml -f compose.prod.yaml exec tpvs-web \
  wget -q -O /dev/null http://127.0.0.1:8080/up && echo "backend OK"   # debe imprimir "backend OK"
```

Desde una computadora de la oficina con la CA instalada:

1. Abrir `https://<TPVS_HOST>/login` **sin aviso de certificado**.
2. Iniciar sesión con el usuario creado en el paso 7.
3. Comprobar que `http://<TPVS_HOST>/login` redirige a `https://`.

## 11. Cambios frecuentes

### Cambió la IP de la PC

1. Actualizar la IP en netplan (paso 2.2) y en `.env`: `TPVS_HOST`, `APP_URL`, `FRONTEND_ORIGIN` y `SANCTUM_STATEFUL_DOMAINS`.
2. Volver a copiar `tpvs-ca.key` a `tls/ca/` desde la copia guardada (paso 5), emitir el certificado nuevo y reiniciar el proxy. Al terminar, borrar otra vez la clave del servidor:

   ```bash
   make tls-certs
   docker compose -f compose.yaml -f compose.prod.yaml restart tpvs-web
   ```

3. Las computadoras no necesitan reinstalar la CA: la CA es la misma. Solo cambia la dirección que usan.
4. Revisar también el firewall y el acceso a la nueva IP.

### Venció el certificado del servidor

El certificado del servidor dura 825 días. Antes de que venza, volver a copiar `tpvs-ca.key` a `tls/ca/` desde la copia guardada (paso 5), emitir uno nuevo con la misma CA y borrar otra vez la clave del servidor:

```bash
make tls-certs
docker compose -f compose.yaml -f compose.prod.yaml restart tpvs-web
```

No hace falta reinstalar nada en las computadoras.

### Vence la CA (10 años)

Hay que crear una CA nueva, emitir el certificado del servidor con ella e instalar la nueva CA en todas las computadoras. Para hacerlo, borrar `tls/` y volver a ejecutar `make tls-certs` (se pierde la CA anterior, así que conviene tener la lista de computadoras a la mano).

## Solución de problemas

- **El navegador muestra aviso de certificado:** la CA no está instalada en esa computadora, la instalada es de otra PC (todas se llaman igual), o la IP de la URL no coincide con la del certificado. Comprobar la huella (paso 8) y la barra de direcciones.
- **`make prod-up` dice que faltan `tls/server.crt` o `tls/server.key`:** ejecutar `make tls-certs`.
- **La base no acepta la contraseña nueva de `DB_PASSWORD`:** ver el paso 4. El volumen conserva la contraseña con la que se creó.
- **Los registros de imagen se quedan en `PENDING`:** revisar `make prod-logs s=tpvs-queue-worker` y que `tpvs-ollama` esté `healthy`.
- **Ver los logs de un servicio:** `make prod-logs s=<servicio>`.
