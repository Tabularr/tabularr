<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Config\Config;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleAlertKind;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleFilter;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleListing;
use App\MediaProcessing\Subtitles\Checks\NewSubtitlesNotifier;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleSource;
use App\MediaProcessing\Subtitles\Checks\SubtitleCheckKind;
use App\MediaProcessing\Subtitles\Speech\SpeechCheckSetting;
use App\Web\Presenters\NewSubtitlePageRow;
use App\Web\Presenters\NewSubtitlesQuery;
use App\Web\Presenters\NewSubtitlesSelection;

/**
 * What the New Subtitles page shows and what its buttons do, through {@see NewSubtitlesStore}.
 *
 * A failed read is logged and shown as an error line, and a failed count reads as zero, which
 * hides the top bar link until the next change refreshes it. Every change tells the other open
 * pages through {@see NewSubtitlesNotifier}.
 */
readonly class NewSubtitlesPage
{
    /** How many languages have a button of their own, before the More menu takes the rest. */
    public const int LANGUAGE_BUTTONS = 3;

    public function __construct(
        private NewSubtitlesStore $store,
        private NewSubtitleRows $rows,
        private NewSubtitlesNotifier $notifier,
        private LanguageUtils $languageUtils,
        private ResultHandler $resultHandler,
        private Config $config,
    ) {}

    /**
     * One page of the rows the query matches, with the status menu's counts, the languages of
     * the list, the items of the Alerts menu without their counts, which
     * {@see self::alertChoice()} says, the settings that decide which filter groups the
     * toolbar shows, and `drawnAt`, the time before the rows were read, from which
     * {@see self::arrivedSince()} counts.
     *
     * @return array{rows: list<NewSubtitlePageRow>, counts: array{all: int, waiting: int, checked: int, ignored: int}, total: int, selectable: int, page: int, pages: int, listing: bool, showsOrigin: bool, showsLanguage: bool, languages: list<string>, moreLanguages: list<string>, languageNames: array<string, string>, alerts: list<array{value: string, label: string, count: int|null, title: string}>, error: string, drawnAt: string}
     */
    public function page(NewSubtitlesQuery $query): array
    {
        $drawnAt = DbClock::now();
        $settings = $this->store->settings();
        $total = $this->count($this->store->count($query));
        $pages = max(1, (int) ceil($total / $query->perPage));
        $shown = $query->withPage(min($query->page, $pages));
        $listings = $this->store->listings($shown, $shown->perPage, $shown->offset())->log($this->resultHandler, __METHOD__);
        $counts = $this->statusCounts($query);
        $languageCounts = $this->store->languageCounts($query)->log($this->resultHandler, __METHOD__);
        $codes = self::languageOrder(
            array_map(static fn(array $language): string => $language['code'], $languageCounts->isSuccess() ? $languageCounts->getValue() : []),
            $settings['listNoLanguage'],
        );
        $rows = $listings->isSuccess() ? $listings->getValue() : [];

        return [
            'rows' => $this->rows->rows($rows, $this->store->ignoredAt($rows)),
            'counts' => $counts,
            'total' => $total,
            'selectable' => $query->isSelectable() ? $counts['waiting'] : 0,
            'page' => $shown->page,
            'pages' => $pages,
            'listing' => $settings['listing'],
            'showsOrigin' => $settings['listEmbedded'],
            'showsLanguage' => $settings['showsLanguage'],
            'languages' => array_slice($codes, 0, self::LANGUAGE_BUTTONS),
            'moreLanguages' => array_slice($codes, self::LANGUAGE_BUTTONS),
            'languageNames' => $this->languageNames([...$codes, ...$query->languages]),
            'alerts' => self::alertChoice($query),
            'error' => $listings->isFailure() ? ReaderMessage::of($listings) : '',
            'drawnAt' => $drawnAt,
        ];
    }

    /**
     * The items of the Alerts menu the list draws: All, and the kind chosen, each without a count.
     * Counting the kinds of alert reads the kinds of every row of the status, a few tenths of a
     * second on a large library, so the list leaves it out and the menu asks for
     * {@see self::alertMenu()} once it is drawn, which nobody waits for, and which reads every count
     * anew, so none is stale. A kind the address names that is no kind of alert is left out, as the
     * filter leaves it out.
     *
     * @return list<array{value: string, label: string, count: null, title: string}>
     */
    public static function alertChoice(NewSubtitlesQuery $query): array
    {
        $items = [['value' => '', 'label' => 'All', 'count' => null, 'title' => 'Every subtitle, whatever its alerts say.']];
        $kind = NewSubtitleAlertKind::tryFrom($query->alert);
        if ($kind !== null) {
            $items[] = ['value' => $kind->value, 'label' => $kind->label(), 'count' => null, 'title' => $kind->description()];
        }

        return $items;
    }

    /**
     * The items of the Alerts menu: All, with every row of the status and the other filters, and
     * then every kind of alert, in the order of {@see NewSubtitleAlertKind}, with the count of
     * those rows that show it. A kind no row shows stays in the menu with its 0 and is drawn
     * muted, as the Subtitle Manager's kind chips draw theirs, so a check such as Reads as Another
     * Language never seems to be gone when no subtitle reads as another language. A failed count
     * is logged and offers All and the kind chosen, because counts of 0 would say that no row holds
     * a kind when nobody knows.
     *
     * @return list<array{value: string, label: string, count: int, title: string}>
     */
    public function alertMenu(NewSubtitlesQuery $query): array
    {
        $read = $this->store->alertCounts($query)->log($this->resultHandler, __METHOD__);
        $counts = $read->isSuccess() ? $read->getValue() : null;
        $items = [['value' => '', 'label' => 'All', 'count' => $counts['all'] ?? 0, 'title' => 'Every subtitle, whatever its alerts say.']];
        foreach (NewSubtitleAlertKind::cases() as $kind) {
            if ($counts !== null || $query->alert === $kind->value) {
                $items[] = ['value' => $kind->value, 'label' => $kind->label(), 'count' => $counts[$kind->value] ?? 0, 'title' => $kind->description()];
            }
        }

        return $items;
    }

    /**
     * How many subtitles that wait and match the query's filters were listed at the time a page
     * was drawn or later, leaving out the rows the page shows, which the page says arrived when
     * it holds a selection and so is not drawn again. Checked and Ignored list no subtitle that
     * waits, so they count none. A failed read is logged and counts none.
     *
     * @param list<int> $shownIds
     */
    public function arrivedSince(NewSubtitlesQuery $query, string $drawnAt, array $shownIds): int
    {
        if (!$query->isSelectable()) {
            return 0;
        }

        return $this->count($this->store->waitingListedSince($query, $drawnAt, $shownIds));
    }

    /**
     * How many of the subtitles {@see self::arrivedSince()} counts land on the query's page now,
     * which a drawing of that page shows, so a list of more than one page says how many of them
     * Show Them brings onto the page that is shown and how many land on other pages. A failed
     * read is logged and counts none.
     *
     * @param list<int> $shownIds
     */
    public function arrivedOnPage(NewSubtitlesQuery $query, string $drawnAt, array $shownIds): int
    {
        if (!$query->isSelectable()) {
            return 0;
        }
        $pages = max(1, (int) ceil($this->count($this->store->count($query)) / $query->perPage));
        $shown = $query->withPage(min($query->page, $pages));
        $listings = $this->store->listings($shown, $shown->perPage, $shown->offset())->log($this->resultHandler, __METHOD__);
        if ($listings->isFailure()) {
            return 0;
        }

        return count(array_filter(
            $listings->getValue(),
            static fn(NewSubtitleListing $listing): bool => $listing->isWaiting() && strcmp($listing->listedAt, $drawnAt) >= 0 && !in_array($listing->id, $shownIds, true),
        ));
    }

    /**
     * The order of the Language filter's buttons: No language first while List Subtitles with No
     * Language is on, whether or not a subtitle without a language waits yet, so a person always
     * finds it in the same place, then the languages of the list as their counts order them. While
     * the setting is off, the codes keep the order of their counts, so subtitles without a language
     * that an earlier setting listed can still be filtered.
     *
     * @param list<string> $codes the list's language codes, most subtitles first, with `none` for no language
     * @return list<string>
     */
    public static function languageOrder(array $codes, bool $listNoLanguage): array
    {
        if (!$listNoLanguage) {
            return $codes;
        }

        return [NewSubtitleFilter::NO_LANGUAGE, ...array_values(array_filter($codes, static fn(string $code): bool => $code !== NewSubtitleFilter::NO_LANGUAGE))];
    }

    /**
     * The counts of the status menu under the query's filters, which its own status does not
     * narrow. A failed read is logged and reads as zero.
     *
     * @return array{all: int, waiting: int, checked: int, ignored: int}
     */
    public function statusCounts(NewSubtitlesQuery $query): array
    {
        $read = $this->store->statusCounts($query)->log($this->resultHandler, __METHOD__);
        $counts = $read->isSuccess() ? $read->getValue() : ['waiting' => 0, 'checked' => 0, 'ignored' => 0];

        return ['all' => $counts['waiting'] + $counts['checked'] + $counts['ignored'], ...$counts];
    }

    /**
     * The rows with these ids as the page draws them now.
     *
     * @param list<int> $ids
     * @return list<NewSubtitlePageRow>
     */
    public function rowsByIds(array $ids, bool $readMissing = false): array
    {
        $listings = $this->store->listingsByIds($ids)->log($this->resultHandler, __METHOD__);
        if ($listings->isFailure()) {
            return [];
        }
        $rows = $listings->getValue();

        return $readMissing
            ? $this->rows->readMissing($rows, $this->store->ignoredAt($rows))
            : $this->rows->rows($rows, $this->store->ignoredAt($rows));
    }

    /**
     * Asks for a check of the subtitles of these rows against the speech of their videos, for
     * Check Against Audio, and answers how many were asked.
     *
     * @param list<int> $ids
     * @return Result<int>
     */
    public function askSpeech(array $ids): Result
    {
        $listings = $this->store->listingsByIds($ids)->log($this->resultHandler, __METHOD__);
        if ($listings->isFailure()) {
            return Result::databaseFailure('Could not read the subtitles')->withCause($listings);
        }

        return $this->rows->askSpeech($listings->getValue());
    }

    /**
     * Asks for a check against the speech of the subtitle file Bazarr just downloaded, when
     * Check Subtitles from Bazarr Against the Audio and List New Subtitles are on, whatever
     * Check New Subtitles Against the Audio says. A file with no row of Bazarr's is left as it is.
     *
     * @return Result<int> How many were asked.
     */
    public function askSpeechForBazarr(int $mediaFileId): Result
    {
        if (!$this->config->settingBool(SpeechCheckSetting::BAZARR_CHECK)) {
            return Result::successWithInt(0, '', LogLevel::Debug);
        }
        $listings = array_values(array_filter(
            $this->listingsOfFiles([$mediaFileId]),
            static fn(NewSubtitleListing $listing): bool => $listing->source === NewSubtitleSource::Bazarr && $listing->trackNumber === null,
        ));

        return $listings === [] ? Result::successWithInt(0, '', LogLevel::Debug) : $this->rows->askSpeech($listings, false);
    }

    /**
     * The rows of these subtitle files and of the tracks inside these videos, whether they wait or
     * not, which Edit Subtitles walks through.
     *
     * @param list<int> $mediaFileIds
     * @return list<NewSubtitleListing>
     */
    public function listingsOfFiles(array $mediaFileIds): array
    {
        $listings = $this->store->listingsOfFiles($mediaFileIds)->log($this->resultHandler, __METHOD__);

        return $listings->isSuccess() ? $listings->getValue() : [];
    }

    /**
     * The rows among `$ids` that still wait, in the order of `$ids`.
     *
     * @param list<int> $ids
     * @return list<int>
     */
    public function waitingAmong(array $ids): array
    {
        $listings = $this->store->listingsByIds($ids)->log($this->resultHandler, __METHOD__);
        if ($listings->isFailure()) {
            return [];
        }
        $waiting = [];
        foreach ($listings->getValue() as $listing) {
            if ($listing->isWaiting()) {
                $waiting[$listing->id] = true;
            }
        }

        return array_values(array_filter($ids, static fn(int $id): bool => isset($waiting[$id])));
    }

    /** How many subtitles wait, which the top bar shows while it is above zero and listing is on. */
    public function topbarCount(): int
    {
        return $this->store->settings()['listing'] ? $this->count($this->store->waitingCount()) : 0;
    }

    /**
     * How many subtitles a selection holds, and how many of them are files and tracks.
     *
     * @return array{subtitles: int, files: int, tracks: int}
     */
    public function selectionCounts(NewSubtitlesSelection $selection): array
    {
        $counts = $this->store->selectionCounts($selection)->log($this->resultHandler, __METHOD__);

        return $counts->isSuccess() ? $counts->getValue() : ['subtitles' => 0, 'files' => 0, 'tracks' => 0];
    }

    /**
     * Marks a selection as checked, or as still fitting a video that changed.
     *
     * @return Result<int> How many rows it marked.
     */
    public function mark(NewSubtitlesSelection $selection, SubtitleCheckKind $kind): Result
    {
        return $this->changed($this->store->markChecked($selection, $kind)->log($this->resultHandler, __METHOD__), $selection->ids);
    }

    /** @return Result<int> How many rows it ignored. */
    public function ignore(NewSubtitlesSelection $selection): Result
    {
        return $this->changed($this->store->ignore($selection)->log($this->resultHandler, __METHOD__), ignoredIds: $selection->ids);
    }

    /** @return Result<int> How many rows it listed on Waiting again. */
    public function stopIgnoring(NewSubtitlesSelection $selection): Result
    {
        return $this->changed($this->store->stopIgnoring($selection)->log($this->resultHandler, __METHOD__));
    }

    /**
     * The `media_files` ids of the subtitle files in a selection, which Move to Trash passes to
     * the Delete dialog.
     *
     * @return list<int>
     */
    public function trashFileIds(NewSubtitlesSelection $selection): array
    {
        $ids = $this->store->trashFileIds($selection)->log($this->resultHandler, __METHOD__);

        return $ids->isSuccess() ? $ids->getValue() : [];
    }

    /**
     * The listing of one row, for Edit Subtitles' strip.
     */
    public function listing(int $id): ?NewSubtitleListing
    {
        $rows = $this->store->listingsByIds([$id])->log($this->resultHandler, __METHOD__);

        return $rows->isSuccess() ? ($rows->getValue()[0] ?? null) : null;
    }

    /**
     * The name of each language code, such as English for `en`, and No language for `none`.
     *
     * @param list<string> $codes
     * @return array<string, string>
     */
    private function languageNames(array $codes): array
    {
        $names = [];
        foreach ($codes as $code) {
            $name = $code === 'none' ? 'No language' : $this->languageUtils->displayName($code);
            $names[$code] = $name !== '' ? $name : strtoupper($code);
        }

        return $names;
    }

    /**
     * Tells every open page of the change, naming the rows a mark marked as checked and the rows
     * Ignore ignored, which a page that shows them draws as checked or ignored at once.
     *
     * @param Result<int> $changed
     * @param list<int> $checkedIds
     * @param list<int> $ignoredIds
     * @return Result<int>
     */
    private function changed(Result $changed, array $checkedIds = [], array $ignoredIds = []): Result
    {
        if ($changed->isSuccess()) {
            $this->notifier->changed($checkedIds, $ignoredIds);
        }

        return $changed;
    }

    /** @param Result<int> $count */
    private function count(Result $count): int
    {
        $count->log($this->resultHandler, __METHOD__);

        return $count->isSuccess() ? $count->getValue() : 0;
    }
}
