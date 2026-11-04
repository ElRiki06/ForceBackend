<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('testing', app()->environment());
        $this->assertSame('pgsql', config('database.default'));
        $this->assertSame('127.0.0.1', config('database.connections.pgsql.host'));
        $this->assertSame('55439', (string) config('database.connections.pgsql.port'));
        $this->assertSame('force_backend_test', config('database.connections.pgsql.database'));
        $this->assertEmpty(config('database.connections.pgsql.url'));
        $this->assertSame('force_test', config('database.connections.pgsql.username'));
        $this->assertSame('disable', config('database.connections.pgsql.sslmode'));
        $this->assertFalse(app()->configurationIsCached());
        Http::preventStrayRequests();
    }
}
