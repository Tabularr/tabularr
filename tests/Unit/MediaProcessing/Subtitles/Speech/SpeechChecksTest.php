<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Speech;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Checks\SubtitleChecks;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextCache;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextExtractionLauncher;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextStore;
use App\MediaProcessing\Subtitles\Speech\SpeechAudioTrack;
use App\MediaProcessing\Subtitles\Speech\SpeechChannel;
use App\MediaProcessing\Subtitles\Speech\SpeechCheckKind;
use App\MediaProcessing\Subtitles\Speech\SpeechChecks;
use App\MediaProcessing\Subtitles\Speech\SpeechCheckSetting;
use App\MediaProcessing\Subtitles\Speech\SpeechCheckStore;
use App\MediaProcessing\Subtitles\Speech\SpeechCheckSubject;
use App\MediaProcessing\Subtitles\Speech\SpeechProfile;
use App\MediaProcessing\Subtitles\Speech\SpeechProfileAsks;
use App\MediaProcessing\Subtitles\Speech\SpeechProfileRefusal;
use App\MediaProcessing\Subtitles\Speech\SpeechProfiles;
use App\MediaProcessing\Subtitles\Speech\SpeechProfileStore;
use App\MediaProcessing\Subtitles\Speech\SpeechTrackChoice;
use App\MediaProcessing\Subtitles\Speech\SpeechTrackReason;
use App\MediaProcessing\Subtitles\Timing\SpeechAligner;
use App\MediaProcessing\Subtitles\Timing\SubtitleSpeed;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Speech\SpeechCheckExamples;
use Tests\Support\Speech\SpeechProgram;
use Tests\Support\Subtitles\CueListLoaderFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * An ask keeps the subtitle waiting and asks for its video's speech profile, and only a check
 * that the setting or a person asks for is asked. A run checks each waiting subtitle whose
 * profile is kept, settles one whose profile could not be read with the reason, and leaves the
 * rest waiting, so nothing is read on the way.
 */
final class SpeechChecksTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private SqliteConnection $db;
    private SpeechChecks $checks;
    private SpeechProfileStore $profileStore;
    private SpeechProfileAsks $asks;
    private string $dir;
    private string $setting = 'every';
    private bool $newSubtitlesOn = true;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $this->db->exec("ATTACH DATABASE ':memory:' AS runtime");
        (new RuntimeSchema())->ensure($this->db);
        $this->db->exec('CREATE TABLE media_files (id INTEGER PRIMARY KEY, media_item_id INTEGER, file_path TEXT NOT NULL, file_size INTEGER NOT NULL, file_mtime INTEGER NOT NULL, deleted_at TEXT)');
        $this->db->exec("INSERT INTO media_files (id, file_path, file_size, file_mtime) VALUES (7, '/media/program.mkv', 1000, 1700000000)");
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $config = self::createStub(Config::class);
        $config->method('settingInt')->willReturnCallback(static fn(string $key): int => $key === 'speech_profiles.keep_days' ? 90 : 1024);
        $config->method('settingString')->willReturnCallback(fn(string $key): string => $key === SpeechCheckSetting::KEY ? $this->setting : '');
        $config->method('settingBool')->willReturnCallback(fn(string $key): bool => $key === SubtitleChecks::ENABLED_SETTING ? $this->newSubtitlesOn : false);
        $logger = self::createStub(LoggerInterface::class);
        $handler = new ResultHandler($logger);
        $this->profileStore = new SpeechProfileStore($main, $logger, new SqliteRunnerFactory(), $config);
        $this->asks = new SpeechProfileAsks($main, $logger, new SqliteRunnerFactory());
        $profiles = new SpeechProfiles($this->profileStore, $this->asks, new LanguageUtils(), $config, $handler);
        $this->dir = $this->createTemporaryDirectory('speech-checks');
        $this->checks = new SpeechChecks(
            new SpeechCheckStore($main, $logger, new SqliteRunnerFactory()),
            $profiles,
            CueListLoaderFactory::real(),
            new EmbeddedTextCache(new EmbeddedTextStore($this->dir), self::createStub(EmbeddedTextExtractionLauncher::class), $handler, $logger),
            new SpeechAligner(),
            new LanguageUtils(),
            $config,
            $handler,
            $logger,
        );
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testAnAskWaitsAndAsksForTheProfile(): void
    {
        $subject = $this->subtitle(SpeechProgram::srt(7_300));

        self::assertTrue($this->checks->ask($subject)->getValue());

        self::assertSame(SpeechCheckKind::Waiting, $this->checks->known([$subject])[$subject->key()]->check->kind());
        self::assertSame(1, (int) $this->db->querySingle('SELECT COUNT(*) FROM runtime.media_file_owed_speech_profiles WHERE media_file_id = 7'));
        self::assertNotSame('', $this->checks->owedState()->getValue());
    }

    /**
     * Prune History and Logs drops a check asked for longer ago than Audio Reading Retention keeps a
     * profile, and every check of a video that is gone, so the kept checks never grow without end.
     */
    public function testPruneDropsOldChecksAndTheChecksOfAGoneVideo(): void
    {
        $subject = $this->subtitle(SpeechProgram::srt(7_300));
        self::assertTrue($this->checks->ask($subject)->getValue());
        $now = time();

        self::assertSame(0, $this->checks->prune($now)->getValue(), 'A check asked for today is kept.');

        $this->db->exec("UPDATE runtime.cache_speech_checks SET asked_at = '2020-01-01 00:00:00'");
        self::assertSame(1, $this->checks->prune($now)->getValue());

        self::assertTrue($this->checks->ask($subject)->getValue());
        $this->db->exec("UPDATE media_files SET deleted_at = '2026-12-10 00:00:00' WHERE id = 7");
        self::assertSame(1, $this->checks->prune($now)->getValue(), 'The check of a gone video is dropped.');
    }

    /**
     * For Every New Subtitle asks for every new subtitle, the one a timing check lined up with
     * another subtitle too, because that other subtitle can be off as well. A subtitle that waits
     * already is not asked for again.
     */
    public function testEveryNewSubtitleIsAskedForWhateverItsTimingCheckFound(): void
    {
        $subject = $this->subtitle(SpeechProgram::srt(7_300));

        self::assertTrue($this->checks->askForNewSubtitle($subject)->getValue(), 'A subtitle its timing check lined up is checked too.');
        self::assertSame(SpeechCheckKind::Waiting, $this->checks->known([$subject])[$subject->key()]->check->kind());
        self::assertSame(1, (int) $this->db->querySingle('SELECT COUNT(*) FROM runtime.media_file_owed_speech_profiles WHERE media_file_id = 7'));
        self::assertFalse($this->checks->askForNewSubtitle($subject)->getValue(), 'A subtitle that waits already is not asked for again.');
    }

    /**
     * A new subtitle of a video whose speech profile is kept waits for its check with no new read
     * of the video, and the next run checks it from the kept profile.
     */
    public function testANewSubtitleOfAVideoWithAKeptProfileReadsNothingNew(): void
    {
        $this->keepProgram();
        $subject = $this->subtitle(SpeechProgram::srt(7_300));

        self::assertTrue($this->checks->askForNewSubtitle($subject)->getValue());

        self::assertSame(0, (int) $this->db->querySingle('SELECT COUNT(*) FROM runtime.media_file_owed_speech_profiles'), 'The video is not read again.');
        self::assertTrue($this->checks->runOwed(static fn(): bool => false)->isSuccess());
        self::assertNotSame(SpeechCheckKind::Waiting, $this->checks->known([$subject])[$subject->key()]->check->kind());
    }

    public function testNoNewSubtitleIsAskedForUnlessTheSettingIsForEveryNewSubtitle(): void
    {
        $subject = $this->subtitle(SpeechProgram::srt(7_300));
        foreach (['off', 'asked'] as $setting) {
            $this->setting = $setting;

            self::assertFalse($this->checks->askForNewSubtitle($subject)->getValue());
        }
        self::assertSame([], $this->checks->known([$subject]));
        self::assertSame(0, (int) $this->db->querySingle('SELECT COUNT(*) FROM runtime.media_file_owed_speech_profiles'));
    }

    /** While New Subtitles is off nothing asks by itself, whatever the speech settings say. */
    public function testNothingIsAskedByItselfWhileNewSubtitlesIsOff(): void
    {
        $this->newSubtitlesOn = false;
        $subject = $this->subtitle(SpeechProgram::srt(7_300));

        self::assertFalse($this->checks->askForNewSubtitle($subject)->getValue());
        self::assertFalse($this->checks->askUnlessKept($subject)->getValue(), 'Neither the Bazarr hook nor a timing reference asks.');
        self::assertSame(0, (int) $this->db->querySingle('SELECT COUNT(*) FROM runtime.media_file_owed_speech_profiles'));

        self::assertTrue($this->checks->ask($subject)->getValue(), 'A person still asks.');
    }

    /**
     * An ask a setting made before New Subtitles was turned off goes with the profile ask it made,
     * and a person's ask stays, with the profile ask of a video no check waits for.
     */
    public function testDroppingSettingAsksKeepsWhatAPersonAsked(): void
    {
        $this->db->exec("INSERT INTO media_files (id, file_path, file_size, file_mtime) VALUES (8, '/media/other.mkv', 1000, 1700000000), (9, '/media/third.mkv', 1000, 1700000000)");
        $bySetting = $this->subtitle(SpeechProgram::srt(7_300));
        self::assertTrue($this->checks->askUnlessKept($bySetting)->getValue());
        $byPerson = new SpeechCheckSubject(8, '1000:1700000000', 'en', $this->dir . '/other.en.srt', '10:1700000000');
        self::assertTrue($this->checks->ask($byPerson)->getValue());
        self::assertTrue($this->asks->ask(9, 'en', null)->isSuccess());

        self::assertSame(1, $this->checks->dropSettingAsks()->getValue());

        self::assertSame([], $this->checks->known([$bySetting]));
        self::assertSame(SpeechCheckKind::Waiting, $this->checks->known([$byPerson])[$byPerson->key()]->check->kind());
        self::assertSame(0, (int) $this->db->querySingle('SELECT COUNT(*) FROM runtime.media_file_owed_speech_profiles WHERE media_file_id = 7'));
        self::assertSame(2, (int) $this->db->querySingle('SELECT COUNT(*) FROM runtime.media_file_owed_speech_profiles WHERE media_file_id IN (8, 9)'));
    }

    /**
     * A person who opens Sync to Audio on a subtitle whose check a setting asked for makes that
     * check theirs, so New Subtitles being turned off never drops the read a person waits for.
     */
    public function testAPersonWhoOpensAWaitingSettingCheckMakesItTheirs(): void
    {
        $subject = $this->subtitle(SpeechProgram::srt(7_300));
        self::assertTrue($this->checks->askUnlessKept($subject)->getValue());

        self::assertSame(SpeechCheckKind::Waiting, $this->checks->forPerson($subject, null)->kind());
        self::assertSame(0, $this->checks->dropSettingAsks()->getValue(), 'The check is the person\'s now.');

        self::assertSame(SpeechCheckKind::Waiting, $this->checks->known([$subject])[$subject->key()]->check->kind());
        self::assertSame(1, (int) $this->db->querySingle('SELECT COUNT(*) FROM runtime.media_file_owed_speech_profiles WHERE media_file_id = 7'), 'The profile ask stays.');
    }

    public function testAPersonWhoOpensAKeptCheckGetsItWithoutAskingAgain(): void
    {
        $subject = $this->subtitle(SpeechProgram::srt(7_300));
        self::assertTrue($this->checks->ask($subject)->isSuccess());
        $this->keepProgram();
        self::assertTrue($this->checks->runOwed(static fn(): bool => false)->isSuccess());

        self::assertSame(SpeechCheckKind::Late, $this->checks->forPerson($subject, null)->kind());
        self::assertSame(SpeechCheckKind::Waiting, $this->checks->forPerson($subject, 3)->kind(), 'Another track is asked for.');
    }

    /** A person who chose other speeds waits for a check that tries them, and the run tries just those. */
    public function testAPersonWhoChoseOtherSpeedsGetsACheckThatTriesThem(): void
    {
        $subject = $this->subtitle(SpeechProgram::srt(7_300));
        self::assertTrue($this->checks->ask($subject)->isSuccess());
        $this->keepProgram();
        self::assertTrue($this->checks->runOwed(static fn(): bool => false)->isSuccess());

        self::assertSame(SpeechCheckKind::Waiting, $this->checks->forPerson($subject, null, [SubtitleSpeed::None])->kind());
        self::assertCount(1, $this->checks->runOwed(static fn(): bool => false)->getValue()->settled);

        $check = $this->checks->forPerson($subject, null, [SubtitleSpeed::None]);
        self::assertSame(['none'], $check->speedsTried);
        self::assertSame(SpeechCheckKind::Late, $check->kind());
    }

    /**
     * A person who goes back to the speeds Tabularr tries by default, after a check that tried
     * only No Change, waits for a check that tries them, because the answer of No Change alone
     * would show under a choice that names more speeds.
     */
    public function testAPersonWhoGoesBackToTheDefaultSpeedsGetsACheckThatTriesThem(): void
    {
        $subject = $this->subtitle(SpeechProgram::srt(7_300));
        self::assertSame(SpeechCheckKind::Waiting, $this->checks->forPerson($subject, null, [SubtitleSpeed::None])->kind());
        $this->keepProgram();
        self::assertTrue($this->checks->runOwed(static fn(): bool => false)->isSuccess());
        self::assertSame(['none'], $this->checks->forPerson($subject, null, [SubtitleSpeed::None])->speedsTried);

        self::assertSame(SpeechCheckKind::Waiting, $this->checks->forPerson($subject, null)->kind());
        self::assertTrue($this->checks->runOwed(static fn(): bool => false)->isSuccess());
        $check = $this->checks->forPerson($subject, null);
        self::assertCount(count(SpeechAligner::speedsFor()), $check->speedsTried);
        self::assertSame(SpeechCheckKind::Late, $check->kind());
    }

    /**
     * A check asked again from another audio track in the second its first ask was taken waits
     * for its own answer, so the answer from the first track is never kept as the answer to it.
     */
    public function testAnAnswerIsNotKeptForAnAskFromAnotherTrackMadeInTheSameSecond(): void
    {
        $subject = $this->subtitle(SpeechProgram::srt(7_300));
        self::assertTrue($this->checks->ask($subject)->isSuccess());
        $this->keepProgram();
        $store = new SpeechCheckStore($this->mainOf(), self::createStub(LoggerInterface::class), new SqliteRunnerFactory());
        $taken = $store->owed(10)->getValue()[0];
        self::assertTrue($this->checks->ask($subject, 3)->isSuccess());
        $this->db->exec("UPDATE runtime.cache_speech_checks SET asked_at = '" . $taken->askedAt . "'");

        self::assertTrue($store->save($taken, SpeechCheckExamples::late(7_300))->isSuccess());

        self::assertSame(SpeechCheckKind::Waiting, $this->checks->known([$subject])[$subject->key()]->check->kind());
        self::assertSame(3, $this->checks->known([$subject])[$subject->key()]->audioStream);
    }

    public function testARunChecksASubtitleOnceItsProfileIsKept(): void
    {
        $subject = $this->subtitle(SpeechProgram::srt(7_300));
        self::assertTrue($this->checks->ask($subject)->isSuccess());

        self::assertSame([], $this->checks->runOwed(static fn(): bool => false)->getValue()->settled, 'No profile is kept yet, so the check waits.');
        $this->keepProgram();
        $settled = $this->checks->runOwed(static fn(): bool => false)->getValue()->settled;

        self::assertCount(1, $settled);
        $check = $this->checks->known([$subject])[$subject->key()]->check;
        self::assertSame(SpeechCheckKind::Late, $check->kind());
        self::assertEqualsWithDelta(-7_300, $check->offsetMs(), 300);
        self::assertSame('English', $check->audioLanguage);
        self::assertSame('', $this->checks->owedState()->getValue());
    }

    public function testASubtitleInSyncIsInSync(): void
    {
        $subject = $this->subtitle(SpeechProgram::srt());
        self::assertTrue($this->checks->ask($subject)->isSuccess());
        $this->keepProgram();

        self::assertTrue($this->checks->runOwed(static fn(): bool => false)->isSuccess());

        self::assertSame(SpeechCheckKind::InSync, $this->checks->known([$subject])[$subject->key()]->check->kind());
    }

    /**
     * A subtitle moved by half a second either way is never shown in sync on New Subtitles. The
     * check left an answer within 500 ms of no change as no change, so such a subtitle read as in
     * sync, and it now leaves only an answer within {@see SpeechAligner::VERDICT_UNCHANGED_MS} so.
     *
     * @return iterable<string, array{int, SpeechCheckKind}>
     */
    public static function shiftsOfHalfASecond(): iterable
    {
        yield 'half a second late' => [500, SpeechCheckKind::Late];
        yield 'half a second early' => [-500, SpeechCheckKind::Early];
    }

    #[DataProvider('shiftsOfHalfASecond')]
    public function testASubtitleMovedByHalfASecondIsNeverInSync(int $shiftMs, SpeechCheckKind $kind): void
    {
        $subject = $this->subtitle(SpeechProgram::srt($shiftMs));
        self::assertTrue($this->checks->ask($subject)->isSuccess());
        $this->keepProgram();

        self::assertTrue($this->checks->runOwed(static fn(): bool => false)->isSuccess());

        $check = $this->checks->known([$subject])[$subject->key()]->check;
        self::assertSame($kind, $check->kind());
        self::assertEqualsWithDelta(-$shiftMs, $check->offsetMs(), 250);
    }

    /**
     * Sync to Audio writes the change of the check a person's task asks for, which is the check
     * New Subtitles shows, so a subtitle the row shows half a second early or late is moved by the
     * sync. The task's check left an answer within 500 ms of no change as no change, so the row
     * said Lines 0.5 s early and the sync moved no line.
     */
    #[DataProvider('shiftsOfHalfASecond')]
    public function testATaskAPersonStartedChecksAsNewSubtitlesDoes(int $shiftMs, SpeechCheckKind $kind): void
    {
        $this->keepProgram();
        $cues = CueListLoaderFactory::real()->fromText(SpeechProgram::srt($shiftMs), 'srt', 'program.en.srt')->getValue();

        $check = $this->checks->checkCues(7, $cues, null)->getValue();

        self::assertNotNull($check);
        self::assertSame($kind, $check->kind());
        self::assertEqualsWithDelta(-$shiftMs, $check->offsetMs(), 250);
    }

    public function testAVideoWithOnlyADubIsSettledWithTheReason(): void
    {
        $subject = $this->subtitle(SpeechProgram::srt(7_300));
        self::assertTrue($this->checks->ask($subject)->isSuccess());
        $this->db->exec("UPDATE runtime.media_file_owed_speech_profiles SET refused_kind = '" . SpeechProfileRefusal::OnlyDubs->value . "', refused_at = '2026-12-09 10:00:00'");

        self::assertTrue($this->checks->runOwed(static fn(): bool => false)->isSuccess());

        self::assertSame(SpeechCheckKind::OnlyDub, $this->checks->known([$subject])[$subject->key()]->check->kind());
    }

    /**
     * A check whose video changed on its drive since the last scan says so, rather than wait for
     * a profile that is never read, because the next scan gives the subtitle a new check.
     */
    public function testACheckOfAVideoThatChangedSinceTheScanSaysSo(): void
    {
        $subject = $this->subtitle(SpeechProgram::srt(7_300));
        self::assertTrue($this->checks->ask($subject)->isSuccess());
        $this->db->exec("UPDATE runtime.media_file_owed_speech_profiles SET refused_kind = '" . SpeechProfileRefusal::FileChanged->value . "', refused_at = '2026-12-09 10:00:00'");

        self::assertCount(1, $this->checks->runOwed(static fn(): bool => false)->getValue()->settled);

        self::assertSame(SpeechCheckKind::NotRead, $this->checks->known([$subject])[$subject->key()]->check->kind());
        self::assertSame('', $this->checks->owedState()->getValue(), 'Nothing waits, so Read Audio for Subtitle Checks is not started again and again.');
    }

    /** A check whose video's profile is neither kept nor asked for asks for it again, so it never waits for nothing. */
    public function testACheckWhoseProfileAskWasLostAsksAgain(): void
    {
        $subject = $this->subtitle(SpeechProgram::srt(7_300));
        self::assertTrue($this->checks->ask($subject)->isSuccess());
        $this->db->exec('DELETE FROM runtime.media_file_owed_speech_profiles');

        self::assertSame([], $this->checks->runOwed(static fn(): bool => false)->getValue()->settled);

        self::assertSame(1, (int) $this->db->querySingle('SELECT COUNT(*) FROM runtime.media_file_owed_speech_profiles WHERE media_file_id = 7 AND refused_kind IS NULL'));
    }

    public function testACheckAskedFromAnotherTrackWaitsForThatTrack(): void
    {
        $subject = $this->subtitle(SpeechProgram::srt(7_300));
        $this->keepProgram();
        self::assertTrue($this->checks->ask($subject, 3)->isSuccess());

        self::assertTrue($this->checks->runOwed(static fn(): bool => false)->isSuccess());

        self::assertSame(SpeechCheckKind::Waiting, $this->checks->known([$subject])[$subject->key()]->check->kind(), 'The kept profile is of track 1.');
    }

    /**
     * A waiting check of a subtitle file that changed since it was asked is about a version of the
     * file that is gone, and nothing shows a check under its key, because the page asks under the
     * file's new size and modified time. It is taken away rather than read for, so no video is
     * read again for it, as for a check the update to the rule for parts that cross set waiting.
     */
    public function testAWaitingCheckOfASubtitleFileThatChangedIsTakenAwayWithoutAskingForTheProfile(): void
    {
        $subject = $this->subtitle(SpeechProgram::srt(7_300));
        self::assertTrue($this->checks->ask($subject)->isSuccess());
        $this->db->exec('DELETE FROM runtime.media_file_owed_speech_profiles');
        $this->rewrite($subject, SpeechProgram::srt(7_300) . "\n");

        self::assertSame([], $this->checks->runOwed(static fn(): bool => false)->getValue()->settled);

        self::assertSame([], $this->checks->known([$subject]), 'The check of the old version is taken away.');
        self::assertSame(0, (int) $this->db->querySingle('SELECT COUNT(*) FROM runtime.media_file_owed_speech_profiles'), 'No profile is asked for, so no video is read.');
    }

    /** A waiting check of a subtitle file that changed is taken away even while its video's profile is kept, rather than kept under a key nothing asks for. */
    public function testAWaitingCheckOfASubtitleFileThatChangedIsNotAlignedFromAKeptProfile(): void
    {
        $subject = $this->subtitle(SpeechProgram::srt(7_300));
        self::assertTrue($this->checks->ask($subject)->isSuccess());
        $this->keepProgram();
        $this->rewrite($subject, SpeechProgram::srt(7_300) . "\n");

        self::assertSame([], $this->checks->runOwed(static fn(): bool => false)->getValue()->settled);

        self::assertSame([], $this->checks->known([$subject]));
        self::assertSame('', $this->checks->owedState()->getValue());
    }

    public function testARunStopsWhenAskedTo(): void
    {
        $subject = $this->subtitle(SpeechProgram::srt(7_300));
        self::assertTrue($this->checks->ask($subject)->isSuccess());
        $this->keepProgram();

        self::assertSame([], $this->checks->runOwed(static fn(): bool => true)->getValue()->settled);
    }

    private function subtitle(string $srt): SpeechCheckSubject
    {
        $path = $this->dir . '/program.en.srt';
        file_put_contents($path, $srt);
        clearstatcache();

        return new SpeechCheckSubject(7, '1000:1700000000', 'en', $path, (string) filesize($path) . ':' . (string) filemtime($path), newSubtitleId: 3);
    }

    /** Writes the subtitle file again with other bytes, so its size and modified time no longer match its check's key. */
    private function rewrite(SpeechCheckSubject $subject, string $srt): void
    {
        self::assertNotNull($subject->filePath);
        file_put_contents($subject->filePath, $srt);
        touch($subject->filePath, time() + 60);
        clearstatcache();
    }

    private function mainOf(): MainDatabase
    {
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);

        return $main;
    }

    private function keepProgram(): void
    {
        $track = new SpeechAudioTrack(1, 'aac', 2, 'stereo', 'en', '');
        $saved = $this->profileStore->save(7, 1000, 1700000000, new SpeechProfile(SpeechProgram::keptProfile(), -20.0, $track, SpeechChannel::Downmix), new SpeechTrackChoice($track, SpeechTrackReason::SubtitleLanguage, null, null), 3_000);
        self::assertTrue($saved->isSuccess());
        $this->db->exec('DELETE FROM runtime.media_file_owed_speech_profiles');
    }
}
