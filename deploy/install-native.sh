#!/bin/bash
set -e

APP_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$APP_DIR"

echo "🚀 Memulai Instalasi Native NetManager di STB HG680P..."

# 1. Update Permissions
echo "🔐 Mengatur permission folder..."
sudo chown -R "$USER:www-data" storage bootstrap/cache
sudo chmod -R 775 storage bootstrap/cache

# 2. Setup .env & Composer
echo "📦 Menginstal dependensi PHP (Composer)..."
if [ ! -f .env ]; then
    cp .env.example .env
    echo "✅ File .env berhasil dibuat dari .env.example."
fi

composer install --optimize-autoloader --no-dev
php artisan key:generate --force

# 3. INTERACTIVE ENV CONFIGURATION (CRUCIAL)
echo "====================================================="
echo "⚠️ PENGATURAN ENVIRONMENT VARIABLES DIBUTUHKAN ⚠️"
echo "Atur kredensial Database, DOKU (Client ID & Secret Key), APP_URL (HTTPS), dan MikroTik."
echo "Script akan membuka text editor (nano) sekarang."
echo "Setelah selesai mengedit, tekan CTRL+X, lalu Y, lalu ENTER untuk menyimpan."
echo "====================================================="
read -p "Tekan ENTER untuk membuka file .env sekarang..."
nano .env

echo "✅ Konfigurasi .env disimpan! Melanjutkan proses..."

# 4. Database & Optimization
echo "🔗 Menghubungkan Storage..."
php artisan storage:link || true

echo "🗄️ Menjalankan Migrasi Database..."
php artisan migrate --force

echo "⚡ Mengoptimalkan Laravel..."
php artisan optimize:clear
php artisan config:cache
php artisan route:cache
php artisan view:cache

# 5. Build Frontend Assets (Vite)
echo "🎨 Mengkompilasi aset Frontend (Vite)..."
npm install
npm run build

# 6. Setup WhatsApp Microservice (ARM64-friendly Chromium detection)
echo "📱 Mengatur WhatsApp Gateway..."
CHROMIUM_BIN="$(command -v chromium || command -v chromium-browser || true)"
cd whatsapp-service
if [ -n "$CHROMIUM_BIN" ]; then
    echo "✅ Menggunakan Chromium sistem: $CHROMIUM_BIN"
    PUPPETEER_SKIP_DOWNLOAD=true npm install
else
    echo "⚠️ Chromium sistem tidak ditemukan. Disarankan: sudo apt install -y chromium"
    npm install
fi
cd "$APP_DIR"

# 7. PM2 Setup for Daemons
echo "🔄 Mengkonfigurasi Background Workers dengan PM2..."
if ! command -v pm2 &> /dev/null; then
    sudo npm install -g pm2
fi

# Hapus instance lama agar konfigurasi bersih
pm2 delete netmanager-queue netmanager-wa 2>/dev/null || true

# Start Laravel Queue Worker
pm2 start artisan --name "netmanager-queue" --interpreter php -- queue:work --sleep=3 --tries=3

# Start Node.js WhatsApp Service
cd whatsapp-service
if [ -n "$CHROMIUM_BIN" ]; then
    PUPPETEER_EXECUTABLE_PATH="$CHROMIUM_BIN" pm2 start server.js --name "netmanager-wa" --update-env
else
    pm2 start server.js --name "netmanager-wa"
fi
cd "$APP_DIR"

pm2 save
sudo pm2 startup || true

# 8. Setup Cron Job Laravel Scheduler (billing:process-daily)
echo "⏰ Mengatur Cron Scheduler Laravel..."
CRON_JOB="* * * * * cd $APP_DIR && php artisan schedule:run >> /dev/null 2>&1"
(crontab -l 2>/dev/null | grep -Fv "artisan schedule:run"; echo "$CRON_JOB") | crontab -

echo "====================================================="
echo "🎉 INSTALASI SELESAI! Sistem siap digunakan di STB Anda."
echo "- Scan QR WhatsApp : pm2 logs netmanager-wa"
echo "- Cek status worker: pm2 status"
echo "- Webhook DOKU URL : https://<domain-anda>/doku/notification"
echo "====================================================="
