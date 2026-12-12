<?php

namespace App\Console\Commands;

use App\Telegram\BotApi;
use App\Telegram\Exceptions\TelegramException;
use App\Telegram\Exceptions\TelegramRateLimitedException;
use App\Telegram\Exceptions\TelegramUnavailableException;
use App\Telegram\UpdateInbox;
use Illuminate\Console\Command;
use Illuminate\Support\Sleep;

/**
 * Long polling: gets updates without a public HTTPS address. Same inbox as the webhook.
 */
final class TelegramPollCommand extends Command
{
    private const PAUSE_AFTER_ERROR = 5;

    /**
     * @var string
     */
    protected $signature = 'telegram:poll {--once : Fetch one batch of updates and exit}';

    /**
     * @var string
     */
    protected $description = 'Receive Telegram updates by long polling';

    private bool $stopping = false;

    public function handle(BotApi $bot, UpdateInbox $inbox): int
    {
        if (config('telegram.driver') !== 'bot') {
            $this->error('Polling needs TELEGRAM_DRIVER=bot. With the fake driver, use the simulator.');

            return self::FAILURE;
        }

        $this->trap([SIGTERM, SIGINT], function () {
            $this->stopping = true;
        });

        try {
            // getUpdates is refused while a webhook is set.
            $bot->deleteWebhook();
        } catch (TelegramException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        /** @var list<string> $allowedUpdates */
        $allowedUpdates = config('telegram.allowed_updates');
        $timeout = (int) config('telegram.poll_timeout');
        $offset = 0;

        $this->info('Polling for updates. Stop with Ctrl+C.');

        do {
            try {
                foreach ($bot->getUpdates($offset, $timeout, $allowedUpdates) as $update) {
                    $updateId = $update['update_id'] ?? null;

                    if (! is_int($updateId)) {
                        continue;
                    }

                    $inbox->receive($update);
                    // Asking for the next offset confirms everything before it to Telegram.
                    $offset = $updateId + 1;
                }
            } catch (TelegramRateLimitedException $e) {
                $this->warn("Rate limited, waiting {$e->retryAfter()} s.");
                Sleep::for($e->retryAfter())->seconds();
            } catch (TelegramUnavailableException $e) {
                $this->warn($e->getMessage());
                Sleep::for(self::PAUSE_AFTER_ERROR)->seconds();
            } catch (TelegramException $e) {
                $this->error($e->getMessage());

                // 401: wrong token. Waiting will not fix it.
                if ($e->errorCode === 401) {
                    return self::FAILURE;
                }

                Sleep::for(self::PAUSE_AFTER_ERROR)->seconds();
            }
        } while (! $this->option('once') && ! $this->stopping);

        return self::SUCCESS;
    }
}
