<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services\Files;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\CommandRunner;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\Library\Access\LinkedFileRule;
use App\Library\Files\MediaFileRepository;
use App\Library\Libraries\LibraryRepository;
use App\Library\Models\MediaFile;
use App\Library\Restore\TrashSourceResolver;
use App\MediaInfo\Database\MediaInfoRepository;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Parsing\MediaInfoJsonParser;
use App\MediaInfo\Parsing\MusicTagNormalizer;
use App\Streaming\HlsSubject;
use App\Tasks\Staging\StagedFile;
use App\Tasks\Staging\StagedFileRole;
use App\Tasks\Staging\StagedOutput;
use App\Tasks\Staging\StagedOutputProbe;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Services\Files\PlayableFileLocator;
use App\Web\Services\Files\PlaybackSource;
use App\Web\Services\Files\PlaybackSubjects;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\BuildsPlaybackSubjects;
use Tests\Support\Files\FileLookup;
use Tests\Support\Files\InMemoryMountPointRecord;
use Tests\Support\Files\ProbeGuardFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\TrashLocationsFactory;

/**
 * How a player's route becomes the file it converts: a staged output and a trash copy are
 * found by the same authority their serve routes use, and each refusal is the serve route's.
 */
final class PlaybackSubjectsTest extends TestCase
{
    use BuildsPlaybackSubjects;
    use CreatesTemporaryDirectories;

    public function testAStagedOutputIsFoundByItsRowAndIndex(): void
    {
        $subject = $this->subjects(stagedPath: __FILE__)->resolve($this->staged(5, 1), PlaybackSource::StagedOutput, 'test');

        self::assertInstanceOf(HlsSubject::class, $subject);
        self::assertSame('st5o1', $subject->key);
        self::assertSame(__FILE__, $subject->path);
    }

    /** The length read when the output was staged, so no MediaInfo runs for a staged output. */
    public function testAStagedOutputsLengthIsTheOneReadWhenItWasStaged(): void
    {
        $row = new StagedOutput(5, 9, 'remux', 3, '/lib/a.mkv', 10, 0, [
            new StagedFile('/lib/.tmp/a.mkv', '/lib/a.mkv', StagedFileRole::Archive),
            new StagedFile('/lib/.tmp/a.out.mkv', '/lib/a.mkv', StagedFileRole::Replacement, probe: new StagedOutputProbe('Matroska', 1325.5)),
        ], 10, 'now');

        $subject = $this->subjects(stagedPath: __FILE__, stagedRow: $row)->resolve($this->staged(5, 1), PlaybackSource::StagedOutput, 'test');

        self::assertInstanceOf(HlsSubject::class, $subject);
        self::assertSame(1325.5, $subject->duration());
    }

    public function testAStagedOutputThatIsNoLongerWaitingIsA404(): void
    {
        $refusal = $this->subjects(stagedPath: null)->resolve($this->staged(5, 0), PlaybackSource::StagedOutput, 'test');

        self::assertInstanceOf(Response::class, $refusal);
        self::assertSame(404, $refusal->getStatusCode());
        self::assertStringContainsString('no longer waiting', $refusal->getBody());
    }

    public function testAStagedOutputOnADriveThatDoesNotAnswerIsA503(): void
    {
        $refusal = $this->subjects(stagedPath: false)->resolve($this->staged(5, 0), PlaybackSource::StagedOutput, 'test');

        self::assertInstanceOf(Response::class, $refusal);
        self::assertSame(503, $refusal->getStatusCode());
    }

    public function testAStagedRouteWithoutAnIndexIsA400(): void
    {
        $refusal = $this->subjects(stagedPath: __FILE__)->keyFor(new Request('GET', '/ui/staged', [], [], [], ['id' => '5']), PlaybackSource::StagedOutput);

        self::assertInstanceOf(Response::class, $refusal);
        self::assertSame(400, $refusal->getStatusCode());
    }

    public function testATrashCopyIsFoundByItsCopyId(): void
    {
        $subject = $this->subjects(trashCopyPath: Result::successWithString(__FILE__, '', LogLevel::Debug))
            ->resolve($this->copy(9), PlaybackSource::TrashCopy, 'test');

        self::assertInstanceOf(HlsSubject::class, $subject);
        self::assertSame('tc9', $subject->key);
        self::assertSame(__FILE__, $subject->path);
    }

    public function testATrashCopyThatIsGoneIsA404(): void
    {
        $refusal = $this->subjects()->resolve($this->copy(9), PlaybackSource::TrashCopy, 'test');

        self::assertInstanceOf(Response::class, $refusal);
        self::assertSame(404, $refusal->getStatusCode());
    }

    public function testATrashCopyOnADriveThatDoesNotAnswerIsA503(): void
    {
        $refusal = $this->subjects(trashCopyPath: Result::fileSystemFailure('silent'))->resolve($this->copy(9), PlaybackSource::TrashCopy, 'test');

        self::assertInstanceOf(Response::class, $refusal);
        self::assertSame(503, $refusal->getStatusCode());
    }

    public function testATrashCopyRouteWithoutAnIdIsA400(): void
    {
        $refusal = $this->subjects()->keyFor($this->copy(0), PlaybackSource::TrashCopy);

        self::assertInstanceOf(Response::class, $refusal);
        self::assertSame(400, $refusal->getStatusCode());
    }

    public function testALibraryRouteKeepsItsKey(): void
    {
        self::assertSame('42', $this->subjects()->keyFor(new Request('GET', '/ui/files', [], [], [], ['mediaFileId' => '42']), PlaybackSource::LibraryFile));
    }

    /**
     * A trashed version keeps no MediaInfo record, and neither does a file no scan has read, so
     * its length is read from the file itself. Without a length the session writes no playlist,
     * and the player waits for one that never comes.
     */
    public function testALibraryFileWithNoMediaInfoRecordHasTheLengthOfTheFileItself(): void
    {
        $library = $this->createTemporaryDirectory('playback-subjects');
        $file = $library . DIRECTORY_SEPARATOR . '01 - Tone.dts';
        file_put_contents($file, 'dts');
        $files = self::createStub(MediaFileRepository::class);
        $files->method('findFileById')->willReturn(FileLookup::found(new MediaFile(
            id: 6,
            mediaItemId: 1,
            libraryId: 1,
            filePath: $file,
            filename: basename($file),
            fileExtension: 'dts',
            fileSize: 3,
            edgeHash: null,
            fileMtime: 0,
            deletedAt: null,
            deletedReason: null,
            createdAt: 'now',
        )));
        $libraries = self::createStub(LibraryRepository::class);
        $libraries->method('listPathStrings')->willReturn(Result::successWithArray([$library]));
        $logger = self::createStub(LoggerInterface::class);
        $locator = new PlayableFileLocator(
            $files,
            new LinkedFileRule($libraries, new ResultHandler($logger)),
            new TrashSourceResolver($logger, TrashLocationsFactory::forConfig(self::createStub(\App\Config\Config::class))),
            $logger,
            ProbeGuardFactory::probesEverything(),
            InMemoryMountPointRecord::noSharesAnywhere(),
            new ResultHandler($logger),
        );
        $mediainfo = self::createStub(MediaInfoRepository::class);
        $mediainfo->method('findRecordByMediaFileId')->willReturn(Result::successWithNullableObject(null, MediaInfoRecord::class));
        $commands = self::createStub(CommandRunner::class);
        $commands->method('run')->willReturn(Result::success());
        $commands->method('output')->willReturn('{"media":{"track":[{"@type":"General","Duration":"30.000"}]}}');
        $parser = new MediaInfoJsonParser($logger, new LanguageUtils(), new MusicTagNormalizer());

        $subject = $this->playbackSubjects($locator, $mediainfo, commands: $commands, parser: $parser)
            ->resolve(new Request('GET', '/ui/files', [], [], [], ['mediaFileId' => '6']), PlaybackSource::LibraryFile, 'test');

        self::assertInstanceOf(HlsSubject::class, $subject);
        self::assertSame('6', $subject->key);
        self::assertSame(30.0, $subject->duration());
    }

    private function staged(int $id, int $index): Request
    {
        return new Request('GET', '/ui/staged', [], [], [], ['id' => (string) $id, 'index' => (string) $index]);
    }

    private function copy(int $id): Request
    {
        return new Request('GET', '/ui/trash-copies', [], [], [], ['id' => (string) $id]);
    }

    /**
     * @param string|false|null $stagedPath
     * @param Result<string>|null $trashCopyPath
     */
    private function subjects(string|false|null $stagedPath = null, ?StagedOutput $stagedRow = null, ?Result $trashCopyPath = null): PlaybackSubjects
    {
        $logger = self::createStub(LoggerInterface::class);
        $libraries = self::createStub(LibraryRepository::class);
        $libraries->method('listPathStrings')->willReturn(Result::successWithArray([]));
        $locator = new PlayableFileLocator(
            self::createStub(MediaFileRepository::class),
            new LinkedFileRule($libraries, new ResultHandler($logger)),
            new TrashSourceResolver($logger, TrashLocationsFactory::forConfig(self::createStub(\App\Config\Config::class))),
            $logger,
            ProbeGuardFactory::probesEverything(),
            InMemoryMountPointRecord::noSharesAnywhere(),
            new ResultHandler($logger),
        );

        return $this->playbackSubjects($locator, self::createStub(MediaInfoRepository::class), $stagedPath, $stagedRow, $trashCopyPath);
    }
}
