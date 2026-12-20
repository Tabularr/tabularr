<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Config\Config;
use App\Core\Files\OutputTempPathProvider;
use App\Core\Files\TempDirectoryNames;
use App\Core\Files\TransferOptions;
use App\Core\Files\UploadStaging;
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
 * place starts with a dot, which Plex leaves out of every scan, or ends with something that is no
 * media, subtitle, picture, or NFO file. docs/MEDIA_SERVERS.md "What each app reads in a hidden
 * folder" holds what was measured.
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
        'Core/Files/FileTransfer.php' => 'the eight hex characters a staged copy ends with',
        'Core/Files/OutputTempPathProvider.php' => 'a waiting name',
        'Core/Files/UploadStaging.php' => 'the ending .upload',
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

    /** The copy that a move to another disk writes is unread from its first byte to its last. */
    #[DataProvider('sources')]
    public function testTheCopyAMoveToAnotherDiskWritesIsUnread(string $name): void
    {
        $root = $this->createTemporaryDirectory('waiting');
        mkdir($root . '/new');
        file_put_contents($root . '/' . $name, str_repeat('x', 4096));
        $written = [];
        $transfer = FileTransferFactory::crossDeviceWritingWith(static function ($handle, string $chunk) use ($root, &$written): int|false {
            $written = [...$written, ...array_diff((array) scandir($root . '/new/.tmp'), ['.', '..'])];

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
        $waiting = (array) glob($folder . '/.*' . TempDirectoryNames::TRADING_NAMES_SUFFIX . '/{,.}[!.]*', GLOB_BRACE);
        self::assertNotSame([], $waiting);
        foreach ($waiting as $path) {
            self::assertUnread((string) $path);
        }
    }

    public function testAnUploadAndAMoveThatFinishesAreUnread(): void
    {
        self::assertUnread(UploadStaging::pathFor('/media/Movies/Movie (2020)', '0123456789abcdef', 0));
        self::assertUnread(TempDirectoryNames::moveFinishingName('Movie.mkv'));
    }

    private static function assertUnread(string $path): void
    {
        $name = basename($path);
        $groups = ExtensionGroupDefaults::BUILT_IN_GROUPS;
        $read = [...$groups['video'], ...$groups['audio'], ...$groups['subtitle'], ...$groups['image'], 'nfo'];
        self::assertTrue(
            str_starts_with($name, '.') || !in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), $read, true),
            'A media server lists a file named "' . $name . '" while it waits.',
        );
        self::assertStringStartsNotWith('._', $name, 'Samba refuses this name where its support for Macs is on.');
    }
}
