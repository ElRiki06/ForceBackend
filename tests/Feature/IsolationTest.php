<?php

declare(strict_types=1);

namespace Tests\Feature;

use Symfony\Component\Process\Process;
use Tests\TestCase;

final class IsolationTest extends TestCase
{
    public function test_workers_override_external_database_and_auth_configuration_before_boot(): void
    {
        $process = new Process([PHP_BINARY, '-c', base_path('.runtime/php.ini'), base_path('tests/isolation-probe.php')], base_path(), [
            'APP_ENV' => 'production', 'APP_CONFIG_CACHE' => base_path('bootstrap/cache/config.php'),
            'DB_URL' => 'pgsql://invalid.invalid/not-a-connection', 'DB_HOST' => 'invalid.invalid',
            'DB_PASSWORD' => 'not-a-credential', 'SUPABASE_URL' => 'https://invalid.invalid',
        ]);
        $process->mustRun();
        $this->assertSame(['isolated' => true], json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR));
    }
}
