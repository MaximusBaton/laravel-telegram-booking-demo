<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\PendingCommand;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // No test may reach the network: every HTTP call must be faked.
        Http::preventStrayRequests();
    }

    /**
     * artisan() with its return type narrowed for static analysis.
     *
     * @param  array<string, mixed>  $parameters
     */
    protected function runCommand(string $command, array $parameters = []): PendingCommand
    {
        $pending = $this->artisan($command, $parameters);
        assert($pending instanceof PendingCommand);

        return $pending;
    }
}
