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

# Jika dipanggil dengan argumen (mis. Fly release_command / Railway preDeployCommand),
# langsung jalankan perintah tersebut lalu keluar tanpa menyalakan supervisord/tailscale.
if [ "$#" -gt 0 ]; then
    exec "$@"
fi

# Sesuaikan port Nginx secara dinamis untuk Railway ($PORT) maupun Fly.io (default 8080)
APP_PORT="${PORT:-8080}"
sed -i "s/listen 8080;/listen ${APP_PORT};/g; s/listen \[::\]:8080;/listen [::]:${APP_PORT};/g" /etc/nginx/conf.d/default.conf

# Opsional: sambungkan ke mesh Tailscale agar cloud container dapat menjangkau stb (ws-wa-net) & MikroTik lokal
if [ -n "${TAILSCALE_AUTHKEY:-}" ]; then
    mkdir -p /var/run/tailscale /var/lib/tailscale
    TS_ARGS="--state=mem: --socket=/var/run/tailscale/tailscaled.sock"
    if [ ! -c /dev/net/tun ] || [ "${TAILSCALE_USERSPACE:-false}" = "true" ]; then
        TS_ARGS="$TS_ARGS --tun=userspace-networking --socks5-server=127.0.0.1:1055 --outbound-http-proxy-listen=127.0.0.1:1056"
    fi
    /usr/local/bin/tailscaled $TS_ARGS >/tmp/tailscaled.log 2>&1 &
    (
        sleep 2
        /usr/local/bin/tailscale --socket=/var/run/tailscale/tailscaled.sock up \
            --authkey="${TAILSCALE_AUTHKEY}" \
            --hostname="${TAILSCALE_HOSTNAME:-netmanager-cloud}" \
            --accept-routes \
            --accept-dns=false || echo "[tailscale] warning: failed to bring interface up"
    ) &

    # Bridge port TCP lokal melalui HTTP CONNECT proxy Tailscale (dibutuhkan pada container tanpa /dev/net/tun seperti Railway)
    if [ -n "${TAILSCALE_FORWARD_WA:-}" ]; then
        socat "TCP-LISTEN:3000,bind=127.0.0.1,fork,reuseaddr" "PROXY:127.0.0.1:${TAILSCALE_FORWARD_WA},proxyport=1056" >/tmp/socat-wa.log 2>&1 &
    fi
    if [ -n "${TAILSCALE_FORWARD_MIKROTIK:-}" ]; then
        socat "TCP-LISTEN:8728,bind=127.0.0.1,fork,reuseaddr" "PROXY:127.0.0.1:${TAILSCALE_FORWARD_MIKROTIK},proxyport=1056" >/tmp/socat-mikrotik.log 2>&1 &
    fi
fi

# Cache config/routes/views setiap startup container (env secrets dari Fly.io)
su -s /bin/sh www-data -c "php /var/www/html/artisan optimize" || true

exec /usr/bin/supervisord -c /etc/supervisor/conf.d/supervisord.conf
