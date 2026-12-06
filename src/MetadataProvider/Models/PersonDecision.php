<?php

declare(strict_types=1);

namespace App\MetadataProvider\Models;

/**
 * A title match a person decided on one provider: the record they confirmed, or that the
 * provider does not hold the title, with when they decided it.
 */
final readonly class PersonDecision
{
    /**
     * @param string $service The provider type, such as `themoviedb`.
     * @param string $kind The title's kind, `movie` or `series`.
     * @param string $providerId The record confirmed, '' for a Not on choice.
     * @param bool $notOn Whether the person chose that the provider does not hold the title.
     * @param string $decidedAt When the person decided it, as the database writes a time.
     * @param string $recordName The name the provider gives the record, '' where Tabularr fetched none.
     */
    public function __construct(
        public int $titleId,
        public string $service,
        public string $kind,
        public string $title,
        public string $titlePath,
        public ?int $year,
        public string $providerId,
        public bool $notOn,
        public string $decidedAt,
        public string $recordName = '',
    ) {}
}
