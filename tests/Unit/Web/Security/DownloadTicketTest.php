<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Security;

use App\Web\Security\DownloadTicket;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class DownloadTicketTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $path;

    protected function setUp(): void
    {
        $this->path = $this->createTemporaryDirectory('download-ticket') . '/' . DownloadTicket::KEY_FILE;
    }

    /** A ticket opens what it names for its lifetime, and then nothing. */
    public function testATicketOpensItsOwnFileUntilItExpires(): void
    {
        $tickets = new DownloadTicket($this->path);

        self::assertTrue($tickets->opens($tickets->issue('backup:5', 'session-a', 1_000), 'backup:5', 'session-a', 1_000));
        self::assertTrue($tickets->opens($tickets->issue('backup:5', 'session-a', 1_000), 'backup:5', 'session-a', 1_000 + DownloadTicket::LIFETIME_SECONDS));
        self::assertFalse($tickets->opens($tickets->issue('backup:5', 'session-a', 1_000), 'backup:5', 'session-a', 1_001 + DownloadTicket::LIFETIME_SECONDS));
        self::assertTrue(
            (new DownloadTicket($this->path))->opens($tickets->issue('backup:5', 'session-a', 1_000), 'backup:5', 'session-a', 1_000),
            'every worker reads the one key',
        );
    }

    /**
     * Reported on 2026-12-05: a download manager asks for the file again a moment after the
     * browser, often in several requests at once by byte ranges, so a ticket opens its file for
     * every request of its session while it lasts, in this worker or another.
     */
    public function testATicketOpensItsFileForEveryRequestWhileItLasts(): void
    {
        $tickets = new DownloadTicket($this->path);
        $ticket = $tickets->issue('backup:5', 'session-a', 1_000);

        self::assertTrue($tickets->opens($ticket, 'backup:5', 'session-a', 1_000));
        self::assertTrue($tickets->opens($ticket, 'backup:5', 'session-a', 1_001));
        self::assertTrue((new DownloadTicket($this->path))->opens($ticket, 'backup:5', 'session-a', 1_030));
        self::assertFalse($tickets->opens($ticket, 'backup:5', 'session-a', 1_001 + DownloadTicket::LIFETIME_SECONDS));
    }

    /** A ticket opens its file only for the session it was issued to. */
    public function testATicketOpensItsFileOnlyForItsOwnSession(): void
    {
        $tickets = new DownloadTicket($this->path);
        $ticket = $tickets->issue('backup:5', 'session-a', 1_000);

        self::assertFalse($tickets->opens($ticket, 'backup:5', 'session-b', 1_000));
        self::assertFalse($tickets->opens($ticket, 'backup:5', '', 1_000));
        self::assertTrue($tickets->opens($ticket, 'backup:5', 'session-a', 1_000));
    }

    /** A ticket for one file opens no other, and a changed expiry breaks its signature. */
    public function testATicketOpensNothingElse(): void
    {
        $tickets = new DownloadTicket($this->path);
        $ticket = $tickets->issue('backup:5', 'session-a', 1_000);
        [$expires, $nonce, $signature] = explode('.', $ticket);

        self::assertFalse($tickets->opens($ticket, 'backup:6', 'session-a', 1_000));
        self::assertFalse($tickets->opens(((int) $expires + 3_600) . '.' . $nonce . '.' . $signature, 'backup:5', 'session-a', 1_000));
        self::assertFalse($tickets->opens('', 'backup:5', 'session-a', 1_000));
        self::assertFalse($tickets->opens('forged', 'backup:5', 'session-a', 1_000));
    }

    /** A ticket from an earlier key, or with no key at all, opens nothing. */
    public function testATicketNeedsTheKeyItWasSignedWith(): void
    {
        $ticket = (new DownloadTicket($this->path))->issue('backup:5', 'session-a', 1_000);
        unlink($this->path);

        self::assertFalse((new DownloadTicket($this->path))->opens($ticket, 'backup:5', 'session-a', 1_000));
        self::assertFileDoesNotExist($this->path, 'checking a ticket never creates a key');
    }
}
