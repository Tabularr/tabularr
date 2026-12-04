<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Logging;

use App\Core\Logging\FileCaptureScope;
use PHPUnit\Framework\TestCase;

/**
 * FileCaptureScope is the one-shot token the batch pipeline closes in a `finally`. Its whole reason
 * to exist is the idempotent, finally-safe close: the first close flushes and returns the captured
 * text; every later close is a no-op returning null and must NOT re-run the flush callback.
 *
 * Pinned: close() returns the closer's value the first time; a second (and third) close returns null
 * without invoking the closer again; the closer's own null answer is passed straight through.
 */
final class FileCaptureScopeTest extends TestCase
{
    public function testFirstCloseReturnsTheCapturedText(): void
    {
        $scope = new FileCaptureScope(static fn(): string => 'per-file log');

        self::assertSame('per-file log', $scope->close());
    }

    public function testSecondCloseReturnsNullAndDoesNotRerunTheCloser(): void
    {
        $calls = 0;
        $scope = new FileCaptureScope(static function () use (&$calls): string {
            $calls++;

            return 'captured';
        });

        self::assertSame('captured', $scope->close());
        self::assertNull($scope->close());
        self::assertNull($scope->close());
        // The flush ran exactly once. A double-flush would corrupt the stitched job log.
        self::assertSame(1, $calls);
    }

    public function testACloserThatCapturedNothingReturnsNullOnTheFirstClose(): void
    {
        $calls = 0;
        $scope = new FileCaptureScope(static function () use (&$calls): ?string {
            $calls++;

            return null;
        });

        // A genuine "nothing captured" null on the first close must still latch the scope closed…
        self::assertNull($scope->close());
        // …so a second close does not run the closer again looking for text.
        self::assertNull($scope->close());
        self::assertSame(1, $calls);
    }
}
