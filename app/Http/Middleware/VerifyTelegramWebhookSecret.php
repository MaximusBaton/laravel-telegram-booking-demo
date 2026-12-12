<?php

namespace App\Http\Middleware;

use App\Telegram\WebhookSecret;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Only Telegram knows the secret passed to setWebhook (B16).
 */
final class VerifyTelegramWebhookSecret
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $given = $request->header('X-Telegram-Bot-Api-Secret-Token');

        if (! is_string($given) || ! hash_equals(WebhookSecret::value(), $given)) {
            abort(403);
        }

        return $next($request);
    }
}
