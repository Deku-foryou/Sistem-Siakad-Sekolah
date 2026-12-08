<?php

namespace Tests\Feature\Docs;

use App\Models\Docs;
use App\Models\Docscat;
use App\Models\Guru;
use App\Models\Siswa;
use App\Models\User;
use App\Services\Docs\DocsFileService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Basis pengujian dokumentasi.
 *
 * Test dokumentasi WAJIB memakai database test terpisah (DB_TEST_DATABASE).
 * Data diisolasi lagi dengan transaksi yang di-rollback di tearDown.
 * Storage disk selalu di-fake.
 */
abstract class DocsTestCase extends TestCase
{
    protected Docscat $kategori;

    protected int $urut = 1;

    protected function setUp(): void
    {
        parent::setUp();

        $this->gunakanDatabaseUjiTerisolasi();

        Storage::fake(DocsFileService::DISK);
        DB::beginTransaction();

        $this->kategori = Docscat::create([
            'docscat' => 'Kategori Uji '.Str::random(8),
            'urut' => ((int) Docscat::query()->max('urut')) + 1,
        ]);
    }

    protected function tearDown(): void
    {
        DB::rollBack();

        parent::tearDown();
    }

    /**
     * Arahkan koneksi ke database test khusus. Tidak pernah fallback ke DB aktif.
     */
    private function gunakanDatabaseUjiTerisolasi(): void
    {
        $databaseAktif = config('database.connections.mysql.database');
        $databaseUji = config('database.connections.testing.database');

        if (! is_string($databaseUji) || trim($databaseUji) === '') {
            $this->fail('DB_TEST_DATABASE belum dikonfigurasi; test dokumentasi dihentikan agar tidak menyentuh database aktif.');
        }

        if ($databaseUji === $databaseAktif) {
            $this->fail('DB_TEST_DATABASE sama dengan database aktif; gunakan database test terpisah.');
        }

        config(['database.default' => 'testing']);
        DB::purge('testing');
        DB::setDefaultConnection('testing');
    }

    protected function buatUser(string $level): User
    {
        $suffix = Str::random(10);

        $user = User::create([
            'name' => 'Uji '.$level.' '.$suffix,
            'username' => 'uji_'.$level.'_'.$suffix,
            'email' => 'uji_'.$level.'_'.$suffix.'@example.test',
            'password' => bcrypt('password123'),
            'level' => $level,
            'status_akun' => 'aktif',
            'wajib_ganti_password' => false,
        ]);

        // Middleware cek.akun mensyaratkan profil induk aktif untuk guru/siswa.
        if ($level === 'guru') {
            Guru::create([
                'user_iduser' => $user->id,
                'nip' => 'NIP'.random_int(100000000, 999999999),
                'nama' => $user->name,
                'jenis_kelamin' => 'L',
                'tanggal_lahir' => '1990-01-01',
                'status' => 'aktif',
            ]);
        }

        if ($level === 'siswa') {
            Siswa::create([
                'user_iduser' => $user->id,
                'nisn' => str_pad((string) ($user->id * 7 % 10000000000), 10, '0', STR_PAD_LEFT),
                'nama' => $user->name,
                'jenis_kelamin' => 'L',
                'tanggal_lahir' => '2012-01-01',
                'status' => 'aktif',
            ]);
        }

        return $user;
    }

    protected function buatDocs(string $namaFile, bool $tulisFilePrivat = false): Docs
    {
        $docs = Docs::create([
            'title' => 'Dokumen Uji '.Str::random(6),
            'content' => $namaFile,
            'urut' => $this->urut++,
            'docscat_iddocscat' => $this->kategori->iddocscat,
        ]);

        if ($tulisFilePrivat) {
            Storage::disk(DocsFileService::DISK)->put(
                DocsFileService::DIRECTORY.'/'.$namaFile,
                "%PDF-1.4\n% dokumen uji\n",
            );
        }

        return $docs;
    }

    protected function namaFileUnik(string $prefix = 'docs_uji'): string
    {
        return $prefix.'_'.Str::random(12).'.pdf';
    }
}
