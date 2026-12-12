<?php

use App\Models\TelegramUpdate;
use Illuminate\Support\Facades\Schedule;

Schedule::command('model:prune', ['--model' => [TelegramUpdate::class]])->daily();
Schedule::command('reminders:send')->everyMinute()->withoutOverlapping();
