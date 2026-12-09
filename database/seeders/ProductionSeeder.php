<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

/**
 * Inisialisasi master data produksi.
 *
 * Hanya menjalankan paket/role dan menu aplikasi. TIDAK memanggil
 * DemoSiakadSeeder atau turunannya, dan TIDAK membuat akun pengguna.
 * Akun superadmin pertama dibuat terpisah melalui:
 *
 *     php artisan siakad:buat-superadmin
 */
class ProductionSeeder extends Seeder
{
    public function run(): void
    {
        // Urutan mengikuti dependensi menu: paket/role lebih dulu,
        // lalu menu inti, akademik, wali, dan keuangan.
        $this->call([
            PaketDefaultSeeder::class,

            // Menu inti & data induk
            AkademikMenuSeeder::class,
            BerandaMenuSeeder::class,
            DataIndukMenuSeeder::class,
            IkonMenuSeeder::class,

            // Jadwal & absensi
            JadwalMenuSeeder::class,
            JadwalKelasMenuSeeder::class,
            JamhariMenuSeeder::class,
            JampelajaranCleanupSeeder::class,
            SemesterMenuCleanupSeeder::class,
            PolajamCleanupSeeder::class,
            AbsensiHarianMenuSeeder::class,
            JadwalGuruMenuSeeder::class,
            JadwalSiswaMenuSeeder::class,
            ProfilSiswaMenuSeeder::class,
            MenuLabelSettingCleanupSeeder::class,

            // Pengumuman & penilaian
            PengumumanMenuSeeder::class,
            PenilaianMenuSeeder::class,
            InputNilaiMenuSeeder::class,
            FinalisasiKoreksiMenuSeeder::class,
            RaporWaliKelasMenuSeeder::class,
            RaporSiswaMenuSeeder::class,
            NotifikasiMenuSeeder::class,

            // Portal wali
            WaliAkunMenuSeeder::class,
            WaliBerandaMenuSeeder::class,
            WaliRelasiMenuSeeder::class,
            WaliAkademikMenuSeeder::class,
            WaliAntrianMenuSeeder::class,

            // Keuangan
            PembayaranMenuSeeder::class,
            BayarTagihanMenuSeeder::class,
        ]);
    }
}
