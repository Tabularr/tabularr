<?php

declare(strict_types=1);

namespace App\Connections\Plex\Services;

/**
 * What a Plex walk of one connection collects across its sections for the enrichment pass
 * that follows them. One is built per connection pass and discarded after it.
 */
final class PlexWalkSession
{
    /**
     * People resolved in this pass with the photo recorded for them and the monotonic time
     * of the resolve, keyed `plex:<key>`, or `name:<spelling>` for a credit with no key. The
     * spelling keeps its case, because the lookup prefers an exact spelling.
     *
     * @var array<string, array{id: int, photo_url: ?string, resolved_at: float}>
     */
    public array $personCache = [];

    /**
     * ratingKey to media_title_id for every title the walk matched. The section listing trims
     * the cast and omits `Producer[]`, `Rating[]`, `Label[]` and `Collection[]`, so these
     * titles are re-read in full afterwards.
     *
     * @var array<int, int>
     */
    public array $enrichmentTargets = [];

    /**
     * The rating keys among {@see $enrichmentTargets} that are shows, whose re-read asks for
     * their preferences too, because a show's own episode order is one.
     *
     * @var array<int, true>
     */
    public array $enrichmentShows = [];

    /**
     * Matched leaf ratingKeys for the opt-in per-leaf enrichment. It stays null when that
     * pass is off, so the walk never builds a 635k-entry array for nothing.
     *
     * @var array<int, true>|null
     */
    public ?array $leafTargets;

    /**
     * The fully read items of the targeted title being synced, keyed by rating key, whose
     * people wait until every item of the title is written. An item written first would win
     * the title alone and write people the next item replaces.
     *
     * @var array<int, array<array-key, mixed>>|null
     */
    public ?array $heldPeople = null;

    /**
     * The sections whose stamps the pipeline compared before it walked them, keyed by section id,
     * which a section that holds a title the change feed named is not. Only such a section may
     * be checked show by show, see {@see PlexSyncService::walkLibrary()}.
     *
     * @var array<string, bool>
     */
    public array $stampHeeded = [];

    public function __construct(public readonly bool $checkFiles, bool $enrichLeaves)
    {
        $this->leafTargets = $enrichLeaves ? [] : null;
    }

    /**
     * Ends the hold on people and returns the items it held.
     *
     * @return array<int, array<array-key, mixed>>
     */
    public function releaseHeldPeople(): array
    {
        $held = $this->heldPeople ?? [];
        $this->heldPeople = null;

        return $held;
    }
}
