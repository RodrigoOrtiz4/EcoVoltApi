# Base de datos central de EcoVolt

Servidor: **MariaDB 10.4 de XAMPP**, puerto **3307** (el que usa phpMyAdmin).
La conexión se configura en `api/.env`. Esta carpeta va dentro de la API (`api/database`, como en Laravel) y los comandos se ejecutan desde la carpeta `api`.

Las carpetas siguen el orden de Laravel (30/11/2026): `migrations/` (cambios de esquema en `.sql`), `seeders/` (catálogos en `.sql`; la escuela de demostración en `seeders/demo/*.sql`, y los scripts de demostración `demo_*.php` con sus imágenes en `seeders/demo/`). `instalar.php` hace lo que en Laravel haría `php artisan migrate --seed`.

## Archivos

| Archivo | Qué contiene |
|---|---|
| `schema.sql` | Esquema base del equipo (pk/fk). **No se edita aquí**: los cambios van en una migración nueva. |
| `migrations/001_extension_web.sql` | Lo que agrega la web/API: solicitudes de cuenta, pregunta de seguridad, tokens, intentos de acceso, alertas por tipo, umbrales semanales, notificaciones, índices. |
| `migrations/006_tipo_reporte.sql` | Tipo de reporte: `reportes.tipo` (`desperdicio` o `falla`); los anteriores quedan como desperdicio. |
| `migrations/007_dispositivos.sql` | Teléfonos que reciben notificaciones push (`dispositivos`: usuario, FID de Firebase, plataforma, último uso). |
| `migrations/008_avisos_curso_lectura.sql` | Dos tipos de aviso nuevos en `notificaciones`: `curso_publicado` (a los alumnos) y `lectura_registrada` (a los administradores). |
| `migrations/009_retos_docente.sql` | Retos del docente: `retos_ahorro` con docente, estado y fecha límite; `reto_grupo` (dónde se publica) y `envios_reto` (envío del alumno con foto opcional, por validar / validado / rechazado). Reemplaza a `reto_completado`. |
| `migrations/010_cursos_evaluacion_lecciones.sql` | Cursos con una evaluación (`cuestionarios.fkCurso`, tipo `evaluacion`) que se contesta al empezar y al terminar (`intentos_cuestionario.momento` = `inicial` / `final`); las sesiones pasan a ser lecciones con `resumen` y `bloques` (JSON) y una pregunta rápida opcional (tipo `repaso`); los puntos de cursos son por curso terminado (`puntos_impacto.origen = curso`). Reinicia el avance de cursos anterior. |
| `migrations/011_contrasena_temporal.sql` | `usuarios.debe_cambiar_contrasena`: contraseña temporal para las cuentas que creaba el administrador. Dejó de usarse el 29/11 (el administrador ya no crea cuentas) y la columna se borró en la 014. |
| `migrations/012_google.sql` | `usuarios.google_sub` (único) y `usuarios.google_correo`: la cuenta de Google vinculada para el inicio de sesión con Google. |
| `migrations/013_cuentas_google.sql` | `usuarios.contrasena` acepta NULL: las cuentas creadas con Google no tienen contraseña hasta que la crean con un código por correo. Ese día (29/11) también se dejaron de usar la pregunta de seguridad y la contraseña temporal. |
| `migrations/014_quitar_pregunta_y_temporal.sql` | Borra lo que quedó sin uso: `usuarios.fkPreguntaSeguridad`, `usuarios.respuesta_hash`, `usuarios.debe_cambiar_contrasena` y la tabla `preguntas_seguridad` (con sus respuestas guardadas). |
| `migrations/015_nombre_google.sql` | `usuarios.nombre_google`: la cuenta se creó con Google y su nombre y apellido son los de Google; no se editan (como el correo). Se quita al desvincular Google. Marca las cuentas que ya existían creadas con Google. |
| `seeders/000_catalogos.sql` | **Siempre** (también en producción): tipos de equipo y precios de tarifa CFE. |
| `seeders/demo/001_escuela_demo.sql` | Solo desarrollo: institución de ejemplo, cuentas de prueba, áreas, 13 grupos, el curso de ejemplo (sin contenido) y umbrales. Antes era `seeders/001_datos_iniciales.sql`. |
| `seeders/demo/002_curso_ejemplo.sql` | Solo desarrollo: contenido del curso de ejemplo (evaluación de 5 preguntas y 3 lecciones con bloques y su pregunta rápida). |
| `seeders/demo/003_telefonos_demo.sql` | Solo desarrollo: teléfonos ficticios de las cuentas de prueba. |
| `instalar.php` | Aplica todo en orden y registra lo aplicado en la tabla `migraciones`. La base se llama como diga `DB_NOMBRE` (los `USE ecovolt` de los `.sql` se ajustan solos). |
| `cargar_upt.php` y `datos_upt/` | Opcional: datos de prueba de la Universidad Politécnica de Tulancingo (código `UPT-TUL`) con sus fotos. Solo con la base sin datos: `php database/cargar_upt.php`. |

## Instalar o actualizar

```powershell
C:\xampp\php\php.exe database\instalar.php
```

Para borrar la base y crearla de cero (se pierden los datos):

```powershell
C:\xampp\php\php.exe database\instalar.php --reiniciar
```

Para dejar la base **vacía** (también en producción, por ejemplo en Railway): borra todos los datos y las fotos de `storage/app/fotos`, y vuelve a crear las tablas con los catálogos, sin escuela de demostración. Antes pide escribir el nombre de la base; para no preguntar, `--confirmar=NOMBRE`.

```powershell
C:\xampp\php\php.exe database\instalar.php --vaciar
```

Después se registra la escuela desde el escritorio o se cargan otra vez los datos de la UPT (`php database/cargar_upt.php`).

Para un cambio nuevo, crea `migrations/016_descripcion.sql` (o `seeders/001_...` si es un catálogo, `seeders/demo/004_...` si es de demostración). El instalador solo aplica los archivos que aún no están en la tabla `migraciones`.

### Desarrollo y producción

El instalador lee `APP_ENTORNO` de `api/.env`:

| `APP_ENTORNO` | Qué carga |
|---|---|
| `desarrollo` | Esquema, migraciones, catálogos y la escuela de demostración (`seeders/demo/*.sql`). Permite `--reiniciar`. |
| `produccion` (o sin valor) | Esquema, migraciones y catálogos. **Ni escuela ni cuentas de prueba**; `--reiniciar` y los scripts `demo_*.php` se niegan. |

En producción la base queda sin instituciones: la escuela y su administrador se dan de alta desde el escritorio (`POST /cuentas/instituciones`), las áreas también desde el escritorio, y los grupos y cursos los crean los docentes en la web. Una escuela sin umbrales de alerta usa los valores por defecto (5 kWh y 30 %).

En las bases que ya tenían las semillas con su nombre anterior (`seeders/001_datos_iniciales.sql`, etc.), el instalador las cuenta como aplicadas y no las repite.

## Cuentas de prueba (solo desarrollo)

Las crea `seeders/demo/001_escuela_demo.sql`, que solo se carga con `APP_ENTORNO=desarrollo`.

Institución: **Escuela Primaria Héroes de Chapultepec** — clave para solicitudes de cuenta: `HCHAP-TUL`.

| Correo | Rol |
|---|---|
| `admin.ecovolt@escuela.edu.mx` | ADMINISTRATIVO |
| `docente.demo@escuela.edu.mx` | DOCENTE (dueño de los 13 grupos y del curso de ejemplo) |
| `operativo.demo@escuela.edu.mx` | OPERATIVO |
| `lectura.demo@escuela.edu.mx` | RESPONSABLE_LECTURA |

Contraseña de las cuatro cuentas: `EcoMbrq#1628`

Se entra con el **correo** (migración 005). Las cuentas que antes tenían nombre de usuario recibieron `@escuela.edu.mx`.

**Cambia estas contraseñas antes de usar la base fuera de tu equipo.**

## Reglas de alertas (umbrales_alerta)

Con las dos lecturas semanales se obtienen dos consumos, ambos × multiplicador del medidor (el de la última Lectura CFE):

| Consumo | Cálculo | Tabla | Alerta |
|---|---|---|---|
| Fin de semana | inicio de la semana − cierre de clases anterior | `consumos_fin_semana` | **Fantasma**: supera `fantasma_kwh` |
| Semana de clases | cierre de clases − inicio de esa misma semana | `consumos_semana` | **Excesivo**: supera en `excesivo_pct` % el promedio histórico del consumo semanal |

- El promedio usa las semanas anteriores registradas (`semanas_comparacion` = 0 usa todo el historial; un número N usa solo las últimas N).
- "Excesivo" no se evalúa hasta tener al menos `semanas_minimas` semanas de historial.
- Valores iniciales **provisionales** (5 kWh, 30 %, todo el historial, mínimo 3 semanas), pendientes de definir con el Ing. Karim Bretón Lugo y el Director (SRS, Apéndice A).

## Datos de demostración de Consumo (solo desarrollo)

Mientras el escritorio no escriba en esta base, la sección Consumo se puede probar con:

```
C:\xampp\php\php.exe database\seeders\demo_consumo.php            carga 25 activos y 12 recibos CFE con diagnóstico (institución 1)
C:\xampp\php\php.exe database\seeders\demo_consumo.php --quitar   los borra
```

Los montos esperados son aproximados (precio de PDBT); en producción los calcula el escritorio.

## Datos de demostración de lecturas semanales (solo desarrollo)

```
C:\xampp\php\php.exe database\seeders\demo_medidor.php            8 semanas de lecturas de lectura.demo@escuela.edu.mx, con una alerta fantasma y una excesiva
C:\xampp\php\php.exe database\seeders\demo_medidor.php --quitar   las borra (con sus consumos, alertas y avisos)
```

Usa el mismo servicio que la API, así que los consumos y las alertas se calculan como en uso real. Falta a propósito el cierre de la semana actual (aparece como lectura faltante).

## Datos de demostración de reportes (solo desarrollo)

```
C:\xampp\php\php.exe database\seeders\demo_reportes.php            12 reportes con foto en distintos estatus, con su historial; los atienden tres operativos (crea operativo2.demo y operativo3.demo si no existen) y el administrativo
C:\xampp\php\php.exe database\seeders\demo_reportes.php --quitar   los borra (con sus fotos y avisos)
```

Las fotos son ilustraciones de `database/seeders/demo/reporte_*.jpg`, no fotos reales.

## Datos de demostración del recurso pedagógico (solo desarrollo)

```
C:\xampp\php\php.exe database\seeders\demo_aprendizaje.php            48 alumnos (alumno.demo.01@escuela.edu.mx a alumno.demo.48@escuela.edu.mx) en 1° A a 4° B con su avance
C:\xampp\php\php.exe database\seeders\demo_aprendizaje.php --quitar   los borra
```

Los alumnos recorren los cursos publicados en su grupo con el mismo servicio que usa la app móvil: evaluación inicial, lecciones en orden y evaluación final (algunos no empiezan y otros se quedan a medias). También envían los 4 retos del docente de demostración (uno vencido y uno en borrador), algunos con foto de `database/seeders/demo/reto_*.jpg`; el docente valida la mayoría, rechaza algunos y deja otros por validar. No se mandan avisos ni push. Cada grupo tiene un desempeño distinto (4° A es el mejor; 1° B, 3° A y 4° B necesitan apoyo). La contraseña de los alumnos es la misma que la de las cuentas de prueba.

Cada carga vuelve a crear a los alumnos: un teléfono donde ya estaba abierta la cuenta de alguno tiene que volver a iniciar sesión.

## Contraseñas y compatibilidad con el escritorio

Los hashes se guardan con prefijo `$2a$` (PHP genera `$2y$`, que jbcrypt 0.4 no acepta). La API debe convertir el prefijo al guardar; `password_verify` acepta ambos.

## Nota sobre la app de escritorio

El código actual del escritorio usa los nombres del esquema anterior (`id`, `correo`, `institucion_id`, `activos.tipo` y `activos.area` como texto) y apunta al MySQL 8 del puerto 3306. No puede conectarse a esta base hasta que use la API (Guía, sección 6) o se actualicen sus DAO.
