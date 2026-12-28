<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Tests\Support\TestEnvironmentGuard;

abstract class TestCase extends BaseTestCase
{
    use CreatesApplication;

    protected function setUp(): void
    {
        // Fail closed: no test may reach a real database, Redis or external HTTP.
        TestEnvironmentGuard::blockOutboundNetwork();

        parent::setUp();

        TestEnvironmentGuard::assertSafe($this->app);
    }
}
