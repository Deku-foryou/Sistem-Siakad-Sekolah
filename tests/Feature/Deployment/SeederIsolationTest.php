<?php

namespace Tests\Feature\Deployment;

use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoSiakadSeeder;
use Database\Seeders\PaketDefaultSeeder;
use Database\Seeders\ProductionSeeder;
use Tests\TestCase;

/**
 * Memastikan jalur inisialisasi produksi tidak menyentuh demo seeder.
 * Tidak menjalankan seeder sungguhan dan tidak menyentuh database.
 */
class SeederIsolationTest extends TestCase
{
    public function test_production_seeder_hanya_memanggil_master_dan_menu_seeder(): void
    {
        $seeder = new class extends ProductionSeeder
        {
            public array $recorded = [];

            public function call($class, $silent = false, array $parameters = [])
            {
                foreach ((array) $class as $item) {
                    $this->recorded[] = $item;
                }

                return $this;
            }
        };

        $seeder->run();

        $this->assertContains(PaketDefaultSeeder::class, $seeder->recorded);
        $this->assertNotContains(DemoSiakadSeeder::class, $seeder->recorded);

        foreach ($seeder->recorded as $class) {
            $this->assertStringNotContainsString('Demo', class_basename($class));
        }
    }

    public function test_database_seeder_di_luar_local_testing_hanya_menjalankan_production_seeder(): void
    {
        app()->detectEnvironment(fn () => 'production');

        $seeder = new class extends DatabaseSeeder
        {
            public array $recorded = [];

            public function call($class, $silent = false, array $parameters = [])
            {
                foreach ((array) $class as $item) {
                    $this->recorded[] = $item;
                }

                return $this;
            }
        };

        $seeder->run();

        $this->assertSame([ProductionSeeder::class], $seeder->recorded);
    }
}
