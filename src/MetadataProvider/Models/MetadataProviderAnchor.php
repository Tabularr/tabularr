<?php

declare(strict_types=1);

namespace App\MetadataProvider\Models;

use App\Config\Model\MetadataSource;

/**
 * The provider id a title resolved to, and how it got there.
 *
 * `$source` names what held the id: a `MetadataSource` value such as `servarr` or `plex`,
 * `nfo` for an NFO file, `folder` for a folder token, or null for a person's confirmation. `$scheme` is the scheme
 * of the id that anchored the match, which differs from the provider's own for a conversion.
 * `$score` is the matcher's score of a `search` match, null for every other kind.
 */
final readonly class MetadataProviderAnchor
{
    public const string FOLDER_SOURCE = 'folder';

    public const string NFO_SOURCE = MetadataSource::NFO;

    /** The rank of a person's match, which no other anchor outranks. */
    public const int PERSON_RANK = 5;

    /** The rank of an NFO file's id, which only a search match is below. */
    public const int NFO_RANK = 1;

    public function __construct(
        public string $providerId,
        public MetadataProviderMatchKind $matchKind,
        public ?string $source,
        public ?ExternalIdScheme $scheme,
        public bool $idConflict = false,
        public ?float $score = null,
    ) {}

    /** The same anchor with the id conflict flag given. */
    public function withConflict(bool $idConflict): self
    {
        return new self($this->providerId, $this->matchKind, $this->source, $this->scheme, $idConflict, $this->score);
    }

    /**
     * How firmly the anchor ties a record to its title, higher first: a person's match, then the
     * media manager's id, a conversion or the folder's token, then a media server's id, one with
     * the conflict flag below one without, then an NFO file's id, converted or not, then a search
     * match.
     */
    public function rank(): int
    {
        return match (true) {
            $this->matchKind === MetadataProviderMatchKind::User   => self::PERSON_RANK,
            $this->matchKind === MetadataProviderMatchKind::Search => 0,
            $this->source === self::NFO_SOURCE                     => self::NFO_RANK,
            $this->matchKind === MetadataProviderMatchKind::SourceId && $this->source !== MetadataSource::SERVARR => $this->idConflict ? 2 : 3,
            default => 4,
        };
    }
}
