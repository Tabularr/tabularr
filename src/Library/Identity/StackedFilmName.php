<?php

declare(strict_types=1);

namespace App\Library\Identity;

use App\Config\Model\MediaKind;
use App\Library\Scanner\MediaPartParser;
use App\Library\Scanner\TitleMetadataParser;
use App\Library\ValueObjects\TitleMetadata;

/**
 * The name of a film kept loose in parts, read from the name its parts share.
 *
 * A loose film's title is named from its title path, which is the file of the lowest part, so
 * `Dune (1984) - cd1.mkv` alone gives "Dune - cd1", because one name cannot tell a part from a whole
 * film such as `Harry Potter Part 1 (2010).mkv`. Once a second part stacks with it, the parts share
 * the name `Dune (1984)`, which is the film's, so the scan names the title "Dune" when a second part
 * stacks onto it and the merge reads that name when it falls back to the path. See
 * docs/MEDIA_IDENTITY.md "A film kept loose in parts".
 */
final readonly class StackedFilmName
{
    public function __construct(
        private MediaPartParser     $mediaPartParser,
        private TitleMetadataParser $titleMetadataParser,
    ) {}

    /** The name `$titlePath`, the file of a loose film, gives on its own. */
    public function ofPath(string $titlePath): TitleMetadata
    {
        return $this->titleMetadataParser->parse($titlePath, $titlePath);
    }

    /**
     * The name the loose film at `$titlePath` takes from the stem it shares with the other parts
     * of its stack among `$siblingBasenames`, the names of the folder's other videos, or null when
     * it stacks with none of them.
     *
     * @param list<string> $siblingBasenames
     */
    public function joined(string $titlePath, array $siblingBasenames): ?TitleMetadata
    {
        $stem = $this->mediaPartParser->joinedStemAmong(basename($titlePath), $siblingBasenames, MediaKind::Movie);
        if ($stem === null) {
            return null;
        }
        $joined = dirname($titlePath) . '/' . $stem . '.' . pathinfo($titlePath, PATHINFO_EXTENSION);

        return $this->titleMetadataParser->parse($joined, $joined);
    }
}
