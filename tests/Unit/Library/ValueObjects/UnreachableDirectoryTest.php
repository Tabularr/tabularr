<?php

declare(strict_types=1);

namespace Tests\Unit\Library\ValueObjects;

use App\Library\ValueObjects\UnreachableDirectory;
use PHPUnit\Framework\TestCase;

/**
 * Pins how a set of unreachable folders reads in one line, the shape "Nothing to scan" and the
 * skipped-path warning use.
 */
final class UnreachableDirectoryTest extends TestCase
{
    private const string SILENT = 'Its share did not answer, so the folder could not be opened.';

    /** Four roots on one silent share name three paths, count the fourth and state one reason. */
    public function testPathsThatShareAReasonStateItOnce(): void
    {
        $roots = [
            new UnreachableDirectory('/media/Traps/Music', self::SILENT),
            new UnreachableDirectory('/media/Traps/Series', self::SILENT),
            new UnreachableDirectory('/media/Traps/Videos', self::SILENT),
            new UnreachableDirectory('/media/Series/TV-MAIN-SD', self::SILENT),
        ];
        $line = UnreachableDirectory::describeAll($roots);

        self::assertSame('/media/Traps/Music, /media/Traps/Series, /media/Traps/Videos, and 1 more: ' . self::SILENT, $line);
        self::assertSame(1, substr_count($line, self::SILENT));
        self::assertSame(
            '/media/Traps/Music, /media/Traps/Series, /media/Traps/Videos, /media/Series/TV-MAIN-SD: ' . self::SILENT,
            UnreachableDirectory::describeAll($roots, PHP_INT_MAX),
            'The log line names every path.',
        );
    }

    /** The 21 roots of a dead mount read as three and a count, which the Events page and every notification show. */
    public function testALongListNamesThreeAndCountsTheRest(): void
    {
        $roots = array_map(static fn(int $i): UnreachableDirectory => new UnreachableDirectory('/media/Series/S' . $i, 'Gone.'), range(1, 21));

        self::assertSame('/media/Series/S1, /media/Series/S2, /media/Series/S3, and 18 more: Gone.', UnreachableDirectory::describeAll($roots));
    }

    /** Different reasons each follow their own paths, in the order they first appear. */
    public function testDifferentReasonsFollowTheirOwnPaths(): void
    {
        self::assertSame(
            '/a, /c: Gone.; /b: Locked.; /d',
            UnreachableDirectory::describeAll([
                new UnreachableDirectory('/a', 'Gone.'),
                new UnreachableDirectory('/b', 'Locked.'),
                new UnreachableDirectory('/c', 'Gone.'),
                new UnreachableDirectory('/d'),
            ]),
        );
    }

    /** A reason that reads as a number is kept as text rather than becoming an array index. */
    public function testANumericReasonIsKeptAsText(): void
    {
        self::assertSame('/a, /b: 404', UnreachableDirectory::describeAll([
            new UnreachableDirectory('/a', '404'),
            new UnreachableDirectory('/b', '404'),
        ]));
    }
}
