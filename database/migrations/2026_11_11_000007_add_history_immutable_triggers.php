<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * FONDASI HUBUNGAN WALI–SISWA — Tahap 2B.7.4B
 *
 * Trigger MySQL anti-mutasi histori (append-only):
 *   walimurid_history_bu  BEFORE UPDATE  → tolak
 *   walimurid_history_bd  BEFORE DELETE  → tolak
 *   waliakun_history_bu   BEFORE UPDATE  → tolak
 *   waliakun_history_bd   BEFORE DELETE  → tolak
 *
 * INSERT histori TETAP DIPERBOLEHKAN.
 *
 * Penolakan memakai SIGNAL SQLSTATE '45000' — MySQL Math Error / user exception.
 * Semua pesan SIGNAL tidak mengandung data sensitif.
 *
 * Idempotent: trigger yang sudah ada dan definisinya sesuai akan dilewati;
 * trigger yang sudah ada tetapi berbeda tidak pernah ditimpa.
 */
return new class extends Migration
{
    /** @var array<string, array<string, string>> */
    private const TRIGGERS = [
        'walimurid_history' => ['bu' => 'UPDATE', 'bd' => 'DELETE'],
        'waliakun_history' => ['bu' => 'UPDATE', 'bd' => 'DELETE'],
    ];

    public function up(): void
    {
        foreach (self::TRIGGERS as $table => $events) {
            foreach ($events as $suffix => $event) {
                $this->pastikanTrigger($table, $suffix, $event);
            }
        }
    }

    public function down(): void
    {
        foreach (self::TRIGGERS as $table => $events) {
            foreach ($events as $suffix => $event) {
                $this->hapusTriggerJikaMilik($table, $suffix, $event);
            }
        }
    }

    private function pastikanTrigger(string $table, string $suffix, string $event): void
    {
        $nama = $table.'_'.$suffix;
        $trigger = $this->ambilTrigger($nama);

        if ($trigger !== null) {
            if ($this->triggerSesuai($trigger, $table, $event)) {
                return;
            }

            throw new \RuntimeException(
                "Trigger {$nama} sudah ada dengan definisi berbeda; tidak ditimpa."
            );
        }

        DB::unprepared(
            "CREATE TRIGGER `{$nama}` BEFORE {$event} ON `{$table}` FOR EACH ROW
             BEGIN
               SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$table} bersifat append-only: {$event} ditolak.';
             END"
        );
    }

    private function hapusTriggerJikaMilik(string $table, string $suffix, string $event): void
    {
        $nama = $table.'_'.$suffix;
        $trigger = $this->ambilTrigger($nama);

        if ($trigger === null || ! $this->triggerSesuai($trigger, $table, $event)) {
            return;
        }

        DB::unprepared("DROP TRIGGER IF EXISTS `{$nama}`");
    }

    private function ambilTrigger(string $nama): ?object
    {
        return DB::table('information_schema.triggers')
            ->where('trigger_schema', DB::getDatabaseName())
            ->where('trigger_name', $nama)
            ->first();
    }

    private function triggerSesuai(object $trigger, string $table, string $event): bool
    {
        $statement = $this->metadata($trigger, 'ACTION_STATEMENT');

        return strtoupper($this->metadata($trigger, 'ACTION_TIMING')) === 'BEFORE'
            && strtoupper($this->metadata($trigger, 'EVENT_MANIPULATION')) === strtoupper($event)
            && $this->metadata($trigger, 'EVENT_OBJECT_TABLE') === $table
            && str_contains(strtoupper($statement), 'SIGNAL SQLSTATE')
            && str_contains($statement, '45000')
            && str_contains($statement, 'append-only');
    }

    private function metadata(object $trigger, string $key): string
    {
        foreach ((array) $trigger as $nama => $nilai) {
            if (strcasecmp((string) $nama, $key) === 0) {
                return (string) $nilai;
            }
        }

        return '';
    }
};
