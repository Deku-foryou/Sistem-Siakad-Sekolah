<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Requests\Api\V1\KelasAbsensiRequest;
use App\Http\Requests\Api\V1\KelasSiswaIndexRequest;
use App\Http\Resources\Api\V1\KelasTemanSekelasResource;
use App\Models\Siswa;
use App\Services\KelasSiswaService;
use App\Services\KonteksAkademikService;
use App\Services\RaporSiswaService;
use App\Support\ApiResponse;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * API KELAS SISWA (read-only) — role siswa only.
 *
 * Prinsip:
 * - Identitas siswa selalu dari authenticated user; TIDAK ada parameter
 *   siswa_id dari client. Kelas diambil dari rombel aktif siswa sendiri.
 * - Kelas {kelas} di-path WAJIB salah satu rombel aktif milik siswa pada
 *   konteks akademik aktif (tahun ajaran aktif + semester aktif + kelassiswa
 *   status aktif). Selain itu 404. Anti-IDOR.
 * - Teman sekelas hanya anggota aktif rombel sama; field aman saja.
 * - Rekap absensi kelas = AGREGAT; tidak ada status absensi individual
 *   teman sekelas. Kebijakan backend tidak membuka detail itu ke siswa.
 */
class SiswaKelasController extends \App\Http\Controllers\Controller
{
    public function __construct(private readonly KelasSiswaService $service) {}

    /** GET /api/v1/siswa/kelas */
    public function index(Request $request): JsonResponse
    {
        $siswa = $this->pastikanSiswa($request);
        if (! $siswa) {
            return $this->gagalSiswa();
        }

        $konteks = KonteksAkademikService::ambil();
        $kelasList = $this->service->kelasAktif($siswa->idsiswa, $konteks);

        // Siswa belum terdaftar pada kelas aktif -> empty (bukan error).
        if ($kelasList->isEmpty()) {
            return ApiResponse::ok([
                'konteks' => $this->service->konteksPayload($konteks),
                'kelas' => [],
                'terdaftar' => false,
            ], 'Berhasil');
        }

        $payload = $kelasList
            ->map(fn ($kelas) => $this->service->infoKelas($kelas, $konteks))
            ->values();

        return ApiResponse::ok([
            'konteks' => $this->service->konteksPayload($konteks),
            'kelas' => $payload,
            'terdaftar' => true,
        ], 'Berhasil');
    }

    /** GET /api/v1/siswa/kelas/{kelas} */
    public function show(Request $request, int $kelas): JsonResponse
    {
        $siswa = $this->pastikanSiswa($request);
        if (! $siswa) {
            return $this->gagalSiswa();
        }

        $konteks = KonteksAkademikService::ambil();

        try {
            $kelasModel = $this->service->kelasBerwenang($siswa->idsiswa, $konteks, $kelas);
        } catch (NotFoundHttpException) {
            return ApiResponse::fail('Kelas tidak ditemukan.', 404, [], 'KELAS_NOT_FOUND');
        }

        return ApiResponse::ok([
            'konteks' => $this->service->konteksPayload($konteks),
            'kelas' => $this->service->infoKelas($kelasModel, $konteks),
        ], 'Berhasil');
    }

    /** GET /api/v1/siswa/kelas/{kelas}/siswa */
    public function siswa(KelasSiswaIndexRequest $request, int $kelas): JsonResponse
    {
        $siswa = $this->pastikanSiswa($request);
        if (! $siswa) {
            return $this->gagalSiswa();
        }

        $konteks = KonteksAkademikService::ambil();

        try {
            $kelasModel = $this->service->kelasBerwenang($siswa->idsiswa, $konteks, $kelas);
        } catch (NotFoundHttpException) {
            return ApiResponse::fail('Kelas tidak ditemukan.', 404, [], 'KELAS_NOT_FOUND');
        }

        $perPage = (int) $request->input('per_page', 15);
        $page = (int) $request->input('page', 1);
        $q = $request->input('q');

        $paginator = $this->service->daftarTemanSekelas(
            $kelasModel,
            is_string($q) ? $q : null,
            $perPage > 0 ? $perPage : 15,
            $page > 0 ? $page : 1,
        );

        $items = KelasTemanSekelasResource::collection($paginator->getCollection())->resolve();

        return ApiResponse::ok([
            'kelas' => ['id' => (int) $kelasModel->idkelas, 'nama' => $kelasModel->nama],
            'jumlah' => (int) $paginator->total(),
            'items' => $items,
        ], 'Berhasil', 200, $this->paginationMeta($paginator));
    }

    /** GET /api/v1/siswa/kelas/{kelas}/absensi */
    public function absensi(KelasAbsensiRequest $request, int $kelas): JsonResponse
    {
        $siswa = $this->pastikanSiswa($request);
        if (! $siswa) {
            return $this->gagalSiswa();
        }

        $konteks = KonteksAkademikService::ambil();

        try {
            $kelasModel = $this->service->kelasBerwenang($siswa->idsiswa, $konteks, $kelas);
        } catch (NotFoundHttpException) {
            return ApiResponse::fail('Kelas tidak ditemukan.', 404, [], 'KELAS_NOT_FOUND');
        }

        $anggotaIds = $this->service->idAnggotaAktif($kelasModel);

        $tanggal = $request->input('tanggal');
        $dari = $request->input('dari');
        $sampai = $request->input('sampai');

        $ringkasan = $this->service->absensiKelas(
            $kelasModel,
            $konteks,
            $anggotaIds,
            is_string($tanggal) ? $tanggal : null,
            is_string($dari) ? $dari : null,
            is_string($sampai) ? $sampai : null,
        );

        return ApiResponse::ok([
            'kelas' => ['id' => (int) $kelasModel->idkelas, 'nama' => $kelasModel->nama],
            'ringkasan' => $ringkasan,
        ], 'Berhasil');
    }

    /** GET /api/v1/siswa/kelas/{kelas}/absensi/riwayat */
    public function absensiRiwayat(KelasAbsensiRequest $request, int $kelas): JsonResponse
    {
        $siswa = $this->pastikanSiswa($request);
        if (! $siswa) {
            return $this->gagalSiswa();
        }

        $konteks = KonteksAkademikService::ambil();

        try {
            $kelasModel = $this->service->kelasBerwenang($siswa->idsiswa, $konteks, $kelas);
        } catch (NotFoundHttpException) {
            return ApiResponse::fail('Kelas tidak ditemukan.', 404, [], 'KELAS_NOT_FOUND');
        }

        $anggotaIds = $this->service->idAnggotaAktif($kelasModel);

        $dari = $request->input('dari');
        $sampai = $request->input('sampai');

        // `tanggal` tidak dipakai di riwayat; gunakan dari/sampai. Bila hanya
        // `tanggal` diisi, perlakukan sebagai rentang satu hari.
        if ($request->input('tanggal')) {
            $dari = $dari ?: $request->input('tanggal');
            $sampai = $sampai ?: $request->input('tanggal');
        }

        $riwayat = $this->service->riwayatAbsensiKelas(
            $kelasModel,
            $konteks,
            $anggotaIds,
            is_string($dari) ? $dari : null,
            is_string($sampai) ? $sampai : null,
        );

        return ApiResponse::ok([
            'kelas' => ['id' => (int) $kelasModel->idkelas, 'nama' => $kelasModel->nama],
            'dari' => $dari,
            'sampai' => $sampai,
            'riwayat' => $riwayat,
        ], 'Berhasil');
    }

    // ----------------------------------------------------------------- Helpers

    private function pastikanSiswa(Request $request): ?Siswa
    {
        try {
            return RaporSiswaService::pastikanSiswa($request->user());
        } catch (DomainException) {
            return null;
        }
    }

    private function gagalSiswa(): JsonResponse
    {
        return ApiResponse::fail('Akun ini belum terhubung ke data siswa. Hubungi administrator.', 403, [], 'SISWA_NOT_LINKED');
    }

    /** @return array<string, int|null> */
    private function paginationMeta(\Illuminate\Contracts\Pagination\LengthAwarePaginator $paginator): array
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
