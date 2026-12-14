# CI/CD Deployment SIAKAD

Dokumen ini menjelaskan pipeline GitHub Actions dan deployment script yang tersedia di repository. Pipeline **belum aktif** sampai workflow di-commit/push, GitHub Secrets diisi, public key terpasang di VPS, dan environment `production` disetujui.

## 1. Alur pipeline

File: `.github/workflows/deploy-production.yml`

Trigger:
- push ke branch `main`;
- `workflow_dispatch` manual (job deploy hanya berjalan bila ref adalah `main`).

Job `test`:
1. Checkout.
2. Setup PHP 8.3 + ekstensi.
3. Membuat `APP_KEY` ephemeral untuk CI (bukan key production) dan
   mengekspornya melalui `$GITHUB_ENV`.
4. Menyiapkan dua database MySQL CI sebelum Composer: `siakad_ci_bootstrap`
   (dipakai bootstrap Artisan/`package:discover`, karena `routes/web.php`
   mengakses database) dan `siakad_docs_test` (database test terisolasi).
   Keduanya sengaja berbeda karena trait isolasi test menolak `DB_DATABASE`
   sama dengan `DB_TEST_DATABASE`.
5. Composer cache dan `composer install`.
6. `php artisan migrate --database=testing --force` pada database test CI.
7. `php artisan test`.
8. `composer install --no-dev --optimize-autoloader`.
9. Membuat artifact tar berisi source + vendor production.
10. Upload artifact.

Job `deploy`:
1. Memerlukan approval environment `production` bila protection rule diaktifkan.
2. Download artifact.
3. Menyiapkan SSH key sementara dengan permission 600.
4. Upload artifact dan `scripts/deploy-production.sh` ke `/tmp/siakad-<run-id>`.
5. Menjalankan deploy script di VPS.

Tidak ada migration, seeder, SQL write, restart service, atau perubahan konfigurasi server di pipeline.

## 2. Frontend assets

Audit repository:
- Tidak ada penggunaan `@vite` pada Blade.
- Tidak ada lockfile npm/yarn/pnpm.

Karena itu pipeline tidak menjalankan `npm install` atau build Vite. Aset publik yang sudah ada di `public/` ikut artifact. Jika kelak frontend memakai Vite, lockfile wajib ditambahkan terlebih dahulu dan step build harus ditambahkan setelah approval.

## 3. GitHub Secrets

Buat di:
`Settings → Secrets and variables → Actions → New repository secret`

Wajib:
- `PRODUCTION_HOST`
- `PRODUCTION_USER`
- `PRODUCTION_SSH_PRIVATE_KEY`
- `PRODUCTION_SSH_PORT`
- `PRODUCTION_DEPLOY_PATH`

Tambahan untuk memverifikasi host key:
- `PRODUCTION_SSH_KNOWN_HOSTS`

`PRODUCTION_SSH_KNOWN_HOSTS` adalah isi `known_hosts` yang sudah diverifikasi fingerprint-nya, bukan private key.

Jangan pernah menempelkan private key, password, atau token ke issue, chat, atau file repository.

Deployment key harus berupa key non-interaktif (tanpa passphrase prompt), karena runner CI tidak dapat memasukkan passphrase.

## 4. Persiapan SSH deployment key

Dijalankan operator, bukan agent:

```bash
ssh-keygen -t ed25519 -C "github-actions-siakad" -f ~/.ssh/siakad_deploy
```

Pasang **public key** di VPS:

```bash
# sebagai deployer
mkdir -p ~/.ssh
chmod 700 ~/.ssh
cat siakad_deploy.pub >> ~/.ssh/authorized_keys
chmod 600 ~/.ssh/authorized_keys
```

Isi `PRODUCTION_SSH_PRIVATE_KEY` dengan isi private key `siakad_deploy` melalui UI GitHub Secrets. Jangan menggunakan key personal.

Ambil known_hosts dari sumber tepercaya, verifikasi fingerprint server, lalu simpan isinya sebagai `PRODUCTION_SSH_KNOWN_HOSTS`:

```bash
ssh-keyscan -p <port> <host>
```

Jangan menerima host key tanpa verifikasi.

## 5. Environment production

Di GitHub:
`Settings → Environments → production`

Aktifkan:
- Required reviewers, jika approval manual diinginkan.
- Deployment branches: hanya `main`.

Workflow memakai:
```yaml
environment:
  name: production
  url: https://siakad.axademy.web.id
```

## 6. Deployment script

File: `scripts/deploy-production.sh`

Yang dilakukan:
- Validasi root, shared directory, `.env` (hanya keberadaan), dan shared storage.
- Validasi artifact gzip dan menolak `.env`, storage, path absolut, atau traversal.
- Membuat release directory unik; menolak release yang sudah ada.
- Extract artifact.
- Symlink `.env` dan `storage` ke shared.
- Membuat `public/storage` relatif ke `storage/app/public`; menolak bila sudah ada file/symlink.
- Menjalankan `migrate:status` read-only; berhenti jika ada migration pending.
- `config:clear`, `view:clear`, `config:cache`, `view:cache`.
- Tidak memakai `route:cache`.
- Memvalidasi `APP_ENV` production tanpa menampilkan secret.
- Menyimpan release sebelumnya.
- Atomic switch `current` melalui symlink sementara + `mv -Tf`.
- Health check HTTP 200 ke homepage.
- Rollback symlink bila switch atau health check gagal.
- Tidak menghapus release lama.

Batasan:
- Tidak me-restart PHP-FPM, Nginx, queue, atau systemd.
- Bila OPcache `validate_timestamps=0`, reload PHP-FPM yang disetujui mungkin diperlukan agar kode baru dipakai.
- `queue:restart` tetap tindakan manual terpisah setelah approval.

## 7. Health check

Health check memakai endpoint yang sudah ada:
`https://siakad.axademy.web.id/`

Kriteria sukses: HTTP 200. Tidak ada endpoint baru yang dibuat dan tidak ada informasi environment yang diekspos.

## 8. Migration manual

Pipeline **tidak** menjalankan migration. Bila release membutuhkan migration:

1. Pipeline berhenti sebelum aktivasi karena `migrate:status` mendeteksi pending.
2. Operator membuat backup.
3. Operator menjalankan `php artisan migrate --pretend`.
4. Setelah approval:
   ```bash
   php artisan migrate --force
   ```
5. Verifikasi schema.
6. Jalankan ulang deployment.

## 9. Cara melihat status

- GitHub: tab **Actions** → workflow **Deploy Production**.
- VPS:
  ```bash
  readlink -f /var/www/siakad/current
  ls -la /var/www/siakad/releases
  ```

## 10. Rollback

Otomatis:
- Deploy script mengembalikan `current` ke release sebelumnya bila aktivasi atau health check gagal.

Manual:
```bash
readlink -f /var/www/siakad/current
ln -s /var/www/siakad/releases/<release-sebelumnya> /var/www/siakad/.current.rollback
mv -Tf /var/www/siakad/.current.rollback /var/www/siakad/current
```
Jangan menghapus release yang gagal sebelum diperiksa.

## 11. Test failure

Jika `php artisan test` gagal:
- Deployment tidak berjalan karena job `deploy` bergantung pada `test`.
- Perbaiki test/kode di branch.
- Jangan mengurangi cakupan test untuk membuat pipeline hijau.

## 12. Deployment failure

1. Baca log job deploy.
2. Periksa apakah rollback otomatis berhasil.
3. Periksa `current` symlink.
4. Periksa release baru dan log Laravel tanpa menampilkan secret.
5. Jangan mengubah release lama.

## 13. Deployment manual fallback

Jika GitHub Actions bermasalah:

1. Siapkan artifact secara lokal/CI lain dengan exclude yang sama.
2. Upload artifact dan script:
   ```bash
   scp -P <port> -i <key> artifact.tar.gz scripts/deploy-production.sh deployer@<host>:/tmp/siakad-manual/
   ```
3. Jalankan:
   ```bash
   ssh -p <port> -i <key> deployer@<host> \
     "bash /tmp/siakad-manual/deploy-production.sh \
       --artifact /tmp/siakad-manual/artifact.tar.gz \
       --release-id <id-unik> \
       --root /var/www/siakad \
       --health-url https://siakad.axademy.web.id/"
   ```

## 14. Yang sudah diterapkan vs manual

Sudah diterapkan di repository:
- Workflow GitHub Actions.
- Deployment script dengan rollback.
- Dokumentasi pipeline.

Masih manual:
- Commit dan push workflow.
- Pembuatan serta pemasangan SSH deployment key.
- Pengisian GitHub Secrets.
- Konfigurasi environment `production`.
- Approval deployment pertama.
- Aktivasi GitHub Actions.
- Verifikasi deployment pertama dan smoke test.
