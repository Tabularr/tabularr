<?php

declare(strict_types=1);

namespace App\Nfo\OtherWriters;

use App\Connections\Registry\Connection;

/** A connection that writes NFO files, and where. */
final readonly class NfoConnectionWriting
{
    /** @param non-empty-list<NfoOtherWriting> $writings */
    public function __construct(
        public Connection $connection,
        public array $writings,
    ) {}

    /** @return list<string> the folders of its libraries, none for a media manager */
    public function folders(): array
    {
        return array_merge(...array_map(static fn(NfoOtherWriting $writing): array => $writing->folders, $this->writings));
    }

    /** @return list<string> the names of its libraries */
    public function libraries(): array
    {
        return array_values(array_filter(array_map(static fn(NfoOtherWriting $writing): string => $writing->library, $this->writings), static fn(string $name): bool => $name !== ''));
    }
}
