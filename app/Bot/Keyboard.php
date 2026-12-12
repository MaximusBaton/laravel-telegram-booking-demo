<?php

namespace App\Bot;

use LogicException;

/**
 * An inline keyboard. Telegram refuses callback_data longer than 64 bytes (B04).
 */
final class Keyboard
{
    public const MAX_DATA_BYTES = 64;

    /** @var list<list<array{text: string, callback_data: string}>> */
    private array $rows = [];

    public static function make(): self
    {
        return new self;
    }

    /**
     * @param  array<string, string>  $buttons  Label => callback data
     */
    public function row(array $buttons): self
    {
        $row = [];

        foreach ($buttons as $text => $data) {
            if (strlen($data) > self::MAX_DATA_BYTES) {
                throw new LogicException("Callback data over 64 bytes: {$data}");
            }

            $row[] = ['text' => (string) $text, 'callback_data' => $data];
        }

        if ($row !== []) {
            $this->rows[] = $row;
        }

        return $this;
    }

    /**
     * Buttons in rows of $perRow.
     *
     * @param  array<string, string>  $buttons
     */
    public function grid(array $buttons, int $perRow): self
    {
        foreach (array_chunk($buttons, max(1, $perRow), true) as $chunk) {
            $this->row($chunk);
        }

        return $this;
    }

    public function isEmpty(): bool
    {
        return $this->rows === [];
    }

    /**
     * @return array{inline_keyboard: list<list<array{text: string, callback_data: string}>>}|null
     */
    public function toMarkup(): ?array
    {
        return $this->rows === [] ? null : ['inline_keyboard' => $this->rows];
    }
}
