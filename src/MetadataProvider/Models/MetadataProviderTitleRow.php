<?php

declare(strict_types=1);

namespace App\MetadataProvider\Models;

use App\Core\Utils\RowCast;

/**
 * The match half of a `metadataprovider_titles` row, which a pass reads to decide whether a
 * title needs a fetch. The descriptive columns are the merge's to read. `$links` holds the ids
 * the fetched record links the title to, by scheme, and `$title`, `$originalTitle` and `$year`
 * are the record's own, which the anchor check compares with the media manager's.
 * `$episodeOrderSource` is the step of the episode order chain the row records, '' when it records
 * none, and null when the read that built the row did not select it.
 */
final readonly class MetadataProviderTitleRow
{
    /**
     * @param array<value-of<ExternalIdScheme>, string> $links
     * @param list<string> $images The provider's paths of its poster, backdrop, and banner, each '' for none.
     */
    public function __construct(
        public int $mediaTitleId,
        public int $connectionId,
        public string $providerId,
        public MetadataProviderMatchKind $matchKind,
        public ?string $matchSource,
        public ?ExternalIdScheme $matchScheme,
        public ?string $matchExternalId,
        public bool $idConflict,
        public ?string $fetchedAt,
        public ?string $failedAt,
        public ?string $episodesFetchedAt = null,
        public ?string $episodeOrderRequest = null,
        public ?float $matchScore = null,
        public array $links = [],
        public string $title = '',
        public string $originalTitle = '',
        public ?int $year = null,
        public ?string $askedLanguage = null,
        public ?string $askedCountry = null,
        public ?string $episodesAskedLanguage = null,
        public array $images = [],
        public ?string $episodeOrderSource = null,
    ) {}

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        $scheme = RowCast::nullableString($row['match_scheme'] ?? null);

        return new self(
            RowCast::int($row['media_title_id'] ?? null),
            RowCast::int($row['connection_id'] ?? null),
            RowCast::string($row['provider_id'] ?? null),
            MetadataProviderMatchKind::tryFrom(RowCast::string($row['match_kind'] ?? null)) ?? MetadataProviderMatchKind::SourceId,
            RowCast::nullableString($row['match_source'] ?? null),
            $scheme === null ? null : ExternalIdScheme::tryFrom($scheme),
            RowCast::nullableString($row['match_external_id'] ?? null),
            RowCast::int($row['id_conflict'] ?? null) === 1,
            RowCast::nullableString($row['fetched_at'] ?? null),
            RowCast::nullableString($row['failed_at'] ?? null),
            RowCast::nullableString($row['episodes_fetched_at'] ?? null),
            RowCast::nullableString($row['episode_order_request'] ?? null),
            RowCast::nullableFloat($row['match_score'] ?? null),
            self::links($row),
            RowCast::string($row['title'] ?? null),
            RowCast::string($row['original_title'] ?? null),
            RowCast::nullableInt($row['year'] ?? null),
            self::asked($row['asked_language'] ?? null),
            self::asked($row['asked_country'] ?? null),
            self::asked($row['episodes_asked_language'] ?? null),
            array_map(static fn(string $column): string => RowCast::string($row[$column] ?? null), ['poster_path', 'backdrop_path', 'banner_path']),
            array_key_exists('episode_order_source', $row) ? RowCast::string($row['episode_order_source']) : null,
        );
    }

    /**
     * The ids the stored record links the title to, by scheme.
     *
     * @param array<string, mixed> $row
     * @return array<value-of<ExternalIdScheme>, string>
     */
    private static function links(array $row): array
    {
        $links = [];
        foreach (ExternalIdScheme::cases() as $scheme) {
            $value = RowCast::nullableString($row[$scheme->value . '_id'] ?? null);
            if ($value !== null && $value !== '') {
                $links[$scheme->value] = $value;
            }
        }

        return $links;
    }

    /** Whether the stored row was anchored the way `$anchor` is, so the anchor has not moved. */
    public function anchoredAs(MetadataProviderAnchor $anchor, ?string $externalId): bool
    {
        return $this->providerId === $anchor->providerId
            && $this->matchKind === $anchor->matchKind
            && $this->matchScheme === $anchor->scheme
            && $this->matchExternalId === $externalId;
    }

    /** Whether the stored episodes were fetched in the order a resolution asks for. */
    public function episodesHeldIn(ResolvedEpisodeOrder $resolved): bool
    {
        return $this->episodesFetchedAt !== null && $this->episodeOrderRequest === $resolved->requestKey();
    }

    /**
     * Whether the row records another step of the chain than the resolution names, while its
     * episodes are held in the order the resolution asks for. The numbering reads the recorded
     * step, so a person who chooses the order the episodes hold already changes only that.
     */
    public function recordsAnotherSource(ResolvedEpisodeOrder $resolved): bool
    {
        return $this->episodeOrderSource !== null && $this->episodeOrderSource !== $resolved->source->value;
    }

    /** A setting as a request was sent under it, or null when the row is from before it was recorded. A blank setting is a value. */
    private static function asked(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }

    /**
     * Whether the stored answer, and the stored episodes when there are any, were asked in the
     * locale. A row from before the app recorded it was asked in none, so it is asked again.
     */
    public function askedIn(MetadataProviderLocale $locale): bool
    {
        return $this->askedLanguage === $locale->language
            && $this->askedCountry === $locale->certificationCountry
            && ($this->episodesFetchedAt === null || $this->episodesAskedLanguage === $locale->language);
    }

    /** Whether the last fetch answered, which a failed fetch or a row never fetched does not. */
    public function isFetched(): bool
    {
        return $this->fetchedAt !== null && $this->failedAt === null;
    }
}
