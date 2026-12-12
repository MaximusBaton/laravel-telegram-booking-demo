<?php

namespace Tests\Feature\Telegram;

use App\Enums\UpdateStatus;
use App\Models\TelegramUpdate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PruneTelegramUpdatesTest extends TestCase
{
    use RefreshDatabase;

    private function storeUpdate(int $updateId, UpdateStatus $status, int $daysAgo): void
    {
        $this->travel(-$daysAgo)->days();
        TelegramUpdate::query()->create(['update_id' => $updateId, 'payload' => ['update_id' => $updateId], 'status' => $status]);
        $this->travelBack();
    }

    public function test_finished_updates_older_than_7_days_are_deleted(): void
    {
        $this->storeUpdate(1, UpdateStatus::Processed, 8);
        $this->storeUpdate(2, UpdateStatus::Failed, 8);
        $this->storeUpdate(3, UpdateStatus::Processed, 6);
        $this->storeUpdate(4, UpdateStatus::Pending, 8);

        $this->runCommand('model:prune', ['--model' => [TelegramUpdate::class]])->assertSuccessful();

        $this->assertSame([3, 4], TelegramUpdate::query()->orderBy('update_id')->pluck('update_id')->all());
    }
}
