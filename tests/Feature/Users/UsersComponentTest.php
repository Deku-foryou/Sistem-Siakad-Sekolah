<?php

namespace Tests\Feature\Users;

use App\Livewire\UsersComponent;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Concerns\UsesIsolatedTestDatabase;
use Tests\TestCase;

class UsersComponentTest extends TestCase
{
    use UsesIsolatedTestDatabase;

    private User $superadmin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->gunakanDatabaseUjiTerisolasi();
        DB::beginTransaction();

        $suffix = Str::random(10);
        $this->superadmin = User::create([
            'name' => 'Superadmin Uji',
            'username' => 'super_'.$suffix,
            'email' => 'super_'.$suffix.'@example.test',
            'password' => bcrypt('password123'),
            'level' => 'superadmin',
            'status_akun' => 'aktif',
            'wajib_ganti_password' => false,
        ]);
    }

    protected function tearDown(): void
    {
        DB::rollBack();

        parent::tearDown();
    }

    public function test_input_username_modal_tambah_tidak_readonly_dan_terikat_livewire(): void
    {
        $html = Livewire::actingAs($this->superadmin)
            ->test(UsersComponent::class)
            ->html();

        $dom = new \DOMDocument;
        @$dom->loadHTML($html);

        $add = $dom->getElementById('add-username');
        $this->assertNotNull($add);
        $this->assertFalse($add->hasAttribute('readonly'));
        $this->assertSame('username', $add->getAttribute('wire:model'));

        // Modal edit tetap memiliki input terpisah.
        $this->assertNotNull($dom->getElementById('edit-username'));
    }

    public function test_username_dapat_diisi_dan_tersimpan_di_state_livewire(): void
    {
        Livewire::actingAs($this->superadmin)
            ->test(UsersComponent::class)
            ->set('username', 'adminbaru')
            ->assertSet('username', 'adminbaru');
    }

    public function test_username_kosong_ditolak(): void
    {
        Livewire::actingAs($this->superadmin)
            ->test(UsersComponent::class)
            ->set('username', '')
            ->set('name', 'Admin Baru')
            ->set('level', 'admin')
            ->set('password', 'password123')
            ->call('storeUsers')
            ->assertHasErrors(['username' => 'required']);
    }

    public function test_username_duplikat_ditolak(): void
    {
        $existing = $this->buatUser('admin_lama');

        Livewire::actingAs($this->superadmin)
            ->test(UsersComponent::class)
            ->set('username', $existing->username)
            ->set('name', 'Admin Duplikat')
            ->set('level', 'admin')
            ->set('password', 'password123')
            ->call('storeUsers')
            ->assertHasErrors(['username' => 'unique']);
    }

    public function test_username_valid_membuat_user_dan_password_minimal_divalidasi(): void
    {
        Livewire::actingAs($this->superadmin)
            ->test(UsersComponent::class)
            ->set('username', 'admin_pendek')
            ->set('name', 'Admin Pendek')
            ->set('level', 'admin')
            ->set('password', 'pendek')
            ->call('storeUsers')
            ->assertHasErrors(['password' => 'min']);

        Livewire::actingAs($this->superadmin)
            ->test(UsersComponent::class)
            ->set('username', 'admin_valid')
            ->set('name', 'Admin Valid')
            ->set('email', 'admin_valid@example.test')
            ->set('level', 'admin')
            ->set('password', 'password123')
            ->call('storeUsers')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('users', [
            'username' => 'admin_valid',
            'name' => 'Admin Valid',
            'level' => 'admin',
            'status_akun' => 'aktif',
            'wajib_ganti_password' => true,
        ]);
    }

    public function test_admin_tidak_dapat_mengakses_halaman_users_atau_membuat_user(): void
    {
        $admin = $this->buatUser('admin_biasa');

        // Route /users dibatasi check.level:superadmin (menghasilkan 404).
        $this->actingAs($admin)->get('/users')->assertNotFound();

        // Backend component juga menolak pembuatan user, bukan hanya UI.
        Livewire::actingAs($admin)
            ->test(UsersComponent::class)
            ->set('username', 'admin_tidak_boleh')
            ->set('name', 'Admin Tidak Boleh')
            ->set('level', 'superadmin')
            ->set('password', 'password123')
            ->call('storeUsers')
            ->assertStatus(403);
    }

    public function test_form_edit_user_tetap_berfungsi(): void
    {
        $user = $this->buatUser('admin_edit');

        Livewire::actingAs($this->superadmin)
            ->test(UsersComponent::class)
            ->call('editUsers', $user->id)
            ->set('name', 'Nama Setelah Edit')
            ->call('updateUsers')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'name' => 'Nama Setelah Edit',
        ]);
    }

    public function test_modal_dapat_dibuka_dan_ditutup_berulang(): void
    {
        $component = Livewire::actingAs($this->superadmin)
            ->test(UsersComponent::class)
            ->assertSeeHtml('id="addUsersModal"')
            ->assertSeeHtml('id="editUsersModal"');

        for ($i = 0; $i < 3; $i++) {
            $component->set('username', 'siklus_'.$i)
                ->call('close')
                ->assertDispatched('close-users-modal')
                ->assertSet('username', null);
        }
    }

    private function buatUser(string $username): User
    {
        $suffix = Str::random(6);

        return User::create([
            'name' => 'User '.$username,
            'username' => $username.'_'.$suffix,
            'email' => $username.'_'.$suffix.'@example.test',
            'password' => bcrypt('password123'),
            'level' => 'admin',
            'status_akun' => 'aktif',
            'wajib_ganti_password' => false,
        ]);
    }
}
