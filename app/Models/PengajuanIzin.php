<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Pengajuan izin/sakit siswa. Read-mostly; perubahan hanya via Service.
 */
class PengajuanIzin extends Model
{
    public const JENIS_SAKIT = 'sakit';

    public const JENIS_IZIN = 'izin';

    public const JENIS = [self::JENIS_SAKIT, self::JENIS_IZIN];

    public const STATUS_MENUNGGU = 'menunggu';

    public const STATUS_DISETUJUI = 'disetujui';

    public const STATUS_DITOLAK = 'ditolak';

    public const STATUS = [self::STATUS_MENUNGGU, self::STATUS_DISETUJUI, self::STATUS_DITOLAK];

    protected $table = 'pengajuanizin';

    protected $primaryKey = 'idpengajuanizin';

    protected $fillable = [
        'siswa_idsiswa',
        'kelas_idkelas',
        'tahunajaran_idtahunajaran',
        'semester_idsemester',
        'kelas_snapshot',
        'jenis',
        'tanggal_mulai',
        'tanggal_selesai',
        'keterangan',
        'status',
        'diajukan_oleh',
        'diajukan_pada',
        'diperiksa_oleh',
        'diperiksa_pada',
        'catatan_pemeriksa',
        'dibatalkan',
        'dibatalkan_oleh',
        'dibatalkan_pada',
        'absensi_disinkronkan_pada',
    ];

    protected $casts = [
        'tanggal_mulai' => 'date',
        'tanggal_selesai' => 'date',
        'diajukan_pada' => 'datetime',
        'diperiksa_pada' => 'datetime',
        'dibatalkan_pada' => 'datetime',
        'absensi_disinkronkan_pada' => 'datetime',
        'dibatalkan' => 'boolean',
    ];

    public function siswa(): BelongsTo
    {
        return $this->belongsTo(Siswa::class, 'siswa_idsiswa', 'idsiswa');
    }

    public function kelas(): BelongsTo
    {
        return $this->belongsTo(Kelas::class, 'kelas_idkelas', 'idkelas');
    }

    public function tahunajaran(): BelongsTo
    {
        return $this->belongsTo(Tahunajaran::class, 'tahunajaran_idtahunajaran', 'idtahunajaran');
    }

    public function semester(): BelongsTo
    {
        return $this->belongsTo(Semester::class, 'semester_idsemester', 'idsemester');
    }

    public function diajukanOleh(): BelongsTo
    {
        return $this->belongsTo(User::class, 'diajukan_oleh', 'id');
    }

    public function diperiksaOleh(): BelongsTo
    {
        return $this->belongsTo(User::class, 'diperiksa_oleh', 'id');
    }

    public function lampiran(): HasMany
    {
        return $this->hasMany(PengajuanIzinLampiran::class, 'pengajuanizin_idpengajuanizin', 'idpengajuanizin');
    }

    public function riwayat(): HasMany
    {
        return $this->hasMany(PengajuanIzinRiwayat::class, 'pengajuanizin_idpengajuanizin', 'idpengajuanizin');
    }

    public function isMenunggu(): bool
    {
        return $this->status === self::STATUS_MENUNGGU && ! $this->dibatalkan;
    }
}
