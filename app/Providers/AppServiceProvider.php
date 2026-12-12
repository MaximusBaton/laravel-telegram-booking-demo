<?php

namespace App\Providers;

use App\Telegram\BotApi;
use App\Telegram\FakeBotApi;
use App\Telegram\HttpBotApi;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(BotApi::class, fn () => match (config('telegram.driver')) {
            'fake' => new FakeBotApi,
            'bot' => new HttpBotApi((string) config('telegram.bot_token'), (string) config('telegram.api_url')),
            default => throw new InvalidArgumentException('TELEGRAM_DRIVER must be fake or bot.'),
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
