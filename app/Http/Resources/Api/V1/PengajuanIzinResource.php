<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Pengajuan izin/sakit. Tidak membocorkan data pribadi lampiran/keterangan ke
 * penerima notifikasi; detail hanya via endpoint terautentikasi.
 * Keterangan siswa hanya untuk pengaju sendiri & wali kelas berwenang.
 */
class PengajuanIzinResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => (int) $this->idpengajuanizin,
            'jenis' => $this->jenis,
            'tanggal_mulai' => $this->tanggal_mulai?->format('Y-m-d'),
            'tanggal_selesai' => $this->tanggal_selesai?->format('Y-m-d'),
            'keterangan' => $this->keterangan,
            'status' => $this->status,
            'dibatalkan' => (bool) $this->dibatalkan,
            'kelas' => $this->whenLoaded('kelas', fn () => $this->kelas ? [
                'id' => (int) $this->kelas->idkelas,
                'nama' => $this->kelas->nama,
            ] : null, $this->kelas_snapshot ? ['id' => $this->kelas_idkelas, 'nama' => $this->kelas_snapshot] : null),
            'siswa' => $this->whenLoaded('siswa', fn () => $this->siswa ? [
                'id' => (int) $this->siswa->idsiswa,
                'nama' => $this->siswa->nama,
            ] : null),
            'diajukan_pada' => $this->diajukan_pada?->toIso8601String(),
            'diperiksa_pada' => $this->diperiksa_pada?->toIso8601String(),
            'diperiksa_oleh' => $this->whenLoaded('diperiksaOleh', fn () => $this->diperiksaOleh?->name),
            'catatan_pemeriksa' => $this->catatan_pemeriksa,
            'alasan_penolakan' => $this->status === 'ditolak' ? $this->catatan_pemeriksa : null,
            'lampiran' => $this->whenLoaded('lampiran', fn () => $this->lampiran->map(fn ($l) => [
                'id' => (int) $l->idpengajuanizinlampiran,
                'nama_asli' => $l->nama_asli,
                'mime' => $l->mime,
                'ukuran' => (int) $l->ukuran,
            ])->values(), []),
            'riwayat' => $this->whenLoaded('riwayat', fn () => $this->riwayat->sortBy('dibuat_pada')->values()->map(fn ($r) => [
                'aksi' => $r->aksi,
                'status_sebelum' => $r->status_sebelum,
                'status_sesudah' => $r->status_sesudah,
                'oleh_peran' => $r->oleh_peran,
                'catatan' => $r->catatan,
                'dibuat_pada' => $r->dibuat_pada?->toIso8601String(),
            ])->all(), []),
        ];
    }
}
