<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Batch\Results;

use App\Core\Database\SqliteConnection;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Files\WritePolicy;
use App\Core\Utils\NameMark;
use App\Tasks\Batch\Results\BlockedReasons;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Batch\Results\TaskSkip;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\User\Audio\RemoveAudioTracks;
use App\Tasks\User\Audio\RemoveNonEnglishAudio;
use App\Tasks\User\Audio\SetUndeterminedAudioLanguages;
use App\Tasks\User\Check\CheckFilesAgainstChecksums;
use App\Tasks\User\Check\CheckSubtitleLanguages;
use App\Tasks\User\Check\RecordFileChecksums;
use App\Tasks\User\Convert\ConvertToMp4;
use App\Tasks\User\Convert\EditTracks;
use App\Tasks\User\Fix\RepairDurationMismatch;
use App\Tasks\User\Manage\AddToMediaManager;
use App\Tasks\User\Manage\RemoveReleaseLeftoverFiles;
use App\Tasks\User\Manage\RenameFiles;
use App\Tasks\User\Manage\SplitMultiEpisodeFile;
use App\Tasks\User\Manage\UpdateMediaManagerFileLanguages;
use App\Tasks\User\Metadata\EmbedCoverArtInMusicFiles;
use App\Tasks\User\Metadata\LockMetadataInPlex;
use App\Tasks\User\Metadata\RemovePlexmatchFiles;
use App\Tasks\User\Metadata\UnlockMetadataInPlex;
use App\Tasks\User\Metadata\WritePlexmatchFiles;
use App\Tasks\User\Rename\RenameTitleFoldersFromTemplate;
use App\Tasks\User\Rename\RenameToEpisodeOrder;
use App\Tasks\User\Rename\SyncTitleFolderName;
use App\Tasks\User\Subtitles\AddSrtFilesFromImageBasedSubtitles;
use App\Tasks\User\Subtitles\EditEmbeddedSubtitles;
use App\Tasks\User\Subtitles\FixSubtitleFiles;
use App\Tasks\User\Subtitles\SetLanguagesOfUndeterminedSubtitleTracks;
use App\Tasks\User\Subtitles\SyncEmbeddedSubtitles;
use App\Tasks\User\Subtitles\SyncSubtitleFiles;
use PHPUnit\Framework\TestCase;

/** Pins how a stored reason is told to be one the task could not act on. */
final class BlockedReasonsTest extends TestCase
{
    #[SkipReason(when: 'A reason whose placeholder can hold the words of the next one.')]
    private const string WIDE = '{file} was left, because {why}';

    #[SkipReason(when: 'A reason with more text of its own than the one before.', blocked: true)]
    private const string NARROW = '{file} was left, because its folder cannot be written to';

    public function testADeclaredReasonIsRecognizedWithItsPlaceholdersFilled(): void
    {
        self::assertTrue(BlockedReasons::contain(RepairDurationMismatch::class, 'The difference of 12.5 s is over the 10 s that is trimmed automatically'));
        self::assertFalse(BlockedReasons::contain(RepairDurationMismatch::class, 'The difference of 12.5 s'));
    }

    /** A file left because of an option the person set is an ordinary skip. */
    public function testAReasonAnOptionGivesIsAnOrdinarySkip(): void
    {
        self::assertFalse(BlockedReasons::contain(ConvertToMp4::class, 'MP4 cannot hold PGS and VobSub subtitles. Set Incompatible Subtitle Handling to Drop Tracks to convert it without them'));
        $reason = new \ReflectionClassConstant(RemoveAudioTracks::class, 'EVERY_TRACK_OUTSIDE_KEEP')->getValue();
        self::assertIsString($reason);
        self::assertFalse(BlockedReasons::contain(RemoveAudioTracks::class, $reason));
        self::assertFalse(BlockedReasons::contain(ConvertToMp4::class, FileReport::REASON_RUN_TIME_LIMIT));
    }

    /**
     * Fix Subtitle Files leaves a file of a format it does not fix, such as an ASS file a person
     * added to Required Extensions, and a retry leaves it the same, so the file is skipped and
     * offers no Retry, in a run stored with the marks and in one stored with plain names. A tool
     * that cannot run is still blocked, because a retry fixes the file once the tool runs.
     */
    public function testAFormatFixSubtitleFilesDoesNotFixIsASkipAndAToolThatCannotRunStaysBlocked(): void
    {
        $plain = 'Fix Subtitle Files works on SRT and WebVTT files, so the ASS file was left as it is. Convert Subtitle Files makes an SRT file of it';
        $declared = new \ReflectionClassConstant(FixSubtitleFiles::class, 'NOT_SRT_OR_WEBVTT')->getValue();
        self::assertIsString($declared);
        $marked = TaskSkip::of($declared, format: 'ASS')->reason;

        self::assertFalse(BlockedReasons::contain(FixSubtitleFiles::class, $plain));
        self::assertFalse(BlockedReasons::contain(FixSubtitleFiles::class, $marked));
        self::assertFalse(self::selected(FixSubtitleFiles::class, $plain));
        self::assertTrue(BlockedReasons::contain(FixSubtitleFiles::class, sprintf(FileReport::REASON_TOOL_CANNOT_RUN, 'FFmpeg')));
    }

    /** The advice names an option, and a run from before that option's rename still reads the same. */
    public function testARenamedOptionInTheAdviceStillMatches(): void
    {
        self::assertTrue(BlockedReasons::contain(RemoveNonEnglishAudio::class, 'Audio tracks are removed from MKV, MP4, M4V, and MOV files only. Turn on an option of another name'));
        self::assertTrue(self::selected(RemoveNonEnglishAudio::class, 'Audio tracks are removed from MKV, MP4, M4V, and MOV files only. Turn on an option of another name'));
    }

    /**
     * Every reason a task declares reads as it is declared, blocked or not, with a name in each of
     * its placeholders, in the marks a run stores now and in the plain names an earlier run stored,
     * and in the row's answer and in the count's SQL alike.
     */
    public function testEveryDeclaredReasonReadsAsItIsDeclared(): void
    {
        $checked = [0, 0];
        foreach (self::declaredReasons() as [$class, $declared, $blocked]) {
            foreach (['Sample Name', '3', 'Mr. Den'] as $name) {
                $stored = TaskSkip::of($declared, ...array_fill_keys(TaskSkip::placeholders($declared), $name))->reason;
                foreach (array_unique([$stored, NameMark::plain($stored)]) as $text) {
                    self::assertSame($blocked, BlockedReasons::contain($class, $text), $class . ': ' . $text);
                    self::assertSame($blocked, self::selected($class, $text), $class . ' in SQL: ' . $text);
                    $checked[(int) $blocked]++;
                }
            }
        }
        self::assertGreaterThan(300, $checked[0]);
        self::assertGreaterThan(300, $checked[1]);
    }

    /**
     * Two reasons of a task may open with the same sentence, one blocked and one not, and then the
     * whole text tells them apart. A blocked reason that shares its first sentence with no other
     * still reads as blocked after its advice was reworded.
     */
    public function testReasonsThatOpenWithTheSameSentenceAreToldApartByTheirWholeText(): void
    {
        $order = 'TMDB\'s order *Absolute*';
        foreach ([
            'No .plexmatch file was written. Every file is at its own episode number in ' . $order . ', the order Plex uses' => false,
            'No .plexmatch file was written. Each file that is not right by its file name has no sure episode in ' . $order => false,
            'No .plexmatch file was written. Tabularr cannot tell whether Plex shows every file as the right episode in ' . $order . ', the order Plex uses, because no match proves the episode of some files, or Plex does not show them by the episode a proving match names' => true,
            'No .plexmatch file was written. A sentence no version gives' => false,
        ] as $text => $blocked) {
            self::assertSame($blocked, BlockedReasons::contain(WritePlexmatchFiles::class, $text), $text);
            self::assertSame($blocked, self::selected(WritePlexmatchFiles::class, $text), 'In SQL: ' . $text);
        }
    }

    /** Where a text matches a blocked reason and one that is not, the reason with more text of its own decides. */
    public function testTheReasonWithMoreTextOfItsOwnDecides(): void
    {
        foreach ([
            'Sonarr has no name for Klingon' => true,
            'Sonarr has no name for Klingon, so nothing is set while Allow Partial Language Updates is off' => false,
        ] as $text => $blocked) {
            self::assertSame($blocked, BlockedReasons::contain(UpdateMediaManagerFileLanguages::class, $text), $text);
            self::assertSame($blocked, self::selected(UpdateMediaManagerFileLanguages::class, $text), 'In SQL: ' . $text);
        }
        // The same rule the other way round: the blocked reason has more text of its own here.
        foreach ([[TaskSkip::of(self::NARROW, file: 'a.mkv')->reason, true], [TaskSkip::of(self::WIDE, file: 'a.mkv', why: 'it is right')->reason, false]] as [$text, $blocked]) {
            self::assertSame($blocked, BlockedReasons::contain(self::class, $text), $text);
            self::assertSame($blocked, self::selected(self::class, $text), 'In SQL: ' . $text);
        }
    }

    /** @return iterable<int, array{string, string, bool}> each task's class, a reason it or a parent of it declares, and whether the reason is blocked */
    private static function declaredReasons(): iterable
    {
        foreach ((new TaskRegistry())->builtIn() as $definition) {
            $class = $definition->getClassName();
            for ($reflection = class_exists($class) ? new \ReflectionClass($class) : false; $reflection !== false; $reflection = $reflection->getParentClass()) {
                foreach ($reflection->getReflectionConstants() as $constant) {
                    $declared = ($constant->getAttributes(SkipReason::class)[0] ?? null)?->newInstance();
                    $text = $constant->getValue();
                    if ($declared !== null && is_string($text)) {
                        yield [$class, $text, $declared->blocked];
                    }
                }
            }
        }
    }

    /** The condition a count reads agrees with the row's own answer. */
    public function testTheConditionSelectsWhatTheRowShows(): void
    {
        $tasks = [RepairDurationMismatch::class, ConvertToMp4::class, LockMetadataInPlex::class, RenameFiles::class, RenameToEpisodeOrder::class, ''];
        $reasons = [
            'The difference of 12.5 s is over the 10 s that is trimmed automatically',
            'the difference of 12.5 s is over the 10 s that is trimmed automatically',
            "Allow Locking Metadata is off in Tabularr's Plex connection",
            FileReport::REASON_NOT_FOUND,
            WritePolicy::LIBRARY_READ_ONLY_START . '/media/[tv]. Change its access.',
            'No change',
            '*',
            '',
        ];
        foreach ($tasks as $task) {
            foreach ($reasons as $reason) {
                self::assertSame(BlockedReasons::contain($task, $reason), self::selected($task, $reason), $task . ': ' . $reason);
            }
        }
        self::assertTrue(self::selected(RepairDurationMismatch::class, $reasons[0]));
    }

    /** A declared text's own wildcard characters stand for themselves. */
    public function testADeclaredWildcardIsLiteral(): void
    {
        $globText = new \ReflectionMethod(BlockedReasons::class, 'globText')->invoke(null, 'a [b]? *');
        self::assertIsString($globText);
        $db = new SqliteConnection(':memory:');
        self::assertSame([1, 0, 0], [
            $db->querySingle("SELECT 'a [b]? *' GLOB '{$globText}'"),
            $db->querySingle("SELECT 'a bx c' GLOB '{$globText}'"),
            $db->querySingle("SELECT 'a [b]? other' GLOB '{$globText}'"),
        ]);
    }

    public function testAReasonThatNeededNothingIsNot(): void
    {
        self::assertFalse(BlockedReasons::contain(ConvertToMp4::class, 'Already an MP4, and Required Extensions does not list mp4'));
        self::assertFalse(BlockedReasons::contain(ConvertToMp4::class, FileReport::REASON_PROCESSED));
        self::assertFalse(BlockedReasons::contain(ConvertToMp4::class, ''));
    }

    /**
     * Claims audit 2026-12-12, finding 8: under Against the Audio, a subtitle the audio could not
     * line up, one with no video to listen to, and one whose read was stopped are files the sync
     * could not do its work on, not files that needed nothing, because nobody knows they are in sync.
     */
    public function testASubtitleTheAudioCouldNotLineUpIsNotAFileThatNeededNothing(): void
    {
        self::assertTrue(BlockedReasons::contain(SyncSubtitleFiles::class, 'Not synced to the audio, because the audio does not line the subtitle up clearly'), 'The sync could not do its work on the file.');
        self::assertTrue(BlockedReasons::contain(SyncSubtitleFiles::class, 'The read of the audio was stopped'), 'The sync could not do its work on the file.');
        self::assertFalse(BlockedReasons::contain(SyncSubtitleFiles::class, 'Already in sync with the audio'), 'The control: a subtitle in sync needed nothing.');
    }

    /**
     * Each of these files is one the task would have worked on and something stopped it: a source that
     * did not answer, a picture that could not be used, a file no scan has read, one that was written to
     * during the read, a length nobody knows, and an edit of a format that cannot be written.
     */
    public function testAFileSomethingKeptTheTaskFromIsBlocked(): void
    {
        foreach ([
            [EmbedCoverArtInMusicFiles::class, 'No cover was written, because TMDB did not answer'],
            [EmbedCoverArtInMusicFiles::class, 'The album\'s cover could not be used: FFmpeg could not scale the cover'],
            [RecordFileChecksums::class, 'No library scan has read the file yet'],
            [RecordFileChecksums::class, 'The file changed while it was read'],
            [CheckFilesAgainstChecksums::class, 'No library scan has read the file yet'],
            [CheckFilesAgainstChecksums::class, 'The file changed while it was read'],
            [RemoveReleaseLeftoverFiles::class, 'The video\'s length is not read yet'],
            [EditEmbeddedSubtitles::class, 'Tabularr cannot write cues in the format of the subtitle tracks'],
        ] as [$task, $reason]) {
            self::assertTrue(BlockedReasons::contain($task, $reason), $task . ': ' . $reason);
            self::assertTrue(self::selected($task, $reason), $task . ' in SQL: ' . $reason);
        }
        self::assertFalse(BlockedReasons::contain(EmbedCoverArtInMusicFiles::class, 'No cover was found for the album'), 'The control: every source answered.');
        self::assertFalse(BlockedReasons::contain(CheckFilesAgainstChecksums::class, 'No checksum is recorded for the file'), 'The control: there is nothing to compare with.');
    }

    public function testASubtitleWithNoVideoToListenToIsNotAFileThatNeededNothing(): void
    {
        self::assertTrue(BlockedReasons::contain(SyncSubtitleFiles::class, 'No video to listen to'), 'The sync could not do its work on the file.');
    }

    public function testAVideoWhoseTracksTheAudioCouldNotLineUpIsNotAFileThatNeededNothing(): void
    {
        self::assertTrue(BlockedReasons::contain(SyncEmbeddedSubtitles::class, 'No track synced to the audio'), 'The sync could not do its work on the video.');
    }

    /**
     * A file of Check Subtitle Languages with subtitles it could not judge, all or some of them, is
     * no file it found clean, because nobody knows whether those subtitles match their tags.
     */
    public function testASubtitleTheLanguageCheckCouldNotJudgeIsNotAFileThatNeededNothing(): void
    {
        self::assertTrue(BlockedReasons::contain(CheckSubtitleLanguages::class, 'The language of the text could not be told'));
        self::assertTrue(BlockedReasons::contain(CheckSubtitleLanguages::class, 'The check could not judge the language of any subtitle'), 'A run of an earlier version keeps the words it stored.');
        self::assertTrue(BlockedReasons::contain(CheckSubtitleLanguages::class, 'The text matches its language tag in every subtitle the check could judge'));
        self::assertFalse(BlockedReasons::contain(CheckSubtitleLanguages::class, "Every subtitle's text matches its language tag"), 'The control: every subtitle judged and matching needed nothing.');
    }

    /**
     * A file whose undetermined audio stays undetermined is one the task could not do its work on, as a
     * subtitle whose language could not be told is, whichever of the reasons its tracks give.
     */
    public function testAnAudioTrackThatStaysUndeterminedIsNotAFileThatNeededNothing(): void
    {
        foreach ([
            'The language Tabularr heard is not the one the library names',
            'Tabularr cannot tell the language of the undetermined audio',
            "A media manager names another language than the title's original language",
            "Nothing confirms that the undetermined audio is in the title's original language",
            'Left 3 undetermined audio tracks, for 2 different reasons',
        ] as $reason) {
            self::assertTrue(BlockedReasons::contain(SetUndeterminedAudioLanguages::class, $reason), $reason);
            self::assertTrue(self::selected(SetUndeterminedAudioLanguages::class, $reason), 'In SQL: ' . $reason);
        }
        self::assertFalse(BlockedReasons::contain(SetUndeterminedAudioLanguages::class, 'No audio track is undetermined'), 'The control: a file whose tracks all name their language needed nothing.');
    }

    /** The engine's own reasons hold for every task, and for one the registry no longer has. */
    public function testTheEnginesReasonsHoldForEveryTask(): void
    {
        foreach ([FileReport::REASON_NOT_FOUND, WritePolicy::GLOBAL_READ_ONLY_MESSAGE, WritePolicy::LIBRARY_READ_ONLY_START . '/media/tv. Change its access in Settings → Libraries.'] as $reason) {
            self::assertTrue(BlockedReasons::contain(ConvertToMp4::class, $reason), $reason);
            self::assertTrue(BlockedReasons::contain('', $reason), $reason);
        }
        self::assertFalse(BlockedReasons::contain('App\\Gone\\Task', 'A file with that name already exists'));
    }

    /** A run keeps the text it stored, so a reason worded before Tabularr named itself still reads as blocked. */
    public function testAReasonAnEarlierReleaseWroteStillReadsAsBlocked(): void
    {
        foreach ([
            [ConvertToMp4::class, 'The app cannot write to /media/tv/Show/a.mkv: Permission denied.'],
            ['', 'The app cannot write to /media/[tv]/a.mkv.'],
            [AddToMediaManager::class, 'The app has no quality profile for this title'],
        ] as [$task, $reason]) {
            self::assertTrue(BlockedReasons::contain($task, $reason), $task . ': ' . $reason);
            self::assertTrue(self::selected($task, $reason), $task . ' in SQL: ' . $reason);
        }
        self::assertFalse(BlockedReasons::contain(ConvertToMp4::class, 'The app has no quality profile for this title'));
    }

    /** A run from before the permissions started with Allow stored the connection's name first, which may hold any character. */
    public function testAPermissionReasonWordedBeforeAllowStillReadsAsBlocked(): void
    {
        $names = ['Plex', "Attic & <Den> 'Q'", 'Mr. Den', 'a*b?[c]', "two\nlines", 'Allow Locking Metadata is off in Tabularr'];
        foreach ($names as $name) {
            foreach ([
                [LockMetadataInPlex::class, $name . ' does not let Tabularr lock metadata'],
                [UnlockMetadataInPlex::class, $name . ' does not let Tabularr lock metadata'],
                [WritePlexmatchFiles::class, $name . ' does not let Tabularr write watch history'],
                [RemovePlexmatchFiles::class, $name . ' does not let Tabularr write watch history'],
            ] as [$task, $reason]) {
                self::assertTrue(BlockedReasons::contain($task, $reason), $task . ': ' . $reason);
                self::assertTrue(self::selected($task, $reason), $task . ' in SQL: ' . $reason);
            }
        }
        foreach (['Plex does not let Tabularr lock metadata', ' does not let Tabularr lock metadata', 'Plex does not let Tabularr lock metadata.'] as $reason) {
            self::assertFalse(BlockedReasons::contain(ConvertToMp4::class, $reason), $reason);
            self::assertSame(BlockedReasons::contain(LockMetadataInPlex::class, $reason), self::selected(LockMetadataInPlex::class, $reason), $reason);
        }
        self::assertFalse(BlockedReasons::contain(LockMetadataInPlex::class, 'Plex does not let Tabularr write watch history'));
    }

    /** Each earlier wording stands beside a reason that is still blocked, so none outlives its reason. */
    public function testEachEarlierWordingBelongsToABlockedReasonOfNow(): void
    {
        $blocked = [WritePolicy::LIBRARY_READ_ONLY_START, WritePolicy::NOT_WRITABLE_START];
        foreach ((new TaskRegistry())->builtIn() as $definition) {
            $class = $definition->getClassName();
            for ($reflection = class_exists($class) ? new \ReflectionClass($class) : false; $reflection !== false; $reflection = $reflection->getParentClass()) {
                foreach ($reflection->getReflectionConstants() as $constant) {
                    $text = $constant->getValue();
                    if (is_string($text) && ($constant->getAttributes(SkipReason::class)[0] ?? null)?->newInstance()->blocked === true) {
                        $blocked[] = $text;
                    }
                }
            }
        }

        $earlier = new \ReflectionClassConstant(BlockedReasons::class, 'EARLIER')->getValue();
        self::assertIsArray($earlier);
        self::assertNotSame([], $earlier);
        self::assertSame([], array_values(array_diff(array_keys($earlier), $blocked)), 'These reasons are no longer blocked, so their earlier wording goes too.');
    }

    /** A run keeps the text it stored, so a title it left for a reason no task gives any more still reads as blocked. */
    public function testAReasonNoTaskGivesAnyMoreStillReadsAsBlocked(): void
    {
        $reason = 'The title is not shortened, because the folder name holds no ID a media server reads';
        foreach ([SyncTitleFolderName::class, RenameTitleFoldersFromTemplate::class] as $task) {
            self::assertTrue(BlockedReasons::contain($task, $reason), $task);
            self::assertTrue(self::selected($task, $reason), $task . ' in SQL');
        }
        foreach ([
            AddSrtFilesFromImageBasedSubtitles::class => 'No picture subtitle track of the video can be converted',
            SetLanguagesOfUndeterminedSubtitleTracks::class  => 'Every undetermined subtitle track is a picture subtitle Tabularr cannot read',
        ] as $task => $general) {
            self::assertTrue(BlockedReasons::contain($task, $general), $task);
            self::assertTrue(self::selected($task, $general), $task . ' in SQL');
        }
    }

    /**
     * The blocked reasons 0.2.0-beta gave in words no task gives now, because the reason was reworded
     * or the task does that work now, still read as blocked in a run that stored them.
     */
    public function testAReasonOf020BetaStillReadsAsBlocked(): void
    {
        foreach ([
            [AddToMediaManager::class, 'No media manager held this title'],
            [FixSubtitleFiles::class, 'Changed after its preview'],
            [EditTracks::class, 'Track edits skip this file because MP4 requires a Default audio track. Convert to MKV first'],
            [WritePlexmatchFiles::class, 'No Plex library holds the series'],
            [RemovePlexmatchFiles::class, 'No Plex library holds the series'],
            [RenameFiles::class, 'The file trades names in a circle with other files of this run'],
            [RenameToEpisodeOrder::class, 'Two files would trade names'],
            [SplitMultiEpisodeFile::class, 'No black screen or chapter mark near 21:40 and 43:20, so the file is not split'],
            [SyncTitleFolderName::class, 'The file is not inside a title folder'],
        ] as [$task, $reason]) {
            self::assertTrue(BlockedReasons::contain($task, $reason), $task . ': ' . $reason);
            self::assertTrue(self::selected($task, $reason), $task . ' in SQL: ' . $reason);
        }
    }

    /**
     * A file a tool it needs cannot run for waits for the tool, for every task, and the condition
     * the Blocked tab counts with agrees, as it does for a run that stored the earlier sentence.
     */
    public function testAFileAToolCannotRunForIsBlockedForEveryTask(): void
    {
        foreach ([RenameFiles::class, ConvertToMp4::class, ''] as $task) {
            foreach (["mkvmerge is not installed, or not on this machine's PATH", 'mkvextract cannot run', 'A tool it needs cannot run'] as $reason) {
                self::assertTrue(BlockedReasons::contain($task, $reason), $task . ': ' . $reason);
                self::assertTrue(self::selected($task, $reason), $task . ' in SQL: ' . $reason);
            }
            foreach (['cannot run', " is not installed, or not on this machine's PATH"] as $reason) {
                self::assertSame(BlockedReasons::contain($task, $reason), self::selected($task, $reason), $task . ': ' . $reason);
            }
        }
    }

    /** A child gives the reasons its parents declare too. */
    public function testAParentsReasonsHoldForItsChild(): void
    {
        self::assertTrue(BlockedReasons::contain(LockMetadataInPlex::class, "Allow Locking Metadata is off in Tabularr's Plex connection"));
    }

    private static function selected(string $taskClass, string $reason): bool
    {
        $condition = BlockedReasons::condition($taskClass, 'summary', new SqlPlaceholderAllocator());
        $db = new SqliteConnection(':memory:');
        $statement = $db->prepare('SELECT ' . $condition->sql . ' FROM (SELECT :reason AS summary)');
        self::assertNotFalse($statement);
        $statement->bindValue(':reason', $reason, SQLITE3_TEXT);
        foreach ($condition->bindings as $name => [$value, $type]) {
            $statement->bindValue($name, $value, $type);
        }
        $result = $statement->execute();
        self::assertNotFalse($result);

        return ($result->fetchArray(SQLITE3_NUM) ?: [0])[0] === 1;
    }
}
