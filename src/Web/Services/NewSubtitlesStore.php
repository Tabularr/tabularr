<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleCounts;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleFilter;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleLanguageCount;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleListing;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleSelection;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleSelectionCounts;
use App\MediaProcessing\Subtitles\Checks\SubtitleCheckKind;
use App\MediaProcessing\Subtitles\Checks\SubtitleChecks;
use App\Web\Presenters\NewSubtitlesQuery;
use App\Web\Presenters\NewSubtitlesSelection;

/**
 * The one place the New Subtitles page reads and changes the store of subtitle checks through,
 * which turns the page's own query and selection into the store's filter and selection, so the
 * page's views and controller name no method of {@see SubtitleChecks} themselves.
 */
readonly class NewSubtitlesStore
{
    public function __construct(
        private SubtitleChecks $checks,
    ) {}

    /**
     * The settings that decide which filter groups the toolbar shows, with Languages to List
     * as lower case codes. `listNoLanguage` is List Subtitles with No Language, and
     * `showsLanguage` says whether the toolbar shows its Language filter, as
     * {@see \App\MediaProcessing\Subtitles\Checks\NewSubtitleSettings::showsLanguageFilter()} says.
     *
     * @return array{listing: bool, languages: list<string>, listNoLanguage: bool, showsLanguage: bool, listEmbedded: bool}
     */
    public function settings(): array
    {
        $settings = $this->checks->settings();

        return [
            'listing' => $settings->listing,
            'languages' => array_values(array_map(strtolower(...), $settings->languages)),
            'listNoLanguage' => $settings->listNoLanguage,
            'showsLanguage' => $settings->showsLanguageFilter(),
            'listEmbedded' => $settings->listEmbedded,
        ];
    }

    /** @return Result<list<NewSubtitleListing>> */
    public function listings(NewSubtitlesQuery $query, int $limit, int $offset): Result
    {
        return $this->checks->listings(self::filter($query), $limit, $offset, $query->order);
    }

    /** @return Result<int> */
    public function count(NewSubtitlesQuery $query): Result
    {
        return $this->checks->count(self::filter($query));
    }

    /**
     * The counts in the status menu, by status, which the query's own status does not narrow.
     *
     * @return Result<array{waiting: int, checked: int, ignored: int}>
     */
    public function statusCounts(NewSubtitlesQuery $query): Result
    {
        $counts = $this->checks->statusCounts(self::filter($query));
        if ($counts->isFailure()) {
            return $counts;
        }
        $value = $counts->getValue();
        if (!$value instanceof NewSubtitleCounts) {
            return Result::unexpectedValueFailure(NameMark::fromStars('The status counts of *New Subtitles* are not counts.'));
        }

        return Result::successWithArray(['waiting' => $value->waiting, 'checked' => $value->checked, 'ignored' => $value->ignored]);
    }

    /**
     * How many subtitles that wait and match the query's filters were listed at `$since` or
     * later, other than the rows `$exceptIds` names.
     *
     * @param list<int> $exceptIds
     * @return Result<int>
     */
    public function waitingListedSince(NewSubtitlesQuery $query, string $since, array $exceptIds): Result
    {
        return $this->checks->waitingListedSince(self::filter($query), $since, $exceptIds);
    }

    /**
     * The languages of the list, most rows first, as lower case codes with `none` for a subtitle
     * that names no language, which the query's own languages do not narrow.
     *
     * @return Result<list<array{code: string, count: int}>>
     */
    public function languageCounts(NewSubtitlesQuery $query): Result
    {
        $counts = $this->checks->languageCounts(self::filter($query));
        if ($counts->isFailure()) {
            return $counts;
        }
        $languages = [];
        foreach ($counts->getValue() as $language) {
            if ($language instanceof NewSubtitleLanguageCount) {
                $languages[] = ['code' => $language->code === null ? NewSubtitleFilter::NO_LANGUAGE : strtolower($language->code), 'count' => $language->count];
            }
        }

        return Result::successWithArray($languages);
    }

    /**
     * How many rows of the query's status and filters show each kind of alert, by the kind's
     * value, with `all` for every row, which the query's own kind does not narrow.
     *
     * @return Result<array<string, int>>
     */
    public function alertCounts(NewSubtitlesQuery $query): Result
    {
        return $this->checks->alertCounts(self::filter($query));
    }

    /**
     * How many subtitles a selection holds, and how many of them are files and tracks.
     *
     * @return Result<array{subtitles: int, files: int, tracks: int}>
     */
    public function selectionCounts(NewSubtitlesSelection $selection): Result
    {
        $counts = $this->checks->selectionCounts(self::selection($selection));
        if ($counts->isFailure()) {
            return $counts;
        }
        $value = $counts->getValue();
        if (!$value instanceof NewSubtitleSelectionCounts) {
            return Result::unexpectedValueFailure(NameMark::fromStars('The selection counts of *New Subtitles* are not counts.'));
        }

        return Result::successWithArray(['subtitles' => $value->subtitles(), 'files' => $value->files, 'tracks' => $value->tracks]);
    }

    /** @return Result<int> How many rows are now checked. */
    public function markChecked(NewSubtitlesSelection $selection, SubtitleCheckKind $kind): Result
    {
        return $this->checks->markSelectionChecked(self::selection($selection), $kind);
    }

    /** @return Result<int> How many rows it ignored. */
    public function ignore(NewSubtitlesSelection $selection): Result
    {
        return $this->checks->ignore(self::selection($selection));
    }

    /** @return Result<int> How many rows it listed on Waiting again. */
    public function stopIgnoring(NewSubtitlesSelection $selection): Result
    {
        return $this->checks->stopIgnoring(self::selection($selection));
    }

    /**
     * The `media_files` ids of the live subtitle files in a selection, never a track.
     *
     * @return Result<list<int>>
     */
    public function trashFileIds(NewSubtitlesSelection $selection): Result
    {
        return $this->checks->trashFileIds(self::selection($selection));
    }

    /**
     * @param list<int> $ids
     * @return Result<list<NewSubtitleListing>>
     */
    public function listingsByIds(array $ids): Result
    {
        return $this->checks->listingsByIds($ids);
    }

    /**
     * @param list<int> $mediaFileIds
     * @return Result<list<NewSubtitleListing>>
     */
    public function listingsOfFiles(array $mediaFileIds): Result
    {
        return $this->checks->listingsOfFiles($mediaFileIds);
    }

    /**
     * When each ignored row among these was ignored, by row id.
     *
     * @param list<NewSubtitleListing> $rows
     * @return array<int, string>
     */
    public function ignoredAt(array $rows): array
    {
        $ignored = [];
        foreach ($rows as $row) {
            if ($row->ignoredAt !== null) {
                $ignored[$row->id] = $row->ignoredAt;
            }
        }

        return $ignored;
    }

    /** @return Result<int> */
    public function waitingCount(): Result
    {
        return $this->checks->waitingCount();
    }

    /** The store's filter of the page's query, whose keys are the store's own. */
    private static function filter(NewSubtitlesQuery $query): NewSubtitleFilter
    {
        return NewSubtitleFilter::fromInput($query->fields());
    }

    private static function selection(NewSubtitlesSelection $selection): NewSubtitleSelection
    {
        return $selection->matching !== null
            ? NewSubtitleSelection::matching(self::filter($selection->matching))
            : NewSubtitleSelection::ids($selection->ids);
    }
}
