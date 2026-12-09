<?php

namespace Tests\Feature\Database;

use Illuminate\Support\Facades\Schema;
use Tests\Concerns\UsesIsolatedTestDatabase;
use Tests\TestCase;

/**
 * Integrasi MySQL untuk migration korektif index usermenu.
 * DDL tidak dibungkus transaksi; index dikembalikan ke kondisi awal di finally.
 */
class UsermenuIndexMigrationTest extends TestCase
{
    use UsesIsolatedTestDatabase;

    private const INDEX = 'usermenu_user_appmenu_index';

    public function test_migration_korektif_membuat_index_dan_down_hanya_menghapus_index_itu(): void
    {
        $this->gunakanDatabaseUjiTerisolasi();

        $migration = require database_path('migrations/2026_12_09_000001_add_usermenu_user_appmenu_index.php');

        try {
            $migration->up();

            $this->assertTrue(Schema::hasIndex('usermenu', self::INDEX));

            $index = collect(Schema::getIndexes('usermenu'))
                ->firstWhere('name', self::INDEX);

            $this->assertNotNull($index);
            $this->assertSame(
                ['user_iduser', 'appmenunew_idappmenunew'],
                array_map('strtolower', $index['columns']),
            );

            // Rerun harus no-op.
            $migration->up();
            $this->assertTrue(Schema::hasIndex('usermenu', self::INDEX));
        } finally {
            $migration->down();
        }

        $this->assertFalse(Schema::hasIndex('usermenu', self::INDEX));
    }
}
