<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Requests\Api\V1\PengajuanIzinIndexRequest;
use App\Http\Requests\Api\V1\PengajuanIzinStoreRequest;
use App\Http\Resources\Api\V1\PengajuanIzinResource;
use App\Models\PengajuanIzin;
use App\Services\PengajuanIzinService;
use App\Support\ApiResponse;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * API PENGAJUAN IZIN/SAKIT SISWA — role siswa.
 * Identitas siswa dari authenticated user; tidak menerima siswa_id/kelas_id
 * sebagai dasar otorisasi. Siswa hanya melihat pengajuan sendiri. Tidak bisa memutuskan.
 */
class PengajuanIzinSiswaController extends \App\Http\Controllers\Controller
{
    public function __construct(private readonly PengajuanIzinService $service) {}

    /** POST /api/v1/siswa/pengajuan-izin */
    public function store(PengajuanIzinStoreRequest $request): JsonResponse
    {
        $user = $request->user();
        $siswa = $user->siswa;
        if (! $siswa) {
            return ApiResponse::fail('Akun ini belum terhubung ke data siswa.', 403, [], 'SISWA_NOT_LINKED');
        }

        $lampiranMeta = null;
        $storedPath = null;

        if ($request->hasFile('lampiran')) {
            $file = $request->file('lampiran');
            // ekstensi dari MIME asli, bukan nama asli; nama penyimpanan aman.
            $ext = match ($file->getMimeType()) {
                'application/pdf' => 'pdf',
                'image/png' => 'png',
                'image/jpeg' => 'jpg',
                default => 'bin',
            };
            $namaPenyimpanan = 'pengajuan-izin/'.$siswa->idsiswa.'/'.Str::uuid()->toString().'.'.$ext;
            $dir = storage_path('app/private/pengajuan-izin/'.$siswa->idsiswa);
            File::ensureDirectoryExists($dir);
            $file->move($dir, basename($namaPenyimpanan));
            $storedPath = storage_path('app/private/'.$namaPenyimpanan);

            $lampiranMeta = [
                'nama_asli' => $file->getClientOriginalName(),
                'nama_penyimpanan' => $namaPenyimpanan,
                'disk' => 'local',
                'mime' => $file->getMimeType(),
                'ukuran' => $file->getSize(),
                'checksum_sha256' => @hash_file('sha256', $storedPath) ?: null,
            ];
        }

        try {
            $hasil = $this->service->buat($user, [
                'jenis' => $request->input('jenis'),
                'tanggal_mulai' => $request->input('tanggal_mulai'),
                'tanggal_selesai' => $request->input('tanggal_selesai'),
                'keterangan' => $request->input('keterangan'),
            ], $lampiranMeta);
        } catch (DomainException|NotFoundHttpException $e) {
            if ($storedPath !== null && is_file($storedPath)) {
                @unlink($storedPath); // jangan tinggalkan file orphan
            }

            return ApiResponse::fail($e->getMessage(), 422, [], 'PENGAJUAN_INVALID');
        } catch (\Throwable $e) {
            if ($storedPath !== null && is_file($storedPath)) {
                @unlink($storedPath);
            }
            throw $e;
        }

        return ApiResponse::ok([
            'pengajuan' => new PengajuanIzinResource($hasil['pengajuan']),
            'wali_kelas_terdaftar' => $hasil['wali_kelas_terdaftar'],
        ], 'Pengajuan berhasil dikirim.', 201);
    }

    /** GET /api/v1/siswa/pengajuan-izin */
    public function index(PengajuanIzinIndexRequest $request): JsonResponse
    {
        $siswa = $request->user()->siswa;
        if (! $siswa) {
            return ApiResponse::fail('Akun ini belum terhubung ke data siswa.', 403, [], 'SISWA_NOT_LINKED');
        }

        $query = PengajuanIzin::query()
            ->with(['kelas', 'lampiran', 'diperiksaOleh'])
            ->where('siswa_idsiswa', $siswa->idsiswa)
            ->orderByDesc('diajukan_pada')->orderByDesc('idpengajuanizin');

        if ($s = $request->input('status')) {
            $query->where('status', $s);
        }

        $paginator = $query->paginate((int) $request->input('per_page', 15), ['*'], 'page', (int) $request->input('page', 1));

        return ApiResponse::ok(
            PengajuanIzinResource::collection($paginator->getCollection())->resolve(),
            'Berhasil',
            200,
            $this->paginationMeta($paginator),
        );
    }

    /** GET /api/v1/siswa/pengajuan-izin/{id} */
    public function show(Request $request, int $id): JsonResponse
    {
        $p = $this->milikSiswa($request, $id);

        return ApiResponse::ok(new PengajuanIzinResource($p->load(['kelas', 'lampiran', 'riwayat', 'diperiksaOleh'])), 'Berhasil');
    }

    /** POST /api/v1/siswa/pengajuan-izin/{id}/batalkan */
    public function batalkan(Request $request, int $id): JsonResponse
    {
        try {
            $p = $this->service->batalkan($request->user(), $id);
        } catch (DomainException $e) {
            return ApiResponse::fail($e->getMessage(), 422, [], 'PENGAJUAN_INVALID');
        } catch (NotFoundHttpException $e) {
            return ApiResponse::fail('Pengajuan tidak ditemukan.', 404, [], 'NOT_FOUND');
        }

        return ApiResponse::ok(new PengajuanIzinResource($p), 'Pengajuan dibatalkan.');
    }

    /** GET /api/v1/siswa/pengajuan-izin/{id}/lampiran/{lampiranId} */
    public function lampiran(Request $request, int $id, int $lampiranId): BinaryFileResponse|JsonResponse
    {
        $p = $this->milikSiswa($request, $id);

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

    private function milikSiswa(Request $request, int $id): PengajuanIzin
    {
        $siswa = $request->user()->siswa;
        if (! $siswa) {
            throw new NotFoundHttpException('Pengajuan tidak ditemukan.');
        }

        $p = PengajuanIzin::query()
            ->where('idpengajuanizin', $id)
            ->where('siswa_idsiswa', $siswa->idsiswa)
            ->first();

        if (! $p) {
            throw new NotFoundHttpException('Pengajuan tidak ditemukan.');
        }

        return $p;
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
