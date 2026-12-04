<?php

declare(strict_types=1);

namespace App\Library\TitleTags\Models;

/**
 * What one Save of Edit Title Tags did: every app tag write and the manual assignments it
 * changed here.
 */
final readonly class TitleAppTagEditOutcome
{
    /** @param list<AppTagWrite> $writes */
    public function __construct(
        public int $mediaTitleId,
        public array $writes,
        public int $manualRowsChanged,
    ) {}

    /** Whether any write did not end as the person chose, which keeps the modal open. */
    public function hasProblems(): bool
    {
        foreach ($this->writes as $write) {
            if ($write->status !== AppTagWriteStatus::Kept) {
                return true;
            }
        }

        return false;
    }

    /** @return list<AppTagWrite> */
    public function forConnection(int $connectionId): array
    {
        return array_values(array_filter(
            $this->writes,
            static fn(AppTagWrite $write): bool => $write->connectionId === $connectionId,
        ));
    }

    /** @return array{media_title_id: int, writes: list<array<string, mixed>>} */
    public function toArray(): array
    {
        return [
            'media_title_id' => $this->mediaTitleId,
            'writes' => array_map(static fn(AppTagWrite $write): array => $write->toArray(), $this->writes),
        ];
    }
}
