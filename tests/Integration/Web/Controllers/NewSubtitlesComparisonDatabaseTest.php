<?php

declare(strict_types=1);

namespace Tests\Integration\Web\Controllers;

use App\Core\Models\Result;
use App\Core\Utils\RowCast;
use App\MediaProcessing\Subtitles\Analysis\Embedded\EmbeddedSubtitleAnalysis;
use App\MediaProcessing\Subtitles\Analysis\Embedded\EmbeddedSubtitleAnalysisService;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleReads;
use App\MediaProcessing\Subtitles\Checks\SubtitleChecks;
use App\MediaProcessing\Subtitles\Checks\SubtitleContentHash;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextCache;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextExtractionLauncher;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextKey;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextState;
use App\MediaProcessing\Subtitles\Facts\SubtitleComparisonRequest;
use App\MediaProcessing\Subtitles\Facts\SubtitleComparisonService;
use App\MediaProcessing\Subtitles\Speech\SpeechCheck;
use App\MediaProcessing\Subtitles\Speech\SpeechCheckSetting;
use App\MediaProcessing\Subtitles\Speech\SpeechCheckSubject;
use App\MediaProcessing\Subtitles\Timing\DialogueCues;
use App\Web\Controllers\NewSubtitlesController;
use App\Web\Http\Request;
use SQLite3;
use Tests\Support\Speech\SpeechCheckExamples;
use Tests\Support\Subtitles\DialogueInLanguages;
use Tests\Support\Web\ControllerDatabaseTest;

/**
 * The timing comparison of New Subtitles through the page's own requests, over a migrated
 * library with real subtitle files: the reference it chooses, what the row says, the Basic Sync
 * button, the wait for an extraction, and what is kept.
 *
 * The library's episode is four and a half minutes long and has an English text track, number 2, and the
 * subtitle under test is a file beside the episode. A test answers for the track's extracted text through Edit Tracks'
 * analysis, and the extraction's worker never starts, because its launcher is replaced.
 */
final class NewSubtitlesComparisonDatabaseTest extends ControllerDatabaseTest
{
    private const int ROW = 1;

    /** @var array<string, EmbeddedSubtitleAnalysis> */
    private array $extracted = [];

    private int $launches = 0;

    /**
     * Whether every other subtitle of the episode has a kept check against the speech that found
     * it in sync, which a reference needs, so a test of how the comparison pairs lines has its
     * references at hand. A test of which subtitles may be a reference turns it off.
     */
    private bool $referencesInSync = true;

    /** @var list<bool> whether each launch was one that waits while a library scan runs */
    private array $background = [];

    protected function setUp(): void
    {
        parent::setUp();
        // The comparison alone, as it is while new subtitles are not checked against the speech.
        $this->config->setDatabaseSettings(['new_subtitles.languages' => 'en,fr', SpeechCheckSetting::KEY => 'off']);
        $this->db->exec('UPDATE mediainfo_general_tracks SET duration = 270 WHERE media_file_id = 1');
        $analysisService = $this->createStub(EmbeddedSubtitleAnalysisService::class);
        $analysisService->method('ready')->willReturnCallback(fn(): array => $this->extracted);
        $analysisService->method('analyze')->willReturnCallback(fn($manifest, array $existing): array => $existing);
        $this->replaceService(EmbeddedSubtitleAnalysisService::class, $analysisService);
        $launcher = $this->createStub(EmbeddedTextExtractionLauncher::class);
        $launcher->method('launch')->willReturnCallback(function (EmbeddedTextKey $key, bool $background = false): Result {
            $this->launches++;
            $this->background[] = $background;

            return Result::success();
        });
        $this->replaceService(EmbeddedTextExtractionLauncher::class, $launcher);
    }

    public function testASubtitleLateAgainstTheExtractedTrackSaysByHowMuchAndOffersBasicSync(): void
    {
        $this->extracted = ['text:order:2' => $this->track(self::lines('English'))];
        $this->listFile('episode.en.srt', self::lines('English', 1_400));

        $row = $this->readRow();

        self::assertStringContainsString('Runs 1.4 s late', $row);
        self::assertStringContainsString('Moved 1.4 seconds earlier, 40 of its 40 spoken lines start within half a second of the same line there.', $row);
        self::assertStringContainsString('/partials/subtitles?file_ids[]=1&amp;opened_ids[]=4&amp;new_subtitle=1&amp;speed=none&amp;offset=-1400', $row);
        self::assertStringNotContainsString('data-unread', $row);
        self::assertStringNotContainsString('in sync', strtolower(strip_tags($row)));

        $drawn = $this->pageRow();
        self::assertStringContainsString('Runs 1.4 s late', $drawn, 'The page draws the kept answer.');
        self::assertStringNotContainsString('data-unread', $drawn);
    }

    public function testASubtitleInAnotherLanguageIsComparedByWhenItsLinesStart(): void
    {
        $this->db->exec('DELETE FROM mediainfo_text_tracks WHERE media_file_id = 1');
        file_put_contents($this->libraryPath . '/Example/episode.en.srt', self::srt(self::lines('English')));
        $this->listFile('episode.fr.srt', self::lines('Francais', -2_000), 'FR');

        $row = $this->readRow();

        self::assertStringContainsString('about 2 seconds early against the English subtitle file beside the video', $row);
        self::assertStringContainsString('start within half a second of a line there', $row);
        self::assertStringContainsString('speed=none&amp;offset=2000', $row);
    }

    /**
     * A reference file in the subtitle's own language is named by the flag that tells it from the
     * subtitle, and by its name only when no flag does.
     */
    public function testAReferenceFileInTheSameLanguageIsNamedByTheFlagThatTellsItApart(): void
    {
        $this->db->exec('DELETE FROM mediainfo_text_tracks WHERE media_file_id = 1');
        file_put_contents($this->libraryPath . '/Example/episode.en.hi.srt', self::srt(self::lines('English')));
        $this->listFile('episode.en.srt', self::lines('English', 1_400));

        $row = $this->readRow();

        self::assertStringContainsString('about 1.4 seconds late against the English subtitle file for the hearing impaired beside the video', $row);
        self::assertStringNotContainsString('episode.en.hi.srt beside the video', $row);
    }

    public function testAReferenceFileNoFlagTellsApartIsNamedByItsFileName(): void
    {
        $this->db->exec('DELETE FROM mediainfo_text_tracks WHERE media_file_id = 1');
        file_put_contents($this->libraryPath . '/Example/episode.en.1.srt', self::srt(self::lines('English')));
        $this->listFile('episode.en.srt', self::lines('English', 1_400));

        $row = $this->readRow();

        self::assertStringContainsString('about 1.4 seconds late against the subtitle file episode.en.1.srt beside the video', $row);
    }

    public function testASubtitleThatLinesUpShowsTheCheckAndSaysHowClosely(): void
    {
        $this->extracted = ['text:order:2' => $this->track(self::lines('English'))];
        $this->listFile('episode.en.srt', self::lines('English', 100));

        $this->keepFileCheck($this->libraryPath . '/Example/episode.en.srt', SpeechCheckExamples::late(40));
        $row = $this->readRow();

        self::assertStringContainsString('class="ns-ok"', $row);
        self::assertStringContainsString('The lines of this subtitle start within about 0.1 seconds of the English subtitle inside the video', $row);
        self::assertStringNotContainsString('offset=', $row);
    }

    public function testAVideoWithNoOtherSubtitleShowsNoTimingResult(): void
    {
        $this->db->exec('DELETE FROM mediainfo_text_tracks WHERE media_file_id = 1');
        $this->listFile('episode.en.srt', self::lines('English', 1_400));

        $this->keepFileCheck($this->libraryPath . '/Example/episode.en.srt', SpeechCheckExamples::late(40));
        $row = $this->readRow();

        self::assertStringNotContainsString('Timing not checked', $row);
        self::assertStringNotContainsString('no other subtitle file beside it', $row);
        self::assertStringContainsString('class="ns-ok"', $row, 'Nothing asks for a look.');
        self::assertStringNotContainsString('data-unread', $row, 'The row is read, so the page asks for it no more.');
        self::assertSame(0, $this->launches);
    }

    public function testATrackNotExtractedYetStartsTheExtractionAndTheRowWaitsForIt(): void
    {
        $this->listFile('episode.en.srt', self::lines('English', 1_400));

        $row = $this->readRow();

        self::assertSame(1, $this->launches);
        self::assertStringContainsString('Timing check running', $row);
        self::assertStringContainsString('Tabularr is extracting the English subtitle inside the video', $row);
        self::assertStringContainsString('data-unread', $row);
        self::assertStringContainsString('data-facts-video="1"', $row, 'The row waits for the video, not for the subtitle file.');
        self::assertSame(1, preg_match('/data-facts-wait="([^"]+)"/', $row, $wait));
        self::assertStringContainsString(rawurlencode('/subtitles/embedded/1'), html_entity_decode($wait[1] ?? ''));
    }

    /**
     * The extraction the page's own read starts is one a person waits on, so it runs during a
     * library scan, while the one Read New Subtitles starts waits for the scan to end.
     */
    public function testThePagesReadStartsAnExtractionAPersonWaitsOn(): void
    {
        $this->listFile('episode.en.srt', self::lines('English', 1_400));

        $this->readRow();

        self::assertSame([false], $this->background);
    }

    public function testReadNewSubtitlesStartsAnExtractionThatWaitsForAScan(): void
    {
        $this->listFile('episode.en.srt', self::lines('English', 1_400));
        $listings = $this->service(SubtitleChecks::class)->listingsByIds([self::ROW]);
        self::assertTrue($listings->isSuccess());
        $this->keepReferencesInSync();

        $waiting = $this->service(NewSubtitleReads::class)->readRows($listings->getValue());

        self::assertSame([[self::ROW], [true]], [$waiting, $this->background]);
        $this->background = [];
        self::assertSame(EmbeddedTextState::Pending, $this->service(EmbeddedTextCache::class)->lookup(1, $this->libraryPath . '/Example/episode.mkv')->state);
        self::assertSame([], $this->background, 'The page joins the queued request rather than start another.');
    }

    public function testAReferenceWhoseLinesDoNotAgreeGivesNoAnswer(): void
    {
        $this->extracted = ['text:order:2' => $this->track(self::lines('Other', 0, 4_513))];
        $this->listFile('episode.en.srt', self::lines('English'));

        $row = $this->readRow();

        self::assertStringContainsString('Timing unclear', $row);
        self::assertStringNotContainsString('offset=', $row);
    }

    public function testAReplacedVideoIsComparedAgain(): void
    {
        $this->extracted = ['text:order:2' => $this->track(self::lines('English'))];
        $this->listFile('episode.en.srt', self::lines('English', 1_400));
        $this->readRow();

        $this->db->exec('UPDATE media_files SET file_mtime = file_mtime + 60 WHERE id = 1');
        $drawn = $this->pageRow();

        self::assertStringContainsString('Timing check waiting', $drawn);
        self::assertStringContainsString('data-unread', $drawn);
    }

    /**
     * An image subtitle inside the video has no text, but each of its images shows while a line
     * is spoken, so the subtitle is compared with when its images appear and disappear.
     */
    public function testAnImageSubtitleInsideTheVideoIsComparedByWhenItsImagesShow(): void
    {
        $this->db->exec('DELETE FROM mediainfo_text_tracks WHERE media_file_id = 1');
        $this->insert('mediainfo_text_tracks', ['media_file_id' => 1, 'stream_order' => 3, 'format' => 'PGS', 'language' => 'eng']);
        $this->extracted = ['text:order:3' => $this->images('text:order:3', self::lines('English'))];
        $this->listFile('episode.en.srt', self::lines('English', 1_400));

        $row = $this->readRow();

        self::assertStringContainsString('about 1.4 seconds late against the English image subtitle inside the video', $row);
        self::assertStringContainsString('start within half a second of a line there', $row);
        self::assertStringContainsString('speed=none&amp;offset=-1400', $row);
        self::assertSame(0, $this->launches);
    }

    /** An image subtitle whose images are not timed yet is timed by the extraction, and the row waits for it. */
    public function testAnImageSubtitleNotTimedYetStartsTheExtraction(): void
    {
        $this->db->exec('DELETE FROM mediainfo_text_tracks WHERE media_file_id = 1');
        $this->insert('mediainfo_text_tracks', ['media_file_id' => 1, 'stream_order' => 3, 'format' => 'PGS', 'language' => 'eng']);
        $this->listFile('episode.en.srt', self::lines('English', 1_400));

        $row = $this->readRow();

        self::assertSame(1, $this->launches);
        self::assertStringContainsString('Tabularr is extracting the English image subtitle inside the video', $row);
    }

    /** A text track Tabularr has already extracted pairs by text, so it comes before an image subtitle. */
    public function testAnExtractedTextTrackComesBeforeAnImageSubtitle(): void
    {
        $this->insert('mediainfo_text_tracks', ['media_file_id' => 1, 'stream_order' => 3, 'format' => 'PGS', 'language' => 'eng']);
        $this->extracted = [
            'text:order:2' => $this->track(self::lines('English')),
            'text:order:3' => $this->images('text:order:3', self::lines('English', 3_000)),
        ];
        $this->listFile('episode.en.srt', self::lines('English', 1_400));

        self::assertStringContainsString('Runs 1.4 s late', $this->readRow());
    }

    /**
     * A kept comparison holds only while the reference file is the one it was compared with, so
     * when a sync moves the reference, as Ask Bazarr to Sync does, the row compares again rather
     * than say the subtitle is late against lines that have since moved.
     */
    public function testAReferenceFileThatChangedIsComparedAgain(): void
    {
        $this->db->exec('DELETE FROM mediainfo_text_tracks WHERE media_file_id = 1');
        $reference = $this->libraryPath . '/Example/episode.en.hi.srt';
        file_put_contents($reference, self::srt(self::lines('English')));
        $this->listFile('episode.en.srt', self::lines('English', 1_400));
        self::assertStringContainsString('about 1.4 seconds late against the English subtitle file for the hearing impaired beside the video', $this->readRow());

        file_put_contents($reference, self::srt(self::lines('English', 1_300)));
        touch($reference, time() + 60);

        $drawn = $this->pageRow();
        self::assertStringContainsString('Timing check waiting', $drawn, 'The kept answer no longer holds once its reference changed.');
        self::assertStringNotContainsString('About 1.4 seconds late', $drawn);
        self::assertStringContainsString('The lines of this subtitle start within about 0.1 seconds of the English subtitle file for the hearing impaired beside the video', $this->readRow());
    }

    /**
     * A subtitle another program rewrote in place, such as a sync that moved its lines, keeps its
     * row's hash until the next scan, so its kept answer is not shown, and it is compared again
     * as it is now.
     */
    public function testASubtitleRewrittenInPlaceIsComparedAgainBeforeTheNextScan(): void
    {
        $this->db->exec('DELETE FROM mediainfo_text_tracks WHERE media_file_id = 1');
        $reference = $this->libraryPath . '/Example/episode.en.hi.srt';
        file_put_contents($reference, self::srt(self::lines('English')));
        $this->listFile('episode.en.srt', self::lines('English', 1_400));
        $subject = $this->libraryPath . '/Example/episode.en.srt';
        clearstatcache(true, $subject);
        $this->db->exec('UPDATE media_files SET file_size = ' . (int) filesize($subject) . ', file_mtime = ' . (int) filemtime($subject) . ' WHERE id = 4');
        self::assertStringContainsString('about 1.4 seconds late against the English subtitle file for the hearing impaired beside the video', $this->readRow());

        file_put_contents($subject, self::srt(self::lines('English', 100)));
        touch($subject, time() + 60);

        $drawn = $this->pageRow();
        self::assertStringContainsString('Tabularr has not read the cues of this subtitle yet.', $drawn, 'What was kept is of the old text, so the row asks to be read again.');
        self::assertStringContainsString('data-unread', $drawn);
        self::assertStringNotContainsString('1.4 s', $drawn);
        self::assertStringContainsString('The lines of this subtitle start within about 0.1 seconds of the English subtitle file for the hearing impaired beside the video', $this->readRow());
    }

    /** A reference file that is gone, renamed or deleted, is no longer the reference, and the row names the one it compares with now. */
    public function testAReferenceFileThatIsGoneIsReplacedByTheNextOneByItsCurrentName(): void
    {
        $this->db->exec('DELETE FROM mediainfo_text_tracks WHERE media_file_id = 1');
        $first = $this->libraryPath . '/Example/episode.en.hi.srt';
        file_put_contents($first, self::srt(self::lines('English')));
        $this->listFile('episode.en.srt', self::lines('English', 1_400));
        self::assertStringContainsString('against the English subtitle file for the hearing impaired beside the video', $this->readRow());

        unlink($first);
        file_put_contents($this->libraryPath . '/Example/episode.fr.srt', self::srt(self::lines('Francais', -600)));

        self::assertStringContainsString('Timing check waiting', $this->pageRow());
        self::assertStringContainsString('about 2 seconds late against the French subtitle file beside the video', $this->readRow());
    }

    /**
     * While every new subtitle is checked against the speech, a text track no check has heard is
     * passed over, and its check and the subtitle's own are asked for, so a track out of sync with
     * its audio is never the reference a subtitle is moved to.
     */
    public function testATrackNoCheckHasHeardIsNoReferenceWhileEveryNewSubtitleIsChecked(): void
    {
        $this->referencesInSync = false;
        $this->config->setDatabaseSettings(['new_subtitles.languages' => 'en,fr', SpeechCheckSetting::KEY => 'every']);
        $this->extracted = ['text:order:2' => $this->track(self::lines('English'))];
        $this->listFile('episode.en.srt', self::lines('English', 1_400));

        $row = $this->readRow();

        self::assertStringNotContainsString('Runs 1.4 s late', $row);
        self::assertStringContainsString('Checking against the audio', $row);
        self::assertSame(1, (int) $this->db->querySingle('SELECT COUNT(*) FROM runtime.cache_speech_checks WHERE subtitle_path IS NULL AND stream_order = 2'));
        self::assertSame(1, (int) $this->db->querySingle('SELECT COUNT(*) FROM runtime.cache_speech_checks WHERE subtitle_path IS NOT NULL'));
    }

    /**
     * Two subtitle files off by the same amount line up with each other, so while nobody has
     * checked the other file against the speech it is no reference: the new one is not called
     * right, no Basic Sync copies the other file's error, the other file's check is asked for, and
     * the new subtitle's own check decides. A file the check found off is never a reference.
     */
    public function testTwoFilesOffByTheSameAmountDoNotCallTheNewOneRight(): void
    {
        $this->referencesInSync = false;
        $this->config->setDatabaseSettings(['new_subtitles.languages' => 'en,fr', SpeechCheckSetting::KEY => 'every']);
        $this->db->exec('DELETE FROM mediainfo_text_tracks WHERE media_file_id = 1');
        $other = $this->libraryPath . '/Example/episode.en.hi.srt';
        file_put_contents($other, self::srt(self::lines('English', 1_400)));
        $this->listFile('episode.en.srt', self::lines('English', 1_400));

        $row = $this->readRow();

        self::assertStringNotContainsString('start at the same moments as', $row);
        self::assertStringNotContainsString('class="ns-ok"', $row);
        self::assertStringNotContainsString('offset=', $row, 'No Basic Sync is offered against the other file.');
        self::assertStringContainsString('Checking against the audio', $row, 'The new subtitle\'s own check decides.');
        self::assertSame(1, (int) $this->db->querySingle("SELECT COUNT(*) FROM runtime.cache_speech_checks WHERE subtitle_path LIKE '%episode.en.hi.srt'"), 'The other file\'s check is asked for.');

        $this->db->exec('DELETE FROM runtime.cache_subtitle_timing_comparisons');
        $this->keepFileCheck($other, SpeechCheckExamples::late(1_400));
        $offRow = $this->readRow();
        self::assertStringNotContainsString('start at the same moments as', $offRow, 'A file the check found off is never a reference.');
        self::assertStringNotContainsString('offset=', $offRow);
    }

    /** A subtitle file the check against the speech found in sync is the reference. */
    public function testAFileTheSpeechFoundInSyncIsTheReference(): void
    {
        $this->referencesInSync = false;
        $this->db->exec('DELETE FROM mediainfo_text_tracks WHERE media_file_id = 1');
        $other = $this->libraryPath . '/Example/episode.en.hi.srt';
        file_put_contents($other, self::srt(self::lines('English')));
        $this->keepFileCheck($other, SpeechCheckExamples::late(40));
        $this->listFile('episode.en.srt', self::lines('English', 1_400));

        $row = $this->readRow();

        self::assertStringContainsString('about 1.4 seconds late against the English subtitle file for the hearing impaired beside the video', $row);
        self::assertStringContainsString('speed=none&amp;offset=-1400', $row);
    }

    /**
     * A PGS track nobody has checked against the speech is passed over, and no check is asked for
     * it, because a check reads the times of a text subtitle's lines.
     */
    public function testAPgsTrackNotCheckedYetIsPassedOver(): void
    {
        $this->referencesInSync = false;
        $this->config->setDatabaseSettings(['new_subtitles.languages' => 'en,fr', SpeechCheckSetting::KEY => 'every']);
        $this->db->exec('DELETE FROM mediainfo_text_tracks WHERE media_file_id = 1');
        $this->insert('mediainfo_text_tracks', ['media_file_id' => 1, 'stream_order' => 3, 'format' => 'PGS', 'language' => 'eng']);
        $this->extracted = ['text:order:3' => $this->images('text:order:3', self::lines('English'))];
        $this->listFile('episode.en.srt', self::lines('English', 1_400));

        $row = $this->readRow();

        self::assertStringNotContainsString('image subtitle inside the video', $row);
        self::assertStringNotContainsString('offset=', $row);
        self::assertSame(0, (int) $this->db->querySingle('SELECT COUNT(*) FROM runtime.cache_speech_checks WHERE stream_order = 3'));
    }

    /**
     * A reference is only a subtitle the check against the speech found in sync, so a video whose
     * other subtitles no check found in sync, such as a PGS track, which no check can hear, or a
     * text track whose check has not run, is not extracted for the comparison, which would read
     * the whole video for a reference it then passes over. The text track's check is asked for,
     * which extracts the video once in the background.
     */
    public function testNoExtractionStartsForAReferenceNoCheckFoundInSync(): void
    {
        $this->referencesInSync = false;
        $this->config->setDatabaseSettings(['new_subtitles.languages' => 'en,fr', SpeechCheckSetting::KEY => 'every']);
        $this->insert('mediainfo_text_tracks', ['media_file_id' => 1, 'stream_order' => 3, 'format' => 'PGS', 'language' => 'eng']);
        $this->listFile('episode.en.srt', self::lines('English', 1_400));

        $row = $this->readRow();

        self::assertSame(0, $this->launches, 'The comparison extracted the video for references it passes over.');
        self::assertStringNotContainsString('Tabularr is extracting', $row);
        self::assertStringContainsString('Checking against the audio', $row);
        self::assertSame(1, (int) $this->db->querySingle('SELECT COUNT(*) FROM runtime.cache_speech_checks WHERE subtitle_path IS NULL AND stream_order = 2'), 'The text track\'s check is asked for.');
        self::assertSame(0, (int) $this->db->querySingle('SELECT COUNT(*) FROM runtime.cache_speech_checks WHERE stream_order = 3'));
    }

    public function testATrackTheSpeechFoundInSyncIsTheReference(): void
    {
        $this->referencesInSync = false;
        $this->config->setDatabaseSettings(['new_subtitles.languages' => 'en,fr', SpeechCheckSetting::KEY => 'every']);
        $this->keepTrackCheck(SpeechCheckExamples::late(40));
        $this->extracted = ['text:order:2' => $this->track(self::lines('English'))];
        $this->listFile('episode.en.srt', self::lines('English', 1_400));

        self::assertStringContainsString('Runs 1.4 s late', $this->readRow());
    }

    public function testATrackTheSpeechFoundOffIsNeverTheReference(): void
    {
        $this->referencesInSync = false;
        $this->config->setDatabaseSettings(['new_subtitles.languages' => 'en,fr', SpeechCheckSetting::KEY => 'every']);
        $this->keepTrackCheck(SpeechCheckExamples::late(3_000));
        $this->extracted = ['text:order:2' => $this->track(self::lines('English'))];
        $this->listFile('episode.en.srt', self::lines('English', 1_400));

        $row = $this->readRow();

        self::assertStringNotContainsString('Runs 1.4 s late', $row);
        self::assertStringContainsString('Checking against the audio', $row, 'The subtitle is checked against the speech instead.');
    }

    /**
     * A subtitle file of five lines beside the English track of forty says it may be forced, where
     * it said that its lines stop at 14% of the video, and its kind is kept for the Alerts filter.
     */
    public function testAFewLinesBesideAFullTrackMayBeForcedInPlaceOfStopsAt(): void
    {
        $this->extracted = ['text:order:2' => $this->track(self::lines('English'))];
        $this->listFile('episode.en.srt', array_slice(self::lines('English'), 0, 5));

        $row = $this->readRow();

        self::assertStringContainsString('May be forced', $row);
        self::assertStringContainsString('This subtitle has 5 spoken lines, and another subtitle of the video in its language has 40, so it may be a forced subtitle', $row);
        self::assertStringNotContainsString('Stops at', $row);
        self::assertSame('may_be_forced', $this->db->querySingle("SELECT CASE WHEN alert_kinds & 1024 THEN 'may_be_forced' END FROM runtime.cache_new_subtitle_alerts WHERE new_subtitle_id = 1"));
    }

    /**
     * A full subtitle is never compared with a subtitle of a few lines that may be forced, which
     * would say the full one has too few lines to compare, so with no other subtitle it has no
     * reference.
     */
    public function testAFullSubtitleIsNotComparedWithASubtitleThatMayBeForced(): void
    {
        $this->db->exec('DELETE FROM mediainfo_text_tracks WHERE media_file_id = 1');
        file_put_contents($this->libraryPath . '/Example/episode.en.1.srt', self::srt(array_slice(self::lines('English'), 0, 5)));
        $this->listFile('episode.en.srt', self::lines('English', 1_400));

        $row = $this->readRow();

        self::assertStringNotContainsString('Too few lines', $row);
        self::assertStringNotContainsString('episode.en.1.srt', $row);
    }

    /**
     * A subtitle that does line up with a few lines that may be a forced subtitle is in sync with
     * them, so the comparison keeps that answer.
     */
    public function testAFullSubtitleThatLinesUpWithASubtitleThatMayBeForcedKeepsTheAnswer(): void
    {
        $this->db->exec('DELETE FROM mediainfo_text_tracks WHERE media_file_id = 1');
        $this->db->exec('UPDATE mediainfo_general_tracks SET duration = 900 WHERE media_file_id = 1');
        $full = self::denseLines('English');
        file_put_contents($this->libraryPath . '/Example/episode.en.1.srt', self::srt(array_values(array_filter($full, static fn(int $i): bool => $i % 4 === 0, ARRAY_FILTER_USE_KEY))));
        $this->listFile('episode.en.srt', array_map(static fn(array $line): array => [$line[0] + 1_400, $line[1] + 1_400, $line[2]], $full));

        $row = $this->readRow();

        self::assertStringContainsString('about 1.4 seconds late against', $row);
    }

    /** The same five lines named forced in the file's name raise no alert. */
    public function testAFewLinesNamedForcedRaiseNoAlert(): void
    {
        $this->extracted = ['text:order:2' => $this->track(self::lines('English'))];
        $this->listFile('episode.en.forced.srt', array_slice(self::lines('English'), 0, 5));

        $row = $this->readRow();

        self::assertStringNotContainsString('May be forced', $row);
        self::assertStringNotContainsString('Stops at', $row);
    }

    /**
     * A subtitle that lost two minutes of lines, which the English track has, says where, and one
     * that lost none says nothing of it.
     */
    public function testAStretchTheTrackHasLinesInSaysTheLinesAreMissing(): void
    {
        $this->db->exec('UPDATE mediainfo_general_tracks SET duration = 900 WHERE media_file_id = 1');
        $reference = self::denseLines('English');
        $this->extracted = ['text:order:2' => $this->track($reference)];
        $this->listFile('episode.en.srt', array_values(array_filter($reference, static fn(array $line): bool => $line[0] < 300_000 || $line[0] >= 420_000)));

        $row = $this->readRow();

        self::assertStringContainsString('Lines missing 2 min', $row);
        self::assertMatchesRegularExpression('/This subtitle has no lines from 4:5\d to 7:0\d, where the English subtitle inside the video has \d+ spoken lines, so it may be missing the dialogue of that part\./', $row);
        self::assertSame(2048, (int) $this->db->querySingle('SELECT alert_kinds & 2048 FROM runtime.cache_new_subtitle_alerts WHERE new_subtitle_id = 1'));
    }

    public function testASubtitleWithEveryLineSaysNothingIsMissing(): void
    {
        $this->db->exec('UPDATE mediainfo_general_tracks SET duration = 900 WHERE media_file_id = 1');
        $reference = self::denseLines('English');
        $this->extracted = ['text:order:2' => $this->track($reference)];
        $this->listFile('episode.en.srt', $reference);

        $this->keepFileCheck($this->libraryPath . '/Example/episode.en.srt', SpeechCheckExamples::late(40));
        $row = $this->readRow();

        self::assertStringNotContainsString('Lines missing', $row);
        self::assertStringContainsString('class="ns-ok"', $row);
    }

    /**
     * Lines a second and a half long from five seconds to fourteen and a half minutes, with gaps of
     * two to five seconds drawn from each line's number, so the comparison is sure of one offset.
     *
     * @return list<array{int, int, string}>
     */
    private static function denseLines(string $word): array
    {
        $lines = [];
        for ($start = 5_000, $i = 0; $start < 870_000; $i++) {
            $lines[] = [$start, $start + 1_500, DialogueInLanguages::ENGLISH[$i % count(DialogueInLanguages::ENGLISH)] . ' ' . $word . ' line number ' . $i . '.'];
            $start += 3_500 + crc32('dense:' . $i) % 3_000;
        }

        return $lines;
    }

    /** Keeps a check of track 2 of the episode against the speech, as Read Audio for Subtitle Checks keeps one. */
    private function keepTrackCheck(SpeechCheck $check, int $streamOrder = 2): void
    {
        $this->keepCheck(new SpeechCheckSubject(1, $this->videoStamp(), 'en', null, '', $streamOrder, null), $check);
    }

    /** Keeps a check of a subtitle file beside the episode against the speech, by the file's size and modified time now. */
    private function keepFileCheck(string $path, SpeechCheck $check): void
    {
        $this->keepCheck(new SpeechCheckSubject(1, $this->videoStamp(), 'en', $path, SubtitleComparisonService::fileStamp($path)), $check);
    }

    private function keepCheck(SpeechCheckSubject $subject, SpeechCheck $check): void
    {
        $this->db->exec("DELETE FROM runtime.cache_speech_checks WHERE subject_key = '" . SQLite3::escapeString($subject->key()) . "'");
        $this->insert('runtime.cache_speech_checks', [
            'subject_key' => $subject->key(), 'media_file_id' => 1, 'video_stamp' => $subject->videoStamp, 'subtitle_path' => $subject->filePath, 'stream_order' => $subject->streamOrder,
            'subtitle_language' => 'en', 'asked_at' => '2026-12-09 10:00:00', 'checked_at' => '2026-12-09 10:01:00', 'result_json' => $check->toJson(),
        ]);
    }

    private function videoStamp(): string
    {
        $size = RowCast::int($this->db->querySingle('SELECT file_size FROM media_files WHERE id = 1'));
        $mtime = RowCast::int($this->db->querySingle('SELECT file_mtime FROM media_files WHERE id = 1'));

        return SubtitleComparisonRequest::stamp($size, $mtime);
    }

    /**
     * Keeps a check that found in sync for every other subtitle of the episode as it is now, each
     * file beside it other than the row's own and each track inside it, while
     * {@see $referencesInSync} holds.
     */
    private function keepReferencesInSync(): void
    {
        if (!$this->referencesInSync) {
            return;
        }
        $own = RowCast::string($this->db->querySingle('SELECT file_path FROM media_files WHERE id = 4'));
        foreach (glob($this->libraryPath . '/Example/*.srt') ?: [] as $path) {
            if (str_replace('\\', '/', $path) !== str_replace('\\', '/', $own)) {
                $this->keepFileCheck($path, SpeechCheckExamples::late(40));
            }
        }
        $orders = $this->db->query('SELECT stream_order FROM mediainfo_text_tracks WHERE media_file_id = 1');
        while ($orders !== false && ($order = $orders->fetchArray(SQLITE3_NUM)) !== false) {
            $this->keepTrackCheck(SpeechCheckExamples::late(40), RowCast::int($order[0]));
        }
    }

    /**
     * Forty spoken lines a second and a half long, with gaps of three to nine seconds drawn
     * from `$step`, inside the episode's four and a half minutes, with text that names `$word` and
     * the line's number, moved by `$shift` milliseconds. Gaps in a pattern, even ones or ones
     * that grow by a fixed step, would let another offset or speed fit almost as well as the
     * true one, which the comparison rightly calls unclear.
     *
     * @return list<array{int, int, string}>
     */
    private static function lines(string $word, int $shift = 0, int $step = 7_919): array
    {
        $lines = [];
        $start = 5_000;
        for ($i = 0; $i < 40; $i++) {
            // Whole sentences, so the language check can tell the language of the text.
            $sentences = $word === 'Francais' ? DialogueInLanguages::FRENCH : DialogueInLanguages::ENGLISH;
            $lines[] = [$start + $shift, $start + $shift + 1_500, $sentences[$i % count($sentences)] . ' ' . $word . ' line number ' . $i . '.'];
            $start += 3_000 + crc32($step . ':' . $i) % 6_000;
        }

        return $lines;
    }

    /** @param list<array{int, int, string}> $lines */
    private static function srt(array $lines): string
    {
        $time = static fn(int $ms): string => sprintf('%02d:%02d:%02d,%03d', intdiv($ms, 3_600_000), intdiv($ms, 60_000) % 60, intdiv($ms, 1_000) % 60, $ms % 1_000);
        $srt = '';
        foreach ($lines as $i => [$start, $end, $text]) {
            $srt .= ($i + 1) . "\n" . $time($start) . ' --> ' . $time($end) . "\n" . $text . "\n\n";
        }

        return $srt;
    }

    /** @param list<array{int, int, string}> $lines */
    private function track(array $lines): EmbeddedSubtitleAnalysis
    {
        $dialogue = array_map(static fn(array $line): array => ['start' => $line[0], 'end' => $line[1], 'text' => hash('sha256', DialogueCues::visibleText($line[2]))], $lines);

        return new EmbeddedSubtitleAnalysis('text:order:2', 'srt', 'signature', array_column($dialogue, 'end'), $dialogue, true, true, false, null);
    }

    /**
     * An image subtitle's analysis, whose images show while each of `$lines` is spoken.
     *
     * @param list<array{int, int, string}> $lines
     */
    private function images(string $key, array $lines): EmbeddedSubtitleAnalysis
    {
        $images = array_map(static fn(array $line): array => [$line[0], $line[1]], $lines);

        return new EmbeddedSubtitleAnalysis($key, 'sup', '', array_column($images, 1), [], false, false, false, null, $images);
    }

    /**
     * Writes a subtitle file beside the episode and lists it on New Subtitles as row 1.
     *
     * @param list<array{int, int, string}> $lines
     */
    private function listFile(string $name, array $lines, string $language = 'EN'): void
    {
        $content = self::srt($lines);
        file_put_contents($this->libraryPath . '/Example/' . $name, $content);
        $this->seedFile(4, 1, $this->libraryPath . '/Example/' . $name);
        $this->db->exec('UPDATE media_files SET library_id = 1');
        $this->insert('media_new_subtitles', [
            'id' => self::ROW, 'media_item_id' => 10, 'media_file_id' => 4, 'track_number' => null,
            'subtitle_hash' => SubtitleContentHash::ofBytes($content), 'source_kind' => 'scan',
            'reason_kind' => 'new', 'listed_at' => '2026-11-30 10:00:00', 'language' => $language,
        ]);
    }

    /** The row as the request that reads the rows not read yet answers it. */
    private function readRow(): string
    {
        $this->keepReferencesInSync();

        return $this->row($this->controller()->facts(new Request('POST', '/ui/new-subtitles/facts', body: ['ids' => [(string) self::ROW]]))->getBody());
    }

    /** The row as the page draws it. */
    private function pageRow(): string
    {
        $this->keepReferencesInSync();

        return $this->row($this->controller()->content(new Request('GET', '/partials/new-subtitles', ['status' => 'waiting']))->getBody());
    }

    private function row(string $html): string
    {
        self::assertSame(1, preg_match('/<div class="ns-row[^"]*" id="new-subtitle-' . self::ROW . '".*?(?=<div class="ns-row|$)/s', $html, $match), 'The response draws the row.');

        return $match[0] ?? '';
    }

    private function controller(): NewSubtitlesController
    {
        return $this->service(NewSubtitlesController::class);
    }
}
