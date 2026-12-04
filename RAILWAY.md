# EcoVolt en Railway

Todo el sistema en un solo proyecto de Railway, con cuatro servicios:

| Servicio (nómbralo así) | Qué es | Origen |
|---|---|---|
| `mariadb` | Base de datos | Imagen Docker `mariadb:10.11` |
| `api` | API central (PHP) | Repositorio **EcoVoltApi** (usa su `Dockerfile`) |
| `web` | Página web (PHP) | Repositorio **EcoVoltWeb** (usa su `Dockerfile`) |
| `ktor` | Intermediario de la app móvil | Repositorio **EcoVolt-Backend** (usa su `Dockerfile`) |

Los servicios se hablan por la red privada de Railway (`*.railway.internal`, sin salir a internet). Solo `api`, `web` y `ktor` tienen dirección pública, y Railway les pone HTTPS solo.

Los nombres de arriba importan: las variables usan `${{api.RAILWAY_PRIVATE_DOMAIN}}` y similares. Si nombras distinto un servicio, cambia esas referencias.

## Antes de empezar

Genera tres claves distintas (una por línea), con PHP de XAMPP:

```powershell
C:\xampp\php\php.exe -r "echo bin2hex(random_bytes(32)), PHP_EOL, bin2hex(random_bytes(32)), PHP_EOL, bin2hex(random_bytes(32));"
```

- La primera es `APP_CLAVE`, solo de la API.
- La segunda es `PUSH_CLAVE`, la misma en `api` y en `ktor`.
- La tercera es `CLAVE_PROXY`, la misma en `api`, `web` y `ktor`.

Inventa también una contraseña larga para la base de datos.

## 1. Base de datos (`mariadb`)

1. **New → Docker Image** → `mariadb:10.11`. Renómbralo `mariadb`.
2. **Variables:**

   | Variable | Valor |
   |---|---|
   | `MARIADB_ROOT_PASSWORD` | Otra contraseña larga, solo para emergencias |
   | `MARIADB_DATABASE` | `ecovolt` |
   | `MARIADB_USER` | `ecovolt` |
   | `MARIADB_PASSWORD` | La contraseña de la base |

3. **Settings → Volumes → New Volume** en `/var/lib/mysql`. Sin el volumen, los datos se borran en cada reinicio.
4. No le generes dirección pública.

Tiene que ser **MariaDB**, no MySQL: las migraciones usan instrucciones que MySQL no acepta.

## 2. API (`api`)

1. **New → GitHub Repo → EcoVoltApi**. Renómbralo `api`.
2. **Settings → Volumes → New Volume** en `/var/www/html/storage/app` (fotos de reportes, lecturas y retos, y los respaldos de cada noche).
3. **Variables:**

   | Variable | Valor |
   |---|---|
   | `PORT` | `8080` |
   | `APP_ENTORNO` | `produccion` |
   | `APP_CLAVE` | La primera clave |
   | `DB_HOST` | `${{mariadb.RAILWAY_PRIVATE_DOMAIN}}` |
   | `DB_PUERTO` | `3306` |
   | `DB_NOMBRE` | `${{mariadb.MARIADB_DATABASE}}` |
   | `DB_USUARIO` | `${{mariadb.MARIADB_USER}}` |
   | `DB_CONTRASENA` | `${{mariadb.MARIADB_PASSWORD}}` |
   | `PROXIES_CONFIABLES` | (vacía) |
   | `CLAVE_PROXY` | La tercera clave |
   | `ENCABEZADO_IP` | `X-Real-IP` |
   | `PUSH_URL` | `http://${{ktor.RAILWAY_PRIVATE_DOMAIN}}:8080/interno/push` |
   | `PUSH_CLAVE` | La segunda clave |
   | `CORREO_BREVO_CLAVE` | Tu clave de Brevo (ver «Correo» abajo) |
   | `CORREO_REMITENTE` | El correo que verificaste en Brevo |
   | `CORREO_REMITENTE_NOMBRE` | `EcoVolt` |
   | `GOOGLE_CLIENTE_WEB` | El ID de cliente web de Google (si usas Google) |
   | `GOOGLE_CLIENTE_ESCRITORIO` | (opcional) |

   El resto de `.env.example` tiene valores por defecto que sirven.

4. **Settings → Networking → Generate Domain.** Queda algo como `https://api-produccion.up.railway.app`. La dirección de la API es esa más `/api/v1`.

Al arrancar, el contenedor corre `database/instalar.php`: crea las tablas y los catálogos y, en los siguientes despliegues, aplica solo las migraciones nuevas. Si la base todavía no responde, reintenta 10 veces. Revísalo en **Deployments → View logs**: debe decir `Listo. Base 'ecovolt' instalada.`

Para comprobarlo: `https://TU-API/api/v1/salud`.

## 3. Web (`web`)

1. **New → GitHub Repo → EcoVoltWeb**. Renómbralo `web`.
2. **Variables:**

   | Variable | Valor |
   |---|---|
   | `PORT` | `8080` |
   | `APP_ENTORNO` | `produccion` |
   | `API_URL` | `http://${{api.RAILWAY_PRIVATE_DOMAIN}}:8080/api/v1` |
   | `CLAVE_PROXY` | La tercera clave |
   | `ENCABEZADO_IP` | `X-Real-IP` |
   | `GOOGLE_CLIENTE_WEB` / `GOOGLE_SECRETO_WEB` | Los de Google (si usas Google) |
   | `GOOGLE_URL_REGRESO` | `https://TU-WEB/auth/google/regreso` |
   | `APP_MOVIL_URL` | Vacía si el APK firmado va en el repositorio EcoVoltWeb (`public/descargas/ecovolt.apk`). Solo si está publicado en otro lado: su enlace HTTPS. Sin APK ni enlace, la portada dice «Próximamente» |
   | `APP_MOVIL_VERSION` | La versión del APK, por ejemplo `1.0` |

3. **Generate Domain.** Esa es la dirección de la página.
4. Si usas Google: en Google Cloud Console, en el cliente web, agrega `https://TU-WEB/auth/google/regreso` como URI de redireccionamiento autorizado.

`API_URL` va por la red privada (`http`, sin salir a internet), así que no necesita HTTPS.

## 4. Intermediario de la app (`ktor`)

1. **New → GitHub Repo → EcoVolt-Backend**. Renómbralo `ktor`.
2. **Variables:**

   | Variable | Valor |
   |---|---|
   | `PORT` | `8080` |
   | `API_CENTRAL_URL` | `http://${{api.RAILWAY_PRIVATE_DOMAIN}}:8080/api/v1` |
   | `PUSH_CLAVE` | La segunda clave |
   | `CLAVE_PROXY` | La tercera clave |
   | `ENCABEZADO_IP` | `X-Real-IP` |
   | `FIREBASE_CREDENTIALS` | El contenido completo de `firebase-credenciales.json` |

3. **Generate Domain.** Esa dirección va en la app: `ecovolt.urlServidor=https://TU-KTOR` en `movil/frontend/gradle.properties`, y vuelves a compilar el APK.

Para comprobarlo: abre `https://TU-KTOR/health` desde el celular con datos móviles. `ip` debe ser la de tu celular, no una de Railway.

## 5. App de escritorio

En `config.properties`: `api.url=https://TU-API/api/v1`.

## 6. Correo

En los planes Free, Trial y Hobby, Railway bloquea el correo por SMTP. Por eso la API puede mandar los correos con la API de **Brevo**, por HTTPS:

1. Crea una cuenta gratuita en brevo.com. El plan gratuito permite 300 correos al día.
2. **Senders, Domains & Dedicated IPs → Senders → Add a sender**: agrega el correo que enviará los avisos y confírmalo desde su bandeja.
3. **SMTP & API → API Keys → Generate a new API key**.
4. En `api`: `CORREO_BREVO_CLAVE` con esa clave y `CORREO_REMITENTE` con el correo verificado.

Si `CORREO_BREVO_CLAVE` tiene valor, se usa Brevo; si no, SMTP (`CORREO_SMTP_*`), que solo funciona en el plan Pro de Railway.

## 7. Datos de prueba de la UPT (opcional)

Con la base recién instalada y sin datos:

1. Instala la CLI de Railway: `npm install -g @railway/cli`.
2. En una terminal: `railway login`, luego `railway link` (elige el proyecto) y `railway ssh --service api`. En PowerShell, si dice que «la ejecución de scripts está deshabilitada», usa `railway.cmd` en lugar de `railway`.
3. Dentro del contenedor:

   ```sh
   cd /var/www/html
   php database/cargar_upt.php
   chown -R www-data:www-data storage/app
   ```

   Carga la Universidad Politécnica de Tulancingo (código de acceso `UPT-TUL`) y copia sus fotos al volumen. Si la base ya tiene alguna institución, no hace nada. El `chown` hace falta porque las fotos se copian como `root` y Apache no podría leerlas.

Después **cambia las contraseñas** de esas cuentas: todas usan la de las cuentas de prueba, que está publicada en el repositorio.

Sin los datos de prueba, da de alta la institución y su administrador desde la app de escritorio.

## 8. Vaciar la base

Para empezar de cero (por ejemplo, para quitar los datos de prueba o una escuela registrada al probar), entra al contenedor como en el paso 7 y:

```sh
cd /var/www/html
php database/instalar.php --vaciar
```

Pide escribir el nombre de la base para confirmar. Borra **todos** los datos, las fotos y los respaldos del volumen y deja las tablas con los catálogos, sin ninguna escuela; no se puede deshacer. Después puedes volver a cargar los datos de la UPT (paso 7) o registrar la escuela desde el escritorio.

## 9. Tareas programadas: lecturas faltantes y respaldos de cada noche

No hay que configurar nada. Al arrancar, el contenedor de la API deja corriendo `php artisan programador`:

- **Cada hora** corre `lecturas:recordar`, que avisa (y manda push) al Responsable de lectura y a los administrativos si falta la lectura de inicio o de cierre de la semana. No repite avisos.
- **Una vez al día,** pasada la medianoche (hora de `ZONA_HORARIA_LOCAL`), guarda un respaldo de cada institución en el volumen (`storage/app/respaldos`) y conserva los últimos 7. Si el contenedor estaba apagado a medianoche, el respaldo se hace en cuanto arranca; un despliegue no lo repite.

- No sirve un servicio cron aparte: en Railway un volumen pertenece a un solo servicio y el cron no podría guardar los archivos donde la API los lee.
- En **Deployments → View logs** de `api` aparece cada noche `Respaldos generados: N.` Si una institución falla, sus Administrativos reciben un aviso y lo ven en la página **Respaldos** de la web.
- Los respaldos están firmados con `APP_CLAVE`: **no la cambies**, o los respaldos guardados dejan de poder restaurarse.
- Con más de una réplica de la API, pon `PROGRAMADOR=no` en todas menos una.
- Estos respaldos son por escuela y viven en el mismo volumen que la API: no sustituyen una copia de toda la base fuera de Railway (ver «Copias de la base» abajo).

## Resumen de claves que deben coincidir

| Clave | Servicios |
|---|---|
| `PUSH_CLAVE` | `api` y `ktor` |
| `CLAVE_PROXY` | `api`, `web` y `ktor` |
| `GOOGLE_CLIENTE_WEB` | `api` y `web` (y la app móvil al compilarla) |

## Notas

- **Costo:** Railway no tiene plan gratuito permanente. El plan Hobby cuesta 5 USD al mes con 5 USD de consumo incluido; con cuatro servicios encendidos todo el día, probablemente pagues algo más. Revisa el consumo en **Usage**.
- **Copias de la base:** Railway no respalda solo el volumen de MariaDB en todos los planes. Para respaldar a mano, entra con `railway ssh` al servicio `mariadb` y usa `mariadb-dump`.
- **Sesiones de la web:** se guardan dentro del contenedor; al volver a desplegar la web, los usuarios deben iniciar sesión otra vez.
- **Push que no llega:** en `api` → **Variables**, `PUSH_URL` debe verse como `http://ktor.railway.internal:8080/interno/push`. Si se ve `http://:8080/...`, la referencia `${{ktor.RAILWAY_PRIVATE_DOMAIN}}` no se resolvió (por ejemplo, se escribió antes de crear `ktor`): vuelve a guardarla. En **View logs** de la API, `EcoVolt push: el backend no confirmó el envío (HTTP 0)` significa que no llegó a Ktor.
- **Google en la web (`redirect_uri_mismatch`):** `GOOGLE_URL_REGRESO` debe ser exactamente la que está en Google Cloud, sin diagonal doble: `https://TU-WEB/auth/google/regreso`.
- **IP del usuario:** según Railway, su proxy reemplaza `X-Real-IP` con la IP real del cliente. Si `/health` de `ktor` muestra una IP de Railway, quita `ENCABEZADO_IP` y avísale al equipo.
