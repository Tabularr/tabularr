<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Core\Utils\NameMark;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleListing;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleReason;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleSource;
use App\MediaProcessing\Subtitles\Downloads\SubtitleDownloadAction;
use App\MediaProcessing\Subtitles\Downloads\SubtitleDownloadOutcome;
use App\MediaProcessing\Subtitles\Downloads\SubtitleDownloadRecord;
use App\MediaProcessing\Subtitles\Downloads\SubtitleManagerOffer;
use App\MediaProcessing\Subtitles\Facts\SubtitleContentCheck;
use App\MediaProcessing\Subtitles\Facts\SubtitleRowFacts;
use App\Web\Presenters\NewSubtitleAlerts;
use App\Web\Presenters\NewSubtitlePageRow;
use App\Web\Presenters\NewSubtitlesView;
use App\Web\Services\SubtitleManager\SubtitleAction;
use PHPUnit\Framework\TestCase;
use Tests\Support\Subtitles\SubtitleTextLanguages;

/**
 * Review opens Edit Subtitles on the row's own video, as the approved page shows it, with the
 * subtitle checked and the strip of the row, and Move to Trash opens the Delete dialog locked to
 * Files, so the row's delete never reaches the video beside the subtitle.
 */
final class NewSubtitlePageRowTest extends TestCase
{
    public function testASubtitleFileOpensOnItsVideo(): void
    {
        self::assertSame(
            '/partials/subtitles?file_ids[]=30&opened_ids[]=16&new_subtitle=7',
            self::row(16, null, 30)->reviewUrl(),
        );
    }

    public function testASubtitleFileWhoseVideoIsUnknownOpensOnItsFolder(): void
    {
        self::assertSame(
            '/partials/subtitles?folder_path=%2Fmedia%2Ftv%2FShow&opened_ids[]=16&new_subtitle=7',
            self::row(16, null, null)->reviewUrl(),
        );
    }

    public function testATrackOpensOnItsVideoByItsKey(): void
    {
        self::assertSame(
            '/partials/subtitles?file_ids[]=30&opened_keys[]=embedded%3A30%3Auid%3A1001&new_subtitle=7',
            self::row(30, 2, 30, 'embedded:30:uid:1001')->reviewUrl(),
        );
    }

    public function testBasicSyncOpensWithTheSpeedItNames(): void
    {
        self::assertSame(
            '/partials/subtitles?file_ids[]=30&opened_ids[]=16&new_subtitle=7&speed=23.976_25',
            self::row(16, null, 30)->reviewUrl('23.976_25'),
        );
    }

    /**
     * Text errors and Long lines each open Fix with only the options that repair what they count,
     * so their addresses name the check, and Fix opened without a check names none.
     */
    public function testTextErrorsAndLongLinesNameTheirCheckSoFixOpensWithTheirRepairsOnly(): void
    {
        self::assertSame(
            '/partials/subtitles?file_ids[]=30&opened_ids[]=16&new_subtitle=7&step=fix&check=text_errors',
            self::row(16, null, 30)->reviewUrl(step: SubtitleAction::Fix, check: SubtitleContentCheck::TextErrors),
        );
        self::assertSame(
            '/partials/subtitles?file_ids[]=30&opened_ids[]=16&new_subtitle=7&step=fix&check=long_lines',
            self::row(16, null, 30)->reviewUrl(step: SubtitleAction::Fix, check: SubtitleContentCheck::LongLines),
        );
        self::assertSame(
            '/partials/subtitles?file_ids[]=30&opened_ids[]=16&new_subtitle=7&step=fix',
            self::row(16, null, 30)->reviewUrl(step: SubtitleAction::Fix),
        );
    }

    /**
     * A language alert and May be forced name the values Label's row of the subtitle opens with,
     * and an address that opens another step names none of them.
     */
    public function testALabelAlertNamesTheValuesItsRowOpensWith(): void
    {
        self::assertSame(
            '/partials/subtitles?file_ids[]=30&opened_ids[]=16&new_subtitle=7&step=name&label_language=en',
            self::row(16, null, 30)->reviewUrl(step: SubtitleAction::Label, labelValues: ['language' => 'en']),
        );
        self::assertSame(
            '/partials/subtitles?file_ids[]=30&opened_ids[]=16&new_subtitle=7&step=name&label_role=forced',
            self::row(16, null, 30)->reviewUrl(step: SubtitleAction::Label, labelValues: ['role' => 'forced']),
        );
        self::assertSame(
            '/partials/subtitles?file_ids[]=30&opened_ids[]=16&new_subtitle=7&step=fix',
            self::row(16, null, 30)->reviewUrl(step: SubtitleAction::Fix, labelValues: ['language' => 'en']),
        );
    }

    /** A click on an alert opens the dialog on the step that fixes what it found. */
    public function testAnAlertOpensTheStepThatFixesIt(): void
    {
        self::assertSame(
            '/partials/subtitles?file_ids[]=30&opened_ids[]=16&new_subtitle=7&step=fix',
            self::row(16, null, 30)->reviewUrl(step: SubtitleAction::Fix),
        );
        self::assertSame(
            '/partials/subtitles?file_ids[]=30&opened_ids[]=16&new_subtitle=7&step=sync&speed=23.976_25',
            self::row(16, null, 30)->reviewUrl('23.976_25', step: SubtitleAction::Sync),
        );
    }

    public function testMoveToTrashOpensTheDeleteDialogLockedToTheSubtitleFile(): void
    {
        self::assertSame(
            '/partials/ctx-dialog/trash?files%5B0%5D=16&library_ids=__all__&new_subtitle=7&files_locked=1',
            self::row(16, null, 30)->trashUrl(),
        );
    }

    /**
     * A row a scan listed names the subtitle manager whose history holds its subtitle, not the
     * scan, and offers both requests, because Bazarr calls no trigger after an upload and a
     * download Bazarr 1.5 made without its webhook arrives through a scan too.
     */
    public function testARowAScanListedNamesTheSubtitleManagerWhoseHistoryHoldsItAndOffersBothRequests(): void
    {
        $row = self::row(16, null, 30, download: self::record(SubtitleDownloadAction::Downloaded, 'opensubtitlescom'));

        self::assertSame('Bazarr', $row->managerName());
        self::assertSame('Bazarr downloaded this subtitle from opensubtitlescom with a score of 91.67%.', $row->downloadText()?->sentence());
        self::assertTrue($row->offersReject());
        self::assertTrue($row->offersResync());
    }

    public function testAnUploadAScanListedSaysItWasUploadedInTheSubtitleManager(): void
    {
        $row = self::row(16, null, 30, download: self::record(SubtitleDownloadAction::Uploaded, 'manual'));

        $text = $row->downloadText();
        self::assertNotNull($text);
        self::assertSame('Uploaded in Bazarr', $text->line());
        self::assertSame('Someone uploaded this subtitle in Bazarr, so it has no provider and no score.', $text->sentence());
    }

    /**
     * A subtitle someone uploaded in Bazarr came from no provider, so a blacklist entry keeps
     * nothing from being downloaded again: the row offers Move to Trash and Ask Bazarr to Sync,
     * and not Delete and Blacklist.
     */
    public function testAnUploadOffersNoDeleteAndBlacklistButStillOffersTheSync(): void
    {
        $scanned = self::row(16, null, 30, download: self::record(SubtitleDownloadAction::Uploaded, 'manual'));
        $reported = self::row(16, null, 30, source: NewSubtitleSource::Bazarr, download: self::record(SubtitleDownloadAction::Uploaded, 'manual'));

        self::assertSame([false, true], [$scanned->offersReject(), $scanned->offersResync()]);
        self::assertSame([false, true], [$reported->offersReject(), $reported->offersResync()]);
    }

    /** A row a scan listed whose subtitle no subtitle manager's history holds offers neither request. */
    public function testARowAScanListedThatNoHistoryHoldsOffersNoRequest(): void
    {
        $notListed = new SubtitleDownloadRecord('hash', SubtitleDownloadOutcome::NotListed, '', null, [], [], null, 1, '2026-11-30 10:00:00', null, 2, 'bazarr');

        self::assertSame([false, false], [self::row(16, null, 30)->offersReject(), self::row(16, null, 30)->offersResync()]);
        self::assertSame([false, false], [self::row(16, null, 30, download: $notListed)->offersReject(), self::row(16, null, 30, download: $notListed)->offersResync()]);
    }

    /**
     * The tooltip of a row whose Bazarr read waits says that the row names the provider and the
     * score if Bazarr downloaded the subtitle, because "when" read as the time of the download.
     */
    public function testTheWaitingTooltipSaysTheRowNamesTheProviderIfBazarrDownloadedTheSubtitle(): void
    {
        $sentence = self::row(16, null, 30, '', NewSubtitleSource::Bazarr)->downloadWaitSentence();

        self::assertStringContainsString('names the provider and the score if Bazarr downloaded the subtitle.', $sentence);
        self::assertStringNotContainsString('score when', $sentence);
    }

    /**
     * A row whose last read no subtitle manager answered says so, and when Tabularr asks again,
     * because the hourglass alone looked the same for as long as Bazarr kept failing.
     */
    public function testARowNoSubtitleManagerAnsweredSaysSoAndWhenTabularrAsksAgain(): void
    {
        $waiting = self::row(16, null, 30, '', NewSubtitleSource::Bazarr);
        $failed = new NewSubtitlePageRow($waiting->listing, $waiting->status, '', 'en', 'English', false, false, false, '', '', $waiting->alerts, videoId: 30, downloadOwed: true, downloadAgainAt: '2026-12-03 12:05:00');

        self::assertSame('Bazarr', $failed->downloadWaitLine(), 'The line is as short as the hourglass line, because it sits beside the time.');
        self::assertSame(NameMark::fromStars('Tabularr could not read Bazarr\'s history for this subtitle the last time it asked, so it asks again at 12:05 PM. The *Events* page says why.'), $failed->downloadAgainSentence('12:05 PM'));
        self::assertTrue($failed->downloadFailed());
        self::assertFalse((new NewSubtitlePageRow($waiting->listing, $waiting->status, '', 'en', 'English', false, false, false, '', '', $waiting->alerts, downloadOwed: true))->downloadFailed());
    }

    /**
     * The Video cell says which of the group's videos the subtitle belongs to: an episode by its
     * number over its title, and a movie by its edition over its release, or its release alone.
     */
    public function testTheVideoCellNamesTheEpisodeOrTheMoviesVideo(): void
    {
        $episode = self::row(16, null, 30);
        self::assertSame(['S01E01', 'Pilot'], new NewSubtitlePageRow($episode->listing, NewSubtitlesView::Waiting, 'Pilot', 'en', 'English', false, false, false, '', '', $episode->alerts, videoEdition: 'Extended Cut', videoRelease: 'WEBDL-1080p')->videoLines());

        $movie = new NewSubtitleListing(7, 16, null, 'Film (2020).en.srt', '/media/movies/Film (2020).en.srt', NewSubtitleSource::Scan, NewSubtitleReason::New, '2026-11-28 10:00:00', null, 1, 'Film', 2020, 'movie', null, null);
        $row = static fn(string $edition, string $release): NewSubtitlePageRow => new NewSubtitlePageRow($movie, NewSubtitlesView::Waiting, '', 'en', 'English', false, false, false, '', '', $episode->alerts, videoEdition: $edition, videoRelease: $release);
        self::assertSame(['Extended Cut', 'Bluray-1080p'], $row('Extended Cut', 'Bluray-1080p')->videoLines());
        self::assertSame(['Bluray-1080p', ''], $row('', 'Bluray-1080p')->videoLines());
        self::assertSame(['Bluray-1080p', ''], $row('', 'Bluray-1080p')->withJustMarked()->videoLines(), 'A row a mark answers with keeps its video.');
    }

    private static function record(SubtitleDownloadAction $action, string $provider): SubtitleDownloadRecord
    {
        return new SubtitleDownloadRecord('hash', SubtitleDownloadOutcome::Found, $provider, $action === SubtitleDownloadAction::Uploaded ? 100.0 : 91.67, [], [], $action, 1, '2026-11-30 10:00:00', null, 2, 'bazarr');
    }

    private static function row(int $fileId, ?int $track, ?int $videoId, string $trackKey = '', NewSubtitleSource $source = NewSubtitleSource::Scan, ?SubtitleDownloadRecord $download = null): NewSubtitlePageRow
    {
        $listing = new NewSubtitleListing(7, $fileId, $track, 'Show - S01E01.en.srt', '/media/tv/Show/Show - S01E01.en.srt', $source, NewSubtitleReason::New, '2026-11-28 10:00:00', null, 1, 'Show', 2020, 'series', 1, 1);

        return new NewSubtitlePageRow($listing, NewSubtitlesView::Waiting, '', 'en', 'English', false, false, false, '', $trackKey, NewSubtitleAlerts::of(NewSubtitleReason::New, SubtitleRowFacts::describe(null, null, null, language: SubtitleTextLanguages::english())), videoId: $videoId, download: $download, asksManager: SubtitleManagerOffer::offers($listing, $download));
    }
}
