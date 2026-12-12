<?php

namespace Tests\Feature\Telegram;

use App\Enums\Attention;
use App\Enums\EventType;
use App\Jobs\SendTelegramMessage;
use App\Models\EventLog;
use App\Telegram\BotApi;
use App\Telegram\HttpBotApi;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\Studio;
use Tests\TestCase;

class SendTelegramMessageTest extends TestCase
{
    use RefreshDatabase;
    use Studio;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpStudio();
        $this->app->instance(BotApi::class, new HttpBotApi('123456:TEST-TOKEN'));
        config(['queue.default' => 'database']);
    }

    private function runQueuedJobOnce(): void
    {
        $this->runCommand('queue:work', ['--once' => true, '--stop-when-empty' => true])->assertSuccessful();
    }

    public function test_b16_on_429_the_job_is_retried_after_retry_after_seconds(): void
    {
        $this->freezeTime();
        Http::fake([
            '*/sendMessage' => Http::response([
                'ok' => false,
                'error_code' => 429,
                'description' => 'Too Many Requests: retry after 7',
                'parameters' => ['retry_after' => 7],
            ], 429),
        ]);

        SendTelegramMessage::dispatch(2001, 'New booking');
        $this->runQueuedJobOnce();

        $job = DB::table('jobs')->sole();
        $this->assertSame(now()->addSeconds(7)->timestamp, (int) $job->available_at);
        $this->assertSame(1, (int) $job->attempts);
        $this->assertDatabaseCount('failed_jobs', 0);
    }

    public function test_b12_403_marks_the_client_unreachable_and_the_booking_for_attention(): void
    {
        $haircut = $this->service();
        $daniel = $this->specialist('Daniel', [$haircut]);
        $anna = $this->client('Anna', 5100000001);
        $booking = $this->existingBooking($daniel, $haircut, '2027-01-13 10:00', $anna);
        Http::fake([
            '*/sendMessage' => Http::response(['ok' => false, 'error_code' => 403, 'description' => 'Forbidden: bot was blocked by the user'], 403),
        ]);

        SendTelegramMessage::dispatch(5100000001, 'Sorry, the studio had to cancel your booking', null, $booking->id);
        $this->runQueuedJobOnce();

        $this->assertFalse($anna->refresh()->can_message);
        $this->assertSame(Attention::Undeliverable, $booking->refresh()->attention);
        $this->assertSame(1, EventLog::query()->where('type', EventType::MessageUndeliverable)->count());
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 0);
    }

    public function test_b16_5xx_is_retried_with_a_pause(): void
    {
        $this->freezeTime();
        Http::fake(['*/sendMessage' => Http::response('Bad Gateway', 502)]);

        SendTelegramMessage::dispatch(2001, 'Hi');
        $this->runQueuedJobOnce();

        $job = DB::table('jobs')->sole();
        $this->assertSame(now()->addSeconds(5)->timestamp, (int) $job->available_at);
    }

    public function test_400_fails_at_once_without_the_token_in_the_error(): void
    {
        Http::fake([
            '*/sendMessage' => Http::response(['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: chat not found'], 400),
        ]);

        SendTelegramMessage::dispatch(2001, 'Hi');
        $this->runQueuedJobOnce();

        $this->assertDatabaseCount('jobs', 0);
        $failed = DB::table('failed_jobs')->sole();
        $this->assertStringContainsString('chat not found', (string) $failed->exception);
        $this->assertStringNotContainsString('TEST-TOKEN', (string) $failed->exception);
    }
}
