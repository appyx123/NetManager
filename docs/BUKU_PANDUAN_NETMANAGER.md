# Buku Panduan Pengguna — NetManager

**Sistem Manajemen Operasional, Billing, & Jaringan ISP**  
**PT. Mandiri Global Data**  
Alamat Aplikasi: `https://netmanager.up.railway.app`  
Zona Waktu Sistem: `Asia/Makassar (WITA / UTC+8)`

---

## Daftar Isi

1. [Bab 1 — Pengenalan Sistem & Alur Kerja](#bab-1--pengenalan-sistem--alur-kerja)
2. [Bab 2 — Akses, Registrasi, Login, & Keamanan Akun](#bab-2--akses-registrasi-login--keamanan-akun)
3. [Bab 3 — Panduan Staf Marketing](#bab-3--panduan-staf-marketing)
4. [Bab 4 — Panduan Teknisi Lapangan](#bab-4--panduan-teknisi-lapangan)
5. [Bab 5 — Panduan Pelanggan (Client Portal)](#bab-5--panduan-pelanggan-client-portal)
6. [Bab 6 — Panduan Admin Operasional](#bab-6--panduan-admin-operasional)
7. [Bab 7 — Panduan Super Admin & Operasional Server](#bab-7--panduan-super-admin--operasional-server)
8. [Bab 8 — Otomasi Sistem & Checklist Pengujian](#bab-8--otomasi-sistem--checklist-pengujian)
9. [Bab 9 — Pemecahan Masalah (Troubleshooting & FAQ)](#bab-9--pemecahan-masalah-troubleshooting--faq)

---

## Bab 1 — Pengenalan Sistem & Alur Kerja

**NetManager** adalah platform manajemen ISP terpadu yang menghubungkan tim **Marketing**, **Teknisi**, **Admin**, **Super Admin**, dan **Pelanggan** dalam satu alur kerja otomatis bersama **MikroTik RouterOS**, **DOKU Payment Gateway**, dan **WhatsApp Gateway (`ws-wa-net`)**.

### Prinsip Operasional: *Pasang Dulu, Baru Bayar*
1. Calon pelanggan didaftarkan oleh **Marketing** sebagai **Prospek (Lead)**.
2. **Teknisi** melakukan survei lokasi untuk menentukan titik **ODP** dan port kosong.
3. **Marketing** mengonversi prospek menjadi **Pelanggan** — sistem otomatis memesan 1 port ODP, membuat akun portal pelanggan, membuat tiket instalasi, dan menerbitkan **Tagihan Perdana** (harga paket + biaya pasang).
4. **Teknisi** menyelesaikan pemasangan fisik. Sistem otomatis mendaftarkan akun **PPPoE** ke router **MikroTik** dalam kondisi **terisolir (`disabled=yes`)** sampai pembayaran perdana diterima.
5. **Pelanggan** login ke portal dan membayar lewat **DOKU Checkout** (QRIS, Virtual Account, E-Wallet, dll.), atau membayar tunai ke **Admin**.
6. Begitu pembayaran terkonfirmasi, sistem otomatis **mengaktifkan akses internet di MikroTik (`disabled=no`)** dan mengirim notifikasi lunas ke **WhatsApp** pelanggan.
7. Setiap bulan, sistem otomatis menerbitkan tagihan baru, mengirim pengingat jatuh tempo (**H-3, H-1, H-0**), dan **mengisolir otomatis** pelanggan yang melewati tanggal jatuh tempo.

```text
[Admin: Paket & ODP] ──► [Marketing: Input Prospek] ──► [Teknisi: Survey ODP]
                                                                │
[Pelanggan: Bayar DOKU] ◄── [Teknisi: Instalasi & PPPoE] ◄── [Marketing: Konversi]
         │
         ▼
[Webhook DOKU + Queue] ──► [MikroTik: PPPoE Aktif] + [WA: Konfirmasi Lunas]
         │
         ▼
[Scheduler Harian 00:00–00:01 WITA] ──► Tagihan Bulanan ──► Pengingat H-3/H-1/H-0 ──► Isolir Tunggakan
```

---

## Bab 2 — Akses, Registrasi, Login, & Keamanan Akun

### 2.1 Kebijakan Registrasi (Pendaftaran Akun)
NetManager **tidak membuka pendaftaran mandiri (`/register`)** untuk publik demi mencegah akun palsu dan menjaga integritas data jaringan:
- Jika pengguna membuka `/register`, sistem otomatis mengarahkan ke halaman `/login`.
- **Akun Pelanggan**: dibuat otomatis oleh sistem ketika **Marketing/Admin** mengonversi prospek menjadi pelanggan. Sistem menghasilkan **kata sandi acak 12 karakter**, menampilkannya sekali di layar Marketing, dan mengirimkannya ke WhatsApp pelanggan.
- **Akun Staf** (`super_admin`, `admin`, `marketing`, `technician`): hanya dapat dibuat oleh **Super Admin** melalui menu **Manajemen Pegawai**.

### 2.2 Cara Login
1. Buka browser dan kunjungi **`https://netmanager.up.railway.app/login`**.
2. Masukkan **Email** dan **Password** Anda, lalu klik **Log in**.
3. Sistem otomatis mengarahkan Anda ke dashboard sesuai peran:
   - Super Admin → `/superadmin/dashboard`
   - Admin Operasional → `/admin/dashboard`
   - Marketing → `/marketing/dashboard`
   - Teknisi Lapangan → `/technician/dashboard`
   - Pelanggan → `/client/dashboard`

> **Batas Percobaan Login:** Maksimal 5 kali percobaan gagal per menit per alamat IP/email untuk mencegah serangan brute-force. Jika akun Anda dinonaktifkan (`is_active = false`), sistem akan otomatis mengeluarkan sesi Anda.

### 2.3 Mengganti Kata Sandi & Keamanan Profil
- **Semua peran (termasuk Pelanggan)** dapat membuka menu **Profil (`/user/profile`)** untuk mengganti kata sandi sendiri dan mengaktifkan **Two-Factor Authentication (2FA)** jika diperlukan.
- **Disarankan keras:** segera ganti kata sandi sementara pada login pertama.

---

## Bab 3 — Panduan Staf Marketing

Area kerja Marketing berada di prefix `/marketing`. Setiap staf Marketing hanya dapat mengelola prospek dan pelanggan miliknya sendiri (diproteksi dari akses silang antar-marketing).

### 3.1 Mendaftarkan Prospek Baru (Lead)
1. Login sebagai Marketing, lalu buka menu **Prospek / Leads** (`/marketing/leads`) → klik **Tambah Prospek** (`/marketing/leads/create`).
2. Lengkapi data calon pelanggan:
   - **Data Utama (Wajib)**: Nama Lengkap, Nomor WhatsApp, Tipe Pelanggan (`Personal` / `Business`), Alamat lengkap, dan **Paket Layanan**.
   - **Data Pendukung**: Email (akan dipakai untuk login portal pelanggan), alamat KTP, alamat pemasangan, RT/RW, Kelurahan, Kecamatan, Kota, patokan lokasi, titik koordinat, kontak darurat, sumber prospek, serta catatan lapangan.
   - **Upload Dokumen (Opsional, maks. 5 MB/file)**: Foto KTP (disimpan privat dan hanya bisa dibuka pihak berwenang), Foto Rumah, dan Foto Pelanggan.
3. Klik **Simpan**. Prospek akan tercatat dengan status **`prospek`** dan biaya instalasi otomatis mengikuti tarif paket yang dipilih.

### 3.2 Mengajukan Survei Kelayakan Lokasi
1. Buka daftar prospek di `/marketing/leads`.
2. Pada prospek berstatus `prospek`, klik tombol **Ajukan Survey**.
3. Status prospek berubah menjadi **`survey`** dan sistem otomatis menerbitkan **Tiket Survey** di Bursa Pekerjaan Teknisi.
4. Tunggu teknisi menyelesaikan survei. Setelah selesai, rekomendasi **ODP** dan **Nomor Port** dari teknisi otomatis tersimpan di data prospek.

### 3.3 Mengonversi Prospek Menjadi Pelanggan
1. Pastikan lokasi dinyatakan layak pasang dan kuota port ODP masih tersedia (`> 0`).
2. Di halaman `/marketing/leads`, klik tombol **Konversi** pada prospek.
3. Pilih **ODP Target** dan isi **Port ODP** (mis. `Port 1`), lalu konfirmasi.
4. Sistem secara otomatis melakukan 6 hal sekaligus:
   - Mengurangi sisa kuota port ODP sebanyak `1`.
   - Membuat akun login pelanggan (`email` + **password acak 12 karakter**) dan menampilkannya pada notifikasi layar.
   - Membuat data **Pelanggan** (`CUST-XXXXX`) dengan status awal `terisolir`.
   - Membuat **Tiket Instalasi** (`open`) untuk diambil teknisi.
   - Membuat **Langganan (Subscription)** dan **Tagihan Perdana** (`Harga Paket + Biaya Instalasi`, jatuh tempo 7 hari).
   - Mengirimkan kredensial login ke nomor WhatsApp pelanggan.

> **Jika muncul error "Kapasitas ODP target sudah penuh":** pilih ODP lain yang masih memiliki sisa port, atau minta Admin menambahkan ODP baru / menambah kapasitas port.

### 3.4 Memantau Pelanggan & Export Laporan
- **Pelanggan Saya (`/marketing/customers`)**: melihat status aktif/terisolir pelanggan hasil akuisisi Anda beserta paket dan tiketnya.
- **Laporan Kinerja (`/marketing/reports`)**: memantau KPI jumlah prospek, tingkat konversi, tren harian/bulanan, dan mengunduh laporan dalam format **CSV** (klik **Export CSV**).

---

## Bab 4 — Panduan Teknisi Lapangan

Area kerja Teknisi berada di prefix `/technician`.

### 4.1 Mengambil Tugas dari Bursa Pekerjaan
1. Buka **Bursa Pekerjaan (`/technician/open-tickets`)** untuk melihat seluruh tiket berstatus `open` (Survey, Instalasi, dan Perbaikan/Repair).
2. Klik **Lihat Rincian** untuk memeriksa alamat, paket, dan deskripsi.
3. Klik **Ambil Tugas**. Tiket akan terkunci menjadi milik Anda (status `assigned`) dan berpindah ke **Meja Kerja** sehingga tidak bisa diambil teknisi lain secara bersamaan.

### 4.2 Mengerjakan Tugas di Meja Kerja (`/technician/my-tasks`)
Klik tombol pengerjaan pada tiket untuk membuka form sesuai jenis pekerjaan (status otomatis berubah menjadi `in_progress`):

#### A. Form Survei Lapangan (`type = survey`)
- Pilih **Status Kelayakan** (`Layak` / `Tidak Layak`).
- Pilih **Rekomendasi ODP Target** (menampilkan sisa port secara real-time) dan isi **Rekomendasi Port ODP**.
- Isi **Catatan Lapangan**, hambatan lokasi, dan unggah foto lokasi jika ada.
- Klik **Simpan Laporan Survey** → tiket selesai (`resolved`) dan rekomendasi ODP langsung masuk ke halaman Marketing.

#### B. Form Instalasi (`type = installation`)
- Isi **Panjang Kabel (meter)**, **Merk Perangkat** (mis. ZTE F609), **MAC Address**, **Port ODP**, **Sinyal Redaman (dBm)**, dan pilih **Status Instalasi**:
  - **`Selesai (completed)`**: unggah foto bukti instalasi, isi catatan teknis, lalu simpan. Sistem otomatis menyinkronkan langganan dan **mendaftarkan PPPoE Secret + Profil Paket ke MikroTik** (dalam keadaan `disabled=yes` sampai pelanggan melunasi tagihan perdana).
  - **`Gagal / Batal`**: sistem otomatis **mengembalikan kuota port ODP (+1)** agar bisa digunakan pelanggan lain.

#### C. Form Perbaikan Gangguan (`type = repair`)
- Periksa keluhan pelanggan, lakukan perbaikan, isi hasil pengecekan/catatan teknis dan foto bukti, lalu simpan hingga status `resolved`.

> **Penting:** Tiket yang sudah berstatus **`resolved` / `closed` terkunci permanen** dan tidak bisa diedit ulang untuk menjaga akurasi kuota ODP dan riwayat kerja.

### 4.3 Riwayat Pekerjaan
Buka **`/technician/history`** untuk melihat arsip seluruh tiket yang telah Anda selesaikan.

---

## Bab 5 — Panduan Pelanggan (Client Portal)

Area kerja Pelanggan berada di prefix `/client`. Pelanggan tidak dapat mengakses halaman internal staf.

### 5.1 Login Pertama & Ganti Kata Sandi
1. Buka **`https://netmanager.up.railway.app/login`** dan masuk menggunakan **Email** serta **Password sementara** yang dikirim melalui WhatsApp / Marketing.
2. Setelah masuk, sangat disarankan membuka **`https://netmanager.up.railway.app/user/profile`** untuk mengganti kata sandi dengan kata sandi pribadi yang kuat.

### 5.2 Memantau Layanan di Dashboard (`/client/dashboard`)
Di dashboard pelanggan Anda dapat melihat:
- **Status Layanan**: **Aktif** (internet berjalan normal) atau **Terisolir** (menunggu pembayaran tagihan).
- **Detail Paket & Tanggal Jatuh Tempo**.
- **Daftar Tagihan Belum Dibayar** dan **5 Tiket Terakhir**.

### 5.3 Membayar Tagihan Secara Online (DOKU Checkout)
1. Buka menu **Tagihan (`/client/billing`)**, lalu klik **Detail / Bayar** pada tagihan berstatus `unpaid`.
2. Klik tombol **Bayar Tagihan Sekarang**.
3. Sistem akan membuat tautan pembayaran resmi **DOKU Checkout** (berlaku sesuai batas waktu, default 60 menit) dan membuka halaman pemilihan metode bayar (QRIS, Virtual Account Bank, E-Wallet, dll.).
4. Selesaikan pembayaran pada halaman DOKU.
5. Setelah pembayaran berhasil:
   - Server DOKU otomatis mengirim notifikasi ke NetManager → status tagihan berubah menjadi **Lunas (`paid`)**, koneksi internet **aktif otomatis di MikroTik**, dan bukti pembayaran dikirim ke **WhatsApp**.
   - Jika status di halaman belum langsung berubah, klik tombol **Cek Status Pembayaran** untuk menyinkronkan langsung ke API DOKU (dibatasi 10x/menit).

### 5.4 Melaporkan Gangguan Internet
1. Buka menu **Pengaduan (`/client/complaints`)** → klik **Buat Pengaduan Baru** (`/client/complaints/create`).
2. Pilih **Kategori** (`Internet Lambat`, `Masalah Instalasi`, `Masalah Tagihan`, atau `Lainnya`), **Prioritas** (`Low`, `Medium`, `High`, `Urgent`), isi **Judul**, **Deskripsi lengkap**, dan unggah foto (mis. lampu modem LOS merah, opsional).
3. Klik **Kirim**. Tiket gangguan langsung masuk ke antrean teknisi dan progresnya dapat dipantau di halaman daftar pengaduan.

---

## Bab 6 — Panduan Admin Operasional

Area kerja Admin berada di prefix `/admin` (juga dapat diakses oleh Super Admin).

### 6.1 Mengelola Paket Layanan (`/admin/packages`)
- Tambah, ubah, aktifkan/nonaktifkan, atau hapus paket internet (`Nama Paket`, `Kecepatan Mbps`, `Harga Bulanan`, `Biaya Instalasi`, `Deskripsi`).
- Nama paket dan kecepatan Mbps akan dipakai otomatis saat provisioning profil `/ppp/profile` (`rate-limit`) di MikroTik.

### 6.2 Mengelola Perangkat Jaringan: Router MikroTik & ODP (`/admin/routers`)
- **Menambah Router MikroTik / OLT**: pilih tipe `Router` / `OLT`, isi IP Address, Username API, Password API (otomatis terenkripsi di database), dan Port API (default `8728`). Klik tombol **Test Connection** untuk memverifikasi koneksi langsung ke RouterOS.
- **Menambah ODP**: pilih tipe **`ODP`**, isi nama, lokasi, merk, koordinat, dan **Kapasitas Port** (mis. `8` atau `16`). Sistem otomatis mengisi sisa port tersedia sesuai kapasitas tersebut.

### 6.3 Mengelola Pelanggan, Isolir, & Aktivasi Manual (`/admin/customers`)
- Gunakan kotak pencarian untuk mencari berdasarkan Kode Pelanggan (`CUST-...`), nama, atau nomor HP.
- **Edit Pelanggan**: perbarui nomor HP, alamat pemasangan, atau koordinat.
- **Isolir Manual**: buka detail pelanggan → klik **Isolir** → isi alasan isolir. Sistem langsung menonaktifkan PPPoE secret di MikroTik, memutus sesi aktif (*kick*), memasukkan IP ke address-list `ISOLIR`, dan mencatatnya ke **Audit Log**.
- **Aktivasi Manual (Pembukaan)**: buka detail pelanggan → klik **Aktifkan**. Sistem mengaktifkan kembali PPPoE secret, menghapus dari `ISOLIR`, dan mencatat ke **Audit Log**.

### 6.4 Manajemen Tagihan (`/admin/billing`)
Di halaman Manajemen Tagihan tersedia ringkasan Total Pendapatan Lunas, Pendapatan Bulan Ini, dan Total Piutang, plus aksi berikut:
- **+ Buat Tagihan (`/admin/billing/create`)**: menerbitkan tagihan manual untuk langganan tertentu (nominal otomatis terisi dari harga paket saat langganan dipilih, dan bisa disesuaikan).
- **Generate Bulan Ini**: memicu penerbitan tagihan bulanan massal secara aman (idempoten — pelanggan yang sudah punya tagihan di bulan berjalan otomatis dilewati).
- **Edit Tagihan**: mengubah nominal, tanggal jatuh tempo, atau status. Jika nominal diubah atau dikembalikan ke `unpaid`, **tautan pembayaran DOKU lama otomatis dihapus** agar pelanggan tidak membayar nominal lama.
- **Tandai Lunas (Pembayaran Tunai)**: pada detail tagihan `unpaid`, klik **Tandai Lunas** untuk konfirmasi pembayaran tunai/transfer manual. Sistem menandai lunas (`manual_admin`), mengaktifkan MikroTik, mengirim WA lunas, dan mencatat **Audit Log finansial**.

### 6.5 Manajemen Tiket, Prospek, Laporan, & Log
- **Tiket (`/admin/tickets`)** & **Leads (`/admin/leads`)**: memantau seluruh tiket dan prospek lintas marketing/teknisi; Admin dapat melakukan override biaya instalasi bila ada promo khusus.
- **Laporan (`/admin/reports`)**:
  - Laporan Pelanggan (`/admin/reports/customers`)
  - Laporan Tunggakan (`/admin/reports/arrears`)
  - Laporan Pendapatan (`/admin/reports/revenue`)
  - Log Aktivasi (`/admin/reports/activation-log`)
  - Log Isolir (`/admin/reports/isolation-log`)
- **Log Aktivitas (`/admin/logs`)**: memantau rekam jejak aksi sistem dan mengunduh file **CSV** (sudah disanitasi terhadap CSV formula injection).

---

## Bab 7 — Panduan Super Admin & Operasional Server

Area kerja Super Admin berada di prefix `/superadmin`.

### 7.1 Dashboard Monitoring Kesehatan (`/superadmin/dashboard`)
Menampilkan statistik bisnis sekaligus status real-time 4 komponen inti:
1. **Database MariaDB**
2. **MikroTik RouterOS API**
3. **WhatsApp Gateway (`ws-wa-net`)** — indikator **READY** (hijau), **SCAN QR** (kuning), atau **OFFLINE** (merah)
4. **DOKU Payment Gateway** (mode Sandbox/Production & latensi API)

### 7.2 Manajemen Pegawai (`/superadmin/users`)
- Tambah, edit, aktifkan/nonaktifkan, reset password (menghasilkan password acak 12 karakter), atau hapus akun staf (`super_admin`, `admin`, `marketing`, `technician`).
- Akun Master Super Admin (`ID #1`) dan akun yang sedang dipakai login dilindungi agar tidak terhapus. Seluruh perubahan pegawai otomatis tercatat di **Audit Log**.

### 7.3 Pengaturan Role & Hak Akses (`/superadmin/roles`)
- Atur izin granular per role (mis. `customers.isolate`, `billing.create`, `leads.manage`, `tasks.execute`).
- Super Admin selalu memiliki akses penuh ke seluruh fitur.

### 7.4 Master Data Area, Audit Log, & Maintenance
- **Master Area (`/superadmin/master`)**: kelola daftar kode dan nama wilayah layanan.
- **Audit Log (`/superadmin/audits`)**: filter berdasarkan user, aksi, dan rentang tanggal, lalu export ke **CSV**.
- **Maintenance (`/superadmin/maintenance`)**:
  - **Mode Pemeliharaan**: mengaktifkan `php artisan down` dengan **URL bypass acak 24 karakter** (simpan URL yang muncul pada pesan sukses sebelum logout).
  - **Clear Cache & Optimize**: membersihkan dan membangun ulang cache config/route/view.
  - **Lihat & Bersihkan Log**: menampilkan 50 baris terakhir dari file log harian (maks. pembacaan 64 KB terakhir agar tidak membebani RAM).
  - **Backup Database**: backup harian berjalan otomatis di level server (`appyx`) setiap pukul **02:00 WITA** ke `/opt/backups/netmanager-YYYY-MM-DD.sql.gz` (retensi otomatis 14 hari).

### 7.5 Perintah Operasional Server (Untuk Administrator Sistem)

**Menautkan / Scan QR WhatsApp di `stb` (`192.168.1.9`):**
```bash
ssh stb "sudo systemctl restart ws-wa-net && sudo journalctl -u ws-wa-net -f -n 50"
```
Scan QR melalui **WhatsApp HP → Pengaturan → Perangkat Tertaut → Tautkan Perangkat**, tunggu muncul `Client siap mengirim dan menerima pesan.`, lalu tekan `Ctrl+C`.

**Memperbarui Aplikasi di `appyx` (`192.168.1.11`):**
```bash
cd /opt/netmanager
git pull origin main
docker compose --profile tunnel up -d --build
docker compose --profile tunnel restart nginx
docker compose exec -T app php artisan migrate --force
docker compose exec -T app php artisan optimize
```

**Checklist Wajib Sebelum Pindah ke Produksi Penuh:**
1. Ganti kata sandi seluruh akun default seeder (`owner@netmanager.local`, `superadmin@netmanager.local`, `admin@netmanager.local`, `marketing@netmanager.local`, `teknisi@netmanager.local`, `technician@netmanager.local`).
2. Pastikan laptop/server `appyx` nonaktif mode sleep/suspend agar aplikasi, webhook DOKU, dan scheduler tetap menyala 24/7.
3. Tambahkan volume disk persisten pada `/opt/mikrotik-chr/compose.yaml` dan gunakan akun MikroTik khusus `netmanager_api` (non-`full`) di `.env`.
4. Saat beralih dari DOKU Sandbox ke DOKU Production: ubah `DOKU_IS_PRODUCTION=true`, masukkan kredensial produksi di `.env`, dan set Notification URL DOKU ke `https://netmanager.up.railway.app/doku/notification`.

---

## Bab 8 — Otomasi Sistem & Checklist Pengujian

### 8.1 Jadwal Otomasi Harian (WITA / `Asia/Makassar`)
| Waktu | Proses | Fungsi |
|---|---|---|
| `00:00 WITA` | `billing:generate-monthly --notify` | Terbitkan tagihan bulanan otomatis (idempoten) + kirim WA tagihan |
| `00:01 WITA` | `billing:process-daily` | Kirim pengingat WA H-3, H-1, H-0 + isolir otomatis pelanggan menunggak |
| `02:00 WITA` | Cron `mysqldump` di `appyx` | Backup penuh MariaDB ke `/opt/backups/` (simpan 14 hari) |
| Real-time | `queue:work` (`SyncPaidInvoiceHardwareJob`) | Aktivasi PPPoE MikroTik (retry 3x bila timeout) + WA pelunasan |

### 8.2 Checklist Pengujian (QA)
Daftar skenario pengujian terstruktur lengkap (22 test case manual/E2E + 20 file automated test PHPUnit & Node.js) tersedia dalam format siap olah/export di file:
- `docs/netmanager-documentation.json` (bagian `testing_suite`)

Menjalankan test otomatis di lingkungan pengembangan/CI:
```bash
# NetManager (Laravel)
php artisan test

# ws-wa-net (Node.js)
node --test
```

---

## Bab 9 — Pemecahan Masalah (Troubleshooting & FAQ)

| Gejala | Penyebab Umum | Solusi |
|---|---|---|
| **Error `419 Page Expired` saat Login** | Halaman `/login` terbuka terlalu lama (> 120 menit) atau dari sesi lama sebelum server reconnect. | Tekan **Hard Refresh (`Ctrl + Shift + R`)** lalu login ulang. |
| **Error `405 Method Not Allowed` di `/doku/notification`** | URL dibuka langsung di browser (`GET`), padahal khusus `POST` dari server DOKU. | Normal. Pastikan URL tersebut hanya dipasang di kolom **Notification URL** DOKU (bukan Callback/Redirect URL). |
| **Status WhatsApp `SCAN QR` / Pesan tidak terkirim** | Sesi WhatsApp Web di `stb` belum di-scan atau terputus. | Jalankan perintah scan QR di Bab 7.5 dan pastikan status `/status` menjadi `ready`. |
| **Konversi prospek gagal: ODP penuh** | Sisa port ODP (`odp_available_ports`) sudah `0`. | Pilih ODP lain yang tersedia atau tambah kapasitas port di `/admin/routers`. |
| **Error `502 Bad Gateway` setelah restart container `app`** | Nginx masih menyimpan cache IP container `app` lama. | Jalankan `docker compose --profile tunnel restart nginx` di `/opt/netmanager`. |
| **Pelanggan sudah bayar tapi internet belum aktif** | MikroTik sempat tidak terjangkau saat webhook masuk. | Worker queue akan mencoba ulang otomatis 3 kali (10 dtk, 30 dtk, 60 dtk). Jika masih gagal, cek status router di SuperAdmin Dashboard lalu klik **Aktifkan** manual di detail pelanggan. |
