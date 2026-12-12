<?php

namespace App\Bot;

/**
 * What the bot shows: a message, its buttons, and for a button press a short answer.
 */
final readonly class Screen
{
    public function __construct(
        public string $html,
        public Keyboard $keyboard,
        // Shown on top of the chat when the press is answered.
        public ?string $notice = null,
        public bool $alert = false,
        // Send as a new message instead of editing the one with the pressed button.
        public bool $asNewMessage = false,
    ) {}

    public function withNotice(string $notice, bool $alert = false): self
    {
        return new self($this->html, $this->keyboard, $notice, $alert, $this->asNewMessage);
    }

    public function asNew(): self
    {
        return new self($this->html, $this->keyboard, $this->notice, $this->alert, true);
    }
}
