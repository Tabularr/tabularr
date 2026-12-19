<?php

declare(strict_types=1);

namespace Tests\Integration\Web\Controllers;

use App\MediaProcessing\Subtitles\Downloads\SubtitleDownloadReader;
use App\MediaProcessing\Subtitles\Facts\SubtitleComparison;
use App\MediaProcessing\Subtitles\Facts\SubtitleComparisonService;
use App\MediaProcessing\Subtitles\Speech\SpeechCheckSetting;
use App\MediaProcessing\Subtitles\Timing\SubtitleSpeed;
use App\MediaProcessing\Subtitles\Timing\SubtitleTimingMatch;
use App\MediaProcessing\Subtitles\Timing\SubtitleTimingMethod;
use App\Web\Controllers\NewSubtitlesController;
use App\Web\Http\Request;
use App\Web\Services\NewSubtitlesPage;
use Tests\Support\Subtitles\FixedSubtitleComparisons;
use Tests\Support\Web\ControllerDatabaseTest;

/**
 * Check Against Audio on a row of New Subtitles, through the page's own requests: which rows offer it,
 * the link to the setting beside it, and the row that waits for the check once a person asks.
 */
final class NewSubtitlesSpeechDatabaseTest extends ControllerDatabaseTest
{
    private const int ROW = 1;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedFile(4, 1, $this->libraryPath . '/Example/episode.en.srt');
        $this->db->exec('UPDATE media_files SET library_id = 1');
        // The episode is as long as its subtitle, so nothing but the comparison speaks of its timing.
        $this->db->exec('UPDATE mediainfo_general_tracks SET duration = 2.5 WHERE media_file_id = 1');
        file_put_contents($this->libraryPath . '/Example/episode.en.srt', "1\n00:00:01,000 --> 00:00:02,000\nHello.\n");
        $this->insert('media_new_subtitles', [
            'id' => self::ROW, 'media_item_id' => 10, 'media_file_id' => 4, 'track_number' => null,
            'subtitle_hash' => 'hash-1', 'source_kind' => 'scan', 'reason_kind' => 'new', 'listed_at' => '2026-11-28 10:00:00', 'language' => 'EN',
        ]);
    }

    /** A row whose timing comparison could not say offers Check Against Audio, which waits for the check once clicked. */
    public function testCheckSpeechAsksForTheCheckAndTheRowWaitsForIt(): void
    {
        $this->answer(self::unsure(), 'asked');
        $row = $this->readRow();

        self::assertStringContainsString('data-row-action="check-speech"', $row);
        self::assertStringNotContainsString('Checking against the audio', $row);

        $response = $this->controller()->checkSpeech(new Request('POST', '/ui/new-subtitles/check-speech', body: ['ids' => [(string) self::ROW]]));

        self::assertStringContainsString('Checking against the audio', $response->getBody());
        self::assertStringContainsString('data-speech-wait', $response->getBody(), 'The page draws the row again when its check ends.');
        self::assertStringNotContainsString('data-row-action="check-speech"', $response->getBody());
        self::assertSame(1, (int) $this->db->querySingle('SELECT asked_by_person FROM runtime.cache_speech_checks WHERE new_subtitle_id = ' . self::ROW));
        self::assertSame(1, (int) $this->db->querySingle("SELECT COUNT(*) FROM scan_owed_work_items WHERE reason = 'speech-profile' AND subject_id = 1"));
    }

    /**
     * A row whose subtitle manager's history is not read yet keeps its check against the speech,
     * because the row that says the history is owed is the same row with that one fact added.
     */
    public function testARowWaitingForItsHistoryKeepsItsSpeechCheck(): void
    {
        $this->answer(self::unsure(), 'asked');
        $this->db->exec("UPDATE media_new_subtitles SET source_kind = 'bazarr' WHERE id = " . self::ROW);
        $reader = $this->createStub(SubtitleDownloadReader::class);
        $reader->method('hasReader')->willReturn(true);
        $this->replaceService(SubtitleDownloadReader::class, $reader);
        $this->controller()->checkSpeech(new Request('POST', '/ui/new-subtitles/check-speech', body: ['ids' => [(string) self::ROW]]));

        $row = $this->readRow();

        self::assertStringContainsString('data-download-owed', $row, 'The row waits for its history.');
        self::assertStringContainsString('Checking against the audio', $row);
        self::assertStringContainsString('data-speech-wait', $row);
    }

    /** While the setting is not For Every New Subtitle, a row whose timing looks off links to it. */
    public function testARowWhoseTimingLooksOffLinksToTheSetting(): void
    {
        $this->answer(self::unsure(), 'off');

        self::assertStringContainsString('Always Check Against Audio', $this->readRow());
    }

    public function testARowWithNothingToCompareWithDoesNotLookOff(): void
    {
        $this->answer(SubtitleComparison::noReference(time()), 'asked');

        $row = $this->readRow();

        self::assertStringContainsString('data-row-action="check-speech"', $row);
        self::assertStringNotContainsString('Always Check Against Audio', $row);
    }

    /** For Every New Subtitle asks for the check by itself, so the row waits for it with no button. */
    public function testEveryNewSubtitleWithNoReferenceIsCheckedByItself(): void
    {
        $this->answer(SubtitleComparison::noReference(time()), 'every');

        $row = $this->readRow();

        self::assertStringContainsString('Checking against the audio', $row);
        self::assertSame(0, (int) $this->db->querySingle('SELECT asked_by_person FROM runtime.cache_speech_checks WHERE new_subtitle_id = ' . self::ROW));
    }

    /**
     * For Every New Subtitle checks a subtitle the timing check lined up with a track inside
     * the video too, and one that no download app brought, such as a file a person copied in or a
     * task wrote, because the track it was lined up with can be off as well.
     */
    public function testEveryNewSubtitleIsCheckedWhateverBroughtItAndWhateverTheTimingCheckFound(): void
    {
        foreach (['scan', 'task'] as $source) {
            $this->db->exec('DELETE FROM runtime.cache_speech_checks');
            $this->db->exec("UPDATE media_new_subtitles SET source_kind = '" . $source . "' WHERE id = " . self::ROW);
            $this->answer(self::linedUp(), 'every');

            $row = $this->readRow();

            self::assertStringContainsString('Checking against the audio', $row, $source);
            self::assertSame(0, (int) $this->db->querySingle('SELECT asked_by_person FROM runtime.cache_speech_checks WHERE new_subtitle_id = ' . self::ROW), $source);
        }
    }

    /** When Asked asks for no check by itself, whatever the timing check found. */
    public function testWhenAskedAsksForNothingByItself(): void
    {
        foreach ([self::linedUp(), self::unsure(), SubtitleComparison::noReference(time())] as $comparison) {
            $this->answer($comparison, 'asked');

            $this->readRow();

            self::assertSame(0, (int) $this->db->querySingle('SELECT COUNT(*) FROM runtime.cache_speech_checks'));
            self::assertSame(0, (int) $this->db->querySingle("SELECT COUNT(*) FROM scan_owed_work_items WHERE reason = 'speech-profile'"));
        }
    }

    /**
     * A subtitle Bazarr downloaded is checked while Check Subtitles from Bazarr Against the
     * Speech is on, even when Check New Subtitles Against the Audio is Off, and is left alone
     * while it is off. A row that some other source listed is never asked for here.
     */
    public function testBazarrsSubtitleIsCheckedByItsOwnSetting(): void
    {
        $this->answer(SubtitleComparison::noReference(time()), 'off');
        $page = $this->service(NewSubtitlesPage::class);
        self::assertSame(0, $page->askSpeechForBazarr(4)->getValue(), 'A row from a scan is not Bazarr\'s.');

        $this->db->exec("UPDATE media_new_subtitles SET source_kind = 'bazarr' WHERE id = " . self::ROW);
        $this->config->setDatabaseSettings(['new_subtitles.languages' => 'en', SpeechCheckSetting::KEY => 'off', SpeechCheckSetting::BAZARR_CHECK => '0']);
        self::assertSame(0, $page->askSpeechForBazarr(4)->getValue(), 'The setting for Bazarr is off.');

        $this->config->setDatabaseSettings(['new_subtitles.languages' => 'en', SpeechCheckSetting::KEY => 'off', SpeechCheckSetting::BAZARR_CHECK => '1']);
        self::assertSame(1, $page->askSpeechForBazarr(4)->getValue());
        self::assertSame(0, (int) $this->db->querySingle('SELECT asked_by_person FROM runtime.cache_speech_checks WHERE new_subtitle_id = ' . self::ROW));
    }

    private function answer(SubtitleComparison $comparison, string $setting): void
    {
        $this->config->setDatabaseSettings(['new_subtitles.languages' => 'en', SpeechCheckSetting::KEY => $setting]);
        $this->replaceService(SubtitleComparisonService::class, new FixedSubtitleComparisons($comparison));
    }

    /** A timing check that lined the subtitle up with the English subtitle inside the video. */
    private static function linedUp(): SubtitleComparison
    {
        return SubtitleComparison::of(new SubtitleTimingMatch(true, SubtitleTimingMethod::Text, 0, SubtitleSpeed::None, 38, 40, 40, 0.9), 'the English subtitle inside the video', 'track:text:order:2', time());
    }

    private static function unsure(): SubtitleComparison
    {
        return SubtitleComparison::of(new SubtitleTimingMatch(false, SubtitleTimingMethod::Text, 0, SubtitleSpeed::None, 12, 40, 30, 0.2), 'the English subtitle inside the video', 'track:text:order:2', time());
    }

    private function readRow(): string
    {
        $html = $this->controller()->facts(new Request('POST', '/ui/new-subtitles/facts', body: ['ids' => [(string) self::ROW]]))->getBody();
        self::assertSame(1, preg_match('/<div class="ns-row[^"]*" id="new-subtitle-' . self::ROW . '".*?(?=<div class="ns-row|$)/s', $html, $match), 'The response draws the row.');

        return $match[0] ?? '';
    }

    private function controller(): NewSubtitlesController
    {
        return $this->service(NewSubtitlesController::class);
    }
}
