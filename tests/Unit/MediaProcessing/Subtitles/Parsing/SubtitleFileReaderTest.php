<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Parsing;

use App\Core\Logging\LoggerInterface;
use App\Core\Utils\PathNormalizer;
use App\MediaProcessing\Subtitles\Parsing\SubtitleFileReader;
use App\MediaProcessing\Subtitles\SubtitleChangeReason;
use App\MediaProcessing\Subtitles\SubtitleCleanerFileData;
use App\MediaProcessing\Subtitles\SubtitleFile;
use App\MediaProcessing\Subtitles\SubtitleTextNormalizer;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\Temp\ReachesLongSharePaths;

final class SubtitleFileReaderTest extends TestCase
{
    use CreatesTemporaryDirectories;
    use ReachesLongSharePaths;

    /** @var LoggerInterface&Stub */
    private LoggerInterface $logger;

    private SubtitleFileReader $reader;

    /** @var string[] */
    private array $tempFiles = [];

    protected function setUp(): void
    {
        $this->logger = self::createStub(LoggerInterface::class);
        $this->reader = new SubtitleFileReader($this->logger, new SubtitleTextNormalizer($this->logger));
    }

    // File not found

    public function testReadFileReturnsFailureForNonexistentFile(): void
    {
        $file = new SubtitleFile('/nonexistent/path.srt', new SubtitleCleanerFileData());

        $result = $this->reader->readFile($file);

        $this->assertTrue($result->isFailure());
        $this->assertTrue($result->isFileNotFoundFailure());
    }

    // Successful read

    public function testReadFileReadsContentsAndSetsOnFile(): void
    {
        $path = $this->createTempFile("1\n00:00:01,000 --> 00:00:02,000\nHello\n");
        $file = new SubtitleFile($path, new SubtitleCleanerFileData());

        $result = $this->reader->readFile($file);

        $this->assertTrue($result->isSuccess());
        $this->assertStringContainsString('Hello', $file->getContents());
    }

    /** A subtitle on a share path past MAX_PATH is read, where it used to be "not found". */
    #[Group('long-share-path')]
    public function testReadFileReadsASubtitleOnALongSharePath(): void
    {
        $local = PathNormalizer::toUnix($this->createTemporaryDirectory('reader-long-share'));
        $relative = self::longFolderName('a') . '/' . self::longFolderName('b');
        $folder = $this->longShareFolder($local, $relative);
        file_put_contents($local . '/' . $relative . '/Movie.en.srt', "1\n00:00:01,000 --> 00:00:02,000\nHello\n");
        $file = new SubtitleFile($folder . '/Movie.en.srt', new SubtitleCleanerFileData());

        $result = $this->reader->readFile($file);

        $this->assertTrue($result->isSuccess(), $result->getMessage());
        $this->assertStringContainsString('Hello', $file->getContents());
    }

    // BOM removal

    public function testReadFileRemovesBom(): void
    {
        // UTF-8 BOM: \xEF\xBB\xBF
        $path = $this->createTempFile("\xEF\xBB\xBF1\n00:00:01,000 --> 00:00:02,000\nHello\n");
        $file = new SubtitleFile($path, new SubtitleCleanerFileData());

        $result = $this->reader->readFile($file);

        $this->assertTrue($result->isSuccess());
        // BOM should be removed; content should start with "1"
        $contents = $file->getContents();
        $this->assertStringStartsWith('1', $contents);
    }

    // Line termination normalization

    public function testReadFileNormalizesWindowsLineEndings(): void
    {
        $path = $this->createTempFile("1\r\n00:00:01,000 --> 00:00:02,000\r\nHello\r\n");
        $file = new SubtitleFile($path, new SubtitleCleanerFileData());

        $result = $this->reader->readFile($file);

        $this->assertTrue($result->isSuccess());
        $this->assertStringNotContainsString("\r\n", $file->getContents());
    }

    public function testReadFileNormalizesMacLineEndings(): void
    {
        $path = $this->createTempFile("1\r00:00:01,000 --> 00:00:02,000\rHello\r");
        $file = new SubtitleFile($path, new SubtitleCleanerFileData());

        $result = $this->reader->readFile($file);

        $this->assertTrue($result->isSuccess());
        $this->assertStringNotContainsString("\r", $file->getContents());
    }

    // Modified flag on conversion

    public function testReadFilePreservesFileWhenAlreadyUtf8(): void
    {
        $path = $this->createTempFile("1\n00:00:01,000 --> 00:00:02,000\nHello\n");
        $file = new SubtitleFile($path, new SubtitleCleanerFileData());

        $result = $this->reader->readFile($file);

        $this->assertTrue($result->isSuccess());
        $this->assertFalse($file->isModified());
    }

    /**
     * The reader records each normalization step by name, not one "the bytes differ"
     * flag. The dry run prints these reasons, and the clean and trim gates read them to
     * decide whether anything worth rewriting the file for happened.
     */
    public function testReadFileRecordsEveryNormalizationReasonOnTheFile(): void
    {
        $path = $this->createTempFile("\xEF\xBB\xBF1\r\n00:00:01,000 --> 00:00:02,000\r\ncaf\xE9\r\n");
        $file = new SubtitleFile($path, new SubtitleCleanerFileData());

        self::assertTrue($this->reader->readFile($file)->isSuccess());

        self::assertSame(
            [
                SubtitleChangeReason::ByteOrderMarkRemoved,
                SubtitleChangeReason::EncodingConverted,
                SubtitleChangeReason::LineEndingsNormalized,
            ],
            $file->getChangeReasons(),
        );
    }

    // Helpers

    private function createTempFile(string $content): string
    {
        $path = $this->createTemporaryFile('sfr', 'sfr.tmp');
        file_put_contents($path, $content);
        $this->tempFiles[] = $path;
        return $path;
    }

    /**
     * Normalizing the bytes marks the FILE modified, because that flag is what decides
     * whether the rewritten subtitle is installed over the original. A CP1252 file read as
     * UTF-8 and never flagged is converted in memory and thrown away.
     */
    public function testAFileWhoseBytesChangedIsMarkedModified(): void
    {
        $path = $this->createTempFile("1\r\n00:00:01,000 --> 00:00:02,000\r\nHello\r\n");
        $file = new SubtitleFile($path, new SubtitleCleanerFileData());

        self::assertTrue($this->reader->readFile($file)->isSuccess());

        self::assertTrue($file->isModified());
        self::assertSame("1\n00:00:01,000 --> 00:00:02,000\nHello\n", $file->getContents());
    }

    /** A file that needed no normalizing leaves the flag alone. */
    public function testAFileThatNeededNoNormalizingIsNotMarkedModified(): void
    {
        $path = $this->createTempFile("1\n00:00:01,000 --> 00:00:02,000\nHello\n");
        $file = new SubtitleFile($path, new SubtitleCleanerFileData());

        self::assertTrue($this->reader->readFile($file)->isSuccess());

        self::assertFalse($file->isModified());
    }

    /** The not-found failure names the path it looked for. */
    public function testTheNotFoundFailureNamesThePath(): void
    {
        $missing = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'wo24-no-such-subtitle.srt';
        $file = new SubtitleFile($missing, new SubtitleCleanerFileData());

        $result = $this->reader->readFile($file);

        self::assertTrue($result->isFileNotFoundFailure());
        self::assertSame('Input file not found: ' . $missing, $result->getMessage());
    }
}
