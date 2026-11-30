<?php

namespace App\Http\Resources\Api\V1;

use App\Services\Payments\PaymentService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TagihanResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        // OPTIMIZED: hitung `terpakai` SEKALI; `sisa` diturunkan dari hasilnya
        // (sebelumnya memanggil `terpakaiTagihan` dua kali = 4 query per baris).
        // Bila controller sudah mem-prime agregasi batch (PaymentService::attachTerpakai),
        // pakai itu; jangan query per item.
        $terpakai = $this->resource->getAttribute(PaymentService::TERPAKAI_ATTRIBUTE);

        if ($terpakai === null) {
            $terpakai = PaymentService::terpakaiTagihan($this->resource);
        } else {
            $terpakai = (int) $terpakai;
        }

        return [
            'id' => $this->idtagihan,
            'nama' => $this->nama,
            'nominal' => (int) $this->total_tagihan,
            'terbayar' => $terpakai,
            // sisa = total - terpakai, dengan `max(0, ...)` identik PaymentService::sisaTagihan.
            'sisa' => max(0, (int) $this->total_tagihan - $terpakai),
            'status' => $this->status,
            'jatuh_tempo' => $this->tanggal_jatuh_tempo?->format('Y-m-d'),
        ];
    }
}
