<?php

namespace App\Jobs;

use App\Enums\UpdateStatus;
use App\Jobs\Middleware\RespectTelegramRateLimit;
use App\Models\TelegramUpdate;
use App\Telegram\UpdateHandler;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Str;
use Throwable;

final class ProcessTelegramUpdate implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [5, 30, 60, 120];

    public function __construct(public readonly int $telegramUpdateId) {}

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [new RespectTelegramRateLimit];
    }

    public function handle(UpdateHandler $handler): void
    {
        $update = TelegramUpdate::query()->find($this->telegramUpdateId);

        // Gone (erased) or already handled.
        if ($update === null || $update->status !== UpdateStatus::Pending) {
            return;
        }

        $handler->handle($update->payload);

        $update->forceFill([
            'status' => UpdateStatus::Processed,
            'processed_at' => now(),
            'error' => null,
        ])->save();
    }

    public function failed(?Throwable $exception): void
    {
        TelegramUpdate::query()->find($this->telegramUpdateId)?->forceFill([
            'status' => UpdateStatus::Failed,
            'error' => Str::limit((string) $exception?->getMessage(), 1000),
        ])->save();
    }
}
