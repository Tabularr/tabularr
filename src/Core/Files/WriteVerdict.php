<?php

declare(strict_types=1);

namespace App\Core\Files;

/**
 * The answer {@see WritePolicy::verdictFor()} gives about one path.
 *
 * An allowed verdict carries no refusal and an empty message. A refused one carries both,
 * and the message is the sentence shown to the user, already naming the library path when
 * one path is the reason.
 */
final readonly class WriteVerdict
{
    private function __construct(
        public bool           $allowed,
        public ?WriteRefusal  $refusal,
        public string         $message,
    ) {}

    public static function allowed(): self
    {
        return new self(true, null, '');
    }

    public static function refused(WriteRefusal $refusal, string $message): self
    {
        return new self(false, $refusal, $message);
    }

    public function isRefused(): bool
    {
        return !$this->allowed;
    }
}
