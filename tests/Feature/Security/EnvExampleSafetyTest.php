<?php

namespace Tests\Feature\Security;

use Tests\TestCase;

/**
 * Regression H4: contoh konfigurasi tidak boleh meniru default development.
 * Hanya membaca .env.example (bukan .env).
 */
class EnvExampleSafetyTest extends TestCase
{
    public function test_env_example_memakai_default_produksi_yang_aman(): void
    {
        $values = [];

        foreach (file(base_path('.env.example'), FILE_IGNORE_NEW_LINES) as $line) {
            if (preg_match('/^([A-Z0-9_]+)=(.*)$/', trim($line), $m)) {
                $values[$m[1]] = trim($m[2], " \"'");
            }
        }

        $this->assertSame('production', $values['APP_ENV'] ?? null);
        $this->assertSame('false', strtolower($values['APP_DEBUG'] ?? ''));
        $this->assertStringStartsWith('https://', $values['APP_URL'] ?? '');
        $this->assertSame('warning', $values['LOG_LEVEL'] ?? null);
        $this->assertSame('true', strtolower($values['SESSION_SECURE_COOKIE'] ?? ''));
    }
}
