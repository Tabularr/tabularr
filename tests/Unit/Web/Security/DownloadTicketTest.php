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
    private string $used;

    protected function setUp(): void
    {
        $runtime = $this->createTemporaryDirectory('download-ticket');
        $this->path = $runtime . '/' . DownloadTicket::KEY_FILE;
        $this->used = $runtime . '/' . DownloadTicket::USED_DIRECTORY;
    }

    /** A ticket opens what it names for its lifetime, and then nothing. */
    public function testATicketOpensItsOwnFileUntilItExpires(): void
    {
        $tickets = new DownloadTicket($this->path, $this->used);

        self::assertTrue($tickets->redeem($tickets->issue('backup:5', 'session-a', 1_000), 'backup:5', 'session-a', 1_000));
        self::assertTrue($tickets->redeem($tickets->issue('backup:5', 'session-a', 1_000), 'backup:5', 'session-a', 1_000 + DownloadTicket::LIFETIME_SECONDS));
        self::assertFalse($tickets->redeem($tickets->issue('backup:5', 'session-a', 1_000), 'backup:5', 'session-a', 1_001 + DownloadTicket::LIFETIME_SECONDS));
        self::assertTrue(
            (new DownloadTicket($this->path, $this->used))->redeem($tickets->issue('backup:5', 'session-a', 1_000), 'backup:5', 'session-a', 1_000),
            'every worker reads the one key',
        );
    }

    /** A ticket opens its file once, so the address it rode on downloads nothing afterwards, in this worker or another. */
    public function testATicketOpensItsFileOnce(): void
    {
        $tickets = new DownloadTicket($this->path, $this->used);
        $ticket = $tickets->issue('backup:5', 'session-a', 1_000);

        self::assertTrue($tickets->redeem($ticket, 'backup:5', 'session-a', 1_000));
        self::assertFalse($tickets->redeem($ticket, 'backup:5', 'session-a', 1_001));
        self::assertFalse((new DownloadTicket($this->path, $this->used))->redeem($ticket, 'backup:5', 'session-a', 1_001));
        self::assertTrue($tickets->redeem($tickets->issue('backup:5', 'session-a', 1_002), 'backup:5', 'session-a', 1_002), 'a new ticket still opens the file');
    }

    /** A ticket opens its file only for the session it was issued to, and a refused session does not use it up. */
    public function testATicketOpensItsFileOnlyForItsOwnSession(): void
    {
        $tickets = new DownloadTicket($this->path, $this->used);
        $ticket = $tickets->issue('backup:5', 'session-a', 1_000);

        self::assertFalse($tickets->redeem($ticket, 'backup:5', 'session-b', 1_000));
        self::assertFalse($tickets->redeem($ticket, 'backup:5', '', 1_000));
        self::assertTrue($tickets->redeem($ticket, 'backup:5', 'session-a', 1_000));
    }

    /** What a used ticket leaves behind goes once the ticket could no longer open anything. */
    public function testAUsedTicketLeavesNothingOnceItExpires(): void
    {
        $tickets = new DownloadTicket($this->path, $this->used);
        $tickets->redeem($tickets->issue('backup:5', 'session-a', 1_000), 'backup:5', 'session-a', 1_000);
        self::assertCount(1, glob($this->used . '/*') ?: []);

        $tickets->redeem($tickets->issue('backup:5', 'session-a', 2_000), 'backup:5', 'session-a', 2_000);

        self::assertCount(1, glob($this->used . '/*') ?: [], 'the expired mark went, and the new one stays');
    }

    /** A ticket for one file opens no other, and a changed expiry breaks its signature. */
    public function testATicketOpensNothingElse(): void
    {
        $tickets = new DownloadTicket($this->path, $this->used);
        $ticket = $tickets->issue('backup:5', 'session-a', 1_000);
        [$expires, $nonce, $signature] = explode('.', $ticket);

        self::assertFalse($tickets->redeem($ticket, 'backup:6', 'session-a', 1_000));
        self::assertFalse($tickets->redeem(((int) $expires + 3_600) . '.' . $nonce . '.' . $signature, 'backup:5', 'session-a', 1_000));
        self::assertFalse($tickets->redeem('', 'backup:5', 'session-a', 1_000));
        self::assertFalse($tickets->redeem('forged', 'backup:5', 'session-a', 1_000));
    }

    /** A ticket from an earlier key, or with no key at all, opens nothing. */
    public function testATicketNeedsTheKeyItWasSignedWith(): void
    {
        $ticket = (new DownloadTicket($this->path, $this->used))->issue('backup:5', 'session-a', 1_000);
        unlink($this->path);

        self::assertFalse((new DownloadTicket($this->path, $this->used))->redeem($ticket, 'backup:5', 'session-a', 1_000));
        self::assertFileDoesNotExist($this->path, 'checking a ticket never creates a key');
    }
}
