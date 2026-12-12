<?php

namespace Tests\Unit\Telegram;

use App\Telegram\Exceptions\TelegramException;
use App\Telegram\Exceptions\TelegramForbiddenException;
use App\Telegram\Exceptions\TelegramRateLimitedException;
use App\Telegram\Exceptions\TelegramUnavailableException;
use App\Telegram\HttpBotApi;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class HttpBotApiTest extends TestCase
{
    private const TOKEN = '123456:SECRET-test-token';

    private const BASE = 'https://api.telegram.org/bot123456:SECRET-test-token';

    private function api(): HttpBotApi
    {
        return new HttpBotApi(self::TOKEN);
    }

    public function test_send_message_posts_json_with_html_parse_mode_and_returns_the_message(): void
    {
        Http::fake([
            self::BASE.'/sendMessage' => Http::response([
                'ok' => true,
                'result' => ['message_id' => 42, 'chat' => ['id' => 1001], 'date' => 1765500000, 'text' => 'Hi'],
            ]),
        ]);

        $message = $this->api()->sendMessage(1001, '<b>Hi</b>', ['inline_keyboard' => [[['text' => 'Book', 'callback_data' => 'book']]]]);

        $this->assertSame(42, $message['message_id']);
        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && $request->isJson()
            && $request['chat_id'] === 1001
            && $request['text'] === '<b>Hi</b>'
            && $request['parse_mode'] === 'HTML'
            && $request['reply_markup']['inline_keyboard'][0][0]['callback_data'] === 'book');
    }

    public function test_edit_message_text_replaces_text_and_buttons(): void
    {
        Http::fake([self::BASE.'/editMessageText' => Http::response(['ok' => true, 'result' => ['message_id' => 42]])]);

        $this->api()->editMessageText(1001, 42, 'Pick a day', ['inline_keyboard' => [[['text' => 'Back', 'callback_data' => 'back']]]]);

        Http::assertSent(fn (Request $request) => $request['chat_id'] === 1001
            && $request['message_id'] === 42
            && $request['text'] === 'Pick a day'
            && $request['parse_mode'] === 'HTML'
            && $request['reply_markup']['inline_keyboard'][0][0]['text'] === 'Back');
    }

    public function test_edit_message_text_without_buttons_removes_them(): void
    {
        Http::fake([self::BASE.'/editMessageText' => Http::response(['ok' => true, 'result' => ['message_id' => 42]])]);

        $this->api()->editMessageText(1001, 42, 'Booked');

        Http::assertSent(fn (Request $request) => str_contains($request->body(), '"reply_markup":{"inline_keyboard":[]}'));
    }

    public function test_b03_editing_a_message_to_the_same_content_is_not_an_error(): void
    {
        // A second press on the same button produces the same screen again.
        Http::fake([
            self::BASE.'/editMessageText' => Http::response([
                'ok' => false,
                'error_code' => 400,
                'description' => 'Bad Request: message is not modified: specified new message content and reply markup are exactly the same as a current content and reply markup of the message',
            ], 400),
        ]);

        $this->api()->editMessageText(1001, 42, 'Pick a day');

        Http::assertSentCount(1);
    }

    public function test_other_edit_errors_are_thrown(): void
    {
        Http::fake([
            self::BASE.'/editMessageText' => Http::response(['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: message to edit not found'], 400),
        ]);

        $this->expectException(TelegramException::class);
        $this->expectExceptionMessage('message to edit not found');

        $this->api()->editMessageText(1001, 42, 'Pick a day');
    }

    public function test_answer_callback_query_without_text_sends_only_the_id(): void
    {
        Http::fake([self::BASE.'/answerCallbackQuery' => Http::response(['ok' => true, 'result' => true])]);

        $this->api()->answerCallbackQuery('cb-1');

        Http::assertSent(fn (Request $request) => $request->data() === ['callback_query_id' => 'cb-1']);
    }

    public function test_answer_callback_query_can_show_an_alert(): void
    {
        Http::fake([self::BASE.'/answerCallbackQuery' => Http::response(['ok' => true, 'result' => true])]);

        $this->api()->answerCallbackQuery('cb-1', 'This time was just taken.', showAlert: true);

        Http::assertSent(fn (Request $request) => $request->data() === [
            'callback_query_id' => 'cb-1',
            'text' => 'This time was just taken.',
            'show_alert' => true,
        ]);
    }

    public function test_method_without_parameters_sends_an_empty_json_object(): void
    {
        Http::fake([
            self::BASE.'/getMe' => Http::response(['ok' => true, 'result' => ['id' => 7000000001, 'is_bot' => true, 'first_name' => 'Bot']]),
        ]);

        $this->assertSame(7000000001, $this->api()->getMe()['id']);
        Http::assertSent(fn (Request $request) => $request->body() === '{}');
    }

    public function test_telegram_ids_beyond_32_bits_are_kept_as_integers(): void
    {
        Http::fake([
            self::BASE.'/sendMessage' => Http::response(['ok' => true, 'result' => ['message_id' => 1, 'chat' => ['id' => -1009876543210]]]),
        ]);

        $this->assertSame(-1009876543210, $this->api()->sendMessage(-1009876543210, 'New booking')['chat']['id']);
        Http::assertSent(fn (Request $request) => str_contains($request->body(), '"chat_id":-1009876543210'));
    }

    public function test_get_updates_lists_allowed_updates_and_waits_longer_than_the_poll_timeout(): void
    {
        Http::fake([
            self::BASE.'/getUpdates' => Http::response(['ok' => true, 'result' => [['update_id' => 10, 'message' => ['message_id' => 1]]]]),
        ]);

        $updates = $this->api()->getUpdates(10, 25, ['message', 'callback_query']);

        $this->assertSame(10, $updates[0]['update_id']);
        Http::assertSent(fn (Request $request) => $request['offset'] === 10
            && $request['timeout'] === 25
            && $request['allowed_updates'] === ['message', 'callback_query']);
    }

    public function test_400_bad_request_throws_with_the_telegram_description(): void
    {
        Http::fake([
            self::BASE.'/sendMessage' => Http::response(['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: chat not found'], 400),
        ]);

        try {
            $this->api()->sendMessage(1, 'x');
            $this->fail('No exception');
        } catch (TelegramException $e) {
            $this->assertSame(TelegramException::class, $e::class);
            $this->assertSame(400, $e->errorCode);
            $this->assertSame('Bad Request: chat not found', $e->description);
        }
    }

    public function test_b12_403_throws_forbidden(): void
    {
        Http::fake([
            self::BASE.'/sendMessage' => Http::response(['ok' => false, 'error_code' => 403, 'description' => 'Forbidden: bot was blocked by the user'], 403),
        ]);

        $this->expectException(TelegramForbiddenException::class);
        $this->expectExceptionMessage('Forbidden: bot was blocked by the user');

        $this->api()->sendMessage(1, 'x');
    }

    public function test_b16_429_throws_rate_limited_with_retry_after(): void
    {
        Http::fake([
            self::BASE.'/sendMessage' => Http::response([
                'ok' => false,
                'error_code' => 429,
                'description' => 'Too Many Requests: retry after 7',
                'parameters' => ['retry_after' => 7],
            ], 429),
        ]);

        try {
            $this->api()->sendMessage(1, 'x');
            $this->fail('No exception');
        } catch (TelegramRateLimitedException $e) {
            $this->assertSame(7, $e->retryAfter());
        }
    }

    public function test_b16_5xx_with_a_non_json_body_throws_unavailable(): void
    {
        Http::fake([
            self::BASE.'/sendMessage' => Http::response('<html><body>502 Bad Gateway</body></html>', 502),
        ]);

        try {
            $this->api()->sendMessage(1, 'x');
            $this->fail('No exception');
        } catch (TelegramUnavailableException $e) {
            $this->assertSame(502, $e->errorCode);
            $this->assertSame('HTTP 502', $e->description);
        }
    }

    public function test_b16_5xx_with_a_json_body_throws_unavailable(): void
    {
        Http::fake([
            self::BASE.'/sendMessage' => Http::response(['ok' => false, 'error_code' => 500, 'description' => 'Internal Server Error'], 500),
        ]);

        $this->expectException(TelegramUnavailableException::class);

        $this->api()->sendMessage(1, 'x');
    }

    public function test_b16_connection_failure_throws_unavailable_without_the_token(): void
    {
        Http::fake(function (Request $request) {
            throw new ConnectionException('cURL error 28: Operation timed out for '.$request->url().' and '.rawurlencode(self::TOKEN));
        });

        try {
            $this->api()->sendMessage(1, 'x');
            $this->fail('No exception');
        } catch (TelegramUnavailableException $e) {
            $this->assertStringContainsString('Operation timed out', $e->getMessage());
            $this->assertStringNotContainsString('SECRET-test-token', $e->getMessage());
            $this->assertStringNotContainsString(rawurlencode(self::TOKEN), $e->getMessage());
            // The original exception carries the URL with the token, so it is not chained.
            $this->assertNull($e->getPrevious());
        }
    }

    public function test_error_description_is_redacted_if_it_echoes_the_token(): void
    {
        Http::fake([
            self::BASE.'/getMe' => Http::response(['ok' => false, 'error_code' => 404, 'description' => 'Not Found: bot'.self::TOKEN], 404),
        ]);

        try {
            $this->api()->getMe();
            $this->fail('No exception');
        } catch (TelegramException $e) {
            $this->assertStringNotContainsString(self::TOKEN, $e->getMessage());
        }
    }

    public function test_empty_token_is_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new HttpBotApi('');
    }
}
