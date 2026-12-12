<?php

namespace Tests\Feature\Telegram;

use App\Enums\UpdateStatus;
use App\Jobs\ProcessTelegramUpdate;
use App\Models\TelegramUpdate;
use App\Telegram\UpdateInbox;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Events\JobQueueing;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\Support\TelegramUpdates;
use Tests\TestCase;

class WebhookTest extends TestCase
{
    use RefreshDatabase;
    use TelegramUpdates;

    private const URL = '/api/telegram/webhook';

    /**
     * @return array<string, string>
     */
    private function secretHeader(string $secret = 'test-webhook-secret'): array
    {
        return ['X-Telegram-Bot-Api-Secret-Token' => $secret];
    }

    public function test_b16_request_without_secret_token_is_rejected(): void
    {
        Queue::fake();

        $this->postJson(self::URL, $this->privateMessage(1, 2001, 'hi'))->assertForbidden();

        $this->assertDatabaseCount('telegram_updates', 0);
        Queue::assertNothingPushed();
    }

    public function test_b16_request_with_wrong_secret_token_is_rejected(): void
    {
        Queue::fake();

        $this->postJson(self::URL, $this->privateMessage(1, 2001, 'hi'), $this->secretHeader('test-webhook-secreT'))
            ->assertForbidden();

        $this->assertDatabaseCount('telegram_updates', 0);
    }

    public function test_valid_update_is_stored_and_queued_without_being_processed_inline(): void
    {
        Queue::fake();

        $this->postJson(self::URL, $this->callbackQuery(5, 2001, 40, 'book'), $this->secretHeader())
            ->assertOk();

        $update = TelegramUpdate::query()->sole();
        $this->assertSame(5, $update->update_id);
        $this->assertSame('callback_query', $update->type);
        $this->assertSame(2001, $update->from_id);
        $this->assertSame(UpdateStatus::Pending, $update->status);
        Queue::assertPushed(ProcessTelegramUpdate::class, fn (ProcessTelegramUpdate $job) => $job->telegramUpdateId === $update->id);
        $this->assertDatabaseCount('fake_bot_calls', 0);
    }

    public function test_b03_update_delivered_twice_is_processed_once(): void
    {
        Queue::fake();
        $update = $this->callbackQuery(77, 2001, 40, 'confirm');

        $this->postJson(self::URL, $update, $this->secretHeader())->assertOk();
        // Telegram did not get our answer in time and sends the same update again.
        $this->postJson(self::URL, $update, $this->secretHeader())->assertOk();

        $this->assertDatabaseCount('telegram_updates', 1);
        Queue::assertPushedTimes(ProcessTelegramUpdate::class, 1);
    }

    public function test_b03_inbox_reports_a_duplicate(): void
    {
        Queue::fake();
        $inbox = app(UpdateInbox::class);

        $this->assertTrue($inbox->receive($this->privateMessage(78, 2001, 'hi')));
        $this->assertFalse($inbox->receive($this->privateMessage(78, 2001, 'hi')));
    }

    public function test_update_ids_beyond_32_bits_are_stored(): void
    {
        Queue::fake();

        $this->postJson(self::URL, $this->privateMessage(5000000000, 2001, 'hi'), $this->secretHeader())->assertOk();

        $this->assertSame(5000000000, TelegramUpdate::query()->sole()->update_id);
    }

    public function test_body_without_update_id_is_rejected(): void
    {
        Queue::fake();

        $this->postJson(self::URL, ['message' => ['text' => 'hi']], $this->secretHeader())->assertStatus(400);

        $this->assertDatabaseCount('telegram_updates', 0);
    }

    public function test_b03_update_is_not_lost_when_queueing_fails_after_it_was_stored(): void
    {
        config(['queue.default' => 'database']);
        $this->withoutExceptionHandling();
        $update = $this->privateMessage(80, 2001, 'hi');

        // The update row is written, then putting the job on the queue fails.
        Event::listen(JobQueueing::class, function () {
            throw new RuntimeException('Queue is down');
        });

        try {
            $this->postJson(self::URL, $update, $this->secretHeader());
            $this->fail('No exception');
        } catch (RuntimeException $e) {
            $this->assertSame('Queue is down', $e->getMessage());
        }

        // Telegram got an error, so nothing must be kept that would turn its retry into a "duplicate".
        $this->assertDatabaseCount('telegram_updates', 0);
        $this->assertDatabaseCount('jobs', 0);

        Event::forget(JobQueueing::class);
        $this->postJson(self::URL, $update, $this->secretHeader())->assertOk();

        $stored = TelegramUpdate::query()->sole();
        $job = DB::table('jobs')->sole();
        $this->assertStringContainsString('ProcessTelegramUpdate', (string) $job->payload);
        $this->assertStringContainsString('i:'.$stored->id.';', (string) $job->payload);
    }
}
