<?php

return [

    /*
    | fake: no network, the built-in simulator plays Telegram.
    | bot: the real Telegram Bot API, needs TELEGRAM_BOT_TOKEN.
    */
    'driver' => env('TELEGRAM_DRIVER', 'fake'),

    'bot_token' => env('TELEGRAM_BOT_TOKEN'),

    'bot_username' => env('TELEGRAM_BOT_USERNAME', 'demo_studio_booking_bot'),

    // Sent by Telegram in X-Telegram-Bot-Api-Secret-Token. Empty: derived from APP_KEY.
    'webhook_secret' => env('TELEGRAM_WEBHOOK_SECRET'),

    'api_url' => env('TELEGRAM_API_URL', 'https://api.telegram.org'),

    // The bot reads private messages and button presses only.
    'allowed_updates' => ['message', 'callback_query'],

    // Long polling: how long Telegram holds a getUpdates request open, in seconds.
    'poll_timeout' => 25,

    // With the fake driver: where the simulator posts updates, as Telegram would. Inside Docker the app is "app".
    'simulator_webhook_url' => env('SIMULATOR_WEBHOOK_URL', 'http://app:8000/api/telegram/webhook'),

];
