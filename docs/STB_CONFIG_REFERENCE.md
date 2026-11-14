# STB Config Reference

Dokumen ini dipakai saat nanti setting STB HG680P/HGP Armbian sebagai `stb-sync-worker`. Isinya fokus ke nilai config yang harus dicek setelah repo sudah ada di `/opt/agnishopbjm`.

## File Yang Dipakai

- Template env: `backend/.env.stb.example`
- Env aktif di STB: `/opt/agnishopbjm/backend/.env`
- Cron scheduler: `/etc/cron.d/agnishop-scheduler`
- Supervisor worker: `/etc/supervisor/conf.d/agnishop-worker.conf`
- Dokumentasi instalasi lengkap: `docs/STB_ARMBIAN_SYNC_WORKER.md`

## Checklist `.env`

Copy template:

```bash
cd /opt/agnishopbjm/backend
cp .env.stb.example .env
php artisan key:generate
nano .env
```

Wajib diset:

```env
APP_ENV=production
APP_DEBUG=false
APP_URL=http://IP-STB

DB_CONNECTION=pgsql
DB_HOST=IP-DATABASE
DB_PORT=5432
DB_DATABASE=agnishopbjm-laravel
DB_USERNAME=agnishop
DB_PASSWORD=ISI_PASSWORD_DATABASE
DB_SSLMODE=prefer

SHOPEE_PARTNER_ID=ISI_PARTNER_ID
SHOPEE_PARTNER_KEY=ISI_PARTNER_KEY
SHOPEE_HOST=https://partner.shopeemobile.com

TIKTOK_APP_KEY=ISI_APP_KEY
TIKTOK_APP_SECRET=ISI_APP_SECRET
```

Mode STB ringan:

```env
STB_SYNC_WORKER=true
ENABLE_FRONTEND=false
ENABLE_AUTO_BROWSER=false
ENABLE_ORDER_SYNC=true
ENABLE_MARKETPLACE_SYNC=true
ENABLE_STOCK_ANALYSIS=false
ENABLE_BULK_SKU=false
```

Interval default:

```env
ORDER_SYNC_INTERVAL_MINUTES=1
SAFETY_CHECK_INTERVAL_MINUTES=15
FULL_MARKETPLACE_SYNC_INTERVAL_MINUTES=60
ORDER_SYNC_LOOKBACK_HOURS=24
STB_SYNC_RETRY_ATTEMPTS=2
STB_SYNC_RETRY_SLEEP_SECONDS=3
STB_ORDER_PRODUCT_REFRESH_LIMIT=10
STB_HEARTBEAT_TIMEOUT_MINUTES=3
```

Queue ringan:

```env
QUEUE_CONNECTION=sync
STB_SUPERVISOR_PROGRAM=agnishop-worker
```

Catatan: jangan isi secret asli di file template repo. Secret hanya masuk ke `/opt/agnishopbjm/backend/.env` di STB.

## Aktivasi Aplikasi Marketplace GitaCollectionBJM

Rilis foundation ini hanya menyiapkan konfigurasi dan readiness untuk akun Shopee `GitaCollectionBJM`. Rilis ini **tidak** mengaktifkan polling pesanan Gita, push stok Gita, ataupun penjadwalan live untuk keduanya. Aktivasi perilaku tersebut memerlukan rencana implementasi dan uji terpisah setelah gate readiness di bawah terpenuhi.

Setelah aplikasi Shopee disetujui, operator memilih tepat satu mode berikut. Jangan mencampur dua mode ini.

### Mode 1: aplikasi Gita khusus

Gunakan aplikasi Shopee yang memang diterbitkan untuk Gita. Isi semua field kredensial dan callback Gita di env aktif, lalu pertahankan flag shared app sebagai `false`:

`SHOPEE_GITA_ENABLED` harus aktif. Isi `SHOPEE_GITA_PARTNER_ID`, `SHOPEE_GITA_PARTNER_KEY`, `SHOPEE_GITA_HOST`, dan `SHOPEE_GITA_REDIRECT_URL` dengan nilai yang diterbitkan/diizinkan untuk aplikasi khusus tersebut.

Isi nilai kosong hanya di `/opt/agnishopbjm/backend/.env` (dan env aktif PC bila PC menjalankan otorisasi). Jangan memasukkan nilai itu ke `.env.example`, dokumentasi, log, atau chat.

### Mode 2: aplikasi primary yang dibagikan secara eksplisit

Gunakan hanya jika aplikasi Shopee primary yang sudah disetujui memang boleh dipakai oleh Gita. Set `SHOPEE_GITA_USE_PRIMARY_APP=true`; biarkan seluruh field kredensial dan callback `SHOPEE_GITA_*` tetap kosong. Dalam mode ini Gita memakai satu set konfigurasi primary `SHOPEE_PARTNER_ID`, `SHOPEE_PARTNER_KEY`, `SHOPEE_HOST`, dan `SHOPEE_REDIRECT_URL`; flag tidak boleh digunakan untuk menggabungkan sebagian credential Gita dan sebagian credential primary.

`SHOPEE_GITA_ENABLED` tetap harus aktif dalam mode ini. Jika TikTok akan diautorisasi pada lingkungan yang sama, isi hanya di env aktif field `TIKTOK_APP_KEY`, `TIKTOK_APP_SECRET`, `TIKTOK_AUTH_HOST`, `TIKTOK_API_HOST`, dan `TIKTOK_REDIRECT_URL` dengan nilai yang disetujui provider.

### Urutan aktivasi PC dan STB

1. Setelah menulis env aktif di PC dan/atau STB, jalankan `php artisan optimize:clear` pada setiap instance Laravel yang menggunakan konfigurasi tersebut. Jangan lanjut jika konfigurasi masih ter-cache.
2. Otorisasi **shop GitaCollectionBJM yang tepat** melalui alur Shopee untuk mode yang dipilih. Jangan gunakan token atau shop primary sebagai pengganti identitas Gita.
3. Pastikan token sync PC/STB yang ada telah mengonfirmasi token Gita tersedia, tanpa menampilkan nilai token. Pastikan juga status readiness marketplace menunjukkan mapping untuk akun Gita sudah siap.
4. Lakukan satu uji tersupervisi dengan operator yang dapat memeriksa shop, SKU mapping, dan hasil aman secara langsung. Perbaiki authorization atau mapping yang belum siap sebelum mengulang uji.
5. Jangan mengaktifkan scheduler live, polling pesanan Gita, atau push stok Gita pada foundation ini. Aktivasi tersebut hanya boleh dilakukan oleh follow-up yang menambahkan kontrol scheduler, delivery stok, dan pengujian idempoten.

## Command Setelah Edit `.env`

```bash
cd /opt/agnishopbjm/backend
composer install --no-dev --optimize-autoloader
php artisan migrate --force
php artisan config:clear
php artisan config:cache
php artisan event:cache
php artisan route:cache || true
```

## Supervisor Config

File sumber repo:

```bash
/opt/agnishopbjm/deploy/stb/supervisor/agnishop-worker.conf
```

Pasang:

```bash
sudo cp /opt/agnishopbjm/deploy/stb/supervisor/agnishop-worker.conf /etc/supervisor/conf.d/agnishop-worker.conf
sudo supervisorctl reread
sudo supervisorctl update
sudo supervisorctl restart agnishop-worker
```

Worker yang dijalankan:

```bash
php artisan queue:work --sleep=3 --tries=3 --timeout=120 --memory=256
```

Mode ini hanya 1 worker supaya RAM 2GB tetap aman.

## Sync Mapping PC ke STB

Fitur ini dipakai agar STB ikut mendapat `stock_master`, `sku_mappings`, cache produk Shopee, cache varian Shopee, image Shopee, dan cache produk TikTok dari PC utama.

Di STB `/opt/agnishopbjm/backend/.env`, isi token rahasia:

```env
STB_MAPPING_SYNC_TOKEN=ISI_TOKEN_PANJANG_SAMA_DENGAN_PC
```

Di PC utama `backend/.env`, isi:

```env
STB_MAPPING_SYNC_URL=http://IP-STB:8088/api/runtime/stb-mapping-sync
STB_MAPPING_SYNC_TOKEN=ISI_TOKEN_PANJANG_SAMA_DENGAN_STB
STB_MAPPING_SYNC_ENABLED=true
STB_MAPPING_SYNC_INTERVAL_MINUTES=15
STB_MAPPING_SYNC_PRESERVE_STOCK=true
```

`STB_MAPPING_SYNC_PRESERVE_STOCK=true` artinya row lama di STB tidak ditimpa nilai stoknya; stok hanya ikut masuk untuk produk/varian baru. Ini default yang disarankan karena STB bisa punya stok terbaru dari order sync.

Push manual dari PC:

```bash
cd backend
php artisan agnishop:push-stb-mapping
```

Dry-run dari PC:

```bash
php artisan agnishop:push-stb-mapping --dry-run
```

Jika ingin benar-benar mirror stok dari PC ke STB:

```bash
php artisan agnishop:push-stb-mapping --with-stock
```

Setelah push pertama di STB:

```bash
cd /opt/agnishopbjm/backend
php artisan config:clear
php artisan config:cache
sudo supervisorctl restart agnishop-worker
```

## Cron Scheduler

File sumber repo:

```bash
/opt/agnishopbjm/deploy/stb/cron/agnishop-scheduler
```

Pasang:

```bash
sudo cp /opt/agnishopbjm/deploy/stb/cron/agnishop-scheduler /etc/cron.d/agnishop-scheduler
sudo chmod 0644 /etc/cron.d/agnishop-scheduler
sudo systemctl restart cron
```

Isi cron:

```cron
* * * * * www-data /usr/bin/flock -n /tmp/agnishop-scheduler.lock /bin/sh -c 'cd /opt/agnishopbjm/backend && /usr/bin/php artisan schedule:run >> storage/logs/agnishop-scheduler.log 2>&1'
```

## Verifikasi

```bash
cd /opt/agnishopbjm/backend
php artisan agnishop:runtime-status
php artisan schedule:list
sudo supervisorctl status agnishop-worker
sudo supervisorctl status agnishop-api
bash /opt/agnishopbjm/deploy/stb/health-check.sh
```

Endpoint dari komputer utama:

```http
GET http://IP-STB/api/runtime/stb-status
```

Yang harus terlihat:

- `mode` = `stb-sync-worker`
- `stb_sync_worker` = `true`
- `order_sync_enabled` = `true`
- `marketplace_sync_enabled` = `true`
- `worker_online` berubah `true` setelah heartbeat/scheduler berjalan
- `queue_status.status` idealnya `running` di STB Linux
- `scheduler_status.status` menjadi `online` setelah cron berjalan
- `sync_watchdog.status` menjadi `ok` setelah order sync STB selesai dalam batas waktu

## Restart Harian Saat Ada Perubahan Config

```bash
cd /opt/agnishopbjm/backend
php artisan config:clear
php artisan config:cache
sudo supervisorctl restart agnishop-worker
sudo systemctl restart cron
```

## Matikan Mode STB

Jika STB tidak dipakai sebagai worker:

```env
STB_SYNC_WORKER=false
ENABLE_FRONTEND=true
ENABLE_AUTO_BROWSER=true
ENABLE_STOCK_ANALYSIS=true
ENABLE_BULK_SKU=true
```

Lalu:

```bash
php artisan config:clear
php artisan config:cache
sudo supervisorctl restart agnishop-worker
```
