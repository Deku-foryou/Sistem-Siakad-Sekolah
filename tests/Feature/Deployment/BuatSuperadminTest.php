<?php

namespace Tests\Feature\Deployment;

use App\Models\Appmenunew;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\Concerns\UsesIsolatedTestDatabase;
use Tests\TestCase;

class BuatSuperadminTest extends TestCase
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

    public function test_command_membuat_superadmin_tanpa_menampilkan_password(): void
    {
        $menu = $this->buatMenu('menu-uji-'.Str::random(6));
        $menuWali = $this->buatMenu('wali-beranda');

        $suffix = Str::random(8);
        $username = 'super_'.$suffix;
        $email = 'super_'.$suffix.'@example.test';
        $password = 'RahasiaUji12345';

        $this->artisan('siakad:buat-superadmin')
            ->expectsQuestion('Nama lengkap', 'Super Admin Uji')
            ->expectsQuestion('Username', $username)
            ->expectsQuestion('Email', $email)
            ->expectsQuestion('Password (minimal 12 karakter, huruf besar/kecil, dan angka)', $password)
            ->expectsQuestion('Ulangi password', $password)
            ->assertExitCode(0);

        $user = User::query()->where('username', $username)->first();
        $this->assertNotNull($user);
        $this->assertSame('superadmin', $user->level);
        $this->assertSame('aktif', $user->status_akun);
        $this->assertFalse($user->wajib_ganti_password);
        $this->assertTrue(Hash::check($password, $user->password));

        $this->assertDatabaseHas('usermenu', [
            'user_iduser' => $user->id,
            'appmenunew_idappmenunew' => $menu->idappmenunew,
        ]);
        $this->assertDatabaseMissing('usermenu', [
            'user_iduser' => $user->id,
            'appmenunew_idappmenunew' => $menuWali->idappmenunew,
        ]);

        $this->assertStringNotContainsString($password, Artisan::output());
    }

    public function test_email_duplikat_ditolak_tanpa_membuat_user_baru(): void
    {
        $existing = User::create([
            'name' => 'Existing',
            'username' => 'existing_'.Str::random(6),
            'email' => 'duplikat_'.Str::random(6).'@example.test',
            'password' => bcrypt('password123'),
            'level' => 'superadmin',
            'status_akun' => 'aktif',
            'wajib_ganti_password' => false,
        ]);

        $jumlahAwal = User::query()->count();
        $password = 'RahasiaUji12345';

        $this->artisan('siakad:buat-superadmin')
            ->expectsQuestion('Nama lengkap', 'Super Admin Duplikat')
            ->expectsQuestion('Username', 'super_'.Str::random(8))
            ->expectsQuestion('Email', $existing->email)
            ->expectsQuestion('Password (minimal 12 karakter, huruf besar/kecil, dan angka)', $password)
            ->expectsQuestion('Ulangi password', $password)
            ->assertExitCode(1);

        $this->assertSame($jumlahAwal, User::query()->count());
        $this->assertStringNotContainsString($password, Artisan::output());
    }

    private function buatMenu(string $url): Appmenunew
    {
        return Appmenunew::unguarded(fn () => Appmenunew::create([
            'appmenunew' => 'Menu '.$url,
            'url' => $url,
            'icon' => 'fa-solid fa-circle',
            'urut' => random_int(1, 60000),
        ]));
    }
}
