<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Filter pencarian + pagination daftar teman sekelas.
 * Hanya pencarian nama & pagination; tidak ada parameter kelas/siswa dari client
 * yang dipercaya (kelas diverifikasi terpisah terhadap keanggotaan siswa).
 */
class KelasSiswaIndexRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'q' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
            'page' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
