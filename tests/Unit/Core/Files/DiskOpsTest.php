<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Core\Files\DiskOps;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** The count a folder check asks a child for: every file, for as long as it may take and no longer. */
final class DiskOpsTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testACountNamesEveryFileBeneathTheFolder(): void
    {
        $root = $this->createTemporaryDirectory('disk-ops');
        mkdir($root . '/a/b', recursive: true);
        mkdir($root . '/empty');
        foreach (['/three.txt', '/a/two.txt', '/a/b/one.txt'] as $file) {
            file_put_contents($root . $file, '');
        }

        self::assertSame(['files' => 3, 'complete' => true], DiskOps::answer(DiskOps::COUNT, $root, 60_000));
        self::assertSame(['files' => 3, 'complete' => true], DiskOps::answer(DiskOps::COUNT, $root . DIRECTORY_SEPARATOR, 60_000));
    }

    /** A folder of folders checks the clock too, so a tree with no file at all stops in time. */
    public function testACountStopsAtItsDeadlineAndSaysSo(): void
    {
        $root = $this->createTemporaryDirectory('disk-ops');
        mkdir($root . '/a/b', recursive: true);

        self::assertSame(['files' => 0, 'complete' => false], DiskOps::answer(DiskOps::COUNT, $root, 0));
    }

    public function testAFolderThatCannotBeListedHasNoCount(): void
    {
        self::assertFalse(DiskOps::answer(DiskOps::COUNT, $this->createTemporaryDirectory('disk-ops') . '/nowhere', 60_000));
    }

    public function testTheChildMayAskForACount(): void
    {
        self::assertContains(DiskOps::COUNT, DiskOps::ALL);
    }

    /** Every question about a path with a NUL byte has the answer a path that is not there gets, and none throws on PHP 8.6. */
    public function testEveryQuestionAboutAPathWithANulByteAnswersFalse(): void
    {
        $path = $this->createTemporaryDirectory('disk-ops') . "/a\0b";
        foreach (DiskOps::ALL as $op) {
            self::assertFalse(DiskOps::answer($op, $path, 1000), $op);
        }
    }
}
