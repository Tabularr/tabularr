<?php

declare(strict_types=1);

namespace App\Library\Restore;

/** Where a backup copy would go, or the sentence saying why it cannot. */
final readonly class BackupCopyRestoreCheck
{
    private function __construct(
        public ?string $destination,
        public string  $refusal,
    ) {}

    public static function to(string $destination): self
    {
        return new self($destination, '');
    }

    public static function refused(string $reason): self
    {
        return new self(null, $reason);
    }
}
