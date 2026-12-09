<?php

namespace App\Console\Commands;

use App\Models\Appmenunew;
use App\Models\User;
use App\Models\Usermenu;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

/**
 * Membuat akun superadmin pertama secara interaktif.
 *
 * Password diminta tersembunyi (tidak pernah ditampilkan/di-log) dan
 * tidak dapat diberikan lewat opsi CLI agar tidak tersimpan di shell history.
 */
class BuatSuperadmin extends Command
{
    protected $signature = 'siakad:buat-superadmin';

    protected $description = 'Membuat akun superadmin pertama secara interaktif tanpa menampilkan password';

    public function handle(): int
    {
        if (! $this->input->isInteractive()) {
            $this->error('Command ini memerlukan mode interaktif untuk memasukkan password dengan aman.');

            return self::FAILURE;
        }

        $nama = trim((string) $this->ask('Nama lengkap'));
        $username = trim((string) $this->ask('Username'));
        $email = trim((string) $this->ask('Email'));
        $password = (string) $this->secret('Password (minimal 12 karakter, huruf besar/kecil, dan angka)');
        $konfirmasi = (string) $this->secret('Ulangi password');

        if ($password !== $konfirmasi) {
            $this->error('Konfirmasi password tidak sama.');

            return self::FAILURE;
        }

        $validator = Validator::make([
            'name' => $nama,
            'username' => $username,
            'email' => $email,
            'password' => $password,
        ], [
            'name' => ['required', 'string', 'max:255'],
            'username' => ['required', 'string', 'max:30', 'unique:users,username'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', Password::min(12)->mixedCase()->numbers()],
        ]);

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        DB::transaction(function () use ($nama, $username, $email, $password) {
            $user = User::create([
                'name' => $nama,
                'username' => $username,
                'email' => $email,
                'password' => Hash::make($password),
                'level' => 'superadmin',
                'status_akun' => 'aktif',
                'wajib_ganti_password' => false,
            ]);

            $menus = Appmenunew::query()
                ->whereNotIn('url', ['wali-beranda', 'wali-relasi', 'wali-akademik', 'bayartagihan'])
                ->pluck('idappmenunew');

            foreach ($menus as $menuId) {
                Usermenu::firstOrCreate([
                    'user_iduser' => $user->id,
                    'appmenunew_idappmenunew' => $menuId,
                ]);
            }
        });

        $this->info('Superadmin berhasil dibuat. Password tidak ditampilkan.');

        return self::SUCCESS;
    }
}
