<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Core\Files\DiskOps;
use App\Core\Files\SameFileOnDisk;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\Cast;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\CaseSensitiveFolder;
use Tests\Support\Files\FakeSameFileOnDisk;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Two spellings are one file where the disk says so, and where it says nothing. */
final class SameFileOnDiskTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** @return iterable<string, array{string|false|null, string|false|null, bool}> */
    public static function answers(): iterable
    {
        yield 'one file' => ['7:1', '7:1', true];
        yield 'two files' => ['7:1', '7:2', false];
        yield 'the same inode on two devices' => ['7:1', '8:1', false];
        yield 'one is there and the other is not' => ['7:1', false, false];
        yield 'neither is there' => [false, false, true];
        yield 'no answer' => [null, null, true];
        yield 'one answer' => ['7:1', null, true];
        yield 'a filesystem that numbers no files' => ['', '', true];
    }

    #[DataProvider('answers')]
    public function testTheDiskDecides(string|false|null $first, string|false|null $second, bool $isOne): void
    {
        foreach ([HostPlatform::Windows, HostPlatform::MacOs] as $platform) {
            $disk = new FakeSameFileOnDisk($platform, ['/m/Show' => $first, '/m/show' => $second]);

            self::assertSame($isOne, $disk->isOne('/m/Show', '/m/show'));
        }
    }

    /** Equal names, names a fold tells apart, and a host with one spelling ask nothing. */
    public function testOnlyTwoSpellingsOfOneKeyAreAskedAbout(): void
    {
        $windows = new FakeSameFileOnDisk(HostPlatform::Windows, []);
        self::assertTrue($windows->isOne('C:\\m\\Show', 'C:/m/Show/'));
        self::assertFalse($windows->isOne('C:/m/Show', 'C:/m/Shows'));
        self::assertTrue($windows->hasSpellings());

        $linux = new FakeSameFileOnDisk(HostPlatform::Linux, []);
        self::assertFalse($linux->isOne('/m/Show', '/m/show'));
        self::assertFalse($linux->hasSpellings());
        self::assertSame(0, $windows->questions + $linux->questions);
    }

    /** A share that numbers a file afresh for each question cannot tell two files apart. */
    public function testIdentitiesThatDoNotHoldStillAreNoAnswer(): void
    {
        $disk = new class (null, HostPlatform::Windows) extends SameFileOnDisk {
            private int $next = 0;

            protected function identities(string $first, string $second): array
            {
                return ['7:' . ++$this->next, '7:' . ++$this->next];
            }
        };

        self::assertTrue($disk->isOne('C:/m/Show', 'C:/m/show'));
    }

    public function testAFolderHoldsWhatItsNamesCount(): void
    {
        $disk = new FakeSameFileOnDisk(HostPlatform::Windows, ['C:/M/Show' => '7:1', 'C:/m/show' => '7:1', 'C:/M/Two' => '7:2', 'C:/m/two' => '7:3']);

        self::assertTrue($disk->holds('C:/M/Show', 'C:/m/show/a.mkv'));
        self::assertTrue($disk->holds('C:/M/Show', 'C:/m/show'));
        self::assertFalse($disk->holds('C:/M/Two', 'C:/m/two/a.mkv'));
        self::assertFalse($disk->holds('C:/M/Show/a.mkv', 'C:/m/show'));
        self::assertFalse($disk->holds('', 'C:/m/show'));
        self::assertFalse($disk->holds('C:/M/Sho', 'C:/m/show'));
    }

    /** The guard's own questions, over a folder of this host. */
    public function testAFilesIdentityIsItsDeviceAndInode(): void
    {
        $root = $this->createTemporaryDirectory('same-file');
        file_put_contents($root . '/a.txt', 'a');
        file_put_contents($root . '/b.txt', 'b');
        $stat = stat($root . '/a.txt');
        self::assertIsArray($stat);

        self::assertSame($stat['dev'] . ':' . $stat['ino'], DiskOps::answer(DiskOps::IDENTITY, $root . '/a.txt'));
        self::assertNotSame(DiskOps::answer(DiskOps::IDENTITY, $root . '/a.txt'), DiskOps::answer(DiskOps::IDENTITY, $root . '/b.txt'));
        self::assertFalse(DiskOps::answer(DiskOps::IDENTITY, $root . '/none.txt'));
        self::assertContains(DiskOps::IDENTITY, DiskOps::ALL);

        $guard = $this->guardAskingThisDisk(static fn(string $path): string => str_replace('SAME', 'same', $path));
        $disk = new SameFileOnDisk($guard, HostPlatform::Windows);
        self::assertTrue($disk->isOne($root . '/a.txt', str_replace('same-file', 'SAME-file', $root) . '/a.txt'));
        self::assertTrue((new SameFileOnDisk(null, HostPlatform::Windows))->isOne('C:/m/Show', 'C:/m/show'), 'Nothing answers without a guard.');
    }

    /** A folder that tells case apart holds two files under one key, where this host can make one. */
    public function testACaseSensitiveFolderHoldsTwoFiles(): void
    {
        $root = $this->createTemporaryDirectory('same-file-cs');
        if (!CaseSensitiveFolder::make($root)) {
            self::markTestSkipped('This host makes no case-sensitive folder.');
        }
        file_put_contents($root . '/Show.mkv', 'A');
        file_put_contents($root . '/show.mkv', 'b');
        $disk = new SameFileOnDisk($this->guardAskingThisDisk(static fn(string $path): string => $path), HostPlatform::Windows);

        self::assertFalse($disk->isOne($root . '/Show.mkv', $root . '/show.mkv'));
        self::assertFalse($disk->isOne($root . '/Show.mkv', $root . '/SHOW.mkv'), 'A name that is not there is no second spelling.');
        self::assertTrue(SameFileOnDisk::namesAnotherFile($root . '/Show.mkv', $root . '/show.mkv'));
        self::assertFalse(SameFileOnDisk::namesAnotherFile($root . '/SHOW.mkv', $root . '/show.mkv'));
        self::assertFalse(SameFileOnDisk::namesAnotherFile($root . '/show.mkv', $root . '/show.mkv'));
    }

    /** @param \Closure(string): string $named The path each asked path stands for. */
    private function guardAskingThisDisk(\Closure $named): UnreachableRootGuard
    {
        $guard = self::createStub(UnreachableRootGuard::class);
        $guard->method('ask')->willReturnCallback(static function (array $questions) use ($named): array {
            $answers = [];
            foreach ($questions as $index => $question) {
                self::assertIsArray($question);
                $answers[$index] = DiskOps::answer(Cast::toString($question[0] ?? ''), $named(Cast::toString($question[1] ?? '')));
            }

            return $answers;
        });

        return $guard;
    }
}
