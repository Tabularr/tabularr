<?php

declare(strict_types=1);

namespace Tests\Unit\Nfo\Reading;

use App\Nfo\Reading\NfoFileReader;
use App\Nfo\Reading\NfoLimits;
use App\Nfo\Reading\NfoReading;
use App\Nfo\Reading\NfoState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Which files are opened, and how much of one is read. */
final class NfoFileReaderTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = $this->createTemporaryDirectory('nfo-file-reader');
        ScriptedFileStream::$mode = 0o100000;
        stream_wrapper_register(ScriptedFileStream::SCHEME, ScriptedFileStream::class);
    }

    protected function tearDown(): void
    {
        stream_wrapper_unregister(ScriptedFileStream::SCHEME);
    }

    public function testAFileIsReadWithItsSizeTimeAndHash(): void
    {
        $path = $this->file('movie.nfo', '<movie><title>A</title></movie>');
        touch($path, 1_700_000_000);

        $reading = $this->read($path);

        self::assertSame('A', $reading->document->blocks[0]->title);
        self::assertSame([31, 1_700_000_000], [$reading->size, $reading->mtime]);
        self::assertSame(hash('xxh128', '<movie><title>A</title></movie>', true), $reading->hash);
    }

    public function testAFilePastTheLimitIsNotRead(): void
    {
        $path = $this->file('movie.nfo', str_repeat(' ', NfoLimits::FILE_BYTES + 1));

        $reading = $this->read($path);

        self::assertSame([NfoState::TooLarge, null, NfoLimits::FILE_BYTES + 1], [$reading->document->state, $reading->hash, $reading->size]);
    }

    public function testAFileAtTheLimitIsRead(): void
    {
        $path = $this->file('movie.nfo', '<movie>' . str_repeat(' ', NfoLimits::FILE_BYTES - 15) . '</movie>');

        self::assertSame(NfoState::Read, $this->read($path)->document->state);
    }

    public function testAnEmptyFileIsUnreadable(): void
    {
        self::assertSame(NfoState::Unreadable, $this->read($this->file('movie.nfo', ''))->document->state);
    }

    public function testAFileThatIsNotThereIsAFailure(): void
    {
        $result = new NfoFileReader()->read($this->directory . '/movie.nfo');

        self::assertTrue($result->isFailure());
    }

    public function testAFolderIsAFailure(): void
    {
        mkdir($this->directory . '/movie.nfo');

        $result = new NfoFileReader()->read($this->directory . '/movie.nfo');

        self::assertTrue($result->isFailure());
    }

    /** @return iterable<string, array{0: string}> */
    public static function namesThatAreNoFullPath(): iterable
    {
        yield 'nothing' => [''];
        yield 'a name' => ['movie.nfo'];
        yield 'an address' => ['data:text/plain,<movie/>'];
        yield 'a stream' => ['php://memory'];
        yield 'a null byte' => [__DIR__ . "/movie.nfo\0.mkv"];
    }

    #[DataProvider('namesThatAreNoFullPath')]
    public function testANameThatIsNoFullPathIsAFailure(string $path): void
    {
        self::assertTrue(new NfoFileReader()->read($path)->isFailure());
    }

    /** @return iterable<string, array{0: list<array{size: int, mtime: int}>, 1: string}> */
    public static function filesThatMove(): iterable
    {
        yield 'shorter than it said' => [[['size' => 20, 'mtime' => 5], ['size' => 20, 'mtime' => 5]], '<movie/>'];
        yield 'longer than it said' => [[['size' => 8, 'mtime' => 5], ['size' => 8, 'mtime' => 5]], '<movie/> and more'];
        yield 'grown since' => [[['size' => 8, 'mtime' => 5], ['size' => 9, 'mtime' => 5]], '<movie/>'];
        yield 'written since' => [[['size' => 8, 'mtime' => 5], ['size' => 8, 'mtime' => 6]], '<movie/>'];
    }

    /** @param list<array{size: int, mtime: int}> $stats */
    #[DataProvider('filesThatMove')]
    public function testAFileThatChangesWhileItIsReadIsAFailure(array $stats, string $bytes): void
    {
        $result = self::readerOf($bytes, $stats)->read('/media/movie.nfo');

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('changed while it was read', $result->getMessage());
    }

    public function testAFileThatStaysIsRead(): void
    {
        $stat = ['size' => 8, 'mtime' => 5];

        self::assertTrue(self::readerOf('<movie/>', [$stat, $stat])->read('/media/movie.nfo')->isSuccess());
    }

    public function testNoMoreThanTheLimitIsReadOfAFileThatNeverEnds(): void
    {
        $stat = ['size' => 8, 'mtime' => 5];
        $reader = self::readerOf(str_repeat(' ', 3 * NfoLimits::FILE_BYTES), [$stat, $stat]);

        self::assertTrue($reader->read('/media/movie.nfo')->isFailure());
        self::assertLessThanOrEqual(NfoLimits::FILE_BYTES + 2 * 65_536, ScriptedFileStream::$bytesRead);
    }

    /** @return iterable<string, array{0: array<string, int>}> */
    public static function entriesThatAreAnotherFile(): iterable
    {
        yield 'another file' => [['mode' => 0o100000, 'dev' => 0, 'ino' => 7]];
        yield 'another disk' => [['mode' => 0o100000, 'dev' => 7, 'ino' => 0]];
        yield 'a folder' => [['mode' => 0o040000, 'dev' => 0, 'ino' => 0]];
        yield 'a link nothing asks about' => [['mode' => 0o120000, 'dev' => 0, 'ino' => 0]];
    }

    /**
     * The entry of the path is read before the open, so a file put in its place between is refused.
     *
     * @param array<string, int> $named
     */
    #[DataProvider('entriesThatAreAnotherFile')]
    public function testAHandleThatIsNotTheFileThePathNamedIsRefused(array $named): void
    {
        $stat = ['size' => 8, 'mtime' => 5];

        $result = self::readerOf('<movie/>', [$stat, $stat], $named)->read('/media/movie.nfo');

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('replaced while it was opened', $result->getMessage());
        self::assertSame(0, ScriptedFileStream::$bytesRead);
    }

    /** A file of `/proc` says it is empty and holds text, and reading one may take it from its readers. */
    public function testAFileThatSaysItIsEmptyIsNotRead(): void
    {
        $stat = ['size' => 0, 'mtime' => 5];

        $result = self::readerOf('<movie/>', [$stat, $stat])->read('/proc/kmsg');

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(NfoState::Unreadable, $result->getValue()->document->state);
        self::assertSame(0, ScriptedFileStream::$bytesRead);
    }

    public function testWhatIsNoRegularFileIsRefusedOnEveryPlatform(): void
    {
        ScriptedFileStream::$mode = 0o020000;
        $stat = ['size' => 8, 'mtime' => 5];

        $result = self::readerOf('<movie/>', [$stat, $stat])->read('/dev/zero');

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('Not a regular file', $result->getMessage());
        self::assertSame(0, ScriptedFileStream::$bytesRead);
    }

    public function testTheOpenDoesNotWait(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 4) . '/src/Nfo/Reading/NfoFileReader.php');

        self::assertStringContainsString("'rbn'", $source);
    }

    public function testADeviceOfWindowsIsRefused(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('Only Windows has a device of this name in every folder.');
        }

        self::assertTrue(new NfoFileReader()->read($this->directory . '/NUL.nfo')->isFailure());
    }

    public function testANamedPipeIsRefusedAndNotWaitedFor(): void
    {
        if (!function_exists('posix_mkfifo')) {
            self::markTestSkipped('Windows has no named pipe in a folder.');
        }
        $path = $this->directory . '/movie.nfo';
        self::assertTrue(posix_mkfifo($path, 0o600));

        $result = new NfoFileReader()->read($path);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('Not a regular file', $result->getMessage());
    }

    public function testADeviceBehindALinkIsRefused(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('Windows has no device in a folder.');
        }
        $path = $this->directory . '/movie.nfo';
        self::assertTrue(symlink('/dev/zero', $path));

        $result = new NfoFileReader()->read($path);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('Not a regular file', $result->getMessage());
    }

    /** A Windows client of a Samba share whose server changed the file hands out the old bytes while the path names the new size. */
    public function testBytesOfAnotherSizeThanThePathNamesAfterTheReadAreNoReading(): void
    {
        $path = $this->file('movie.nfo', '<movie><title>Old</title></movie>');
        $reader = new class extends NfoFileReader {
            private int $asked = 0;

            #[\Override]
            protected function named(string $path)
            {
                $entry = parent::named($path);
                if (is_array($entry) && ++$this->asked > 1) {
                    $entry['size'] = $entry[7] = 12;
                }

                return $entry;
            }
        };

        $result = $reader->read($path);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('changed while it was read', $result->getMessage());
    }

    /**
     * A reader of one scripted file, whose first stat and later stats are these.
     *
     * @param list<array{size: int, mtime: int}> $stats
     * @param array<string, int> $named the path's own entry
     */
    private static function readerOf(string $bytes, array $stats, array $named = ['mode' => 0o100000, 'dev' => 0, 'ino' => 0]): NfoFileReader
    {
        ScriptedFileStream::$bytes = $bytes;
        ScriptedFileStream::$stats = $stats;
        ScriptedFileStream::$bytesRead = 0;
        $named += ['size' => $stats[0]['size'] ?? strlen($bytes)];

        return new class ($named) extends NfoFileReader {
            /** @param array<string, int> $named */
            public function __construct(private readonly array $named) {}

            #[\Override]
            protected function named(string $path): array
            {
                return $this->named;
            }

            #[\Override]
            protected function open(string $path)
            {
                return fopen(ScriptedFileStream::SCHEME . '://file', 'rb');
            }
        };
    }

    private function file(string $name, string $bytes): string
    {
        $path = $this->directory . '/' . $name;
        self::assertSame(strlen($bytes), file_put_contents($path, $bytes));

        return $path;
    }

    private function read(string $path): NfoReading
    {
        $result = new NfoFileReader()->read($path);
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return $result->getValue();
    }
}
