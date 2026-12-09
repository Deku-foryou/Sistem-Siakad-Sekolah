# Menjalankan Test dengan Aman

Seluruh PHPUnit suite memakai database test terpisah. `phpunit.xml` menetapkan
`DB_CONNECTION=testing` dan `DB_TEST_DATABASE=siakad_docs_test`; koneksi
`testing` tidak memiliki fallback ke database aplikasi. `DocsTestCase` juga
menolak berjalan bila database test kosong atau sama dengan database aktif.
Storage file di-fake dan setiap test dibungkus transaksi yang di-rollback.

## Persiapan sekali per environment

1. Buat database test khusus (contoh: `siakad_docs_test`) dengan user database
   yang sama seperti aplikasi. Jangan arahkan ke database production, staging,
   atau development yang sedang dipakai.
2. Jalankan migration proyek pada koneksi `testing`:

```powershell
$env:DB_TEST_DATABASE='siakad_docs_test'
php artisan migrate --database=testing --force
```

`phpunit.xml` sudah menetapkan koneksi dan nama database test untuk seluruh
suite. Ubah nilai itu hanya bila environment memakai database test berbeda.

## Menjalankan test

```powershell
php artisan test tests/Feature/Docs tests/Unit/Docs
```

Atau seluruh suite:

```powershell
php artisan test
```

## Catatan

- `DB_TEST_DATABASE` tidak memiliki fallback ke database aplikasi.
- Jangan memakai `migrate:fresh`, `migrate:reset`, `db:wipe`, atau seeder.
- File PDF, foto siswa, dan disk terkait memakai `Storage::fake`, bukan storage nyata.
