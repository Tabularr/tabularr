<?php

declare(strict_types=1);

namespace PresetSite\Reviews;

use PresetSite\Accounts\Person;

/**
 * What the reviewer reads of a person.
 */
final readonly class Author
{
    public function __construct(
        public Person $person,
        public int $public,
        public int $waiting,
        public int $refused,
        public int $removed,
        public bool $isBlocked,
        public int $upheld = 0,
        public int $ratings = 0,
        public bool $isVoid = false,
    ) {}

    /** What they rated, and what reports of their presets came to, as a sentence, or empty. */
    public function more(): string
    {
        return implode(', ', array_filter([
            $this->ratings === 0 ? '' : number_format($this->ratings) . ($this->ratings === 1 ? ' rating given' : ' ratings given'),
            $this->upheld === 0 ? '' : number_format($this->upheld) . ($this->upheld === 1 ? ' preset removed after reports' : ' presets removed after reports'),
        ]));
    }

    /** What became of what they sent, as a sentence. */
    public function record(): string
    {
        return "{$this->public} public, {$this->waiting} waiting, {$this->refused} refused, and {$this->removed} removed";
    }
}
