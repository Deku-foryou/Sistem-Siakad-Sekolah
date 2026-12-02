<?php

namespace App\Services;

use App\Models\AbsensiHarian;
use App\Models\Kelas;
use App\Models\PengajuanIzin;
use App\Models\PengajuanIzinRiwayat;
use App\Models\Siswa;
use App\Models\User;
use App\Support\KonteksAkademik;
use Carbon\Carbon;
use DomainException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * FITUR PENGAJUAN IZIN & SAKIT — aturan bisnis (Service).
 *
 * Keamanan & integritas:
 * - Identitas siswa/wali kelas dari authenticated user + relasi backend.
 * - Tidak mempercayai siswa_id/kelas_id/guru_id dari client.
 * - Siswa tak bisa memutuskan; wali kelas hanya kelas tanggung jawabnya.
 * - Pencegahan benturan rentang (active = menunggu|disetujui, tidak dibatalkan),
 *   aman concurrent: transaction + lockForUpdate.
 * - Persetujuan + sinkronisasi absensi harian dalam SATU transaction (atomic).
 * - `absensi_perjam` TIDAK disentuh. Enum absensi tidak diubah. Histori absensi
 *   hanya baris yang relevan (alpha→sakit/izin; missing→create; hadir→skip;
 *   conflict→reject). Idempotent.
 * - Notifikasi FCM via DB::afterCommit + SendFcmNotificationJob (tanpa data sensitif).
 */
class PengajuanIzinService
{
    public function __construct(private readonly JadwalSiswaService $jadwal) {}

    // -------------------------------------------------------------- helpers

    public static function pastikanSiswa(User $user): Siswa
    {
        return RaporSiswaService::pastikanSiswa($user);
    }

    public function konteksAktif(): KonteksAkademik
    {
        $konteks = KonteksAkademikService::ambil();

        if (! $konteks->valid() || ! $konteks->tahunAjaran || ! $konteks->semester) {
            throw new DomainException('Konteks akademik aktif (tahun ajaran & semester) tidak valid.');
        }

        return $konteks;
    }

    /** Rombel aktif siswa pada konteks aktif; pilih yang relevan (terdaftar aktif). */
    public function kelasAktifSiswa(Siswa $siswa, KonteksAkademik $konteks): Kelas
    {
        $list = $this->jadwal->kelasAktif($siswa->idsiswa, $konteks);

        if ($list->isEmpty()) {
            throw new DomainException('Siswa tidak memiliki penempatan kelas yang valid pada konteks akademik aktif.');
        }

        /** @var Kelas $kelas */
        $kelas = $list->sortBy('nama')->first();

        return $kelas;
    }

    // -------------------------------------------------------------- create

    /**
     * Buat pengajuan + lampiran + riwayat + notifikasi wali kelas. ATOMIC.
     *
     * @param  array{jenis: string, tanggal_mulai: string, tanggal_selesai: string, keterangan: string}  $data
     * @return array{pengajuan: PengajuanIzin, wali_kelas_terdaftar: bool}
     */
    public function buat(User $user, array $data, ?array $lampiran = null): array
    {
        $siswa = self::pastikanSiswa($user);
        $konteks = $this->konteksAktif();

        $jenis = $data['jenis'];
        $mulai = Carbon::parse($data['tanggal_mulai'])->startOfDay();
        $selesai = Carbon::parse($data['tanggal_selesai'])->startOfDay();

        if (! in_array($jenis, PengajuanIzin::JENIS, true)) {
            throw new DomainException('Jenis pengajuan tidak valid.');
        }
        if ($selesai->lt($mulai)) {
            throw new DomainException('Tanggal selesai tidak boleh sebelum tanggal mulai.');
        }
        $keterangan = trim((string) $data['keterangan']);
        if ($keterangan === '') {
            throw new DomainException('Keterangan wajib diisi.');
        }

        $kelas = $this->kelasAktifSiswa($siswa, $konteks);
        $waliUserId = $this->waliKelasUserId($kelas);

        $pengajuan = DB::transaction(function () use ($user, $siswa, $konteks, $kelas, $jenis, $mulai, $selesai, $keterangan, $lampiran) {
            // pencegahan benturan + concurrency: kunci baris pengajuan aktif siswa
            $bentrok = PengajuanIzin::query()
                ->where('siswa_idsiswa', $siswa->idsiswa)
                ->whereIn('status', [PengajuanIzin::STATUS_MENUNGGU, PengajuanIzin::STATUS_DISETUJUI])
                ->where('dibatalkan', false)
                ->where('tanggal_mulai', '<=', $selesai->format('Y-m-d'))
                ->where('tanggal_selesai', '>=', $mulai->format('Y-m-d'))
                ->lockForUpdate()
                ->exists();

            if ($bentrok) {
                throw new DomainException('Terdapat pengajuan aktif yang bertabrakan pada rentang tanggal tersebut.');
            }

            /** @var PengajuanIzin $p */
            $p = PengajuanIzin::create([
                'siswa_idsiswa' => $siswa->idsiswa,
                'kelas_idkelas' => $kelas->idkelas,
                'tahunajaran_idtahunajaran' => $konteks->tahunAjaran->idtahunajaran,
                'semester_idsemester' => $konteks->semester->idsemester,
                'kelas_snapshot' => $kelas->nama,
                'jenis' => $jenis,
                'tanggal_mulai' => $mulai->format('Y-m-d'),
                'tanggal_selesai' => $selesai->format('Y-m-d'),
                'keterangan' => $keterangan,
                'status' => PengajuanIzin::STATUS_MENUNGGU,
                'diajukan_oleh' => $user->id,
                'diajukan_pada' => now(),
                'dibatalkan' => false,
            ]);

            if ($lampiran !== null) {
                $p->lampiran()->create([
                    'nama_asli' => $lampiran['nama_asli'],
                    'nama_penyimpanan' => $lampiran['nama_penyimpanan'],
                    'disk' => $lampiran['disk'] ?? 'local',
                    'mime' => $lampiran['mime'],
                    'ukuran' => $lampiran['ukuran'],
                    'checksum_sha256' => $lampiran['checksum_sha256'] ?? null,
                    'diunggah_oleh' => $user->id,
                ]);
            }

            $this->riwayat($p, 'dibuat', null, PengajuanIzin::STATUS_MENUNGGU, $user, null);

            // notifikasi wali kelas SETELAH commit
            $waliUserId = $this->waliKelasUserId($kelas);
            $this->notifikasiSetelahCommit(
                $p->idpengajuanizin,
                $waliUserId ? [$waliUserId] : [],
                $user,
                'pengajuan_baru',
                'Pengajuan izin/sakit siswa',
                'Ada pengajuan '.$jenis.' baru yang menunggu pemeriksaan wali kelas.',
            );

            return $p;
        });

        return ['pengajuan' => $pengajuan->fresh(['lampiran', 'riwayat', 'siswa', 'kelas']), 'wali_kelas_terdaftar' => $waliUserId !== null];
    }

    // -------------------------------------------------------------- cancel

    public function batalkan(User $user, int $idpengajuanizin): PengajuanIzin
    {
        $siswa = self::pastikanSiswa($user);

        return DB::transaction(function () use ($user, $siswa, $idpengajuanizin) {
            $p = $this->milikSiswaTerkunci($siswa, $idpengajuanizin);

            if (! $p->isMenunggu()) {
                throw new DomainException('Hanya pengajuan berstatus menunggu yang dapat dibatalkan.');
            }

            $sebelum = $p->status;
            $p->dibatalkan = true;
            $p->dibatalkan_oleh = $user->id;
            $p->dibatalkan_pada = now();
            $p->save();

            $this->riwayat($p, 'dibatalkan', $sebelum, $p->status, $user, null);

            return $p->fresh(['lampiran', 'riwayat']);
        });
    }

    // -------------------------------------------------------------- decide

    /** Wali kelas menyetujui. Persetujuan + sinkronisasi absensi ATOMIC. */
    public function setujui(User $waliUser, int $idpengajuanizin, ?string $catatan = null): PengajuanIzin
    {
        return DB::transaction(function () use ($waliUser, $idpengajuanizin, $catatan) {
            $p = $this->pengajuanTerkunci($idpengajuanizin);

            $this->pastikanWaliKelas($waliUser, $p->kelas_idkelas);

            if (! $p->isMenunggu()) {
                throw new DomainException('Pengajuan tidak berstatus menunggu atau sudah dibatalkan.');
            }

            $sebelum = $p->status;

            // sinkronisasi absensi harian (dalam transaction sama); gagal => rollback total
            $this->sinkronkanAbsensiHarian($p, $waliUser);

            $p->status = PengajuanIzin::STATUS_DISETUJUI;
            $p->diperiksa_oleh = $waliUser->id;
            $p->diperiksa_pada = now();
            $p->catatan_pemeriksa = $catatan !== null ? trim($catatan) : null;
            $p->absensi_disinkronkan_pada = now();
            $p->save();

            $this->riwayat($p, 'disetujui', $sebelum, PengajuanIzin::STATUS_DISETUJUI, $waliUser, $p->catatan_pemeriksa);
            $this->riwayat($p, 'absensi_disinkronkan', PengajuanIzin::STATUS_DISETUJUI, PengajuanIzin::STATUS_DISETUJUI, $waliUser, 'absensi_harian diperbarui', $this->rentangMeta($p));

            $this->notifikasiSetelahCommit(
                $p->idpengajuanizin,
                [$p->diajukan_oleh],
                $waliUser,
                'pengajuan_disetujui',
                'Pengajuan izin/sakit disetujui',
                'Pengajuan '.$p->jenis.' Anda telah disetujui wali kelas.',
            );

            return $p->fresh(['lampiran', 'riwayat', 'siswa', 'kelas', 'diperiksaOleh']);
        });
    }

    /** Wali kelas menolak; alasan wajib. Absensi TIDAK diubah. */
    public function tolak(User $waliUser, int $idpengajuanizin, string $alasan): PengajuanIzin
    {
        $alasan = trim($alasan);
        if ($alasan === '') {
            throw new DomainException('Alasan penolakan wajib diisi.');
        }

        return DB::transaction(function () use ($waliUser, $idpengajuanizin, $alasan) {
            $p = $this->pengajuanTerkunci($idpengajuanizin);

            $this->pastikanWaliKelas($waliUser, $p->kelas_idkelas);

            if (! $p->isMenunggu()) {
                throw new DomainException('Pengajuan tidak berstatus menunggu atau sudah dibatalkan.');
            }

            $sebelum = $p->status;
            $p->status = PengajuanIzin::STATUS_DITOLAK;
            $p->diperiksa_oleh = $waliUser->id;
            $p->diperiksa_pada = now();
            $p->catatan_pemeriksa = $alasan;
            $p->save();

            $this->riwayat($p, 'ditolak', $sebelum, PengajuanIzin::STATUS_DITOLAK, $waliUser, $alasan);

            $this->notifikasiSetelahCommit(
                $p->idpengajuanizin,
                [$p->diajukan_oleh],
                $waliUser,
                'pengajuan_ditolak',
                'Pengajuan izin/sakit ditolak',
                'Pengajuan '.$p->jenis.' Anda ditolak wali kelas. Buka detail untuk melihat alasan.',
            );

            return $p->fresh(['lampiran', 'riwayat', 'siswa', 'kelas', 'diperiksaOleh']);
        });
    }

    // ------------------------------------------------- absensi sync (atomic)

    /**
     * Perbarui hanya `absensi_harian`. Tidak menyentuh `absensi_perjam`.
     * Per hari rentang inklusif. Idempotent. Tidak menimpa `hadir`.
     * Conflict => DomainException => rollback seluruh persetujuan.
     */
    private function sinkronkanAbsensiHarian(PengajuanIzin $p, User $waliUser): void
    {
        $target = $p->jenis === PengajuanIzin::JENIS_SAKIT ? 'sakit' : 'izin';

        $mulai = $p->tanggal_mulai->copy()->startOfDay();
        $selesai = $p->tanggal_selesai->copy()->startOfDay();

        for ($tgl = $mulai->copy(); $tgl->lte($selesai); $tgl->addDay()) {
            $tanggal = $tgl->format('Y-m-d');

            /** @var AbsensiHarian|null $existing */
            $existing = AbsensiHarian::query()
                ->where('siswa_idsiswa', $p->siswa_idsiswa)
                ->where('kelas_idkelas', $p->kelas_idkelas)
                ->where('semester_idsemester', $p->semester_idsemester)
                ->where('tahunajaran_idtahunajaran', $p->tahunajaran_idtahunajaran)
                ->whereDate('tanggal', $tanggal)
                ->lockForUpdate()
                ->first();

            if ($existing === null) {
                // buat sesuai pola absensi harian; jangan sentuh absensi_perjam
                AbsensiHarian::create([
                    'tahunajaran_idtahunajaran' => $p->tahunajaran_idtahunajaran,
                    'semester_idsemester' => $p->semester_idsemester,
                    'kelas_idkelas' => $p->kelas_idkelas,
                    'tanggal' => $tanggal,
                    'siswa_idsiswa' => $p->siswa_idsiswa,
                    'status' => $target,
                    'catatan' => null,
                    'diinput_oleh' => $waliUser->id,
                    'diubah_oleh' => $waliUser->id,
                ]);

                continue;
            }

            $current = (string) $existing->status;

            if ($current === 'hadir') {
                continue; // jangan timpa hadir
            }
            if ($current === $target) {
                continue; // idempotent
            }
            // hanya `alpha` (atau `sakit|izin` lawan) yang... sakit/izin lawan => conflict
            if ($current !== 'alpha') {
                // current adalah sakit/izin yang berbeda dari target -> jangan memaksakan
                throw new DomainException("Konflik absensi pada {$tanggal}: status {$current} tidak aman ditimpa.");
            }

            // alpha -> target; pertahankan catatan lama; audit
            $existing->status = $target;
            $existing->diubah_oleh = $waliUser->id;
            $existing->save(); // created_at/updated_at + catatan dipertahankan
        }
    }

    // -------------------------------------------------------------- authz

    public function pastikanWaliKelas(User $user, int $kelasId): void
    {
        if ($user->level !== 'guru') {
            throw new AccessDeniedHttpException('Hanya wali kelas yang dapat memeriksa pengajuan.');
        }

        $guru = $user->guru;
        if (! $guru) {
            throw new AccessDeniedHttpException('Akun guru belum terhubung.');
        }

        $kelas = Kelas::query()->find($kelasId);
        if (! $kelas || (int) $kelas->guru_idguru !== (int) $guru->idguru) {
            throw new AccessDeniedHttpException('Anda bukan wali kelas kelas ini.');
        }

        // siswa tidak boleh memeriksa; pengaju tidak boleh menyetujui sendiri.
        if ($user->level === 'siswa') {
            throw new AccessDeniedHttpException('Siswa tidak dapat memutuskan pengajuan.');
        }
    }

    public function waliKelasUserId(Kelas $kelas): ?int
    {
        if (! $kelas->guru_idguru) {
            return null; // kelas tanpa wali kelas -> masalah konfigurasi; tidak alihkan
        }

        $kelas->loadMissing('wali');

        return $kelas->wali?->user_iduser ? (int) $kelas->wali->user_iduser : null;
    }

    public function bolehAksesSiswa(User $user, PengajuanIzin $p): bool
    {
        $siswa = $user->siswa;

        return $siswa !== null && (int) $p->siswa_idsiswa === (int) $siswa->idsiswa;
    }

    public function bolehAksesWali(User $user, PengajuanIzin $p): bool
    {
        if ($user->level !== 'guru' || ! $user->guru) {
            return false;
        }

        return (int) $p->kelas?->guru_idguru === (int) $user->guru->idguru
            || (int) (Kelas::query()->where('idkelas', $p->kelas_idkelas)->value('guru_idguru')) === (int) $user->guru->idguru;
    }

    // -------------------------------------------------------------- internals

    private function milikSiswaTerkunci(Siswa $siswa, int $id): PengajuanIzin
    {
        $p = PengajuanIzin::query()
            ->where('idpengajuanizin', $id)
            ->where('siswa_idsiswa', $siswa->idsiswa)
            ->lockForUpdate()
            ->first();

        if (! $p) {
            throw new NotFoundHttpException('Pengajuan tidak ditemukan.');
        }

        return $p;
    }

    private function pengajuanTerkunci(int $id): PengajuanIzin
    {
        $p = PengajuanIzin::query()->where('idpengajuanizin', $id)->lockForUpdate()->first();

        if (! $p) {
            throw new NotFoundHttpException('Pengajuan tidak ditemukan.');
        }

        return $p;
    }

    private function riwayat(PengajuanIzin $p, string $aksi, ?string $sebelum, ?string $sesudah, User $oleh, ?string $catatan, ?array $metadata = null): void
    {
        PengajuanIzinRiwayat::create([
            'pengajuanizin_idpengajuanizin' => $p->idpengajuanizin,
            'aksi' => $aksi,
            'status_sebelum' => $sebelum,
            'status_sesudah' => $sesudah,
            'oleh_user_id' => $oleh->id,
            'oleh_peran' => $oleh->level,
            'catatan' => $catatan,
            'metadata' => $metadata,
            'dibuat_pada' => now(),
        ]);
    }

    /** @return array<string, mixed> */
    private function rentangMeta(PengajuanIzin $p): array
    {
        return [
            'tanggal_mulai' => $p->tanggal_mulai?->format('Y-m-d'),
            'tanggal_selesai' => $p->tanggal_selesai?->format('Y-m-d'),
            'jenis' => $p->jenis,
            'kelas_idkelas' => $p->kelas_idkelas,
        ];
    }

    /**
     * Notifikasi minimal; tidak menyertakan keterangan/alasan/lampiran.
     *
     * @param  array<int, int>  $penerimaUserIds
     */
    private function notifikasiSetelahCommit(int $pengajuanId, array $penerimaUserIds, User $pembuat, string $event, string $judul, string $isi): void
    {
        $penerimaUserIds = array_values(array_unique(array_filter(array_map('intval', $penerimaUserIds))));
        if ($penerimaUserIds === []) {
            return; // mis. kelas tanpa wali kelas -> tidak membuat notifikasi
        }

        DB::afterCommit(function () use ($pengajuanId, $penerimaUserIds, $pembuat, $judul, $isi) {
            // Notifikasi/FCM kegagalan TIDAK membatalkan pengajuan yang sudah
            // commit; tidak memukul balik request. Log aman; retry via job.
            try {
                $notifikasi = \App\Models\Notifikasi::create([
                    'judul' => $judul,
                    'isi' => $isi,
                    'jenis' => \App\Models\Notifikasi::JENIS_UMUM,
                    'prioritas' => \App\Models\Notifikasi::PRIORITAS_SEDANG,
                    'sumber_tabel' => 'pengajuanizin',
                    'sumber_id' => $pengajuanId,
                    'link' => null, // detail via endpoint terautentikasi
                    'dibuat_oleh' => $pembuat->id,
                    'waktu_dibuat' => now(),
                ]);

                foreach ($penerimaUserIds as $userId) {
                    \App\Models\NotifikasiPenerima::query()->firstOrCreate(
                        ['notifikasi_idnotifikasi' => $notifikasi->idnotifikasi, 'user_iduser' => $userId],
                        ['dibaca_pada' => null],
                    );
                }

                // FCM payload minimal (id notifikasi + event + ref) ditangani job existing.
                \App\Jobs\SendFcmNotificationJob::dispatch($notifikasi->idnotifikasi)
                    ->onQueue('fcm_push');
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('PengajuanIzin notifikasi gagal', [
                    'pengajuan_id' => $pengajuanId,
                    'error' => $e->getMessage(), // tanpa data pribadi
                ]);
            }
        });
    }
}
