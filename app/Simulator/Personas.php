<?php

namespace App\Simulator;

/**
 * The three fictional people you can play in the simulator.
 */
final class Personas
{
    // IDs above 2^32 on purpose: Telegram IDs are 64-bit.
    public const ALL = [
        'anna' => ['id' => 5100000001, 'first_name' => 'Anna', 'username' => 'anna_demo'],
        'alex' => ['id' => 5100000002, 'first_name' => 'Alex', 'username' => 'alex_demo'],
        'maria' => ['id' => 5100000003, 'first_name' => 'Maria', 'username' => 'maria_demo'],
    ];

    /**
     * @return array{id: int, first_name: string, username: string}
     */
    public static function get(string $key): array
    {
        return self::ALL[$key] ?? throw new SimulatorException('Unknown persona.');
    }

    /**
     * @return list<int>
     */
    public static function ids(): array
    {
        return array_column(self::ALL, 'id');
    }
}
