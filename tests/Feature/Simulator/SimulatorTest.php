<?php

namespace Tests\Feature\Simulator;

use App\Enums\BookingStatus;
use App\Models\Booking;
use App\Models\Client;
use App\Simulator\Personas;
use App\Telegram\UpdateInbox;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SimulatorTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2027-01-11 08:00', 'Europe/Berlin'));
        $this->seed(DemoSeeder::class);

        // The simulator posts to the webhook over HTTP; here the request is handed to the same inbox.
        // The test queue is synchronous, so the bot answers before the request returns.
        Http::fake(['app:8000/api/telegram/webhook' => function (Request $request) {
            $this->assertSame('test-webhook-secret', $request->header('X-Telegram-Bot-Api-Secret-Token')[0] ?? null);
            app(UpdateInbox::class)->receive($request->data());

            return Http::response(['ok' => true]);
        }]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function act(string $action, string $persona, array $data = []): void
    {
        $this->postJson("/simulator/{$action}", ['persona' => $persona] + $data)->assertOk();
    }

    /**
     * @return array<string, mixed>
     */
    private function state(string $persona): array
    {
        /** @var array<string, mixed> */
        return $this->getJson('/simulator/state?persona='.$persona)->assertOk()->json();
    }

    /**
     * The persona's latest bot message.
     *
     * @return array<string, mixed>
     */
    private function lastBotMessage(string $persona): array
    {
        $messages = array_values(array_filter($this->state($persona)['chat'], fn (array $item) => $item['from'] === 'bot'));

        return end($messages) ?: $this->fail("No bot message for {$persona}.");
    }

    /**
     * Taps a button of the latest bot message whose label matches: the first one, or the $nth.
     */
    private function tap(string $persona, string $pattern, int $nth = 0): void
    {
        $message = $this->lastBotMessage($persona);

        foreach (array_merge([], ...$message['buttons']) as $button) {
            if (preg_match($pattern, $button['text']) === 1 && $nth-- === 0) {
                $this->act('press', $persona, ['message_id' => $message['message_id'], 'data' => $button['data']]);

                return;
            }
        }

        $this->fail("No button matching {$pattern} in: ".json_encode($message['buttons']));
    }

    /**
     * @return list<string>
     */
    private function studioMessages(): array
    {
        return array_column($this->state('anna')['studio']['messages'], 'html');
    }

    private function annasBooking(): Booking
    {
        return Booking::query()->whereHas('client', fn ($query) => $query->where('telegram_id', Personas::ALL['anna']['id']))->sole();
    }

    public function test_the_five_steps_of_try_this(): void
    {
        $this->assertSame([false, false, false, false, false], $this->state('anna')['steps']);
        $seeded = Booking::query()->count();

        // 1. Anna books, not today: a visit within three hours cannot be moved in the bot.
        $this->act('message', 'anna', ['text' => '/start']);
        $this->tap('anna', '/^Book$/');
        $this->tap('anna', '/^Haircut ·/');
        $this->tap('anna', '/^Daniel$/');
        $this->tap('anna', '/^\w{3}, \w{3} \d+$/', 1);
        $this->tap('anna', '/^\d\d:\d\d$/');
        $this->tap('anna', '/^Confirm$/');

        $booking = $this->annasBooking();
        $state = $this->state('anna');
        $this->assertStringContainsString("You're booked!", $this->lastBotMessage('anna')['html']);
        $this->assertTrue($this->lastBotMessage('anna')['edited']);
        $this->assertSame('Booked!', $state['toast']['text']);
        $this->assertCount(1, $state['bookings']);
        $this->assertSame([true, false, false, false, false], $state['steps']);
        $this->assertCount(1, $this->studioMessages());
        $this->assertStringContainsString('New booking', $this->studioMessages()[0]);

        // 2. Alex taps Anna's time on an old message: taken, with the nearest free time.
        $this->assertStringStartsWith($booking->starts_at->setTimezone('Europe/Berlin')->format('D, M j, H:i'), $this->state('alex')['annas_time']);
        $this->act('try-annas-time', 'alex');

        $alex = $this->state('alex');
        $this->assertStringContainsString('has just been taken', $this->lastBotMessage('alex')['html']);
        $this->assertStringContainsString('The nearest free time is', $this->lastBotMessage('alex')['html']);
        $this->assertSame('Sorry, this time is no longer free.', $alex['toast']['text']);
        $this->assertSame([], $alex['bookings']);
        $this->assertTrue($alex['steps'][1]);
        $this->assertSame(1, Booking::query()->count() - $seeded);

        // Alex then takes the time offered instead: step 2 stays done.
        $this->tap('alex', '/^Take /');
        $this->tap('alex', '/^Confirm$/');
        $this->assertCount(1, $this->state('alex')['bookings']);
        $this->assertTrue($this->state('alex')['steps'][1]);

        // 3. A reminder now, and "I'll be there".
        $this->act('remind', 'anna', ['booking_id' => $booking->id]);
        $this->assertStringContainsString('A reminder of your visit', $this->lastBotMessage('anna')['html']);
        $this->tap('anna', "/^I'll be there$/");
        $this->assertTrue($this->state('anna')['bookings'][0]['confirmed']);
        $this->assertTrue($this->state('anna')['steps'][2]);

        // 4. Moved.
        $this->act('message', 'anna', ['text' => '/bookings']);
        $this->tap('anna', '/^Reschedule$/');
        $this->tap('anna', '/^\w{3}, \w{3} \d+$/', 1);
        $this->tap('anna', '/^\d\d:\d\d$/');
        $this->tap('anna', '/^Move it$/');
        $this->assertFalse($this->annasBooking()->starts_at->equalTo($booking->starts_at));
        $this->assertTrue($this->state('anna')['steps'][3]);
        $this->assertStringContainsString('Booking moved', last($this->studioMessages()));

        // 5. Cancelled.
        $this->act('message', 'anna', ['text' => '/bookings']);
        $this->tap('anna', '/^Cancel$/');
        $this->tap('anna', '/^Yes, cancel$/');
        $this->assertSame(BookingStatus::Cancelled, $this->annasBooking()->status);
        // A step once done stays done, though Anna's booking is gone now.
        $this->assertSame([true, true, true, true, true], $this->state('anna')['steps']);
        $this->assertStringContainsString('Cancelled by the client', last($this->studioMessages()));
        $this->assertNull($this->state('alex')['annas_time']);
    }

    public function test_the_studio_chat_is_not_a_clients_chat(): void
    {
        $this->assertNotContains(DemoSeeder::STUDIO_CHAT_ID, Personas::ids());
        $this->assertSame('Sample Studio · team', $this->state('anna')['studio']['title']);

        $this->act('message', 'anna', ['text' => '/start']);

        $this->assertSame([], $this->studioMessages());
        $this->assertCount(2, $this->state('anna')['chat']);
        $this->assertSame([], $this->state('maria')['chat']);
    }

    public function test_try_annas_time_waits_for_annas_booking(): void
    {
        $this->assertNull($this->state('alex')['annas_time']);

        $this->postJson('/simulator/try-annas-time', ['persona' => 'alex'])
            ->assertStatus(422)
            ->assertJson(['message' => 'Anna has no upcoming booking. As Anna, book a time first.']);
        $this->postJson('/simulator/try-annas-time', ['persona' => 'anna'])->assertStatus(422);
    }

    public function test_only_buttons_a_message_shows_can_be_tapped(): void
    {
        $this->act('message', 'anna', ['text' => '/start']);
        $message = $this->lastBotMessage('anna');

        $this->postJson('/simulator/press', ['persona' => 'anna', 'message_id' => $message['message_id'], 'data' => 'xy:1'])
            ->assertStatus(422)
            ->assertJson(['message' => 'This button is no longer there.']);
        // Someone else's message.
        $this->postJson('/simulator/press', ['persona' => 'alex', 'message_id' => $message['message_id'], 'data' => 'b'])
            ->assertStatus(422)
            ->assertJson(['message' => 'This message is gone.']);
        $this->postJson('/simulator/press', ['persona' => 'nobody', 'message_id' => $message['message_id'], 'data' => 'b'])
            ->assertStatus(422);
    }

    public function test_a_reminder_only_for_your_own_upcoming_booking(): void
    {
        $someone = Booking::query()->upcoming()->firstOrFail();

        $this->postJson('/simulator/remind', ['persona' => 'anna', 'booking_id' => $someone->id])
            ->assertStatus(422)
            ->assertJson(['message' => 'This booking is not upcoming any more.']);
    }

    public function test_reset_clears_the_three_people_and_the_studio_chat_only(): void
    {
        $seeded = Booking::query()->count();
        $clients = Client::query()->count();

        $this->act('message', 'anna', ['text' => '/start']);
        $this->tap('anna', '/^Book$/');
        $this->tap('anna', '/^Haircut ·/');
        $this->tap('anna', '/^Any specialist$/');
        $this->tap('anna', '/^\w{3}, \w{3} \d+$/');
        $this->tap('anna', '/^\d\d:\d\d$/');
        $this->tap('anna', '/^Confirm$/');
        $this->act('try-annas-time', 'maria');
        $this->assertSame($seeded + 1, Booking::query()->count());

        $this->postJson('/simulator/reset')->assertOk();

        $this->assertSame($seeded, Booking::query()->count());
        $this->assertSame($clients, Client::query()->count());
        $state = $this->state('anna');
        $this->assertSame([], $state['chat']);
        $this->assertNull($state['toast']);
        $this->assertSame([], $state['studio']['messages']);
        $this->assertSame([false, false, false, false, false], $state['steps']);
        $this->assertSame([], $this->state('maria')['chat']);
    }
}
