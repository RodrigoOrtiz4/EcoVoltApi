# EcoVolt API (v1)

Base local: `http://localhost:8080/EcoVolt/api/v1`

Para publicarla en Railway (con la base, la web y el backend de la app), sigue [RAILWAY.md](RAILWAY.md). El `Dockerfile` sirve también para cualquier hosting con Docker; sin `.env`, la configuración se lee de las variables de entorno.

## Estructura (como Laravel, sin Laravel)

PHP puro, sin framework ni Composer, con las carpetas ordenadas como en un proyecto de Laravel (30/11/2026). Las direcciones de la API no cambiaron, así que la web, el móvil y el escritorio siguen igual.

```
api/
├── .env                      configuración (BD, correo, Google, push); Apache no la sirve
├── .env.example              plantilla para el servidor (producción, sin secretos)
├── artisan                   línea de comandos: php api\artisan lecturas:recordar
├── app/
│   ├── Http/
│   │   ├── Controllers/      reciben la petición, validan y responden JSON
│   │   ├── Middleware/       Autenticacion (token) y RequiereRol
│   │   └── Request, Response, Router, Validador, ApiException
│   ├── Models/               Usuario y demás entidades
│   ├── Providers/            Contenedor.php: arma servicios y repositorios
│   ├── Repositories/         acceso a MariaDB con PDO
│   ├── Services/             reglas de negocio
│   └── Support/              Config, Correo, CorreosCuenta, TokenGoogle, Fecha...
├── database/                esquema, migraciones, catálogos e instalador (ver database/README.md)
├── docker/                  arranque y Apache del contenedor (Dockerfile en la raíz)
├── bootstrap/app.php         autocarga (App\X\Y -> app/X/Y.php), .env y zona horaria
├── public/index.php          única entrada web (Apache manda todo aquí)
├── routes/
│   ├── api.php               todas las rutas /api/v1 con su middleware
│   └── console.php           comandos de artisan
├── storage/app/              fotos, correos guardados sin SMTP (.eml) y llaves de Google
└── tests/Feature/            pruebas de humo (humo_fase*.php)
```

Las clases usan el namespace `App\` (por ejemplo `App\Http\Controllers\AuthController`), como en Laravel.

## Convenciones

- Todo es JSON (RI-009). Éxito: `{ "ok": true, "datos": ... }`. Error: `{ "ok": false, "error": { "codigo", "mensaje", "campos"? } }`.
- En el JSON se usa camelCase (`id`, `institucion.id`, `creadoEn`). En la base se conservan los nombres pk/fk del esquema.
- Fechas en ISO 8601 UTC (`2026-11-21T18:30:00Z`). Cada cliente las muestra en America/Mexico_City.
- Autenticación: `Authorization: Bearer <token>` (64 caracteres hexadecimales). La base solo guarda su SHA-256.
- Listas paginadas: `?pagina=1&porPagina=20` (máximo 100). La respuesta trae `{ elementos, pagina, porPagina, total, totalPaginas }`.
- Toda consulta se limita a la institución del usuario autenticado.

| HTTP | Significado |
|---|---|
| 401 `NO_AUTENTICADO` / `CREDENCIALES_INVALIDAS` | Falta el token, ya no es válido, o los datos de acceso son incorrectos |
| 403 `PROHIBIDO` | El rol no tiene permiso |
| 403 `SOLICITUD_EN_REVISION` / `SOLICITUD_RECHAZADA` / `CUENTA_DESACTIVADA` | Estado de la cuenta (solo se informa si la contraseña fue correcta) |
| 409 `CORREO_EN_USO` | Correo repetido |
| 422 `VALIDACION` | Campos inválidos, detallados en `error.campos` |
| 429 `DEMASIADOS_INTENTOS` | Bloqueo temporal tras 5 fallos (15 minutos, configurable) |

## Endpoints (fase 1: usuarios y acceso)

Todas las cuentas entran con **correo** (columna `usuarios.correo`, migración 005), incluidos alumnos y responsables de lectura. Un nombre de usuario sin @ se rechaza con 422.


| Método y ruta | Acceso | Cuerpo |
|---|---|---|
| `GET /salud` | público | — |
| `POST /auth/login` | público | `correo`, `contrasena`, `cliente` (`web`/`movil`/`escritorio`) |
| `POST /auth/logout` | sesión | — |
| `GET /auth/yo` | sesión | — |
| `PUT /perfil` | sesión | `nombre`, `apellido`, `telefono` (si `nombreDeGoogle` es `true`, el nombre y el apellido no cambian y no hace falta mandarlos) |
| `POST /auth/cambiar-contrasena` | sesión | `contrasenaActual`, `contrasenaNueva`, `confirmacion` |
| `POST /auth/codigo-recuperacion` | público | `correo`. Envía un código de 6 dígitos (15 min). Responde igual exista o no la cuenta |
| `POST /auth/codigo-recuperacion/validar` | público | `correo`, `codigo` |
| `POST /auth/codigo-recuperacion/restablecer` | público | `correo`, `codigo`, `contrasenaNueva`, `confirmacion` |
| `POST /cuentas/solicitudes` | público | `nombre`, `apellido`, `correo`, `contrasena`, `confirmacion`, `rol` (DOCENTE/OPERATIVO/RESPONSABLE_LECTURA), `telefono`, `claveInstitucion` (o `institucionId` desde el escritorio) |
| `POST /cuentas/alumnos` | público | `nombre`, `apellido`, `telefono`, `correo`, `contrasena`, `confirmacion`, `codigoGrupo` |
| `GET /usuarios` | ADMINISTRATIVO | filtros `estado`, `rol`, `buscar` + paginación |
| `GET /usuarios/{id}` | ADMINISTRATIVO | — |
| `PUT /usuarios/{id}/estado` | ADMINISTRATIVO | `estado` (ACTIVO/INACTIVO) |
| `POST /usuarios/{id}/aceptar` | ADMINISTRATIVO | `rol`? (ajusta el rol solicitado) |
| `POST /usuarios/{id}/rechazar` | ADMINISTRATIVO | — |
| `GET /panel` | ADMINISTRATIVO, OPERATIVO | — (indicadores del último recibo, histórico de 6 bimestres y comparativo) |
| `GET /desglose-carga` | ADMINISTRATIVO | — (consumo esperado por área y por activo, vida útil) |
| `GET /lecturas-cfe` | ADMINISTRATIVO | — (recibos CFE con su diagnóstico, promedios, histórico) |

**Datos de la persona:** el `apellido` y el `telefono` (10 dígitos; se aceptan espacios y guiones) son obligatorios para todos los roles, alumnos incluidos, al crear una cuenta y al editar un perfil o un usuario. Las cuentas que ya existían sin teléfono deben agregarlo la próxima vez que se editen.

**Recuperar la contraseña:** solo con un código por correo, en la web, la app y el escritorio. Cada envío de código cuenta como intento, así que tras varios envíos o códigos incorrectos se bloquea un rato. Quien no puede entrar a su correo no puede recuperar su cuenta por sí mismo.

**Cambios del 29/11/2026:**

- **Sin pregunta de seguridad.** Se quitaron `GET /auth/preguntas-seguridad`, `PUT /auth/pregunta-seguridad`, `POST /auth/recuperar`, `POST /auth/validar-respuesta` y `POST /auth/restablecer`, y los campos `preguntaSeguridadId`/`respuesta` de los registros. El login ya no responde `debeConfigurarPregunta`.
- **El administrador no crea cuentas.** Se quitó `POST /usuarios`: el personal solicita su cuenta (con contraseña o con Google) y el administrador la acepta o rechaza; los alumnos se registran con el código de su grupo. Con eso desapareció la contraseña temporal (migración 011): ya no existen `debeCambiarContrasena` ni el 403 `CAMBIO_CONTRASENA_REQUERIDO`.
- **El administrador no edita ni restablece cuentas:** solo atiende solicitudes (desde la web o desde la pestaña Cuentas de la app) y activa o desactiva cuentas. Cada quien edita sus datos en su perfil y recupera su contraseña por sí mismo.

La migración 014 borró de la base lo que dejó de usarse: `usuarios.fkPreguntaSeguridad`, `usuarios.respuesta_hash`, `usuarios.debe_cambiar_contrasena` y la tabla `preguntas_seguridad`.

Los análisis solo leen lo que guardó el escritorio en `lecturas` y `diagnosticos` (Guía 6.4). CO₂ (× 0.444), árboles (÷ 50) y pesos ahorrados (monto esperado − monto real) se derivan aquí; el consumo por activo usa la fórmula de la Guía 2.4.

### Correos de aviso

La API manda los correos (`Support/Correo.php`: por la API de Brevo si está `CORREO_BREVO_CLAVE`, o por SMTP con STARTTLS), así que salen igual si la acción vino de la web, la app o el escritorio. Las plantillas están en `Support/CorreosCuenta.php`. Son avisos: si el correo no sale, la acción queda hecha de todas formas y el error se registra. Nunca llevan contraseñas.

| Cuándo | Correo |
|---|---|
| Se solicita una cuenta (web, app o escritorio) | «Recibimos tu solicitud de cuenta» |
| El administrador acepta o rechaza la solicitud | «Tu solicitud fue aceptada» / «Sobre tu solicitud de cuenta» |
| Se registra un alumno con el código de su grupo (app, con contraseña o con Google) | «¡Bienvenido a EcoVolt!» con su escuela y grupo, y cómo entrar |
| Se registra una institución (escritorio) | «Tu cuenta en EcoVolt fue creada» |
| Se vincula una cuenta de Google (desde el perfil o al entrar con Google por primera vez) | «Se vinculó una cuenta de Google» (aviso de seguridad) |
| Recuperar (o crear) la contraseña | El código de 6 dígitos |

Con `CORREO_SMTP_HOST` vacío y `APP_ENTORNO=desarrollo`, los correos se guardan como `.eml` en `storage/app/correos/` en lugar de enviarse. Úsalo así al correr las pruebas, para no mandar correos a direcciones de prueba. En producción, sin `CORREO_SMTP_HOST` el correo no se envía y el error queda en el registro de PHP.

### Google: entrar y crear cuenta (migraciones 012 y 013)

| Método y ruta | Acceso | Cuerpo |
|---|---|---|
| `GET /auth/google/configuracion` | público | — (`habilitado` y `clienteWeb`, que la app móvil usa como `serverClientId`) |
| `POST /auth/google` | público | `idToken`, `nonce`?, `cliente` (`web`/`movil`/`escritorio`). Responde igual que `/auth/login` |
| `POST /auth/google/vincular` | sesión | `idToken`, `nonce`? (vincula una cuenta de Google con otro correo) |
| `DELETE /auth/google/vincular` | sesión | — (409 `GOOGLE_UNICO_ACCESO` si la cuenta no tiene contraseña) |
| `POST /cuentas/google/solicitudes` | público | `idToken`, `nonce`?, `nombre`, `apellido`, `rol`, `telefono`, `claveInstitucion`. Solicitud del personal (web); queda PENDIENTE |
| `POST /cuentas/google/alumnos` | público | `idToken`, `nonce`?, `nombre`, `apellido`, `telefono`, `codigoGrupo`, `cliente`?. Registro de alumno (app); responde igual que `/auth/login` más `grupo` |

Reglas:

- **Google solo confirma quién es la persona.** La API verifica el ID token con las llaves públicas de Google (guardadas en `storage/app/google_llaves.json` el tiempo que Google indique), sin librerías externas. Revisa la firma RS256, que el token sea para nuestro ID de cliente (`aud`) y que lo haya emitido Google (`iss`). También revisa que no haya vencido, que el correo esté verificado y, si se manda, el `nonce`.
- **Entrar no crea cuentas.** Busca la cuenta por el identificador de Google ya vinculado (`usuarios.google_sub`). Si no lo encuentra, la busca por el correo de Google, y entonces la vincula, pero solo si la cuenta puede entrar. Sin cuenta responde 404 `CUENTA_GOOGLE_NO_ENCONTRADA`.
- **Crear cuenta con Google (migración 013):** el personal la solicita desde la web y el alumno se registra desde la app, con los mismos datos que con contraseña salvo el correo (es el de Google, ya verificado) y la contraseña (no tiene: `usuarios.contrasena` queda NULL). Si esa cuenta de Google o su correo ya tienen cuenta, responde 409 `CUENTA_EXISTENTE`, `SOLICITUD_EN_REVISION` o `SOLICITUD_RECHAZADA`. Al aceptarla, el correo le dice que entre con «Continuar con Google».
- **Cuentas sin contraseña:** `usuario.tieneContrasena` es `false`. Con correo y contraseña responden 401 `CUENTA_CON_GOOGLE` (el mensaje explica que entre con Google o cree una contraseña). `POST /auth/cambiar-contrasena` responde 409 `SIN_CONTRASENA` y no pueden desvincular Google. La única forma de crear una contraseña es el código por correo (`/auth/codigo-recuperacion`); desde entonces la cuenta funciona como cualquier otra (por ejemplo, para entrar al escritorio, que no tiene Google).
- **Quien usa otro correo de Google** (por ejemplo, su Gmail personal) entra primero con su contraseña y vincula la cuenta desde su perfil. Una cuenta de Google solo puede estar vinculada a una cuenta de EcoVolt (409 `GOOGLE_YA_VINCULADA`).
- **Después todo sigue igual que con contraseña:** estado de la cuenta, institución activa y aplicación permitida.
- **Sin IDs de cliente** en `.env` (`GOOGLE_CLIENTE_WEB`, `GOOGLE_CLIENTE_ESCRITORIO`), Google queda deshabilitado (503 `GOOGLE_NO_CONFIGURADO`) y los botones no aparecen.

Pruebas: `C:\xampp\php\php.exe api\tests\Feature\humo_fase11.php` (54 comprobaciones). Firma ID tokens con una llave RSA propia, así que no necesita Google, y borra lo que crea.

#### Configurar Google Cloud (una sola vez)

1. En [Google Cloud Console](https://console.cloud.google.com/) crea un proyecto (por ejemplo, «EcoVolt»).
2. **APIs y servicios → Pantalla de consentimiento de OAuth** (Google Auth Platform):
   - Tipo **Externo**. Nombre de la app «EcoVolt», correo de asistencia y correo de contacto.
   - Alcances: `openid`, `email` y `profile`. Son los básicos y no requieren revisión de Google.
   - Mientras esté en modo **Prueba**, agrega en *Usuarios de prueba* los correos que van a probar.
3. **Credenciales → Crear credenciales → ID de cliente de OAuth.** Crea tres:
   - **Aplicación web.** En *URI de redireccionamiento autorizados*: `http://localhost:8080/EcoVolt/web/auth/google/regreso` (y la dirección real cuando se publique). Copia el **ID de cliente** y el **secreto**.
   - **Android.** Paquete `com.ecovolt.app` y la huella **SHA-1** de la llave con que se firma la app. La de depuración se obtiene con:
     `keytool -list -v -keystore %USERPROFILE%\.android\debug.keystore -alias androiddebugkey -storepass android`.
     La app no usa este ID directamente; Google lo necesita para reconocerla.
   - **App de escritorio** (opcional, para cuando se agregue al escritorio).
4. Escribe los valores:
   - `api/.env`: `GOOGLE_CLIENTE_WEB` = ID web, y `GOOGLE_CLIENTE_ESCRITORIO` = ID de escritorio si lo hay.
   - `web/.env`: `GOOGLE_CLIENTE_WEB` = ID web y `GOOGLE_SECRETO_WEB` = secreto web.

El secreto solo va en el `.env` de la web, nunca en la app ni en el repositorio.

### Lecturas semanales del medidor, alertas y avisos (fase 4)

| Método y ruta | Quién | Datos |
|---|---|---|
| `POST /lecturas-medidor` | RESPONSABLE_LECTURA, ADMINISTRATIVO | `uuidCliente`, `tipo` (cierre/inicio), `valorKwh`, `metodo` (ocr/manual), `capturadaEn` (ISO 8601 con zona), `fotoBase64`?, `confirmada`? |
| `POST /lecturas-medidor/sincronizar` | RESPONSABLE_LECTURA, ADMINISTRATIVO | `lecturas`: lista (máx. 20) con la misma forma; responde el resultado de cada una |
| `GET /lecturas-medidor` | RESPONSABLE_LECTURA, ADMINISTRATIVO | `tipo`?, `estado`?, `atipica`?=1, `desde`? y `hasta`? (AAAA-MM-DD, días locales incluidos), `pagina`, `porPagina` |
| `GET /lecturas-medidor/ultima` | RESPONSABLE_LECTURA, ADMINISTRATIVO | — (la última y la última de cada tipo) |
| `GET /lecturas-medidor/faltantes` | ADMINISTRATIVO | `semanas`? (8) |
| `GET /lecturas-medidor/{id}/foto` | RESPONSABLE_LECTURA, ADMINISTRATIVO | — (imagen) |
| `GET /recordatorios/pendientes` | RESPONSABLE_LECTURA, ADMINISTRATIVO | — (inicio y cierre de esta semana: hecha / pendiente / vencida) |
| `GET /consumos-semanales` | ADMINISTRATIVO | `semanas`? (8), o un periodo `desde` y `hasta` (AAAA-MM-DD, hasta 3 años): trae las semanas que empiezan en él. Responde `semanas`, `periodo`, `resumen` (totales de clases y fines de semana, promedios, semana mayor y menor, fines sobre el umbral) y `umbralFantasmaKwh`. Fechas mal escritas o al revés: 422 |
| `GET /alertas`, `GET /alertas/resumen` | ADMINISTRATIVO | `tipo`? (fantasma/excesivo), `estado`? (nueva/vista) |
| `PUT /alertas/{id}` | ADMINISTRATIVO | `estado` = vista (las alertas no se atienden, se marcan como vistas) |
| `POST /alertas/marcar-vistas` | ADMINISTRATIVO | — (todas las nuevas) |
| `GET /umbrales`, `PUT /umbrales` | ADMINISTRATIVO | `fantasmaKwh`, `excesivoPct`, `semanasComparacion`, `semanasMinimas` |
| `GET /notificaciones` | cualquier sesión | `limite`? |
| `PUT /notificaciones/{id}/leida`, `POST /notificaciones/leer-todas` | cualquier sesión | — |
| `POST /dispositivos` | cualquier sesión | `fid` (ID de instalación de Firebase), `plataforma` (android/ios). La app móvil lo manda al iniciar sesión |
| `DELETE /dispositivos/{fid}` | cualquier sesión | — (al cerrar sesión; 404 si no era de esa persona) |

Pruebas: `humo_fase12.php` (21 comprobaciones: consumos y lecturas por periodo, solo lee) y `humo_fase13.php` (12: solicitudes que el Administrativo acepta o rechaza; pásale `http://localhost:3000/api/v1` para probar el camino de la app por el intermediario; borra lo que crea). Córrelas con `CORREO_SMTP_HOST` vacío.

Notificaciones push (guía 7.9): cada aviso nuevo de la tabla `notificaciones` se manda también a los teléfonos de esa persona. La API no tiene credenciales de Firebase: llama a `PUSH_URL` (el backend Ktor de la app móvil, `http://127.0.0.1:3000/interno/push`) con la clave `PUSH_CLAVE` de `.env`, y borra los teléfonos que Firebase reporte como inexistentes. Sin esas dos variables, o si Ktor no responde, el aviso igual queda dentro de la app.

Avisos que se crean (y se mandan por push): reporte nuevo (a administrativos y operativos), alerta de consumo, lectura faltante, solicitud de cuenta, **curso publicado** (`POST /cursos/{id}/publicar`: a los alumnos de los grupos donde se publica; si ya estaba publicado, solo a los grupos nuevos), **retos** (reto publicado, validado o rechazado al alumno; retos por validar al docente) y **lectura registrada** (`POST /lecturas-medidor` y `/sincronizar`: a los administrativos, salvo a quien la registró).

Reglas (Guía 5.4 y 9.6):

- **Sin duplicados:** si una lectura llega otra vez con el mismo `uuidCliente`, responde 200 con `duplicada: true`.
- **Atípica (RF-016):** menor que la anterior, mayor que una posterior, o que avanza más de 3 veces lo normal para ese tramo. Responde 409 `LECTURA_ATIPICA` hasta que se reenvíe con `confirmada: true`.
- **Inicio después de inicio:** si la lectura anterior (por fecha de captura) es de inicio, no se acepta otra de inicio mientras siga abierto el plazo del cierre de esa semana (viernes 20:00): responde 409 `CIERRE_PENDIENTE`. Con `confirmada` tampoco se puede saltar. Si el plazo venció sin cierre, ya se acepta un inicio nuevo.
- **Foto:** JPG, PNG o WebP de hasta 200 KB; se guarda en `storage/app/fotos/lecturas/`, que no es accesible desde el navegador.
- **Cálculo al registrar:** cierre → inicio (máx. 5 días, por puentes) es el fin de semana; inicio → cierre (máx. 6 días) es la semana de clases. Se multiplica por el multiplicador del último recibo CFE. Si falta una lectura, ese periodo no se calcula.
- **Alertas:** fantasma si el fin de semana supera `fantasma_kwh`; excesiva si la semana supera en `excesivo_pct` % el promedio de las semanas anteriores (cuando ya hay `semanas_minimas`). Cada alerta avisa a los administrativos.
- **Avisos que se resuelven solos:** al responder una solicitud de cuenta se borra su aviso para todos los administradores; al marcar una alerta como vista, su aviso queda leído para todos; cuando llega una lectura que faltaba, se borra su aviso de faltante.

### Reportes de desperdicio y fallas (fase 5; RF-021 a RF-023)

| Método y ruta | Quién | Datos |
|---|---|---|
| `GET /areas` | cualquier sesión | — (para el formulario del móvil y los filtros) |
| `POST /reportes` | cualquier sesión | `uuidCliente`, `tipo` (`desperdicio` / `falla`, migración 006), `areaId`, `descripcion` (10 a 500 caracteres), `capturadoEn` (ISO 8601 con zona), `fotoBase64` |
| `POST /reportes/sincronizar` | cualquier sesión | `reportes`: lista (máx. 10) con la misma forma; responde el resultado de cada uno |
| `GET /reportes` | ADMINISTRATIVO y OPERATIVO: todos; los demás: solo los suyos | `estatus`?, `tipo`?, `area`?, `pagina`, `porPagina` |
| `GET /reportes/resumen` | ADMINISTRATIVO, OPERATIVO | — (cuántos hay por estatus) |
| `GET /reportes/estadisticas` | ADMINISTRATIVO, OPERATIVO | `desde`?, `hasta`? (ver fase 8) |
| `GET /reportes/{id}` | igual que la lista | — (con su historial) |
| `GET /reportes/{id}/foto` | igual que la lista | — (imagen) |
| `PUT /reportes/{id}/estatus` | ADMINISTRATIVO, OPERATIVO | `estatus`, `comentario`? |

Reglas (Guía 5.4):

- **Foto obligatoria:** JPG, PNG o WebP de hasta 200 KB; se guarda en `storage/app/fotos/reportes/`.
- **Sin duplicados:** si llega otra vez el mismo `uuidCliente`, responde 200 con `duplicado: true`.
- **Estatus en orden y sin reabrir:** recibido → en_atencion → resuelto; descartado desde recibido o en_atencion. Otro cambio responde 409 `ESTATUS_INVALIDO`. "pendiente_de_envio" solo existe en el teléfono.
- **Historial:** cada cambio guarda quién, cuándo y el comentario (columna agregada en la migración 003). Al pasar a "en atención", el reporte queda a cargo de quien lo tomó.
- **Avisos:** un reporte nuevo avisa a Administrativo y Operativo; cuando alguien lo toma, su aviso queda leído para todos.

El cuerpo de una solicitud puede pesar hasta 4 MB, para que la sincronización lleve varias fotos.

Pruebas: `C:\xampp\php\php.exe api\tests\Feature\humo_fase5.php` (23 comprobaciones; carga y restaura los reportes de demostración).

### Recurso pedagógico (fase 6; RF-024 a RF-037; cursos rehechos en la migración 010)

En la base y en las rutas las lecciones se siguen llamando `sesiones`; en la web y en la app se llaman **lecciones**.

| Método y ruta | Quién | Datos |
|---|---|---|
| `GET /grupos`, `GET /grupos/{id}` | DOCENTE (los suyos), ADMINISTRATIVO (todos) | — (el detalle trae sus alumnos) |
| `POST /grupos`, `PUT /grupos/{id}` | DOCENTE | `nombre`, `grado` (el código de 6 caracteres se genera solo) |
| `PUT /grupos/{id}/activo` | DOCENTE | `activo` (baja lógica: el código deja de servir) |
| `POST /grupos/{id}/codigo` | DOCENTE | — (código nuevo; el anterior ya no sirve) |
| `DELETE /grupos/{id}/alumnos/{alumnoId}` | DOCENTE | — (saca al alumno; conserva sus puntos) |
| `POST /grupos/unirse` | ALUMNO | `codigoGrupo` |
| `GET/POST /cursos`, `GET/PUT/DELETE /cursos/{id}` | DOCENTE | `titulo`, `descripcion`? (se borran solo borradores) |
| `GET /cursos/{id}/evaluacion` | DOCENTE | — (preguntas con la respuesta correcta) |
| `POST /cursos/{id}/evaluacion/preguntas` | DOCENTE | `enunciado`, `tipo`, `opciones` (2 a 4) y `correcta` (índice), o `correcta` = verdadero / falso |
| `PUT/DELETE /preguntas/{id}` | DOCENTE | igual que al crear |
| `POST /cursos/{id}/sesiones` | DOCENTE | `titulo`, `resumen`? (150); la lección empieza sin bloques |
| `GET/PUT/DELETE /sesiones/{id}`, `POST /sesiones/{id}/mover` | DOCENTE | `PUT`: `titulo`, `resumen`?, `bloques` (lista, ver abajo); `mover`: `direccion` = arriba / abajo |
| `PUT/DELETE /sesiones/{id}/repaso` | DOCENTE | pregunta rápida de la lección (una; los mismos datos que una pregunta) |
| `POST /sesiones/{id}/imagenes` | DOCENTE | `imagenBase64` (JPG, PNG o WebP, hasta 600 KB); responde `imagen`, el nombre que va en el bloque |
| `POST /cursos/{id}/publicar`, `POST /cursos/{id}/borrador` | DOCENTE | `grupos`: lista de ids |
| `GET /cursos/{id}/avance` | DOCENTE | `grupo`? (por alumno: lecciones, estado, inicial, final y mejora) |
| `GET /mis-cursos`, `GET /mis-cursos/{id}` | ALUMNO | — (cada curso con su `paso`, avance, calificaciones y lecciones: terminada / disponible / bloqueada) |
| `GET /mis-cursos/{id}/evaluacion` | ALUMNO | — (preguntas sin respuestas del momento que le toca; 409 si está bloqueada o ya terminó) |
| `POST /mis-cursos/{id}/evaluacion/{inicial\|final}` | ALUMNO | `respuestas`: `[{preguntaId, opcionId}]` |
| `GET /mis-sesiones/{id}`, `POST /mis-sesiones/{id}/terminar` | ALUMNO | — (la lección con sus bloques y su pregunta rápida; `terminar` la marca como leída y dice qué sigue) |
| `GET /lecciones/imagenes/{nombre}` | DOCENTE, ALUMNO | — (imagen de un bloque) |
| `GET /posiciones` | ALUMNO (su grupo), DOCENTE y ADMINISTRATIVO (`grupo`=id) | — |
| `GET /recomendaciones` | cualquier sesión | `tipo`? = escuela / hogar |
| `GET /avance`, `GET /avance/grupos/{id}` | DOCENTE (sus grupos), ADMINISTRATIVO (todos) | — |

Bloques de una lección (JSON, máximo 30):

| Tipo | Campos |
|---|---|
| `texto` | `texto` (hasta 3000; una línea en blanco separa párrafos) |
| `nota` | `tono` (`consejo`, `dato` o `aviso`), `titulo`? (60), `texto` (500) |
| `lista` | `titulo`? (80), `elementos` (1 a 10, de hasta 150) |
| `imagen` | `imagen` (nombre devuelto al subirla), `pie`? (150) |

Reglas:

- **Curso:** evaluación inicial → lecciones en orden → evaluación final. Cada paso se abre al terminar el anterior; si algo está bloqueado, la API responde 409 (`LECCION_BLOQUEADA` o `EVALUACION_BLOQUEADA`) con el motivo y en qué paso va el alumno.
- **Evaluación:** un solo banco de preguntas por curso. El alumno lo contesta al empezar (`inicial`) y otra vez al terminar las lecciones (`final`); cada momento una sola vez, calificado de 0 a 100. En la inicial no se revelan las respuestas correctas; en la final sí, junto con la calificación inicial y la mejora.
- **Puntos:** terminar el curso (contestar la final) da **25 puntos fijos**, una sola vez (`puntos_impacto.origen = curso`). Los retos dan los suyos al validarse (fase 10).
- **Pregunta rápida:** es de repaso y no se califica; llega al alumno con la respuesta correcta.
- **Tiempo de lectura:** palabras de los bloques (textos, títulos, elementos de las listas y pies de imagen) ÷ 120 palabras por minuto, redondeado hacia arriba (mínimo 1 minuto).
- **Cursos:** en borrador se edita todo. Publicado, solo cambian sus grupos, y vuelve a borrador solo si nadie lo ha empezado. Para publicar necesita al menos 3 preguntas en la evaluación, al menos una lección y que ninguna esté vacía.
- **Contenido:** se guarda como texto plano; el HTML se quita. Las imágenes van en `storage/app/fotos/lecciones/` con un nombre aleatorio.
- **Avance:** cuenta lecciones terminadas y las evaluaciones de los cursos publicados en ese grupo. Un curso está terminado al contestar la final. Desempeño = (avance + calificación final) / 2. Se marcan "necesita apoyo" hasta 3 grupos por debajo del promedio (RF-036).

Pruebas: `C:\xampp\php\php.exe api\tests\Feature\humo_fase6.php` (55 comprobaciones; vuelve a cargar los datos de demostración del recurso pedagógico).

### Retos del docente (fase 10; migración 009)

| Método y ruta | Quién | Datos |
|---|---|---|
| `GET/POST /retos`, `GET/PUT/DELETE /retos/{id}` | DOCENTE | `titulo`, `descripcion`, `tipo` (`escuela` / `hogar`), `fechaLimite`? (se borran solo borradores) |
| `PUT /retos/{id}/fecha-limite` | DOCENTE | `fechaLimite` o vacío (también ya publicado) |
| `POST /retos/{id}/publicar`, `POST /retos/{id}/borrador` | DOCENTE | `grupos`: lista de ids |
| `GET /envios-reto` | DOCENTE | `estado`? (`por_validar` / `validado` / `rechazado`), `grupo`?, `reto`? |
| `GET /envios-reto/{id}/foto` | DOCENTE | — (imagen) |
| `POST /envios-reto/{id}/validar`, `POST /envios-reto/{id}/rechazar` | DOCENTE | `rechazar`: `motivo` (5 a 200) |
| `POST /envios-reto/validar` | DOCENTE | `envios`: lista de ids (validar varios a la vez) |
| `GET /mis-retos` | ALUMNO | — (los publicados en su grupo, con el estado de su envío) |
| `POST /mis-retos/{id}/envios` | ALUMNO | `comentario`?, `fotoBase64`? (hasta 200 KB) |

Reglas:

- **Puntos según el tipo:** escuela 10, hogar 15. Se dan solo al validar, una vez.
- **Envíos:** uno por alumno y reto; uno rechazado se puede volver a enviar. Después de la fecha límite ya no se envía.
- **Fotos:** se borran al validar o rechazar (privacidad de los alumnos).
- **Avisos:** al alumno cuando se publica un reto y cuando se valida o rechaza su envío; al docente, uno por grupo mientras haya envíos por validar.

Pruebas: `C:\xampp\php\php.exe api\tests\Feature\humo_fase10.php` (41 comprobaciones; borra lo que crea).

### Escritura para la app de escritorio (fase 7; Guía 5.3 y 6.1)

La web no edita nada de esto: son los endpoints que usarán los DAO `...DAOApi` del escritorio.

| Método y ruta | Quién | Datos |
|---|---|---|
| `GET /tipos` | ADMINISTRATIVO, OPERATIVO | — (cada tipo con cuántos activos lo usan) |
| `POST /tipos`, `PUT /tipos/{id}`, `DELETE /tipos/{id}` | ADMINISTRATIVO | `nombre` (40) |
| `GET /areas/detalle` | ADMINISTRATIVO, OPERATIVO | — (cada área con sus activos y reportes; `GET /areas` sigue siendo la lista simple) |
| `POST /areas`, `PUT /areas/{id}`, `DELETE /areas/{id}` | ADMINISTRATIVO | `nombre` (40) |
| `GET /activos?area=&tipo=`, `GET /activos/{id}` | ADMINISTRATIVO, OPERATIVO | — (con `consumoEsperadoKwh` y `vidaUtil`, igual que el desglose) |
| `POST /activos`, `PUT /activos/{id}`, `DELETE /activos/{id}` | ADMINISTRATIVO, OPERATIVO | `nombre`, `tipoId`, `areaId`, `potencia` (W), `cantidad`, `horas` (por día, ≤ 24), `dias` (por semana, ≤ 7), `vida` (años), `fecha` (AAAA-MM-DD) |
| `POST /lecturas-cfe`, `GET/PUT/DELETE /lecturas-cfe/{id}` | ADMINISTRATIVO | `tarifa`, `fecha`, `lecturaAnterior`, `lecturaActual`, `consumoKwh`, `reactivaKvarh`?, `factorPotencia`?, `multiplicador`, `dap`, `monto`, `diagnostico`? |
| `GET /tarifas`, `GET /tarifas/{codigo}` | ADMINISTRATIVO | — (14 tarifas con sus campos) |
| `PUT /tarifas/{codigo}` | ADMINISTRATIVO | `precios`: `{ "campo": valor }` (solo los que cambian) |
| `GET /tarifas/bitacora?codigo=` | ADMINISTRATIVO | paginada |

Reglas:

- **Quién calcula:** el escritorio calcula el consumo, el factor de potencia, el monto y el diagnóstico; la API guarda esos resultados y valida que sean coherentes (lectura actual ≥ anterior, una lectura por fecha, límites de cada columna).
- **Diagnóstico:** `{ esperadoKwh, realKwh, montoEsperado?, ahorroKwh? }` lo crea o reemplaza (sin `ahorroKwh` se guarda esperado − real); `null` lo borra; si no viene la clave, se conserva. Al borrar la lectura se borra su diagnóstico.
- **Tipos y áreas:** no se repiten nombres. Uno en uso no se elimina (409 `TIPO_EN_USO` / `AREA_EN_USO`); un área con reportes se conserva para no perder su historial. Los tipos son un catálogo general (la tabla no tiene institución).
- **Tarifas:** solo se aceptan los campos que ya tiene cada tarifa, con hasta 4 decimales. Cada valor que cambia queda en la bitácora (usuario, fecha, anterior y nuevo); guardar el mismo valor no deja registro.

Pruebas: `C:\xampp\php\php.exe api\tests\Feature\humo_fase7.php` (37 comprobaciones; deja la base como estaba).

### Estadísticas de reportes (fase 8; RF-022)

Sustituyen a los reportes de avance en PDF, que se quitaron. La web las muestra en Reportes → Estadísticas.

| Método y ruta | Quién | Datos |
|---|---|---|
| `GET /reportes/estadisticas?desde=&hasta=` | ADMINISTRATIVO, OPERATIVO | totales por estatus y tipo, pendientes, tasa de resolución, tiempos de primera respuesta y de resolución (mediana y promedio), tendencia, por área, quién atiende y los pendientes atrasados (3 días o más sin resolver; los 5 más antiguos) |

Reglas:

- **Periodo:** opcional. `desde` y `hasta` en AAAA-MM-DD, días completos en hora local, `desde` ≤ `hasta` ≤ hoy; se filtra por la fecha en que se tomó la foto (`capturado_en`). Sin fechas: todos los reportes.
- **Tasa de resolución:** resueltos entre los que no se descartaron; `null` si no hay ninguno.
- **Tiempos:** desde que el reporte llega a la API. Primera respuesta: el primer cambio de estatus (lo toman o lo descartan). Resolución: el paso a "resuelto".
- **Tendencia:** por semana (de lunes a domingo) si el rango es de hasta 120 días; si no, por mes. Incluye las semanas o meses sin reportes.
- **Quién atiende:** reportes que cada persona tomó (quedaron a su cargo) y que marcó como resueltos.
- **Pendientes atrasados:** recibidos o en atención con 3 días o más desde que llegaron.

Pruebas: `C:\xampp\php\php.exe api\tests\Feature\humo_fase8.php` (22 comprobaciones; solo lee).

### Tarea programada: lecturas faltantes (RF-013)

`php artisan lecturas:recordar` (en `routes/console.php`) avisa al Responsable de lectura y a los administrativos si falta la lectura de inicio (límite martes 12:00) o de cierre (límite viernes 20:00); el margen cubre feriados, porque no siempre se toman en lunes y viernes. En Docker (Railway) la corre sola `php artisan programador` cada hora; en Windows, prográmala cada hora en el Programador de tareas:

- Programa: `C:\xampp\php\php.exe`
- Argumentos: `"C:\xampp\htdocs\EcoVolt\api\artisan" lecturas:recordar`

Pruebas: `C:\xampp\php\php.exe api\tests\Feature\humo_fase4.php` (36 comprobaciones; carga y restaura los datos de demostración).

### Respaldos por institución (fase 14; migración 016)

Cada noche a las 12:00 a. m. (hora local) se guarda un respaldo de los datos de cada institución activa; se conservan los últimos 7. El Administrativo **no genera ni sube** respaldos: solo ve la lista y restaura uno.

| Método y ruta | Quién | Qué hace |
|---|---|---|
| `GET /respaldos` | ADMINISTRATIVO | Respaldos de su institución (`id`, `tipo`, `generadoEn`, `tamanoKb`) y los últimos 10 eventos de la bitácora |
| `POST /respaldos/{id}/restaurar` | ADMINISTRATIVO | `confirmacion`: el nombre de su institución. Vuelve los datos a ese respaldo |

- **Qué entra:** `app/Support/AlcanceRespaldo.php` clasifica cada tabla: datos de la institución (se respaldan y se reemplazan), sesiones y dispositivos (se borran al restaurar) y compartidas (catálogos, instituciones, migraciones: nunca se tocan). Una tabla nueva debe agregarse ahí; la prueba falla si falta.
- **Archivos:** `storage/app/respaldos/{institución}/diario_AAAAMMDD-HHMMSS.json.gz` (hora UTC). Son JSON con gzip, **firmados con HMAC-SHA256 usando `APP_CLAVE`**: un archivo alterado o de otro servidor se rechaza. Nunca se ejecuta SQL de un archivo. Si cambia `APP_CLAVE`, los respaldos anteriores dejan de servir.
- **Al restaurar:** se revisa la confirmación, la firma, que el respaldo sea de su institución y de la misma versión de la base (mismas migraciones) y que su propia cuenta exista en él. Luego se guarda una copia del estado actual (`previo_…`, se conservan 3; sirve para deshacer), se reemplazan los datos en una sola transacción (si algo falla, no cambia nada), se borran las fotos que ya nadie usa y se cierran **todas** las sesiones de la institución.
- **Si algo falla:** el respaldo nocturno que falla queda en la bitácora y sus Administrativos reciben un aviso (`respaldo_error`, también por push); la restauración que falla responde el motivo y queda en la bitácora. Una restauración correcta avisa a los Administrativos (`respaldo_restaurado`).
- **Programarlo:** `php artisan respaldos:generar` (o `respaldos:generar 3` para una sola institución). En Docker (Railway) no hay que hacer nada: `docker/iniciar.sh` arranca `php artisan programador`, que lo corre una vez al día pasada la medianoche. En Windows, en el Programador de tareas, diario a las 12:00 a. m.:
  - Programa: `C:\xampp\php\php.exe`
  - Argumentos: `"C:\xampp\htdocs\EcoVolt\api\artisan" respaldos:generar`

Pruebas: `C:\xampp\php\php.exe api\tests\Feature\humo_fase14.php` (33 comprobaciones). **Restaura datos de verdad** (y deja todo como estaba): antes, conviene un `mysqldump` de la base local.

## Pruebas

Con Apache y MariaDB encendidos:

```powershell
C:\xampp\php\php.exe api\tests\Feature\humo_fase1.php
```

La prueba crea usuarios de prueba. Para dejar la base limpia después: `C:\xampp\php\php.exe database\instalar.php --reiniciar`.
