<?php

namespace App\Bot;

use App\Models\StudioSettings;
use Carbon\CarbonImmutable;

/**
 * How clients see times and prices: the studio's local time with the city, the same in every message.
 */
final class Format
{
    /**
     * "Mon, Dec 14, 10:00 (Berlin time)"
     */
    public static function when(CarbonImmutable $instant): string
    {
        $settings = StudioSettings::current();

        return $instant->setTimezone($settings->timezone)->format('D, M j, H:i')." ({$settings->city()} time)";
    }

    /**
     * "Mon, Dec 14"
     */
    public static function day(CarbonImmutable $instant): string
    {
        return $instant->setTimezone(StudioSettings::current()->timezone)->format('D, M j');
    }

    /**
     * "10:00"
     */
    public static function time(CarbonImmutable $instant): string
    {
        return $instant->setTimezone(StudioSettings::current()->timezone)->format('H:i');
    }

    /**
     * "€30", "€27.50"
     */
    public static function price(int $cents): string
    {
        $currency = StudioSettings::current()->currency;
        $symbol = ['EUR' => '€', 'USD' => '$', 'GBP' => '£'][$currency] ?? $currency.' ';
        $amount = $cents % 100 === 0 ? (string) intdiv($cents, 100) : number_format($cents / 100, 2);

        return $symbol.$amount;
    }

    /**
     * "45 min", "2 h", "1 h 30 min"
     */
    public static function duration(int $minutes): string
    {
        $hours = intdiv($minutes, 60);
        $rest = $minutes % 60;

        return match (true) {
            $hours === 0 => "{$rest} min",
            $rest === 0 => "{$hours} h",
            default => "{$hours} h {$rest} min",
        };
    }

    /**
     * Text from users, ready for a message with parse_mode HTML (B15).
     */
    public static function text(?string $text): string
    {
        return htmlspecialchars((string) $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
