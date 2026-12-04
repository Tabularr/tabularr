<?php

declare(strict_types=1);

namespace PresetSite\Reports;

/**
 * A preset with its open reports, as the reviewer reads them.
 */
final readonly class ReportedPreset
{
    /**
     * @param string   $name     Its name, or empty for one of Tabularr's that is gone.
     * @param int|null $number   Its public version, or null for one of Tabularr's own.
     * @param int|null $author   Its author's number, or null when nobody has it.
     * @param string   $login    The author's login, or empty.
     * @param bool     $isHidden Whether the reports hide it.
     * @param list<array{id: int, madeAt: string, reason: ReportReason|null, said: string, email: string}> $reports The oldest first.
     */
    public function __construct(
        public string $id,
        public string $name,
        public ?int $number,
        public ?int $author,
        public string $login,
        public bool $isHidden,
        public array $reports,
    ) {}

    /** Whether a person made it. Tabularr's own is neither hidden nor taken down here. */
    public function isCommunity(): bool
    {
        return $this->number !== null;
    }

    /** The last report a form of its page decides about. */
    public function last(): int
    {
        return $this->reports === [] ? 0 : $this->reports[count($this->reports) - 1]['id'];
    }
}
