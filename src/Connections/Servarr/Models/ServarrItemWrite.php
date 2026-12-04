<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Models;

/**
 * What a Sonarr, Radarr or Lidarr `PUT` of a whole item answered.
 *
 * An accepted write carries the record the app answered, which is the item after its own rules
 * ran. A rejected one is a `400` that stored nothing, with the fields it named and the first
 * line of its body.
 */
final readonly class ServarrItemWrite
{
    /**
     * @param array<string, mixed> $record
     * @param list<ServarrValidationError> $errors
     */
    private function __construct(
        public array  $record,
        public array  $errors,
        public string $refusal,
    ) {}

    /** @param array<string, mixed> $record */
    public static function accepted(array $record): self
    {
        return new self($record, [], '');
    }

    /** @param list<ServarrValidationError> $errors */
    public static function rejected(array $errors, string $refusal): self
    {
        return new self([], $errors, $refusal);
    }

    public function isAccepted(): bool
    {
        return $this->refusal === '';
    }
}
