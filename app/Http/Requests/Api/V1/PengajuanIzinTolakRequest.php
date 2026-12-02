<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

class PengajuanIzinTolakRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // kewenangan wali kelas diperiksa di service
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'alasan' => ['required', 'string', 'min:3', 'max:2000'],
        ];
    }
}
