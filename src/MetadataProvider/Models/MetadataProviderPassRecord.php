<?php

declare(strict_types=1);

namespace App\MetadataProvider\Models;

use App\Core\Utils\RowCast;

/**
 * A `runtime.metadataprovider_passes` row: how one connection's last pass ended, with the
 * answers it got and how many of them were 429.
 *
 * `$configKey` and `$fingerprint` name the connection the pass ran against, so a reader can
 * leave out a row whose connection has since changed its key or its type.
 */
final readonly class MetadataProviderPassRecord
{
    public function __construct(
        public int $connectionId,
        public string $configKey,
        public string $fingerprint,
        public string $endedAt,
        public MetadataProviderPassOutcome $outcome,
        public int $answers,
        public int $throttledAnswers,
    ) {}

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        return new self(
            RowCast::int($row['connection_id'] ?? null),
            RowCast::string($row['config_key'] ?? null),
            RowCast::string($row['fingerprint'] ?? null),
            RowCast::string($row['ended_at'] ?? null),
            MetadataProviderPassOutcome::tryFrom(RowCast::string($row['outcome_kind'] ?? null)) ?? MetadataProviderPassOutcome::Finished,
            RowCast::int($row['answers'] ?? null),
            RowCast::int($row['throttled_answers'] ?? null),
        );
    }
}
