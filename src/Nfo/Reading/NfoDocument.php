<?php

declare(strict_types=1);

namespace App\Nfo\Reading;

use App\Core\Utils\VisibleText;

/** What an NFO file's bytes say, or why they say nothing. */
final readonly class NfoDocument
{
    /**
     * @param list<NfoBlock> $blocks one, one per episode, or none in a file of addresses alone
     * @param NfoIds $addressIds the ids of the addresses that stand outside the XML
     * @param array<string, int> $skippedTags tag name => how often the reader passed it over
     * @param NfoRoot|null $addressRoot what a file of addresses alone speaks of, when they say
     * @param string|null $rootName the root of a file whose root is the wrong one
     */
    private function __construct(
        public NfoState $state,
        public array $blocks = [],
        public NfoIds $addressIds = new NfoIds(),
        public array $skippedTags = [],
        public ?NfoRoot $addressRoot = null,
        public ?NfoProblem $problem = null,
        public ?int $problemLine = null,
        public ?string $rootName = null,
    ) {}

    /**
     * @param list<NfoBlock> $blocks
     * @param array<string, int> $skippedTags
     */
    public static function read(array $blocks, NfoIds $addressIds, array $skippedTags): self
    {
        return new self(NfoState::Read, $blocks, $addressIds, $skippedTags);
    }

    /** A file that holds addresses and no XML. */
    public static function addresses(NfoIds $ids, ?NfoRoot $root): self
    {
        return new self(NfoState::Read, addressIds: $ids, addressRoot: $root);
    }

    public static function unreadable(NfoProblem $problem, ?int $line = null): self
    {
        return new self(NfoState::Unreadable, problem: $problem, problemLine: $line);
    }

    public static function wrongRoot(string $name): self
    {
        return new self(NfoState::WrongRoot, rootName: VisibleText::clean(mb_strcut($name, 0, NfoLimits::NAME, 'UTF-8')));
    }

    public static function notNfo(): self
    {
        return new self(NfoState::NotNfo);
    }

    public static function tooLarge(): self
    {
        return new self(NfoState::TooLarge);
    }
}
