<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Staging;

use App\Core\Files\FileStamp;
use App\Core\Files\FileTransfer;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Services\FileInstaller;
use App\Tasks\Batch\Results\OutputFile;
use App\Tasks\Batch\Results\OutputKind;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Staging\JoinedInstallUndo;
use App\Tasks\Staging\StagedFile;
use App\Tasks\Staging\StagedFileRole;
use App\Tasks\Staging\StagedOutputInstaller;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLongNameConfig;
use Tests\Support\FileTransferFactory;
use Tests\Support\OutputTempPaths;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The install of a split whose original has subtitle files beside it: the subtitle files go to
 * the trash only with the original, a subtitle file the split did not cut refuses the install,
 * and a refusal says what a split did.
 */
final class StagedOutputInstallerSplitSubtitlesTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string ORIGINAL = 'Show - S01E01-E02.mkv';

    private const string SUBTITLE = 'Show - S01E01-E02.en.srt';

    private string $dir;

    private string $trash;

    protected function setUp(): void
    {
        $this->dir = $this->createTemporaryDirectory('staged-split-subtitles');
        $this->trash = $this->dir . '/Trash';
        mkdir($this->dir . '/.tmp');
        file_put_contents($this->dir . '/' . self::ORIGINAL, 'both episodes');
        file_put_contents($this->dir . '/' . self::SUBTITLE, 'subtitle of both episodes');
    }

    /**
     * A trash that cannot take the video, as a full disk cannot, leaves the video in its folder,
     * so its subtitle files stay beside it rather than go to the trash without it.
     */
    public function testTheSubtitlesStayWhenTheOriginalCannotGoToTheTrash(): void
    {
        $result = $this->install($this->split(), FileTransferFactory::refusingToMoveFrom($this->dir . '/' . self::ORIGINAL));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame('both episodes', file_get_contents($this->dir . '/' . self::ORIGINAL));
        self::assertSame('subtitle of both episodes', file_get_contents($this->dir . '/' . self::SUBTITLE));
        self::assertFileDoesNotExist($this->trash . '/' . self::SUBTITLE);
        /** @var ProcessOutcome $outcome */
        $outcome = $result->getValue();
        self::assertSame(
            [OutputKind::AddIndependent, OutputKind::AddIndependent, OutputKind::AddIndependent],
            array_values(array_map(static fn(OutputFile $output): OutputKind => $output->kind, $outcome->outputs)),
            'neither the original nor its subtitle is declared as gone',
        );
        $report = $outcome->report;
        self::assertNotNull($report);
        self::assertStringContainsString(self::ORIGINAL . ', ' . self::SUBTITLE, $report->details[0]->text);
    }

    /** The subtitle files go to the trash with the original when the trash takes it. */
    public function testTheSubtitlesGoToTheTrashWithTheOriginal(): void
    {
        $result = $this->install($this->split(), FileTransferFactory::sameDevice());

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame('both episodes', file_get_contents($this->trash . '/' . self::ORIGINAL));
        self::assertSame('subtitle of both episodes', file_get_contents($this->trash . '/' . self::SUBTITLE));
        self::assertFileDoesNotExist($this->dir . '/' . self::SUBTITLE);
    }

    /**
     * A subtitle in the original's own folder of a Subs folder goes to the part's own folder
     * there, which no file holds before the install, so the install makes it.
     */
    public function testAPartsSubtitleGoesToItsOwnFolderOfTheSubsFolder(): void
    {
        $subs = $this->dir . '/Subs/Show - S01E01-E02';
        mkdir($subs, 0777, true);
        file_put_contents($subs . '/2_English.srt', 'subtitle in the Subs folder');
        $stamp = FileStamp::of($subs . '/2_English.srt');
        self::assertNotNull($stamp);
        file_put_contents($this->dir . '/.tmp/2_English.part1.srt', 'Subs subtitle of episode 1');
        $files = [
            ...$this->split(),
            new StagedFile($this->dir . '/.tmp/2_English.part1.srt', $this->dir . '/Subs/Show - S01E01/2_English.srt', StagedFileRole::PartSidecar, OutputKind::AddIndependent, fromPath: $subs . '/2_English.srt'),
            new StagedFile($subs . '/2_English.srt', $this->trash . '/Subs/Show - S01E01-E02/2_English.srt', StagedFileRole::Archive, OutputKind::TrashConsumed, sourceSize: $stamp->size, sourceMtime: $stamp->mtime, sourceIdentity: $stamp->identity),
        ];

        $result = $this->install($files, FileTransferFactory::sameDevice());

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame('Subs subtitle of episode 1', file_get_contents($this->dir . '/Subs/Show - S01E01/2_English.srt'));
        self::assertSame('subtitle in the Subs folder', file_get_contents($this->trash . '/Subs/Show - S01E01-E02/2_English.srt'));
        self::assertSame('episode 1', file_get_contents($this->dir . '/Show - S01E01.mkv'));
        self::assertDirectoryDoesNotExist($subs, 'The folder of the original in the Subs folder, which the install emptied, is removed.');
        self::assertDirectoryExists($this->dir . '/Subs');
    }

    /**
     * A Subs folder that held only the original's subtitles, right inside it or in the original's
     * own folder there, is removed with that folder once the install has emptied both, and a
     * folder that still holds a file of another video stays.
     */
    public function testTheSubsFoldersTheInstallEmptiedAreRemovedAndNoOther(): void
    {
        $subs = $this->dir . '/Subs';
        mkdir($subs . '/Show - S01E01-E02', 0777, true);
        mkdir($subs . '/Other', 0777, true);
        file_put_contents($subs . '/Show - S01E01-E02/2_English.srt', 'own folder');
        file_put_contents($subs . '/Other/1_English.srt', 'another video');
        $own = FileStamp::of($subs . '/Show - S01E01-E02/2_English.srt');
        self::assertNotNull($own);
        $files = [
            ...$this->split(),
            new StagedFile($subs . '/Show - S01E01-E02/2_English.srt', $this->trash . '/Subs/Show - S01E01-E02/2_English.srt', StagedFileRole::Archive, OutputKind::TrashConsumed, sourceSize: $own->size, sourceMtime: $own->mtime, sourceIdentity: $own->identity),
        ];

        $result = $this->install($files, FileTransferFactory::sameDevice());

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertDirectoryDoesNotExist($subs . '/Show - S01E01-E02');
        self::assertFileExists($subs . '/Other/1_English.srt');
    }

    /** A Subs folder that held only the original's subtitle, right inside it, is removed once the install has emptied it. */
    public function testASubsFolderTheInstallEmptiedIsRemoved(): void
    {
        $subs = $this->dir . '/Subs';
        mkdir($subs, 0777, true);
        file_put_contents($subs . '/Forced.srt', 'right inside');
        $stamp = FileStamp::of($subs . '/Forced.srt');
        self::assertNotNull($stamp);
        $files = [
            ...$this->split(),
            new StagedFile($subs . '/Forced.srt', $this->trash . '/Subs/Forced.srt', StagedFileRole::Archive, OutputKind::TrashConsumed, sourceSize: $stamp->size, sourceMtime: $stamp->mtime, sourceIdentity: $stamp->identity),
        ];

        $result = $this->install($files, FileTransferFactory::sameDevice());

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertDirectoryDoesNotExist($subs);
        self::assertDirectoryExists($this->dir);
    }

    /**
     * A subtitle file that arrived beside the original while the split waited was cut for no
     * part, so the install is refused before anything moves, and the file is not left beside no
     * video.
     */
    public function testASubtitleTheSplitDidNotCutRefusesTheInstall(): void
    {
        $files = $this->split();
        file_put_contents($this->dir . '/Show - S01E01-E02.fr.srt', 'arrived since');

        $result = $this->install($files, FileTransferFactory::sameDevice());

        self::assertTrue($result->isFailure());
        self::assertSame(
            'The output was not installed, and the original stays where it is. The subtitle file Show - S01E01-E02.fr.srt of the original was not cut with it, so no part would get it. Reject the output and run the task again.',
            $result->getMessage(),
        );
        self::assertSame('both episodes', file_get_contents($this->dir . '/' . self::ORIGINAL));
        self::assertFileDoesNotExist($this->dir . '/Show - S01E01.mkv');
        self::assertFileExists($this->dir . '/.tmp/part1.mkv');
    }

    /** A file beside the original that is no subtitle, such as an image, refuses nothing. */
    public function testAFileThatIsNoSubtitleRefusesNothing(): void
    {
        $files = $this->split();
        file_put_contents($this->dir . '/Show - S01E01-E02-thumb.jpg', 'image');
        file_put_contents($this->dir . '/Show - S01E01-E02 - Extended.mkv', 'another video');
        file_put_contents($this->dir . '/Show - S01E01-E02 - Extended.en.srt', 'the subtitle of another video');

        self::assertTrue($this->install($files, FileTransferFactory::sameDevice())->isSuccess());
    }

    /**
     * An NFO file of the original goes to the trash with it as it is now, so one a media manager
     * wrote again while the split waited refuses nothing, and one that is gone by then is left out
     * without a word, because there is nothing of it to keep.
     */
    public function testAnNfoFileGoesAsItIsAndOneThatIsGoneIsLeftOut(): void
    {
        $nfo = $this->dir . '/Show - S01E01-E02.nfo';
        $thumb = $this->dir . '/Show - S01E01-E02-thumb.jpg';
        file_put_contents($nfo, '<episodedetails/>');
        $files = [
            ...$this->split(),
            new StagedFile($nfo, $this->trash . '/Show - S01E01-E02.nfo', StagedFileRole::Archive, OutputKind::TrashConsumed),
            new StagedFile($thumb, $this->trash . '/Show - S01E01-E02-thumb.jpg', StagedFileRole::Archive, OutputKind::TrashConsumed),
        ];
        file_put_contents($nfo, '<episodedetails><title>Written again</title></episodedetails>');

        $result = $this->install($files, FileTransferFactory::sameDevice());

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame('<episodedetails><title>Written again</title></episodedetails>', file_get_contents($this->trash . '/Show - S01E01-E02.nfo'));
        /** @var ProcessOutcome $outcome */
        $outcome = $result->getValue();
        self::assertNull($outcome->report, 'nothing stayed behind to report');
        self::assertSame(
            [$this->dir . '/' . self::SUBTITLE, $nfo],
            array_values(array_map(static fn(OutputFile $output): string => $output->path, array_filter($outcome->outputs, static fn(OutputFile $output): bool => $output->kind === OutputKind::TrashConsumed))),
            'only what went to the trash is declared',
        );
    }

    /** An install that already archived the original and runs again asks nothing of its folder. */
    public function testARepeatedInstallIsNotRefusedForASubtitleThatArrivedAfterIt(): void
    {
        $files = $this->split();
        self::assertTrue($this->install($files, FileTransferFactory::sameDevice())->isSuccess());
        file_put_contents($this->dir . '/Show - S01E01-E02.fr.srt', 'arrived after the install');

        self::assertTrue($this->install($files, FileTransferFactory::sameDevice())->isSuccess());
    }

    /** A subtitle that changed since the split refuses the install in a split's words. */
    public function testAChangedSubtitleIsSaidToHaveChangedAfterTheSplit(): void
    {
        $files = $this->split();
        file_put_contents($this->dir . '/' . self::SUBTITLE, 'subtitle of both episodes, with a cue a person added');

        $result = $this->install($files, FileTransferFactory::sameDevice());

        self::assertTrue($result->isFailure());
        self::assertSame(
            'The output was not installed, and the original stays where it is. ' . self::SUBTITLE . ' changed after the file was split. Reject the output and run the task again.',
            $result->getMessage(),
        );
    }

    /**
     * A split as the task stages it: two parts, one part's subtitle, the original, and the
     * original's subtitle as it is now.
     *
     * @return list<StagedFile>
     */
    private function split(): array
    {
        file_put_contents($this->dir . '/.tmp/part1.mkv', 'episode 1');
        file_put_contents($this->dir . '/.tmp/part2.mkv', 'episode 2');
        file_put_contents($this->dir . '/.tmp/part1.en.srt', 'subtitle of episode 1');
        $subtitle = $this->dir . '/' . self::SUBTITLE;
        $stamp = FileStamp::of($subtitle);
        self::assertNotNull($stamp);

        return [
            new StagedFile($this->dir . '/.tmp/part1.mkv', $this->dir . '/Show - S01E01.mkv', StagedFileRole::Part, OutputKind::AddIndependent),
            new StagedFile($this->dir . '/.tmp/part2.mkv', $this->dir . '/Show - S01E02.mkv', StagedFileRole::Part, OutputKind::AddIndependent),
            new StagedFile($this->dir . '/.tmp/part1.en.srt', $this->dir . '/Show - S01E01.en.srt', StagedFileRole::PartSidecar, OutputKind::AddIndependent, fromPath: $subtitle),
            new StagedFile($this->dir . '/' . self::ORIGINAL, $this->trash . '/' . self::ORIGINAL, StagedFileRole::Archive, OutputKind::Trash),
            new StagedFile($subtitle, $this->trash . '/' . self::SUBTITLE, StagedFileRole::Archive, OutputKind::TrashConsumed, sourceSize: $stamp->size, sourceMtime: $stamp->mtime, sourceIdentity: $stamp->identity),
        ];
    }

    /**
     * @param list<StagedFile> $files
     * @return Result<ProcessOutcome>
     */
    private function install(array $files, FileTransfer $transfer): Result
    {
        return (new StagedOutputInstaller(
            $transfer,
            OutputTempPaths::alwaysReturning('/unused'),
            new ResultHandler(FileTransferFactory::silentLogger()),
            FileTransferFactory::silentLogger(),
            self::createStub(FileInstaller::class),
            FixedLongNameConfig::policy(),
            self::createStub(JoinedInstallUndo::class),
        ))->install($files, new TaskRunFile($this->dir . '/' . self::ORIGINAL));
    }
}
