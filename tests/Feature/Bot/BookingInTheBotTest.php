<?php

namespace Tests\Feature\Bot;

use App\Enums\BookingStatus;
use App\Models\Booking;
use App\Models\Client;
use App\Models\FakeBotCall;
use App\Models\Service;
use App\Models\Specialist;
use App\Telegram\BotApi;
use App\Telegram\Exceptions\TelegramUnavailableException;
use App\Telegram\UpdateHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BotCalls;
use Tests\Support\BotChat;
use Tests\Support\FlakyBotApi;
use Tests\Support\Studio;
use Tests\Support\TelegramUpdates;
use Tests\TestCase;

class BookingInTheBotTest extends TestCase
{
    use BotCalls;
    use BotChat;
    use RefreshDatabase;
    use Studio;
    use TelegramUpdates;

    private const ANNA = 5100000001;

    private const ALEX = 5100000002;

    private const STUDIO_CHAT = -1001000000001;

    private Service $haircut;

    private Specialist $daniel;

    private Specialist $emma;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpStudio();
        $this->setRules(['notification_chat_id' => self::STUDIO_CHAT]);
        $this->haircut = Service::factory()->create(['name' => 'Haircut', 'duration_minutes' => 30, 'buffer_minutes' => 0, 'price_cents' => 3000, 'sort_order' => 1]);
        $this->daniel = $this->specialist('Daniel', [$this->haircut], sortOrder: 1);
        $this->emma = $this->specialist('Emma', [$this->haircut], sortOrder: 2);
    }

    /**
     * From /start to the time screen for Tuesday with Daniel.
     */
    private function openTuesdayWithDaniel(int $userId = self::ANNA, string $name = 'Anna'): void
    {
        $this->sendText($userId, '/start', $name);
        $this->press($userId, 'Book', $name);
        $this->press($userId, 'Haircut · 30 min · €30', $name);
        $this->press($userId, 'Daniel', $name);
        $this->press($userId, 'Tue, Jan 12', $name);
    }

    public function test_a_client_books_in_six_presses_in_one_message(): void
    {
        $this->sendText(self::ANNA, '/start');
        $this->assertStringContainsString('Book a visit', $this->screen(self::ANNA)['text']);

        $this->press(self::ANNA, 'Book');
        $this->press(self::ANNA, 'Haircut · 30 min · €30');
        $this->press(self::ANNA, 'Daniel');
        $this->press(self::ANNA, 'Tue, Jan 12');
        $this->press(self::ANNA, '10:00');
        $this->assertStringContainsString('When: Tue, Jan 12, 10:00 (Berlin time)', $this->screen(self::ANNA)['text']);
        $this->press(self::ANNA, 'Confirm');

        $booking = Booking::query()->sole();
        $this->assertSame($this->daniel->id, $booking->specialist_id);
        $this->assertTrue($booking->starts_at->equalTo($this->local('2027-01-12 10:00')));
        $this->assertSame(self::ANNA, $booking->client->telegram_id);
        $this->assertSame('Anna', $booking->client->name);

        $screen = $this->screen(self::ANNA);
        $this->assertStringContainsString("You're booked!", $screen['text']);
        $this->assertStringContainsString('Tue, Jan 12, 10:00 (Berlin time)', $screen['text']);
        $this->assertSame('Booked!', $this->lastToast());
        // Every step edited the message /start sent.
        $this->assertCount(1, $this->messagesTo(self::ANNA));
        $this->assertSame('tg:'.self::ANNA.":{$screen['message_id']}", $booking->request_key);

        $studio = $this->messagesTo(self::STUDIO_CHAT);
        $this->assertCount(1, $studio);
        $this->assertStringContainsString('Anna', $studio[0]);
        $this->assertStringContainsString('Tue, Jan 12, 10:00 (Berlin time)', $studio[0]);
    }

    public function test_any_specialist_books_whoever_is_free(): void
    {
        $this->existingBooking($this->daniel, $this->haircut, '2027-01-12 10:00');

        $this->sendText(self::ANNA, '/start');
        $this->press(self::ANNA, 'Book');
        $this->press(self::ANNA, 'Haircut · 30 min · €30');
        $this->press(self::ANNA, 'Any specialist');
        $this->press(self::ANNA, 'Tue, Jan 12');
        $this->press(self::ANNA, '10:00');
        $this->press(self::ANNA, 'Confirm');

        $anna = Client::query()->where('telegram_id', self::ANNA)->sole();
        $booking = Booking::query()->where('client_id', $anna->id)->sole();
        $this->assertSame($this->emma->id, $booking->specialist_id);
        $this->assertStringContainsString('Emma', $this->screen(self::ANNA)['text']);
    }

    public function test_b02_a_time_taken_meanwhile_is_refused_with_the_nearest_free_one(): void
    {
        $this->openTuesdayWithDaniel();
        // Someone else takes 10:00 while Anna looks at the list.
        $this->existingBooking($this->daniel, $this->haircut, '2027-01-12 10:00');

        $this->press(self::ANNA, '10:00');

        $screen = $this->screen(self::ANNA);
        $this->assertStringContainsString('Tue, Jan 12, 10:00 (Berlin time) has just been taken', $screen['text']);
        $this->assertStringContainsString('The nearest free time is <b>Tue, Jan 12, 10:30 (Berlin time)</b>', $screen['text']);
        $this->assertArrayHasKey('Take Tue, Jan 12, 10:30', $screen['buttons']);

        $this->press(self::ANNA, 'Take Tue, Jan 12, 10:30');
        $this->press(self::ANNA, 'Confirm');

        $anna = Client::query()->where('telegram_id', self::ANNA)->sole();
        $this->assertTrue(Booking::query()->where('client_id', $anna->id)->sole()->starts_at->equalTo($this->local('2027-01-12 10:30')));
    }

    public function test_b02_confirming_a_time_taken_meanwhile_books_nothing(): void
    {
        $this->openTuesdayWithDaniel();
        $this->press(self::ANNA, '10:00');
        $this->existingBooking($this->daniel, $this->haircut, '2027-01-12 10:00');

        $this->press(self::ANNA, 'Confirm');

        $this->assertSame(1, Booking::query()->count());
        $this->assertStringContainsString('has just been taken', $this->screen(self::ANNA)['text']);
        $this->assertSame('Sorry, this time is no longer free.', $this->lastToast());
        $this->assertSame([], $this->messagesTo(self::STUDIO_CHAT));
    }

    public function test_b02_a_time_button_from_an_old_message_in_another_chat_is_refused(): void
    {
        // Anna books Tuesday 10:00 with Daniel.
        $this->openTuesdayWithDaniel();
        $this->press(self::ANNA, '10:00');
        $data = $this->screen(self::ANNA)['buttons']['Confirm'];
        $this->press(self::ANNA, 'Confirm');

        // Alex presses the same time from a message the bot can no longer edit.
        $this->pressData(self::ALEX, 424242, 't'.substr($data, 1), 'Alex');

        $screen = $this->screen(self::ALEX);
        $this->assertStringContainsString('has just been taken', $screen['text']);
        $this->assertStringContainsString('The nearest free time is', $screen['text']);
        // Nothing to edit: the answer came as a new message.
        $this->assertCount(1, $this->messagesTo(self::ALEX));
        $this->assertSame(1, Booking::query()->count());
    }

    public function test_b03_confirming_twice_makes_one_booking_and_one_studio_message(): void
    {
        $this->openTuesdayWithDaniel();
        $this->press(self::ANNA, '10:00');
        $screen = $this->screen(self::ANNA);

        $this->pressData(self::ANNA, $screen['message_id'], $screen['buttons']['Confirm']);
        $this->pressData(self::ANNA, $screen['message_id'], $screen['buttons']['Confirm']);

        $this->assertSame(1, Booking::query()->count());
        $this->assertCount(1, $this->messagesTo(self::STUDIO_CHAT));
        $this->assertSame('This booking is already confirmed.', $this->lastToast());
        $this->assertStringContainsString("You're booked!", $this->screen(self::ANNA)['text']);
    }

    public function test_b03_old_buttons_of_a_confirmed_message_do_not_book_again(): void
    {
        $this->openTuesdayWithDaniel();
        $times = $this->screen(self::ANNA);
        $this->press(self::ANNA, '10:00');
        $this->press(self::ANNA, 'Confirm');

        // Buttons of earlier steps of the same message, as a slow client may still show them.
        $later = $times['buttons']['11:00'];
        $this->pressData(self::ANNA, $times['message_id'], $later);
        $this->pressData(self::ANNA, $times['message_id'], 'c'.substr($later, 1));

        $booking = Booking::query()->sole();
        $this->assertTrue($booking->starts_at->equalTo($this->local('2027-01-12 10:00')));
        $this->assertStringContainsString("You're booked!", $this->screen(self::ANNA)['text']);
        $this->assertSame('This booking is already confirmed.', $this->lastToast());
        $this->assertCount(1, $this->messagesTo(self::STUDIO_CHAT));
    }

    public function test_book_another_starts_in_a_new_message(): void
    {
        $this->openTuesdayWithDaniel();
        $this->press(self::ANNA, '10:00');
        $this->press(self::ANNA, 'Confirm');

        $this->press(self::ANNA, 'Book another');
        $this->press(self::ANNA, 'Haircut · 30 min · €30');
        $this->press(self::ANNA, 'Daniel');
        $this->press(self::ANNA, 'Tue, Jan 12');
        $this->press(self::ANNA, '11:00');
        $this->press(self::ANNA, 'Confirm');

        $this->assertSame(2, Booking::query()->count());
        $this->assertCount(2, $this->messagesTo(self::ANNA));
        $this->assertCount(2, $this->messagesTo(self::STUDIO_CHAT));
    }

    public function test_the_limit_of_upcoming_bookings_is_explained(): void
    {
        $this->setRules(['max_future_bookings' => 1]);
        $this->sendText(self::ANNA, '/start');
        $anna = Client::query()->where('telegram_id', self::ANNA)->sole();
        $this->existingBooking($this->emma, $this->haircut, '2027-01-13 10:00', $anna);

        $this->press(self::ANNA, 'Book');
        $this->press(self::ANNA, 'Haircut · 30 min · €30');
        $this->press(self::ANNA, 'Daniel');
        $this->press(self::ANNA, 'Tue, Jan 12');
        $this->press(self::ANNA, '10:00');
        $this->press(self::ANNA, 'Confirm');

        $this->assertSame(1, Booking::query()->count());
        $this->assertStringContainsString('You already have 1 upcoming bookings', $this->screen(self::ANNA)['text']);
    }

    public function test_a_time_now_too_soon_shows_the_fresh_list_of_that_day(): void
    {
        $this->sendText(self::ANNA, '/start');
        $this->press(self::ANNA, 'Book');
        $this->press(self::ANNA, 'Haircut · 30 min · €30');
        $this->press(self::ANNA, 'Daniel');
        $this->press(self::ANNA, 'Mon, Jan 11');
        $this->assertArrayHasKey('10:00', $this->screen(self::ANNA)['buttons']);

        // Anna comes back an hour later: 10:00 is now less than 2 hours away.
        $this->travel(60)->minutes();
        $this->press(self::ANNA, '10:00');

        $screen = $this->screen(self::ANNA);
        $this->assertStringContainsString('That time is no longer available. Here are the free times:', $screen['text']);
        $this->assertArrayNotHasKey('10:00', $screen['buttons']);
        $this->assertArrayHasKey('11:00', $screen['buttons']);
    }

    public function test_no_free_time_with_a_specialist_offers_other_choices(): void
    {
        $this->specialist('Martin', [$this->haircut], [], sortOrder: 3);

        $this->sendText(self::ANNA, '/start');
        $this->press(self::ANNA, 'Book');
        $this->press(self::ANNA, 'Haircut · 30 min · €30');
        $this->press(self::ANNA, 'Martin');

        $screen = $this->screen(self::ANNA);
        $this->assertStringContainsString('Martin has no free time for <b>Haircut</b> in the next 30 days.', $screen['text']);
        $this->assertSame(['Any specialist', 'Another specialist', 'Another service'], array_keys($screen['buttons']));
        $this->assertSame("p:{$this->haircut->id}:0", $screen['buttons']['Any specialist']);
    }

    public function test_a_day_with_no_free_time_left_says_so(): void
    {
        $this->openTuesdayWithDaniel();
        $times = $this->screen(self::ANNA);

        foreach (['09:00', '09:30', '10:00', '10:30', '11:00', '11:30', '12:00', '12:30', '14:00', '14:30', '15:00', '15:30', '16:00', '16:30', '17:00', '17:30'] as $time) {
            $this->existingBooking($this->daniel, $this->haircut, "2027-01-12 {$time}");
        }

        $this->press(self::ANNA, '‹ Other days');
        $this->assertArrayNotHasKey('Tue, Jan 12', $this->screen(self::ANNA)['buttons']);

        // The old button for that day.
        $this->pressData(self::ANNA, $times['message_id'], "d:{$this->haircut->id}:{$this->daniel->id}:20270112");

        $screen = $this->screen(self::ANNA);
        $this->assertStringContainsString('No free time left on <b>Tue, Jan 12</b>.', $screen['text']);
        $this->assertSame(['Other days', 'Another specialist'], array_keys($screen['buttons']));
    }

    public function test_a_long_day_shows_at_most_twenty_times_a_page(): void
    {
        // 8:00 to 20:00: 24 half-hour times.
        $this->specialist('Olivia', [$this->haircut], [2 => [['08:00', '20:00']]], sortOrder: 3);

        $this->sendText(self::ANNA, '/start');
        $this->press(self::ANNA, 'Book');
        $this->press(self::ANNA, 'Haircut · 30 min · €30');
        $this->press(self::ANNA, 'Olivia');
        $this->press(self::ANNA, 'Tue, Jan 12');

        $times = fn () => array_values(array_filter(array_keys($this->screen(self::ANNA)['buttons']), fn (string $label) => preg_match('/^\d\d:\d\d$/', $label) === 1));
        $this->assertCount(20, $times());
        $this->assertSame('08:00', $times()[0]);
        $this->assertSame('17:30', $times()[19]);
        $this->assertArrayNotHasKey('‹ Earlier times', $this->screen(self::ANNA)['buttons']);

        $this->press(self::ANNA, 'Later times ›');
        $this->assertSame(['18:00', '18:30', '19:00', '19:30'], $times());
        $this->assertArrayNotHasKey('Later times ›', $this->screen(self::ANNA)['buttons']);

        $this->press(self::ANNA, '‹ Earlier times');
        $this->assertCount(20, $times());
    }

    public function test_b04_forged_buttons_change_nothing(): void
    {
        $inactive = Service::factory()->create(['name' => 'Old service', 'is_active' => false]);
        $retired = $this->specialist('Retired', [$this->haircut]);
        $retired->update(['is_active' => false]);
        $nailsOnly = Service::factory()->create(['name' => 'Manicure', 'duration_minutes' => 45]);
        $martin = $this->specialist('Martin', [$nailsOnly]);
        $tuesday = $this->local('2027-01-12 10:00')->getTimestamp();

        $this->sendText(self::ANNA, '/start');
        $message = $this->screen(self::ANNA)['message_id'];

        $this->pressData(self::ANNA, $message, "c:{$inactive->id}:0:{$tuesday}");
        $this->assertSame('That service is no longer offered.', $this->lastToast());

        $this->pressData(self::ANNA, $message, "c:{$this->haircut->id}:{$retired->id}:{$tuesday}");
        $this->assertSame('That specialist is not available. Please choose again.', $this->lastToast());

        // Martin does not do haircuts.
        $this->pressData(self::ANNA, $message, "c:{$this->haircut->id}:{$martin->id}:{$tuesday}");
        $this->assertSame('That specialist is not available. Please choose again.', $this->lastToast());

        // Off the grid, and not numbers at all.
        $this->pressData(self::ANNA, $message, "c:{$this->haircut->id}:{$this->daniel->id}:".($tuesday + 600));
        $this->assertSame('That time is no longer available.', $this->lastToast());

        foreach (["c:{$this->haircut->id}:{$this->daniel->id}:abc", 'c:1', "d:{$this->haircut->id}:0:20271399", 'zz', '', "c:{$this->haircut->id}:-1:{$tuesday}"] as $data) {
            $this->pressData(self::ANNA, $message, $data);
            $this->assertSame('This button no longer works.', $this->lastToast(), $data);
        }

        $this->assertSame(0, Booking::query()->count());
    }

    public function test_callback_data_fits_in_64_bytes_with_big_ids(): void
    {
        $service = Service::factory()->create(['id' => 2_000_000_000, 'name' => 'Haircut XL', 'duration_minutes' => 30, 'price_cents' => 3000]);
        $specialist = Specialist::factory()->create(['id' => 2_000_000_000, 'name' => 'Zoe']);
        $specialist->services()->attach($service->id);
        $specialist->workingHours()->create(['weekday' => 2, 'starts_at' => '09:00', 'ends_at' => '18:00']);

        $this->sendText(self::ANNA, '/start');
        $this->press(self::ANNA, 'Book');
        $this->press(self::ANNA, 'Haircut XL · 30 min · €30');
        $this->press(self::ANNA, 'Zoe');
        $this->press(self::ANNA, 'Tue, Jan 12');
        $this->press(self::ANNA, '10:00');
        $this->press(self::ANNA, 'Confirm');

        $this->assertSame($specialist->id, Booking::query()->sole()->specialist_id);

        foreach (FakeBotCall::query()->whereIn('method', ['sendMessage', 'editMessageText'])->get() as $call) {
            foreach ($call->params['reply_markup']['inline_keyboard'] ?? [] as $row) {
                foreach ($row as $button) {
                    $this->assertLessThanOrEqual(64, strlen($button['callback_data']));
                }
            }
        }
    }

    public function test_b15_names_from_users_and_the_studio_are_escaped(): void
    {
        $this->haircut->update(['name' => 'Cut <i>&</i> style']);
        $this->daniel->update(['name' => 'Dan <b>']);

        $this->sendText(self::ANNA, '/start', '<a href="x">Anna</a> & Co');
        $this->press(self::ANNA, 'Book', '<a href="x">Anna</a> & Co');
        $this->press(self::ANNA, 'Cut <i>&</i> style · 30 min · €30', '<a href="x">Anna</a> & Co');
        $this->press(self::ANNA, 'Dan <b>', '<a href="x">Anna</a> & Co');
        $this->press(self::ANNA, 'Tue, Jan 12', '<a href="x">Anna</a> & Co');
        $this->press(self::ANNA, '10:00', '<a href="x">Anna</a> & Co');
        $this->press(self::ANNA, 'Confirm', '<a href="x">Anna</a> & Co');

        $confirmed = $this->screen(self::ANNA)['text'];
        $this->assertStringContainsString('Cut &lt;i&gt;&amp;&lt;/i&gt; style', $confirmed);
        $this->assertStringContainsString('Dan &lt;b&gt;', $confirmed);
        $this->assertStringNotContainsString('<i>', $confirmed);

        $studio = $this->messagesTo(self::STUDIO_CHAT)[0];
        $this->assertStringContainsString('&lt;a href=&quot;x&quot;&gt;Anna&lt;/a&gt; &amp; Co', $studio);
        $this->assertStringNotContainsString('<a ', $studio);
    }

    public function test_b16_telegram_failing_after_the_booking_does_not_lose_or_repeat_it(): void
    {
        $this->openTuesdayWithDaniel();
        $this->press(self::ANNA, '10:00');
        $screen = $this->screen(self::ANNA);
        $update = $this->callbackQuery(9000, self::ANNA, $screen['message_id'], $screen['buttons']['Confirm']);

        // Telegram is down at the moment the confirmation is shown.
        $telegram = new FlakyBotApi;
        $this->app->instance(BotApi::class, $telegram);

        try {
            app(UpdateHandler::class)->handle($update);
            $this->fail('The failure should reach the queue so the update is tried again.');
        } catch (TelegramUnavailableException) {
            // The job is released and tried again.
        }

        $this->assertSame(BookingStatus::Confirmed, Booking::query()->sole()->status);
        $this->assertCount(1, $this->messagesTo(self::STUDIO_CHAT));

        // Telegram is back; the queue tries the same update again.
        $telegram->editsFail = false;
        app(UpdateHandler::class)->handle($update);

        $this->assertSame(1, Booking::query()->count());
        $this->assertCount(1, $this->messagesTo(self::STUDIO_CHAT));
        $this->assertStringContainsString("You're booked!", $this->screen(self::ANNA)['text']);
    }

    public function test_a_deleted_message_is_replaced_by_a_new_one(): void
    {
        $this->sendText(self::ANNA, '/start');

        $this->pressData(self::ANNA, 987654, 'b');

        $this->assertCount(2, $this->messagesTo(self::ANNA));
        $this->assertStringContainsString('What would you like to book?', $this->screen(self::ANNA)['text']);
    }

    public function test_text_and_commands(): void
    {
        $this->sendText(self::ANNA, 'hello');
        $this->assertStringContainsString('Please use the buttons below', $this->screen(self::ANNA)['text']);

        $this->sendText(self::ANNA, '/bookings');
        $this->assertSame('You have no upcoming bookings.', $this->screen(self::ANNA)['text']);

        $this->sendText(self::ANNA, '/start@demo_studio_booking_bot');
        $this->assertStringContainsString('Book a visit', $this->screen(self::ANNA)['text']);
        $this->assertCount(3, $this->messagesTo(self::ANNA));
    }

    public function test_group_chats_are_ignored(): void
    {
        $update = $this->privateMessage(1, self::ANNA, '/start');
        $update['message']['chat'] = ['id' => self::STUDIO_CHAT, 'type' => 'supergroup', 'title' => 'Studio'];

        app(UpdateHandler::class)->handle($update);

        $this->assertDatabaseCount('fake_bot_calls', 0);
        $this->assertDatabaseCount('clients', 0);
    }
}
