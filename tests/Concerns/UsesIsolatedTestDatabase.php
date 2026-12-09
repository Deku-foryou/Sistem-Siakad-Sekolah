<?php

namespace Tests\Concerns;

use Illuminate\Support\Facades\DB;

/**
 * Mengarahkan test ke database test terpisah (DB_TEST_DATABASE).
 * Gagal dengan jelas bila database test tidak tersedia atau sama dengan DB aktif.
 */
trait UsesIsolatedTestDatabase
{
    protected function gunakanDatabaseUjiTerisolasi(): void
    {
        $databaseAktif = config('database.connections.mysql.database');
        $databaseUji = config('database.connections.testing.database');

        if (! is_string($databaseUji) || trim($databaseUji) === '') {
            $this->fail('DB_TEST_DATABASE belum dikonfigurasi; test dihentikan agar tidak menyentuh database aktif.');
        }

        if ($databaseUji === $databaseAktif) {
            $this->fail('DB_TEST_DATABASE sama dengan database aktif; gunakan database test terpisah.');
        }

        config(['database.default' => 'testing']);
        DB::purge('testing');
        DB::setDefaultConnection('testing');
    }
}
