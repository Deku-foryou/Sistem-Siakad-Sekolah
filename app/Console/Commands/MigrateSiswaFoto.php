<?php

namespace App\Console\Commands;

use App\Models\Siswa;
use App\Services\FotoSiswaService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Memindahkan foto profil siswa dari disk publik ke disk privat.
 *
 * - `siswa.foto` tidak diubah (path relatif yang sama, disk berbeda).
 * - File tujuan tidak pernah ditimpa.
 * - Sumber dihapus hanya setelah ukuran dan SHA-256 terverifikasi.
 * - File publik yang tidak terdaftar tidak dihapus.
 */
class MigrateSiswaFoto extends Command
{
    protected $signature = 'siswa:migrate-foto
                            {--dry-run : Tampilkan rencana tanpa menyalin atau menghapus file}';

    protected $description = 'Pindahkan foto profil siswa dari storage publik ke storage privat (idempotent).';

    public function handle(FotoSiswaService $foto): int
    {
        $sourceDisk = Storage::disk('public');
        $targetDisk = Storage::disk(FotoSiswaService::DISK);
        $direktori = FotoSiswaService::DIRECTORY;
        $dryRun = (bool) $this->option('dry-run');

        $data = Siswa::query()
            ->whereNotNull('foto')
            ->where('foto', '!=', '')
            ->orderBy('idsiswa')
            ->get(['idsiswa', 'foto']);

        $terdaftar = $data->pluck('foto')->map(fn ($path) => (string) $path)->all();

        $dipindah = 0;
        $dilewati = 0;
        $masalah = 0;
        $gagal = 0;

        $this->info(($dryRun ? '[DRY-RUN] ' : '').'Migrasi foto siswa: '.count($data).' record.');

        foreach ($data as $siswa) {
            $relative = (string) $siswa->foto;
            $label = 'idsiswa='.$siswa->idsiswa;

            if (! $foto->namaValid($relative)) {
                $this->error('MASALAH  '.$label.' — path foto tidak valid, dilewati.');
                Log::warning('siswa:migrate-foto: path tidak valid', ['idsiswa' => $siswa->idsiswa]);
                $masalah++;

                continue;
            }

            $sumberAda = $sourceDisk->exists($relative);
            $tujuanAda = $targetDisk->exists($relative);

            if ($tujuanAda) {
                if ($sumberAda) {
                    $this->error('KONFLIK  '.$label.' — file tujuan sudah ada, sumber tidak dihapus/ditimpa.');
                    Log::warning('siswa:migrate-foto: konflik file tujuan', ['idsiswa' => $siswa->idsiswa]);
                    $masalah++;
                } else {
                    $this->line('SUDAH    '.$label.' — sudah ada di storage privat, dilewati.');
                    $dilewati++;
                }

                continue;
            }

            if (! $sumberAda) {
                $this->error('MASALAH  '.$label.' — file sumber tidak ditemukan di storage publik.');
                Log::warning('siswa:migrate-foto: file sumber tidak ditemukan', ['idsiswa' => $siswa->idsiswa]);
                $masalah++;

                continue;
            }

            if ($dryRun) {
                $this->line('RENCANA  '.$label.' — akan dipindahkan.');
                $dilewati++;

                continue;
            }

            try {
                $this->pindahkan($sourceDisk, $targetDisk, $relative);
                $this->info('PINDAH   '.$label.' — berhasil diverifikasi dan sumber dihapus.');
                Log::info('siswa:migrate-foto: file dipindahkan', ['idsiswa' => $siswa->idsiswa]);
                $dipindah++;
            } catch (\Throwable $e) {
                $this->error('GAGAL    '.$label.' — '.$e->getMessage());
                Log::error('siswa:migrate-foto: gagal memindahkan file', [
                    'idsiswa' => $siswa->idsiswa,
                    'exception' => get_class($e),
                ]);
                $gagal++;
            }
        }

        $tidakTerdaftar = 0;
        foreach ($sourceDisk->files($direktori) as $path) {
            if (! in_array(basename($path), $terdaftar, true)) {
                $this->warn('ABAIKAN  file publik tidak terdaftar di database (tidak dihapus).');
                $tidakTerdaftar++;
            }
        }

        $this->newLine();
        $this->line(sprintf(
            'Ringkasan%s: dipindah=%d, dilewati=%d, masalah=%d, gagal=%d, tidak-terdaftar=%d',
            $dryRun ? ' (dry-run)' : '',
            $dipindah,
            $dilewati,
            $masalah,
            $gagal,
            $tidakTerdaftar,
        ));

        return ($masalah > 0 || $gagal > 0) ? self::FAILURE : self::SUCCESS;
    }

    private function pindahkan($sourceDisk, $targetDisk, string $relative): void
    {
        if ($targetDisk->exists($relative)) {
            throw new \RuntimeException('file tujuan sudah ada, tidak ditimpa.');
        }

        $stream = $sourceDisk->readStream($relative);

        if (! is_resource($stream)) {
            throw new \RuntimeException('tidak dapat membaca file sumber.');
        }

        try {
            $tertulis = $targetDisk->writeStream($relative, $stream);

            if (! $tertulis || ! $targetDisk->exists($relative)) {
                throw new \RuntimeException('gagal menulis file tujuan.');
            }

            if ($sourceDisk->size($relative) !== $targetDisk->size($relative)) {
                throw new \RuntimeException('ukuran file tujuan tidak cocok, salinan dibatalkan.');
            }

            $hashSumber = $this->hashStream($sourceDisk, $relative);
            $hashTujuan = $this->hashStream($targetDisk, $relative);

            if ($hashSumber === null || $hashTujuan === null || ! hash_equals($hashSumber, $hashTujuan)) {
                throw new \RuntimeException('checksum file tujuan tidak cocok, salinan dibatalkan.');
            }

            if (! $sourceDisk->delete($relative)) {
                throw new \RuntimeException('file tujuan terverifikasi, tetapi file sumber gagal dihapus.');
            }
        } catch (\Throwable $e) {
            $this->bersihkanTujuan($targetDisk, $relative);

            throw $e;
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    private function hashStream($disk, string $relative): ?string
    {
        $stream = $disk->readStream($relative);

        if (! is_resource($stream)) {
            return null;
        }

        try {
            $context = hash_init('sha256');
            hash_update_stream($context, $stream);

            return hash_final($context);
        } catch (\Throwable) {
            return null;
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    private function bersihkanTujuan($targetDisk, string $relative): void
    {
        try {
            if ($targetDisk->exists($relative) && ! $targetDisk->delete($relative)) {
                Log::warning('siswa:migrate-foto: gagal membersihkan file tujuan parsial');
            }
        } catch (\Throwable $e) {
            Log::warning('siswa:migrate-foto: gagal membersihkan file tujuan parsial', [
                'exception' => get_class($e),
            ]);
        }
    }
}
