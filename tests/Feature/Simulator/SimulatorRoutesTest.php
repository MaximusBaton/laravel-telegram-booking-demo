<?php

namespace Tests\Feature\Simulator;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SimulatorRoutesTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        $this->setDriver('fake');

        parent::tearDown();
    }

    private function setDriver(string $driver): void
    {
        putenv("TELEGRAM_DRIVER={$driver}");
        $_ENV['TELEGRAM_DRIVER'] = $driver;
        $_SERVER['TELEGRAM_DRIVER'] = $driver;
    }

    public function test_simulator_routes_exist_with_the_fake_driver(): void
    {
        $this->get('/simulator')->assertOk()->assertSee('Try Anna');
        $this->get('/')->assertOk()->assertSee(route('simulator.show'), false);
    }

    public function test_simulator_routes_are_not_registered_with_a_real_bot(): void
    {
        // Routes are registered when the app boots, so boot it again with the bot driver.
        $this->setDriver('bot');
        $this->refreshApplication();

        foreach (['/simulator', '/simulator/state?persona=anna'] as $url) {
            $this->get($url)->assertNotFound();
        }

        foreach (['message', 'press', 'try-annas-time', 'remind', 'reset'] as $action) {
            $this->postJson("/simulator/{$action}", ['persona' => 'anna'])->assertNotFound();
        }

        $this->get('/')->assertOk()->assertDontSee('/simulator');
    }
}
