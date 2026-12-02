<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PengajuanIzinRiwayat extends Model
{
    protected $table = 'pengajuanizinriwayat';

    protected $primaryKey = 'idpengajuanizinriwayat';

    public $timestamps = false;

    protected $fillable = [
        'pengajuanizin_idpengajuanizin',
        'aksi',
        'status_sebelum',
        'status_sesudah',
        'oleh_user_id',
        'oleh_peran',
        'catatan',
        'metadata',
        'dibuat_pada',
    ];

    protected $casts = [
        'metadata' => 'array',
        'dibuat_pada' => 'datetime',
    ];

    public function pengajuan(): BelongsTo
    {
        return $this->belongsTo(PengajuanIzin::class, 'pengajuanizin_idpengajuanizin', 'idpengajuanizin');
    }

    public function oleh(): BelongsTo
    {
        return $this->belongsTo(User::class, 'oleh_user_id', 'id');
    }
}
