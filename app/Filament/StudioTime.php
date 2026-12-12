<?php

namespace App\Filament;

use App\Models\StudioSettings;
use Carbon\CarbonImmutable;

/**
 * Times in the admin panel: the studio's local time, said so on every page. The event log uses UTC.
 */
final class StudioTime
{
    /**
     * "Mon, Jan 12, 10:00"
     */
    public static function format(CarbonImmutable $instant): string
    {
        return self::local($instant)->format('D, M j, H:i');
    }

    /**
     * "Mon, Jan 12, 2027"
     */
    public static function day(CarbonImmutable $instant): string
    {
        return self::local($instant)->format('D, M j, Y');
    }

    public static function time(CarbonImmutable $instant): string
    {
        return self::local($instant)->format('H:i');
    }

    /**
     * "Berlin time"
     */
    public static function label(): string
    {
        return StudioSettings::current()->city().' time';
    }

    /**
     * "Times are Berlin time (Europe/Berlin)."
     */
    public static function note(): string
    {
        $settings = StudioSettings::current();

        return "Times are {$settings->city()} time ({$settings->timezone}).";
    }

    public static function local(CarbonImmutable $instant): CarbonImmutable
    {
        return $instant->setTimezone(StudioSettings::current()->timezone);
    }
}
