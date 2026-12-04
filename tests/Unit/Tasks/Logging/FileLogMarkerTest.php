<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Logging;

use App\Tasks\Logging\FileLogMarker;
use PHPUnit\Framework\TestCase;

final class FileLogMarkerTest extends TestCase
{
    public function testLineAndExtractIdsRoundTrip(): void
    {
        $line = FileLogMarker::line(12345);
        $this->assertSame('@@FILE_LOG_REF:12345@@', $line);
        $this->assertSame([12345], FileLogMarker::extractIds($line));
    }

    public function testExtractIdsFindsMultipleMarkersInOrder(): void
    {
        $log = implode("\n", [
            '[INFO] header line',
            FileLogMarker::line(1),
            '[INFO] between',
            FileLogMarker::line(42),
            FileLogMarker::line(7),
            '[INFO] footer',
        ]);

        $this->assertSame([1, 42, 7], FileLogMarker::extractIds($log));
    }

    public function testExtractIdsReturnsEmptyWhenNoMarkers(): void
    {
        $this->assertSame([], FileLogMarker::extractIds("just\nsome\nlog lines"));
        $this->assertSame([], FileLogMarker::extractIds(''));
    }

    public function testMarkerMustOccupyTheWholeLine(): void
    {
        // A marker-shaped substring embedded in a longer line must NOT match,
        // so real log text mentioning the token is never mistaken for a marker.
        $embedded = 'prefix @@FILE_LOG_REF:99@@ suffix';
        $this->assertSame([], FileLogMarker::extractIds($embedded));
        $this->assertNull(FileLogMarker::idFromLine($embedded));
    }

    /**
 * The anchors are two separate claims, and one line that breaks both proves
 * neither: `'prefix @@…@@ suffix'` is rejected by `^` alone AND by `$` alone,
 * so dropping either anchor still fails it. Infection plants exactly those two
 * mutants (PregMatchRemoveCaret / PregMatchRemoveDollar on both regexes), and
 * they escaped until each anchor got a line that only IT can reject.
 */
    public function testAMarkerWithLeadingTextIsNotAMarker(): void
    {
        $leading = '[INFO] done @@FILE_LOG_REF:99@@';
        $this->assertNull(FileLogMarker::idFromLine($leading));
        $this->assertSame([], FileLogMarker::extractIds($leading));
    }

    public function testAMarkerWithTrailingTextIsNotAMarker(): void
    {
        $trailing = '@@FILE_LOG_REF:99@@ [INFO] done';
        $this->assertNull(FileLogMarker::idFromLine($trailing));
        $this->assertSame([], FileLogMarker::extractIds($trailing));
    }

    /**
 * lines() walks to `$offset <= $length`, not `<`, so a log ending in a newline
 * yields the empty final line. TaskLogStitcher re-appends "
" per line and
 * strips exactly one at the end, so that empty yield is what preserves a
 * trailing newline through a stitch. Dropping it silently eats one.
 */
    public function testLinesYieldsTheEmptyFinalLineOfALogEndingInANewline(): void
    {
        $this->assertSame(['a', 'b', ''], iterator_to_array(FileLogMarker::lines("a
b
")));
        $this->assertSame(['a', 'b'], iterator_to_array(FileLogMarker::lines("a
b")));
        $this->assertSame([''], iterator_to_array(FileLogMarker::lines('')));
        $this->assertSame(['', ''], iterator_to_array(FileLogMarker::lines("
")));
    }

    public function testIdFromLineReadsOnlyAWholeMarkerLine(): void
    {
        $this->assertSame(5, FileLogMarker::idFromLine('@@FILE_LOG_REF:5@@'));

        $this->assertNull(FileLogMarker::idFromLine('[INFO] not a marker'));
    }
}
