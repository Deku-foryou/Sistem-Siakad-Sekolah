# Menjalankan Test Dokumentasi dengan Aman

Test dokumentasi **wajib** memakai database test terpisah. `DocsTestCase`
menolak berjalan bila `DB_TEST_DATABASE` kosong atau sama dengan database aktif.
Storage file selalu di-fake dan setiap test dibungkus transaksi yang di-rollback.

## Persiapan sekali per environment

1. Buat database test khusus (contoh: `siakad_docs_test`) dengan user database
   yang sama seperti aplikasi. Jangan arahkan ke database production, staging,
   atau development yang sedang dipakai.
2. Jalankan migration proyek pada koneksi `testing`:

```powershell
$env:DB_TEST_DATABASE='siakad_docs_test'
php artisan migrate --database=testing --force
```

`phpunit.xml` sudah menetapkan `DB_TEST_DATABASE=siakad_docs_test` untuk test.
Ubah nilai itu hanya bila environment memakai nama database test yang berbeda.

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
- File PDF dan disk `dokumentasi` memakai `Storage::fake`, bukan storage nyata.
