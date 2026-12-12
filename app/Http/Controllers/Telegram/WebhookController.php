<?php

namespace App\Http\Controllers\Telegram;

use App\Telegram\UpdateInbox;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Stores the update and queues it: Telegram gets an answer right away.
 */
final class WebhookController
{
    public function __invoke(Request $request, UpdateInbox $inbox): JsonResponse
    {
        /** @var array<string, mixed> $update */
        $update = $request->json()->all();

        if (! is_int($update['update_id'] ?? null)) {
            return response()->json(['ok' => false], 400);
        }

        $inbox->receive($update);

        return response()->json(['ok' => true]);
    }
}
