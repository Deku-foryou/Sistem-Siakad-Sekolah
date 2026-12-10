# Operasional Produksi dan UAT SIAKAD

Dokumen ini adalah checklist operasional. Status produksi hanya boleh ditandai PASS setelah benar-benar dijalankan pada production oleh operator.

## 1. P0 Smoke Test Matrix

### Web dan API

| Area | Pemeriksaan | Otomatis | Produksi |
|---|---|---|---|
| Boot | Halaman login 200 | Ya (feature test) | NOT VERIFIED |
| Auth | Login/logout tiap role | Sebagian (API test) | NOT VERIFIED |
| Session | Cookie session & CSRF | Sebagian | NOT VERIFIED |
| Sanctum | Bearer token mobile | Ya (API test) | NOT VERIFIED |
| Role isolation | 401/403 sesuai role | Ya (API/feature test) | NOT VERIFIED |
| Dashboard | Siswa, guru, wali, admin, superadmin | Sebagian | NOT VERIFIED |
| Master data | Siswa, guru, kelas, mapel, TA/semester | Sebagian | NOT VERIFIED |
| Pengumuman | List/detail/read | Ya (API test) | NOT VERIFIED |
| Notifikasi | List/detail/read/unread | Ya (API test) | NOT VERIFIED |
| Absensi | Harian/perjam, guru dan siswa | Ya (API test) | NOT VERIFIED |
| Penilaian | Input guru, baca siswa | Ya (API test) | NOT VERIFIED |
| Rapor | Daftar/detail, finalisasi | Ya (API test) | NOT VERIFIED |
| Pengajuan izin | Siswa, wali kelas, lampiran | Ya (API test) | NOT VERIFIED |
| Keuangan | Tagihan, pembayaran, bukti | Ya (API test) | NOT VERIFIED |
| Foto siswa | Akses web/API terotorisasi | Ya (feature test) | NOT VERIFIED |
| Dokumen PDF | Upload/preview/download | Ya (feature test) | NOT VERIFIED |
| Queue | Dispatch/process/failed/retry | Ya (queue test) | NOT VERIFIED |
| Error handling | 403/404/422/429/500 aman | Sebagian | NOT VERIFIED |

### Endpoint Kritis

- `POST /api/v1/auth/login`
- `GET /api/v1/auth/me`
- `POST /api/v1/auth/logout`
- `GET /api/v1/siswa/beranda`
- `GET /api/v1/siswa/profil`
- `GET /api/v1/guru/beranda`
- `GET /api/v1/wali/beranda`
- `GET /api/v1/siswa/kelas`
- `GET /api/v1/guru/kelas`
- `GET /api/v1/wali/anak`
- `GET /api/v1/siswa/absensi/harian`
- `GET /api/v1/guru/absensi/harian`
- `GET /api/v1/siswa/nilai`
- `GET /api/v1/siswa/rapor`
- `GET /api/v1/keuangan/tagihan`
- `POST /api/v1/keuangan/pembayaran/attempts`
- `GET /api/v1/keuangan/pembayaran/{id}/bukti`
- `GET /docs/{id}/file`
- `GET /siswa/{id}/foto`

### Mobile

| Area | Pemeriksaan | Status |
|---|---|---|
| Config | `API_BASE_URL` HTTPS release | Automated constraint; production URL NOT VERIFIED |
| Auth | Login, logout, token expiry | Widget/unit test; production NOT VERIFIED |
| Role routing | Siswa/guru/wali | Widget test; production NOT VERIFIED |
| Error handling | 401/403/404/500 | Unit/widget test; production NOT VERIFIED |
| Timeout/retry | GET transient | Unit test; production NOT VERIFIED |
| Private image | Bearer token + Image.memory | Widget test; production NOT VERIFIED |
| File upload | Izin/dokumen | Production NOT VERIFIED |
| FCM | Registration dan penerimaan | Production NOT VERIFIED |

## 2. P2 Aktivasi Akademik

Target: tahun ajaran 2026/2027, semester Ganjil.

Prasyarat:
- Tahun ajaran 2026/2027 ada.
- Semester Ganjil untuk tahun ajaran tersebut ada.
- Superadmin aktif.

Pemeriksaan read-only sebelum aktivasi:

```sql
SELECT idtahunajaran, nama, aktif FROM tahunajaran ORDER BY idtahunajaran;
SELECT idsemester, tahunajaran_idtahunajaran, nama, aktif FROM semester ORDER BY idsemester;
SELECT COUNT(*) FROM tahunajaran WHERE aktif = 1;
SELECT COUNT(*) FROM semester WHERE aktif = 1;
```

Kriteria:
- Tidak lebih dari satu tahun ajaran aktif.
- Tidak lebih dari satu semester aktif.
- Semester aktif harus milik tahun ajaran aktif.

Aktivasi dilakukan melalui UI/`KonteksAkademikService::aktifkanSemester()` setelah approval pemilik. Jangan mengubah tabel langsung.

Setelah aktivasi:
- Verifikasi dashboard menampilkan 2026/2027 Ganjil.
- Verifikasi kelas, siswa, guru, wali, jadwal, absensi, nilai, dan rapor memakai konteks tersebut.
- Jika data belum lengkap, jangan membuat data contoh di produksi.

## 3. P3 Backup Policy

Kondisi yang dilaporkan:
- Backup database dan shared storage sudah dibuat dan diverifikasi.
- Direktori `/var/backups/siakad` permission 700.
- File opsi backup `/home/deployer/.siakad-backup.cnf`.

Rekomendasi kebijakan:
- Backup database sebelum setiap deployment/migration.
- Backup harian otomatis.
- Backup shared storage harian atau sebelum file migration.
- Retensi minimum: 7 harian, 4 mingguan, 3 bulanan.
- Simpan salinan offsite terenkripsi.
- RPO target: 24 jam; RTO target: 2 jam.
- Verifikasi checksum setiap backup.
- Restore drill bulanan pada database terpisah.
- Pantau disk backup dan usia backup terakhir.

Jangan menghapus backup lama tanpa approval.

## 4. P4 Monitoring Minimum

### Service

```bash
systemctl is-active nginx php8.3-fpm mysql ssh siakad-queue
systemctl status --no-pager -n 20 siakad-queue
journalctl -u siakad-queue --since "1 hour ago" --no-pager | tail -n 100
```

### Queue

```bash
php artisan queue:failed
php artisan queue:monitor database:default,database:fcm_push --max=100
```

Threshold:
- Failed jobs > 0: tangani.
- Pending jobs > 100 selama lebih dari 15 menit: periksa worker.

### Resource

```bash
free -h
df -h
uptime
```

Threshold:
- Disk > 80%: warning; > 90%: tindakan.
- Swap usage tinggi terus-menerus: kurangi worker atau tambah RAM.
- Load > 2 pada 1 vCPU: periksa proses.

### HTTP dan Log

- Pantau Nginx 5xx.
- Pantau `storage/logs/laravel.log`.
- Pastikan log tidak memuat token, password, atau data pribadi.

## 5. Incident Runbook

### Worker mati

```bash
systemctl status siakad-queue
journalctl -u siakad-queue -n 100 --no-pager
sudo systemctl restart siakad-queue   # setelah approval
```

### Job gagal

```bash
php artisan queue:failed
php artisan queue:retry <id>          # setelah penyebab diketahui
```

Jangan retry massal tanpa analisis.

### Queue menumpuk

1. Pastikan worker aktif.
2. Cek `jobs` count.
3. Cek log worker.
4. Jangan menambah worker sebelum memeriksa RAM dan MySQL.

### HTTP 500

1. Cek Nginx error log.
2. Cek Laravel log.
3. Cek disk, permission, database.
4. Jangan aktifkan `APP_DEBUG` di produksi.

### Disk hampir penuh

1. Identifikasi direktori besar tanpa menghapus data.
2. Rotasi log setelah approval.
3. Jangan hapus backup/release sebelum approval.

### Database tidak tersedia

1. Cek service MySQL.
2. Cek koneksi aplikasi tanpa menampilkan credential.
3. Jangan restore database tanpa approval.

### Backup gagal

1. Cek file opsi backup dan permission.
2. Cek disk dan log cron.
3. Buat backup manual setelah approval.
4. Jangan menghapus backup lama.

## 6. P5 Role-Based UAT Matrix

| Role | Skenario wajib | Hasil |
|---|---|---|
| Superadmin | Kelola admin, konteks akademik, menu, monitoring | NOT VERIFIED |
| Admin | Siswa, guru, kelas, mapel, TA/semester, pengumuman, tagihan | NOT VERIFIED |
| Guru | Dashboard, kelas, absensi, nilai, pengumuman, notifikasi | NOT VERIFIED |
| Siswa | Dashboard, jadwal, absensi, nilai, rapor, izin, pembayaran | NOT VERIFIED |
| Wali | Relasi anak, akademik, absensi, nilai, rapor, izin, keuangan | NOT VERIFIED |

Setiap role diuji untuk:
- happy path;
- validation error;
- authorization error;
- empty state;
- network failure;
- duplicate submission;
- retry;
- notifikasi;
- navigasi mobile.

## 7. Go-Live Checklist

### Ready
- Seluruh role UAT lulus.
- Tidak ada defect Critical/High.
- Tahun ajaran/semester aktif benar.
- Queue worker dan scheduler sehat.
- Backup dan restore drill berhasil.
- HTTPS dan cookie secure aktif.
- Smoke test production lulus.

### Ready with limitations
- Defect hanya Low/Medium dengan workaround.
- Semua blocker operasional memiliki rencana mitigasi.

### Not ready
- Ada kebocoran data, kehilangan data, error pembayaran, akses lintas siswa, atau modul inti gagal.
- Backup tidak dapat direstore.
- Queue/scheduler tidak berjalan.
- Konteks akademik belum valid.

## 8. Catatan Eksekusi

Dokumen ini belum membuktikan production PASS. Semua baris `NOT VERIFIED` harus dijalankan oleh operator pada production setelah approval.
