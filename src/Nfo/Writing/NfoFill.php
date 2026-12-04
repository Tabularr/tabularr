<?php

declare(strict_types=1);

namespace App\Nfo\Writing;

/** What {@see NfoFiller} makes of a file: its new bytes and what it added, or why it stays. */
final readonly class NfoFill
{
    /**
     * @param array<string, array<string, array{source: string, text: string}>> $filled The tags of Tabularr's in the file now, by block key and tag.
     * @param array{added: list<string>, changed: list<string>, removed: list<string>} $changes
     */
    public function __construct(
        public string $bytes,
        public ?NfoFillRefusal $refusal = null,
        public array $filled = [],
        public array $changes = ['added' => [], 'changed' => [], 'removed' => []],
    ) {}

    public static function refused(NfoFillRefusal $refusal): self
    {
        return new self('', $refusal);
    }

    /** Whether the file's bytes change. */
    public function changes(): bool
    {
        return $this->refusal === null && ($this->changes['added'] !== [] || $this->changes['changed'] !== [] || $this->changes['removed'] !== []);
    }
}
