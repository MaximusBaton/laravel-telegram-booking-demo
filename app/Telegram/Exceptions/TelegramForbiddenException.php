<?php

namespace App\Telegram\Exceptions;

/**
 * 403: the user blocked the bot, or the bot was removed from the chat.
 */
class TelegramForbiddenException extends TelegramException {}
