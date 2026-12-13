#!/bin/sh
set -e

mkdir -p \
    /var/www/html/storage/app/public \
    /var/www/html/storage/framework/cache/data \
    /var/www/html/storage/framework/sessions \
    /var/www/html/storage/framework/views \
    /var/www/html/storage/logs \
    /var/www/html/bootstrap/cache

chown -R www-data:www-data /var/www/html/storage /var/www/html/bootstrap/cache
ln -sfn /var/www/html/storage/app/public /var/www/html/public/storage

# Jika dipanggil dengan argumen (mis. Fly release_command: php artisan migrate --force),
# langsung jalankan perintah tersebut lalu keluar tanpa menyalakan supervisord/tailscale.
if [ "$#" -gt 0 ]; then
    exec "$@"
fi

# Opsional: sambungkan ke mesh Tailscale agar Fly.io dapat menjangkau stb (ws-wa-net) & MikroTik lokal
if [ -n "${TAILSCALE_AUTHKEY:-}" ]; then
    mkdir -p /var/run/tailscale /var/lib/tailscale
    TS_ARGS="--state=mem: --socket=/var/run/tailscale/tailscaled.sock"
    if [ ! -c /dev/net/tun ]; then
        TS_ARGS="$TS_ARGS --tun=userspace-networking"
    fi
    /usr/local/bin/tailscaled $TS_ARGS >/tmp/tailscaled.log 2>&1 &
    (
        sleep 2
        /usr/local/bin/tailscale --socket=/var/run/tailscale/tailscaled.sock up \
            --authkey="${TAILSCALE_AUTHKEY}" \
            --hostname="${TAILSCALE_HOSTNAME:-netmanager-fly}" \
            --accept-routes \
            --accept-dns=false || echo "[tailscale] warning: failed to bring interface up"
    ) &
fi

# Cache config/routes/views setiap startup container (env secrets dari Fly.io)
su -s /bin/sh www-data -c "php /var/www/html/artisan optimize" || true

exec /usr/bin/supervisord -c /etc/supervisor/conf.d/supervisord.conf
