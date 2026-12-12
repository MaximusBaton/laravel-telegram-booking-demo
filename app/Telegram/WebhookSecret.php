<?php

namespace App\Telegram;

final class WebhookSecret
{
    /**
     * The secret Telegram must send with every webhook request.
     * Without TELEGRAM_WEBHOOK_SECRET it is derived from APP_KEY, so each install has its own.
     */
    public static function value(): string
    {
        $configured = config('telegram.webhook_secret');

        if (is_string($configured) && $configured !== '') {
            return $configured;
        }

        $appKey = config('app.key');

        if (! is_string($appKey) || $appKey === '') {
            throw new \RuntimeException('Set APP_KEY or TELEGRAM_WEBHOOK_SECRET.');
        }

        // Hex digits only: Telegram allows A-Z, a-z, 0-9, _ and - in the secret.
        return hash_hmac('sha256', 'telegram-webhook-secret', $appKey);
    }
}
