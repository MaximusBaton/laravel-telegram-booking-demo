<?php

namespace App\Enums;

enum ReminderStatus: string
{
    case Pending = 'pending';
    // Handed to the queue; still being sent.
    case Queued = 'queued';
    case Sent = 'sent';
    // Not sent: the booking was cancelled or moved, or it was too late.
    case Skipped = 'skipped';
    // Telegram refused it: the client blocked the bot (B12).
    case Undeliverable = 'undeliverable';
    // Telegram kept failing.
    case Failed = 'failed';
}
