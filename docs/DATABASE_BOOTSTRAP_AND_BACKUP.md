# Database Bootstrap, Privilege, dan Backup/Restore

Dokumen operasional. Tidak ada command di sini yang boleh dijalankan pada produksi tanpa approval.

## 1. Checklist read-only sebelum migration

Jalankan sebagai operator, bukan oleh agent.

```sql
SELECT VERSION();
SHOW VARIABLES LIKE 'log_bin';
SHOW VARIABLES LIKE 'log_bin_trust_function_creators';
SHOW GRANTS FOR CURRENT_USER();
SHOW DATABASES;
```

Untuk database aplikasi:

```sql
SELECT COUNT(*) FROM information_schema.tables
WHERE table_schema = 'siakad';
```

Jangan menampilkan password, token, atau isi `.env`.

## 2. Privilege minimum

Berdasarkan migration aktual, akun aplikasi membutuhkan pada database `siakad`:

- `SELECT`, `INSERT`, `UPDATE`, `DELETE` untuk runtime.
- `CREATE`, `ALTER`, `INDEX`, `DROP`, `REFERENCES` untuk migration.
- `TRIGGER` untuk migration immutable history.
- `CREATE ROUTINE`/`ALTER ROUTINE` hanya bila stored routine ditambahkan kelak.

`ALL PRIVILEGES` pada database `siakad` mencakup kebutuhan tersebut. Ini **tidak otomatis** menyelesaikan persyaratan MySQL saat binary logging aktif.

Jika `log_bin=ON`, `CREATE TRIGGER` dapat memerlukan privilege tambahan atau pengaturan `log_bin_trust_function_creators`. Jangan mengubahnya tanpa approval DBA/pemilik sistem.

Verifikasi kemampuan trigger yang sebenarnya harus dilakukan pada database test terisolasi, bukan produksi:

```sql
-- Hanya pada database test, dengan approval.
CREATE TRIGGER uji_trigger BEFORE UPDATE ON uji_tabel
FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'uji';
DROP TRIGGER uji_trigger;
DROP TABLE uji_tabel;
```

## 3. Backup database

Gunakan file opsi MySQL yang dilindungi, bukan password pada command line.

```bash
umask 077
# Operator menyiapkan file opsi [client] di lokasi terlindungi.
# Jangan menyalin credential ke repository atau shell history.
mkdir -p /var/backups/siakad
mysqldump \
  --defaults-extra-file=/path/ke/opsi-client-terlindungi.cnf \
  --single-transaction --routines --triggers --events \
  siakad | gzip > /var/backups/siakad/siakad-$(date -u +%Y%m%d%H%M%S).sql.gz
sha256sum /var/backups/siakad/siakad-*.sql.gz > /var/backups/siakad/siakad.sha256
```

## 4. Verifikasi backup

```bash
gzip -t /var/backups/siakad/siakad-*.sql.gz
sha256sum -c /var/backups/siakad/siakad.sha256
gzip -dc /var/backups/siakad/siakad-*.sql.gz | grep -c '^CREATE TABLE'
gzip -dc /var/backups/siakad/siakad-*.sql.gz | tail -n 1
```

Jangan menampilkan isi dump. Pastikan jumlah tabel wajar dan ada penanda dump selesai.

## 5. Restore database

Restore adalah operasi destruktif. Wajib approval.

```bash
# Hentikan aplikasi dan queue worker terlebih dahulu.
# Lebih aman restore ke database baru untuk verifikasi:
mysql --defaults-extra-file=/path/ke/opsi-client-terlindungi.cnf \
  -e "CREATE DATABASE siakad_restore CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
gzip -dc /var/backups/siakad/siakad-*.sql.gz | \
  mysql --defaults-extra-file=/path/ke/opsi-client-terlindungi.cnf siakad_restore
```

Setelah verifikasi jumlah tabel dan smoke test:

- ganti nama database lama dan `siakad_restore`, atau
- restore langsung ke `siakad` dengan approval eksplisit.

Jangan menjalankan restore ke database aktif tanpa backup dan persetujuan.

## 6. Backup release dan shared storage

Backup kode release tanpa `.env`:

```bash
tar -C /var/www/siakad/releases \
  --exclude='.env' \
  -czf /var/backups/siakad/release-$(date -u +%Y%m%d%H%M%S).tar.gz initial
```

Backup shared storage saja:

```bash
tar -C /var/www/siakad/shared \
  -czf /var/backups/siakad/storage-$(date -u +%Y%m%d%H%M%S).tar.gz storage
```

Jangan menyalin `shared/.env` ke artefak backup.

## 7. Pemulihan file setelah migrasi terhenti

1. Jangan hapus file sumber.
2. Jalankan command migrasi lagi; file yang sudah selesai akan dilewati.
3. Untuk konflik tujuan-sumber, bandingkan ukuran dan checksum secara manual.
4. Jika perlu rollback, kembalikan file dari backup public/private dengan approval.
5. Validasi checksum sebelum mengaktifkan kembali.

## 8. Rollback aplikasi

1. Kembalikan symlink `current` ke release sebelumnya.
2. Reload PHP-FPM bila diperlukan.
3. Jangan menghapus release lama.
4. Jika schema sudah berubah dan tidak kompatibel, restore database dari backup.
5. Jangan mengandalkan `migrate:rollback` tanpa meninjau setiap `down()`.
