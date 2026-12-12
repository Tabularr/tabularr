<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\MediaProcessing\Subtitles\Checks\NewSubtitleListing;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleReason;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleSource;
use App\MediaProcessing\Subtitles\Downloads\SubtitleDownloadAction;
use App\MediaProcessing\Subtitles\Downloads\SubtitleDownloadOutcome;
use App\MediaProcessing\Subtitles\Downloads\SubtitleDownloadRecord;
use App\MediaProcessing\Subtitles\Downloads\SubtitleManagerOffer;
use App\MediaProcessing\Subtitles\Downloads\SubtitleManagerRequest;
use App\MediaProcessing\Subtitles\Downloads\SubtitleManagerRequestAction;
use App\MediaProcessing\Subtitles\Downloads\SubtitleManagerRequestState;
use App\MediaProcessing\Subtitles\Facts\SubtitleComparison;
use App\MediaProcessing\Subtitles\Facts\SubtitleContentFacts;
use App\MediaProcessing\Subtitles\Facts\SubtitleRowFacts;
use App\MediaProcessing\Subtitles\Speech\SpeechCheck;
use App\MediaProcessing\Subtitles\Timing\SubtitleSpeed;
use App\MediaProcessing\Subtitles\Timing\SubtitleTimingMatch;
use App\MediaProcessing\Subtitles\Timing\SubtitleTimingMethod;
use App\Web\Presenters\NewSubtitleAlerts;
use App\Web\Presenters\NewSubtitlePageRow;
use App\Web\Presenters\NewSubtitlesView;
use DOMDocument;
use DOMElement;
use DOMXPath;
use PHPUnit\Framework\TestCase;
use Tests\Support\Speech\SpeechCheckExamples;
use Tests\Support\Subtitles\SubtitleTextLanguages;

/**
 * The tooltip of each button of a New Subtitles row, Review, Checked, Move to Trash, Delete and
 * Blacklist, Sync to Audio, Check Against Audio, Ask Bazarr to Sync, Still Fits the Video, Basic
 * Sync, Compare, and Stop Ignoring, of the row's Always Check Against Audio link, and of the strip
 * of Edit Subtitles, Ask Bazarr to Sync and Still Fits the Video, is a whole sentence that ends
 * with a period, as the tooltips of the alerts and of the buttons that are turned off do. The copy
 * button's tooltip ends with the subtitle's path, which a period would read as part of.
 */
final class NewSubtitleButtonTooltipsTest extends TestCase
{
    private const string ROW = __DIR__ . '/../../../../src/Web/Views/partials/new-subtitles-row.php';
    private const string STRIP = __DIR__ . '/../../../../src/Web/Views/partials/new-subtitles-strip.php';

    public function testTheButtonsOfARowEndTheirTooltipsWithAPeriod(): void
    {
        $row = self::render(self::ROW, ['pageRow' => self::pageRow(null), 'dateFormatter' => null]);

        self::assertSame([
            'Ask Bazarr to delete this subtitle, blacklist it, and search for another.',
            'Play this subtitle with its video in Edit Subtitles.',
            'Move this subtitle file to the trash.',
            'Mark this subtitle as checked, which takes it off Waiting.',
            'Check the lines against the audio of the video in the background.',
        ], [
            self::tooltip($row, '//button[@data-row-action="blacklist"]'),
            self::tooltip($row, '//button[@data-row-action="review"]'),
            self::tooltip($row, '//button[@data-row-action="trash"]'),
            self::tooltip($row, '//button[@data-row-action="mark-checked"]'),
            self::tooltip($row, '//button[@data-row-action="check-speech"]'),
        ]);

        $synced = self::render(self::ROW, ['pageRow' => self::pageRow(SpeechCheckExamples::late(2_300)), 'dateFormatter' => null]);
        self::assertSame('Open Edit Subtitles on Sync to Audio.', self::tooltip($synced, '//button[@data-row-action="speech-sync"]'));
    }

    public function testTheRowsOtherButtonsAndItsLinkEndTheirTooltipsWithAPeriod(): void
    {
        $listing = new NewSubtitleListing(8, 108, null, 'Show - S01E08.en.srt', '/media/tv/Show/Show - S01E08.en.srt', NewSubtitleSource::Scan, NewSubtitleReason::VideoChanged, '2026-11-28 10:00:00', null, 1, 'Show', 2020, 'series', 1, 8);
        $download = new SubtitleDownloadRecord('hash', SubtitleDownloadOutcome::Found, 'opensubtitlescom', 91.67, [], [], SubtitleDownloadAction::Downloaded, 1, '2026-11-30 10:00:00', null, 2, 'bazarr');
        $comparison = SubtitleComparison::of(new SubtitleTimingMatch(true, SubtitleTimingMethod::Text, 2_300, SubtitleSpeed::None, 412, 450, 430, 0.85), 'English (track 2)', 'track:text:order:2', 5);
        $alerts = NewSubtitleAlerts::of(NewSubtitleReason::VideoChanged, SubtitleRowFacts::describe(new SubtitleContentFacts(400, 60_000, 2_522_000, 0, '', ''), 2_580_000, 23.976, comparison: $comparison, language: SubtitleTextLanguages::english()));
        $synced = new SubtitleManagerRequest(3, 8, 108, SubtitleManagerRequestAction::Resync, SubtitleManagerRequestState::Done, 1_764_000_000, 1_764_000_060, 'Bazarr synced this subtitle with the sound of its video.', 0, null, true);
        $row = static fn(NewSubtitlesView $status, ?SubtitleManagerRequest $request): string => self::render(self::ROW, ['pageRow' => new NewSubtitlePageRow(
            $listing,
            $status,
            '',
            'en',
            'English',
            false,
            false,
            false,
            '',
            '',
            $alerts,
            ignoredAt: $status === NewSubtitlesView::Ignored ? '2026-11-29 10:00:00' : null,
            videoId: 30,
            download: $download,
            request: $request,
            asksManager: SubtitleManagerOffer::offers($listing, $download),
            offersSpeechCheck: true,
            speechHint: true,
            managerConnected: true,
        ), 'dateFormatter' => null]);
        $waiting = $row(NewSubtitlesView::Waiting, null);
        $compared = $row(NewSubtitlesView::Waiting, $synced);

        self::assertSame([
            'Ask Bazarr to sync this subtitle with the sound of its video, which takes about a minute.',
            'Mark this subtitle as still fitting the changed video.',
            'Open Edit Subtitles on Basic Sync with the lines moved 2.3 seconds later filled in.',
            'Open the setting that checks every new subtitle against the audio by itself.',
            "Compare the subtitle before and after Bazarr's sync.",
            'List this subtitle on Waiting again.',
        ], [
            self::tooltip($waiting, '//button[@data-row-action="ask-sync"]'),
            self::tooltip($waiting, '//button[@data-row-action="still-in-sync"]'),
            self::tooltip($waiting, '//button[contains(normalize-space(.), "Basic Sync")]'),
            self::tooltip($waiting, '//a[contains(@class, "ns-speech-hint")]'),
            self::tooltip($compared, '//button[@data-row-action="compare-sync"]'),
            self::tooltip($row(NewSubtitlesView::Ignored, null), '//button[@data-row-action="stop-ignoring"]'),
        ]);
        self::assertSame('Copy the full path: /media/tv/Show/Show - S01E08.en.srt', self::tooltip($waiting, '//*[starts-with(@data-tooltip, "Copy the full path")]'), 'A period right after a path would read as part of the file name.');
    }

    public function testTheStripsAskBazarrToSyncAndStillFitsTheVideoEndTheirTooltipsWithAPeriod(): void
    {
        $strip = self::render(self::STRIP, ['newSubtitleId' => 8, 'alerts' => [], 'waiting' => true, 'stillInSync' => true, 'manager' => 'Bazarr', 'offersResync' => true]);

        self::assertSame('Ask Bazarr to sync this subtitle with the sound of its video, which takes about a minute.', self::tooltip($strip, '//button[@data-strip-ask="resync"]'));
        self::assertSame('Mark this subtitle as still fitting the changed video.', self::tooltip($strip, '//button[contains(normalize-space(.), "Still Fits the Video")]'));
    }

    /** A waiting row that Bazarr downloaded, which offers Delete and Blacklist and, without a check, Check Against Audio. */
    private static function pageRow(?SpeechCheck $speech): NewSubtitlePageRow
    {
        $listing = new NewSubtitleListing(8, 108, null, 'Show - S01E08.en.srt', '/media/tv/Show/Show - S01E08.en.srt', NewSubtitleSource::Scan, NewSubtitleReason::New, '2026-11-28 10:00:00', null, 1, 'Show', 2020, 'series', 1, 8);
        $download = new SubtitleDownloadRecord('hash', SubtitleDownloadOutcome::Found, 'opensubtitlescom', 91.67, [], [], SubtitleDownloadAction::Downloaded, 1, '2026-11-30 10:00:00', null, 2, 'bazarr');
        $alerts = NewSubtitleAlerts::of(NewSubtitleReason::New, SubtitleRowFacts::describe(new SubtitleContentFacts(400, 60_000, 2_522_000, 0, '', ''), 2_580_000, 23.976, language: SubtitleTextLanguages::english()), $speech);

        return new NewSubtitlePageRow($listing, NewSubtitlesView::Waiting, '', 'en', 'English', false, false, false, '', '', $alerts, videoId: 30, download: $download, asksManager: SubtitleManagerOffer::offers($listing, $download), speech: $speech, offersSpeechCheck: $speech === null, managerConnected: true);
    }

    private static function tooltip(string $html, string $query): string
    {
        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="utf-8"?><body>' . $html . '</body>');
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $found = (new DOMXPath($document))->query($query);
        $button = $found === false ? null : $found->item(0);
        self::assertInstanceOf(DOMElement::class, $button, 'The view draws no ' . $query . '.');

        return $button->getAttribute('data-tooltip');
    }

    /**
     * @param array<string, mixed> $variables
     */
    private static function render(string $view, array $variables): string
    {
        extract($variables, EXTR_SKIP);
        ob_start();
        include $view;

        return (string) ob_get_clean();
    }
}
