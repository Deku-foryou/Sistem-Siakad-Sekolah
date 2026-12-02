<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PengajuanIzinLampiran extends Model
{
    protected $table = 'pengajuanizinlampiran';

    protected $primaryKey = 'idpengajuanizinlampiran';

    protected $fillable = [
        'pengajuanizin_idpengajuanizin',
        'nama_asli',
        'nama_penyimpanan',
        'disk',
        'mime',
        'ukuran',
        'checksum_sha256',
        'diunggah_oleh',
    ];

    protected $casts = [
        'ukuran' => 'integer',
    ];

    public function pengajuan(): BelongsTo
    {
        return $this->belongsTo(PengajuanIzin::class, 'pengajuanizin_idpengajuanizin', 'idpengajuanizin');
    }
}
