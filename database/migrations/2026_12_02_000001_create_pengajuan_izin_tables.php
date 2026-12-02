<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * FITUR PENGAJUAN IZIN & SAKIT SISWA (additive, backward-compatible, IDEMPOTENT).
 *
 * Membuat 3 tabel baru; TIDAK mengubah tabel absensi (`absensi_harian` /
 * `absensi_perjam`), enum status absensi, histori absensi lama, atau tabel lain.
 * Foreign key `restrictOnDelete`. Rollback aman (drop hanya tabel baru, urutan balik).
 *
 * Idempoten + re-runnable: aman bila sebagian sudah dibuat (mis. recovery dari
 * percobaan sebelumnya yang gagal karena identifier terlalu panjang). Nama index
 * SELALU pendek (<=64 karakter) untuk MySQL 8.0.30.
 */
return new class extends Migration
{
    public function up(): void
    {
        // ---------------- pengajuanizin ----------------
        if (! Schema::hasTable('pengajuanizin')) {
            Schema::create('pengajuanizin', function (Blueprint $table) {
                $table->increments('idpengajuanizin');
                $table->unsignedInteger('siswa_idsiswa');
                $table->unsignedInteger('kelas_idkelas');
                $table->unsignedInteger('tahunajaran_idtahunajaran');
                $table->unsignedInteger('semester_idsemester');
                $table->string('kelas_snapshot', 100)->nullable();
                $table->enum('jenis', ['sakit', 'izin']);
                $table->date('tanggal_mulai');
                $table->date('tanggal_selesai');
                $table->text('keterangan');
                $table->enum('status', ['menunggu', 'disetujui', 'ditolak'])->default('menunggu');
                $table->unsignedBigInteger('diajukan_oleh');
                $table->timestamp('diajukan_pada')->nullable();
                $table->unsignedBigInteger('diperiksa_oleh')->nullable();
                $table->timestamp('diperiksa_pada')->nullable();
                $table->text('catatan_pemeriksa')->nullable();
                $table->boolean('dibatalkan')->default(false);
                $table->unsignedBigInteger('dibatalkan_oleh')->nullable();
                $table->timestamp('dibatalkan_pada')->nullable();
                $table->timestamp('absensi_disinkronkan_pada')->nullable();
                $table->timestamps();
            });
        }

        // index (nama pendek, <=64 chars); idempoten
        $this->addIndex('pengajuanizin', ['siswa_idsiswa', 'status'], 'pizin_siswa_status_idx');
        $this->addIndex('pengajuanizin', ['siswa_idsiswa', 'tanggal_mulai', 'tanggal_selesai'], 'pizin_siswa_rentang_idx');
        $this->addIndex('pengajuanizin', ['kelas_idkelas', 'status'], 'pizin_kelas_status_idx');
        $this->addIndex('pengajuanizin', ['kelas_idkelas', 'tanggal_mulai', 'tanggal_selesai'], 'pizin_kelas_rentang_idx');
        $this->addIndex('pengajuanizin', ['semester_idsemester', 'tahunajaran_idtahunajaran'], 'pizin_semester_ta_idx');

        // foreign key; idempoten
        $this->addFk('pengajuanizin', 'siswa_idsiswa', 'siswa', 'idsiswa', 'pizin_siswa_fk');
        $this->addFk('pengajuanizin', 'kelas_idkelas', 'kelas', 'idkelas', 'pizin_kelas_fk');
        $this->addFk('pengajuanizin', 'tahunajaran_idtahunajaran', 'tahunajaran', 'idtahunajaran', 'pizin_ta_fk');
        $this->addFk('pengajuanizin', 'semester_idsemester', 'semester', 'idsemester', 'pizin_semester_fk');
        $this->addFk('pengajuanizin', 'diajukan_oleh', 'users', 'id', 'pizin_diajukan_fk');
        $this->addFk('pengajuanizin', 'diperiksa_oleh', 'users', 'id', 'pizin_diperiksa_fk');
        $this->addFk('pengajuanizin', 'dibatalkan_oleh', 'users', 'id', 'pizin_dibatalkan_fk');

        // ---------------- pengajuanizinlampiran ----------------
        if (! Schema::hasTable('pengajuanizinlampiran')) {
            Schema::create('pengajuanizinlampiran', function (Blueprint $table) {
                $table->increments('idpengajuanizinlampiran');
                $table->unsignedInteger('pengajuanizin_idpengajuanizin');
                $table->string('nama_asli', 255);
                $table->string('nama_penyimpanan', 255);
                $table->string('disk', 50)->default('local');
                $table->string('mime', 100);
                $table->unsignedBigInteger('ukuran');
                $table->string('checksum_sha256', 64)->nullable();
                $table->unsignedBigInteger('diunggah_oleh');
                $table->timestamps();
            });
        }
        $this->addIndex('pengajuanizinlampiran', ['pengajuanizin_idpengajuanizin'], 'pizin_lampiran_pizin_idx');
        $this->addFk('pengajuanizinlampiran', 'pengajuanizin_idpengajuanizin', 'pengajuanizin', 'idpengajuanizin', 'pizin_lampiran_pizin_fk', 'cascade');
        $this->addFk('pengajuanizinlampiran', 'diunggah_oleh', 'users', 'id', 'pizin_lampiran_user_fk');

        // ---------------- pengajuanizinriwayat ----------------
        if (! Schema::hasTable('pengajuanizinriwayat')) {
            Schema::create('pengajuanizinriwayat', function (Blueprint $table) {
                $table->increments('idpengajuanizinriwayat');
                $table->unsignedInteger('pengajuanizin_idpengajuanizin');
                $table->string('aksi', 50);
                $table->string('status_sebelum', 20)->nullable();
                $table->string('status_sesudah', 20)->nullable();
                $table->unsignedBigInteger('oleh_user_id')->nullable();
                $table->string('oleh_peran', 50)->nullable();
                $table->text('catatan')->nullable();
                $table->json('metadata')->nullable();
                $table->timestamp('dibuat_pada');
            });
        }
        $this->addIndex('pengajuanizinriwayat', ['pengajuanizin_idpengajuanizin'], 'pizin_riwayat_pizin_idx');
        $this->addFk('pengajuanizinriwayat', 'pengajuanizin_idpengajuanizin', 'pengajuanizin', 'idpengajuanizin', 'pizin_riwayat_pizin_fk', 'cascade');
        $this->addFk('pengajuanizinriwayat', 'oleh_user_id', 'users', 'id', 'pizin_riwayat_user_fk');
    }

    public function down(): void
    {
        Schema::dropIfExists('pengajuanizinriwayat');
        Schema::dropIfExists('pengajuanizinlampiran');
        Schema::dropIfExists('pengajuanizin');
    }

    private function addIndex(string $table, array $columns, string $name): void
    {
        if (Schema::hasTable($table) && ! Schema::hasIndex($table, $name)) {
            Schema::table($table, fn (Blueprint $t) => $t->index($columns, $name));
        }
    }

    private function addFk(string $table, string $column, string $on, string $references, string $name, string $onDelete = 'restrict'): void
    {
        if (! Schema::hasTable($table) || ! Schema::hasTable($on)) {
            return;
        }

        // cek FK sudah ada (tidak menulis ulang)
        $exists = DB::selectOne(
            'SELECT COUNT(*) AS c FROM information_schema.KEY_COLUMN_USAGE '.
            'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_NAME = ? AND REFERENCED_TABLE_NAME IS NOT NULL',
            [$table, $name]
        );
        if ($exists && (int) $exists->c > 0) {
            return;
        }

        Schema::table($table, function (Blueprint $t) use ($column, $on, $references, $name, $onDelete) {
            $fk = $t->foreign($column, $name)->references($references)->on($on);
            $onDelete === 'cascade' ? $fk->cascadeOnDelete() : $fk->restrictOnDelete();
        });
    }
};
