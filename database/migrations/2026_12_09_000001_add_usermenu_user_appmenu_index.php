<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Koreksi MEDIUM-01 Phase 4A: index komposit usermenu tidak pernah dibuat
 * pada database kosong karena migration lama berjalan sebelum tabel ada.
 *
 * Index ini melayani query sidebar dan pengecekan akses menu:
 *   usermenu.user_iduser + usermenu.appmenunew_idappmenunew
 */
return new class extends Migration
{
    private const INDEX = 'usermenu_user_appmenu_index';

    private const COLUMNS = ['user_iduser', 'appmenunew_idappmenunew'];

    public function up(): void
    {
        if (! Schema::hasTable('usermenu')) {
            return;
        }

        if (Schema::hasIndex('usermenu', self::INDEX)) {
            return;
        }

        if (Schema::hasIndex('usermenu', self::COLUMNS)) {
            return;
        }

        Schema::table('usermenu', function (Blueprint $table) {
            $table->index(self::COLUMNS, self::INDEX);
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('usermenu') || ! Schema::hasIndex('usermenu', self::INDEX)) {
            return;
        }

        // Index komposit dapat menjadi satu-satunya index yang mendukung FK
        // user_iduser. Pastikan ada index pengganti sebelum menghapusnya.
        $punyaPendukung = collect(Schema::getIndexes('usermenu'))->contains(
            function (array $index): bool {
                $columns = array_map('strtolower', $index['columns']);

                return strtolower((string) $index['name']) !== self::INDEX
                    && ($columns[0] ?? null) === 'user_iduser';
            }
        );

        if (! $punyaPendukung && ! Schema::hasIndex('usermenu', 'usermenu_user_iduser_index')) {
            Schema::table('usermenu', function (Blueprint $table) {
                $table->index('user_iduser', 'usermenu_user_iduser_index');
            });
        }

        Schema::table('usermenu', function (Blueprint $table) {
            $table->dropIndex(self::INDEX);
        });
    }
};
