<?php

namespace App\Console\Commands;

use App\Models\Docs;
use App\Services\Docs\DocsFileService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Memindahkan PDF dokumentasi dari storage publik (lama) ke storage privat.
 *
 * Aman dijalankan berulang:
 * - file tujuan yang sudah ada tidak pernah ditimpa;
 * - file sumber hanya dihapus setelah salinan tujuan terverifikasi (ukuran + sha256);
 * - file publik yang tidak terdaftar di tabel docs tidak disentuh.
 */
class MigrateDocsFiles extends Command
{
    protected $signature = 'docs:migrate-files
                            {--dry-run : Tampilkan rencana tanpa menyalin atau menghapus file}';

    protected $description = 'Pindahkan PDF dokumentasi dari storage publik ke storage privat (idempotent).';

    public function handle(DocsFileService $files): int
    {
        $sourceDisk = Storage::disk('public');
        $targetDisk = Storage::disk(DocsFileService::DISK);
        $direktori = DocsFileService::DIRECTORY;
        $dryRun = (bool) $this->option('dry-run');

        $dokumen = Docs::query()->orderBy('iddocs')->get(['iddocs', 'content']);
        $terdaftar = $dokumen->pluck('content')->filter()->map(fn ($nama) => (string) $nama)->all();

        $dipindah = 0;
        $dilewati = 0;
        $masalah = 0;
        $gagal = 0;

        $this->info(($dryRun ? '[DRY-RUN] ' : '').'Migrasi file dokumentasi: '.count($dokumen).' record.');

        foreach ($dokumen as $doc) {
            $nama = (string) $doc->content;
            $label = 'iddocs='.$doc->iddocs.' nama='.$this->tampilkanNama($nama);

            if (! $files->namaValid($nama)) {
                $this->error('MASALAH  '.$label.' — nama file tidak valid, dilewati.');
                Log::warning('docs:migrate-files: nama file tidak valid', ['iddocs' => $doc->iddocs]);
                $masalah++;

                continue;
            }

            $relative = $direktori.'/'.$nama;
            $sumberAda = $sourceDisk->exists($relative);
            $tujuanAda = $targetDisk->exists($relative);

            if ($tujuanAda) {
                if ($sumberAda) {
                    $this->error('KONFLIK  '.$label.' — file tujuan sudah ada, sumber TIDAK dihapus/ditimpa.');
                    Log::warning('docs:migrate-files: konflik file tujuan', ['iddocs' => $doc->iddocs, 'nama' => $nama]);
                    $masalah++;
                } else {
                    $this->line('SUDAH    '.$label.' — sudah ada di storage privat, dilewati.');
                    $dilewati++;
                }

                continue;
            }

            if (! $sumberAda) {
                $this->error('MASALAH  '.$label.' — file sumber tidak ditemukan di storage publik.');
                Log::warning('docs:migrate-files: file sumber tidak ditemukan', ['iddocs' => $doc->iddocs, 'nama' => $nama]);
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
                Log::info('docs:migrate-files: file dipindahkan', ['iddocs' => $doc->iddocs, 'nama' => $nama]);
                $dipindah++;
            } catch (\Throwable $e) {
                $this->error('GAGAL    '.$label.' — '.$e->getMessage());
                Log::error('docs:migrate-files: gagal memindahkan file', [
                    'iddocs' => $doc->iddocs,
                    'nama' => $nama,
                    'exception' => get_class($e),
                ]);
                $gagal++;
            }
        }

        // Laporkan file publik yang tidak terdaftar, tanpa menghapusnya.
        $tidakTerdaftar = 0;
        foreach ($sourceDisk->files($direktori) as $path) {
            $nama = basename($path);

            if (! in_array($nama, $terdaftar, true)) {
                $this->warn('ABAIKAN  file publik tidak terdaftar di database: '.$this->tampilkanNama($nama).' (tidak dihapus).');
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

        if ($dryRun) {
            $this->comment('Dry-run: tidak ada file yang disalin atau dihapus.');
        }

        return ($masalah > 0 || $gagal > 0) ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Salin lintas disk, verifikasi ukuran + sha256, lalu hapus sumber.
     */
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

            $ukuranSumber = $sourceDisk->size($relative);
            $ukuranTujuan = $targetDisk->size($relative);

            if ($ukuranSumber !== $ukuranTujuan) {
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

    /**
     * SHA-256 melalui stream disk, tanpa mengandalkan path lokal.
     */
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

    /**
     * Bersihkan file tujuan parsial tanpa menutupi exception asli.
     */
    private function bersihkanTujuan($targetDisk, string $relative): void
    {
        try {
            if ($targetDisk->exists($relative) && ! $targetDisk->delete($relative)) {
                Log::warning('docs:migrate-files: gagal membersihkan file tujuan parsial');
            }
        } catch (\Throwable $e) {
            Log::warning('docs:migrate-files: gagal membersihkan file tujuan parsial', [
                'exception' => get_class($e),
            ]);
        }
    }

    private function tampilkanNama(string $nama): string
    {
        return $nama === '' ? '(kosong)' : $nama;
    }
}
