<?php

declare(strict_types=1);

namespace Tests\Integration\Web\Controllers;

use App\Core\Models\Result;
use App\Core\Utils\RowCast;
use App\MediaProcessing\Subtitles\Analysis\Embedded\EmbeddedSubtitleAnalysis;
use App\MediaProcessing\Subtitles\Analysis\Embedded\EmbeddedSubtitleAnalysisService;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleAlertKind;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleAlertRepository;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleReads;
use App\MediaProcessing\Subtitles\Checks\SubtitleChecks;
use App\MediaProcessing\Subtitles\Checks\SubtitleContentHash;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextCache;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextExtractionLauncher;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextKey;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextState;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextStore;
use App\MediaProcessing\Subtitles\Facts\SubtitleComparisonRequest;
use App\MediaProcessing\Subtitles\Facts\SubtitleComparisonService;
use App\MediaProcessing\Subtitles\Facts\SubtitleContentFactsService;
use App\MediaProcessing\Subtitles\Speech\SpeechCheck;
use App\MediaProcessing\Subtitles\Speech\SpeechCheckRow;
use App\MediaProcessing\Subtitles\Speech\SpeechChecks;
use App\MediaProcessing\Subtitles\Speech\SpeechCheckSetting;
use App\MediaProcessing\Subtitles\Speech\SpeechCheckSubject;
use App\MediaProcessing\Subtitles\Timing\DialogueCues;
use App\MediaProcessing\Subtitles\Timing\SpeechRefusal;
use App\Web\Controllers\NewSubtitlesController;
use App\Web\Http\Request;
use PHPUnit\Framework\Attributes\DataProvider;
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
     * Whether every track inside the episode has a kept check against the speech that found it in
     * sync, which a reference needs, so a test of how the comparison pairs lines has its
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
        $this->extracted = ['text:order:2' => $this->track(self::lines('English'))];
        $this->listFile('episode.fr.srt', self::lines('Francais', -2_000), 'FR');

        $row = $this->readRow();

        self::assertStringContainsString('about 2 seconds early against the English subtitle inside the video', $row);
        self::assertStringContainsString('start within half a second of a line there', $row);
        self::assertStringContainsString('speed=none&amp;offset=2000', $row);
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

        self::assertStringNotContainsString('Timing check', $row);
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

    /**
     * A comparison with a track inside the video that could not say how far apart the two are
     * says nothing once the audio has checked the subtitle, whatever that check found, because the
     * check against the audio answers the question the note asks: no note on the row, and no
     * sentence about it in any tooltip.
     */
    #[DataProvider('checksThatRan')]
    public function testAnUnsureComparisonSaysNothingOnceTheAudioHasCheckedTheSubtitle(SpeechCheck $check): void
    {
        $this->extracted = ['text:order:2' => $this->track(self::lines('Other', 0, 4_513))];
        $this->listFile('episode.en.srt', self::lines('English'));
        $this->keepFileCheck($this->libraryPath . '/Example/episode.en.srt', $check);

        $row = $this->readRow();
        $drawn = $this->pageRow();

        foreach ([$row, $drawn] as $html) {
            self::assertStringNotContainsString('Timing unclear', $html);
            self::assertStringNotContainsString('no single offset lines up', $html);
        }
    }

    /** @return iterable<string, array{SpeechCheck}> */
    public static function checksThatRan(): iterable
    {
        yield 'in sync' => [SpeechCheckExamples::late(40)];
        yield 'late' => [SpeechCheckExamples::late(3_000)];
        yield 'no sync found' => [SpeechCheckExamples::refused()];
        yield 'too few lines' => [SpeechCheckExamples::refused(SpeechRefusal::TooFewLines)];
    }

    /** While the check against the audio waits, the note that the comparison is unsure stays, with its sentence. */
    public function testAnUnsureComparisonStaysWhileTheAudioCheckWaits(): void
    {
        $this->extracted = ['text:order:2' => $this->track(self::lines('Other', 0, 4_513))];
        $this->listFile('episode.en.srt', self::lines('English'));
        $this->keepFileCheck($this->libraryPath . '/Example/episode.en.srt', SpeechCheckExamples::waiting());

        $row = $this->readRow();

        self::assertStringContainsString('Timing unclear', $row);
        self::assertStringContainsString('no single offset lines up', $row);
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
     * A subtitle another program rewrote in place, such as a sync that moved its lines, keeps its
     * row's hash until the next scan, so its kept answer is not shown, and it is compared again
     * as it is now.
     */
    public function testASubtitleRewrittenInPlaceIsComparedAgainBeforeTheNextScan(): void
    {
        $this->extracted = ['text:order:2' => $this->track(self::lines('English'))];
        $this->listFile('episode.en.srt', self::lines('English', 1_400));
        $subject = $this->libraryPath . '/Example/episode.en.srt';
        clearstatcache(true, $subject);
        $this->db->exec('UPDATE media_files SET file_size = ' . (int) filesize($subject) . ', file_mtime = ' . (int) filemtime($subject) . ' WHERE id = 4');
        self::assertStringContainsString('about 1.4 seconds late against the English subtitle inside the video', $this->readRow());

        file_put_contents($subject, self::srt(self::lines('English', 100)));
        touch($subject, time() + 60);

        $drawn = $this->pageRow();
        self::assertStringContainsString('Tabularr has not read the cues of this subtitle yet.', $drawn, 'What was kept is of the old text, so the row asks to be read again.');
        self::assertStringContainsString('data-unread', $drawn);
        self::assertStringNotContainsString('1.4 s', $drawn);
        self::assertStringContainsString('The lines of this subtitle start within about 0.1 seconds of the English subtitle inside the video', $this->readRow());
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
     * A subtitle file beside the video judges no other subtitle, whatever its state: not when its
     * own check against the audio found it in sync, and not when a person marked it as checked. The
     * row, its alerts, the Alerts filter's counts, and what Basic Sync fills in are the same with
     * two such files as without them, whether the video has a track to compare with or not.
     *
     * @param 'none'|'in sync'|'off'|'not checked' $track
     * @param int $lines how many of the subtitle's forty lines it has
     */
    #[DataProvider('tracksInsideTheVideo')]
    public function testSubtitleFilesBesideTheVideoChangeNoAnswer(string $track, int $lines, string $shows, string $never, int $kind, ?int $offset): void
    {
        $this->referencesInSync = false;
        $this->config->setDatabaseSettings(['new_subtitles.languages' => 'en,fr', SpeechCheckSetting::KEY => 'off']);
        if ($track === 'none') {
            $this->db->exec('DELETE FROM mediainfo_text_tracks WHERE media_file_id = 1');
        } else {
            $this->extracted = ['text:order:2' => $this->track(self::lines('English'))];
        }
        if ($track === 'in sync' || $track === 'off') {
            $this->keepTrackCheck(SpeechCheckExamples::late($track === 'off' ? 3_000 : 40));
        }
        $this->listFile('episode.en.srt', array_slice(self::lines('English', 1_400), 0, $lines));
        $alone = $this->everyAnswer();

        $inSync = $this->libraryPath . '/Example/episode.en.hi.srt';
        $marked = $this->libraryPath . '/Example/episode.en.1.srt';
        foreach ([$inSync, $marked] as $path) {
            file_put_contents($path, self::srt(self::lines('English')));
        }
        $this->keepFileCheck($inSync, SpeechCheckExamples::late(40));
        $this->db->exec("INSERT INTO media_subtitle_checks (media_item_id, subtitle_kind, subtitle_hash, video_edge_hash, video_size, check_kind, checked_at)
            VALUES (10, 'file', '" . SubtitleContentHash::ofBytes((string) file_get_contents($marked)) . "', zeroblob(16), 1, 'checked', '2026-12-14 10:00:00')");

        self::assertSame($alone, $this->everyAnswer(), 'Two more subtitle files changed an answer.');
        if ($shows !== '') {
            self::assertStringContainsString($shows, $alone['row']);
        }
        self::assertStringNotContainsString($never, $alone['row']);
        self::assertSame($kind, $alone['kinds'] & (NewSubtitleAlertKind::Timing->bit() | NewSubtitleAlertKind::MayBeForced->bit() | NewSubtitleAlertKind::LinesMissing->bit()));
        self::assertSame($offset, $alone['offset']);
    }

    /** @return iterable<string, array{'none'|'in sync'|'off'|'not checked', int, string, string, int, int|null}> */
    public static function tracksInsideTheVideo(): iterable
    {
        $timing = NewSubtitleAlertKind::Timing->bit();
        $forced = NewSubtitleAlertKind::MayBeForced->bit();
        yield 'no track' => ['none', 40, '', 'Timing check', 0, null];
        yield 'a track in sync' => ['in sync', 40, 'Runs 1.4 s late', 'Timing check', $timing, -1_400];
        yield 'a track that is off' => ['off', 40, '', 'Runs 1.4 s late', 0, null];
        yield 'a track not checked yet' => ['not checked', 40, '', 'Timing check', 0, null];
        yield 'few lines and no track' => ['none', 5, 'fewer than 2 a minute', 'in its language has', $forced, null];
        yield 'few lines beside a track in sync' => ['in sync', 5, 'the subtitle track inside the video in its language has 40', 'Timing check', $forced, null];
        yield 'few lines beside a track that is off' => ['off', 5, 'the subtitle track inside the video in its language has 40', 'Timing check', $forced, null];
        yield 'few lines beside a track not checked yet' => ['not checked', 5, 'the subtitle track inside the video in its language has 40', 'Timing check', $forced, null];
    }

    /**
     * Lines missing compares times, so a track the audio has not found in sync never says where a
     * subtitle has no lines.
     */
    public function testLinesMissingNeedsATrackInSync(): void
    {
        $this->referencesInSync = false;
        $this->db->exec('UPDATE mediainfo_general_tracks SET duration = 900 WHERE media_file_id = 1');
        $track = self::denseLines('English');
        $this->extracted = ['text:order:2' => $this->track($track)];
        $this->listFile('episode.en.srt', array_values(array_filter($track, static fn(array $line): bool => $line[0] < 300_000 || $line[0] >= 420_000)));

        self::assertStringNotContainsString('Lines missing', $this->readRow());
    }

    /**
     * Before its first read, a row says that its timing check waits only when the video holds a
     * track that is in sync. With none, no timing check is coming, so the row says that it is not
     * read yet, and the page still asks for it, because its lines are to be counted.
     */
    public function testARowSaysItsTimingCheckWaitsOnlyWhenThereIsATrackToCompareWith(): void
    {
        $this->referencesInSync = false;
        $this->extracted = ['text:order:2' => $this->track(self::lines('English'))];
        $this->listFile('episode.en.srt', self::lines('English', 1_400));
        $this->readRow();
        $forget = fn(): bool => $this->db->exec('DELETE FROM runtime.cache_subtitle_timing_comparisons');

        $forget();
        $unchecked = $this->pageRow();
        self::assertStringNotContainsString('Timing check waiting', $unchecked);
        self::assertStringContainsString('Tabularr has not counted the lines of this subtitle yet.', $unchecked);
        self::assertStringContainsString('data-unread', $unchecked);
        self::assertStringNotContainsString('class="ns-ok"', $unchecked);

        $this->keepTrackCheck(SpeechCheckExamples::late(40));
        $inSync = $this->pageRow();
        self::assertStringContainsString('Timing check waiting', $inSync);
        self::assertStringContainsString('Tabularr has not compared the timing of this subtitle with the subtitle track inside the video yet.', $inSync);
        self::assertStringContainsString('data-unread', $inSync);
    }

    /** An answer does not run out with time: it holds until the video, the subtitle, or a check of the video changes. */
    public function testAnAnswerHoldsHoweverOldItIs(): void
    {
        $this->db->exec('DELETE FROM mediainfo_text_tracks WHERE media_file_id = 1');
        $this->listFile('episode.en.srt', self::lines('English', 1_400));
        $this->readRow();
        $this->db->exec('UPDATE runtime.cache_subtitle_timing_comparisons SET compared_at = compared_at - 864000');

        self::assertStringNotContainsString('data-unread', $this->pageRow());
    }

    /**
     * A read that failed, such as one of a drive that did not answer, is no answer: no comparison is
     * kept for the row, and Read New Subtitles finds the row owed again. The kinds of alert the row
     * still shows are kept, so the Alerts filter finds it by each of them. Once the file answers, the
     * row is read as any other.
     */
    public function testAReadThatFailedIsKeptAsNoAnswerAndIsOwedAgain(): void
    {
        $this->extracted = ['text:order:2' => $this->track(self::lines('English'))];
        $this->listFile('episode.en.srt', [...self::lines('English', 1_400), [265_000, 266_000, str_repeat('A long line. ', 20)]]);
        $this->readRow();
        self::assertFalse($this->isOwed());
        $this->db->exec('DELETE FROM runtime.cache_subtitle_timing_comparisons');
        $file = $this->libraryPath . '/Example/episode.en.srt';
        rename($file, $file . '.away');

        $row = $this->readRow();

        self::assertStringContainsString('Timing check waiting', $row);
        self::assertStringContainsString('Long lines', $row);
        self::assertSame(0, (int) $this->db->querySingle('SELECT COUNT(*) FROM runtime.cache_subtitle_timing_comparisons'));
        self::assertTrue($this->isOwed(), 'Read New Subtitles tries the row again.');
        self::assertSame(NewSubtitleAlertKind::LongLines->bit() | NewSubtitleAlertKind::NotRead->bit(), $this->keptKinds() & (NewSubtitleAlertKind::LongLines->bit() | NewSubtitleAlertKind::NotRead->bit() | NewSubtitleAlertKind::Timing->bit()));
        self::assertStringContainsString('id="new-subtitle-1"', $this->filtered(NewSubtitleAlertKind::LongLines), 'The filter finds the row by an alert it shows.');

        rename($file . '.away', $file);
        self::assertStringContainsString('Runs 1.4 s late', $this->readRow());
        self::assertFalse($this->isOwed());
    }

    /**
     * A row that waits for a track to be extracted keeps the kinds of the alerts it shows meanwhile,
     * and stays owed, so Read New Subtitles reads it once the extraction ends.
     */
    public function testARowThatWaitsForAnExtractionIsFoundByTheAlertsItShows(): void
    {
        $this->listFile('episode.en.srt', [...self::lines('English', 1_400), [265_000, 266_000, str_repeat('A long line. ', 20)]]);

        $row = $this->readRow();

        self::assertStringContainsString('Timing check running', $row);
        self::assertStringContainsString('Long lines', $row);
        self::assertStringContainsString('id="new-subtitle-1"', $this->filtered(NewSubtitleAlertKind::LongLines));
        self::assertTrue($this->isOwed());
        $rules = $this->service(SubtitleContentFactsService::class)->rulesKey();
        self::assertTrue($this->service(NewSubtitleAlertRepository::class)->forgetStale($rules)->isSuccess());
        self::assertStringContainsString('id="new-subtitle-1"', $this->filtered(NewSubtitleAlertKind::LongLines), 'A run of Read New Subtitles keeps them.');
    }

    /**
     * A batch of more rows than one request compares, as the end of many audio checks hands over,
     * is read whole in the background, so no row of it loses its alerts.
     */
    public function testABatchLargerThanOneRequestComparesIsReadWhole(): void
    {
        $this->db->exec('DELETE FROM mediainfo_text_tracks WHERE media_file_id = 1');
        $this->listFile('episode.en.srt', self::lines('English'));
        $count = SubtitleComparisonService::COMPARE_LIMIT + 5;
        for ($i = 2; $i <= $count; $i++) {
            $content = self::srt(self::lines('Copy ' . $i));
            file_put_contents($this->libraryPath . '/Example/episode.en.' . $i . '.srt', $content);
            $this->seedFile(100 + $i, 1, $this->libraryPath . '/Example/episode.en.' . $i . '.srt');
            $this->insert('media_new_subtitles', [
                'id' => $i, 'media_item_id' => 10, 'media_file_id' => 100 + $i, 'track_number' => null,
                'subtitle_hash' => SubtitleContentHash::ofBytes($content), 'source_kind' => 'scan',
                'reason_kind' => 'new', 'listed_at' => '2026-11-30 10:00:00', 'language' => 'EN',
            ]);
        }
        $this->db->exec('UPDATE media_files SET library_id = 1');
        $listings = $this->service(SubtitleChecks::class)->listingsByIds(range(1, $count));
        self::assertTrue($listings->isSuccess());

        $this->service(NewSubtitleReads::class)->readRows($listings->getValue());

        self::assertSame($count, (int) $this->db->querySingle('SELECT COUNT(*) FROM runtime.cache_subtitle_timing_comparisons'));
        self::assertFalse($this->isOwed());
    }

    /**
     * A track of a video whose tracks no tool can extract is read as far as it ever will be: its
     * video is not read again by a drawing or by Read New Subtitles, its row says what could not run
     * rather than that it waits, and no run finds it owed. One failure may pass, so after the first
     * the row of a track whose cues New Subtitles reads says that the read failed and when New
     * Subtitles reads it again, and the track stays owed until the next extraction failed as well.
     */
    #[DataProvider('lengthsOfATrack')]
    public function testATrackWhoseReadFailedOnceSaysWhenItIsReadAgainAndOneThatCanNeverBeExtractedIsSettled(?int $seconds, string $says, string $afterTheFirst): void
    {
        $this->referencesInSync = false;
        $this->db->exec('UPDATE mediainfo_text_tracks SET duration = ' . ($seconds ?? 'NULL') . ' WHERE media_file_id = 1 AND stream_order = 2');
        $this->config->setDatabaseSettings(['new_subtitles.languages' => 'en,fr', SpeechCheckSetting::KEY => 'every']);
        $this->listTrack();
        $key = EmbeddedTextKey::forFile(1, $this->libraryPath . '/Example/episode.mkv');
        self::assertNotNull($key);
        $store = $this->service(EmbeddedTextStore::class);

        self::assertTrue($store->recordFailure($key, 'The subtitles could not be read from the video.', EmbeddedTextCache::LASTING_ATTEMPTS - 1)->isSuccess());
        $first = $this->readRow();
        self::assertStringContainsString($afterTheFirst, $first);
        if ($afterTheFirst !== 'Not read yet') {
            self::assertStringNotContainsString('Not read yet', $first, 'No fact beside the failed read says that the lines wait.');
            self::assertStringContainsString('Read failed', $first);
        }
        self::assertTrue($this->isOwed());

        self::assertTrue($store->recordFailure($key, 'The subtitles could not be read from the video.', EmbeddedTextCache::LASTING_ATTEMPTS)->isSuccess());
        touch($store->entryDirectory($key) . '/failure.json', time() - 86_400);
        $this->db->exec('DELETE FROM runtime.cache_speech_checks');
        $this->launches = 0;
        $row = $this->readRow();

        self::assertStringNotContainsString('Not read yet', $row);
        self::assertStringNotContainsString('Timing check', $row);
        self::assertStringNotContainsString('data-unread', $row);
        self::assertStringNotContainsString('class="ns-ok"', $row, 'A check that could not run is no green check.');
        self::assertStringContainsString($says, $row);
        self::assertStringContainsString('Tabularr cannot check this subtitle against the audio', $row);
        self::assertFalse($this->isOwed());
        self::assertSame(0, (int) $this->db->querySingle('SELECT COUNT(*) FROM runtime.cache_speech_checks'), 'A check that cannot read the lines is not asked for.');
        self::assertStringNotContainsString('data-unread', $this->pageRow());
        self::assertStringContainsString($says, $this->pageRow());
        self::assertSame(0, $this->launches, 'The video was read again for nothing.');
    }

    /** @return iterable<string, array{int|null, string, string}> */
    public static function lengthsOfATrack(): iterable
    {
        // A track whose length covers the video is one New Subtitles does not read, so its first failure is not its read.
        yield 'MediaInfo read its length' => [260, 'Tabularr could not read the text of this track from the video, so the cleaner', 'Not read yet'];
        yield 'MediaInfo read a length under half of the video' => [60, 'Tabularr could not read the text of this track from the video, so the cleaner', 'New Subtitles reads it again once 5 minutes have passed since the read failed.'];
        yield 'MediaInfo read no length' => [null, 'Tabularr could not read the cues of this subtitle. No text could be read from this track of the video.', 'New Subtitles reads it again once 5 minutes have passed since the read failed.'];
    }

    /** A subtitle file beside such a video is settled too, with no answer about its timing. */
    public function testASubtitleWhoseReferenceCanNeverBeExtractedIsSettled(): void
    {
        $this->listFile('episode.en.srt', self::lines('English', 1_400));
        $key = EmbeddedTextKey::forFile(1, $this->libraryPath . '/Example/episode.mkv');
        self::assertNotNull($key);
        $store = $this->service(EmbeddedTextStore::class);
        self::assertTrue($store->recordFailure($key, 'The subtitles could not be read from the video.', EmbeddedTextCache::LASTING_ATTEMPTS)->isSuccess());

        $row = $this->readRow();

        self::assertStringNotContainsString('Timing check', $row);
        self::assertStringNotContainsString('data-unread', $row);
        self::assertFalse($this->isOwed());
        self::assertStringNotContainsString('data-unread', $this->pageRow());
    }

    /**
     * The tracks in sync can change at every look, as when one check after another ends, and the
     * comparison still ends: it keeps no answer it is not sure of, and the row is owed again.
     */
    public function testAComparisonWhoseReferencesKeepChangingEnds(): void
    {
        $this->extracted = ['text:order:2' => $this->track(self::lines('English'))];
        $this->listFile('episode.en.srt', self::lines('English', 1_400));
        $looks = 0;
        $speech = $this->createStub(SpeechChecks::class);
        $speech->method('setting')->willReturn(SpeechCheckSetting::Off);
        $speech->method('find')->willReturnCallback(function (array $subjects) use (&$looks): Result {
            self::assertLessThan(50, ++$looks, 'The comparison goes round without end.');
            self::assertInstanceOf(SpeechCheckSubject::class, $subjects[0] ?? null);
            $check = SpeechCheckExamples::late($looks % 2 === 0 ? 3_000 : 40);

            return Result::successWithArray([$subjects[0]->key() => new SpeechCheckRow('1', $subjects[0], null, false, '2026-12-09 10:00:00', $check, null)]);
        });
        $this->replaceService(SpeechChecks::class, $speech);

        $answer = $this->service(SubtitleComparisonService::class)
            ->compare(new SubtitleComparisonRequest('a', 1, $this->videoStamp(), 'en', $this->libraryPath . '/Example/episode.en.srt'), time());

        self::assertFalse($answer->status->isSettled());
        self::assertSame(0, (int) $this->db->querySingle('SELECT COUNT(*) FROM runtime.cache_subtitle_timing_comparisons'));
    }

    /**
     * Everything the app answers about the row with nothing kept from before: the row, its kinds
     * of alert, the counts of the Alerts filter, and the offset Basic Sync opens with.
     *
     * @return array{row: string, kinds: int, filter: string, offset: int|null}
     */
    private function everyAnswer(): array
    {
        $this->db->exec('DELETE FROM runtime.cache_subtitle_timing_comparisons');
        $this->db->exec('DELETE FROM runtime.cache_new_subtitle_alerts');
        $row = $this->readRow();
        $path = $this->libraryPath . '/Example/episode.en.srt';
        $basicSync = $this->service(SubtitleComparisonService::class)
            ->compare(new SubtitleComparisonRequest('edit:1', 1, $this->videoStamp(), 'en', $path), time())->basicSync();

        return [
            'row' => $row,
            'kinds' => (int) $this->db->querySingle('SELECT alert_kinds FROM runtime.cache_new_subtitle_alerts WHERE new_subtitle_id = 1'),
            'filter' => $this->controller()->alerts(new Request('GET', '/partials/new-subtitles/alerts', ['status' => 'waiting']))->getBody(),
            'offset' => $basicSync['offset'] ?? null,
        ];
    }

    /**
     * A PGS track holds pictures and no text, so it is never compared with, its video is never
     * extracted for it, and no check is asked for it.
     */
    public function testAPgsTrackIsNeverComparedWith(): void
    {
        $this->referencesInSync = false;
        $this->config->setDatabaseSettings(['new_subtitles.languages' => 'en,fr', SpeechCheckSetting::KEY => 'every']);
        $this->db->exec('DELETE FROM mediainfo_text_tracks WHERE media_file_id = 1');
        $this->insert('mediainfo_text_tracks', ['media_file_id' => 1, 'stream_order' => 3, 'format' => 'PGS', 'language' => 'eng']);
        $this->listFile('episode.en.srt', self::lines('English', 1_400));

        $row = $this->readRow();

        self::assertStringNotContainsString('inside the video', $row);
        self::assertSame(0, $this->launches);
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
        self::assertStringContainsString('This subtitle has 5 spoken lines, and the subtitle track inside the video in its language has 40, so it may be a forced subtitle', $row);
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
        $this->extracted = ['text:order:2' => $this->track(array_slice(self::lines('English'), 0, 5))];
        $this->listFile('episode.en.srt', self::lines('English', 1_400));

        $row = $this->readRow();

        self::assertStringNotContainsString('Too few lines', $row);
        self::assertStringNotContainsString('inside the video', $row);
    }

    /**
     * A subtitle that does line up with a few lines that may be a forced subtitle is in sync with
     * them, so the comparison keeps that answer.
     */
    public function testAFullSubtitleThatLinesUpWithASubtitleThatMayBeForcedKeepsTheAnswer(): void
    {
        $this->db->exec('UPDATE mediainfo_general_tracks SET duration = 900 WHERE media_file_id = 1');
        $full = self::denseLines('English');
        $this->extracted = ['text:order:2' => $this->track(array_values(array_filter($full, static fn(int $i): bool => $i % 4 === 0, ARRAY_FILTER_USE_KEY)))];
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
     * Keeps a check that found in sync for every track inside the episode, while
     * {@see $referencesInSync} holds.
     */
    private function keepReferencesInSync(): void
    {
        if (!$this->referencesInSync) {
            return;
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

    /** Lists the episode's English track, number 2, on New Subtitles as row 1. */
    private function listTrack(): void
    {
        $this->insert('media_new_subtitles', [
            'id' => self::ROW, 'media_item_id' => 10, 'media_file_id' => 1, 'track_number' => 2,
            'subtitle_hash' => 'track-2', 'source_kind' => 'scan',
            'reason_kind' => 'new', 'listed_at' => '2026-11-30 10:00:00', 'language' => 'EN',
        ]);
    }

    /** Whether Read New Subtitles would read a row again. */
    private function isOwed(): bool
    {
        return $this->service(NewSubtitleAlertRepository::class)
            ->anyOwed($this->service(SubtitleChecks::class)->settings(), $this->service(SubtitleContentFactsService::class)->rulesKey())->getValue();
    }

    private function keptKinds(): int
    {
        return (int) $this->db->querySingle('SELECT alert_kinds FROM runtime.cache_new_subtitle_alerts WHERE new_subtitle_id = 1');
    }

    /** The list as the page draws it with the Alerts filter on this kind. */
    private function filtered(NewSubtitleAlertKind $kind): string
    {
        return $this->controller()->content(new Request('GET', '/partials/new-subtitles', ['status' => 'waiting', 'alert' => $kind->value]))->getBody();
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
