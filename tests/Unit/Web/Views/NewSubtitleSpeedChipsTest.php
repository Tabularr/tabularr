<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\MediaProcessing\Subtitles\Checks\NewSubtitleListing;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleReason;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleSource;
use App\MediaProcessing\Subtitles\Facts\SubtitleComparison;
use App\MediaProcessing\Subtitles\Facts\SubtitleContentFacts;
use App\MediaProcessing\Subtitles\Facts\SubtitleRowFacts;
use App\MediaProcessing\Subtitles\Speech\SpeechCheck;
use App\MediaProcessing\Subtitles\Timing\SubtitleSpeed;
use App\MediaProcessing\Subtitles\Timing\SubtitleSyncPart;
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
 * A New Subtitles row whose checks find the same speed change shows it in one chip, with the
 * Basic Sync and Sync to Audio buttons beside it, and the strip of Edit Subtitles shows the same
 * one chip. Checks that find different changes keep a chip each, and the end of the last cue
 * alone shows its own chip as before. The owner's row of 2026-12-12 showed Speed 23.976 to 25
 * three times.
 */
final class NewSubtitleSpeedChipsTest extends TestCase
{
    private const string ROW = __DIR__ . '/../../../../src/Web/Views/partials/new-subtitles-row.php';
    private const string STRIP = __DIR__ . '/../../../../src/Web/Views/partials/new-subtitles-strip.php';
    private const int VIDEO_MS = 2_560_000;

    public function testThreeChecksThatAgreeShowOneChipWithBothButtons(): void
    {
        $row = self::row(true, SubtitleSpeed::FilmToPal);

        self::assertSame(['Speed 23.976 to 25', 'Basic Sync', 'Sync to Audio'], self::alertCells($row));
        self::assertSame(['Speed 23.976 to 25'], self::chips(self::strip(true, SubtitleSpeed::FilmToPal)));
    }

    public function testAnAudioCheckThatFindsAnotherSpeedKeepsItsOwnChip(): void
    {
        $row = self::row(true, SubtitleSpeed::CinemaToPal);

        self::assertSame(['Speed 23.976 to 25', 'Basic Sync', 'Speed 24 to 25', 'Sync to Audio'], self::alertCells($row));
        self::assertSame(['Speed 23.976 to 25', 'Speed 24 to 25'], self::chips(self::strip(true, SubtitleSpeed::CinemaToPal)));
    }

    public function testTheLengthCheckAloneShowsItsOwnChip(): void
    {
        self::assertSame(['Speed 23.976 to 25', 'Basic Sync', 'Audio not checked', 'Check Against Audio'], self::alertCells(self::row(false, null)));
    }

    /** The alerts and buttons of the row's Alerts column, in their order, as their text reads. */
    private static function row(bool $compared, ?SubtitleSpeed $audio): string
    {
        $listing = new NewSubtitleListing(8, 108, null, 'Doctor Who - The Day of the Doctor (2013).en.srt', '/media/movies/Doctor Who - The Day of the Doctor (2013).en.srt', NewSubtitleSource::Scan, NewSubtitleReason::New, '2026-12-12 10:00:00', null, 1, 'Doctor Who', 2013, 'movie', null, null);
        $speech = self::speech($audio);

        return self::render(self::ROW, ['pageRow' => new NewSubtitlePageRow($listing, NewSubtitlesView::Waiting, '', 'en', 'English', false, false, false, '', '', self::alerts($compared, $speech), videoId: 30, speech: $speech, offersSpeechCheck: $speech === null), 'dateFormatter' => null]);
    }

    private static function strip(bool $compared, ?SubtitleSpeed $audio): string
    {
        return self::render(self::STRIP, ['newSubtitleId' => 8, 'alerts' => self::alerts($compared, self::speech($audio))->asking(), 'waiting' => true]);
    }

    private static function alerts(bool $compared, ?SpeechCheck $speech): NewSubtitleAlerts
    {
        $comparison = $compared
            ? SubtitleComparison::of(new SubtitleTimingMatch(true, SubtitleTimingMethod::Text, 0, SubtitleSpeed::FilmToPal, 412, 450, 430, 0.85), 'the English subtitle already in the library', 'file:41', 5)
            : null;
        $facts = SubtitleRowFacts::describe(new SubtitleContentFacts(400, 60_000, (int) (self::VIDEO_MS * 25 / 23.976), 0, '', ''), self::VIDEO_MS, 25.0, comparison: $comparison, language: SubtitleTextLanguages::english());

        return NewSubtitleAlerts::of(NewSubtitleReason::New, $facts, $speech);
    }

    private static function speech(?SubtitleSpeed $speed): ?SpeechCheck
    {
        return $speed === null ? null : SpeechCheckExamples::lined([SubtitleSyncPart::everyLine($speed->factor(1.0), 0)]);
    }

    /** @return list<string> */
    private static function alertCells(string $html): array
    {
        return self::texts($html, '//span[contains(@class, "ns-alerts")]/*[self::button or contains(@class, "alert-chip")]');
    }

    /** @return list<string> */
    private static function chips(string $html): array
    {
        return self::texts($html, '//*[contains(@class, "ns-strip-alerts")]/*');
    }

    /** @return list<string> */
    private static function texts(string $html, string $query): array
    {
        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="utf-8"?><body>' . $html . '</body>');
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $texts = [];
        foreach ((new DOMXPath($document))->query($query) ?: [] as $node) {
            if (!$node instanceof DOMElement) {
                continue;
            }
            $texts[] = trim((string) preg_replace('/[\s\x{00A0}]+/u', ' ', $node->textContent));
        }

        return $texts;
    }

    /** @param array<string, mixed> $variables */
    private static function render(string $view, array $variables): string
    {
        extract($variables, EXTR_SKIP);
        ob_start();
        include $view;

        return (string) ob_get_clean();
    }
}
