#!/bin/sh
# Arranque del contenedor de la API (Railway o cualquier Docker).
set -e

# Railway indica el puerto en PORT; Apache escucha ahí (80 si no hay PORT).
PUERTO="${PORT:-80}"
sed -ri "s/^Listen [0-9]+$/Listen ${PUERTO}/" /etc/apache2/ports.conf
sed -ri "s/<VirtualHost \*:[0-9]+>/<VirtualHost *:${PUERTO}>/" /etc/apache2/sites-available/000-default.conf

# PHP dentro de Apache necesita un solo MPM: prefork. Si el contenedor arranca con otro
# habilitado, Apache se niega a iniciar ("AH00534: More than one MPM loaded").
rm -f /etc/apache2/mods-enabled/mpm_*.load /etc/apache2/mods-enabled/mpm_*.conf
a2enmod mpm_prefork > /dev/null

# storage/app suele ser un volumen (fotos): Apache debe poder escribir en él.
mkdir -p /var/www/html/storage/app
chown -R www-data:www-data /var/www/html/storage/app

# Crea o actualiza las tablas en cada arranque (no repite lo ya aplicado). INSTALAR_BASE=no lo desactiva.
if [ "${INSTALAR_BASE:-si}" = "si" ]; then
    intento=1
    until php /var/www/html/database/instalar.php; do
        if [ "$intento" -ge 10 ]; then
            echo "EcoVolt: no se pudo instalar la base tras 10 intentos; la API arranca de todos modos." >&2
            break
        fi
        echo "EcoVolt: la base aún no responde, reintento en 5 s ($intento/10)..." >&2
        intento=$((intento + 1))
        sleep 5
    done
fi

# Tareas programadas (el respaldo de cada noche) en segundo plano; si se detiene, vuelve a arrancar.
# PROGRAMADOR=no lo desactiva (por ejemplo, si se corre más de una réplica de la API).
if [ "${PROGRAMADOR:-si}" = "si" ]; then
    (
        while true; do
            php /var/www/html/artisan programador
            echo "EcoVolt: el programador se detuvo; vuelve a arrancar en 60 s." >&2
            sleep 60
        done
    ) &
fi

exec "$@"
