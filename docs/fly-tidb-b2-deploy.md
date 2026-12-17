# Distributed Free-Tier Deploy Guide (Fly.io + TiDB Cloud + Backblaze B2 + STB)

Arsitektur terpisah penuh antar-repo:
- **Repo `NetManager` → Fly.io (Singapore `sin`, 1x 512MB)**: Nginx + PHP 8.2-FPM + Queue Worker + Scheduler + Tailscale dalam 1 container.
- **Database → TiDB Cloud Serverless** (MySQL 8 + TLS, Singapore, 5 GB gratis).
- **Object Storage → Backblaze B2** (Private bucket S3-compatible, 10 GB gratis, tanpa kartu kredit).
- **Repo `ws-wa-net` → `stb` (`100.64.0.10:3000`)**: WhatsApp Gateway 24/7 + Tailscale (opsional sebagai Subnet Router untuk menjangkau router MikroTik fisik LAN).

---

## 1. Siapkan Database di TiDB Cloud Serverless
1. Daftar gratis di **https://tidbcloud.com** → buat cluster **Serverless** region **Singapore (`ap-southeast-1`)**.
2. Buat database `db_netmanager` dan salin `Host`, `Port` (`4000`), `Username`, dan `Password`.
3. `fly.toml` sudah mengaktifkan TLS otomatis (`MYSQL_ATTR_SSL_CA=/etc/ssl/certs/ca-certificates.crt`).

## 2. Siapkan Object Storage di Backblaze B2 (Private Bucket)
1. Daftar gratis di **https://www.backblaze.com/cloud-storage** (tanpa kartu kredit untuk *Private Bucket*).
2. Buat Bucket baru tipe **Private** (mis. `netmanager-files`), catat **Endpoint** (contoh: `https://s3.us-west-004.backblazeb2.com`) dan **Region** (`us-west-004`).
3. Buka **Application Keys → Add a New Application Key** khusus bucket tersebut → salin `keyID` (`AWS_ACCESS_KEY_ID`) dan `applicationKey` (`AWS_SECRET_ACCESS_KEY`).

## 3. Siapkan Tailscale Auth Key (Untuk Koneksi Aman Fly.io → `stb` & MikroTik)
1. Buka **https://login.tailscale.com/admin/settings/keys** → **Generate auth key**.
2. Centang **Reusable** (dan opsional **Ephemeral**), lalu salin key `tskey-auth-...`.
3. Di `stb`, pastikan `ws-wa-net` berjalan dan mendengarkan IP Tailscale (`100.64.0.10:3000`). Jika ingin Fly.io menjangkau router MikroTik fisik di LAN `192.168.1.0/24`, aktifkan Subnet Router di `stb`:
   ```bash
   sudo tailscale set --advertise-routes=192.168.1.0/24
   ```
   lalu approve route tersebut di Tailscale Admin Console.

## 4. Deploy `NetManager` ke Fly.io
Install `flyctl` lalu jalankan dari root folder `NetManager`:

```bash
fly auth login
fly apps create netmanager-mgd   # atau sesuaikan nama app di fly.toml

# Set seluruh secret aplikasi (TIDAK pernah masuk Git)
fly secrets set \
  APP_KEY="base64:$(openssl rand -base64 32)" \
  DB_HOST="<tidb-host>.tidbcloud.com" \
  DB_DATABASE="db_netmanager" \
  DB_USERNAME="<tidb-user>" \
  DB_PASSWORD="<tidb-pass>" \
  AWS_ACCESS_KEY_ID="<b2-key-id>" \
  AWS_SECRET_ACCESS_KEY="<b2-app-key>" \
  AWS_DEFAULT_REGION="us-west-004" \
  AWS_BUCKET="netmanager-files" \
  AWS_ENDPOINT="https://s3.us-west-004.backblazeb2.com" \
  WA_TOKEN="<sama-persis-dengan-stb>" \
  TAILSCALE_AUTHKEY="<tskey-auth-...>" \
  MIKROTIK_HOST="<ip-tailscale-atau-lan-mikrotik>" \
  MIKROTIK_USER="netmanager_api" \
  MIKROTIK_PASS="<password-api-mikrotik>" \
  DOKU_CLIENT_ID="<doku-client-id>" \
  DOKU_SECRET_KEY="<doku-secret-key>"

# Build & Deploy (release_command otomatis menjalankan migrate --force)
fly deploy

# Seeding pertama kali saja (jika DB masih kosong)
fly ssh console -C "php /var/www/html/artisan db:seed --force"
```

## 5. Sambungkan Domain Custom `your-domain.example.com`
```bash
fly certs add your-domain.example.com
fly ips list
```
Di **Cloudflare DNS** (`your-domain.example.com`), arahkan record `A` & `AAAA` (atau `CNAME` ke `netmanager-mgd.fly.dev`) sesuai output `fly certs show your-domain.example.com`, lalu verifikasi:
```bash
curl -fsS -I https://your-domain.example.com/up
```
