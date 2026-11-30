# Split-Host Production Deploy Guide (appyx + stb)

Topologi yang dipakai:
- **`appyx` (`192.168.1.11`, x86_64, 4,6G RAM)**: Docker Compose (`nginx`, `php-fpm 8.2`, `mariadb 10.11`, `queue`, `scheduler`, `cloudflared`) + **MikroTik CHR** (x86_64).
- **`stb` (`192.168.1.9`, ARM64, 1,8G RAM, always-on)**: **`ws-wa-net`** (Node.js + Chromium sistem + sesi `.wwebjs_auth` di HDD).

---

## 1. Deploy NetManager di `appyx` (Docker Compose)

```bash
git clone git@github.com:appyx123/NetManager.git /opt/netmanager
cd /opt/netmanager
cp .env.example .env
```

Isi `.env` minimal:
```env
APP_ENV=production
APP_DEBUG=false
APP_TIMEZONE=Asia/Makassar
APP_URL=https://billing.domainanda.com

DB_DATABASE=db_netmanager
DB_USERNAME=netmanager
DB_PASSWORD=<password-kuat>
DB_ROOT_PASSWORD=<root-password-kuat>

QUEUE_CONNECTION=database

# DOKU Sandbox dulu
DOKU_CLIENT_ID=<sandbox-client-id>
DOKU_SECRET_KEY=<sandbox-secret-key>
DOKU_IS_PRODUCTION=false

# MikroTik CHR API
MIKROTIK_HOST=<ip-mikrotik-chr>
MIKROTIK_USER=netmanager-api
MIKROTIK_PASS=<password-api-mikrotik>
MIKROTIK_PORT=8728

# WhatsApp Gateway di STB
WA_API_URL=http://192.168.1.9:3000
WA_TOKEN=<token-acak-sama-dengan-stb>

# Cloudflare Tunnel (dari Zero Trust Dashboard)
CLOUDFLARE_TUNNEL_TOKEN=<token-tunnel>
```

Build dan jalankan stack utama:
```bash
docker compose up -d --build
docker compose exec app php artisan key:generate --force
docker compose exec app php artisan migrate --force
docker compose exec app php artisan db:seed --force
docker compose exec app php artisan optimize
```

> **Wajib setelah seed:** segera ubah password 3 akun default (`superadmin`, `admin`, dll.) yang masih memakai `password`, via UI atau `docker compose exec app php artisan tinker`.

Cek kesehatan lokal:
```bash
curl -fsS http://127.0.0.1/up
docker compose ps
```

---

## 2. Deploy `ws-wa-net` di `stb` (`192.168.1.9`)

```bash
sudo apt update && sudo apt install -y chromium
git clone git@github.com:appyx123/ws-wa-net.git /mnt/private/apps/ws-wa-net
cd /mnt/private/apps/ws-wa-net

PUPPETEER_SKIP_DOWNLOAD=true npm ci --omit=dev
cp .env.example .env
nano .env   # samakan WA_TOKEN dengan NetManager, pastikan PUPPETEER_EXECUTABLE_PATH=/usr/bin/chromium

sudo cp deploy/ws-wa-net.service /etc/systemd/system/
sudo systemctl daemon-reload
sudo systemctl enable --now ws-wa-net
journalctl -u ws-wa-net -f   # scan QR pertama kali
```

Uji dari `appyx`:
```bash
curl -s http://192.168.1.9:3000/status
```

---

## 3. Domain Sendiri + Cloudflare Tunnel (Webhook DOKU Sandbox)

1. Buka **Cloudflare Zero Trust → Networks → Tunnels → Create a tunnel (Cloudflared)**.
2. Salin tunnel token ke `CLOUDFLARE_TUNNEL_TOKEN` di `.env` `appyx`.
3. Di tab **Public Hostname**, tambahkan:
   - Subdomain/Domain: `billing.domainanda.com` (sesuai `APP_URL`)
   - Service Type: `HTTP`
   - URL: `nginx:80`
4. Aktifkan container `cloudflared` di `appyx`:
   ```bash
   docker compose --profile tunnel up -d
   ```
5. Uji publik:
   ```bash
   curl -fsS https://billing.domainanda.com/up
   ```
6. Di **DOKU Sandbox Back Office**, set Notification / Webhook URL ke:
   `https://billing.domainanda.com/doku/notification`

---

## 4. MikroTik CHR (x86_64) di `appyx`

Karena `stb` berarsitektur ARM64 dan RAM terbatas, jalankan MikroTik CHR di `appyx` (KVM/QEMU atau VM Proxmox/VirtualBox dengan NIC bridged ke LAN `192.168.1.0/24`).

Konfigurasi minimal di RouterOS CHR:
```routeros
# Aktifkan API hanya untuk subnet LAN / Docker
/ip service set api disabled=no port=8728 address=192.168.1.0/24,172.16.0.0/12

# Buat user khusus NetManager (jangan pakai admin default)
/user group add name=netmanager-api policy=read,write,api,test
/user add name=netmanager-api group=netmanager-api password="<password-kuat>"
```

Jika CHR berjalan di host `appyx` dengan port forwarding host `8728`, gunakan `MIKROTIK_HOST=host.docker.internal` di `.env` NetManager; jika CHR punya IP LAN sendiri (bridged), isi langsung IP LAN tersebut (mis. `192.168.1.250`).

---

## 5. Operasional (Backup & Update)

**Backup MariaDB harian (crontab di `appyx`):**
```cron
0 2 * * * cd /opt/netmanager && docker compose exec -T db sh -c 'mysqldump -u"$MARIADB_USER" -p"$MARIADB_PASSWORD" "$MARIADB_DATABASE"' | gzip > /opt/backups/netmanager-$(date +\%F).sql.gz
```

**Update aplikasi:**
```bash
cd /opt/netmanager
git pull origin main
docker compose up -d --build
docker compose exec app php artisan migrate --force
docker compose exec app php artisan optimize
```
