<?php

namespace Tests\Feature\SiswaFoto;

use App\Models\Guru;
use App\Models\Kelas;
use App\Models\Kelassiswa;
use App\Models\Siswa;
use App\Models\Tahunajaran;
use App\Models\User;
use App\Models\Walimurid;
use App\Services\FotoSiswaService;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\UsesIsolatedTestDatabase;
use Tests\TestCase;

class SiswaFotoTest extends TestCase
{
    use UsesIsolatedTestDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->gunakanDatabaseUjiTerisolasi();
        Storage::fake(FotoSiswaService::DISK);
        Storage::fake('public');
        DB::beginTransaction();
    }

    protected function tearDown(): void
    {
        DB::rollBack();

        parent::tearDown();
    }

    public function test_upload_foto_siswa_tersimpan_di_storage_privat(): void
    {
        [$user, $siswa] = $this->buatSiswa();

        $this->actingAs($user)
            ->post(route('profil.edit', $user->id), [
                'name' => $user->name,
                'lastPassword' => 'password123',
                'foto' => UploadedFile::fake()->image('foto.jpg', 20, 20),
            ])
            ->assertRedirect();

        $siswa->refresh();

        $this->assertNotNull($siswa->foto);
        $this->assertStringStartsWith('siswa/', $siswa->foto);
        Storage::disk(FotoSiswaService::DISK)->assertExists($siswa->foto);
        Storage::disk('public')->assertMissing($siswa->foto);
    }

    public function test_upload_gagal_membersihkan_file_parsial(): void
    {
        [, $siswa] = $this->buatSiswa();
        $fake = UploadedFile::fake()->image('foto.jpg', 20, 20);

        $file = new class($fake->getPathname(), 'foto.jpg', 'image/jpeg', UPLOAD_ERR_OK, true) extends UploadedFile
        {
            public function storeAs($path, $name = null, $options = [])
            {
                Storage::disk(FotoSiswaService::DISK)->put($path.'/'.$name, 'PARSIAL');

                throw new \RuntimeException('uji-gagal-upload-foto');
            }
        };

        try {
            app(FotoSiswaService::class)->simpan($file, $siswa->idsiswa);
            $this->fail('Exception upload seharusnya dilempar.');
        } catch (\RuntimeException $e) {
            $this->assertSame('uji-gagal-upload-foto', $e->getMessage());
        }

        $this->assertSame([], Storage::disk(FotoSiswaService::DISK)->files('siswa'));
    }

    public function test_halaman_setting_memakai_route_foto_privat(): void
    {
        [$user, $siswa] = $this->buatSiswa();
        $this->tulisFoto($siswa);

        $response = $this->actingAs($user)->get('/setting');

        $response->assertOk();
        $response->assertSee(route('siswa.foto', $siswa->idsiswa), false);
        $response->assertDontSee('storage/siswa', false);
    }

    public function test_akses_foto_tanpa_autentikasi_ditolak(): void
    {
        [, $siswa] = $this->buatSiswa();
        $this->tulisFoto($siswa);

        $this->get(route('siswa.foto', $siswa->idsiswa))
            ->assertRedirect(route('login'));
    }

    public function test_pemilik_dan_wali_terverifikasi_dapat_melihat_foto(): void
    {
        [$user, $siswa] = $this->buatSiswa();
        $this->tulisFoto($siswa);

        $this->actingAs($user)
            ->get(route('siswa.foto', $siswa->idsiswa))
            ->assertOk()
            ->assertHeader('Content-Type', 'image/png')
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        $wali = $this->buatWali($siswa, 'verified');
        $this->actingAs($wali)
            ->get(route('siswa.foto', $siswa->idsiswa))
            ->assertOk();

        $admin = $this->buatUserLevel('admin');
        $this->actingAs($admin)
            ->get(route('siswa.foto', $siswa->idsiswa))
            ->assertOk();

        $superadmin = $this->buatUserLevel('superadmin');
        $this->actingAs($superadmin)
            ->get(route('siswa.foto', $siswa->idsiswa))
            ->assertOk();
    }

    public function test_siswa_tidak_dapat_melihat_foto_siswa_lain_meski_sekelas(): void
    {
        [$userA, $siswaA] = $this->buatSiswa();
        [$userB, $siswaB] = $this->buatSiswa();
        $this->tulisFoto($siswaA);
        $this->buatKelas([$siswaA, $siswaB]);

        $this->actingAs($userB)
            ->get(route('siswa.foto', $siswaA->idsiswa))
            ->assertForbidden();

        // Manipulasi identifier lewat query string tidak boleh mengubah target.
        $this->actingAs($userB)
            ->get(route('siswa.foto', $siswaA->idsiswa).'?id='.$siswaB->idsiswa.'&siswa_id='.$siswaB->idsiswa)
            ->assertForbidden();
    }

    public function test_wali_pending_ditolak(): void
    {
        [, $siswa] = $this->buatSiswa();
        $this->tulisFoto($siswa);
        $wali = $this->buatWali($siswa, 'pending');

        $this->actingAs($wali)
            ->get(route('siswa.foto', $siswa->idsiswa))
            ->assertForbidden();
    }

    public function test_guru_wali_kelas_dapat_melihat_foto(): void
    {
        [, $siswa] = $this->buatSiswa();
        $this->tulisFoto($siswa);

        $guruUser = $this->buatUserLevel('guru');
        $guru = Guru::create([
            'user_iduser' => $guruUser->id,
            'nip' => 'NIP'.random_int(100000000, 999999999),
            'nama' => $guruUser->name,
            'jenis_kelamin' => 'L',
            'tanggal_lahir' => '1990-01-01',
            'status' => 'aktif',
        ]);
        $this->buatKelas([$siswa], $guru);

        $this->actingAs($guruUser)
            ->get(route('siswa.foto', $siswa->idsiswa))
            ->assertOk();
    }

    public function test_siswa_lain_dan_wali_tidak_terhubung_mendapat_403(): void
    {
        [, $siswa] = $this->buatSiswa();
        $this->tulisFoto($siswa);

        [$siswaLain] = $this->buatSiswa();
        $this->actingAs($siswaLain)
            ->get(route('siswa.foto', $siswa->idsiswa))
            ->assertForbidden();

        $waliLain = $this->buatWali(null, 'verified');
        $this->actingAs($waliLain)
            ->get(route('siswa.foto', $siswa->idsiswa))
            ->assertForbidden();

        $guru = $this->buatUserLevel('guru');
        Guru::create([
            'user_iduser' => $guru->id,
            'nip' => 'NIP'.random_int(100000000, 999999999),
            'nama' => $guru->name,
            'jenis_kelamin' => 'L',
            'tanggal_lahir' => '1990-01-01',
            'status' => 'aktif',
        ]);
        $this->actingAs($guru)
            ->get(route('siswa.foto', $siswa->idsiswa))
            ->assertForbidden();
    }

    public function test_file_tidak_ditemukan_mendapat_404(): void
    {
        [$user, $siswa] = $this->buatSiswa();
        $siswa->foto = 'siswa/tidak-ada.png';
        $siswa->save();

        $this->actingAs($user)
            ->get(route('siswa.foto', $siswa->idsiswa))
            ->assertNotFound();
    }

    public function test_file_non_gambar_dengan_ekstensi_gambar_ditolak(): void
    {
        [$user, $siswa] = $this->buatSiswa();
        $path = 'siswa/siswa-'.$siswa->idsiswa.'-palsu.png';

        Storage::disk(FotoSiswaService::DISK)->put($path, 'BUKAN GAMBAR');
        $siswa->foto = $path;
        $siswa->save();

        $this->actingAs($user)
            ->get(route('siswa.foto', $siswa->idsiswa))
            ->assertNotFound();
    }

    public function test_password_lama_salah_tidak_mengubah_foto(): void
    {
        [$user, $siswa] = $this->buatSiswa();
        $namaLama = $this->tulisFoto($siswa);
        $filesSebelum = Storage::disk(FotoSiswaService::DISK)->allFiles('siswa');

        $response = $this->actingAs($user)->post(route('profil.edit', $user->id), [
            'name' => $user->name,
            'lastPassword' => 'password-salah',
            'foto' => UploadedFile::fake()->image('baru.jpg', 20, 20),
        ]);

        $response->assertRedirect();
        $response->assertSessionHas('error', 'Password Lama Anda Salah');

        $siswa->refresh();
        $this->assertSame($namaLama, $siswa->foto);
        Storage::disk(FotoSiswaService::DISK)->assertExists($namaLama);
        $this->assertSame($filesSebelum, Storage::disk(FotoSiswaService::DISK)->allFiles('siswa'));
    }

    public function test_password_baru_tidak_valid_tidak_mengubah_foto(): void
    {
        [$user, $siswa] = $this->buatSiswa();
        $namaLama = $this->tulisFoto($siswa);
        $filesSebelum = Storage::disk(FotoSiswaService::DISK)->allFiles('siswa');

        $response = $this->actingAs($user)->post(route('profil.edit', $user->id), [
            'name' => $user->name,
            'lastPassword' => 'password123',
            'password' => 'pendek',
            'confirmpassword' => 'pendek',
            'foto' => UploadedFile::fake()->image('baru.jpg', 20, 20),
        ]);

        $response->assertRedirect();
        $response->assertSessionHas('error', 'Password baru minimal 8 karakter');

        $siswa->refresh();
        $this->assertSame($namaLama, $siswa->foto);
        Storage::disk(FotoSiswaService::DISK)->assertExists($namaLama);
        $this->assertSame($filesSebelum, Storage::disk(FotoSiswaService::DISK)->allFiles('siswa'));
    }

    public function test_upload_gagal_tidak_mengubah_database_atau_file_lama(): void
    {
        [$user, $siswa] = $this->buatSiswa();
        $namaLama = $this->tulisFoto($siswa);
        $filesSebelum = Storage::disk(FotoSiswaService::DISK)->allFiles('siswa');

        $this->mock(FotoSiswaService::class, function ($mock): void {
            $mock->shouldReceive('simpan')->andThrow(new \RuntimeException('uji-gagal-simpan-foto'));
        });

        $response = $this->actingAs($user)->post(route('profil.edit', $user->id), [
            'name' => $user->name,
            'lastPassword' => 'password123',
            'foto' => UploadedFile::fake()->image('baru.jpg', 20, 20),
        ]);

        $response->assertRedirect();
        $response->assertSessionHas('error', 'Gagal menyimpan foto. Silakan coba lagi.');

        $siswa->refresh();
        $this->assertSame($namaLama, $siswa->foto);
        Storage::disk(FotoSiswaService::DISK)->assertExists($namaLama);
        $this->assertSame($filesSebelum, Storage::disk(FotoSiswaService::DISK)->allFiles('siswa'));
    }

    public function test_kegagalan_database_setelah_file_baru_disimpan_membersihkan_file_baru(): void
    {
        [$user, $siswa] = $this->buatSiswa();
        $namaLama = $this->tulisFoto($siswa);
        $dispatcher = Siswa::getEventDispatcher();
        $gagal = false;

        try {
            Siswa::setEventDispatcher(new Dispatcher);
            Siswa::saving(function (): void {
                throw new \RuntimeException('uji-db-gagal');
            });

            $this->withoutExceptionHandling();

            try {
                $this->actingAs($user)->post(route('profil.edit', $user->id), [
                    'name' => $user->name,
                    'lastPassword' => 'password123',
                    'foto' => UploadedFile::fake()->image('baru.jpg', 20, 20),
                ]);
            } catch (\RuntimeException $e) {
                $gagal = true;
                $this->assertSame('uji-db-gagal', $e->getMessage());
            }
        } finally {
            Siswa::setEventDispatcher($dispatcher);
        }

        $this->assertTrue($gagal);

        $siswa->refresh();
        $this->assertSame($namaLama, $siswa->foto);
        Storage::disk(FotoSiswaService::DISK)->assertExists($namaLama);
        $this->assertSame([$namaLama], Storage::disk(FotoSiswaService::DISK)->allFiles('siswa'));
    }

    public function test_penggantian_foto_berhasil_menghapus_file_lama_setelah_commit(): void
    {
        [$user, $siswa] = $this->buatSiswa();
        $namaLama = $this->tulisFoto($siswa);

        $this->actingAs($user)->post(route('profil.edit', $user->id), [
            'name' => $user->name,
            'lastPassword' => 'password123',
            'foto' => UploadedFile::fake()->image('baru.jpg', 20, 20),
        ])->assertRedirect();

        $siswa->refresh();

        $this->assertNotSame($namaLama, $siswa->foto);
        Storage::disk(FotoSiswaService::DISK)->assertExists($siswa->foto);
        Storage::disk(FotoSiswaService::DISK)->assertMissing($namaLama);
    }

    public function test_migrasi_foto_idempotent_dan_tidak_menimpa_tujuan(): void
    {
        Siswa::query()->update(['foto' => null]);

        [, $siswa] = $this->buatSiswa();
        $path = 'siswa/siswa-'.$siswa->idsiswa.'-lama.png';
        $png = $this->pngBytes();

        Storage::disk('public')->put($path, $png);
        $siswa->foto = $path;
        $siswa->save();

        $this->artisan('siswa:migrate-foto')->assertExitCode(0);

        Storage::disk(FotoSiswaService::DISK)->assertExists($path);
        Storage::disk('public')->assertMissing($path);
        $this->assertSame($png, Storage::disk(FotoSiswaService::DISK)->get($path));

        // Run kedua: sumber sudah tidak ada, tujuan tetap utuh.
        $this->artisan('siswa:migrate-foto')->assertExitCode(0);
        Storage::disk(FotoSiswaService::DISK)->assertExists($path);
    }

    public function test_migrasi_konflik_tidak_menghapus_sumber_atau_menimpa_tujuan(): void
    {
        Siswa::query()->update(['foto' => null]);

        [, $siswa] = $this->buatSiswa();
        $path = 'siswa/siswa-'.$siswa->idsiswa.'-konflik.png';

        Storage::disk('public')->put($path, 'SUMBER');
        Storage::disk(FotoSiswaService::DISK)->put($path, 'TUJUAN');
        $siswa->foto = $path;
        $siswa->save();

        $this->artisan('siswa:migrate-foto')->assertExitCode(1);

        $this->assertSame('TUJUAN', Storage::disk(FotoSiswaService::DISK)->get($path));
        $this->assertSame('SUMBER', Storage::disk('public')->get($path));
    }

    private function buatSiswa(): array
    {
        $user = $this->buatUserLevel('siswa');

        $siswa = Siswa::create([
            'user_iduser' => $user->id,
            'nisn' => str_pad((string) ($user->id % 10000000000), 10, '0', STR_PAD_LEFT),
            'nama' => $user->name,
            'jenis_kelamin' => 'L',
            'tanggal_lahir' => '2012-01-01',
            'status' => 'aktif',
        ]);

        return [$user, $siswa];
    }

    private function buatWali(?Siswa $anak, string $status): User
    {
        $wali = $this->buatUserLevel('wali');

        if ($anak) {
            Walimurid::create([
                'user_iduser' => $wali->id,
                'siswa_idsiswa' => $anak->idsiswa,
                'hubungan' => 'ayah',
                'status_hubungan' => $status,
                'tanggal_mulai' => now()->subDay()->format('Y-m-d'),
                'tanggal_verifikasi' => now(),
                'pengaju_id' => $wali->id,
            ]);
        }

        return $wali;
    }

    private function buatUserLevel(string $level): User
    {
        $suffix = Str::random(10);

        return User::create([
            'name' => 'Uji '.$level.' '.$suffix,
            'username' => 'uji_'.$level.'_'.$suffix,
            'email' => 'uji_'.$level.'_'.$suffix.'@example.test',
            'password' => bcrypt('password123'),
            'level' => $level,
            'status_akun' => 'aktif',
            'wajib_ganti_password' => false,
        ]);
    }

    private function tulisFoto(Siswa $siswa): string
    {
        $path = 'siswa/siswa-'.$siswa->idsiswa.'-uji.png';
        Storage::disk(FotoSiswaService::DISK)->put($path, $this->pngBytes());
        $siswa->foto = $path;
        $siswa->save();

        return $path;
    }

    private function buatKelas(array $siswaList, ?Guru $waliKelas = null): Kelas
    {
        $ta = Tahunajaran::firstOrCreate(
            ['nama' => 'UJI-FOTO-TA'],
            ['aktif' => true],
        );

        $kelas = Kelas::create([
            'tahunajaran_idtahunajaran' => $ta->idtahunajaran,
            'nama' => 'UJI-FOTO-'.Str::random(6),
            'tingkat' => '10',
            'jenis' => 'induk',
            'guru_idguru' => $waliKelas?->idguru,
        ]);

        foreach ($siswaList as $siswa) {
            Kelassiswa::create([
                'kelas_idkelas' => $kelas->idkelas,
                'siswa_idsiswa' => $siswa->idsiswa,
                'status' => 'aktif',
            ]);
        }

        return $kelas;
    }

    private function pngBytes(): string
    {
        return base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Wl2n0kAAAAASUVORK5CYII='
        );
    }
}
