<?php

namespace App\Console\Commands;

use App\Telegram\BotApi;
use App\Telegram\WebhookSecret;
use Illuminate\Console\Command;

/**
 * For a server with HTTPS: tells Telegram where to send updates.
 */
final class TelegramWebhookCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'telegram:webhook
        {action=info : set, delete or info}
        {--url= : Public HTTPS URL of the webhook (default: APP_URL/api/telegram/webhook)}';

    /**
     * @var string
     */
    protected $description = 'Set, delete or show the Telegram webhook';

    public function handle(BotApi $bot): int
    {
        switch ($this->argument('action')) {
            case 'set':
                $url = (string) ($this->option('url') ?: route('telegram.webhook'));

                if (! str_starts_with($url, 'https://')) {
                    $this->error('Telegram only sends updates to an HTTPS URL. Set APP_URL or pass --url.');

                    return self::FAILURE;
                }

                /** @var list<string> $allowedUpdates */
                $allowedUpdates = config('telegram.allowed_updates');
                $bot->setWebhook($url, WebhookSecret::value(), $allowedUpdates);
                $this->info("Webhook set: {$url}");

                return self::SUCCESS;

            case 'delete':
                $bot->deleteWebhook();
                $this->info('Webhook deleted.');

                return self::SUCCESS;

            case 'info':
                $info = $bot->getWebhookInfo();
                $this->table(['Field', 'Value'], [
                    ['URL', $this->text($info['url'] ?? null)],
                    ['Pending updates', $this->text($info['pending_update_count'] ?? null)],
                    ['Last error', $this->text($info['last_error_message'] ?? null)],
                ]);

                return self::SUCCESS;

            default:
                $this->error('Action must be set, delete or info.');

                return self::FAILURE;
        }
    }

    private function text(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '–';
    }
}
