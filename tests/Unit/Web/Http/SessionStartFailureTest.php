<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Http;

use App\Web\Http\SessionStartFailure;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * A visitor with no session yet, while the disk that holds Tabularr's data is full, reads a page
 * that says so and what to do, in place of a 500 that sends them to the log.
 */
final class SessionStartFailureTest extends TestCase
{
    public function testPhpsWarningOfNoSpaceMeansTheDiskIsFull(): void
    {
        self::assertTrue(SessionStartFailure::diskIsFull('Could not start PHP session (session.save_path=/var/lib/tabularr/runtime/sessions). session_start(): Failed to read session data: files (path: /var/lib/tabularr/runtime/sessions): write failed: No space left on device (28)', 1_000_000_000));
    }

    public function testAFolderWithLessThanAMegabyteFreeIsFull(): void
    {
        self::assertTrue(SessionStartFailure::diskIsFull('Could not start PHP session (session.save_path=/x).', 4096));
        self::assertFalse(SessionStartFailure::diskIsFull('Could not start PHP session (session.save_path=/x).', 50_000_000));
        self::assertFalse(SessionStartFailure::diskIsFull('Could not start PHP session (session.save_path=/x).', false), 'A folder whose free space cannot be read is not taken for full.');
    }

    /** The page leads with what is full and says in a sentence what to do. */
    public function testThePageSaysTheDiskIsFullAndWhatToDo(): void
    {
        $html = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('pages/disk-full.php', ['message' => SessionStartFailure::ADVICE]);

        self::assertStringContainsString("<h1 class=\"gate-title\">The disk that holds Tabularr's data is full</h1>", $html);
        self::assertStringContainsString('Free some space on the disk that holds the data folder of Tabularr, then load this page again.', $html);
    }
}
