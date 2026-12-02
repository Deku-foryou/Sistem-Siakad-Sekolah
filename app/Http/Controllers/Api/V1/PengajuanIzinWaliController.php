<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Requests\Api\V1\PengajuanIzinIndexRequest;
use App\Http\Requests\Api\V1\PengajuanIzinTolakRequest;
use App\Http\Resources\Api\V1\PengajuanIzinResource;
use App\Models\Kelas;
use App\Models\PengajuanIzin;
use App\Services\PengajuanIzinService;
use App\Support\ApiResponse;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * API PERSETUJUAN PENGAJUAN IZIN/SAKIT — wali kelas.
 * Hanya pengajuan dari kelas yang benar-benar menjadi tanggung jawab wali kelas
 * (kelas.guru_idguru == guru login). Validasi server-side. Siswa/guru biasa ditolak.
 * Persetujuan + sinkronisasi absensi harian atomic (service). Hanya menunggu→...
 */
class PengajuanIzinWaliController extends \App\Http\Controllers\Controller
{
    public function __construct(private readonly PengajuanIzinService $service) {}

    /** GET /api/v1/wali-kelas/pengajuan-izin */
    public function index(PengajuanIzinIndexRequest $request): JsonResponse
    {
        $guruId = $this->guruIdWali($request);
        if ($guruId === null) {
            return $this->gagalWali();
        }

        // kelas tanggung jawab wali kelas (server-side; tidak dari client)
        $kelasIds = Kelas::query()->where('guru_idguru', $guruId)->pluck('idkelas')->all();

        $query = PengajuanIzin::query()
            ->with(['kelas', 'siswa', 'lampiran', 'diperiksaOleh'])
            ->whereIn('kelas_idkelas', $kelasIds === [] ? [-1] : $kelasIds)
            ->orderByDesc('diajukan_pada')->orderByDesc('idpengajuanizin');

        if ($s = $request->input('status')) {
            $query->where('status', $s);
        }
        if ($d = $request->input('dari')) {
            $query->whereDate('tanggal_mulai', '>=', $d);
        }
        if ($sampai = $request->input('sampai')) {
            $query->whereDate('tanggal_selesai', '<=', $sampai);
        }

        $paginator = $query->paginate((int) $request->input('per_page', 15), ['*'], 'page', (int) $request->input('page', 1));

        return ApiResponse::ok(
            PengajuanIzinResource::collection($paginator->getCollection())->resolve(),
            'Berhasil',
            200,
            $this->paginationMeta($paginator),
        );
    }

    /** GET /api/v1/wali-kelas/pengajuan-izin/{id} */
    public function show(Request $request, int $id): JsonResponse
    {
        $p = $this->pengajuanBerwenang($request, $id);

        return ApiResponse::ok(new PengajuanIzinResource($p->load(['kelas', 'siswa', 'lampiran', 'riwayat', 'diperiksaOleh'])), 'Berhasil');
    }

    /** POST /api/v1/wali-kelas/pengajuan-izin/{id}/setujui */
    public function setujui(Request $request, int $id): JsonResponse
    {
        try {
            $p = $this->service->setujui($request->user(), $id, $request->input('catatan'));
        } catch (DomainException $e) {
            return ApiResponse::fail($e->getMessage(), 422, [], 'PENGAJUAN_INVALID');
        } catch (NotFoundHttpException $e) {
            return ApiResponse::fail('Pengajuan tidak ditemukan.', 404, [], 'NOT_FOUND');
        } catch (AccessDeniedHttpException $e) {
            return ApiResponse::fail($e->getMessage(), 403, [], 'FORBIDDEN');
        }

        return ApiResponse::ok(new PengajuanIzinResource($p), 'Pengajuan disetujui; absensi harian diperbarui.');
    }

    /** POST /api/v1/wali-kelas/pengajuan-izin/{id}/tolak */
    public function tolak(PengajuanIzinTolakRequest $request, int $id): JsonResponse
    {
        try {
            $p = $this->service->tolak($request->user(), $id, $request->input('alasan'));
        } catch (DomainException $e) {
            return ApiResponse::fail($e->getMessage(), 422, [], 'PENGAJUAN_INVALID');
        } catch (NotFoundHttpException $e) {
            return ApiResponse::fail('Pengajuan tidak ditemukan.', 404, [], 'NOT_FOUND');
        } catch (AccessDeniedHttpException $e) {
            return ApiResponse::fail($e->getMessage(), 403, [], 'FORBIDDEN');
        }

        return ApiResponse::ok(new PengajuanIzinResource($p), 'Pengajuan ditolak.');
    }

    /** GET /api/v1/wali-kelas/pengajuan-izin/{id}/lampiran/{lampiranId} */
    public function lampiran(Request $request, int $id, int $lampiranId): BinaryFileResponse|JsonResponse
    {
        $p = $this->pengajuanBerwenang($request, $id);

        $lampiran = $p->lampiran()->where('idpengajuanizinlampiran', $lampiranId)->first();
        if (! $lampiran) {
            return ApiResponse::fail('Lampiran tidak ditemukan.', 404, [], 'NOT_FOUND');
        }

        $fullPath = storage_path('app/private/'.$lampiran->nama_penyimpanan);
        if (! is_file($fullPath) || ! $this->pastikanDalamFolder($fullPath)) {
            return ApiResponse::fail('Lampiran tidak ditemukan.', 404, [], 'NOT_FOUND');
        }

        return response()->download($fullPath, $lampiran->nama_asli);
    }

    // ------------------------------------------------------------------

    private function pengajuanBerwenang(Request $request, int $id): PengajuanIzin
    {
        $p = PengajuanIzin::query()->where('idpengajuanizin', $id)->first();
        if (! $p) {
            throw new NotFoundHttpException('Pengajuan tidak ditemukan.');
        }
        if (! $this->service->bolehAksesWali($request->user(), $p)) {
            throw new AccessDeniedHttpException('Anda bukan wali kelas kelas ini.');
        }

        return $p;
    }

    private function guruIdWali(Request $request): ?int
    {
        $user = $request->user();
        if ($user->level !== 'guru' || ! $user->guru) {
            return null;
        }

        return (int) $user->guru->idguru;
    }

    private function gagalWali(): JsonResponse
    {
        return ApiResponse::fail('Akun wali kelas tidak valid.', 403, [], 'FORBIDDEN');
    }

    private function pastikanDalamFolder(string $fullPath): bool
    {
        $base = realpath(storage_path('app/private'));
        $real = realpath($fullPath);

        return $base !== false && $real !== false && str_starts_with($real, $base.DIRECTORY_SEPARATOR);
    }

    /** @return array<string, int|null> */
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
