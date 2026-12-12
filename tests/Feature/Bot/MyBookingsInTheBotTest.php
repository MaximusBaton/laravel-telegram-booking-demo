<?php

namespace Tests\Feature\Bot;

use App\Booking\Reminders;
use App\Enums\BookingStatus;
use App\Enums\EventType;
use App\Models\Booking;
use App\Models\Client;
use App\Models\EventLog;
use App\Models\Service;
use App\Models\Specialist;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BotCalls;
use Tests\Support\BotChat;
use Tests\Support\Studio;
use Tests\Support\TelegramUpdates;
use Tests\TestCase;

class MyBookingsInTheBotTest extends TestCase
{
    use BotCalls;
    use BotChat;
    use RefreshDatabase;
    use Studio;
    use TelegramUpdates;

    private const ANNA = 5100000001;

    private const STUDIO_CHAT = -1001000000001;

    private Service $haircut;

    private Specialist $daniel;

    private Client $anna;

    private Booking $booking;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpStudio();
        $this->setRules(['notification_chat_id' => self::STUDIO_CHAT]);
        $this->haircut = Service::factory()->create(['name' => 'Haircut', 'duration_minutes' => 30, 'buffer_minutes' => 0, 'price_cents' => 3000]);
        $this->daniel = $this->specialist('Daniel', [$this->haircut]);
        $this->anna = $this->client('Anna', self::ANNA);
        $this->booking = $this->existingBooking($this->daniel, $this->haircut, '2027-01-12 10:00', $this->anna);
    }

    public function test_my_bookings_lists_upcoming_bookings_only(): void
    {
        $this->existingBooking($this->daniel, $this->haircut, '2027-01-13 10:00', $this->anna, BookingStatus::Cancelled);
        $this->existingBooking($this->daniel, $this->haircut, '2027-01-14 10:00');

        $this->sendText(self::ANNA, '/bookings');

        $screen = $this->screen(self::ANNA);
        $this->assertStringContainsString("<b>Your upcoming booking</b>\n\n<b>Haircut</b> with Daniel\nTue, Jan 12, 10:00 (Berlin time)", $screen['text']);
        $this->assertStringNotContainsString('Jan 13', $screen['text']);
        $this->assertStringNotContainsString('Jan 14', $screen['text']);
        // One booking: no numbers on the buttons.
        $this->assertSame(['Reschedule', 'Cancel', 'Book'], array_keys($screen['buttons']));
    }

    public function test_several_bookings_get_numbered_buttons(): void
    {
        $later = $this->existingBooking($this->daniel, $this->haircut, '2027-01-14 10:00', $this->anna);

        $this->sendText(self::ANNA, '/bookings');

        $screen = $this->screen(self::ANNA);
        $this->assertStringContainsString("1. <b>Haircut</b> with Daniel\nTue, Jan 12, 10:00 (Berlin time)\n\n2. <b>Haircut</b> with Daniel\nThu, Jan 14, 10:00 (Berlin time)", $screen['text']);
        $this->assertSame(['Move #1', 'Cancel #1', 'Move #2', 'Cancel #2', 'Book'], array_keys($screen['buttons']));
        $this->assertSame("r:{$later->id}", $screen['buttons']['Move #2']);
    }

    public function test_a_client_reschedules_with_the_same_specialist_and_service(): void
    {
        $this->sendText(self::ANNA, '/bookings');
        $this->press(self::ANNA, 'Reschedule');
        $this->press(self::ANNA, 'Tue, Jan 12');
        // Its own time is not offered.
        $this->assertArrayNotHasKey('10:00', $this->screen(self::ANNA)['buttons']);
        $this->press(self::ANNA, '10:30');
        $this->assertStringContainsString("From: Tue, Jan 12, 10:00 (Berlin time)\nTo: <b>Tue, Jan 12, 10:30 (Berlin time)</b>", $this->screen(self::ANNA)['text']);
        $this->press(self::ANNA, 'Move it');

        $this->booking->refresh();
        $this->assertTrue($this->booking->starts_at->equalTo($this->local('2027-01-12 10:30')));
        $this->assertSame($this->daniel->id, $this->booking->specialist_id);
        $this->assertSame(1, Booking::query()->count());
        $this->assertStringContainsString('<b>Moved.</b>', $this->screen(self::ANNA)['text']);

        $studio = $this->messagesTo(self::STUDIO_CHAT);
        $this->assertCount(1, $studio);
        $this->assertStringContainsString("From: Tue, Jan 12, 10:00 (Berlin time)\nTo: Tue, Jan 12, 10:30 (Berlin time)", $studio[0]);
    }

    public function test_b03_moving_twice_tells_the_studio_once(): void
    {
        $this->sendText(self::ANNA, '/bookings');
        $this->press(self::ANNA, 'Reschedule');
        $this->press(self::ANNA, 'Tue, Jan 12');
        $this->press(self::ANNA, '11:00');
        $screen = $this->screen(self::ANNA);

        $this->pressData(self::ANNA, $screen['message_id'], $screen['buttons']['Move it']);
        $this->pressData(self::ANNA, $screen['message_id'], $screen['buttons']['Move it']);

        $this->assertTrue($this->booking->refresh()->starts_at->equalTo($this->local('2027-01-12 11:00')));
        $this->assertCount(1, $this->messagesTo(self::STUDIO_CHAT));
    }

    public function test_b07_a_new_time_taken_meanwhile_keeps_the_old_one(): void
    {
        $this->sendText(self::ANNA, '/bookings');
        $this->press(self::ANNA, 'Reschedule');
        $this->press(self::ANNA, 'Tue, Jan 12');
        $this->press(self::ANNA, '11:00');
        $this->existingBooking($this->daniel, $this->haircut, '2027-01-12 11:00');

        $this->press(self::ANNA, 'Move it');

        $this->assertTrue($this->booking->refresh()->starts_at->equalTo($this->local('2027-01-12 10:00')));
        $screen = $this->screen(self::ANNA);
        $this->assertStringContainsString('Tue, Jan 12, 11:00 (Berlin time) has just been taken', $screen['text']);
        $this->assertStringContainsString('Your booking stays at Tue, Jan 12, 10:00 (Berlin time).', $screen['text']);
        $this->assertSame([], $this->messagesTo(self::STUDIO_CHAT));
    }

    public function test_a_client_cancels_after_confirming(): void
    {
        $this->sendText(self::ANNA, '/bookings');
        $this->press(self::ANNA, 'Cancel');
        $this->assertStringContainsString('Cancel this booking?', $this->screen(self::ANNA)['text']);

        $this->press(self::ANNA, 'Keep it');
        $this->assertSame(BookingStatus::Confirmed, $this->booking->refresh()->status);

        $this->press(self::ANNA, 'Cancel');
        $confirm = $this->screen(self::ANNA);
        $this->press(self::ANNA, 'Yes, cancel');
        // Pressed again on the same message.
        $this->pressData(self::ANNA, $confirm['message_id'], $confirm['buttons']['Yes, cancel']);

        $this->assertSame(BookingStatus::Cancelled, $this->booking->refresh()->status);
        $this->assertStringContainsString('Your booking is cancelled', $this->screen(self::ANNA)['text']);
        $studio = $this->messagesTo(self::STUDIO_CHAT);
        $this->assertCount(1, $studio);
        $this->assertStringContainsString('Cancelled by the client', $studio[0]);
    }

    public function test_b13_too_close_to_the_start_to_change_in_the_bot(): void
    {
        // 07:30 on the day: the visit at 10:00 is two and a half hours away, the deadline is three.
        $this->travelTo($this->local('2027-01-12 07:30'));

        $this->sendText(self::ANNA, '/bookings');
        $message = $this->screen(self::ANNA)['message_id'];

        foreach (["r:{$this->booking->id}", "x:{$this->booking->id}", "xy:{$this->booking->id}", "rc:{$this->booking->id}:".$this->local('2027-01-12 11:00')->getTimestamp()] as $data) {
            $this->pressData(self::ANNA, $message, $data);
            $this->assertStringContainsString("can't be changed here", $this->screen(self::ANNA)['text'], $data);
            $this->assertStringContainsString('1 Example Street, Berlin', $this->screen(self::ANNA)['text']);
        }

        $this->booking->refresh();
        $this->assertSame(BookingStatus::Confirmed, $this->booking->status);
        $this->assertTrue($this->booking->starts_at->equalTo($this->local('2027-01-12 10:00')));
        $this->assertSame([], $this->messagesTo(self::STUDIO_CHAT));
    }

    public function test_b04_another_clients_booking_cannot_be_touched(): void
    {
        $maria = $this->client('Maria', 5100000003);
        $hers = $this->existingBooking($this->daniel, $this->haircut, '2027-01-13 10:00', $maria);

        $this->sendText(self::ANNA, '/bookings');
        $message = $this->screen(self::ANNA)['message_id'];
        $eleven = $this->local('2027-01-13 11:00')->getTimestamp();

        foreach (["x:{$hers->id}", "xy:{$hers->id}", "r:{$hers->id}", "rd:{$hers->id}:20270113", "rc:{$hers->id}:{$eleven}", "ok:{$hers->id}"] as $data) {
            $this->pressData(self::ANNA, $message, $data);
            $this->assertSame('That booking is not in your list.', $this->lastToast(), $data);
            $this->assertStringNotContainsString('Maria', $this->screen(self::ANNA)['text']);
        }

        $hers->refresh();
        $this->assertSame(BookingStatus::Confirmed, $hers->status);
        $this->assertTrue($hers->starts_at->equalTo($this->local('2027-01-13 10:00')));
        $this->assertNull($hers->client_confirmed_at);
    }

    public function test_ill_be_there_in_the_reminder_is_recorded_once(): void
    {
        app(Reminders::class)->sendNow($this->booking);
        $this->assertSame(["I'll be there", 'Cancel'], $this->lastButtonsTo(self::ANNA));

        $reminder = $this->screen(self::ANNA);
        $this->press(self::ANNA, "I'll be there");
        $this->pressData(self::ANNA, $reminder['message_id'], $reminder['buttons']["I'll be there"]);

        $this->assertNotNull($this->booking->refresh()->client_confirmed_at);
        $this->assertSame(1, EventLog::query()->where('type', EventType::ClientConfirmed)->count());
        $screen = $this->screen(self::ANNA);
        $this->assertStringContainsString('Thanks! See you then.', $screen['text']);
        $this->assertSame(['Cancel'], array_keys($screen['buttons']));
    }

    public function test_the_cancel_button_in_the_reminder_asks_first(): void
    {
        app(Reminders::class)->sendNow($this->booking);

        $this->press(self::ANNA, 'Cancel');
        $this->assertStringContainsString('Cancel this booking?', $this->screen(self::ANNA)['text']);
        $this->press(self::ANNA, 'Yes, cancel');

        $this->assertSame(BookingStatus::Cancelled, $this->booking->refresh()->status);
    }

    public function test_buttons_of_a_cancelled_booking_no_longer_change_it(): void
    {
        $this->booking->update(['status' => BookingStatus::Cancelled]);
        $this->sendText(self::ANNA, '/start');
        $message = $this->screen(self::ANNA)['message_id'];

        $this->pressData(self::ANNA, $message, "r:{$this->booking->id}");
        $this->assertSame('This booking can no longer be changed.', $this->lastToast());

        $this->pressData(self::ANNA, $message, "ok:{$this->booking->id}");
        $this->assertSame('This booking is no longer active.', $this->lastToast());
        $this->assertNull($this->booking->refresh()->client_confirmed_at);
    }
}
