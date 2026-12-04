<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Requests\Api\V1\AbsensiFilterRequest;
use App\Http\Requests\Api\V1\AbsensiPeriodeRequest;
use App\Http\Requests\Api\V1\JadwalIndexRequest;
use App\Http\Requests\Api\V1\NilaiIndexRequest;
use App\Http\Resources\Api\V1\AbsensiHarianResource;
use App\Http\Resources\Api\V1\AbsensiPerjamResource;
use App\Http\Resources\Api\V1\BerandaResource;
use App\Http\Resources\Api\V1\JadwalResource;
use App\Http\Resources\Api\V1\NilaiKelompokResource;
use App\Http\Resources\Api\V1\RaporDetailResource;
use App\Http\Resources\Api\V1\RaporResource;
use App\Services\BerandaSiswaService;
use App\Services\JadwalSiswaService;
use App\Services\KonteksAkademikService;
use App\Services\RaporSiswaService;
use App\Services\RekapAbsensiService;
use App\Support\ApiResponse;
use App\Support\Hari;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/**
 * API akademik READ-ONLY untuk role siswa.
 * Identitas siswa selalu dari user yang terautentikasi; tidak ada parameter siswa.
 */
class SiswaController extends \App\Http\Controllers\Controller
{
    private function pastikanSiswa(Request $request)
    {
        try {
            return RaporSiswaService::pastikanSiswa($request->user());
        } catch (DomainException $e) {
            return null;
        }
    }

    // ----------------------------------------------------------------- A. Beranda

    public function profil(Request $request): JsonResponse
    {
        $siswa = $this->pastikanSiswa($request);
        if (! $siswa) {
            return ApiResponse::fail('Akun ini belum terhubung ke data siswa. Hubungi administrator.', 403, [], 'SISWA_NOT_LINKED');
        }

        $konteks = KonteksAkademikService::ambil();
        $kelasList = app(JadwalSiswaService::class)->kelasAktif($siswa->idsiswa, $konteks);

        // Foto profil: hanya bila kolom terisi DAN file ada di disk public (selaras halaman profil Laravel).
        $fotoUrl = null;
        if ($siswa->foto && Storage::disk('public')->exists($siswa->foto)) {
            $fotoUrl = Storage::disk('public')->url($siswa->foto);
        }

        return ApiResponse::ok([
            // A. Identitas
            'id' => $siswa->idsiswa,
            'nisn' => $siswa->nisn,
            'nis' => $siswa->nis,
            'nama' => $siswa->nama,
            'foto_url' => $fotoUrl,
            // NIK ditampilkan tersamarkan (hanya 4 digit terakhir), selaras halaman profil Laravel.
            'nik' => $this->nikTersamarkan($siswa->nik),
            // B. Informasi pribadi
            'jenis_kelamin' => $siswa->jenis_kelamin,
            'tempat_lahir' => $siswa->tempat_lahir ?: null,
            'tanggal_lahir' => $siswa->tanggal_lahir?->toDateString(),
            'agama' => $siswa->agama ?: null,
            'tahun_masuk' => $siswa->tahun_masuk,
            'asal_sekolah' => $siswa->asal_sekolah ?: null,
            'status' => $siswa->status,
            // C. Kontak siswa
            'alamat' => $siswa->alamat ?: null,
            'telepon_siswa' => $siswa->telepon_siswa ?: null,
            'email' => $siswa->email ?: null,
            // D. Orang tua / wali
            'nama_ayah' => $siswa->nama_ayah ?: null,
            'telepon_ayah' => $siswa->telepon_ayah ?: null,
            'nama_ibu' => $siswa->nama_ibu ?: null,
            'telepon_ibu' => $siswa->telepon_ibu ?: null,
            'nama_wali' => $siswa->nama_wali ?: null,
            'telepon_wali' => $siswa->telepon_wali ?: null,
            'telepon_ortu' => $siswa->telepon_ortu ?: null,
            // E. Kelas aktif (penempatan aktif tahun ajaran aktif; sumber JadwalSiswaService)
            'kelas' => $kelasList->map(fn ($k) => [
                'id' => $k->idkelas,
                'nama' => $k->nama,
                'tingkat' => $k->tingkat,
                'jenis' => $k->jenis,
                'rombel' => $k->rombel,
                'jurusan' => $k->jurusan ? [
                    'id' => $k->jurusan->idjurusan,
                    'nama' => $k->jurusan->nama,
                ] : null,
                'wali' => $k->wali ? [
                    'id' => $k->wali->idguru,
                    'nama' => $k->wali->nama,
                ] : null,
            ])->values(),
            // F. Konteks akademik aktif (selaras halaman profil Laravel)
            'konteks' => [
                'valid' => $konteks->valid(),
                'peringatan' => $konteks->pesanPeringatan(),
                'tahun_ajaran' => $konteks->tahunAjaran ? [
                    'id' => $konteks->tahunAjaran->idtahunajaran,
                    'nama' => $konteks->tahunAjaran->nama,
                ] : null,
                'semester' => $konteks->semester ? [
                    'id' => $konteks->semester->idsemester,
                    'nama' => $konteks->semester->nama,
                ] : null,
            ],
            // G. Informasi akun (tanpa password/token/credential)
            'akun' => [
                'username' => $request->user()->username ?: '-',
                'wajib_ganti_password' => (bool) $request->user()->wajib_ganti_password,
            ],
        ], 'Berhasil');
    }

    /** NIK tersamarkan: hanya 4 digit terakhir (selaras halaman profil Laravel). */
    private function nikTersamarkan(?string $nik): ?string
    {
        $nik = trim((string) $nik);
        if ($nik === '') {
            return null;
        }

        return '***-****-****-'.mb_substr($nik, -4);
    }

    public function beranda(Request $request): JsonResponse
    {
        $siswa = $this->pastikanSiswa($request);
        if (! $siswa) {
            return ApiResponse::fail('Akun ini belum terhubung ke data siswa. Hubungi administrator.', 403, [], 'SISWA_NOT_LINKED');
        }

        return ApiResponse::ok(new BerandaResource(BerandaSiswaService::beranda($request->user())), 'Berhasil');
    }

    // ----------------------------------------------------------------- B. Jadwal

    public function jadwal(JadwalIndexRequest $request): JsonResponse
    {
        return $this->buildJadwal($request, $request->user(), $request->input('tanggal'));
    }

    public function jadwalHariIni(Request $request): JsonResponse
    {
        return $this->buildJadwal($request, $request->user(), now()->format('Y-m-d'));
    }

    private function buildJadwal(Request $request, \App\Models\User $user, ?string $tanggal): JsonResponse
    {
        $siswa = $this->pastikanSiswa($request);
        if (! $siswa) {
            return ApiResponse::fail('Akun ini belum terhubung ke data siswa. Hubungi administrator.', 403, [], 'SISWA_NOT_LINKED');
        }

        $konteks = KonteksAkademikService::ambil();
        $jadwalSiswa = app(JadwalSiswaService::class);

        $kelasList = $jadwalSiswa->kelasAktif($siswa->idsiswa, $konteks);
        $kelasIds = $kelasList->pluck('idkelas')->all();

        $hari = null;
        if ($tanggal !== null && $tanggal !== '') {
            $hari = (int) \Carbon\Carbon::parse($tanggal)->dayOfWeekIso;
        } elseif ($request->input('hari')) {
            // tanggal > hari (tanggal menang bila keduanya diisi)
            $hari = (int) $request->input('hari');
        }

        $items = $jadwalSiswa->urutkan($jadwalSiswa->jadwal($konteks, $kelasIds, $hari));

        return ApiResponse::ok([
            'tanggal' => $tanggal ?: null,
            'hari' => $hari,
            'nama_hari' => $hari !== null ? Hari::nama($hari) : null,
            'konteks' => $this->konteksPayload($konteks),
            'jadwal' => JadwalResource::collection($items),
        ], 'Berhasil');
    }

    // -------------------------------------------------------------- C/D. Absensi

    public function absensiHarian(AbsensiFilterRequest $request): JsonResponse
    {
        $siswa = $this->pastikanSiswa($request);
        if (! $siswa) {
            return ApiResponse::fail('Akun ini belum terhubung ke data siswa. Hubungi administrator.', 403, [], 'SISWA_NOT_LINKED');
        }

        $konteks = KonteksAkademikService::ambil();
        $rekap = app(RekapAbsensiService::class);

        $dari = $request->input('dari');
        $sampai = $request->input('sampai');
        $status = $request->input('status');

        // Rekap semester aktif: selalu tanpa filter (sesuai portal).
        $rekapSemester = $rekap->ringkasan($rekap->queryHarian($siswa->idsiswa, $konteks, true), 'absensi_harian.status');

        $base = $rekap->queryHarian($siswa->idsiswa, $konteks, false, $dari, $sampai, $status);
        $ringkasan = $rekap->ringkasan($base, 'absensi_harian.status');

        $paginator = (clone $base)
            ->with(['kelas:idkelas,nama'])
            ->orderByDesc('absensi_harian.tanggal')
            ->orderByDesc('absensi_harian.idabsensi_harian')
            ->paginate((int) $request->input('per_page', 15), ['*'], 'page', (int) $request->input('page', 1));

        return ApiResponse::ok([
            'konteks' => $this->konteksPayload($konteks),
            'rekap_semester' => $this->ringkasanPayload($rekapSemester, $rekap),
            'ringkasan' => $this->ringkasanPayload($ringkasan, $rekap),
            'filter' => ['dari' => $dari, 'sampai' => $sampai, 'status' => $status],
            'items' => AbsensiHarianResource::collection($paginator->getCollection()),
        ], 'Berhasil', 200, $this->paginationMeta($paginator));
    }

    public function absensiPeriode(AbsensiPeriodeRequest $request): JsonResponse
    {
        $siswa = $this->pastikanSiswa($request);
        if (! $siswa) {
            return ApiResponse::fail('Akun ini belum terhubung ke data siswa. Hubungi administrator.', 403, [], 'SISWA_NOT_LINKED');
        }

        $konteks = KonteksAkademikService::ambil();
        $rekap = app(RekapAbsensiService::class);

        $dari = (string) $request->input('dari');
        $sampai = (string) $request->input('sampai');
        $status = $request->input('status');

        $base = $rekap->queryHarian($siswa->idsiswa, $konteks, false, $dari, $sampai, $status);
        $ringkasan = $rekap->ringkasan($base, 'absensi_harian.status');

        $paginator = (clone $base)
            ->with(['kelas:idkelas,nama'])
            ->orderByDesc('absensi_harian.tanggal')
            ->orderByDesc('absensi_harian.idabsensi_harian')
            ->paginate((int) $request->input('per_page', 15), ['*'], 'page', (int) $request->input('page', 1));

        return ApiResponse::ok([
            'periode' => ['dari' => $dari, 'sampai' => $sampai],
            'ringkasan' => $this->ringkasanPayload($ringkasan, $rekap),
            'filter' => ['dari' => $dari, 'sampai' => $sampai, 'status' => $status],
            'items' => AbsensiHarianResource::collection($paginator->getCollection()),
        ], 'Berhasil', 200, $this->paginationMeta($paginator));
    }

    public function absensiPerjam(AbsensiFilterRequest $request): JsonResponse
    {
        $siswa = $this->pastikanSiswa($request);
        if (! $siswa) {
            return ApiResponse::fail('Akun ini belum terhubung ke data siswa. Hubungi administrator.', 403, [], 'SISWA_NOT_LINKED');
        }

        $rekap = app(RekapAbsensiService::class);

        $dari = $request->input('dari');
        $sampai = $request->input('sampai');
        $status = $request->input('status');

        // Rekap per jam: riwayat lengkap (kanonis jadwal_pertemuan), tanpa filter konteks TA/semester.
        $rekapTotal = $rekap->ringkasan($rekap->queryPerJam($siswa->idsiswa), 'absensi_perjam.status');

        $base = $rekap->queryPerJam($siswa->idsiswa, $dari, $sampai, $status);
        $ringkasan = $rekap->ringkasan($base, 'absensi_perjam.status');

        $paginator = (clone $base)
            ->select(
                'absensi_perjam.*',
                'jp.tanggal',
                'jp.hari',
                'jp.jam_ke',
                'jp.waktu_mulai',
                'jp.waktu_selesai',
                'jp.status as pertemuan_status',
                'k.nama as kelas_nama',
                'm.nama as mapel_nama',
                'g.nama as guru_nama'
            )
            ->orderByDesc('jp.tanggal')
            ->orderByDesc('jp.jam_ke')
            ->paginate((int) $request->input('per_page', 15), ['*'], 'page', (int) $request->input('page', 1));

        return ApiResponse::ok([
            'rekap' => $this->ringkasanPayload($ringkasan, $rekap),
            'rekap_total' => $this->ringkasanPayload($rekapTotal, $rekap),
            'filter' => ['dari' => $dari, 'sampai' => $sampai, 'status' => $status],
            'items' => AbsensiPerjamResource::collection($paginator->getCollection()),
        ], 'Berhasil', 200, $this->paginationMeta($paginator));
    }

    // ------------------------------------------------------------------ E. Nilai

    public function nilai(NilaiIndexRequest $request): JsonResponse
    {
        $siswa = $this->pastikanSiswa($request);
        if (! $siswa) {
            return ApiResponse::fail('Akun ini belum terhubung ke data siswa. Hubungi administrator.', 403, [], 'SISWA_NOT_LINKED');
        }

        $semesterId = (int) $request->input('semester_id') ?: null;
        $kelasId = (int) $request->input('kelas_id') ?: null;

        $kelomok = RaporSiswaService::nilaiFinal($request->user(), $semesterId, $kelasId);

        if (($semesterId !== null || $kelasId !== null) && $kelomok->isEmpty()) {
            return ApiResponse::fail('Nilai untuk filter tersebut tidak tersedia.', 404, [], 'NILAI_NOT_FOUND');
        }

        return ApiResponse::ok([
            'rapor' => NilaiKelompokResource::collection($kelomok),
        ], 'Berhasil');
    }

    // ---------------------------------------------------------- F & G. Rapor

    public function rapor(Request $request): JsonResponse
    {
        $siswa = $this->pastikanSiswa($request);
        if (! $siswa) {
            return ApiResponse::fail('Akun ini belum terhubung ke data siswa. Hubungi administrator.', 403, [], 'SISWA_NOT_LINKED');
        }

        try {
            $daftar = RaporSiswaService::daftarRapor($request->user());
        } catch (DomainException $e) {
            return ApiResponse::fail('Akun ini belum terhubung ke data siswa. Hubungi administrator.', 403, [], 'SISWA_NOT_LINKED');
        }

        return ApiResponse::ok([
            'rapor' => RaporResource::collection($daftar),
        ], 'Berhasil');
    }

    public function raporDetail(Request $request, int $semesterId, int $kelasId): JsonResponse
    {
        $siswa = $this->pastikanSiswa($request);
        if (! $siswa) {
            return ApiResponse::fail('Akun ini belum terhubung ke data siswa. Hubungi administrator.', 403, [], 'SISWA_NOT_LINKED');
        }

        try {
            $detail = RaporSiswaService::detail($request->user(), $semesterId, $kelasId);
        } catch (DomainException $e) {
            return ApiResponse::fail('Rapor ini tidak tersedia.', 404, [], 'RAPOR_NOT_FOUND');
        }

        return ApiResponse::ok(new RaporDetailResource($detail), 'Berhasil');
    }

    // ----------------------------------------------------------------- Helpers

    private function konteksPayload($konteks): array
    {
        return [
            'valid' => $konteks->valid(),
            'tahun_ajaran' => $konteks->tahunAjaran ? ['id' => $konteks->tahunAjaran->idtahunajaran, 'nama' => $konteks->tahunAjaran->nama] : null,
            'semester' => $konteks->semester ? ['id' => $konteks->semester->idsemester, 'nama' => $konteks->semester->nama] : null,
        ];
    }

    private function ringkasanPayload(array $ringkasan, RekapAbsensiService $rekap): array
    {
        return [
            'total' => (int) $ringkasan['total'],
            'hadir' => (int) $ringkasan['hadir'],
            'sakit' => (int) $ringkasan['sakit'],
            'izin' => (int) $ringkasan['izin'],
            'alpha' => (int) $ringkasan['alpha'],
            'persen_hadir' => $rekap->persen((int) $ringkasan['hadir'], (int) $ringkasan['total']),
        ];
    }

    private function paginationMeta($paginator): array
    {
        return [
            'current_page' => $paginator->currentPage(),
            'per_page' => $paginator->perPage(),
            'last_page' => $paginator->lastPage(),
            'total' => $paginator->total(),
            'from' => $paginator->firstItem(),
            'to' => $paginator->lastItem(),
        ];
    }
}
