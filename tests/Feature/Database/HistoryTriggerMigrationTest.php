<?php

namespace Tests\Feature\Database;

use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Concerns\UsesIsolatedTestDatabase;
use Tests\TestCase;

/**
 * Integrasi MySQL untuk hardening trigger immutable history.
 * Test ini membuat tabel/trigger sementara berprefiks acak pada database test
 * terisolasi dan membersihkannya di tearDown. Tidak memakai database aplikasi.
 */
class HistoryTriggerMigrationTest extends TestCase
{
    use UsesIsolatedTestDatabase;

    private string $table;

    protected function setUp(): void
    {
        parent::setUp();

        $this->gunakanDatabaseUjiTerisolasi();
        $this->table = 'uji_history_'.Str::lower(Str::random(8));

        Schema::create($this->table, function (Blueprint $table) {
            $table->increments('id');
            $table->string('nilai')->nullable();
        });
    }

    protected function tearDown(): void
    {
        foreach (['bu', 'bd'] as $suffix) {
            DB::unprepared("DROP TRIGGER IF EXISTS `{$this->table}_{$suffix}`");
        }

        Schema::dropIfExists($this->table);

        parent::tearDown();
    }

    public function test_membuat_trigger_lengkap_idempotent_dan_immutable(): void
    {
        $this->panggil('pastikanTrigger', $this->table, 'bu', 'UPDATE');
        $this->panggil('pastikanTrigger', $this->table, 'bd', 'DELETE');

        $this->assertSame(2, $this->jumlahTrigger());

        // Rerun harus no-op, bukan gagal karena trigger sudah ada.
        $this->panggil('pastikanTrigger', $this->table, 'bu', 'UPDATE');
        $this->panggil('pastikanTrigger', $this->table, 'bd', 'DELETE');
        $this->assertSame(2, $this->jumlahTrigger());

        DB::table($this->table)->insert(['nilai' => 'awal']);

        try {
            DB::table($this->table)->update(['nilai' => 'diubah']);
            $this->fail('UPDATE seharusnya ditolak trigger.');
        } catch (QueryException) {
            // diharapkan SQLSTATE 45000
        }

        $this->assertSame('awal', DB::table($this->table)->value('nilai'));

        try {
            DB::table($this->table)->delete();
            $this->fail('DELETE seharusnya ditolak trigger.');
        } catch (QueryException) {
            // diharapkan
        }

        $this->assertSame(1, DB::table($this->table)->count());
    }

    public function test_melanjutkan_kondisi_parsial_tanpa_duplikasi(): void
    {
        $this->panggil('pastikanTrigger', $this->table, 'bu', 'UPDATE');
        $this->panggil('pastikanTrigger', $this->table, 'bd', 'DELETE');

        DB::unprepared("DROP TRIGGER `{$this->table}_bu`");
        $this->assertSame(1, $this->jumlahTrigger());

        $this->panggil('pastikanTrigger', $this->table, 'bu', 'UPDATE');

        $this->assertSame(2, $this->jumlahTrigger());
    }

    public function test_trigger_incompatible_tidak_ditimpa(): void
    {
        DB::unprepared(
            "CREATE TRIGGER `{$this->table}_bu` BEFORE UPDATE ON `{$this->table}`
             FOR EACH ROW SET NEW.nilai = 'dimodifikasi'"
        );

        try {
            $this->panggil('pastikanTrigger', $this->table, 'bu', 'UPDATE');
            $this->fail('Trigger incompatible seharusnya menolak, bukan ditimpa.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('definisi berbeda', $e->getMessage());
        }

        $statement = $this->metadataTrigger("{$this->table}_bu", 'ACTION_STATEMENT');
        $this->assertStringNotContainsString('SIGNAL SQLSTATE', $statement);
    }

    public function test_down_hanya_menghapus_trigger_milik_migration(): void
    {
        $this->panggil('pastikanTrigger', $this->table, 'bu', 'UPDATE');

        DB::unprepared(
            "CREATE TRIGGER `{$this->table}_bd` BEFORE DELETE ON `{$this->table}`
             FOR EACH ROW SET @uji_trigger = OLD.id"
        );

        $this->panggil('hapusTriggerJikaMilik', $this->table, 'bu', 'UPDATE');
        $this->panggil('hapusTriggerJikaMilik', $this->table, 'bd', 'DELETE');

        $this->assertNull($this->metadataTrigger("{$this->table}_bu", 'TRIGGER_NAME'));
        $this->assertSame(
            "{$this->table}_bd",
            $this->metadataTrigger("{$this->table}_bd", 'TRIGGER_NAME'),
        );
    }

    private function panggil(string $method, mixed ...$args): mixed
    {
        $migration = require database_path('migrations/2026_11_11_000007_add_history_immutable_triggers.php');
        $reflection = new \ReflectionMethod($migration, $method);
        $reflection->setAccessible(true);

        return $reflection->invoke($migration, ...$args);
    }

    private function jumlahTrigger(): int
    {
        return DB::table('information_schema.triggers')
            ->where('trigger_schema', DB::getDatabaseName())
            ->whereIn('trigger_name', ["{$this->table}_bu", "{$this->table}_bd"])
            ->count();
    }

    private function metadataTrigger(string $nama, string $key): mixed
    {
        $row = DB::table('information_schema.triggers')
            ->where('trigger_schema', DB::getDatabaseName())
            ->where('trigger_name', $nama)
            ->first();

        if ($row === null) {
            return null;
        }

        foreach ((array) $row as $kolom => $nilai) {
            if (strcasecmp((string) $kolom, $key) === 0) {
                return $nilai;
            }
        }

        return null;
    }
}
