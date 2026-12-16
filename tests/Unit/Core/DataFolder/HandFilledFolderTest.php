<?php

declare(strict_types=1);

namespace Tests\Unit\Core\DataFolder;

use App\Core\DataFolder\HandFilledFolder;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\DeniesReads;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** The rules of a folder the user fills by hand: what it lists, resolves, reads and refuses. */
final class HandFilledFolderTest extends TestCase
{
    use CreatesTemporaryDirectories;
    use DeniesReads;
    use \Tests\Support\AssertsResults;

    private string $root;
    private string $directory;

    protected function setUp(): void
    {
        $this->root = $this->createTemporaryDirectory('hand-filled');
        $this->directory = $this->root . '/scripts';
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        $this->liftReadDenials();
    }

    /**
     * Asserts the result is a refusal and answers its message.
     *
     * @param Result<mixed> $result
     */
    private static function refusalOf(Result $result): string
    {
        self::assertTrue($result->isFailure(), 'Expected a refusal, got: ' . $result->getMessage());

        return $result->getMessage();
    }

    public function testItListsTheRegularFilesAtTheTopLevelInByteOrder(): void
    {
        file_put_contents($this->directory . '/b.php', 'b');
        file_put_contents($this->directory . '/A.php', 'a');
        file_put_contents($this->directory . '/notes.txt', 'n');
        mkdir($this->directory . '/sub');
        file_put_contents($this->directory . '/sub/deep.php', 'd');

        self::assertSame(['A.php', 'b.php', 'notes.txt'], (new HandFilledFolder($this->directory))->names());
    }

    public function testAMissingFolderListsNothingAndResolvesNothing(): void
    {
        $folder = new HandFilledFolder($this->root . '/absent');

        self::assertSame([], $folder->names());
        self::assertStringContainsString('does not exist', self::refusalOf($folder->resolve('a.php')));
    }

    public function testItResolvesReadsAndFingerprintsAFile(): void
    {
        file_put_contents($this->directory . '/Task.php', '<?php // task');
        $folder = new HandFilledFolder($this->directory);

        $path = self::assertSucceeded($folder->resolve('Task.php'));
        self::assertTrue(PathNormalizer::equalsOnDisk($this->directory . '/Task.php', $path));
        $file = self::assertSucceeded($folder->read('Task.php'));
        self::assertSame('<?php // task', $file->contents);
        self::assertSame(hash('sha256', '<?php // task'), $file->sha256);
        self::assertSame($file->sha256, self::assertSucceeded($folder->fingerprint('Task.php')));
        self::assertSame(PathNormalizer::normalize($this->directory), $folder->path());
    }

    /** @return iterable<string, array{string}> */
    public static function windowsRights(): iterable
    {
        yield 'the contents alone' => ['RD'];
        yield 'what the Security tab denies as Read' => ['RD,RA,REA,RC'];
        yield 'what icacls denies as read' => ['R'];
        yield 'every right' => ['F'];
    }

    /**
     * A file the app may not read is listed whatever the denial covers, and every read of it
     * says so. Windows names the real path of the first two and refuses the open of the others.
     */
    #[DataProvider('windowsRights')]
    public function testAFileTheAppMayNotReadIsListedAndItsReadSaysSo(string $windowsRights): void
    {
        file_put_contents($this->directory . '/Denied.php', 'denied');
        file_put_contents($this->directory . '/Task.php', 'task');
        $this->denyRead($this->directory . '/Denied.php', $windowsRights);
        $folder = new HandFilledFolder($this->directory);

        self::assertSame(['Denied.php', 'Task.php'], $folder->names());
        $why = 'Could not read Denied.php in ' . PathNormalizer::forDisplay($folder->path()) . '.';
        self::assertSame([$why, $why], [self::refusalOf($folder->read('Denied.php')), self::refusalOf($folder->fingerprint('Denied.php'))]);

        $this->liftReadDenials();

        self::assertSame(hash('sha256', 'denied'), self::assertSucceeded($folder->fingerprint('Denied.php')));
    }

    /** @return iterable<string, array{string}> */
    public static function namesThatAreNotFileNames(): iterable
    {
        yield 'empty' => [''];
        yield 'the folder itself' => ['.'];
        yield 'the parent' => ['..'];
        yield 'a path below' => ['sub/deep.php'];
        yield 'a Windows path below' => ['sub\\deep.php'];
        yield 'a climb out' => ['../config.json'];
        yield 'a stream or a drive' => ['Task.php:stream'];
        yield 'a NUL byte' => ["Task.php\0.txt"];
    }

    #[DataProvider('namesThatAreNotFileNames')]
    public function testANameHoldingAPathIsRefused(string $name): void
    {
        file_put_contents($this->root . '/config.json', '{}');

        $refused = self::refusalOf((new HandFilledFolder($this->directory))->resolve($name));

        self::assertStringContainsString('is not the name of a file in', $refused);
    }

    public function testASubfolderIsRefused(): void
    {
        mkdir($this->directory . '/sub');

        $refused = self::refusalOf((new HandFilledFolder($this->directory))->resolve('sub'));

        self::assertStringContainsString('sub is a folder', $refused);
    }

    public function testAMissingFileIsNotFound(): void
    {
        $refused = self::refusalOf((new HandFilledFolder($this->directory))->resolve('Absent.php'));

        self::assertStringContainsString('No file named Absent.php', $refused);
    }

    public function testALinkToAFileOutsideTheFolderIsRefusedAndNotListed(): void
    {
        file_put_contents($this->root . '/outside.php', 'outside');
        if (!@symlink($this->root . '/outside.php', $this->directory . '/Linked.php')) {
            self::markTestSkipped('This account cannot create a symbolic link here.');
        }
        $folder = new HandFilledFolder($this->directory);

        self::assertStringContainsString('a link to a file outside', self::refusalOf($folder->resolve('Linked.php')));
        self::assertSame([], $folder->names());
        self::refusalOf($folder->fingerprint('Linked.php'));
        self::refusalOf($folder->read('Linked.php'));
    }

    public function testALinkToAFileInsideTheFolderResolvesToThatFile(): void
    {
        file_put_contents($this->directory . '/Real.php', 'real');
        if (!@symlink($this->directory . '/Real.php', $this->directory . '/Alias.php')) {
            self::markTestSkipped('This account cannot create a symbolic link here.');
        }

        $path = self::assertSucceeded((new HandFilledFolder($this->directory))->resolve('Alias.php'));

        self::assertTrue(PathNormalizer::equalsOnDisk($this->directory . '/Real.php', $path));
    }

    public function testABrokenLinkIsRefused(): void
    {
        // Windows links a file only to a target that exists, so the target goes after the link.
        file_put_contents($this->directory . '/Gone.php', 'gone');
        if (!@symlink($this->directory . '/Gone.php', $this->directory . '/Broken.php')) {
            self::markTestSkipped('This account cannot create a symbolic link here.');
        }
        unlink($this->directory . '/Gone.php');

        $refused = self::refusalOf((new HandFilledFolder($this->directory))->resolve('Broken.php'));

        self::assertStringContainsString('a link to a file that does not exist', $refused);
    }
}
