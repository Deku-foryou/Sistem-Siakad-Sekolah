<?php

namespace App\Services\Docs;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Satu pintu operasi file dokumentasi (PDF).
 *
 * Seluruh file dokumentasi berada di disk privat `dokumentasi`
 * (root: storage/app/private) di dalam direktori `tutorial-website`.
 * Nama file di kolom `docs.content` tidak pernah diubah oleh service ini.
 */
class DocsFileService
{
    public const DISK = 'dokumentasi';

    public const DIRECTORY = 'tutorial-website';

    /**
     * Validasi nama file secara ketat: hanya satu segmen nama file PDF.
     * Menolak path traversal, separator path, dan nama kosong.
     */
    public function namaValid(?string $nama): bool
    {
        if (! is_string($nama) || $nama === '') {
            return false;
        }

        if ($nama !== basename($nama) || strpbrk($nama, '/\\') !== false || str_contains($nama, '..')) {
            return false;
        }

        return (bool) preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*\.pdf$/i', $nama);
    }

    public function relativePath(string $nama): string
    {
        return self::DIRECTORY.'/'.$nama;
    }

    public function exists(?string $nama): bool
    {
        if (! $this->namaValid($nama)) {
            return false;
        }

        return Storage::disk(self::DISK)->exists($this->relativePath($nama));
    }

    /**
     * Simpan file upload ke disk privat. Melempar exception bila gagal,
     * setelah membersihkan file parsial yang mungkin terlanjur dibuat.
     */
    public function store(UploadedFile $file, string $nama): void
    {
        if (! $this->namaValid($nama)) {
            throw new \InvalidArgumentException('Nama file dokumentasi tidak valid.');
        }

        $relative = $this->relativePath($nama);
        $disk = Storage::disk(self::DISK);

        // Jangan menimpa file yang sudah ada; cleanup hanya untuk file baru.
        if ($disk->exists($relative)) {
            throw new \RuntimeException('File dokumentasi tujuan sudah ada.');
        }

        try {
            $stored = $file->storeAs(self::DIRECTORY, $nama, self::DISK);

            if ($stored === false || ! $disk->exists($relative)) {
                throw new \RuntimeException('Gagal menyimpan file dokumentasi.');
            }
        } catch (\Throwable $e) {
            $this->bersihkanFileBaru($relative);

            throw $e;
        }
    }

    /**
     * Hapus file parsial hasil operasi yang gagal. Kegagalan cleanup dicatat,
     * tidak pernah menutupi exception asli.
     */
    private function bersihkanFileBaru(string $relative): void
    {
        try {
            $disk = Storage::disk(self::DISK);

            if ($disk->exists($relative) && ! $disk->delete($relative)) {
                Log::warning('docs-store: gagal membersihkan file parsial');
            }
        } catch (\Throwable $e) {
            Log::warning('docs-store: gagal membersihkan file parsial', [
                'exception' => get_class($e),
            ]);
        }
    }

    /**
     * Hapus file dokumentasi. Kegagalan filesystem dicatat, tidak dilempar,
     * agar data database yang sudah berhasil disimpan tidak ikut dibatalkan.
     */
    public function delete(?string $nama, string $konteks = 'docs'): bool
    {
        if ($nama === null || $nama === '') {
            return true;
        }

        if (! $this->namaValid($nama)) {
            Log::warning($konteks.': nama file dokumentasi tidak valid, tidak dihapus', [
                'nama' => $nama,
            ]);

            return false;
        }

        $relative = $this->relativePath($nama);

        try {
            $disk = Storage::disk(self::DISK);

            if (! $disk->exists($relative)) {
                return true;
            }

            $terhapus = $disk->delete($relative);

            if (! $terhapus) {
                Log::warning($konteks.': gagal menghapus file dokumentasi', ['nama' => $nama]);
            }

            return (bool) $terhapus;
        } catch (\Throwable $e) {
            Log::warning($konteks.': gagal menghapus file dokumentasi', [
                'nama' => $nama,
                'exception' => get_class($e),
            ]);

            return false;
        }
    }

    /**
     * Path absolut file yang aman, atau null bila tidak ada / di luar folder.
     * Hasil realpath diverifikasi tetap berada di bawah direktori dokumentasi.
     */
    public function absolutePath(?string $nama): ?string
    {
        if (! $this->namaValid($nama)) {
            return null;
        }

        $disk = Storage::disk(self::DISK);
        $relative = $this->relativePath($nama);

        if (! $disk->exists($relative)) {
            return null;
        }

        $root = realpath($disk->path(self::DIRECTORY));
        $path = realpath($disk->path($relative));

        if ($root === false || $path === false) {
            return null;
        }

        $prefix = rtrim($root, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR;

        if (strncmp($path, $prefix, strlen($prefix)) !== 0) {
            return null;
        }

        return $path;
    }
}
