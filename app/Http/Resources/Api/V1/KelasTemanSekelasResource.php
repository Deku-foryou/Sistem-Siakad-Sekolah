<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Teman sekelas (anggota rombel sama). Resource diterapkan pada Kelassiswa
 * dengan relasi `siswa` ter-eager-load.
 *
 * Hanya field aman: id, nama, foto. Tidak ada telepon, alamat, orang tua,
 * kredensial, NIS/NISN, status absensi individual, catatan, atau data pribadi.
 */
class KelasTemanSekelasResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        /** @var \App\Models\Siswa|null $siswa */
        $siswa = $this->siswa;

        return [
            'id' => $siswa ? (int) $siswa->idsiswa : null,
            'nama' => $siswa?->nama,
            'foto' => $siswa?->foto ? route('siswa.foto', $siswa->idsiswa) : null,
        ];
    }
}
