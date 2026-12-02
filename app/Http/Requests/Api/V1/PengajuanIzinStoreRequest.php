<?php

namespace App\Http\Requests\Api\V1;

use App\Models\PengajuanIzin;
use Illuminate\Foundation\Http\FormRequest;

class PengajuanIzinStoreRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->level === 'siswa';
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            // identitas siswa/kelas TIDAK diterima dari client; ditentukan server-side.
            'jenis' => ['required', 'string', 'in:'.implode(',', PengajuanIzin::JENIS)],
            'tanggal_mulai' => ['required', 'date_format:Y-m-d'],
            'tanggal_selesai' => ['required', 'date_format:Y-m-d', 'after_or_equal:tanggal_mulai'],
            'keterangan' => ['required', 'string', 'min:3', 'max:2000'],
            // lampiran opsional; maksimal 1; PDF/JPG/JPEG/PNG; maks 5 MB; validasi isi file.
            'lampiran' => ['nullable', 'file', 'max:5120', 'mimes:pdf,jpg,jpeg,png', 'mimetypes:application/pdf,image/jpeg,image/png'],
        ];
    }
}
