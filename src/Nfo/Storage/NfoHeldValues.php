<?php

declare(strict_types=1);

namespace App\Nfo\Storage;

/** What one file says as it is stored, to tell what a read of it changed. */
final readonly class NfoHeldValues
{
    /**
     * @param array<string, scalar|null> $values every value, by where it belongs
     * @param array<string, scalar> $kept those a merge keeps once no source gives them
     */
    public function __construct(
        private array $values,
        private array $kept,
    ) {}

    public static function none(): self
    {
        return new self([], []);
    }

    /** What changed from these values to the others. */
    public function changeTo(self $after): NfoValueChange
    {
        if ($this->values === $after->values) {
            return NfoValueChange::Same;
        }

        return array_any($this->kept, static fn(mixed $value, string $key): bool => ($after->kept[$key] ?? null) !== $value)
            ? NfoValueChange::Went
            : NfoValueChange::Gained;
    }
}
