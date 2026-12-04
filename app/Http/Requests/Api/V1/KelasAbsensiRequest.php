<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Filter tanggal untuk rekap/riwayat absensi kelas.
 * `tanggal` (satu hari) menang atas rentang `dari`/`sampai`.
 * Status tidak bisa difilter dari client pada endpoint agregat kelas
 * (tidak ada parameter status; hanya tanggal).
 */
class KelasAbsensiRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'tanggal' => ['nullable', 'date_format:Y-m-d'],
            'dari' => ['nullable', 'date_format:Y-m-d'],
            'sampai' => ['nullable', 'date_format:Y-m-d'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
            'page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    /** @return array<int, callable> */
    public function after(): array
    {
        return [
            function ($validator) {
                $dari = $this->input('dari');
                $sampai = $this->input('sampai');

                if ($dari && $sampai && $dari > $sampai) {
                    $validator->errors()->add('dari', 'Tanggal awal tidak boleh melebihi tanggal akhir.');
                }
            },
        ];
    }
}
