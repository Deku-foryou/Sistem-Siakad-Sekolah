<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Penyimpanan foto profil siswa pada disk privat.
 *
 * Nilai `siswa.foto` tetap berupa path relatif (`siswa/<nama-file>`), tetapi
 * sekarang diresolusi terhadap disk `private` (storage/app/private), bukan
 * disk `public`. Tidak ada perubahan schema.
 */
class FotoSiswaService
{
    public const DISK = 'private';

    public const DIRECTORY = 'siswa';

    private const MIME_EXTENSION = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];

    public function namaValid(?string $path): bool
    {
        if (! is_string($path) || $path === '') {
            return false;
        }

        $prefix = self::DIRECTORY.'/';

        if (! str_starts_with($path, $prefix)) {
            return false;
        }

        $nama = substr($path, strlen($prefix));

        if ($nama === '' || $nama !== basename($nama) || strpbrk($nama, '/\\') !== false) {
            return false;
        }

        if (str_contains($nama, '..')) {
            return false;
        }

        return (bool) preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*\.(jpg|jpeg|png|webp)$/i', $nama);
    }

    public function exists(?string $path): bool
    {
        return $this->namaValid($path)
            && Storage::disk(self::DISK)->exists((string) $path);
    }

    /**
     * Simpan foto baru. Nama dan ekstensi ditentukan server dari MIME aktual.
     */
    public function simpan(UploadedFile $file, int $siswaId): string
    {
        $mime = $this->mimeDariPath($file->getPathname());
        $ext = self::MIME_EXTENSION[$mime] ?? null;

        if ($ext === null) {
            throw new \InvalidArgumentException('Tipe file foto tidak didukung.');
        }

        $nama = 'siswa-'.$siswaId.'-'.now()->format('YmdHis').'-'.Str::random(12).'.'.$ext;
        $relative = self::DIRECTORY.'/'.$nama;
        $disk = Storage::disk(self::DISK);

        if ($disk->exists($relative)) {
            throw new \RuntimeException('File foto tujuan sudah ada.');
        }

        try {
            $stored = $file->storeAs(self::DIRECTORY, $nama, self::DISK);

            if ($stored === false || ! $disk->exists($relative)) {
                throw new \RuntimeException('Gagal menyimpan foto siswa.');
            }
        } catch (\Throwable $e) {
            $this->bersihkanFileBaru($relative);

            throw $e;
        }

        return $relative;
    }

    public function absolutePath(?string $path): ?string
    {
        if (! $this->namaValid($path)) {
            return null;
        }

        $disk = Storage::disk(self::DISK);

        if (! $disk->exists((string) $path)) {
            return null;
        }

        $root = realpath($disk->path(self::DIRECTORY));
        $file = realpath($disk->path((string) $path));

        if ($root === false || $file === false) {
            return null;
        }

        $prefix = rtrim($root, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR;

        if (strncmp($file, $prefix, strlen($prefix)) !== 0) {
            return null;
        }

        return $file;
    }

    public function mimeType(?string $absolutePath): ?string
    {
        if ($absolutePath === null) {
            return null;
        }

        $mime = $this->mimeDariPath($absolutePath);

        return isset(self::MIME_EXTENSION[$mime]) ? $mime : null;
    }

    public function hapus(?string $path, string $konteks = 'foto-siswa'): bool
    {
        if ($path === null || $path === '') {
            return true;
        }

        if (! $this->namaValid($path)) {
            Log::warning($konteks.': path foto tidak valid, tidak dihapus');

            return false;
        }

        try {
            $disk = Storage::disk(self::DISK);

            if (! $disk->exists($path)) {
                return true;
            }

            $terhapus = $disk->delete($path);

            if (! $terhapus) {
                Log::warning($konteks.': gagal menghapus foto siswa');
            }

            return (bool) $terhapus;
        } catch (\Throwable $e) {
            Log::warning($konteks.': gagal menghapus foto siswa', [
                'exception' => get_class($e),
            ]);

            return false;
        }
    }

    private function mimeDariPath(string $path): string
    {
        try {
            return (string) (new \finfo(FILEINFO_MIME_TYPE))->file($path);
        } catch (\Throwable) {
            return '';
        }
    }

    private function bersihkanFileBaru(string $relative): void
    {
        try {
            $disk = Storage::disk(self::DISK);

            if ($disk->exists($relative) && ! $disk->delete($relative)) {
                Log::warning('foto-siswa: gagal membersihkan file parsial');
            }
        } catch (\Throwable $e) {
            Log::warning('foto-siswa: gagal membersihkan file parsial', [
                'exception' => get_class($e),
            ]);
        }
    }
}
