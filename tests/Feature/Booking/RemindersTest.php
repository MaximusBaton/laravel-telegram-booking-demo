<?php

namespace Tests\Feature\Booking;

use App\Booking\Bookings;
use App\Booking\Reminders;
use App\Enums\Attention;
use App\Enums\BookingSource;
use App\Enums\EventType;
use App\Enums\ReminderKind;
use App\Enums\ReminderStatus;
use App\Jobs\SendReminder;
use App\Models\Booking;
use App\Models\BookingReminder;
use App\Models\Client;
use App\Models\EventLog;
use App\Models\Service;
use App\Models\Specialist;
use App\Telegram\BotApi;
use App\Telegram\HttpBotApi;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\BotCalls;
use Tests\Support\Studio;
use Tests\TestCase;

class RemindersTest extends TestCase
{
    use BotCalls;
    use RefreshDatabase;
    use Studio;

    private const ANNA = 5100000001;

    private Bookings $bookings;

    private Reminders $reminders;

    private Service $haircut;

    private Specialist $daniel;

    private Client $anna;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpStudio();
        $this->bookings = app(Bookings::class);
        $this->reminders = app(Reminders::class);
        $this->haircut = $this->service();
        $this->daniel = $this->specialist('Daniel', [$this->haircut]);
        $this->anna = $this->client('Anna', self::ANNA);
    }

    private function book(string $localStart): Booking
    {
        return $this->bookings->book($this->anna, $this->haircut, $this->daniel, $this->local($localStart), BookingSource::Bot);
    }

    /**
     * Moves the clock and runs what the scheduler runs every minute.
     */
    private function runSchedulerAt(string $localTime): void
    {
        $this->travelTo($this->local($localTime));
        $this->reminders->dispatchDue();
    }

    /**
     * @return list<string> "kind:booking time in UTC:status"
     */
    private function statuses(Booking $booking): array
    {
        return array_values(BookingReminder::query()->where('booking_id', $booking->id)->orderBy('id')->get()
            ->map(fn (BookingReminder $reminder) => $reminder->kind->value.':'.$reminder->for_starts_at->format('H:i').':'.$reminder->status->value)
            ->all());
    }

    public function test_a_booking_gets_two_reminders_a_day_and_two_hours_before(): void
    {
        $booking = $this->book('2027-01-13 10:00');

        $due = BookingReminder::query()->orderBy('id')->get()->map(fn (BookingReminder $reminder) => $reminder->due_at->setTimezone('Europe/Berlin')->format('Y-m-d H:i'))->all();
        $this->assertSame(['2027-01-12 10:00', '2027-01-13 08:00'], $due);

        $this->runSchedulerAt('2027-01-12 09:59');
        $this->assertSame([], $this->messagesTo(self::ANNA));

        $this->runSchedulerAt('2027-01-12 10:00');
        $messages = $this->messagesTo(self::ANNA);
        $this->assertCount(1, $messages);
        $this->assertStringContainsString('Wed, Jan 13, 10:00 (Berlin time)', $messages[0]);
        $this->assertStringContainsString('1 Example Street, Berlin', $messages[0]);
        $this->assertSame(["I'll be there", 'Cancel'], $this->lastButtonsTo(self::ANNA));

        $this->runSchedulerAt('2027-01-13 08:00');
        $this->assertCount(2, $this->messagesTo(self::ANNA));
        $this->assertStringContainsString('in about two hours', $this->messagesTo(self::ANNA)[1]);
        // The second reminder has no buttons.
        $this->assertSame([], $this->lastButtonsTo(self::ANNA));
        $this->assertSame(['day_before:09:00:sent', 'two_hours:09:00:sent'], $this->statuses($booking));
        $this->assertSame(2, EventLog::query()->where('type', EventType::ReminderSent)->count());
    }

    public function test_b09_booked_less_than_a_day_ahead_gets_no_day_before_reminder(): void
    {
        // Now is Monday 08:00; the visit is Monday 15:00.
        $booking = $this->book('2027-01-11 15:00');

        $this->assertSame(['two_hours:14:00:pending'], $this->statuses($booking));

        $this->runSchedulerAt('2027-01-11 12:59');
        $this->assertSame([], $this->messagesTo(self::ANNA));
        $this->runSchedulerAt('2027-01-11 13:00');
        $this->assertCount(1, $this->messagesTo(self::ANNA));
    }

    public function test_b08_moved_booking_gets_reminders_for_the_new_time_only(): void
    {
        $booking = $this->book('2027-01-13 10:00');
        $this->bookings->reschedule($booking, $this->local('2027-01-14 15:00'), BookingSource::Bot);

        $this->assertSame([
            'day_before:09:00:skipped', 'two_hours:09:00:skipped',
            'day_before:14:00:pending', 'two_hours:14:00:pending',
        ], $this->statuses($booking));

        // The old reminder's time passes: nothing is sent.
        $this->runSchedulerAt('2027-01-12 10:00');
        $this->assertSame([], $this->messagesTo(self::ANNA));

        $this->runSchedulerAt('2027-01-13 15:00');
        $this->assertCount(1, $this->messagesTo(self::ANNA));
        $this->assertStringContainsString('Thu, Jan 14, 15:00 (Berlin time)', $this->messagesTo(self::ANNA)[0]);
    }

    public function test_b08_moving_back_to_the_first_time_plans_its_reminders_again(): void
    {
        $booking = $this->book('2027-01-13 10:00');
        $this->bookings->reschedule($booking, $this->local('2027-01-14 15:00'), BookingSource::Bot);
        $this->bookings->reschedule($booking, $this->local('2027-01-13 10:00'), BookingSource::Bot);

        $this->runSchedulerAt('2027-01-12 10:00');

        $this->assertCount(1, $this->messagesTo(self::ANNA));
        $this->assertStringContainsString('Wed, Jan 13, 10:00', $this->messagesTo(self::ANNA)[0]);
    }

    public function test_b08_cancelled_booking_gets_no_reminders(): void
    {
        $booking = $this->book('2027-01-13 10:00');
        $this->bookings->cancel($booking, BookingSource::Bot);

        $this->runSchedulerAt('2027-01-12 10:00');
        $this->runSchedulerAt('2027-01-13 08:00');

        $this->assertSame([], $this->messagesTo(self::ANNA));
        $this->assertSame(['day_before:09:00:skipped', 'two_hours:09:00:skipped'], $this->statuses($booking));
    }

    public function test_b08_a_reminder_already_queued_is_not_sent_after_the_booking_moved(): void
    {
        $booking = $this->book('2027-01-13 10:00');
        $this->travelTo($this->local('2027-01-12 10:00'));
        $reminder = BookingReminder::query()->where('kind', ReminderKind::DayBefore)->sole();
        $reminder->update(['status' => ReminderStatus::Queued]);
        // The move happens while the job waits in the queue.
        $booking->update(['starts_at' => $this->local('2027-01-14 15:00')]);

        SendReminder::dispatchSync($reminder->id);

        $this->assertSame([], $this->messagesTo(self::ANNA));
        $this->assertSame(ReminderStatus::Skipped, $reminder->refresh()->status);
    }

    public function test_a_day_before_reminder_is_not_sent_once_the_two_hour_one_is_due(): void
    {
        $booking = $this->book('2027-01-13 10:00');

        // The scheduler was down from Tuesday morning until Wednesday 08:30.
        $this->runSchedulerAt('2027-01-13 08:30');

        $this->assertCount(1, $this->messagesTo(self::ANNA));
        $this->assertStringContainsString('in about two hours', $this->messagesTo(self::ANNA)[0]);
        $this->assertSame(['day_before:09:00:skipped', 'two_hours:09:00:sent'], $this->statuses($booking));
    }

    public function test_a_due_reminder_is_queued_once_however_often_the_scheduler_runs(): void
    {
        $this->book('2027-01-13 10:00');

        $this->runSchedulerAt('2027-01-12 10:00');
        $this->reminders->dispatchDue();

        $this->assertCount(1, $this->messagesTo(self::ANNA));
    }

    public function test_clients_booked_by_phone_get_no_reminders(): void
    {
        $phone = Client::factory()->byPhone()->create(['name' => 'Laura']);
        $booking = $this->bookings->book($phone, $this->haircut, $this->daniel, $this->local('2027-01-13 10:00'), BookingSource::Admin);

        $this->assertSame([], $this->statuses($booking));
    }

    public function test_send_now_sends_the_first_reminder_at_once(): void
    {
        $booking = $this->book('2027-01-20 10:00');

        $this->reminders->sendNow($booking);

        $this->assertCount(1, $this->messagesTo(self::ANNA));
        $this->assertSame(["I'll be there", 'Cancel'], $this->lastButtonsTo(self::ANNA));
        $this->assertStringContainsString('Wed, Jan 20, 10:00 (Berlin time)', $this->messagesTo(self::ANNA)[0]);
    }

    public function test_b12_a_client_who_blocked_the_bot_is_marked_and_the_booking_needs_attention(): void
    {
        $booking = $this->book('2027-01-13 10:00');
        $this->app->instance(BotApi::class, new HttpBotApi('123456:TEST-TOKEN'));
        Http::fake(['*/sendMessage' => Http::response(['ok' => false, 'error_code' => 403, 'description' => 'Forbidden: bot was blocked by the user'], 403)]);

        $this->runSchedulerAt('2027-01-12 10:00');

        $this->assertSame(['day_before:09:00:undeliverable', 'two_hours:09:00:pending'], $this->statuses($booking));
        $this->assertFalse($this->anna->refresh()->can_message);
        $this->assertSame(Attention::Undeliverable, $booking->refresh()->attention);
        $event = EventLog::query()->where('type', EventType::MessageUndeliverable)->sole();
        $this->assertSame($booking->id, $event->booking_id);
        Http::assertSentCount(1);
    }

    public function test_b16_on_429_the_reminder_is_retried_after_retry_after_seconds(): void
    {
        $this->book('2027-01-13 10:00');
        $this->app->instance(BotApi::class, new HttpBotApi('123456:TEST-TOKEN'));
        config(['queue.default' => 'database']);
        Http::fake(['*/sendMessage' => Http::sequence()
            ->push(['ok' => false, 'error_code' => 429, 'description' => 'Too Many Requests: retry after 7', 'parameters' => ['retry_after' => 7]], 429)
            ->push(['ok' => true, 'result' => ['message_id' => 1, 'chat' => ['id' => self::ANNA]]]),
        ]);

        $this->runSchedulerAt('2027-01-12 10:00');
        $this->runCommand('queue:work', ['--once' => true, '--stop-when-empty' => true])->assertSuccessful();

        $job = DB::table('jobs')->sole();
        $this->assertSame(now()->addSeconds(7)->timestamp, (int) $job->available_at);
        $this->assertSame(ReminderStatus::Queued, BookingReminder::query()->where('kind', ReminderKind::DayBefore)->sole()->status);

        $this->travel(7)->seconds();
        $this->runCommand('queue:work', ['--once' => true, '--stop-when-empty' => true])->assertSuccessful();
        $this->assertSame(ReminderStatus::Sent, BookingReminder::query()->where('kind', ReminderKind::DayBefore)->sole()->status);
    }

    public function test_b16_when_telegram_keeps_failing_the_booking_stays_and_the_admin_is_told(): void
    {
        $booking = $this->book('2027-01-13 10:00');
        $this->travelTo($this->local('2027-01-12 10:00'));
        $reminder = BookingReminder::query()->where('kind', ReminderKind::DayBefore)->sole();

        (new SendReminder($reminder->id))->failed(new \RuntimeException('Telegram is down'));

        $this->assertSame(ReminderStatus::Failed, $reminder->refresh()->status);
        $this->assertSame(Attention::Undeliverable, $booking->refresh()->attention);
        $this->assertSame('confirmed', $booking->status->value);
    }

    public function test_reminders_use_the_studio_time_after_the_clocks_change(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-03-26 12:00', 'Europe/Berlin'));
        $this->book('2027-03-29 10:00');

        // 24 hours before 10:00 on Monday is 10:00 on Sunday, after the change.
        $this->runSchedulerAt('2027-03-28 10:00');

        $this->assertStringContainsString('Mon, Mar 29, 10:00 (Berlin time)', $this->messagesTo(self::ANNA)[0]);
    }
}
