<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Config\Config;
use App\Core\Files\FileExtension;
use App\Core\Files\FittedFileName;
use App\Core\Files\OutputTempPathProvider;
use App\Core\Files\TempDirectoryNames;
use App\Core\Files\TransferOptions;
use App\Core\Files\UploadStaging;
use App\Core\Files\WaitingFolders;
use App\Core\Utils\ResultHandler;
use App\Library\Extensions\ExtensionGroupDefaults;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakeTempFileRegistry;
use Tests\Support\Files\FixedDirectoryWriteAccess;
use Tests\Support\Files\FixedHeldOutputTemps;
use Tests\Support\FileTransferFactory;
use Tests\Support\Library\OwedNameTradesFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * No media server lists a file that Tabularr has not put in its place yet.
 *
 * A hidden folder does not hold that promise alone, because Plex reads the files of a hidden folder
 * when a library scan names the folder itself. So every name Tabularr gives a file before it is in
 * place starts with a dot and ends in {@see TempDirectoryNames::WAITING_ENDING}, after the file's own
 * extension, which no media server, media manager, or player reads. docs/MEDIA_SERVERS.md "What each
 * app reads in a hidden folder" holds what was measured.
 */
final class WaitingNamesAreUnreadTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /**
     * Every class that names a file in a hidden folder of a library, with how the name stays unread.
     * A new one gives its files a {@see TempDirectoryNames::waitingName()} and is added here.
     */
    private const array MAKERS = [
        'Core/Files/DeviceIdentity.php' => 'a probe that has no extension',
        'Core/Files/FileTransfer.php' => 'a waiting name',
        'Core/Files/OutputTempPathProvider.php' => 'a waiting name',
        'Core/Files/UploadStaging.php' => 'a waiting name',
        'Library/Artwork/ArtworkExporter.php' => 'a waiting name',
        'Library/Rename/NameTrades.php' => 'a waiting name',
        'Tasks/User/Subtitles/UploadSubtitles.php' => 'a waiting name',
    ];

    public function testEveryClassThatNamesAFileInAHiddenFolderIsKnown(): void
    {
        $root = dirname(__DIR__, 4) . '/src/';
        $found = [];
        /** @var \SplFileInfo $file */
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            $name = str_replace('\\', '/', substr($file->getPathname(), strlen($root)));
            if ($file->getExtension() !== 'php' || $name === 'Core/Files/TempDirectoryNames.php') {
                continue;
            }
            if (preg_match('/outputTempDirectoryFor\(|tradingNamesFolder\(|TempDirectoryNames::OUTPUT \. /', (string) file_get_contents($file->getPathname())) === 1) {
                $found[] = $name;
            }
        }
        sort($found);

        self::assertSame(array_keys(self::MAKERS), $found);
    }

    /** @return iterable<string, array{string}> */
    public static function sources(): iterable
    {
        foreach (['Movie.mkv', '_Movie.mkv', '01 - Song.flac', 'Movie.en.srt', 'Movie.nfo', 'poster.jpg'] as $name) {
            yield $name => [$name];
        }
    }

    #[DataProvider('sources')]
    public function testEveryNameOfAnOutputIsUnread(string $name): void
    {
        $source = $this->createTemporaryDirectory('waiting') . '/' . $name;
        file_put_contents($source, 'x');
        $config = self::createStub(Config::class);
        $config->method('fileSettingString')->willReturn('beside');
        $provider = new OutputTempPathProvider(
            $config,
            new FakeTempFileRegistry([]),
            new ResultHandler(FileTransferFactory::silentLogger()),
            FileTransferFactory::silentLogger(),
            FixedDirectoryWriteAccess::allWritable(),
            FileTransferFactory::sameDevice(),
            new FixedHeldOutputTemps([]),
        );

        $issued = $provider->forSource($source)->getValue();
        $names = [
            $issued,
            $provider->forSource($source, 'mp4')->getValue(),
            $provider->forSources([$source], 'mkv')->getValue(),
            $provider->forDestination($source, $source)->getValue(),
            $provider->heldPathFor($issued, $source),
        ];

        foreach ($names as $path) {
            self::assertUnread($path);
        }
    }

    /**
     * Names a person may give a file, among them one of 255 bytes in UTF-8 that mixes Arabic,
     * Japanese, and emoji, whose characters take two, three, and four bytes.
     *
     * @return iterable<string, array{string}>
     */
    public static function namesOfEveryKind(): iterable
    {
        $mixed = '';
        foreach (['مسلسل ', 'ドラマ ', '🎬🍿 '] as $index => $part) {
            $mixed .= str_repeat($part, [10, 6, 4][$index]);
        }
        yield 'a name that starts with a dot' => ['.Hidden Show - S01E01.mkv'];
        yield 'a name of several dots' => ['Show.2020.S01E01.1080p.WEB-DL.mkv'];
        yield 'a name with no extension' => ['Show - S01E01'];
        yield 'an extension in capitals' => ['Show - S01E01.MKV'];
        yield 'a name that starts with an underscore' => ['_Show - S01E01.mkv'];
        yield 'a name that starts with a dot and an underscore' => ['._Show - S01E01.mkv'];
        yield 'a name of 255 bytes in three alphabets' => [mb_strcut($mixed . str_repeat('x', 255), 0, 251, 'UTF-8') . '.mkv'];
        yield 'a name of 255 bytes with a long extension' => [str_repeat('é', 120) . '-Show.webm'];
    }

    /**
     * Every name a task's output gets waits under a name no server lists, fits one file name with room
     * for what a tool adds, keeps the source's extension as it is spelled, and is known as an output
     * of the file it is made from, which the sweeps of leftover outputs read.
     */
    #[DataProvider('namesOfEveryKind')]
    public function testAnOutputOfAFileOfAnyNameWaitsUnreadAndIsKnownAsItsOutput(string $name): void
    {
        $folder = $this->createTemporaryDirectory('waiting');
        $source = $folder . '/' . $name;
        file_put_contents($source, 'x');
        $config = self::createStub(Config::class);
        $config->method('fileSettingString')->willReturn('beside');
        $provider = new OutputTempPathProvider(
            $config,
            new FakeTempFileRegistry([]),
            new ResultHandler(FileTransferFactory::silentLogger()),
            FileTransferFactory::silentLogger(),
            FixedDirectoryWriteAccess::allWritable(),
            FileTransferFactory::sameDevice(),
            new FixedHeldOutputTemps([]),
        );
        $names = [$name, 'Another Show - S01E01.mkv', ...array_filter([pathinfo($name, PATHINFO_FILENAME) . 'x.mkv'], static fn(string $other): bool => strlen($other) <= 255)];

        $first = basename($provider->forSource($source)->getValue());
        $second = basename($provider->forSource($source)->getValue());

        self::assertNotSame($first, $second, 'Two outputs of one file at once need two names.');
        foreach ([$first, $second] as $waiting) {
            self::assertUnread($waiting);
            self::assertTrue(mb_check_encoding($waiting, 'UTF-8'), 'The name was cut inside a character.');
            self::assertLessThanOrEqual(FittedFileName::MAX_LENGTH - TempDirectoryNames::SPARE_BYTES, strlen($waiting));
            $extension = pathinfo($name, PATHINFO_EXTENSION);
            self::assertMatchesRegularExpression('/\.[0-9a-f]{8}' . ($extension === '' ? '' : '\.' . preg_quote($extension, '/')) . '\.tabularr-part$/D', $waiting);
            if ($extension !== '') {
                self::assertSame($extension, FileExtension::of($waiting));
            }
            self::assertSame([$name], TempDirectoryNames::sourcesOfAppOutput($waiting, $names));
        }
    }

    /** The copy that a move to another disk writes is unread from its first byte to its last. */
    #[DataProvider('sources')]
    public function testTheCopyAMoveToAnotherDiskWritesIsUnread(string $name): void
    {
        $root = $this->createTemporaryDirectory('waiting');
        mkdir($root . '/new');
        file_put_contents($root . '/' . $name, str_repeat('x', 4096));
        $written = [];
        $transfer = FileTransferFactory::crossDeviceWritingWith(static function ($handle, string $chunk) use ($root, &$written): int|false {
            $written = [...$written, ...array_diff((array) scandir($root . '/new/.tmp'), ['.', '..', WaitingFolders::IGNORE_FILE])];

            return fwrite($handle, $chunk);
        });

        self::assertTrue($transfer->move($root . '/' . $name, $root . '/new/' . $name, TransferOptions::labeled('test'))->isSuccess());

        self::assertNotSame([], $written);
        foreach ($written as $staged) {
            self::assertUnread((string) $staged);
        }
    }

    public function testEveryFileThatWaitsWhileFilesTradeNamesIsUnread(): void
    {
        $folder = $this->createTemporaryDirectory('waiting') . '/Season 01';
        mkdir($folder);
        $videos = [];
        foreach (['E01', '_E02', str_repeat('n', 251)] as $stem) {
            file_put_contents($folder . '/' . $stem . '.mkv', 'video');
            file_put_contents($folder . '/' . substr($stem, 0, 248) . '.en.srt', 'subtitle');
            file_put_contents($folder . '/' . $stem . '.nfo', 'nfo');
            $videos[] = $folder . '/' . $stem . '.mkv';
        }
        $owed = new OwedNameTradesFactory();

        $held = $owed->trades()->hold($videos);

        self::assertTrue($held->isSuccess(), $held->getMessage());
        $waiting = array_filter(
            (array) glob($folder . '/.*' . TempDirectoryNames::TRADING_NAMES_SUFFIX . '/{,.}[!.]*', GLOB_BRACE),
            static fn(mixed $path): bool => basename((string) $path) !== WaitingFolders::IGNORE_FILE,
        );
        self::assertNotSame([], $waiting);
        foreach ($waiting as $path) {
            self::assertUnread((string) $path);
        }
    }

    public function testAnUploadIsUnread(): void
    {
        self::assertUnread(UploadStaging::pathFor('/media/Movies/Movie (2020)', '0123456789abcdef', 0));
    }

    /** The source a move sets aside is a person's whole file leaving its place, under an ending nothing reads. */
    public function testTheSourceAMoveSetsAsideHasAnEndingNoServerReads(): void
    {
        $name = TempDirectoryNames::moveFinishingName('Movie.mkv');

        self::assertNotContains(strtolower(pathinfo($name, PATHINFO_EXTENSION)), self::readExtensions());
    }

    /**
     * Each file a tool writes beside a waiting output, such as a part, a list, a chapter file, a
     * picture, or a track, waits under the output's name with the ending last.
     */
    public function testWhatAToolWritesBesideAWaitingOutputIsUnread(): void
    {
        $output = '/media/Movies/Movie (2020)/.tmp/' . TempDirectoryNames::waitingName('Movie (2020)', '.a1b2c3d4.mkv');

        foreach (['_000.mkv', '_segments.csv', '.chapters.xml', '.cover0.jpg', '.track3.mkv'] as $addition) {
            $beside = TempDirectoryNames::besideWaiting($output, $addition);
            self::assertUnread($beside);
            self::assertSame(strtolower(pathinfo($addition, PATHINFO_EXTENSION)), FileExtension::of($beside));
        }
    }

    private static function assertUnread(string $path): void
    {
        $name = basename($path);
        self::assertStringStartsWith('.', $name, 'A file named "' . $name . '" shows in a file browser while it waits.');
        self::assertStringEndsWith(TempDirectoryNames::WAITING_ENDING, $name, 'A media server or a player reads a file named "' . $name . '" while it waits.');
        self::assertNotContains(strtolower(pathinfo($name, PATHINFO_EXTENSION)), self::readExtensions());
        self::assertStringStartsNotWith('._', $name, 'Samba refuses this name where its support for Macs is on.');
    }

    /** @return list<string> The extensions of every file a media server, a media manager, or a player reads. */
    private static function readExtensions(): array
    {
        $groups = ExtensionGroupDefaults::BUILT_IN_GROUPS;

        return [...$groups['video'], ...$groups['audio'], ...$groups['subtitle'], ...$groups['image'], 'nfo'];
    }
}
