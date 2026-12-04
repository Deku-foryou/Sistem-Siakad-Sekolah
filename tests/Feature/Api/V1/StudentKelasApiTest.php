<?php

namespace Tests\Feature\Api\V1;

use App\Models\AbsensiHarian;
use App\Models\Guru;
use App\Models\Kelas;
use App\Models\Kelassiswa;
use App\Models\Semester;
use App\Models\Siswa;
use App\Models\Tahunajaran;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * KELAS SISWA API (read-only). Satu transaksi per test (rollback).
 *
 * Memverifikasi: auth (Sanctum + role siswa), kelas aktif siswa, teman sekelas
 * (field aman + pagination + cari nama), rekap absensi kelas AGREGAT +
 * riwayat per tanggal, anti-IDOR (kelas lain / kelas tidak aktif / siswa
 * tanpa kelas), validasi tanggal, tidak membocorkan data pribadi.
 */
class StudentKelasApiTest extends TestCase
{
    private Tahunajaran $ta;

    private Semester $semAktif;

    private Kelas $kelas;

    private Kelas $kelasB;

    private User $siswaA;

    private Siswa $profilA;

    private User $siswaB;

    private Siswa $profilB;

    private Guru $waliKelas;

    private User $guruUser;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        DB::beginTransaction();
        $this->bangunFixture();
    }

    protected function tearDown(): void
    {
        DB::rollBack();
        parent::tearDown();
    }

    private function bangunFixture(): void
    {
        Tahunajaran::query()->where('aktif', true)->update(['aktif' => false]);
        Semester::query()->where('aktif', true)->update(['aktif' => false]);

        $this->ta = Tahunajaran::create(['nama' => 'UJI-KELAS-TA', 'aktif' => true]);
        $this->semAktif = Semester::create([
            'tahunajaran_idtahunajaran' => $this->ta->idtahunajaran,
            'nama' => 'Ganjil',
            'aktif' => true,
        ]);

        // wali kelas
        $this->guruUser = User::create([
            'name' => 'Wali Kelas Uji',
            'username' => 'uuji_wali_kelas_'.random_int(1000, 9999),
            'email' => 'uuji-wali-kelas-'.random_int(1000, 9999).'@example.test',
            'password' => bcrypt('password123'),
            'level' => 'guru',
            'status_akun' => 'aktif',
            'wajib_ganti_password' => false,
        ]);
        $this->waliKelas = Guru::create([
            'user_iduser' => $this->guruUser->id,
            'nip' => str_pad((string) $this->guruUser->id, 15, '0', STR_PAD_LEFT),
            'nama' => 'Wali Kelas Uji',
            'jenis_kelamin' => 'L',
            'tanggal_lahir' => '1980-01-01',
            'status' => 'aktif',
            'telepon' => '0811111111', // tidak boleh bocor
        ]);

        $this->kelas = Kelas::create([
            'tahunajaran_idtahunajaran' => $this->ta->idtahunajaran,
            'nama' => 'UJI-KELAS-A',
            'tingkat' => '10',
            'jenis' => 'induk',
            'rombel' => 1,
            'guru_idguru' => $this->waliKelas->idguru,
        ]);
        $this->kelasB = Kelas::create([
            'tahunajaran_idtahunajaran' => $this->ta->idtahunajaran,
            'nama' => 'UJI-KELAS-B',
            'tingkat' => '10',
            'jenis' => 'induk',
            'rombel' => 2,
            'guru_idguru' => $this->waliKelas->idguru,
        ]);

        [$this->siswaA, $this->profilA] = $this->buatSiswa('A', 'Siswa Uji A');
        [$this->siswaB, $this->profilB] = $this->buatSiswa('B', 'Siswa Uji B');

        // A & B di kelas A; B juga di kelas B (histori) tapi kelas B kita uji akses.
        Kelassiswa::create(['kelas_idkelas' => $this->kelas->idkelas, 'siswa_idsiswa' => $this->profilA->idsiswa, 'status' => 'aktif']);
        Kelassiswa::create(['kelas_idkelas' => $this->kelas->idkelas, 'siswa_idsiswa' => $this->profilB->idsiswa, 'status' => 'aktif']);

        // satu siswa di kelas B (bukan kelas A) untuk uji lintas kelas.
        $profilC = $this->buatSiswa('C', 'Siswa Uji C')[1];
        Kelassiswa::create(['kelas_idkelas' => $this->kelasB->idkelas, 'siswa_idsiswa' => $profilC->idsiswa, 'status' => 'aktif']);

        // Absensi harian kelas A pada satu tanggal: A hadir, B sakit + catatan sensitif.
        $tgl = now()->format('Y-m-d');
        AbsensiHarian::create([
            'tahunajaran_idtahunajaran' => $this->ta->idtahunajaran,
            'semester_idsemester' => $this->semAktif->idsemester,
            'kelas_idkelas' => $this->kelas->idkelas,
            'tanggal' => $tgl,
            'siswa_idsiswa' => $this->profilA->idsiswa,
            'status' => 'hadir',
            'catatan' => null,
            'diinput_oleh' => $this->guruUser->id,
        ]);
        AbsensiHarian::create([
            'tahunajaran_idtahunajaran' => $this->ta->idtahunajaran,
            'semester_idsemester' => $this->semAktif->idsemester,
            'kelas_idkelas' => $this->kelas->idkelas,
            'tanggal' => $tgl,
            'siswa_idsiswa' => $this->profilB->idsiswa,
            'status' => 'sakit',
            'catatan' => 'SAKIT-RAHASIA', // tidak boleh bocor ke teman sekelas
            'diinput_oleh' => $this->guruUser->id,
        ]);
    }

    /** @return array{0: User, 1: Siswa} */
    private function buatSiswa(string $suffix, string $nama): array
    {
        $uniq = random_int(1000, 9999).now()->format('His');
        $user = User::create([
            'name' => $nama,
            'username' => 'uuji_kelas_siswa_'.$suffix.'_'.$uniq,
            'email' => 'uuji-kelas-siswa-'.$suffix.'-'.$uniq.'@example.test',
            'password' => bcrypt('password123'),
            'level' => 'siswa',
            'status_akun' => 'aktif',
            'wajib_ganti_password' => false,
        ]);
        $siswa = Siswa::create([
            'user_iduser' => $user->id,
            'nisn' => str_pad((string) ($user->id * 7 % 10000000000), 10, '0', STR_PAD_LEFT),
            'nis' => 'NISKELAS'.$user->id,
            'nama' => $nama,
            'jenis_kelamin' => 'L',
            'tanggal_lahir' => '2010-01-01',
            'status' => 'aktif',
            'telepon_siswa' => '0899999999', // tidak boleh bocor
            'alamat' => 'Jl. Rahasia', // tidak boleh bocor
            'nama_ayah' => 'Ayah Rahasia', // tidak boleh bocor
        ]);

        return [$user, $siswa];
    }

    private function token(User $user): string
    {
        return $user->createToken('HP Uji', ['mobile-api'])->plainTextToken;
    }

    private function jsonA(string $method, string $url, array $data = []): \Illuminate\Testing\TestResponse
    {
        Auth::forgetGuards();

        return $this->withHeaders(['Authorization' => 'Bearer '.$this->token($this->siswaA)])->{$method}($url, $data);
    }

    // ============================================================== Auth/role

    public function test_tanpa_token_ditolak(): void
    {
        $this->getJson('/api/v1/siswa/kelas')->assertStatus(401);
    }

    public function test_role_non_siswa_ditolak(): void
    {
        Auth::forgetGuards();
        $resp = $this->withHeaders(['Authorization' => 'Bearer '.$this->token($this->guruUser)])
            ->getJson('/api/v1/siswa/kelas');
        $resp->assertStatus(403);
    }

    // ============================================================== Kelas info

    public function test_kelas_aktif_siswa(): void
    {
        $kelasId = $this->kelas->idkelas;

        $resp = $this->jsonA('get', '/api/v1/siswa/kelas');
        $resp->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.terdaftar', true)
            ->assertJsonPath('data.kelas.0.id', $kelasId)
            ->assertJsonPath('data.kelas.0.nama', 'UJI-KELAS-A')
            ->assertJsonPath('data.kelas.0.tingkat', '10')
            ->assertJsonPath('data.kelas.0.wali_kelas.nama', 'Wali Kelas Uji')
            ->assertJsonPath('data.kelas.0.jumlah_siswa', 2)
            ->assertJsonPath('data.konteks.tahun_ajaran.nama', 'UJI-KELAS-TA')
            ->assertJsonPath('data.konteks.semester.nama', 'Ganjil');

        // hanya kelas milik siswa sendiri; kelas B tidak muncul untuk A.
        $namaKelas = collect($resp->json('data.kelas'))->pluck('nama')->all();
        $this->assertNotContains('UJI-KELAS-B', $namaKelas);

        // wali kelas tidak membocorkan telepon.
        $body = json_encode($resp->json());
        $this->assertStringNotContainsString('0811111111', $body);
    }

    public function test_kelas_show_milik_sendiri(): void
    {
        $kelasId = $this->kelas->idkelas;
        $this->jsonA('get', "/api/v1/siswa/kelas/{$kelasId}")
            ->assertStatus(200)
            ->assertJsonPath('data.kelas.id', $kelasId);
    }

    public function test_siswa_tanpa_kelas_aktif_empty(): void
    {
        // siswa baru tanpa kelassiswa aktif.
        [$userC] = $this->buatSiswa('Z', 'Siswa Tanpa Kelas');
        Auth::forgetGuards();
        $resp = $this->withHeaders(['Authorization' => 'Bearer '.$this->token($userC)])
            ->getJson('/api/v1/siswa/kelas');
        $resp->assertStatus(200)
            ->assertJsonPath('data.terdaftar', false)
            ->assertJsonPath('data.kelas', []);
    }

    // ============================================================== Anti-IDOR

    public function test_kelas_lain_ditolak_404(): void
    {
        $kelasBId = $this->kelasB->idkelas; // kelas A tidak anggotanya
        $this->jsonA('get', "/api/v1/siswa/kelas/{$kelasBId}")->assertStatus(404);
        $this->jsonA('get', "/api/v1/siswa/kelas/{$kelasBId}/siswa")->assertStatus(404);
        $this->jsonA('get', "/api/v1/siswa/kelas/{$kelasBId}/absensi")->assertStatus(404);
    }

    public function test_kelas_nonexistent_ditolak_404(): void
    {
        $this->jsonA('get', '/api/v1/siswa/kelas/99999999')->assertStatus(404);
        $this->jsonA('get', '/api/v1/siswa/kelas/99999999/siswa')->assertStatus(404);
    }

    public function test_kelas_parameter_nonnumeric_ditolak(): void
    {
        $this->jsonA('get', '/api/v1/siswa/kelas/abc')->assertStatus(404);
    }

    public function test_kelas_histori_nonaktif_tidak_dipakai(): void
    {
        // Penempatan histori NON-aktif di kelas B untuk A lalu pastikan tetap 404.
        Kelassiswa::create([
            'kelas_idkelas' => $this->kelasB->idkelas,
            'siswa_idsiswa' => $this->profilA->idsiswa,
            'status' => 'selesai',
        ]);
        $kelasBId = $this->kelasB->idkelas;
        $this->jsonA('get', "/api/v1/siswa/kelas/{$kelasBId}")->assertStatus(404);
    }

    // ============================================================== Teman sekelas

    public function test_teman_sekelas_hanya_rombel_sama_field_aman(): void
    {
        $kelasId = $this->kelas->idkelas;
        $resp = $this->jsonA('get', "/api/v1/siswa/kelas/{$kelasId}/siswa");
        $resp->assertStatus(200);

        $nama = collect($resp->json('data.items'))->pluck('nama')->all();
        $this->assertContains('Siswa Uji A', $nama);
        $this->assertContains('Siswa Uji B', $nama);
        $this->assertNotContains('Siswa Uji C', $nama); // kelas lain

        $item = $resp->json('data.items.0');
        $this->assertArrayHasKey('id', $item);
        $this->assertArrayHasKey('nama', $item);
        $this->assertArrayHasKey('foto', $item);
        // tidak ada data pribadi sensitif:
        foreach (['telepon', 'telepon_siswa', 'alamat', 'nama_ayah', 'nama_ibu', 'nisn', 'nis', 'email', 'password', 'catatan', 'status'] as $kunci) {
            $this->assertArrayNotHasKey($kunci, $item, "kunci {$kunci} tidak boleh ada");
        }

        $body = json_encode($resp->json());
        $this->assertStringNotContainsString('0899999999', $body);
        $this->assertStringNotContainsString('Jl. Rahasia', $body);
        $this->assertStringNotContainsString('Ayah Rahasia', $body);

        // meta pagination
        $resp->assertJsonStructure(['meta' => ['current_page', 'per_page', 'last_page', 'total']]);
    }

    public function test_teman_sekelas_pagination(): void
    {
        $kelasId = $this->kelas->idkelas;
        $resp = $this->jsonA('get', "/api/v1/siswa/kelas/{$kelasId}/siswa?per_page=1&page=1");
        $resp->assertStatus(200)->assertJsonPath('meta.per_page', 1)->assertJsonPath('meta.total', 2);
        $this->assertCount(1, $resp->json('data.items'));
    }

    public function test_teman_sekelas_cari_nama(): void
    {
        $kelasId = $this->kelas->idkelas;
        $resp = $this->jsonA('get', "/api/v1/siswa/kelas/{$kelasId}/siswa?q=Siswa%20Uji%20A");
        $nama = collect($resp->json('data.items'))->pluck('nama')->all();
        $this->assertContains('Siswa Uji A', $nama);
        $this->assertNotContains('Siswa Uji B', $nama);
    }

    public function test_teman_sekelas_validasi_pagination(): void
    {
        $kelasId = $this->kelas->idkelas;
        $this->jsonA('get', "/api/v1/siswa/kelas/{$kelasId}/siswa?per_page=999")->assertStatus(422);
    }

    // ============================================================== Absensi kelas (agregat)

    public function test_absensi_kelas_agregat_tidak_membocorkan_individual(): void
    {
        $kelasId = $this->kelas->idkelas;
        $tgl = now()->format('Y-m-d');

        $resp = $this->jsonA('get', "/api/v1/siswa/kelas/{$kelasId}/absensi?tanggal={$tgl}");
        $resp->assertStatus(200)
            ->assertJsonPath('data.ringkasan.total', 2)
            ->assertJsonPath('data.ringkasan.hadir', 1)
            ->assertJsonPath('data.ringkasan.sakit', 1)
            ->assertJsonPath('data.ringkasan.izin', 0)
            ->assertJsonPath('data.ringkasan.alpha', 0)
            ->assertJsonPath('data.ringkasan.jumlah_siswa', 2)
            ->assertJsonPath('data.ringkasan.tanggal', $tgl);

        $body = json_encode($resp->json());
        // tidak ada identitas individual / catatan / detail sensitif:
        $this->assertStringNotContainsString('SAKIT-RAHASIA', $body);
        $this->assertStringNotContainsString('Siswa Uji B', $body);
        // ringkasan tidak berisi per-siswa:
        $this->assertArrayNotHasKey('siswa', $resp->json('data.ringkasan'));
    }

    public function test_absensi_kelas_tanggal_tanpa_data(): void
    {
        $kelasId = $this->kelas->idkelas;
        $resp = $this->jsonA('get', "/api/v1/siswa/kelas/{$kelasId}/absensi?tanggal=2000-01-01");
        $resp->assertStatus(200)
            ->assertJsonPath('data.ringkasan.total', 0)
            ->assertJsonPath('data.ringkasan.hadir', 0)
            ->assertJsonPath('data.ringkasan.persen_hadir', '0,0%');
    }

    public function test_absensi_kelas_validasi_tanggal(): void
    {
        $kelasId = $this->kelas->idkelas;
        $this->jsonA('get', "/api/v1/siswa/kelas/{$kelasId}/absensi?tanggal=bukan-tanggal")->assertStatus(422);
        $this->jsonA('get', "/api/v1/siswa/kelas/{$kelasId}/absensi?tanggal=2026-13-40")->assertStatus(422);
    }

    public function test_absensi_riwayat_per_tanggal_agregat(): void
    {
        $kelasId = $this->kelas->idkelas;
        $tgl = now()->format('Y-m-d');
        $resp = $this->jsonA('get', "/api/v1/siswa/kelas/{$kelasId}/absensi/riwayat?dari={$tgl}&sampai={$tgl}");
        $resp->assertStatus(200);
        $riwayat = $resp->json('data.riwayat');
        $this->assertNotEmpty($riwayat);
        $row = $riwayat[0];
        $this->assertSame($tgl, $row['tanggal']);
        $this->assertSame(2, $row['total']);
        $this->assertSame(1, $row['hadir']);
        $this->assertSame(1, $row['sakit']);
        // tidak ada identitas individual di riwayat agregat:
        $this->assertArrayNotHasKey('nama', $row);
        $this->assertArrayNotHasKey('siswa', $row);
        $this->assertStringNotContainsString('SAKIT-RAHASIA', json_encode($resp->json()));
    }

    public function test_absensi_riwayat_validasi_rentang(): void
    {
        $kelasId = $this->kelas->idkelas;
        // dari > sampai -> 422
        $this->jsonA('get', "/api/v1/siswa/kelas/{$kelasId}/absensi/riwayat?dari=2026-11-20&sampai=2026-11-10")
            ->assertStatus(422);
    }
}
