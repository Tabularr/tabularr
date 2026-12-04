<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Security;

use App\Config\SettingsRegistry;
use App\Web\Security\RefusedHostNameEntry;
use App\Web\Security\RefusedHostNames;
use PHPUnit\Framework\TestCase;
use Tests\Support\UnusedTempPath;

/** The refused names the Security page lists, shared by every worker through one file. */
final class RefusedHostNamesTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        $this->path = UnusedTempPath::with('refused-host-names-', '.json');
    }

    protected function tearDown(): void
    {
        UnusedTempPath::sweep($this->path);
    }

    /** A name is new once, so its warning is written once, and every worker reads it back. */
    public function testANameIsNewOnceAndReadByEveryWorker(): void
    {
        self::assertSame(RefusedHostNameEntry::Added, (new RefusedHostNames($this->path))->record('app.sa.test'));
        self::assertSame(RefusedHostNameEntry::Known, (new RefusedHostNames($this->path))->record('app.sa.test'));
        self::assertSame(RefusedHostNameEntry::Added, (new RefusedHostNames($this->path))->record('other.example'));

        self::assertSame(['app.sa.test', 'other.example'], (new RefusedHostNames($this->path))->names());
        self::assertSame(0, (new RefusedHostNames($this->path))->olderCount());
    }

    /**
     * A client sending a new name on every request cannot grow the list or keep a later name off
     * it: a full list lets its oldest name go and counts it.
     */
    public function testAFullListKeepsTheMostRecentNamesAndCountsTheRest(): void
    {
        $names = new RefusedHostNames($this->path);
        for ($i = 0; $i < SettingsRegistry::REFUSED_HOST_NAMES_LIMIT; $i++) {
            self::assertSame(RefusedHostNameEntry::Added, $names->record('n' . $i . '.example'));
        }

        self::assertSame(RefusedHostNameEntry::AddedPastLimit, $names->record('real.example'));
        self::assertSame(RefusedHostNameEntry::AddedPastLimit, $names->record('later.example'));

        $listed = $names->names();
        self::assertCount(SettingsRegistry::REFUSED_HOST_NAMES_LIMIT, $listed);
        self::assertSame(['real.example', 'later.example'], array_slice($listed, -2));
        self::assertNotContains('n0.example', $listed);
        self::assertNotContains('n1.example', $listed);
        self::assertSame(2, $names->olderCount());
    }

    /** A name refused again moves to the end, so a name still in use outlasts names seen once. */
    public function testANameRefusedAgainIsTheMostRecent(): void
    {
        $names = new RefusedHostNames($this->path);
        $names->record('real.example');
        for ($i = 1; $i < SettingsRegistry::REFUSED_HOST_NAMES_LIMIT; $i++) {
            $names->record('n' . $i . '.example');
        }

        self::assertSame(RefusedHostNameEntry::Known, $names->record('real.example'));
        $names->record('one-more.example');

        self::assertContains('real.example', $names->names());
        self::assertNotContains('n1.example', $names->names());
    }

    /** Taking the last name off clears the count of older names too. */
    public function testAnEmptiedListCountsNoOlderNames(): void
    {
        $names = new RefusedHostNames($this->path);
        for ($i = 0; $i <= SettingsRegistry::REFUSED_HOST_NAMES_LIMIT; $i++) {
            $names->record('n' . $i . '.example');
        }
        self::assertSame(1, $names->olderCount());

        foreach ($names->names() as $name) {
            $names->forget($name);
        }

        self::assertSame([], $names->names());
        self::assertSame(0, $names->olderCount());
    }

    /** Forgetting a name takes it off and makes room for another. */
    public function testForgettingANameTakesItOff(): void
    {
        $names = new RefusedHostNames($this->path);
        $names->record('a.example');
        $names->record('b.example');

        self::assertTrue($names->forget('a.example'));
        self::assertFalse($names->forget('a.example'));
        self::assertSame(['b.example'], $names->names());
    }

    /** A missing or damaged file reads as no names, and a hand-edited entry that is not a host name is dropped. */
    public function testAnUnreadableFileReadsAsNoNames(): void
    {
        self::assertSame([], (new RefusedHostNames($this->path))->names());

        file_put_contents($this->path, '{"names":["ok.example","<script>","a b"]}');
        self::assertSame(['ok.example'], (new RefusedHostNames($this->path))->names());

        file_put_contents($this->path, 'not json');
        self::assertSame([], (new RefusedHostNames($this->path))->names());
    }
}
