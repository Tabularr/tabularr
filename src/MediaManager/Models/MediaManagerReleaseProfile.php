<?php

declare(strict_types=1);

namespace App\MediaManager\Models;

/**
 * One release profile of Sonarr or Radarr: a rule about which releases a title may download.
 *
 * A release has to contain at least one of `$required`, whose terms are plain text or a pattern
 * written as `/pattern/i`. The tags are their labels in lowercase, and a tag ID that no longer
 * names a tag has the label `#` and the ID, so a profile whose tag is gone never reads as one
 * without a tag.
 */
final readonly class MediaManagerReleaseProfile
{
    /**
     * @param list<string> $required
     * @param list<string> $tags The labels of the titles it holds for, none for every title of the app.
     * @param list<string> $excludedTags The labels of the titles it never holds for, which Sonarr 5 has.
     * @param bool $someIndexersOnly Whether it holds only for releases of the indexers it names.
     */
    public function __construct(
        public int    $id,
        public string $name,
        public bool   $enabled,
        public array  $required,
        public array  $tags,
        public array  $excludedTags = [],
        public bool   $someIndexersOnly = false,
    ) {}

    /**
     * Whether the profile holds for a title that carries these tags, as Sonarr and Radarr decide
     * it: one tag in common is enough, a profile without a tag holds for every title, and an
     * excluded tag wins over both. A profile that is off holds for none.
     *
     * @param list<string> $titleTags
     */
    public function holdsFor(array $titleTags): bool
    {
        $carried = array_map(strtolower(...), $titleTags);

        return $this->enabled
            && ($this->tags === [] || array_intersect($this->tags, $carried) !== [])
            && array_intersect($this->excludedTags, $carried) === [];
    }
}
