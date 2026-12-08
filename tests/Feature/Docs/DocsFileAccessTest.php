<?php

namespace Tests\Feature\Docs;

use App\Services\Docs\DocsFileService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class DocsFileAccessTest extends DocsTestCase
{
    public function test_role_yang_diizinkan_dapat_membaca_pdf(): void
    {
        $docs = $this->buatDocs($this->namaFileUnik(), true);

        foreach (['superadmin', 'admin', 'guru', 'siswa', 'wali'] as $level) {
            $user = $this->buatUser($level);

            $response = $this->actingAs($user)->get(route('docs.file', $docs->iddocs));

            $response->assertOk();
            $response->assertHeader('Content-Type', 'application/pdf');
            $response->assertHeader('X-Content-Type-Options', 'nosniff');
            $this->assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
            $this->assertStringStartsWith('inline', (string) $response->headers->get('Content-Disposition'));
        }
    }

    public function test_pengguna_tanpa_autentikasi_tidak_dapat_membaca_pdf(): void
    {
        $docs = $this->buatDocs($this->namaFileUnik(), true);

        $this->get(route('docs.file', $docs->iddocs))
            ->assertRedirect(route('login'));
    }

    public function test_role_yang_tidak_diizinkan_mendapat_403(): void
    {
        $docs = $this->buatDocs($this->namaFileUnik(), true);
        $user = $this->buatUser('walikelas');

        $this->actingAs($user)
            ->get(route('docs.file', $docs->iddocs))
            ->assertForbidden();
    }

    public function test_dokumen_tidak_ditemukan_mendapat_404(): void
    {
        $user = $this->buatUser('admin');

        $this->actingAs($user)
            ->get(route('docs.file', 999999999))
            ->assertNotFound();
    }

    public function test_file_tidak_ditemukan_mendapat_404(): void
    {
        $docs = $this->buatDocs($this->namaFileUnik(), false);
        $user = $this->buatUser('admin');

        $this->actingAs($user)
            ->get(route('docs.file', $docs->iddocs))
            ->assertNotFound();
    }

    public function test_path_traversal_ditolak(): void
    {
        $user = $this->buatUser('admin');

        // File nyata di luar direktori dokumentasi, sebagai target traversal.
        Storage::disk(DocsFileService::DISK)->put('rahasia.pdf', '%PDF-1.4 rahasia');

        foreach (['../rahasia.pdf', 'tutorial-website/../rahasia.pdf', 'sub/rahasia.pdf', '..\\rahasia.pdf', '.env.pdf'] as $nama) {
            $docs = $this->buatDocs($nama, false);

            $this->actingAs($user)
                ->get(route('docs.file', $docs->iddocs))
                ->assertNotFound();
        }
    }

    public function test_file_non_pdf_dengan_ekstensi_pdf_ditolak(): void
    {
        $nama = $this->namaFileUnik('palsu');
        Storage::disk(DocsFileService::DISK)->put(
            DocsFileService::DIRECTORY.'/'.$nama,
            'INI BUKAN PDF',
        );
        $docs = $this->buatDocs($nama, false);
        $user = $this->buatUser('admin');

        $this->actingAs($user)
            ->get(route('docs.file', $docs->iddocs))
            ->assertNotFound();
    }

    public function test_rate_limit_berlaku_per_pengguna(): void
    {
        config(['siakad.docs_file_rate_limit_per_minute' => 2]);

        $docs = $this->buatDocs($this->namaFileUnik(), true);
        $url = route('docs.file', $docs->iddocs);
        $userA = $this->buatUser('admin');
        $userB = $this->buatUser('admin');

        $this->actingAs($userA)->get($url)->assertOk();
        $this->actingAs($userA)->get($url)->assertOk();
        $this->actingAs($userA)->get($url)->assertStatus(429);

        // Kuota pengguna lain terpisah.
        $this->actingAs($userB)->get($url)->assertOk();
    }

    public function test_pengujian_memakai_database_test_terpisah(): void
    {
        $this->assertSame('testing', DB::getDefaultConnection());
        $this->assertSame(
            config('database.connections.testing.database'),
            DB::connection()->getDatabaseName(),
        );
        $this->assertNotSame(
            config('database.connections.mysql.database'),
            DB::connection()->getDatabaseName(),
        );
    }

    public function test_preview_iframe_menggunakan_route_privat(): void
    {
        $docs = $this->buatDocs($this->namaFileUnik(), true);
        $user = $this->buatUser('siswa');

        $response = $this->actingAs($user)->get('/docs/'.$docs->iddocs);

        $response->assertOk();
        $response->assertSee(route('docs.file', $docs->iddocs), false);
        $response->assertDontSee('storage/tutorial-website', false);
    }

    public function test_halaman_daftar_dokumentasi_menggunakan_route_privat(): void
    {
        $docs = $this->buatDocs($this->namaFileUnik(), true);
        $user = $this->buatUser('admin');

        $response = $this->actingAs($user)->get('/docs');

        $response->assertOk();
        $response->assertSee(route('docs.file', $docs->iddocs), false);
        $response->assertDontSee('storage/tutorial-website', false);
    }
}
