<?php

namespace Tests\Feature\Telegram;

use App\Models\TelegramUpdate;
use App\Telegram\BotApi;
use App\Telegram\HttpBotApi;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Tests\Support\TelegramUpdates;
use Tests\TestCase;

class PollCommandTest extends TestCase
{
    use RefreshDatabase;
    use TelegramUpdates;

    /** A response that stops the polling loop in tests. */
    private const UNAUTHORIZED = ['ok' => false, 'error_code' => 401, 'description' => 'Unauthorized'];

    protected function setUp(): void
    {
        parent::setUp();

        config(['telegram.driver' => 'bot']);
        $this->app->instance(BotApi::class, new HttpBotApi('123456:TEST-TOKEN'));
        Queue::fake();
        Sleep::fake();
    }

    /**
     * @param  list<array{0: array<string, mixed>, 1: int}>  $getUpdatesResponses
     */
    private function fakeTelegram(array $getUpdatesResponses): void
    {
        $sequence = Http::sequence();
        foreach ($getUpdatesResponses as [$body, $status]) {
            $sequence->push($body, $status);
        }

        Http::fake([
            '*/deleteWebhook' => Http::response(['ok' => true, 'result' => true]),
            '*/getUpdates' => $sequence,
        ]);
    }

    public function test_updates_are_stored_and_confirmed_with_the_next_offset(): void
    {
        $this->fakeTelegram([
            [['ok' => true, 'result' => [$this->privateMessage(10, 2001, 'a'), $this->privateMessage(11, 2002, 'b')]], 200],
            [self::UNAUTHORIZED, 401],
        ]);

        $this->runCommand('telegram:poll')->assertFailed();

        $this->assertSame([10, 11], TelegramUpdate::query()->orderBy('update_id')->pluck('update_id')->all());
        $offsets = Http::recorded()
            ->filter(fn (array $pair) => str_ends_with($pair[0]->url(), '/getUpdates'))
            ->map(fn (array $pair) => $pair[0]['offset'])
            ->values()
            ->all();
        $this->assertSame([0, 12], $offsets);
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/getUpdates')
            && $request['allowed_updates'] === ['message', 'callback_query']);
    }

    public function test_b03_an_update_received_again_after_a_restart_is_stored_once(): void
    {
        // The poller stopped before the next getUpdates confirmed update 10, so Telegram sends it again.
        $this->fakeTelegram([
            [['ok' => true, 'result' => [$this->privateMessage(10, 2001, 'a')]], 200],
            [['ok' => true, 'result' => [$this->privateMessage(10, 2001, 'a')]], 200],
        ]);

        $this->runCommand('telegram:poll', ['--once' => true])->assertSuccessful();
        $this->runCommand('telegram:poll', ['--once' => true])->assertSuccessful();

        $this->assertDatabaseCount('telegram_updates', 1);
    }

    public function test_b16_on_429_polling_waits_retry_after_seconds(): void
    {
        $this->fakeTelegram([
            [['ok' => false, 'error_code' => 429, 'description' => 'Too Many Requests: retry after 3', 'parameters' => ['retry_after' => 3]], 429],
            [self::UNAUTHORIZED, 401],
        ]);

        $this->runCommand('telegram:poll')->assertFailed();

        Sleep::assertSequence([Sleep::for(3)->seconds()]);
    }

    public function test_b16_telegram_unavailable_pauses_and_polls_again(): void
    {
        $this->fakeTelegram([
            [['ok' => false, 'error_code' => 502, 'description' => 'Bad Gateway'], 502],
            [['ok' => true, 'result' => [$this->privateMessage(20, 2001, 'a')]], 200],
            [self::UNAUTHORIZED, 401],
        ]);

        $this->runCommand('telegram:poll')->assertFailed();

        Sleep::assertSequence([Sleep::for(5)->seconds()]);
        $this->assertDatabaseCount('telegram_updates', 1);
    }

    public function test_polling_refuses_to_run_with_the_fake_driver(): void
    {
        config(['telegram.driver' => 'fake']);

        $this->runCommand('telegram:poll')
            ->expectsOutputToContain('Polling needs TELEGRAM_DRIVER=bot')
            ->assertFailed();
    }
}
