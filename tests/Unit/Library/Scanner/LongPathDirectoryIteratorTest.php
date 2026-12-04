<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner;

use App\Core\Process\WindowsLongPath;
use App\Core\Utils\PathNormalizer;
use App\Library\Scanner\LongPathDirectoryIterator;
use FilesystemIterator;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesDirectoryLinks;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class LongPathDirectoryIteratorTest extends TestCase
{
    use CreatesDirectoryLinks;
    use CreatesTemporaryDirectories;

    private const int FLAGS = FilesystemIterator::SKIP_DOTS | FilesystemIterator::UNIX_PATHS;

    private string $tempRoot;

    protected function setUp(): void
    {
        $this->tempRoot = PathNormalizer::toUnix($this->createTemporaryDirectory('longpathwalk'));
    }

    /** A local folder and its children are opened as given, on every platform. */
    public function testALocalFolderIsWalkedAsGiven(): void
    {
        mkdir($this->tempRoot . '/Show/Season 01', 0777, true);

        $walk = LongPathDirectoryIterator::open($this->tempRoot, self::FLAGS);
        $walk->rewind();

        self::assertSame($this->tempRoot, $walk->getPath());
        self::assertSame($this->tempRoot . '/Show', $walk->getPathname());
        self::assertSame($this->tempRoot . '/Show', $walk->getChildren()->getPath());
    }

    /** A folder that opens in neither spelling throws, so the walk reports it as unreadable. */
    public function testAFolderThatDoesNotOpenThrows(): void
    {
        $this->expectException(\UnexpectedValueException::class);

        LongPathDirectoryIterator::open($this->tempRoot . '/missing', self::FLAGS);
    }

    /**
     * A share's root opens in no device spelling, so it is opened as given, and its folders
     * open in the device spelling, which carries the walk past MAX_PATH. The administrative
     * share stands in for a NAS.
     */
    public function testAShareFolderOpensInTheDeviceSpellingBelowTheRoot(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('The device spelling is Windows behavior.');
        }
        $share = '//localhost/' . strtoupper($this->tempRoot[0]) . '$';
        $folder = $share . substr($this->tempRoot, 2);
        if (!is_dir($folder)) {
            self::markTestSkipped('This account cannot open the administrative share that stands in for a NAS.');
        }
        mkdir($this->tempRoot . '/Show', 0777, true);

        $root = LongPathDirectoryIterator::open($share, self::FLAGS);
        $walk = LongPathDirectoryIterator::open($folder, self::FLAGS);
        $walk->rewind();

        self::assertSame($share, $root->getPath());
        self::assertSame(WindowsLongPath::forPhp($folder, true, 0), $walk->getPath());
        self::assertSame(WindowsLongPath::forPhp($folder . '/Show', true, 0), $walk->getChildren()->getPath());
    }

    /**
     * A folder opened as given, as a share's root is, hands back its entries in the device
     * spelling, so a folder whose path passes MAX_PATH there is still a folder. On the Windows
     * 11 guest such a folder under a library at a share's root was indexed as a 0-byte file.
     */
    #[Group('long-share-path')]
    public function testAnEntryOfAFolderOpenedAsGivenComesBackInTheDeviceSpelling(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('The device spelling is Windows behavior.');
        }
        $folder = '//localhost/' . strtoupper($this->tempRoot[0]) . '$' . substr($this->tempRoot, 2);
        $long = str_repeat('l', 250);
        mkdir($this->tempRoot . '/' . $long . '/Season 01', 0777, true);
        if (!is_dir($folder) || !is_dir(WindowsLongPath::forPhp($folder . '/' . $long . '/Season 01'))) {
            self::markTestSkipped('This account cannot open the administrative share, or this PHP build opens no long device spelling.');
        }

        $walk = new LongPathDirectoryIterator($folder, self::FLAGS);
        $walk->rewind();
        $entry = $walk->current();

        self::assertInstanceOf(\SplFileInfo::class, $entry);
        self::assertSame(WindowsLongPath::forPhp($folder . '/' . $long, true, 0), $entry->getPathname());
        self::assertTrue($entry->isDir());
        self::assertSame($folder . '/' . $long, WindowsLongPath::fromPhp($entry->getPathname()));
    }

    /**
     * A linked folder has children, so the walk can enter it, and a file, a plain folder and a
     * symbolic link whose target is gone answer as before. A junction keeps its answer after an
     * `lstat()`, which leaves `is_dir()` answering false for it.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('directoryLinkKinds')]
    public function testALinkedFolderHasChildren(string $kind): void
    {
        mkdir($this->tempRoot . '/target/Season 01', 0777, true);
        mkdir($this->tempRoot . '/library/Plain', 0777, true);
        mkdir($this->tempRoot . '/gone');
        file_put_contents($this->tempRoot . '/library/file.mkv', 'x');
        $link = $this->tempRoot . '/library/Linked';
        $dangling = $this->tempRoot . '/library/Dangling';
        $this->createDirectoryLink($kind, $this->tempRoot . '/target', $link);
        $this->createDirectoryLink('symlink', $this->tempRoot . '/gone', $dangling);
        rmdir($this->tempRoot . '/gone');

        self::assertNotFalse(@lstat($link));
        $answers = [];
        $walk = LongPathDirectoryIterator::open($this->tempRoot . '/library', self::FLAGS);
        foreach ($walk as $entry) {
            self::assertInstanceOf(\SplFileInfo::class, $entry);
            $answers[$entry->getFilename()] = [$walk->hasChildren(), LongPathDirectoryIterator::isLinkedFolder($entry->getPathname())];
        }
        ksort($answers);

        self::assertSame([
            'Dangling' => [false, false],
            'Linked'   => [true, true],
            'Plain'    => [true, false],
            'file.mkv' => [false, false],
        ], $answers);
        self::assertSame($kind === 'junction', LongPathDirectoryIterator::isJunction($link));
    }
}
