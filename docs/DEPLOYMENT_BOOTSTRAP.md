# Bootstrap Produksi SIAKAD

Panduan ini hanya memakai master data produksi. Jangan menjalankan
`DemoSiakadSeeder` atau seeder demo turunannya di server produksi.

## 1. Prasyarat

- `.env` produksi sudah dikonfigurasi di server (tidak pernah di-commit).
- Database sudah dibuat dan seluruh migration berhasil.
- `storage/` dan `bootstrap/cache/` dapat ditulis user PHP-FPM.

## 2. Master data dan menu

```bash
php artisan db:seed --class='Database\Seeders\ProductionSeeder'
```

`ProductionSeeder` hanya menjalankan paket/role dan menu aplikasi. Seeder ini
tidak membuat akun pengguna, siswa, guru, wali, transaksi, atau dokumentasi demo.

`DatabaseSeeder` juga mengarah ke `ProductionSeeder` bila `APP_ENV` bukan
`local` atau `testing`, tetapi perintah eksplisit di atas lebih mudah diaudit.

## 3. Akun superadmin pertama

```bash
php artisan siakad:buat-superadmin
```

Command interaktif ini:

- meminta nama, username, email, dan password tersembunyi;
- tidak menerima password lewat opsi CLI (menghindari shell history);
- tidak menampilkan atau mencatat password;
- memvalidasi password minimal 12 karakter, huruf besar/kecil, dan angka;
- membuat user `superadmin` aktif beserta akses menu standar.

Jangan membuat akun administrator melalui endpoint web publik.

## 4. Konfigurasi akademik awal

Setelah login sebagai superadmin, buat minimal satu tahun ajaran dan semester,
lalu aktifkan semester tersebut melalui UI aplikasi. Banyak modul membutuhkan
konteks semester aktif.

## 5. Dokumentasi PDF lama

Setelah storage bersama tersedia dan backup dibuat:

```bash
php artisan docs:migrate-files --dry-run
php artisan docs:migrate-files
```

Periksa laporan dry-run sebelum memindahkan file. File publik yang tidak
terdaftar di database tidak dihapus otomatis dan harus ditinjau manual.

## 6. Yang tidak boleh dijalankan di produksi

- `DatabaseSeeder` pada environment `local/testing` (membuat data demo).
- `DemoSiakadSeeder` atau `Demo*Seeder`.
- `migrate:fresh`, `migrate:reset`, `db:wipe`.
- Seeder ulang tanpa backup dan persetujuan.
