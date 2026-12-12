<?php

namespace App\Console\Commands;

use App\Booking\Reminders;
use Illuminate\Console\Command;

final class SendRemindersCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'reminders:send';

    /**
     * @var string
     */
    protected $description = 'Queue the booking reminders that are due';

    public function handle(Reminders $reminders): int
    {
        $this->info("Queued {$reminders->dispatchDue()} reminder(s).");

        return self::SUCCESS;
    }
}
