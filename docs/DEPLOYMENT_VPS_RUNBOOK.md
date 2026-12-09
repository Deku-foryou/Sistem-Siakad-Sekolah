# Runbook Deployment VPS SIAKAD

Status: **persiapan, belum dieksekusi**. Semua langkah bertanda APPROVAL harus
disetujui operator sebelum dijalankan. Jangan mengaktifkan situs publik lebih
awal.

## 1. Struktur

```text
/var/www/siakad/
  releases/<release-id>/
  shared/.env
  shared/storage/
  current -> releases/<release-id>
```

- `.env` hanya ada di `shared` dan tidak pernah dibaca/ditampilkan oleh agent.
- `shared/storage` menyimpan `app/private`, `app/public`, `framework`, dan `logs`.
- Nginx hanya mengarah ke `current/public`.
- `public/storage` harus symlink ke storage publik bersama, bukan file biasa.

## 2. Preflight (read-only)

1. Pastikan HEAD lokal = remote `main` untuk web dan mobile.
2. Pastikan working tree yang akan dirilis sudah melalui review.
3. Cek VPS: OS, PHP 8.3-FPM, ekstensi PHP, MySQL 8, Composer, Nginx, RAM, swap, disk.
4. Cek service MySQL, Nginx, dan PHP-FPM tanpa menampilkan data sensitif.
5. Backup database dan storage sebelum perubahan apa pun. Prosedur aman tanpa credential di command line ada di `docs/DATABASE_BOOTSTRAP_AND_BACKUP.md`.

## 3. Release baru

```bash
RELEASE_ID=$(date -u +%Y%m%d%H%M%S)
mkdir -p /var/www/siakad/releases/$RELEASE_ID
```

Salin source yang sudah direview ke release baru. Jangan menyalin:

- `.env`
- dump database
- log/debugbar
- backup
- temporary upload
- private storage
- file yang diabaikan Git

Lalu:

```bash
cd /var/www/siakad/releases/$RELEASE_ID
composer install --no-dev --optimize-autoloader --no-interaction
```

Tidak perlu build Vite selama aplikasi tidak memakai `@vite`.

## 4. Shared environment dan storage (APPROVAL)

- Symlink `shared/.env` ke release.
- Symlink `shared/storage` ke release.
- Pastikan `storage/app/private` dan `storage/app/public` berada di shared storage.
- Set permission minimum:
  - direktori `775`, file `664`
  - owner deploy user, group `www-data`
  - jangan `777`
- `bootstrap/cache` harus writable.

APPROVAL: mengubah `.env`, storage link, dan permission shared.

## 5. Public storage symlink (APPROVAL)

Sebelum membuat link:

1. Periksa isi `storage/app/public`.
2. Pastikan tidak ada PDF privat, bukti pembayaran, atau data pribadi yang tidak semestinya.
3. File `public/storage` lama berupa file reguler harus ditangani manual.

APPROVAL: membuat atau mengganti `public/storage`.

## 6. Optimasi Laravel

Aman:

```bash
php artisan config:cache
php artisan view:cache
```

JANGAN:

```bash
php artisan route:cache
php artisan optimize
```

Alasan: route closure dan menu dinamis dari database tidak kompatibel dengan route cache.

## 7. Database (APPROVAL)

1. Backup database.
2. Siapkan user MySQL least-privilege.
3. Verifikasi privilege `CREATE TRIGGER` dan pengaruh binary logging.
4. Review:

```bash
php artisan migrate --pretend
```

5. Jalankan hanya setelah approval:

```bash
php artisan migrate --force
```

6. Jalankan master data produksi:

```bash
php artisan db:seed --class='Database\Seeders\ProductionSeeder'
```

7. Buat superadmin:

```bash
php artisan siakad:buat-superadmin
```

8. Buat tahun ajaran dan semester aktif melalui UI.

Jangan menjalankan `DatabaseSeeder` pada environment `local/testing`, demo
seeder, `migrate:fresh`, `migrate:reset`, `db:wipe`, atau seeder ulang tanpa
backup dan approval.

## 8. Migrasi file privat (APPROVAL)

```bash
php artisan docs:migrate-files --dry-run
php artisan docs:migrate-files

php artisan siswa:migrate-foto --dry-run
php artisan siswa:migrate-foto
```

Periksa ringkasan konflik, file hilang, dan file publik tidak terdaftar.
Jangan menghapus sisa file publik tanpa inventarisasi dan approval.

## 9. Queue dan scheduler

- Queue default `sync`.
- Bila memakai queue database, tabel `jobs`/`failed_jobs` belum tersedia; perlu approval migration baru.
- Scheduler membutuhkan cron setiap menit:

```cron
* * * * * cd /var/www/siakad/current && php artisan schedule:run >> /dev/null 2>&1
```

- Queue worker, bila diaktifkan:

```bash
php artisan queue:work --sleep=3 --tries=3 --timeout=60 --memory=128
```

Gunakan Supervisor/systemd dan jalankan sebagai user deployment.

## 10. Nginx dan PHP-FPM (APPROVAL)

- Gunakan file usulan:
  - `docs/nginx/siakad.conf.example`
  - `docs/php-fpm/siakad-pool.conf.example`
- Ganti domain dan path sertifikat sesuai environment.
- Pastikan document root hanya `current/public`.
- Uji konfigurasi sebelum reload:

```bash
nginx -t
php-fpm8.3 -t
```

APPROVAL: mengaktifkan vhost, reload Nginx, dan reload PHP-FPM.

## 11. Aktivasi release (APPROVAL)

Setelah seluruh pemeriksaan selesai:

```bash
ln -sfn /var/www/siakad/releases/$RELEASE_ID /var/www/siakad/current
```

Lalu reload PHP-FPM bila diperlukan.
APPROVAL: mengubah symlink `current`.

## 12. Smoke test

1. Health check Laravel.
2. Login/logout setiap role.
3. Dashboard siswa, guru, wali, admin, superadmin.
4. API mobile.
5. Foto profil web dan mobile.
6. Upload PDF.
7. Preview dokumen privat.
8. Akses file tanpa login ditolak.
9. Role tidak berhak menerima 403.
10. File tidak valid ditolak.
11. Rate limiting.
12. Cookie session `Secure`.
13. Queue dan scheduler.
14. Log/error monitoring.
15. Backup dan restore verification.

Jangan memakai data siswa nyata untuk smoke test.

## 13. Rollback

1. Kembalikan symlink `current` ke release sebelumnya.
2. Reload PHP-FPM/Nginx bila perlu.
3. Jangan menghapus release lama.
4. Restore database hanya dari backup dan dengan approval.
5. Restore storage dokumentasi/foto dari backup bila migrasi file harus dibatalkan.
6. Catat penyebab rollback dan bukti log.

## 14. Approval Gate

- Migration schema atau perubahan database.
- Perubahan privilege/konfigurasi MySQL.
- Menghapus/memindahkan file lama.
- Membuat public storage symlink.
- Mengubah `.env` VPS.
- Menjalankan seeder produksi.
- Membuat superadmin produksi.
- Menjalankan migrasi dokumen/foto nyata.
- Mengubah symlink `current`.
- Mengaktifkan/reload Nginx untuk situs publik.
- Menghapus release lama.
- Mengubah API contract atau kebijakan akses data.
