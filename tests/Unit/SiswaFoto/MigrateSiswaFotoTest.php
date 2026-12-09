<?php

namespace Tests\Unit\SiswaFoto;

use App\Console\Commands\MigrateSiswaFoto;
use Tests\TestCase;

/**
 * Menguji mekanisme salin/verifikasi/cleanup migrasi foto tanpa database.
 */
class MigrateSiswaFotoTest extends TestCase
{
    private const REL = 'siswa/foto.png';

    private function command(): MigrateSiswaFoto
    {
        return $this->app->make(MigrateSiswaFoto::class);
    }

    private function pindahkan(ArrayDisk $source, ArrayDisk $target): void
    {
        $method = new \ReflectionMethod(MigrateSiswaFoto::class, 'pindahkan');
        $method->setAccessible(true);
        $method->invoke($this->command(), $source, $target, self::REL);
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

    public function test_gagal_tulis_membersihkan_tujuan_dan_mempertahankan_sumber(): void
    {
        $source = new ArrayDisk([self::REL => 'FOTO-ASLI']);
        $target = new ArrayDisk([], 'gagal-tulis');

        $this->expectGagal(fn () => $this->pindahkan($source, $target));

        $this->assertSame('FOTO-ASLI', $source->files[self::REL]);
        $this->assertArrayNotHasKey(self::REL, $target->files);
        $this->assertGreaterThanOrEqual(1, $target->deleteCalls);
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
}

/**
 * Disk in-memory minimal untuk mensimulasikan kegagalan filesystem.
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
        if (! array_key_exists($path, $this->files)) {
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
            $this->files[$path] = substr($isi, 0, 1);

            throw new \RuntimeException('uji-gagal-tulis');
        }

        $this->files[$path] = $isi;

        return true;
    }

    public function size(string $path): int|false
    {
        return array_key_exists($path, $this->files) ? strlen($this->files[$path]) : false;
    }

    public function delete(string $path): bool
    {
        $this->deleteCalls++;
        unset($this->files[$path]);

        return true;
    }
}
