<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner;

use App\Library\Scanner\PrunableTreeIterator;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** A walk that steps past a folder it cannot open and hands that folder over once. */
final class PrunableTreeIteratorTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testAFolderThatDoesNotOpenIsSkippedAndHandedOverOnce(): void
    {
        $root = $this->createTemporaryDirectory('prunable-tree');
        mkdir($root . '/open');
        mkdir($root . '/shut');
        file_put_contents($root . '/open/a.mkv', 'x');
        file_put_contents($root . '/shut/b.mkv', 'x');
        RefusingDirectoryIterator::$refused = 'shut';

        $iterator = new PrunableTreeIterator(new RefusingDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::UNIX_PATHS));
        $names = [];
        foreach ($iterator as $entry) {
            /** @var \SplFileInfo $entry */
            $names[] = $entry->getFilename();
        }
        sort($names);

        self::assertSame(['a.mkv', 'open', 'shut'], $names, 'The walk goes on past the folder it could not open.');
        self::assertSame([$root . '/shut'], $iterator->takeUnopenedDirectories());
        self::assertSame([], $iterator->takeUnopenedDirectories(), 'Each folder is handed over once.');
    }

    public function testAPrunedFolderIsNotOpenedAndNotReported(): void
    {
        $root = $this->createTemporaryDirectory('prunable-tree-pruned');
        mkdir($root . '/shut');
        file_put_contents($root . '/shut/b.mkv', 'x');
        RefusingDirectoryIterator::$refused = 'shut';

        $iterator = new PrunableTreeIterator(new RefusingDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::UNIX_PATHS));
        $names = [];
        foreach ($iterator as $entry) {
            /** @var \SplFileInfo $entry */
            $names[] = $entry->getFilename();
            $iterator->pruneChildrenOf($entry->getPathname());
        }

        self::assertSame(['shut'], $names);
        self::assertSame([], $iterator->takeUnopenedDirectories());
    }

    /**
     * An untouched folder is yielded without being asked whether it has children, because
     * that asks stat(), which waits in the kernel on a silent share. Its entries are not walked.
     */
    public function testAnUntouchedFolderIsYieldedWithoutBeingAsked(): void
    {
        $root = $this->createTemporaryDirectory('prunable-tree-untouched');
        mkdir($root . '/share');
        mkdir($root . '/local');
        file_put_contents($root . '/share/b.mkv', 'x');
        file_put_contents($root . '/local/a.mkv', 'x');
        AskedDirectoryIterator::$asked = [];

        $iterator = new PrunableTreeIterator(
            new AskedDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::UNIX_PATHS),
            static fn(string $path): bool => $path === $root . '/share',
        );
        $names = [];
        foreach ($iterator as $entry) {
            /** @var \SplFileInfo $entry */
            $names[] = $entry->getFilename();
        }
        sort($names);

        self::assertSame(['a.mkv', 'local', 'share'], $names);
        self::assertNotContains('share', AskedDirectoryIterator::$asked);
        self::assertContains('local', AskedDirectoryIterator::$asked);
    }
}

/** Records the name of each entry asked whether it has children. */
final class AskedDirectoryIterator extends \RecursiveDirectoryIterator
{
    /** @var list<string> */
    public static array $asked = [];

    #[\Override]
    public function hasChildren(bool $allowLinks = false): bool
    {
        self::$asked[] = $this->getFilename();

        return parent::hasChildren($allowLinks);
    }

    #[\Override]
    public function getChildren(): \RecursiveDirectoryIterator
    {
        return new self($this->getPathname(), $this->getFlags());
    }
}

/**
 * Fails to open the folder named in `$refused`, the way a folder without list rights does, by
 * opening a path below it that does not exist.
 */
final class RefusingDirectoryIterator extends \RecursiveDirectoryIterator
{
    public static string $refused = '';

    #[\Override]
    public function getChildren(): \RecursiveDirectoryIterator
    {
        $missing = $this->getFilename() === self::$refused ? '/missing' : '';

        return new self($this->getPathname() . $missing, $this->getFlags());
    }
}
