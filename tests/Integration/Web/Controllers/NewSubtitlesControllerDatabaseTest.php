<?php

declare(strict_types=1);

namespace Tests\Integration\Web\Controllers;

use App\Config\SettingsRegistry;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Core\Utils\NameMark;
use App\Core\Utils\RowCast;
use App\MediaProcessing\Subtitles\Analysis\Language\LanguageDetection;
use App\MediaProcessing\Subtitles\Analysis\Language\LanguageEvidence;
use App\MediaProcessing\Subtitles\Checks\SubtitleContentHash;
use App\MediaProcessing\Subtitles\Downloads\SubtitleDownloadReader;
use App\MediaProcessing\Subtitles\Facts\EmbeddedTrackCueFacts;
use App\MediaProcessing\Subtitles\Facts\EmbeddedTrackCueRead;
use App\MediaProcessing\Subtitles\Facts\SubtitleComparison;
use App\MediaProcessing\Subtitles\Facts\SubtitleComparisonRequest;
use App\MediaProcessing\Subtitles\Facts\SubtitleComparisonService;
use App\MediaProcessing\Subtitles\Facts\SubtitleContentFacts;
use App\MediaProcessing\Subtitles\Speech\SpeechCheckSetting;
use App\MediaProcessing\Subtitles\Speech\SpeechCheckSubject;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Execution\TaskWorkerLauncher;
use App\Tasks\System\MarkNewSubtitlesCheckedSystemTask;
use App\Web\Controllers\NewSubtitlesController;
use App\Web\Controllers\TopbarController;
use App\Web\Http\Request;
use App\Web\Services\NewSubtitleRows;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Speech\SpeechCheckExamples;
use Tests\Support\Subtitles\DialogueInLanguages;
use Tests\Support\Subtitles\FixedSubtitleComparisons;
use Tests\Support\Web\ControllerDatabaseTest;

/**
 * The New Subtitles routes over a migrated library: the page's rows, Mark as Checked, Ignore and
 * Stop Ignoring with what each writes and the event each raises, what the bar of a selection
 * counts, the Delete dialog Move to Trash opens, and the top bar link.
 *
 * The library holds one episode with two subtitle files beside it, English and French, and an
 * English subtitle track inside the video, and each of the three waits on the page, because
 * List Embedded Subtitles is on.
 */
final class NewSubtitlesControllerDatabaseTest extends ControllerDatabaseTest
{
    private const int ENGLISH = 1;
    private const int FRENCH = 2;
    private const int TRACK = 3;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedFile(4, 1, $this->libraryPath . '/Example/episode.en.srt');
        $this->seedFile(5, 1, $this->libraryPath . '/Example/episode.fr.srt');
        $this->db->exec('UPDATE media_files SET library_id = 1');
        foreach (['en', 'fr'] as $language) {
            file_put_contents($this->libraryPath . '/Example/episode.' . $language . '.srt', "1\n00:00:01,000 --> 00:00:02,000\nHello.\n");
        }
        // No check against the audio is asked for by itself, because a check that waits keeps a
        // row from the green check, and these rows are about what the read of the text finds.
        $this->config->setDatabaseSettings(['new_subtitles.languages' => 'en,fr', 'new_subtitles.list_embedded' => '1', SpeechCheckSetting::KEY => SpeechCheckSetting::WhenAsked->value]);
        // The timing comparison has its own test, NewSubtitlesComparisonDatabaseTest, so here
        // every subtitle has nothing to compare with, which shows as a note beside the check.
        $this->replaceService(SubtitleComparisonService::class, new FixedSubtitleComparisons(SubtitleComparison::noReference(time())));
        foreach ([[self::ENGLISH, 4, null, 'EN'], [self::FRENCH, 5, null, 'FR'], [self::TRACK, 1, 2, 'EN']] as [$id, $file, $track, $language]) {
            $this->insert('media_new_subtitles', [
                'id' => $id, 'media_item_id' => 10, 'media_file_id' => $file, 'track_number' => $track,
                'subtitle_hash' => 'hash-' . $id, 'source_kind' => $track === null ? 'scan' : 'embedded',
                'reason_kind' => 'new', 'listed_at' => '2026-11-28 10:00:00', 'language' => $language,
            ]);
        }
    }

    public function testThePageListsEachWaitingSubtitleAndPutsItsAddressInTheAddressBar(): void
    {
        $response = $this->controller()->content(new Request('GET', '/partials/new-subtitles', ['status' => 'waiting', 'languages' => ['fr']]));

        $this->assertHtml($response, 200, ['Example &amp; Friends', 'id="new-subtitle-' . self::FRENCH . '"'], ['id="new-subtitle-' . self::ENGLISH . '"']);
        self::assertSame('/new-subtitles?languages[]=fr', $response->getHeaders()['HX-Push-Url'] ?? null);
    }

    /**
     * A subtitle Bazarr reported shows the provider and the score kept for its content, with what
     * it matched in the tooltip, and one whose IDs Bazarr holds for another video says that
     * Bazarr follows another Sonarr or Radarr.
     */
    public function testABazarrRowShowsTheProviderAndTheScoreKeptForItsSubtitle(): void
    {
        $this->db->exec("UPDATE media_new_subtitles SET source_kind = 'bazarr' WHERE id IN (" . self::ENGLISH . ', ' . self::FRENCH . ')');
        $this->insert('media_subtitle_downloads', [
            'subtitle_hash' => 'hash-' . self::ENGLISH, 'connection_id' => 1, 'outcome' => 'found', 'provider' => 'opensubtitlescom', 'score' => 91.67,
            'matches_json' => '["series","episode"]', 'missed_matches_json' => '["release_group"]', 'action' => 'downloaded', 'asked' => 1, 'read_at' => '2026-11-28 10:01:00',
        ]);
        $this->insert('media_subtitle_downloads', ['subtitle_hash' => 'hash-' . self::FRENCH, 'connection_id' => 1, 'outcome' => 'other_ids', 'asked' => 1, 'read_at' => '2026-11-28 10:01:00']);

        $html = $this->controller()->content(new Request('GET', '/partials/new-subtitles', ['status' => 'waiting']))->getBody();

        self::assertStringContainsString('>opensubtitlescom, 91.67%</span>', $html);
        self::assertStringContainsString('data-tooltip="Bazarr downloaded this subtitle from opensubtitlescom with a score of 91.67%. It matched the series and episode, and not the release group."', $html);
        self::assertStringContainsString('>Bazarr follows another Sonarr or Radarr</span>', $html);
    }

    /**
     * The short wait inside the line of when the subtitle was listed, with the whole sentence in
     * its tooltip.
     */
    private const string WAIT_ON_THE_WHEN_LINE = '/<span class="ns-when ns-when--waiting">[^<]*(?:<[^>]+>[^<]*<\/[a-z]+>[^<]*)*<span class="ns-download ns-download--waiting"[^>]*data-tooltip="Tabularr has not read Bazarr.s history for this subtitle yet\.[^"]*"[^>]*><i class="[^"]*fa-hourglass-half[^"]*" aria-hidden="true"><\/i> Bazarr<\/span><\/span>/';

    /**
     * A subtitle Bazarr reported that nothing is kept for yet, such as one listed before the
     * connection existed, says "Bazarr" after an hourglass on the line of when it was listed,
     * which keeps the row as high as a read that found nothing, and its tooltip says that
     * Bazarr's history is not read yet. The request that follows the drawing asks the background
     * to read it and never asks Bazarr itself, because a slow Bazarr would hold a web worker, and
     * the row names the provider once the background stored its read.
     */
    public function testASubtitleWithNothingKeptSaysSoAndTheFactsRequestAsksTheBackgroundAndNeverBazarr(): void
    {
        $this->db->exec("UPDATE media_new_subtitles SET source_kind = 'bazarr' WHERE id = " . self::ENGLISH);
        $reader = $this->createMock(SubtitleDownloadReader::class);
        $reader->method('hasReader')->willReturn(true);
        $reader->expects(self::never())->method('read');
        $this->replaceService(SubtitleDownloadReader::class, $reader);
        $this->config->setDatabaseSettings(['new_subtitles.languages' => 'en,fr', 'new_subtitles.list_embedded' => '0']);

        $drawn = $this->controller()->content(new Request('GET', '/partials/new-subtitles', ['status' => 'waiting', 'languages' => ['en']]))->getBody();
        self::assertSame(1, preg_match('/id="new-subtitle-' . self::ENGLISH . '"[^>]*data-unread/', $drawn), 'the row is asked for after the page is drawn');
        self::assertSame(1, preg_match(self::WAIT_ON_THE_WHEN_LINE, html_entity_decode($drawn, ENT_QUOTES)), 'The wait sits on the line of when the subtitle was listed.');
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM runtime.media_subtitle_download_asks'), 'Drawing the page asks for nothing.');

        $asked = $this->controller()->facts(new Request('POST', '/ui/new-subtitles/facts', body: ['ids' => [(string) self::ENGLISH]]))->getBody();
        self::assertSame(1, preg_match(self::WAIT_ON_THE_WHEN_LINE, html_entity_decode($asked, ENT_QUOTES)));
        self::assertSame(self::ENGLISH, $this->db->querySingle('SELECT new_subtitle_id FROM runtime.media_subtitle_download_asks'), 'The background is asked to read the row.');

        // The background stores the read, and the row drawn after it names the provider.
        $this->insert('media_subtitle_downloads', ['subtitle_hash' => 'hash-' . self::ENGLISH, 'connection_id' => 1, 'outcome' => 'found', 'provider' => 'podnapisi', 'score' => 88.0, 'action' => 'downloaded', 'asked' => 1, 'read_at' => '2026-11-28 10:01:00']);
        $read = $this->controller()->facts(new Request('POST', '/ui/new-subtitles/facts', body: ['ids' => [(string) self::ENGLISH]]))->getBody();
        self::assertStringContainsString('>podnapisi, 88%</span>', $read);
        self::assertStringNotContainsString('data-download-owed', $read);
    }

    /**
     * A row whose read no subtitle manager answered says that Bazarr did not answer and when
     * Tabularr asks again, in place of the hourglass, and drawing it does not bring the ask forward.
     */
    public function testARowBazarrDidNotAnswerSaysSoAndWhenTabularrAsksAgain(): void
    {
        $this->db->exec("UPDATE media_new_subtitles SET source_kind = 'bazarr' WHERE id = " . self::ENGLISH);
        $reader = $this->createMock(SubtitleDownloadReader::class);
        $reader->method('hasReader')->willReturn(true);
        $reader->expects(self::never())->method('read');
        $this->replaceService(SubtitleDownloadReader::class, $reader);
        $this->config->setDatabaseSettings(['new_subtitles.languages' => 'en,fr', 'new_subtitles.list_embedded' => '0']);
        $again = DbClock::fromTimestamp(time() + 240);
        $this->db->exec("INSERT INTO runtime.media_subtitle_download_asks (new_subtitle_id, asked_at) VALUES (" . self::ENGLISH . ", '" . $again . "')");

        $html = html_entity_decode($this->controller()->facts(new Request('POST', '/ui/new-subtitles/facts', body: ['ids' => [(string) self::ENGLISH]]))->getBody(), ENT_QUOTES);

        self::assertSame(1, preg_match('/<span class="ns-download ns-download--waiting ns-download--failed" data-download-owed data-tooltip="Tabularr could not read Bazarr.s history for this subtitle the last time it asked, so it asks again at [^"]+\. The Events page says why\."[^>]*><i class="[^"]*fa-triangle-exclamation[^"]*" aria-hidden="true"><\/i> Bazarr<\/span>/', $html), $html);
        self::assertStringNotContainsString('fa-hourglass-half', $this->rowOf(self::ENGLISH, $html));
        self::assertSame($again, $this->db->querySingle('SELECT asked_at FROM runtime.media_subtitle_download_asks'), 'Drawing the row does not bring the ask forward.');
    }

    /**
     * The request that reads the facts lets go of the session before it reads, because it is a
     * POST the page sends by itself, and every other request of the same browser would wait
     * behind it while it reads the files.
     */
    public function testTheFactsRequestLetsTheBrowsersOtherRequestsThrough(): void
    {
        $before = session_save_path();
        session_save_path($this->createTemporaryDirectory('sessions'));
        try {
            self::assertTrue(@session_start(['use_cookies' => false, 'cache_limiter' => '']));
            $this->controller()->facts(new Request('POST', '/ui/new-subtitles/facts', body: ['ids' => [(string) self::ENGLISH]]));
            self::assertSame(PHP_SESSION_NONE, session_status(), 'The lock of the session was held while the subtitles were read.');
        } finally {
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_abort();
            }
            session_id('');
            session_save_path((string) $before);
        }
    }

    /** While no subtitle manager connection is turned on, no row says that a history is not read yet, and nothing is asked for. */
    public function testWithNoSubtitleManagerConnectionNoRowWaitsForAHistory(): void
    {
        $this->db->exec("UPDATE media_new_subtitles SET source_kind = 'bazarr' WHERE id = " . self::ENGLISH);
        $reader = self::createStub(SubtitleDownloadReader::class);
        $reader->method('hasReader')->willReturn(false);
        $this->replaceService(SubtitleDownloadReader::class, $reader);

        $read = $this->controller()->facts(new Request('POST', '/ui/new-subtitles/facts', body: ['ids' => [(string) self::ENGLISH]]))->getBody();

        self::assertStringNotContainsString('data-download-owed', $read);
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM runtime.media_subtitle_download_asks'));
    }

    /**
     * A row draws its flags in the order of `TrackFlag`, as Edit Subtitles and a title's Tracks
     * tab do, with Commentary after SDH, and names each one that is on.
     */
    public function testARowDrawsItsFlagsInTheOrderOfTrackFlag(): void
    {
        $this->db->exec("UPDATE mediainfo_text_tracks SET \"forced\" = 1, \"default\" = 1, service_kind = 'HI C' WHERE media_file_id = 1");

        $html = $this->controller()->content(new Request('GET', '/partials/new-subtitles', ['status' => 'waiting', 'origin' => 'embedded']))->getBody();

        self::assertSame(1, preg_match('/id="new-subtitle-' . self::TRACK . '".*?<span class="sm-ty ns-flags">(.*?)<\/span>\s*<span class="ns-source">/s', $html, $match), 'The track row draws its flags.');
        $flags = $match[1] ?? '';
        preg_match_all('/<span class="sr-only">([^<]+)<\/span>/', $flags, $names);
        self::assertSame(['Forced', 'Default', 'Hearing Impaired (SDH)', 'Commentary'], $names[1]);
        self::assertSame(4, substr_count($flags, ' is-on"'));
        self::assertStringContainsString('<span class="sm-flag sm-flag--forced is-on"', $flags, 'Forced is drawn in its own color.');
        self::assertStringContainsString('<span class="sm-flag is-on"', $flags, 'Default is drawn in the teal every flag that is on takes.');
    }

    /**
     * A track whose length from MediaInfo is under half the video's is not said to stop early
     * from that length, because its first cue may come late, so the page draws it as not read
     * yet and reads its own cues in the request that follows.
     */
    public function testATrackUnderHalfTheVideoIsReadBeforeItIsSaidToStop(): void
    {
        $this->shortTrack();

        $row = $this->trackRow($this->controller()->content(new Request('GET', '/partials/new-subtitles', ['status' => 'waiting', 'origin' => 'embedded']))->getBody());

        self::assertStringContainsString('Not read yet', $row);
        self::assertStringContainsString('data-unread', $row);
        self::assertStringNotContainsString('Stops at', $row);
    }

    /** A track whose first cue comes late but whose cues run to the end of the video asks for no look, and its facts are kept. */
    public function testATrackWhoseCuesRunToTheEndShowsTheCheckOnceRead(): void
    {
        $this->keepTrackInSync();
        $this->shortTrack();
        $this->answerTrackCues(EmbeddedTrackCueRead::read(self::trackText(20, 80_000, 119_000)), once: true);

        $read = $this->trackRow($this->readFacts());
        $again = $this->trackRow($this->controller()->content(new Request('GET', '/partials/new-subtitles', ['status' => 'waiting', 'origin' => 'embedded']))->getBody());

        foreach ([$read, $again] as $row) {
            self::assertStringContainsString('class="ns-ok"', $row);
            self::assertStringContainsString('The last cue ends 1 second before the video ends.', $row);
            self::assertStringNotContainsString('data-unread', $row);
        }
    }

    /** A full track whose cues really stop early still says so, as a track that should run the whole video. */
    public function testAFullTrackWhoseCuesStopEarlySaysWhere(): void
    {
        $this->shortTrack();
        $this->answerTrackCues(EmbeddedTrackCueRead::read(self::trackText(20, 1_000, 54_000)));

        self::assertStringContainsString('Stops at 45%', $this->trackRow($this->readFacts()));
    }

    /** A Signs track shows only some lines, so cues that stop early ask for no look. */
    public function testASignsTrackWhoseCuesStopEarlyAsksForNoLook(): void
    {
        $this->keepTrackInSync();
        $this->shortTrack("title = 'Signs', \"forced\" = 1");
        $this->answerTrackCues(EmbeddedTrackCueRead::read(self::trackText(6, 5_000, 40_000)));

        $row = $this->trackRow($this->readFacts());

        self::assertStringContainsString('class="ns-ok"', $row);
        self::assertStringContainsString('which a forced subtitle or a subtitle of signs and songs does', $row);
        self::assertStringNotContainsString('Stops at', $row);
    }

    /** A video whose tracks are being extracted keeps the row not read yet, with the topic on which the extraction's end is heard. */
    public function testATrackOfAVideoBeingExtractedWaitsForTheExtraction(): void
    {
        $this->shortTrack();
        $this->answerTrackCues(EmbeddedTrackCueRead::pending());

        $row = $this->trackRow($this->readFacts());

        self::assertStringContainsString('Not read yet', $row);
        self::assertStringContainsString('data-facts-video="1"', $row);
        self::assertSame(1, preg_match('/data-facts-wait="([^"]+)"/', $row, $wait));
        self::assertStringContainsString(rawurlencode('/subtitles/embedded/1'), html_entity_decode($wait[1] ?? ''));
    }

    /** A track the extraction cannot read is measured from MediaInfo, as before, rather than waiting forever. */
    public function testATrackThatCannotBeReadIsMeasuredFromMediaInfo(): void
    {
        $this->shortTrack();
        $this->answerTrackCues(EmbeddedTrackCueRead::failed());

        $row = $this->trackRow($this->readFacts());

        self::assertStringContainsString('Stops at 33%', $row);
        self::assertStringNotContainsString('data-facts-wait', $row);
    }

    /**
     * A track whose read failed while its comparison has not ended says so in its Not all checked
     * tooltip, and when New Subtitles reads it again, rather than that its text waits for the check against the audio.
     */
    public function testATrackWhoseReadFailedSaysSoInItsTooltip(): void
    {
        $this->replaceService(SubtitleComparisonService::class, new FixedSubtitleComparisons(SubtitleComparison::pending()));
        $this->shortTrack();
        $this->answerTrackCues(EmbeddedTrackCueRead::failed());

        $row = $this->trackRow($this->readFacts());

        self::assertStringContainsString(htmlspecialchars(NameMark::plain(NewSubtitleRows::TRACK_READ_FAILED), ENT_QUOTES), $row);
        self::assertStringNotContainsString('It reads the text when it checks the track against the audio.', $row);
    }

    /**
     * An alert's label is hidden from a screen reader, because its box carries the label and
     * the whole sentence as its name. The alert of a subtitle that stops early opens Basic Sync,
     * so it is a button in its tone, which a screen reader names by its label and needs no other role.
     */
    public function testAnAlertIsNamedForAScreenReaderWithItsLabelAndItsSentence(): void
    {
        $this->shortTrack();
        $this->answerTrackCues(EmbeddedTrackCueRead::failed());

        $row = $this->trackRow($this->readFacts());

        self::assertSame(1, preg_match('/<button type="button" class="[^"]*\balert-chip-action--opens\b[^"]*"[^>]*>/', $row, $alert), 'The row draws an alert that opens its step.');
        self::assertStringContainsString('data-step="sync"', $alert[0] ?? '');
        self::assertStringContainsString('aria-label="Stops at 33%. ', $alert[0] ?? '');
        self::assertStringContainsString('Click the alert to open Basic Sync in Edit Subtitles.', $alert[0] ?? '');
    }

    /** An alert that opens its step is a button of the alert chip, whose label wraps inside it, which badge.css pins. */
    public function testAnAlertsLabelMayWrapInsideItsChipSoThatItNeverRunsUnderTheButtons(): void
    {
        $this->shortTrack();
        $this->answerTrackCues(EmbeddedTrackCueRead::failed());

        $row = $this->trackRow($this->readFacts());

        self::assertSame(1, preg_match('/<(?:span|button)(?: type="button")? class="([^"]*)"[^>]*>(?:<i [^>]*><\/i>)?Stops at 33%</', $row, $chip), 'The row draws the alert as a button of the alert chip.');
        self::assertContains('alert-chip-action--opens', explode(' ', $chip[1] ?? ''), 'Below 1200 pixels the Alerts column is narrower than the longest label.');
    }

    public function testReviewOpensTheVideoWhoseNameTheSubtitleStartsWithAmongTheVideosOfItsItem(): void
    {
        $response = $this->controller()->content(new Request('GET', '/partials/new-subtitles', ['status' => 'waiting', 'languages' => ['en']]));

        $this->assertHtml($response, 200, ['/partials/subtitles?file_ids[]=1&amp;opened_ids[]=4&amp;new_subtitle=1'], ['file_ids[]=3&amp;opened_ids[]=4']);
    }

    public function testTheToastsReviewAddressOpensEditSubtitlesOnItsRowAsThePageLoads(): void
    {
        $controller = $this->controller();

        $this->assertHtml(
            $controller->page(new Request('GET', '/new-subtitles', [NewSubtitlesController::REVIEW_QUERY => (string) self::ENGLISH])),
            200,
            ['data-open-review="/partials/subtitles?file_ids[]=1&amp;opened_ids[]=4&amp;new_subtitle=1"'],
        );
        $this->assertHtml($controller->page(new Request('GET', '/new-subtitles', [NewSubtitlesController::REVIEW_QUERY => '999'])), 200, ['data-new-subtitles'], ['data-open-review']);
    }

    /**
     * The bar of a selection lists its actions in the order a row lists its own buttons, Review,
     * the trash, and Checked, after Ignore, which no row has a button for.
     */
    public function testTheBarListsItsActionsInTheOrderOfARowsButtons(): void
    {
        $response = $this->controller()->content(new Request('GET', '/partials/new-subtitles', ['status' => 'waiting']));
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(1, preg_match('/<div class="bulk-bar" data-new-subtitles-bulk hidden>(.*?)<\/div>/s', $response->getBody(), $bar), 'The page draws the bar of a selection.');

        preg_match_all('/<button\b[^>]*>(.*?)<\/button>/s', $bar[1] ?? '', $buttons);
        $labels = array_map(static fn(string $inner): string => trim(strip_tags($inner)), $buttons[1]);
        self::assertSame(['Clear', 'Ignore', 'Review', 'Move to Trash', 'Mark as Checked'], $labels);
    }

    /**
     * The row of a subtitle file names the file, so the page takes the row off the list once the
     * Delete dialog sent that file to the trash, and the row of a track names none, because the
     * Delete dialog never takes a track.
     */
    public function testTheRowOfASubtitleFileNamesItsFileForTheTrash(): void
    {
        $body = $this->controller()->content(new Request('GET', '/partials/new-subtitles', ['status' => 'waiting']))->getBody();

        self::assertSame(1, preg_match('/id="new-subtitle-' . self::ENGLISH . '"[^>]*\bdata-file="4"/', $body), 'The English row names its subtitle file.');
        self::assertSame(1, preg_match('/id="new-subtitle-' . self::TRACK . '"([^>]*)>/', $body, $track));
        self::assertStringNotContainsString('data-file=', $track[1] ?? '', 'The row of a track names no file.');
    }

    public function testMarkAsCheckedWritesTheCheckAndAnswersTheRowCrossedOut(): void
    {
        $response = $this->controller()->check(new Request('POST', '/ui/new-subtitles/check', body: ['ids' => [self::ENGLISH], 'shown' => [self::FRENCH]]));

        $this->assertHtml($response, 200, ['id="new-subtitle-' . self::ENGLISH . '" data-new-subtitle-row data-id="' . self::ENGLISH . '" data-just-marked', 'id="new-subtitle-' . self::FRENCH . '"', 'Checked just now']);
        $this->assertHtml($this->controller()->content(new Request('GET', '/partials/new-subtitles', ['status' => 'checked'])), 200, ['id="new-subtitle-' . self::ENGLISH . '"'], ['data-just-marked'], );
        self::assertSame(NewSubtitlesController::CHANGED_EVENT, $response->getHeaders()['HX-Trigger'] ?? null);
        self::assertNotNull($this->column(self::ENGLISH, 'checked_at'));
        self::assertNull($this->column(self::FRENCH, 'checked_at'));
    }

    /**
     * The rows the page asks for again, such as those whose requests to the subtitle manager
     * ended, are drawn in their places, and a row no longer listed, such as one whose subtitle
     * Bazarr deleted, leaves the page.
     */
    public function testRowsAskedForAgainTakeARowNoLongerListedOffThePage(): void
    {
        $this->db->exec('DELETE FROM media_new_subtitles WHERE id = ' . self::FRENCH);

        $response = $this->controller()->rows(new Request('GET', '/partials/new-subtitles/rows', ['ids' => [(string) self::ENGLISH, (string) self::FRENCH]]));

        $this->assertHtml($response, 200, ['id="new-subtitle-' . self::ENGLISH . '" data-new-subtitle-row', '<div id="new-subtitle-' . self::FRENCH . '" hx-swap-oob="delete"></div>']);
    }

    public function testAnActionOnNoSubtitleIsRefusedWithWhatToDo(): void
    {
        $controller = $this->controller();

        $this->assertHtml($controller->check(new Request('POST', '/', body: [])), 400, ['Choose a subtitle to mark as checked.']);
        $this->assertHtml($controller->ignore(new Request('POST', '/', body: ['ids' => [0]])), 400, ['Choose a subtitle to ignore.']);
        $this->assertHtml($controller->stopIgnoring(new Request('POST', '/', body: [])), 400, ['Choose a subtitle to list on Waiting again.']);
    }

    public function testIgnoreAndStopIgnoringMoveTheRowBetweenTheViews(): void
    {
        $controller = $this->controller();

        $ignored = $controller->ignore(new Request('POST', '/', body: ['ids' => [self::FRENCH], 'status' => 'waiting']));
        $this->assertHtml($ignored, 200, ['1 subtitle is ignored, and New Subtitles lists it on Ignored.'], ['id="new-subtitle-' . self::FRENCH . '"']);
        self::assertSame(NewSubtitlesController::CHANGED_EVENT, $ignored->getHeaders()['HX-Trigger'] ?? null);
        self::assertNotNull($this->column(self::FRENCH, 'ignored_at'));

        $stopped = $controller->stopIgnoring(new Request('POST', '/', body: ['ids' => [self::FRENCH], 'status' => 'waiting']));
        $this->assertHtml($stopped, 200, ['1 subtitle waits on Waiting again.', 'id="new-subtitle-' . self::FRENCH . '"']);
        self::assertNull($this->column(self::FRENCH, 'ignored_at'));
    }

    public function testSelectAllShownActsOnEveryRowTheFiltersMatch(): void
    {
        $this->controller()->ignore(new Request('POST', '/', body: ['all' => '1', 'languages' => ['en'], 'status' => 'waiting']));

        self::assertNotNull($this->column(self::ENGLISH, 'ignored_at'));
        self::assertNotNull($this->column(self::TRACK, 'ignored_at'));
        self::assertNull($this->column(self::FRENCH, 'ignored_at'));
    }

    /**
     * On All the page draws no box for an ignored row and a box that cannot be checked for a
     * checked one, so Select All Shown takes the rows that wait and leaves the others as they are.
     */
    public function testSelectAllShownOnAllTakesOnlyTheRowsThatWait(): void
    {
        $controller = $this->controller();
        $controller->check(new Request('POST', '/', body: ['ids' => [self::ENGLISH]]));
        $controller->ignore(new Request('POST', '/', body: ['ids' => [self::FRENCH]]));
        $ignoredAt = $this->column(self::FRENCH, 'ignored_at');

        $counts = $controller->selection(new Request('POST', '/', body: ['all' => '1', 'status' => 'all']));
        self::assertSame(['subtitles' => 1, 'files' => 0, 'tracks' => 1], json_decode($counts->getBody(), true, 512, JSON_THROW_ON_ERROR));
        self::assertSame('', $this->responseValue($controller->trash(new Request('POST', '/', body: ['all' => '1', 'status' => 'all'])), 'url'), 'Move to Trash takes no file of a checked or an ignored row.');

        $controller->ignore(new Request('POST', '/', body: ['all' => '1', 'status' => 'all']));
        self::assertNotNull($this->column(self::ENGLISH, 'checked_at'), 'The checked row keeps its check.');
        self::assertNull($this->column(self::ENGLISH, 'ignored_at'));
        self::assertNotNull($this->column(self::TRACK, 'ignored_at'));
        self::assertSame($ignoredAt, $this->column(self::FRENCH, 'ignored_at'));

        $controller->check(new Request('POST', '/', body: ['all' => '1', 'status' => 'all']));
        self::assertNotNull($this->column(self::FRENCH, 'ignored_at'), 'The ignored row stays ignored.');
    }

    /**
     * The bar's Mark as Checked says how many subtitles it marked, in the words Ignore's line
     * uses, while a row's own button, whose row is crossed out where it is, says nothing.
     */
    public function testTheBarsMarkAsCheckedSaysHowManySubtitlesItMarked(): void
    {
        $controller = $this->controller();

        $this->assertHtml($controller->check(new Request('POST', '/', body: ['ids' => [self::FRENCH]])), 200, [], ['marked as checked, and New Subtitles']);
        $this->assertHtml(
            $controller->check(new Request('POST', '/', body: ['all' => '1', 'languages' => ['en'], 'status' => 'waiting', 'bar' => '1'])),
            200,
            ['2 subtitles are marked as checked, and New Subtitles lists them on Checked.'],
        );
        self::assertNotNull($this->column(self::ENGLISH, 'checked_at'));
        self::assertNotNull($this->column(self::TRACK, 'checked_at'));
    }

    /**
     * Mark as Checked on a Select All Shown larger than the page marks inside the request starts
     * Mark New Subtitles as Checked with the page's filters, answers at once with a line that
     * names the run, and marks nothing itself. One at the limit is still marked inside the request.
     */
    public function testAMarkOfMoreSubtitlesThanTheRequestMarksRunsAsATask(): void
    {
        $this->seedTracks(SettingsRegistry::NEW_SUBTITLES_MARK_IN_A_TASK_ABOVE - 2);
        $worker = self::createStub(TaskWorkerLauncher::class);
        $worker->method('launch')->willReturn(Result::successWithInt(0));
        $this->replaceService(TaskWorkerLauncher::class, $worker);
        $controller = $this->controller();
        $before = RowCast::int($this->db->querySingle('SELECT COALESCE(MAX(id), 0) FROM jobs'));

        $atTheLimit = $controller->check(new Request('POST', '/', body: ['all' => '1', 'status' => 'waiting', 'languages' => ['en'], 'bar' => '1']));
        $this->assertHtml($atTheLimit, 200, [number_format(SettingsRegistry::NEW_SUBTITLES_MARK_IN_A_TASK_ABOVE) . ' subtitles are marked as checked'], ['data-new-subtitles-job']);
        self::assertSame($before, RowCast::int($this->db->querySingle('SELECT COALESCE(MAX(id), 0) FROM jobs')));

        $this->db->exec('UPDATE media_new_subtitles SET checked_at = NULL, media_subtitle_check_id = NULL');
        $this->seedTracks(1, 5000);
        $response = $controller->check(new Request('POST', '/', body: ['all' => '1', 'status' => 'waiting', 'languages' => ['en'], 'q' => 'Example', 'bar' => '1']));

        $this->assertHtml($response, 200, ['Mark as Checked runs as a task for ' . number_format(SettingsRegistry::NEW_SUBTITLES_MARK_IN_A_TASK_ABOVE + 1) . ' subtitles', 'data-new-subtitles-job="'], ['marked as checked, and New Subtitles']);
        self::assertNull($this->column(self::ENGLISH, 'checked_at'), 'The request marks nothing itself.');
        $job = $this->db->querySingle('SELECT task_key, options_json FROM jobs WHERE id > ' . $before . ' ORDER BY id DESC LIMIT 1', true);
        self::assertIsArray($job);
        self::assertSame($this->service(TaskRegistry::class)->keyFor(MarkNewSubtitlesCheckedSystemTask::class), $job['task_key']);
        $options = json_decode(RowCast::string($job['options_json']), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($options);
        self::assertSame('status=waiting&languages%5B0%5D=en&q=Example', $options[MarkNewSubtitlesCheckedSystemTask::OPTION_FILTER] ?? null);
    }

    /** Select All Shown cannot be checked on a list that holds no subtitle that waits, and says why. */
    public function testSelectAllShownIsTurnedOffWhileNothingWaitsAndSaysWhy(): void
    {
        $controller = $this->controller();
        $this->assertHtml($controller->content(new Request('GET', '/partials/new-subtitles', ['status' => 'all'])), 200, ['id="ns-select-all" data-action-change'], ['No subtitle on this list waits for a check']);

        $controller->check(new Request('POST', '/', body: ['ids' => [self::ENGLISH, self::FRENCH, self::TRACK]]));

        $this->assertHtml(
            $controller->content(new Request('GET', '/partials/new-subtitles', ['status' => 'all'])),
            200,
            ['id="ns-select-all" disabled', 'No subtitle on this list waits for a check, so Select All Shown has nothing to select.'],
        );
    }

    /** Checked and Ignored draw no box and no bar, so a selection by their filters holds nothing. */
    public function testASelectionByTheFiltersOfCheckedOrIgnoredHoldsNothing(): void
    {
        $controller = $this->controller();
        $controller->ignore(new Request('POST', '/', body: ['ids' => [self::FRENCH]]));

        $this->assertHtml($controller->check(new Request('POST', '/', body: ['all' => '1', 'status' => 'ignored'])), 400, ['Choose a subtitle to mark as checked.']);
        self::assertNotNull($this->column(self::FRENCH, 'ignored_at'));
    }

    /** The list says how many of its rows Select All Shown takes, which on All is fewer than it lists. */
    public function testTheListSaysHowManyRowsSelectAllShownTakes(): void
    {
        $controller = $this->controller();
        $controller->check(new Request('POST', '/', body: ['ids' => [self::ENGLISH]]));

        $this->assertHtml($controller->content(new Request('GET', '/partials/new-subtitles', ['status' => 'all'])), 200, ['data-total="3"', 'data-selectable="2"', 'data-page="1"']);
        $this->assertHtml($controller->content(new Request('GET', '/partials/new-subtitles', ['status' => 'waiting'])), 200, ['data-total="2"', 'data-selectable="2"']);
    }

    /**
     * A search or a filter that matches no subtitle says so and how to see the others, because
     * subtitles wait under other filters, and only a list that holds no subtitle at all says that
     * none has arrived yet and how to list the subtitles the libraries already hold.
     */
    public function testAListThatTheFiltersEmptySaysSoAndNotThatNothingArrived(): void
    {
        $controller = $this->controller();

        foreach ([['q' => 'no title holds this'], ['show' => 'movies'], ['languages' => ['de']], ['alert' => 'video_changed']] as $filters) {
            $response = $controller->content(new Request('GET', '/partials/new-subtitles', $filters));

            $this->assertHtml($response, 200, ['No subtitle matches the filters.'], ['No new subtitle has arrived yet.']);
        }

        $this->db->exec('DELETE FROM media_new_subtitles');
        $this->assertHtml($controller->content(new Request('GET', '/partials/new-subtitles', [])), 200, ['No new subtitle has arrived yet.'], ['No subtitle matches the filters.']);
    }

    /** The status menu's counts follow the filters, so a page asks for them again after a change. */
    public function testTheCountsOfTheStatusMenuFollowTheFilters(): void
    {
        $controller = $this->controller();
        $controller->check(new Request('POST', '/', body: ['ids' => [self::ENGLISH]]));
        $controller->ignore(new Request('POST', '/', body: ['ids' => [self::FRENCH]]));

        $waiting = $controller->counts(new Request('POST', '/', body: ['status' => 'waiting']));
        $french = $controller->counts(new Request('POST', '/', body: ['languages' => ['fr']]));

        self::assertSame(['all' => 3, 'waiting' => 1, 'checked' => 1, 'ignored' => 1], json_decode($waiting->getBody(), true, 512, JSON_THROW_ON_ERROR));
        self::assertSame(['all' => 1, 'waiting' => 0, 'checked' => 0, 'ignored' => 1], json_decode($french->getBody(), true, 512, JSON_THROW_ON_ERROR));
    }

    /**
     * A list that holds a selection or a row just marked is not drawn again when a subtitle
     * arrives, so it carries the time it was drawn, and the counts say how many subtitles that
     * wait and match the filters were listed since, leaving out the rows the page shows.
     */
    public function testTheListSaysWhenItWasDrawn(): void
    {
        $html = $this->controller()->content(new Request('GET', '/partials/new-subtitles', ['status' => 'waiting']))->getBody();

        self::assertMatchesRegularExpression('/data-drawn-at="\d{4}-\d\d-\d\d \d\d:\d\d:\d\d"/', $html);
    }

    public function testTheCountsSayHowManySubtitlesArrivedAfterTheListWasDrawn(): void
    {
        $controller = $this->controller();
        $since = '2026-12-03 12:00:00';
        $this->arrive(4, 7, 'EN', '2026-12-03 12:00:05');
        $this->arrive(5, 8, 'EN', '2026-12-03 12:00:00');
        $this->arrive(6, 9, 'EN', '2026-12-03 11:59:59');
        $this->arrive(7, 10, 'EN', '2026-12-03 12:01:00', ignored: true);
        $this->arrive(8, 11, 'EN', '2026-12-03 12:01:00', checked: true);
        $this->arrive(9, 12, 'FR', '2026-12-03 12:01:00');
        $shown = ['shown' => [self::ENGLISH, self::FRENCH, self::TRACK]];

        self::assertSame(3, $this->countsOf($controller, ['status' => 'waiting', 'since' => $since, ...$shown])['arrived'], 'Rows 4, 5, and 9 were listed at or after the drawing and wait.');
        self::assertSame(2, $this->countsOf($controller, ['status' => 'waiting', 'since' => $since, 'shown' => [self::ENGLISH, 5]])['arrived'], 'A row the page shows is left out.');
        self::assertSame(1, $this->countsOf($controller, ['status' => 'waiting', 'languages' => ['fr'], 'since' => $since, ...$shown])['arrived'], 'The filters count.');
        self::assertSame(3, $this->countsOf($controller, ['status' => 'all', 'since' => $since, ...$shown])['arrived'], 'All lists the rows that wait too.');
        self::assertSame(0, $this->countsOf($controller, ['status' => 'checked', 'since' => $since, ...$shown])['arrived'], 'Checked never lists a row that waits.');
        self::assertSame(0, $this->countsOf($controller, ['status' => 'ignored', 'since' => $since, ...$shown])['arrived'], 'Ignored never lists a row that waits.');
        self::assertArrayNotHasKey('arrived', $this->countsOf($controller, ['status' => 'waiting']), 'Without a drawing time there is nothing to count from.');
        self::assertArrayNotHasKey('arrived', $this->countsOf($controller, ['status' => 'waiting', 'since' => 'yesterday']), 'A time that is not one is not read.');
    }

    /**
     * On a list of more than one page, the counts also say how many of the subtitles that
     * arrived land on the page that is shown, which Show Them draws again, so the line above the
     * list never promises rows that another page holds.
     */
    public function testTheCountsSayHowManyArrivalsLandOnTheShownPage(): void
    {
        $controller = $this->controller();
        $since = '2026-12-03 12:00:00';
        foreach (range(101, 126) as $id) {
            $this->arrive($id, $id, 'EN', '2026-12-03 12:00:05');
        }
        $this->arrive(130, 130, 'FR', '2026-12-03 12:00:05');
        $shown = ['since' => $since, 'shown' => [self::ENGLISH, self::FRENCH, self::TRACK]];

        $first = $this->countsOf($controller, ['status' => 'waiting', 'page' => 1, ...$shown]);
        $second = $this->countsOf($controller, ['status' => 'waiting', 'page' => 2, ...$shown]);

        self::assertSame(27, $first['arrived'], 'Every page counts the arrivals of the whole list.');
        self::assertSame(27, $second['arrived']);
        $onFirst = $first['arrivedHere'];
        $onSecond = $second['arrivedHere'];
        self::assertIsInt($onFirst);
        self::assertIsInt($onSecond);
        self::assertGreaterThan(0, $onFirst);
        self::assertGreaterThan(0, $onSecond);
        self::assertSame(27, $onFirst + $onSecond, 'Each arrival lands on one page of the two.');
        self::assertSame(1, $this->countsOf($controller, ['status' => 'waiting', 'languages' => ['fr'], 'page' => 1, ...$shown])['arrivedHere'] ?? null, 'A list of one page holds every arrival.');
    }

    /**
     * The read of the rows a drawing left unread fills in those rows alone, so the line above the
     * list that an action or Show Them wrote stays when the read answers after it.
     */
    public function testTheReadOfUnreadRowsLeavesTheLineAboveTheList(): void
    {
        $html = $this->controller()->facts(new Request('POST', '/ui/new-subtitles/facts', body: ['ids' => [(string) self::ENGLISH]]))->getBody();

        self::assertStringContainsString('id="new-subtitle-' . self::ENGLISH . '"', $html);
        self::assertStringNotContainsString('new-subtitles-notice', $html);
    }

    public function testTheBarCountsTheFilesAndTracksOfASelection(): void
    {
        $response = $this->controller()->selection(new Request('POST', '/', body: ['ids' => [self::ENGLISH, self::FRENCH, self::TRACK]]));

        self::assertSame(['subtitles' => 3, 'files' => 2, 'tracks' => 1], json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR));
    }

    public function testMoveToTrashOpensTheDeleteDialogLockedToTheSubtitleFilesAlone(): void
    {
        $controller = $this->controller();

        self::assertSame(
            '/partials/ctx-dialog/trash?files%5B0%5D=4&files%5B1%5D=5&library_ids=__all__&files_locked=1',
            $this->responseValue($controller->trash(new Request('POST', '/', body: ['ids' => [self::ENGLISH, self::FRENCH, self::TRACK]])), 'url'),
        );
        $onlyTrack = $controller->trash(new Request('POST', '/', body: ['ids' => [self::TRACK]]));
        self::assertSame('', $this->responseValue($onlyTrack, 'url'));
        self::assertSame('The selection holds no subtitle file, and a track inside a video stays in its video.', $this->responseValue($onlyTrack, 'message'));
    }

    /** While the listing is off, neither the top bar nor its Pages menu shows the page. */
    public function testTheTopBarAlertCountsTheWaitingSubtitlesAndLeavesWhenTheListingIsOff(): void
    {
        $topbar = $this->service(TopbarController::class);

        $alert = $this->newSubtitlesAlert($topbar->alerts(new Request('GET', '/', ['active' => 'new-subtitles']))->getBody());
        self::assertStringContainsString('aria-label="New Subtitles, 3 waiting"', $alert);
        self::assertStringContainsString('is-active', $alert);
        self::assertStringNotContainsString(' hidden', $alert);

        $this->config->setDatabaseSettings(['new_subtitles.languages' => 'en,fr', 'new_subtitles.list_embedded' => '1', 'new_subtitles.enabled' => '0']);
        $off = $topbar->alerts(new Request('GET', '/'))->getBody();
        self::assertStringNotContainsString('id="topbar-alert-new-subtitles"', $off, 'The top bar shows no link to the page.');
        self::assertStringNotContainsString('New Subtitles:', $off, 'The Pages menu lists no row for the page.');
        self::assertStringContainsString('id="topbar-alert-review-matches"', $off, 'The other alert pages stay.');
    }

    /**
     * A subtitle file tagged English whose text reads as French says so in its Alerts column, as
     * the task that checks subtitle languages lists it, and the French file whose text is French
     * says nothing about its language.
     */
    public function testAFileTaggedEnglishWhoseTextIsFrenchSaysWhatItReadsAs(): void
    {
        $this->writeSubtitle(self::ENGLISH, 'en', DialogueInLanguages::srt(DialogueInLanguages::FRENCH));
        $this->writeSubtitle(self::FRENCH, 'fr', DialogueInLanguages::srt(DialogueInLanguages::FRENCH));

        $html = $this->controller()->facts(new Request('POST', '/ui/new-subtitles/facts', body: ['ids' => [(string) self::ENGLISH, (string) self::FRENCH]]))->getBody();

        // Once, in a landing, the row said that it was not read yet, which only the log explains.
        $logger = $this->service(LoggerInterface::class);
        $log = $logger instanceof SpyLogger ? json_encode($logger->entries, JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_UNESCAPED_SLASHES) : '';
        self::assertStringContainsString('>Reads as French<', $this->rowOf(self::ENGLISH, $html), 'The log says: ' . $log);
        self::assertStringContainsString('This subtitle is tagged English, but its text reads as French.', $this->rowOf(self::ENGLISH, $html));
        self::assertStringNotContainsString('Reads as', $this->rowOf(self::FRENCH, $html));
    }

    /**
     * A text too short to tell its language is repaired by Fix Subtitle Files by the language its
     * file's name claims, so the same text in a file named English shows Text errors for its l'm,
     * which the English repairs change, and in a file named French shows none, as Fix changes
     * nothing there, although both files hold the same bytes and share their kept facts.
     */
    public function testAShortTextCountsTheTextErrorsOfTheLanguageItsNameClaims(): void
    {
        $text = "1\n00:00:01,000 --> 00:00:04,000\nWait, l'm coming.\n\n2\n00:00:10,000 --> 00:00:13,000\nOk.\n\n";
        $this->writeSubtitle(self::ENGLISH, 'en', $text);
        $this->writeSubtitle(self::FRENCH, 'fr', $text);
        $this->stampAsScanned(4, $this->libraryPath . '/Example/episode.en.srt');
        $this->stampAsScanned(5, $this->libraryPath . '/Example/episode.fr.srt');

        $html = $this->controller()->facts(new Request('POST', '/ui/new-subtitles/facts', body: ['ids' => [(string) self::ENGLISH, (string) self::FRENCH]]))->getBody();

        self::assertSame(1, RowCast::int($this->db->querySingle('SELECT COUNT(*) FROM runtime.cache_subtitle_content_facts')), 'The two files share one read of their bytes.');
        self::assertStringContainsString('>Text errors<', $this->rowOf(self::ENGLISH, $html));
        self::assertStringNotContainsString('Text errors', $this->rowOf(self::FRENCH, $html));
    }

    /**
     * A subtitle file another program rewrote in place keeps its row's hash until a scan sees it,
     * so the row reads its text again once the file's size or modified time is not what the
     * library holds, and does not show what its old text read as.
     */
    public function testASubtitleRewrittenInPlaceIsReadAgainBeforeTheNextScan(): void
    {
        $path = $this->libraryPath . '/Example/episode.en.srt';
        $this->writeSubtitle(self::ENGLISH, 'en', DialogueInLanguages::srt(DialogueInLanguages::ENGLISH));
        $this->stampAsScanned(4, $path);
        $facts = fn(): string => $this->rowOf(self::ENGLISH, $this->controller()->facts(new Request('POST', '/ui/new-subtitles/facts', body: ['ids' => [(string) self::ENGLISH]]))->getBody());
        self::assertStringNotContainsString('Reads as', $facts(), 'The English text reads as English.');

        file_put_contents($path, DialogueInLanguages::srt(DialogueInLanguages::FRENCH, 6));
        touch($path, time() + 60);

        self::assertStringContainsString('>Reads as French<', $facts(), 'The text another program wrote is read before the next scan.');
        self::assertSame(SubtitleContentHash::ofBytes(DialogueInLanguages::srt(DialogueInLanguages::ENGLISH)), $this->column(self::ENGLISH, 'subtitle_hash'), 'The row keeps its hash, which a scan updates.');

        $this->stampAsScanned(4, $path);
        $this->db->exec("UPDATE media_new_subtitles SET subtitle_hash = '" . SubtitleContentHash::ofBytes((string) file_get_contents($path)) . "' WHERE id = " . self::ENGLISH);
        self::assertStringContainsString('>Reads as French<', $facts(), 'Once a scan took the new hash, the row reads it by its hash.');
    }

    /**
     * Each version of a rewritten subtitle is read once: a rewrite that keeps the size, a file
     * replaced by a rename, and a file left alone are read again only when their size or modified
     * time changed, and a drawing after a read reads nothing. A rewrite that keeps both the size
     * and the second is not seen, because the scan tells a changed file by the same two values.
     */
    public function testEachVersionOfARewrittenSubtitleIsReadOnce(): void
    {
        $path = $this->libraryPath . '/Example/episode.en.srt';
        $this->writeSubtitle(self::ENGLISH, 'en', DialogueInLanguages::srt(DialogueInLanguages::ENGLISH));
        touch($path, time() - 600);
        $this->stampAsScanned(4, $path);
        $reads = fn(): int => RowCast::int($this->db->querySingle('SELECT COUNT(*) FROM runtime.cache_subtitle_content_facts'));
        $facts = fn(): string => $this->rowOf(self::ENGLISH, $this->controller()->facts(new Request('POST', '/ui/new-subtitles/facts', body: ['ids' => [(string) self::ENGLISH]]))->getBody());
        $facts();
        $first = $reads();
        $facts();
        self::assertSame($first, $reads(), 'A file left alone is not read again.');

        // A rewrite that keeps the size, a minute later.
        $english = (string) file_get_contents($path);
        file_put_contents($path, strrev($english));
        self::assertSame(strlen($english), (int) filesize($path));
        $rewrittenAt = time() - 540;
        touch($path, $rewrittenAt);
        $facts();
        $afterRewrite = $reads();
        self::assertGreaterThan($first, $afterRewrite, 'A rewrite that keeps the size is read.');
        $facts();
        self::assertSame($afterRewrite, $reads(), 'Its version is read once.');

        // A rewrite in the same second with the same size is the same version to the scan too.
        file_put_contents($path, $english);
        touch($path, $rewrittenAt);
        $facts();
        self::assertSame($afterRewrite, $reads(), 'A rewrite that keeps the size and the second is not seen.');

        // A file replaced by a rename keeps the time it was written at.
        $replacement = $this->libraryPath . '/Example/episode.en.srt.part';
        file_put_contents($replacement, DialogueInLanguages::srt(DialogueInLanguages::FRENCH, 6));
        touch($replacement, time() - 480);
        self::assertTrue(rename($replacement, $path));
        self::assertStringContainsString('>Reads as French<', $facts(), 'The text the rename brought is read.');
        $afterRename = $reads();
        self::assertGreaterThan($afterRewrite, $afterRename);
        $facts();
        self::assertSame($afterRename, $reads(), 'Its version is read once.');
    }

    /**
     * A person with one language and List Subtitles with No Language on sees the Language filter,
     * with No language as its first button, so the subtitles that have no language can be listed.
     */
    public function testOneLanguageAndNoLanguageShowTheLanguageFilterWithNoLanguageFirst(): void
    {
        $this->config->setDatabaseSettings(['new_subtitles.languages' => 'en', 'new_subtitles.list_no_language' => '1', 'new_subtitles.list_embedded' => '1']);

        $html = $this->controller()->content(new Request('GET', '/partials/new-subtitles', ['status' => 'waiting']))->getBody();

        self::assertSame(1, preg_match('/<div class="segmented-control segmented-control--sm" data-ns-languages>(.*?)<\/div>/s', $html, $filter), 'The page draws the Language filter.');
        preg_match_all('/name="languages\[\]" value="([^"]*)"/', $filter[1] ?? '', $values);
        self::assertSame(['', 'none', 'en'], $values[1], 'All, then No language, then English.');

        $this->config->setDatabaseSettings(['new_subtitles.languages' => 'en', 'new_subtitles.list_no_language' => '0', 'new_subtitles.list_embedded' => '1']);
        $alone = $this->controller()->content(new Request('GET', '/partials/new-subtitles', ['status' => 'waiting']))->getBody();
        self::assertStringNotContainsString('data-ns-languages', $alone, 'One language alone needs no filter.');
    }

    /**
     * The Default flag of a subtitle file lights only when its name carries the default part, as
     * Plex and Jellyfin read it, and a track inside the video takes its own flag.
     */
    public function testAFileIsDefaultOnlyWhenItsNameSaysSo(): void
    {
        $this->db->exec("UPDATE media_files SET file_path = '" . $this->libraryPath . "/Example/episode.fr.default.srt', filename = 'episode.fr.default.srt' WHERE id = 5");

        $html = $this->controller()->content(new Request('GET', '/partials/new-subtitles', ['status' => 'waiting']))->getBody();

        self::assertStringContainsString('data-tooltip="Default"', $this->rowOf(self::FRENCH, $html));
        self::assertStringNotContainsString('data-tooltip="Default"', $this->rowOf(self::ENGLISH, $html));
    }

    /**
     * A subtitle file's row names it the way a player does, by its language, with the end of its
     * name after its video's name under it beside the button that copies its full path, and draws
     * no file icon, file box, or External Subtitle. Its Move to Trash button is sized as the
     * buttons beside it.
     */
    public function testAFileRowNamesItsLanguageOverTheEndOfItsName(): void
    {
        $html = $this->controller()->content(new Request('GET', '/partials/new-subtitles', ['status' => 'waiting']))->getBody();
        $row = $this->rowOf(self::ENGLISH, $html);

        self::assertSame(1, preg_match('/<span class="ns-subtitle">\s*<span class="ns-lang">.*?<span class="ns-lang-name"><bdi>English<\/bdi><\/span>\s*<\/span>\s*<span class="ns-subtitle-detail">\s*<span class="ns-subtitle-text" data-tooltip="episode.en.srt"><bdi>.en.srt<\/bdi><\/span>\s*<button type="button" class="ns-copy"/s', $row), 'The language stands over the end of the name and the copy button.');
        self::assertStringNotContainsString('External Subtitle', $row);
        self::assertStringNotContainsString('sm-tn', $row);
        self::assertStringNotContainsString('sm-origin', $row);
        self::assertSame(1, preg_match('/<button type="button" class="btn btn--sm btn--danger ns-icon-btn" data-action="new-subtitles.open"/', $row), 'The trash button has the padding of a small button.');
        self::assertStringNotContainsString('btn--icon', $row);
    }

    /**
     * A file whose name does not start with its video's name shows its whole name under its
     * language, because the end alone would say nothing of what it is.
     */
    public function testAFileNotNamedAfterItsVideoShowsItsWholeName(): void
    {
        $this->db->exec("UPDATE media_files SET filename = 'Example.Friends.English.srt' WHERE id = 4");

        $row = $this->rowOf(self::ENGLISH, $this->controller()->content(new Request('GET', '/partials/new-subtitles', ['status' => 'waiting']))->getBody());

        self::assertStringContainsString('<span class="ns-subtitle-text" data-tooltip="Example.Friends.English.srt"><bdi>Example.Friends.English.srt</bdi></span>', $row);
    }

    /**
     * A track's row puts its number before its language, with no separate mark that it is a
     * track, and shows its own title under the language, or no second line when it has none.
     */
    public function testATrackRowPutsItsNumberBeforeItsLanguageAndItsTitleUnderIt(): void
    {
        $untitled = $this->trackRow($this->controller()->content(new Request('GET', '/partials/new-subtitles', ['status' => 'waiting']))->getBody());
        self::assertSame(1, preg_match('/<span class="ns-lang">\s*<span class="sm-tn"[^>]*><span class="sr-only">Track <\/span>2<span class="sr-only">,<\/span><\/span>.*?<span class="ns-lang-name"><bdi>English<\/bdi><\/span>\s*<\/span>\s*<\/span>/s', $untitled), 'The number stands before the language, and nothing stands under it.');
        self::assertStringNotContainsString('ns-subtitle-detail', $untitled);
        self::assertStringNotContainsString('sm-origin', $untitled);
        self::assertStringNotContainsString('No title', $untitled);

        $this->db->exec("UPDATE mediainfo_text_tracks SET title = 'Signs & Songs' WHERE media_file_id = 1");
        $titled = $this->trackRow($this->controller()->content(new Request('GET', '/partials/new-subtitles', ['status' => 'waiting']))->getBody());
        self::assertStringContainsString('<span class="ns-subtitle-detail"><span class="ns-subtitle-text" data-tooltip="Signs &amp; Songs"><bdi>Signs &amp; Songs</bdi></span></span>', $titled);
    }

    /**
     * A movie is a group of its own, so its Video cell says which of its videos the subtitle
     * belongs to: the edition and the quality Radarr holds for the file, else the ones Tabularr
     * read from its name, else the resolution MediaInfo measured, so the cell is never empty.
     */
    public function testAMoviesVideoCellNamesItsEditionAndRelease(): void
    {
        $this->db->exec("UPDATE media_titles SET kind = 'movie'");
        $video = fn(): string => $this->videoCell($this->rowOf(self::ENGLISH, $this->controller()->content(new Request('GET', '/partials/new-subtitles', ['status' => 'waiting']))->getBody()));

        self::assertSame('<span class="ns-video"><span class="ns-video-name"><bdi>1080p</bdi></span></span>', $video(), 'With nothing else held, the resolution MediaInfo measured names the video.');

        $now = '2026-11-28 10:00:00';
        $this->insert('media_file_releases', ['media_file_id' => 1, 'quality_name' => 'WEBDL-720p', 'edition' => 'Director\'s Cut', 'parsed_from' => 'episode.mkv', 'parser_version' => 6, 'created_at' => $now, 'updated_at' => $now]);
        self::assertSame('<span class="ns-video"><span class="ns-video-name"><bdi>Director&#039;s Cut</bdi></span><span class="ns-video-detail"><bdi>WEBDL-720p</bdi></span></span>', $video(), 'The name\'s edition and quality name the video.');

        $this->insert('connections', ['id' => 2, 'config_key' => 'radarr', 'name' => 'Radarr', 'type' => 'radarr']);
        $this->insert('mediamanager_files', ['media_file_id' => 1, 'connection_id' => 2, 'service' => 'radarr', 'remote_file_id' => '1', 'quality_name' => 'Bluray-1080p', 'edition' => 'Extended Cut', 'created_at' => $now, 'updated_at' => $now]);
        self::assertSame('<span class="ns-video"><span class="ns-video-name"><bdi>Extended Cut</bdi></span><span class="ns-video-detail"><bdi>Bluray-1080p</bdi></span></span>', $video(), 'What Radarr holds comes before what the name says.');

        $this->db->exec('UPDATE connections SET enabled = 0 WHERE id = 2');
        self::assertSame('<span class="ns-video"><span class="ns-video-name"><bdi>Director&#039;s Cut</bdi></span><span class="ns-video-detail"><bdi>WEBDL-720p</bdi></span></span>', $video(), 'A Radarr turned off gives the video nothing.');
    }

    /**
     * When another video of the same movie draws the same edition and release, the release names
     * its release group after it, as Radarr holds it, else as Tabularr read it from the file's
     * name, so the two rows tell their videos apart. Labels that differ name no group.
     */
    public function testAMoviesVideoCellNamesTheReleaseGroupWhenAnotherVideoDrawsTheSameLabel(): void
    {
        $this->db->exec("UPDATE media_titles SET kind = 'movie'");
        $video = fn(): string => $this->videoCell($this->rowOf(self::ENGLISH, $this->controller()->content(new Request('GET', '/partials/new-subtitles', ['status' => 'waiting']))->getBody()));
        $now = '2026-11-28 10:00:00';
        $this->insert('media_file_releases', ['media_file_id' => 1, 'quality_name' => 'WEBDL-1080p', 'release_group' => 'MADSKY', 'parsed_from' => 'episode.mkv', 'parser_version' => 6, 'created_at' => $now, 'updated_at' => $now]);
        $this->insert('media_file_releases', ['media_file_id' => 3, 'quality_name' => 'WEBDL-720p', 'release_group' => 'TURG', 'parsed_from' => 'unscanned.mkv', 'parser_version' => 6, 'created_at' => $now, 'updated_at' => $now]);
        self::assertSame('<span class="ns-video"><span class="ns-video-name"><bdi>WEBDL-1080p</bdi></span></span>', $video(), 'Labels that differ name no group.');

        $this->db->exec("UPDATE media_file_releases SET quality_name = 'WEBDL-1080p' WHERE media_file_id = 3");
        self::assertSame('<span class="ns-video"><span class="ns-video-name"><bdi>WEBDL-1080p MADSKY</bdi></span></span>', $video(), 'The same label names the group the name holds.');

        $this->insert('connections', ['id' => 2, 'config_key' => 'radarr', 'name' => 'Radarr', 'type' => 'radarr']);
        $this->insert('mediamanager_files', ['media_file_id' => 1, 'connection_id' => 2, 'service' => 'radarr', 'remote_file_id' => '1', 'quality_name' => 'WEBDL-1080p', 'release_group' => 'FLUX', 'created_at' => $now, 'updated_at' => $now]);
        self::assertSame('<span class="ns-video"><span class="ns-video-name"><bdi>WEBDL-1080p FLUX</bdi></span></span>', $video(), 'What Radarr holds comes before what the name says.');

        $this->db->exec("UPDATE media_file_releases SET edition = 'Theatrical'");
        self::assertSame('<span class="ns-video"><span class="ns-video-name"><bdi>Theatrical</bdi></span><span class="ns-video-detail"><bdi>WEBDL-1080p FLUX</bdi></span></span>', $video(), 'An edition over the release counts as part of the label.');

        $this->db->exec("UPDATE media_files SET deleted_at = '2026-11-28 11:00:00' WHERE id = 3");
        self::assertSame('<span class="ns-video"><span class="ns-video-name"><bdi>Theatrical</bdi></span><span class="ns-video-detail"><bdi>WEBDL-1080p</bdi></span></span>', $video(), 'A video that is gone is no other video of the movie.');
    }

    /**
     * A movie's Video cell names its video by the first thing that holds a label: the quality
     * Radarr holds, a source in the name, a resolution in the name, the resolution MediaInfo
     * measured, and, when nothing holds any, the video's file name, its end cut by the column and
     * the whole name in the tooltip, as long as MediaInfo has not read the video. Only that row
     * waits for MediaInfo's read, so the page draws it again when the read is stored.
     */
    public function testAMoviesVideoCellNamesItsVideoByItsFileNameWhenNothingGivesALabel(): void
    {
        $this->db->exec("UPDATE media_titles SET kind = 'movie'");
        $response = fn(): string => $this->rowOf(self::ENGLISH, $this->controller()->content(new Request('GET', '/partials/new-subtitles', ['status' => 'waiting']))->getBody());
        $video = fn(): string => $this->videoCell($response());
        $now = '2026-11-28 10:00:00';

        $this->db->exec('DELETE FROM mediainfo_video_tracks WHERE media_file_id = 1');
        self::assertSame('<span class="ns-video"><span class="ns-video-name" data-tooltip="episode.mkv"><bdi>episode.mkv</bdi></span></span>', $video(), 'With nothing at all, the file name names the video.');
        self::assertMatchesRegularExpression('~data-label-video="1" data-label-wait="[^"]*%2Fmediainfo%2Fread~', $response(), 'The row waits for the video\'s MediaInfo.');

        $this->insert('mediainfo_video_tracks', ['media_file_id' => 1, 'stream_order' => 0, 'unique_id' => 'video-uid', 'format' => 'AVC', 'width' => 1280, 'height' => 720]);
        self::assertSame('<span class="ns-video"><span class="ns-video-name"><bdi>720p</bdi></span></span>', $video(), 'MediaInfo alone gives the resolution.');
        self::assertStringNotContainsString('data-label-wait', $response(), 'A row with a label waits for nothing.');

        $this->insert('media_file_releases', ['media_file_id' => 1, 'resolution' => 2160, 'parsed_from' => 'episode.2160p.mkv', 'parser_version' => 6, 'created_at' => $now, 'updated_at' => $now]);
        self::assertSame('<span class="ns-video"><span class="ns-video-name"><bdi>2160p</bdi></span></span>', $video(), 'A resolution in the name comes before MediaInfo\'s.');

        $this->db->exec("UPDATE media_file_releases SET quality_name = 'WEBDL-2160p' WHERE media_file_id = 1");
        self::assertSame('<span class="ns-video"><span class="ns-video-name"><bdi>WEBDL-2160p</bdi></span></span>', $video(), 'A source in the name gives the quality.');

        $this->insert('connections', ['id' => 2, 'config_key' => 'radarr', 'name' => 'Radarr', 'type' => 'radarr']);
        $this->insert('mediamanager_files', ['media_file_id' => 1, 'connection_id' => 2, 'service' => 'radarr', 'remote_file_id' => '1', 'quality_name' => 'Bluray-1080p', 'created_at' => $now, 'updated_at' => $now]);
        self::assertSame('<span class="ns-video"><span class="ns-video-name"><bdi>Bluray-1080p</bdi></span></span>', $video(), 'The quality Radarr holds comes first.');
    }

    /**
     * Two videos of one movie that nothing gives a label are named by their file names, and when
     * the names are the same, as in two folders, the release group follows each, as it follows
     * any label two videos share.
     */
    public function testTwoVideosNamedByTheSameFileNameAddTheirReleaseGroups(): void
    {
        $this->db->exec("UPDATE media_titles SET kind = 'movie'");
        $video = fn(): string => $this->videoCell($this->rowOf(self::ENGLISH, $this->controller()->content(new Request('GET', '/partials/new-subtitles', ['status' => 'waiting']))->getBody()));
        $now = '2026-11-28 10:00:00';
        $this->db->exec('DELETE FROM mediainfo_video_tracks WHERE media_file_id = 1');
        self::assertSame('<span class="ns-video"><span class="ns-video-name" data-tooltip="episode.mkv"><bdi>episode.mkv</bdi></span></span>', $video(), 'Names that differ name no group.');

        $this->db->exec("UPDATE media_files SET filename = 'episode.mkv', file_path = '" . $this->libraryPath . "/Example/Copy/episode.mkv' WHERE id = 3");
        $this->insert('media_file_releases', ['media_file_id' => 1, 'release_group' => 'NCmt', 'parsed_from' => 'episode.mkv', 'parser_version' => 6, 'created_at' => $now, 'updated_at' => $now]);
        $this->insert('media_file_releases', ['media_file_id' => 3, 'release_group' => 'FLUX', 'parsed_from' => 'episode.mkv', 'parser_version' => 6, 'created_at' => $now, 'updated_at' => $now]);
        self::assertSame('<span class="ns-video"><span class="ns-video-name" data-tooltip="episode.mkv"><bdi>episode.mkv NCmt</bdi></span></span>', $video(), 'The same name adds the group.');

        foreach ([[1, 'Bluray-1080p'], [3, 'Bluray-1080p']] as [$file, $quality]) {
            $this->db->exec("UPDATE media_file_releases SET quality_name = '{$quality}' WHERE media_file_id = {$file}");
        }
        self::assertSame('<span class="ns-video"><span class="ns-video-name"><bdi>Bluray-1080p NCmt</bdi></span></span>', $video(), 'Two videos with a quality are named by it, with the group.');
        $this->db->exec("UPDATE media_file_releases SET quality_name = NULL, resolution = 720 WHERE media_file_id = 3");
        self::assertSame('<span class="ns-video"><span class="ns-video-name"><bdi>Bluray-1080p</bdi></span></span>', $video(), 'A quality and another video\'s resolution differ, so no group.');
    }

    /**
     * When two videos of a movie still read alike with their release group, as two Bluray-1080p
     * NCmt videos do, the release names the video codec after the group, as a release name spells
     * it, so x264 and x265 tell them apart. Nothing more is added when the codec is the same too.
     */
    public function testAMoviesVideoCellNamesTheVideoCodecWhenTheGroupIsTheSameToo(): void
    {
        $this->db->exec("UPDATE media_titles SET kind = 'movie'");
        $video = fn(): string => $this->videoCell($this->rowOf(self::ENGLISH, $this->controller()->content(new Request('GET', '/partials/new-subtitles', ['status' => 'waiting']))->getBody()));
        $now = '2026-11-28 10:00:00';
        foreach ([1 => 'My.Darling.Clementine.1946.mkv', 3 => 'unscanned.mkv'] as $file => $name) {
            $this->insert('media_file_releases', ['media_file_id' => $file, 'quality_name' => 'Bluray-1080p', 'edition' => 'Theatrical', 'release_group' => 'NCmt', 'parsed_from' => $name, 'parser_version' => 6, 'created_at' => $now, 'updated_at' => $now]);
        }
        $this->db->exec("UPDATE mediainfo_video_tracks SET format = 'HEVC', encoded_library_name = 'x265' WHERE media_file_id = 1");
        $this->insert('mediainfo_video_tracks', ['media_file_id' => 3, 'stream_order' => 0, 'unique_id' => 'other-uid', 'format' => 'AVC', 'encoded_library_name' => 'x264', 'width' => 1920, 'height' => 1080]);
        self::assertSame('<span class="ns-video"><span class="ns-video-name"><bdi>Theatrical</bdi></span><span class="ns-video-detail"><bdi>Bluray-1080p NCmt x265</bdi></span></span>', $video(), 'The same group names the video codec.');

        $this->db->exec("UPDATE media_file_releases SET release_group = 'FLUX' WHERE media_file_id = 3");
        self::assertSame('<span class="ns-video"><span class="ns-video-name"><bdi>Theatrical</bdi></span><span class="ns-video-detail"><bdi>Bluray-1080p NCmt</bdi></span></span>', $video(), 'Groups that differ name no codec.');

        $this->db->exec("UPDATE media_file_releases SET release_group = 'NCmt' WHERE media_file_id = 3");
        $this->db->exec("UPDATE mediainfo_video_tracks SET format = 'HEVC', encoded_library_name = 'x265' WHERE media_file_id = 3");
        self::assertSame('<span class="ns-video"><span class="ns-video-name"><bdi>Theatrical</bdi></span><span class="ns-video-detail"><bdi>Bluray-1080p NCmt x265</bdi></span></span>', $video(), 'The same codec adds nothing past it.');
    }

    /** Writes `$text` as the row's subtitle file and keeps the hash of its bytes on the row, as a scan would. */
    /**
     * A group's heading says Movie only for a title that is a movie. A subtitle of a series whose
     * video is not linked to an episode is grouped under its series and says that its episode is
     * not matched, where it once read Movie. The heading shows no poster.
     */
    public function testAGroupSaysMovieOnlyForAMovieAndShowsNoPoster(): void
    {
        $this->db->exec("UPDATE media_titles SET kind = 'series'");
        $series = $this->controller()->content(new Request('GET', '/partials/new-subtitles', ['status' => 'waiting']))->getBody();
        self::assertStringContainsString('<span class="ns-group-sub">Episode not matched</span>', $series);
        self::assertStringNotContainsString('<span class="ns-group-sub">Movie</span>', $series);
        self::assertSame(1, preg_match('/<section[^>]*aria-label="Example &amp; Friends[^"]*, Episode not matched"/', $series), 'The group is named by its series and says its episode is not matched.');
        self::assertStringNotContainsString('poster', $series);

        $this->db->exec("UPDATE media_titles SET kind = 'movie'");
        $movie = $this->controller()->content(new Request('GET', '/partials/new-subtitles', ['status' => 'waiting']))->getBody();
        self::assertStringContainsString('<span class="ns-group-sub">Movie</span>', $movie);
        self::assertStringNotContainsString('Episode not matched', $movie);
    }

    /**
     * A subtitle that a subtitle manager reports before a scan has found its video is listed
     * under the title's own item, which has no episode. When the scan, or anything else, gives the
     * subtitle file the episode's item, the row follows its file, so the page shows its season
     * and episode, and a row whose file did not move stays where it is.
     */
    public function testARowFollowsItsFileToTheEpisodeAScanMovedItTo(): void
    {
        $this->db->exec("UPDATE media_titles SET kind = 'series'");
        $now = "'2026-11-28 10:00:00'";
        $this->db->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (70, 1, 4, $now, $now)");
        $this->db->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES (71, 70, 1, 9, $now, $now)");
        $this->db->exec("INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at) VALUES (72, 1, 'media', $now, $now)");
        $this->db->exec("INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES (71, 72, 1, 1, $now)");

        $this->db->exec('UPDATE media_files SET media_item_id = 72 WHERE id = 4');

        self::assertSame('72', $this->column(self::ENGLISH, 'media_item_id'), 'The row of the moved file names the episode\'s item.');
        self::assertSame('10', $this->column(self::FRENCH, 'media_item_id'), 'A row whose file did not move keeps its item.');
        self::assertSame('10', $this->column(self::TRACK, 'media_item_id'));
        $html = $this->controller()->content(new Request('GET', '/partials/new-subtitles', ['status' => 'waiting']))->getBody();
        self::assertStringContainsString('<span class="ns-group-sub">Season 4</span>', $html);
        self::assertStringContainsString('<span class="ns-video-name ns-video-name--episode"><bdi>S04E09</bdi></span>', $this->rowOf(self::ENGLISH, $html));
        self::assertStringContainsString('data-group="1:4"', $this->rowOf(self::ENGLISH, $html));
    }

    /** The row's button that marks a subtitle reads Checked, and a checked row shows its state as a badge, not as a second button. */
    public function testTheButtonReadsCheckedAndACheckedRowShowsItsStateAsABadge(): void
    {
        $waiting = $this->rowOf(self::ENGLISH, $this->controller()->content(new Request('GET', '/partials/new-subtitles', ['status' => 'waiting']))->getBody());
        self::assertSame(1, preg_match('/<button[^>]*aria-label="Checked"[^>]*data-row-action="mark-checked"[^>]*>.*?<span class="ns-btn-label">Checked<\/span><\/button>/s', $waiting));
        self::assertStringNotContainsString('Mark as Checked', $waiting);

        $this->db->exec("UPDATE media_new_subtitles SET checked_at = '2026-11-28 11:00:00' WHERE id = " . self::ENGLISH);
        $checked = $this->rowOf(self::ENGLISH, $this->controller()->content(new Request('GET', '/partials/new-subtitles', ['status' => 'checked']))->getBody());
        self::assertSame(1, preg_match('/<span class="ns-alerts">\s*(?:<\?php[^>]*\?>\s*)?<span class="badge[^"]*badge--success[^"]*"[^>]*>Checked<\/span>/s', $checked), 'The state is a badge.');
        self::assertStringNotContainsString('data-row-action="mark-checked"', $checked);
    }

    private function writeSubtitle(int $id, string $language, string $text): void
    {
        file_put_contents($this->libraryPath . '/Example/episode.' . $language . '.srt', $text);
        $this->db->exec("UPDATE media_new_subtitles SET subtitle_hash = '" . SubtitleContentHash::ofBytes($text) . "' WHERE id = " . $id);
    }

    /** Gives a file's row the size and modified time the file has now, as a scan records them. */
    private function stampAsScanned(int $fileId, string $path): void
    {
        clearstatcache(true, $path);
        $this->db->exec('UPDATE media_files SET file_size = ' . (int) filesize($path) . ', file_mtime = ' . (int) filemtime($path) . ' WHERE id = ' . $fileId);
    }

    /** The markup of one row in a response. */
    private function rowOf(int $id, string $html): string
    {
        self::assertSame(1, preg_match('/<div class="ns-row[^"]*" id="new-subtitle-' . $id . '".*?(?=<div class="ns-row|$)/s', $html, $match), 'The response draws row ' . $id . '.');

        return $match[0] ?? '';
    }

    /** The Video cell of a row's markup. */
    private function videoCell(string $row): string
    {
        self::assertSame(1, preg_match('/<span class="ns-video">.*?<\/span><\/span>|<span class="ns-video"><\/span>/s', $row, $match), 'The row draws its Video cell.');

        return $match[0] ?? '';
    }

    /** The opening tag of the New Subtitles alert in a render of the top bar's alerts. */
    private function newSubtitlesAlert(string $html): string
    {
        self::assertSame(1, preg_match('/<a id="topbar-alert-new-subtitles"[^>]*>/', $html, $match), 'The top bar draws the New Subtitles alert.');

        return $match[0] ?? '';
    }

    /**
     * Gives the track inside the 120 second video a length of 40 seconds from MediaInfo, a
     * third of the video, with the further columns given.
     */
    /** Keeps a check of track 2 against the speech that found it in sync, which the green check needs. */
    private function keepTrackInSync(): void
    {
        $stamp = SubtitleComparisonRequest::stamp(RowCast::int($this->db->querySingle('SELECT file_size FROM media_files WHERE id = 1')), RowCast::int($this->db->querySingle('SELECT file_mtime FROM media_files WHERE id = 1')));
        $subject = new SpeechCheckSubject(1, $stamp, 'en', null, '', 2, null);
        $this->insert('runtime.cache_speech_checks', [
            'subject_key' => $subject->key(), 'media_file_id' => 1, 'video_stamp' => $stamp, 'stream_order' => 2,
            'subtitle_language' => 'en', 'asked_at' => '2026-12-09 10:00:00', 'checked_at' => '2026-12-09 10:01:00', 'result_json' => SpeechCheckExamples::late(40)->toJson(),
        ]);
    }

    /** The facts of a track whose text was read, as the facts reader gives them: the cleaner found nothing and the text reads as English. */
    private static function trackText(int $cues, int $firstMs, int $lastMs): SubtitleContentFacts
    {
        return new SubtitleContentFacts($cues, $firstMs, $lastMs, 0, '', '', new LanguageDetection('EN', 0.99, null, 0.0, LanguageEvidence::Sufficient));
    }

    private function shortTrack(string $set = ''): void
    {
        $this->db->exec('UPDATE mediainfo_text_tracks SET duration = 40, element_count = 20' . ($set === '' ? '' : ', ' . $set) . ' WHERE media_file_id = 1');
    }

    /** Answers the page's read of the track's cues with `$read`, and asks that it reads once when `$once` is set. */
    private function answerTrackCues(EmbeddedTrackCueRead $read, bool $once = false): void
    {
        $cues = $this->createMock(EmbeddedTrackCueFacts::class);
        $cues->expects($once ? self::once() : self::atLeastOnce())->method('read')
            ->with(1, $this->libraryPath . '/Example/episode.mkv', [2 => null], NewSubtitleRows::IMAGE_NOT_CHECKED, true)
            ->willReturn([2 => $read]);
        $this->replaceService(EmbeddedTrackCueFacts::class, $cues);
    }

    /** The answer of the request that reads the rows the page drew as not read yet, the track among them. */
    private function readFacts(): string
    {
        return $this->controller()->facts(new Request('POST', '/ui/new-subtitles/facts', body: ['ids' => [(string) self::TRACK]]))->getBody();
    }

    /** The markup of the track's row in a response. */
    private function trackRow(string $html): string
    {
        self::assertSame(1, preg_match('/<div class="ns-row[^"]*" id="new-subtitle-' . self::TRACK . '".*?(?=<div class="ns-row|$)/s', $html, $match), 'The response draws the track row.');

        return $match[0] ?? '';
    }

    /** Lists `$count` more English tracks of the episode's video, numbered from `$from`, each waiting. */
    private function seedTracks(int $count, int $from = 100): void
    {
        $this->db->exec('BEGIN');
        for ($number = $from; $number < $from + $count; $number++) {
            $this->db->exec("INSERT INTO media_new_subtitles (media_item_id, media_file_id, track_number, subtitle_hash, source_kind, reason_kind, listed_at, language)
                VALUES (10, 1, {$number}, 'track-{$number}', 'embedded', 'new', '2026-11-28 10:00:00', 'EN')");
        }
        $this->db->exec('COMMIT');
    }

    /**
     * @param array<string, mixed> $body
     * @return array<mixed>
     */
    private function countsOf(NewSubtitlesController $controller, array $body): array
    {
        $counts = json_decode($controller->counts(new Request('POST', '/', body: $body))->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($counts);

        return $counts;
    }

    /** A track of the episode's video listed at this time, which waits unless it is ignored or checked. */
    private function arrive(int $id, int $track, string $language, string $listedAt, bool $ignored = false, bool $checked = false): void
    {
        $this->insert('media_new_subtitles', [
            'id' => $id, 'media_item_id' => 10, 'media_file_id' => 1, 'track_number' => $track,
            'subtitle_hash' => 'arrival-' . $id, 'source_kind' => 'embedded', 'reason_kind' => 'new', 'listed_at' => $listedAt,
            'language' => $language, 'ignored_at' => $ignored ? $listedAt : null, 'checked_at' => $checked ? $listedAt : null,
        ]);
    }

    private function controller(): NewSubtitlesController
    {
        return $this->service(NewSubtitlesController::class);
    }

    private function column(int $id, string $column): ?string
    {
        $value = $this->db->querySingle('SELECT ' . $column . ' FROM media_new_subtitles WHERE id = ' . $id);

        return $value === null ? null : RowCast::string($value);
    }
}
