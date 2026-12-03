#!/bin/sh
# Arranque del contenedor de la API (Railway o cualquier Docker).
set -e

# Railway indica el puerto en PORT; Apache escucha ahí (80 si no hay PORT).
PUERTO="${PORT:-80}"
sed -ri "s/^Listen [0-9]+$/Listen ${PUERTO}/" /etc/apache2/ports.conf
sed -ri "s/<VirtualHost \*:[0-9]+>/<VirtualHost *:${PUERTO}>/" /etc/apache2/sites-available/000-default.conf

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

exec "$@"
