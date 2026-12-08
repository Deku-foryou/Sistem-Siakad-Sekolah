<?php

namespace Tests\Feature\Docs;

use App\Models\Docs;
use App\Services\Docs\DocsFileService;
use Illuminate\Support\Facades\Storage;

class DocsMigrationCommandTest extends DocsTestCase
{
    private const DIREKTORI = DocsFileService::DIRECTORY;

    /**
     * Record docs milik database uji tidak boleh memengaruhi hasil command.
     * Arahkan semuanya ke file tujuan yang sudah ada (status: SUDAH/dilewati).
     */
    private function netralkanDokumenLain(): void
    {
        $nama = 'sudah-dipindahkan-sebelumnya.pdf';
        Storage::disk(DocsFileService::DISK)->put(self::DIREKTORI.'/'.$nama, 'SUDAH');
        Docs::query()->update(['content' => $nama]);
    }

    public function test_dry_run_tidak_menyalin_atau_menghapus_file(): void
    {
        Storage::fake('public');
        $this->netralkanDokumenLain();
        $nama = $this->namaFileUnik('lama');
        $this->buatDocs($nama, false);
        Storage::disk('public')->put(self::DIREKTORI.'/'.$nama, 'PDF-LAMA');

        $this->artisan('docs:migrate-files', ['--dry-run' => true])->assertExitCode(0);

        Storage::disk('public')->assertExists(self::DIREKTORI.'/'.$nama);
        Storage::disk(DocsFileService::DISK)->assertMissing(self::DIREKTORI.'/'.$nama);
    }

    public function test_migrasi_memindahkan_file_dan_aman_dijalankan_berulang(): void
    {
        Storage::fake('public');
        $this->netralkanDokumenLain();
        $nama = $this->namaFileUnik('lama');
        $this->buatDocs($nama, false);
        Storage::disk('public')->put(self::DIREKTORI.'/'.$nama, 'PDF-LAMA');

        // File publik yang tidak terdaftar tidak boleh dihapus.
        Storage::disk('public')->put(self::DIREKTORI.'/tidak-terdaftar.pdf', 'ORPHAN');

        $this->artisan('docs:migrate-files')->assertExitCode(0);

        Storage::disk(DocsFileService::DISK)->assertExists(self::DIREKTORI.'/'.$nama);
        Storage::disk('public')->assertMissing(self::DIREKTORI.'/'.$nama);
        Storage::disk('public')->assertExists(self::DIREKTORI.'/tidak-terdaftar.pdf');
        $this->assertSame('PDF-LAMA', Storage::disk(DocsFileService::DISK)->get(self::DIREKTORI.'/'.$nama));

        // Run kedua: file sumber sudah tidak ada, tujuan tetap ada.
        $this->artisan('docs:migrate-files')->assertExitCode(0);
        Storage::disk(DocsFileService::DISK)->assertExists(self::DIREKTORI.'/'.$nama);
    }

    public function test_file_tujuan_yang_sudah_ada_tidak_ditimpa(): void
    {
        Storage::fake('public');
        $this->netralkanDokumenLain();
        $nama = $this->namaFileUnik('konflik');
        $this->buatDocs($nama, false);
        Storage::disk('public')->put(self::DIREKTORI.'/'.$nama, 'SUMBER');
        Storage::disk(DocsFileService::DISK)->put(self::DIREKTORI.'/'.$nama, 'TUJUAN');

        $this->artisan('docs:migrate-files')->assertExitCode(1);

        $this->assertSame('TUJUAN', Storage::disk(DocsFileService::DISK)->get(self::DIREKTORI.'/'.$nama));
        $this->assertSame('SUMBER', Storage::disk('public')->get(self::DIREKTORI.'/'.$nama));
    }

    public function test_file_sumber_hilang_dilaporkan_sebagai_masalah(): void
    {
        Storage::fake('public');
        $this->netralkanDokumenLain();
        $this->buatDocs($this->namaFileUnik('hilang'), false);

        $this->artisan('docs:migrate-files')->assertExitCode(1);
    }
}
