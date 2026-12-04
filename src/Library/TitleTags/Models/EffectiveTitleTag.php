<?php

declare(strict_types=1);

namespace App\Library\TitleTags\Models;

use App\Core\Utils\RowCast;

/**
 * One effective title/tag relationship with all assignment owners retained for
 * source badges, tooltips, and safe manual-only removal.
 */
final readonly class EffectiveTitleTag
{
    public int $mediaTitleId;
    public TitleTag $tag;
    /** @var list<string> */
    public array $sources;
    /**
     * The same owners under the names a person would use, `Manual`, `Rule: Anime titles`,
     * `Sonarr: anime`. It runs parallel to {@see $sources} by index, where one is what the
     * exclusion action posts and the other is what the tooltip says.
     *
     * @var list<string>
     */
    public array $sourceLabels;
    /**
     * What each owner belongs to, also parallel to {@see $sources}: the connection type of an
     * integration owner, such as `plex` or `sonarr`, and the source kind of any other, such as
     * `rule`. The detail panel folds automatic tags that share one origin into one chip.
     *
     * @var list<string>
     */
    public array $sourceOrigins;
    public bool $hasManualAssignment;

    /**
     * @param array<string, mixed> $tagRow
     * @param list<string> $sources
     * @param list<string> $sourceLabels
     * @param list<string> $sourceOrigins
     */
    private function __construct(
        int $mediaTitleId,
        array $tagRow,
        array $sources,
        array $sourceLabels,
        array $sourceOrigins,
        bool $hasManualAssignment,
    ) {
        $this->mediaTitleId = $mediaTitleId;
        $this->tag = TitleTag::fromRow($tagRow);
        $this->sources = $sources;
        $this->sourceLabels = $sourceLabels;
        $this->sourceOrigins = $sourceOrigins;
        $this->hasManualAssignment = $hasManualAssignment;
    }

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        // Paired by position before de-duplicating, because two rows can share a source,
        // the same rule over two runs, and de-duplicating each list on its own would shorten
        // one of them and slide every later label onto the wrong owner.
        $rawSources = self::split($row['sources'] ?? null);
        $rawLabels = self::split($row['source_labels'] ?? null);
        $rawOrigins = self::split($row['source_origins'] ?? null);
        $sources = [];
        $sourceLabels = [];
        $sourceOrigins = [];
        foreach ($rawSources as $index => $source) {
            if ($source === '' || isset($sources[$source])) {
                continue;
            }
            // A label the query could not resolve falls back to the raw source, so an
            // assignment always says where it came from.
            $sources[$source] = $source;
            $sourceLabels[$source] = $rawLabels[$index] ?? $source;
            // An origin the query did not supply is the source kind, the part before the
            // first colon, which is what the query itself answers for a non-integration owner.
            $sourceOrigins[$source] = ($rawOrigins[$index] ?? '') !== ''
                ? $rawOrigins[$index]
                : explode(':', $source, 2)[0];
        }

        return new self(
            mediaTitleId      : RowCast::int($row['media_title_id'] ?? null),
            tagRow            : $row,
            sources           : array_values($sources),
            sourceLabels      : array_values($sourceLabels),
            sourceOrigins     : array_values($sourceOrigins),
            hasManualAssignment: RowCast::bool($row['has_manual_assignment'] ?? null),
        );
    }

    /**
     * The one origin every owner of an automatic tag shares, or null. A tag someone applied
     * by hand, or one that two different origins assigned, belongs to no fold and keeps a
     * chip of its own.
     */
    public function automaticOrigin(): ?string
    {
        if ($this->hasManualAssignment) {
            return null;
        }
        $origins = array_values(array_unique($this->sourceOrigins));

        return count($origins) === 1 ? $origins[0] : null;
    }

    /**
     * Splits without dropping anything. The two lists pair by index, so removing an empty
     * entry from one would slide every later label onto the wrong owner. The caller skips an
     * empty source together with the label that belongs to it.
     *
     * @return list<string>
     */
    private static function split(mixed $value): array
    {
        $text = RowCast::string($value);

        return $text === '' ? [] : explode('|', $text);
    }
}
