<?php

declare(strict_types=1);

namespace App\Library\References;

/** The row a {@see PortableReference} names here, or why it names none. */
final readonly class ReferenceMatch
{
    /** @param string $problem what a sentence says after `It names`, or nothing for a match */
    private function __construct(public int $id, public string $problem) {}

    public static function of(int $id): self
    {
        return new self($id, '');
    }

    public static function none(string $problem): self
    {
        return new self(0, $problem);
    }

    /**
     * Several problems as one end of a sentence. Each may hold a comma, so each is joined with one.
     *
     * @param list<string> $problems
     */
    public static function joined(array $problems): string
    {
        return implode(', and ', array_unique($problems));
    }

    public function isFound(): bool
    {
        return $this->id > 0;
    }
}
