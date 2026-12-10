# Queue Database untuk Produksi

SIAKAD memakai Laravel database queue. Job asynchronous saat ini:
`App\Jobs\SendFcmNotificationJob` pada queue `fcm_push`.

## Konfigurasi

Nilai berikut diatur operator pada `.env` produksi (jangan commit `.env`):

```dotenv
QUEUE_CONNECTION=database
DB_QUEUE=default
DB_QUEUE_RETRY_AFTER=90
QUEUE_FAILED_DRIVER=database-uuids
```

`retry_after` harus lebih besar dari timeout worker/job. Job FCM memakai
`timeout=60` detik dan `tries=3` dengan backoff 5/30/120 detik.

## Migration

Setelah approval, jalankan:

```bash
php artisan migrate --force
```

Migration queue membuat `jobs`, `job_batches`, dan `failed_jobs`. Tidak ada
tabel bisnis yang diubah.

## Systemd worker

Contoh `/etc/systemd/system/siakad-queue.service`:

```ini
[Unit]
Description=SIAKAD Queue Worker
After=network.target mysql.service

[Service]
User=www-data
Group=www-data
Restart=always
RestartSec=5
WorkingDirectory=/var/www/siakad/current
ExecStart=/usr/bin/php8.3 /var/www/siakad/current/artisan queue:work database --queue=fcm_push,default --sleep=3 --tries=3 --timeout=60 --memory=128 --max-time=3600
StandardOutput=append:/var/www/siakad/shared/storage/logs/queue.log
StandardError=append:/var/www/siakad/shared/storage/logs/queue.log

[Install]
WantedBy=multi-user.target
```

Aktifkan hanya setelah approval:

```bash
sudo systemctl daemon-reload
sudo systemctl enable --now siakad-queue
systemctl status siakad-queue
```

## Scheduler

Scheduler tetap memerlukan cron terpisah:

```cron
* * * * * cd /var/www/siakad/current && php artisan schedule:run >> /dev/null 2>&1
```

## Saat deployment

Setelah release baru diverifikasi:

```bash
php artisan queue:restart
```

Worker akan berhenti dengan rapi setelah job aktif selesai.

## Monitoring dan recovery

```bash
php artisan queue:failed
php artisan queue:retry all
php artisan queue:flush
```

Jangan menghapus failed job tanpa mencatat penyebabnya. Pantau ukuran
`jobs`, `failed_jobs`, log worker, dan disk shared storage.
