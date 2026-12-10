<?php

namespace Tests\Feature\Akademik;

use App\Models\Semester;
use App\Models\Tahunajaran;
use App\Services\KonteksAkademikService;
use App\Support\KonteksAkademik;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\UsesIsolatedTestDatabase;
use Tests\TestCase;

class KonteksAkademikServiceTest extends TestCase
{
    use UsesIsolatedTestDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->gunakanDatabaseUjiTerisolasi();
        DB::beginTransaction();
    }

    protected function tearDown(): void
    {
        DB::rollBack();

        parent::tearDown();
    }

    public function test_aktivasi_semester_menormalkan_tahun_ajaran_dan_semester_aktif(): void
    {
        Tahunajaran::query()->update(['aktif' => false]);
        Semester::query()->update(['aktif' => false]);

        $taA = Tahunajaran::create(['nama' => 'UJI-A-'.Str::random(5), 'aktif' => true]);
        $taB = Tahunajaran::create(['nama' => 'UJI-B-'.Str::random(5), 'aktif' => true]);

        $semA1 = Semester::create([
            'tahunajaran_idtahunajaran' => $taA->idtahunajaran,
            'nama' => 'Ganjil',
            'aktif' => true,
        ]);
        Semester::create([
            'tahunajaran_idtahunajaran' => $taA->idtahunajaran,
            'nama' => 'Genap',
            'aktif' => false,
        ]);
        $semB1 = Semester::create([
            'tahunajaran_idtahunajaran' => $taB->idtahunajaran,
            'nama' => 'Ganjil',
            'aktif' => true,
        ]);

        $konteks = KonteksAkademikService::aktifkanSemester($semA1->idsemester);

        $this->assertTrue($konteks->valid());
        $this->assertSame($taA->idtahunajaran, $konteks->tahunAjaran?->idtahunajaran);
        $this->assertSame($semA1->idsemester, $konteks->semester?->idsemester);

        $this->assertSame(1, Tahunajaran::query()->where('aktif', true)->count());
        $this->assertSame(1, Semester::query()->where('aktif', true)->count());
        $this->assertTrue((bool) Tahunajaran::query()->find($taA->idtahunajaran)->aktif);
        $this->assertFalse((bool) Tahunajaran::query()->find($taB->idtahunajaran)->aktif);
        $this->assertFalse((bool) Semester::query()->find($semB1->idsemester)->aktif);
    }

    public function test_konteks_tanpa_data_aktif_memberi_peringatan(): void
    {
        Tahunajaran::query()->update(['aktif' => false]);
        Semester::query()->update(['aktif' => false]);
        app()->forgetInstance('konteks_akademik_memo');

        $konteks = KonteksAkademikService::ambil();

        $this->assertFalse($konteks->valid());
        $this->assertContains(KonteksAkademik::TAHUN_BELUM_AKTIF, $konteks->peringatan);
        $this->assertContains(KonteksAkademik::SEMESTER_BELUM_AKTIF, $konteks->peringatan);
    }
}
