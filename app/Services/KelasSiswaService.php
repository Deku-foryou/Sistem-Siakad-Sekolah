<?php

namespace App\Services;

use App\Models\AbsensiHarian;
use App\Models\Kelas;
use App\Models\Kelassiswa;
use App\Models\Siswa;
use App\Support\KonteksAkademik;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Kelas (rombel) aktif milik siswa + teman sekelas + rekap absensi kelas.
 *
 * READ-ONLY. Aturan akses (anti-IDOR):
 * - Identitas siswa selalu dari akun login (dipassing oleh controller).
 * - Kelas yang boleh diakses HANYA rombel aktif milik siswa pada konteks
 *   akademik aktif (tahun ajaran aktif + penempatan kelassiswa status aktif).
 * - Teman sekelas hanya dari rombel yang sama; tidak pernah lintas kelas.
 * - Tidak ada parameter siswa/kelas/absensi dari client yang dipercaya tanpa
 *   verifikasi keanggotaan.
 * - Data pribadi teman sekelas TIDAK diekspos (tidak ada telepon, alamat,
 *   orang tua, kredensial, catatan absensi, lampiran, lokasi, perangkat).
 * - Rekap absensi kelas = AGREGAT kelas (jumlah per status), bukan detail
 *   per siswa. Kebijakan backend tidak membuka status absensi individual
 *   teman sekelas ke role siswa.
 *
 * Tidak menulis data apa pun. Tidak mengubah skema.
 */
class KelasSiswaService
{
    public function __construct(
        private readonly JadwalSiswaService $jadwal,
        private readonly RekapAbsensiService $rekap,
    ) {}

    /**
     * Rombel aktif milik siswa pada konteks akademik aktif (sumber tunggal).
     *
     * @return Collection<int, Kelas>
     */
    public function kelasAktif(int $siswaId, KonteksAkademik $konteks): Collection
    {
        return $this->jadwal->kelasAktif($siswaId, $konteks);
    }

    /**
     * Kelas yang boleh diakses siswa: harus salah satu rombel aktifnya sendiri.
     * Bila kelasId tidak ada di rombel aktif siswa -> 404; bila konteks
     * tidak valid -> 404. Tidak pernah membocorkan kelas siswa lain.
     *
     * @throws NotFoundHttpException
     */
    public function kelasBerwenang(int $siswaId, KonteksAkademik $konteks, int $kelasId): Kelas
    {
        $kelasAktif = $this->kelasAktif($siswaId, $konteks);

        /** @var Kelas|null $kelas */
        $kelas = $kelasAktif->firstWhere('idkelas', $kelasId);

        if (! $kelas) {
            throw new NotFoundHttpException('Kelas tidak ditemukan.');
        }

        return $kelas;
    }

    /**
     * Payload informasi kelas untuk siswa. Hanya field aman.
     *
     * @return array<string, mixed>
     */
    public function infoKelas(Kelas $kelas, KonteksAkademik $konteks): array
    {
        $kelas->loadMissing(['tahunajaran:idtahunajaran,nama', 'jurusan:idjurusan,nama', 'wali']);

        return [
            'id' => (int) $kelas->idkelas,
            'nama' => $kelas->nama,
            'tingkat' => $kelas->tingkat,
            'jenis' => $kelas->jenis,
            'rombel' => $kelas->rombel,
            'tahun_ajaran' => $kelas->tahunajaran
                ? ['id' => (int) $kelas->tahunajaran->idtahunajaran, 'nama' => $kelas->tahunajaran->nama]
                : null,
            'semester' => $konteks->semester
                ? ['id' => (int) $konteks->semester->idsemester, 'nama' => $konteks->semester->nama]
                : null,
            'jurusan' => $kelas->jurusan
                ? ['id' => (int) $kelas->jurusan->idjurusan, 'nama' => $kelas->jurusan->nama]
                : null,
            // Wali kelas: nama saja; tidak membuka telepon/alamat/kredensial.
            'wali_kelas' => $kelas->wali
                ? ['id' => (int) $kelas->wali->idguru, 'nama' => $kelas->wali->nama]
                : null,
            'jumlah_siswa' => $this->jumlahAnggotaAktif($kelas),
        ];
    }

    /**
     * Payload konteks akademik aktif.
     *
     * @return array<string, mixed>
     */
    public function konteksPayload(KonteksAkademik $konteks): array
    {
        return [
            'valid' => $konteks->valid(),
            'tahun_ajaran' => $konteks->tahunAjaran
                ? ['id' => (int) $konteks->tahunAjaran->idtahunajaran, 'nama' => $konteks->tahunAjaran->nama]
                : null,
            'semester' => $konteks->semester
                ? ['id' => (int) $konteks->semester->idsemester, 'nama' => $konteks->semester->nama]
                : null,
        ];
    }

    /**
     * ID siswa anggota aktif rombel (siswa berstatus aktif).
     *
     * @return array<int, int>
     */
    public function idAnggotaAktif(Kelas $kelas): array
    {
        return Kelassiswa::query()
            ->where('kelas_idkelas', $kelas->idkelas)
            ->where('status', 'aktif')
            ->whereHas('siswa', fn ($q) => $q->where('status', 'aktif'))
            ->pluck('siswa_idsiswa')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    public function jumlahAnggotaAktif(Kelas $kelas): int
    {
        return count($this->idAnggotaAktif($kelas));
    }

    /**
     * Daftar teman sekelas (anggota aktif rombel sama), paginated.
     * Hanya field aman. Pencarian opsional berdasarkan nama.
     */
    public function daftarTemanSekelas(Kelas $kelas, ?string $q, int $perPage, int $page): LengthAwarePaginator
    {
        $query = Kelassiswa::query()
            ->where('kelas_idkelas', $kelas->idkelas)
            ->where('status', 'aktif')
            ->whereHas('siswa', fn ($s) => $s->where('status', 'aktif'))
            ->with(['siswa' => fn ($s) => $s->select(['idsiswa', 'nama', 'foto', 'status'])])
            ->orderBy(
                Siswa::query()
                    ->select('nama')
                    ->whereColumn('siswa.idsiswa', 'kelassiswa.siswa_idsiswa'),
                'asc'
            );

        if ($q !== null && trim($q) !== '') {
            $term = '%'.trim($q).'%';
            $query->whereHas('siswa', fn ($s) => $s->where('nama', 'like', $term));
        }

        return $query->paginate($perPage, ['*'], 'page', $page);
    }

    /**
     * Agregat absensi kelas (absensi harian) untuk konteks akademik aktif.
     * Hanya jumlah per status; tidak mengembalikan identitas/status individual.
     *
     * @param  array<int, int>  $anggotaIds
     * @return array<string, mixed>
     */
    public function absensiKelas(
        Kelas $kelas,
        KonteksAkademik $konteks,
        array $anggotaIds,
        ?string $tanggal = null,
        ?string $dari = null,
        ?string $sampai = null,
    ): array {
        $query = AbsensiHarian::query()
            ->forKelas($kelas->idkelas)
            ->whereIn('siswa_idsiswa', $anggotaIds);

        if ($konteks->valid() && $konteks->tahunAjaran) {
            $query->forTahunajaran($konteks->tahunAjaran->idtahunajaran);
        }

        if ($konteks->valid() && $konteks->semester) {
            $query->forSemester($konteks->semester->idsemester);
        }

        // Satu tanggal spesifik (menang atas rentang dari/sampai).
        if ($tanggal !== null && $tanggal !== '') {
            $query->whereDate('tanggal', $tanggal);
        } else {
            if ($dari !== null && $dari !== '') {
                $query->whereDate('tanggal', '>=', $dari);
            }
            if ($sampai !== null && $sampai !== '') {
                $query->whereDate('tanggal', '<=', $sampai);
            }
        }

        $ringkasan = $this->rekap->ringkasan($query, 'absensi_harian.status');

        return [
            'total' => (int) $ringkasan['total'],
            'hadir' => (int) $ringkasan['hadir'],
            'sakit' => (int) $ringkasan['sakit'],
            'izin' => (int) $ringkasan['izin'],
            'alpha' => (int) $ringkasan['alpha'],
            'persen_hadir' => $this->rekap->persen((int) $ringkasan['hadir'], (int) $ringkasan['total']),
            'jumlah_siswa' => count($anggotaIds),
            'tanggal' => ($tanggal !== null && $tanggal !== '') ? $tanggal : null,
            'dari' => ($tanggal !== null && $tanggal !== '') ? $tanggal : (($dari !== null && $dari !== '') ? $dari : null),
            'sampai' => ($tanggal !== null && $tanggal !== '') ? $tanggal : (($sampai !== null && $sampai !== '') ? $sampai : null),
        ];
    }

    /**
     * Riwayat absensi kelas berdasarkan tanggal: agregat per tanggal.
     * Hanya jumlah per status per hari; tidak ada identitas individual.
     *
     * @param  array<int, int>  $anggotaIds
     * @return array<int, array<string, mixed>>
     */
    public function riwayatAbsensiKelas(
        Kelas $kelas,
        KonteksAkademik $konteks,
        array $anggotaIds,
        ?string $dari = null,
        ?string $sampai = null,
    ): array {
        $query = AbsensiHarian::query()
            ->forKelas($kelas->idkelas)
            ->whereIn('siswa_idsiswa', $anggotaIds);

        if ($konteks->valid() && $konteks->tahunAjaran) {
            $query->forTahunajaran($konteks->tahunAjaran->idtahunajaran);
        }

        if ($konteks->valid() && $konteks->semester) {
            $query->forSemester($konteks->semester->idsemester);
        }

        if ($dari !== null && $dari !== '') {
            $query->whereDate('tanggal', '>=', $dari);
        }
        if ($sampai !== null && $sampai !== '') {
            $query->whereDate('tanggal', '<=', $sampai);
        }

        // Agregat per tanggal di DB; hanya status dikenal yang dihitung.
        $rows = $query
            ->selectRaw('tanggal, status, COUNT(*) as jumlah')
            ->groupBy('tanggal', 'status')
            ->orderByDesc('tanggal')
            ->get();

        $perTanggal = [];

        foreach ($rows as $row) {
            $tgl = $row->tanggal instanceof \DateTimeInterface
                ? $row->tanggal->format('Y-m-d')
                : (string) $row->tanggal;

            if (! isset($perTanggal[$tgl])) {
                $perTanggal[$tgl] = ['total' => 0, 'hadir' => 0, 'sakit' => 0, 'izin' => 0, 'alpha' => 0];
            }

            $status = (string) $row->status;
            if (array_key_exists($status, $perTanggal[$tgl]) && $status !== 'total') {
                $perTanggal[$tgl][$status] = (int) $row->jumlah;
                $perTanggal[$tgl]['total'] += (int) $row->jumlah;
            }
        }

        $hasil = [];

        foreach ($perTanggal as $tgl => $r) {
            $hasil[] = [
                'tanggal' => $tgl,
                'total' => $r['total'],
                'hadir' => $r['hadir'],
                'sakit' => $r['sakit'],
                'izin' => $r['izin'],
                'alpha' => $r['alpha'],
                'persen_hadir' => $this->rekap->persen($r['hadir'], $r['total']),
            ];
        }

        return $hasil;
    }

    /**
     * Pemetaan anggota ke payload aman (tanpa data pribadi sensitif).
     *
     * @return array<string, mixed>
     */
    public function anggotaPayload(Siswa $siswa): array
    {
        return [
            'id' => (int) $siswa->idsiswa,
            'nama' => $siswa->nama,
            'foto' => $siswa->foto ? route('siswa.foto', $siswa->idsiswa) : null,
        ];
    }
}
