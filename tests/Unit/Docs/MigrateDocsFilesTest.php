<?php

namespace Tests\Unit\Docs;

use App\Console\Commands\MigrateDocsFiles;
use Tests\TestCase;

/**
 * Menguji mekanisme salin/verifikasi/cleanup command migrasi tanpa database.
 */
class MigrateDocsFilesTest extends TestCase
{
    private const REL = 'tutorial-website/dokumen.pdf';

    private function command(): MigrateDocsFiles
    {
        return $this->app->make(MigrateDocsFiles::class);
    }

    private function pindahkan(ArrayDisk $source, ArrayDisk $target): void
    {
        $method = new \ReflectionMethod(MigrateDocsFiles::class, 'pindahkan');
        $method->setAccessible(true);
        $method->invoke($this->command(), $source, $target, self::REL);
    }

    private function hashStream(ArrayDisk $disk): ?string
    {
        $method = new \ReflectionMethod(MigrateDocsFiles::class, 'hashStream');
        $method->setAccessible(true);

        return $method->invoke($this->command(), $disk, self::REL);
    }

    private function expectGagal(callable $aksi): void
    {
        try {
            $aksi();
            $this->fail('Exception seharusnya dilempar.');
        } catch (\RuntimeException) {
            // diharapkan
        }
    }

    public function test_migrasi_sukses_menyalin_memverifikasi_dan_menghapus_sumber(): void
    {
        $source = new ArrayDisk([self::REL => 'PDF-ASLI']);
        $target = new ArrayDisk;

        $this->pindahkan($source, $target);

        $this->assertArrayNotHasKey(self::REL, $source->files);
        $this->assertSame('PDF-ASLI', $target->files[self::REL]);
    }

    public function test_gagal_tulis_membersihkan_tujuan_dan_mempertahankan_sumber(): void
    {
        $source = new ArrayDisk([self::REL => 'PDF-ASLI']);
        $target = new ArrayDisk([], 'gagal-tulis');

        $this->expectGagal(fn () => $this->pindahkan($source, $target));

        $this->assertSame('PDF-ASLI', $source->files[self::REL]);
        $this->assertArrayNotHasKey(self::REL, $target->files);
        $this->assertGreaterThanOrEqual(1, $target->deleteCalls);
    }

    public function test_gagal_ukuran_membersihkan_tujuan_dan_mempertahankan_sumber(): void
    {
        $source = new ArrayDisk([self::REL => 'PDF-ASLI']);
        $target = new ArrayDisk([], 'ukuran-salah');

        $this->expectGagal(fn () => $this->pindahkan($source, $target));

        $this->assertSame('PDF-ASLI', $source->files[self::REL]);
        $this->assertArrayNotHasKey(self::REL, $target->files);
    }

    public function test_gagal_checksum_membersihkan_tujuan_dan_mempertahankan_sumber(): void
    {
        $source = new ArrayDisk([self::REL => 'ABCDEF']);
        $target = new ArrayDisk([], 'isi-salah');

        $this->expectGagal(fn () => $this->pindahkan($source, $target));

        $this->assertSame('ABCDEF', $source->files[self::REL]);
        $this->assertArrayNotHasKey(self::REL, $target->files);
    }

    public function test_gagal_baca_tidak_membuat_tujuan(): void
    {
        $source = new ArrayDisk([self::REL => 'PDF-ASLI'], 'gagal-baca');
        $target = new ArrayDisk;

        $this->expectGagal(fn () => $this->pindahkan($source, $target));

        $this->assertArrayNotHasKey(self::REL, $target->files);
    }

    public function test_file_tujuan_yang_sudah_ada_tidak_dihapus(): void
    {
        $source = new ArrayDisk([self::REL => 'SUMBER']);
        $target = new ArrayDisk([self::REL => 'TUJUAN-LAMA']);

        $this->expectGagal(fn () => $this->pindahkan($source, $target));

        $this->assertSame('TUJUAN-LAMA', $target->files[self::REL]);
        $this->assertSame(0, $target->deleteCalls);
        $this->assertSame('SUMBER', $source->files[self::REL]);
    }

    public function test_hash_stream_tidak_membutuhkan_path_lokal(): void
    {
        $disk = new ArrayDisk([self::REL => 'PDF-ASLI']);

        $this->assertSame(hash('sha256', 'PDF-ASLI'), $this->hashStream($disk));
    }
}

/**
 * Disk in-memory minimal untuk mensimulasikan kegagalan filesystem.
 * Sengaja TIDAK memiliki method path().
 */
final class ArrayDisk
{
    public array $files;

    public string $mode;

    public int $deleteCalls = 0;

    public function __construct(array $files = [], string $mode = 'normal')
    {
        $this->files = $files;
        $this->mode = $mode;
    }

    public function exists(string $path): bool
    {
        return array_key_exists($path, $this->files);
    }

    public function readStream(string $path)
    {
        if ($this->mode === 'gagal-baca' || ! array_key_exists($path, $this->files)) {
            return false;
        }

        $stream = fopen('php://temp', 'r+');
        fwrite($stream, $this->files[$path]);
        rewind($stream);

        return $stream;
    }

    public function writeStream(string $path, $stream): bool
    {
        $isi = stream_get_contents($stream);

        if ($this->mode === 'gagal-tulis') {
            // Tulis parsial lalu gagal, seperti disk penuh / I/O error.
            $this->files[$path] = substr($isi, 0, 1);

            throw new \RuntimeException('uji-gagal-tulis');
        }

        $this->files[$path] = $this->mode === 'isi-salah' ? strrev($isi) : $isi;

        return true;
    }

    public function size(string $path): int|false
    {
        if (! array_key_exists($path, $this->files)) {
            return false;
        }

        $ukuran = strlen($this->files[$path]);

        return $this->mode === 'ukuran-salah' ? $ukuran + 1 : $ukuran;
    }

    public function delete(string $path): bool
    {
        $this->deleteCalls++;
        unset($this->files[$path]);

        return true;
    }
}
