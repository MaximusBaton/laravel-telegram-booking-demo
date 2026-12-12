<?php

namespace Tests\Feature\Booking;

use App\Booking\AffectedBookings;
use App\Booking\AffectedBookingsChanged;
use App\Booking\BookingRefused;
use App\Booking\Bookings;
use App\Booking\Refusal;
use App\Booking\TimeOffs;
use App\Enums\BookingSource;
use App\Enums\BookingStatus;
use App\Models\Booking;
use App\Models\Client;
use App\Models\Service;
use App\Models\Specialist;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\Studio;
use Tests\TestCase;

/**
 * Two people at the same moment, with real MySQL locks.
 *
 * How these tests work: PHPUnit runs one process, so a true race between two requests cannot be
 * staged reliably. Instead a second database connection plays the other request. It takes the
 * specialist's lock and writes its booking or time off without committing, exactly as Bookings and
 * TimeOffs do in the middle of their transactions. Then the code under test runs on the main
 * connection with a one-second lock wait:
 *
 * - it times out without having read the calendar, which shows it takes that same lock first.
 *   Reading first would see the calendar without the uncommitted row, and both would book the time;
 * - after the other side commits, it runs again and sees the other side's row: refused, or the booking
 *   appears in the list of affected bookings.
 *
 * The data must be committed for the second connection to see it, so this class truncates tables
 * instead of wrapping each test in a transaction.
 */
class ConcurrencyTest extends TestCase
{
    use DatabaseTruncation;
    use Studio;

    private Service $haircut;

    private Specialist $daniel;

    private Specialist $emma;

    private Client $anna;

    private Client $alex;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpStudio();
        config(['database.connections.other_request' => config('database.connections.mysql')]);
        $this->haircut = $this->service(duration: 60);
        $this->daniel = $this->specialist('Daniel', [$this->haircut]);
        $this->emma = $this->specialist('Emma', [$this->haircut]);
        $this->anna = $this->client('Anna');
        $this->alex = $this->client('Alex');
        DB::statement('SET SESSION innodb_lock_wait_timeout = 1');
    }

    protected function tearDown(): void
    {
        $other = DB::connection('other_request');

        if ($other->transactionLevel() > 0) {
            $other->rollBack();
        }

        DB::purge('other_request');

        // The rows are committed: clear them, or the test classes that run next would see them.
        Schema::withoutForeignKeyConstraints(function () {
            foreach (Schema::getTables() as $table) {
                if ($table['name'] !== 'migrations') {
                    DB::table($table['name'])->truncate();
                }
            }
        });

        parent::tearDown();
    }

    /**
     * The other request, in the middle of its transaction: it holds the lock on these specialists.
     */
    private function otherRequestLocks(Specialist ...$specialists): Connection
    {
        $other = DB::connection('other_request');
        $other->beginTransaction();
        $other->select(
            'select id from specialists where id in ('.implode(',', array_fill(0, count($specialists), '?')).') order by id for update',
            array_map(fn (Specialist $specialist) => $specialist->id, $specialists),
        );

        return $other;
    }

    private function insertBooking(Connection $connection, Specialist $specialist, Client $client, string $localStart): void
    {
        $startsAt = $this->local($localStart);

        $connection->table('bookings')->insert([
            'client_id' => $client->id,
            'specialist_id' => $specialist->id,
            'service_id' => $this->haircut->id,
            'service_name' => $this->haircut->name,
            'duration_minutes' => 60,
            'buffer_minutes' => 0,
            'price_cents' => 3000,
            'starts_at' => $startsAt->format('Y-m-d H:i:s'),
            'ends_at' => $startsAt->addHour()->format('Y-m-d H:i:s'),
            'blocked_until' => $startsAt->addHour()->format('Y-m-d H:i:s'),
            'status' => BookingStatus::Confirmed->value,
            'source' => BookingSource::Bot->value,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * The action waits for the specialist's lock before it reads the calendar. Waiting alone would not
     * prove it: inserting a booking also waits for that row (the foreign key check), but only after
     * the calendar was read, and by then two requests could both have seen the time as free.
     */
    private function assertWaitsForTheLock(Closure $action): void
    {
        $calendarReads = [];

        DB::listen(function (QueryExecuted $query) use (&$calendarReads) {
            if ($query->connectionName !== 'other_request' && preg_match('/`(bookings|time_offs)`/', $query->sql) === 1) {
                $calendarReads[] = $query->sql;
            }
        });

        try {
            $action();
            $this->fail('It did not wait for the lock.');
        } catch (QueryException $e) {
            // 1205: Lock wait timeout exceeded.
            $this->assertSame(1205, $e->errorInfo[1] ?? null, $e->getMessage());
            $this->assertSame([], $calendarReads, 'The calendar was read before the lock was taken.');
        }
    }

    private function bookAnna(?Specialist $specialist, string $localStart): Booking
    {
        return app(Bookings::class)->book($this->anna, $this->haircut, $specialist, $this->local($localStart), BookingSource::Bot);
    }

    public function test_b01_two_clients_confirm_the_same_time_and_one_gets_it(): void
    {
        // Alex confirmed a moment earlier: his booking is written but not committed yet.
        $other = $this->otherRequestLocks($this->daniel);
        $this->insertBooking($other, $this->daniel, $this->alex, '2027-01-12 10:00');

        // Anna's confirmation cannot even check the time while Alex's is in progress.
        $this->assertWaitsForTheLock(fn () => $this->bookAnna($this->daniel, '2027-01-12 10:00'));

        $other->commit();

        try {
            $this->bookAnna($this->daniel, '2027-01-12 10:00');
            $this->fail('Anna got the same time');
        } catch (BookingRefused $e) {
            $this->assertSame(Refusal::Taken, $e->refusal);
            // The bot offers her the nearest free time straight away.
            $this->assertSame('11:00', $e->alternative?->startsAt->setTimezone('Europe/Berlin')->format('H:i'));
        }

        $this->assertSame([$this->alex->id], Booking::query()->pluck('client_id')->all());
    }

    public function test_b01_any_specialist_waits_for_every_specialist_it_may_choose(): void
    {
        $other = $this->otherRequestLocks($this->emma);

        $this->assertWaitsForTheLock(fn () => $this->bookAnna(null, '2027-01-12 10:00'));

        $other->rollBack();
        $this->assertSame($this->daniel->id, $this->bookAnna(null, '2027-01-12 10:00')->specialist_id);
    }

    public function test_b07_moving_a_booking_waits_for_the_same_lock(): void
    {
        $booking = $this->bookAnna($this->daniel, '2027-01-12 10:00');
        $other = $this->otherRequestLocks($this->daniel);
        $this->insertBooking($other, $this->daniel, $this->alex, '2027-01-12 15:00');

        $this->assertWaitsForTheLock(fn () => app(Bookings::class)->reschedule($booking, $this->local('2027-01-12 15:00'), BookingSource::Bot));

        $other->commit();

        try {
            app(Bookings::class)->reschedule($booking, $this->local('2027-01-12 15:00'), BookingSource::Bot);
            $this->fail('Two bookings at 15:00');
        } catch (BookingRefused $e) {
            $this->assertSame(Refusal::Taken, $e->refusal);
        }

        $this->assertSame('10:00', $booking->refresh()->starts_at->setTimezone('Europe/Berlin')->format('H:i'));
    }

    public function test_closing_a_day_while_a_client_books_it_shows_the_booking_among_the_affected(): void
    {
        // A client's booking for Wednesday is being saved.
        $other = $this->otherRequestLocks($this->daniel);
        $this->insertBooking($other, $this->daniel, $this->alex, '2027-01-13 10:00');
        $close = fn () => app(TimeOffs::class)->close(
            $this->daniel,
            $this->local('2027-01-13 00:00'),
            $this->local('2027-01-14 00:00'),
            null,
            AffectedBookings::Cancel,
            // The admin saw an empty list.
            [],
        );

        $this->assertWaitsForTheLock($close);

        $other->commit();

        try {
            $close();
            $this->fail('The day was closed over a booking the admin did not see');
        } catch (AffectedBookingsChanged $e) {
            $this->assertCount(1, $e->affected);
        }

        $this->assertSame(BookingStatus::Confirmed, Booking::query()->sole()->status);
    }

    public function test_a_client_booking_while_the_day_is_being_closed_is_refused(): void
    {
        // The admin's closing is being saved.
        $other = $this->otherRequestLocks($this->daniel);
        $other->table('time_offs')->insert([
            'specialist_id' => $this->daniel->id,
            'starts_at' => $this->local('2027-01-13 00:00')->format('Y-m-d H:i:s'),
            'ends_at' => $this->local('2027-01-14 00:00')->format('Y-m-d H:i:s'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertWaitsForTheLock(fn () => $this->bookAnna($this->daniel, '2027-01-13 10:00'));

        $other->commit();

        try {
            $this->bookAnna($this->daniel, '2027-01-13 10:00');
            $this->fail('Booked on a closed day');
        } catch (BookingRefused $e) {
            $this->assertSame(Refusal::Closed, $e->refusal);
        }

        $this->assertSame(0, Booking::query()->count());
    }

    public function test_closing_the_whole_studio_waits_for_every_specialist(): void
    {
        $other = $this->otherRequestLocks($this->emma);

        $this->assertWaitsForTheLock(fn () => app(TimeOffs::class)->close(
            null,
            $this->local('2027-01-13 00:00'),
            $this->local('2027-01-14 00:00'),
            null,
            AffectedBookings::Cancel,
            [],
        ));
    }
}
