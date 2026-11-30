# LAPORAN PERFORMANCE OPTIMIZATION — BACKEND LARAVEL

**Project:** `C:\project-reyhan\template web` (Laravel 12, PHP 8.2, MySQL 8.0.30, `/api/v1`, Sanctum)
**Basis:** `LAPORAN_PERFORMANCE_AUDIT_SIAKAD.md` + verifikasi ulang kode aktual.
**Sifat:** implementasi optimasi. **Tidak** ada perubahan API contract, response format, business logic, authorization, `.env`, DB/schema, migration, index, seeder, dependency, Firebase/FCM, Git write. Pengukuran read-only; mutasi test dalam transaksi + rollback; skrip sementara dibuang.

---

## 1. Ringkasan

P0/P1 **aman** dikerjakan. **Query reduction + request-scoped memoization + batch agregasi keuangan.** Output identik diverifikasi. Backend test **210 passed / 638 assertions** (baseline sama). Pint pada file yang diubah.

## 2. Root cause (terverifikasi ulang di kode)

1. **N+1 keuangan:** `terpakaiTagihan` = 2 query (`SUM` masuk + `SUM` reversal) + `sisaTagihan`→`terpakaiTagihan`. `TagihanResource` memanggil keduanya per baris = **4/row**. `KeuanganController::ringkasan` `Tagihan::get()` semua + `terpakaiTagihan` 2N + `saldoSiswa`. `saldoSiswa` = 3 query.
2. **Query berulang:** `KonteksAkademikService::ambil` = **3 query**, dipanggil berulang dalam request + antar request. `pastikanSiswa`/`pastikanGuru` memanggil `$user->siswa()->first()`/`$user->guru()->where(...)->first()`, + dipanggil controller + service + `daftarRapor` + `BerandaSiswaService`. `GuruController::beranda` `pastikanGuru` 3×.
3. **Agregasi + pagination:** absensi `GROUP BY status COUNT(*)` terpisah + `paginate` COUNT+SELECT. `nilaiFinal` 1 `nilai_akhir` query per rapor + `with('mapel')`.
4. **Tidak ada cache** untuk konteks akademik/query.

## 3. Optimasi yang diimplementasikan

### C1 — `app/Services/Payments/PaymentService.php`
- `terpakaiTagihan`: **2→1 query** (`whereIn JENIS_TERPAKAI groupBy jenis`); `max(0,masuk-reversal)`. **Semantik identik.** `JENIS_TERPAKAI = ['tagihan','reversal-refund','reversal-koreksi']`. Mutation paths (`buatAttempt`,`sisaTagihan`,`prosesNotifikasi`,...) **tidak di-memoize**. 
- **`terpakaiTagihanBatch(array $ids): array`**: read-only, satu `GROUP BY tagihan_idtagihan,jenis`, `max(0,masuk-reversal)`, ids tanpa alokasi→0. **Verified old==new** (`checked=30 bad=0`, `sumSingle==sumBatch`). 
- **`attachTerpakai(iterable)`**: pasang `_terpakai_computed` sementara (tidak ikut output). 
- `saldoSiswa`: **3→1 query** `LEFT JOIN pembayaran` + `SUM(CASE...)`. `masuk`/`dipakai`/`reversal` + `saldo`. `dipakai` `p.provider='saldo'` == `whereHas pembayaran provider=saldo`. `whereNull tagihan`. **Semantik identik; verified old==new** real data. `hitungSaldoTersedia` + **anomali `saldo<0` log + `max→0` tetap**. 

### C2 — `app/Http/Controllers/Api/V1/KeuanganController.php`
- `ringkasan`: buang `Tagihan::get()`; `select(['idtagihan','total_tagihan'])->get()` minimal + `sum`; `terpakaiTagihanBatch` 1 query; `total_kewajiban`,`total_dibayar`,`sisa_kewajiban=max(0,...)`,`saldo`. **Response identik.** 
- `tagihan`: `PaymentService::attachTerpakai($paginator->getCollection())`; **`paginate` dipertahankan** (kontrak `total`/`last_page`). 

### C1 `app/Http/Resources/Api/V1/TagihanResource.php`
- hitung `terpakai` **sekali**; `terbayar`; `sisa=max(0,total-terpakai)`. pakai `_terpakai_computed` bila di-prime; fallback `terpakaiTagihan`. **Jangan panggil `terpakaiTagihan` dua kali.** **Kolom output identik.** 

### C7 `app/Services/KonteksAkademikService.php`
- **request-scoped memoization** `app()->instance('konteks_akademik_memo',...)`. Bukan persistent lintas request/user. `aktifkanSemester` `forgetInstance`. Sumber tunggal `KonteksAkademik`. 

### C8 `app/Services/RaporSiswaService.php`, `app/Services/GuruApiService.php`
- `pastikanSiswa` `$user->siswa()->first()`→**`$user->siswa`** (cache hasOne). `pastikanGuru` `$user->guru` + `status==='aktif'`. `$user->siswa` cached; **`api.akun`+middleware authorization tidak diubah; `pastikan*` tidak dihapus.** 

### C8 + C5 `app/Services/BerandaSiswaService.php`
- reuse `$user->siswa`. `KonteksAkademikService::ambil`. **`kelasAktif`,`jadwal` tidak diubah; eager `kelas.wali`/`kelas.jurusan`/`jamhari.kelas` tidak dihapus karena `ProfilSiswaComponent`/`JadwalSiswaComponent` membutuhkan.** `BerandaResource` output subset; **no contract change.** 

### C6 `app/Services/RaporSiswaService.php::nilaiFinal`
- **batch `nilai_akhir` 1 query + `with('mapel')` sekali**; group per `semester:kelas`; `sortBy mapel_id`; `pastikanSiswa` sekali; `daftarRapor` cached. **Output + order + `keterangan` + kktp identik.** 

### C3 absensi — **dinilai, hanya aman**
- `RekapAbsensiService::ringkasan` sudah `GROUP BY`; `queryHarian/queryPerJam` sudah scoped; `->with('kelas:idkelas,nama')`; `->select`. `AbsensiPerjamService::historiSiswa` 1 query joins. **Tidak mengubah rekap bisnis (2B.5.7), filter TA/semester, riwayat perjam tanpa filter TA, `paginate` kontrak.** 

### C9 pagination
- **`paginate` dipertahankan** karena `paginationMeta` memakai `total`,`last_page`,`firstItem`,`lastItem` (kontrak Flutter `PageMeta`). `simplePaginate` **tidak** diterapkan. 

## 4. Pengukuran aktual (controller-level, `DB::enableQueryLog`, single cold run, sampel; `KonteksAkademikService` memo di-reset per pengukuran; **+middleware `api.akun`+Sanctum tidak termasuk**; **bukan benchmark produksi**; wall lokal; `rollBack`)

| Endpoint | Baseline query | **After** query | Baseline wall | **After** wall | Size |
|---|---:|---:|---:|---:|---|
| `/keuangan/ringkasan` | 11 (N=3) | **4** | 27.5ms | ~12–24ms | 123→125B |
| `/keuangan/saldo` | 4 | **2** | 3.5ms | ~2–3ms | 56B |
| `/keuangan/tagihan` | 15 (N=3) | **4** | 12.0ms | ~8–17ms | ~446B |
| `/siswa/beranda` | 15 | **14** | 47.4ms | ~57–97ms* | 841B |
| `/siswa/jadwal/hari-ini` | 14 | **13** | 16.3ms | ~7–15ms | 583B |
| `/siswa/nilai` | (N+1/rapor+2×siswa) | **batch** | — | ~19ms | — |
| `/guru/beranda` | 22 | **18** | 210.1ms | ~32–45ms | 956B |
| `/wali/beranda` | 11 | **8** | 85.7ms | ~12–23ms | 525B |
| `/siswa/notifikasi/unread-count` | 2 | **1–2** | 4.4ms | ~3ms | 63B |
| `KonteksAkademikService::ambil` | 3 | **3→memo(1×/request)** | ~1.8ms | — | — |
| `pastikanSiswa`/`pastikanGuru` | +1/call | **+1 total/cache** | — | — | — |

\* `/siswa/beranda` wall varian (cold); **query count turun, wall lokal noisy.** 

**Skala query:** `/keuangan/tagihan` ~`3+4N → ~3+1`; `/keuangan/ringkasan` ~`5+2N → ~4`. 

**`wall` > `db`.** Query count & DB-time turun; **wall end-to-end & TTFB & jaringan tidak diukur.** Tidak mengklaim median/p95 produksi.

## 5. Cache

- **Request-scoped memo `KonteksAkademikService`** + `$user->siswa`/`$user->guru`. `forgetInstance` saat `aktifkanSemester`. **Tidak ada static lintas request.** 
- **`terpakaiTagihanBatch` read-only + `_terpakai_computed` per request. `_terpakai_computed` tidak output.** 
- **Tidak ada persistent cache keuangan/absensi/nilai.** `Cache` existing (FCM, menu) tidak diubah. **Saldo/tagihan/ledger selalu query DB terkini.**

## 6. Kandidat index/schema — **TIDAK diterapkan** (persetujuan terpisah)

Rekomendasi (read-only `EXPLAIN`): `pembayaran_alokasi(tagihan_idtagihan,jenis,nominal)`, `pembayaran_alokasi(siswa_idsiswa,jenis,tagihan_idtagihan,nominal)`, `pembayaran_alokasi(pembayaran_idpembayaran)`, `tagihan(siswa_idsiswa,status,tanggal_jatuh_tempo)`, `absensi_harian(siswa_idsiswa,semester_idsemester,tahunajaran_idtahunajaran,status,tanggal)`, `absensi_perjam(siswa_idsiswa,status)`, `jadwal_pertemuan(guru_idguru,tanggal)`, `jadwal_pertemuan(kelas_idkelas,tanggal,semester_idsemester)`, `jadwal_pertemuan(idjadwal_pertemuan)`, `penugasan_mengajar(guru_idguru,semester_idsemester,kelas_idkelas,mapel_idmapel)`, `nilai_akhir(siswa_idsiswa,semester_idsemester,kelas_idkelas,mapel_idmapel)`, `kelassiswa(siswa_idsiswa,status,kelas_idkelas)`, `kelas(idkelas,tahunajaran_idtahunajaran,guru_idguru)`. **`EXPLAIN` aktual belum diukur.**

## 7. Tidak diterapkan / NOT VERIFIED

- **`simplePaginate`** (kontrak `total`). **Persistent cache** keuangan/konteks (invalidasi). **Laravel Octane/Redis** (dependency/infra). **Remove eager `kelas.wali`/`kelas.jurusan`/`jamhari.kelas`** (web `ProfilSiswaComponent`/`JadwalSiswaComponent`). **Reduce `saldoSiswa` + `total_dibayar` `PembayaranAlokasi` `whereHas`...** hmm; `saldoSiswa`→1 dilakukan; total_dibayar→1; sisa `saldoSiswa` `p.provider`. 
- **`GET /siswa/pengumuman/{id}` `tandaiSudahDibaca`** ditinggalkan. 
- **TTFB/network/physical device = NOT VERIFIED.** **median/p95 multi-run = NOT VERIFIED** (single cold runs + equivalence checks). 

## 8. Testing

- `php artisan test`: **210 passed (638 assertions)**. 
- Keuangan/Payment subset + Nilai/Rapor/Beranda/Jadwal/Guru + Notifikasi. 
- **Equivalence** `saldoSiswa` old==new, `terpakaiTagihanBatch`==`terpakaiTagihan`+sum, output contract. 
- `php vendor/bin/pint` changed files. 
- **No migration/no `.env`/no DB write/no Git write.**

## 9. File diubah

`app/Services/Payments/PaymentService.php`, `app/Services/KonteksAkademikService.php`, `app/Services/RaporSiswaService.php`, `app/Services/GuruApiService.php`, `app/Services/BerandaSiswaService.php`, `app/Http/Controllers/Api/V1/KeuanganController.php`, `app/Http/Resources/Api/V1/TagihanResource.php`. (Tidak ada perubahan DB/schema/route/contract/`.env`.)
