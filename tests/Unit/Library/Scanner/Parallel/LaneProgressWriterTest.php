<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner\Parallel;

use App\Library\Scanner\Parallel\LaneProgressWriter;
use PHPUnit\Framework\TestCase;
use Tests\Support\Scanner\ScanPhases;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The child's write side of the lane progress channel
 * (docs/LIBRARY_SCAN_CONTRACT.md "Running phases in parallel").
 *
 * The parent reads this file line by line from a tracked byte offset, so the format
 * contract is narrow and worth pinning: one complete JSON object per line, every line
 * carrying the phase it belongs to.
 */
final class LaneProgressWriterTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $file = '';

    protected function setUp(): void
    {
        $this->file = $this->createTemporaryFile('lane-progress', 'lane-progress.tmp');
    }

    /** @return list<array<array-key, mixed>> */
    private function events(): array
    {
        $contents = (string) file_get_contents($this->file);
        $events = [];
        foreach (explode("\n", $contents) as $line) {
            if (trim($line) === '') {
                continue;
            }
            $decoded = json_decode($line, true);
            self::assertIsArray($decoded, 'Every written line must be one complete JSON object.');
            $events[] = $decoded;
        }
        return $events;
    }

    public function testEveryEventNamesItsPhase(): void
    {
        $writer = new LaneProgressWriter($this->file, ScanPhases::of('plex'), new \App\Core\Utils\ResultHandler(self::createStub(\App\Core\Logging\LoggerInterface::class)));
        $writer->advance(1, 10);
        $writer->note('walking section');
        $writer->endPhase();

        foreach ($this->events() as $event) {
            self::assertSame(ScanPhases::of('plex')->value, $event['phase']);
        }
    }

    /** A media server's walk count travels beside its note, and comes back whole on the parent's side. */
    public function testAWalkCountTravelsBesideTheNote(): void
    {
        $writer = new LaneProgressWriter($this->file, ScanPhases::of('plex'), new \App\Core\Utils\ResultHandler(self::createStub(\App\Core\Logging\LoggerInterface::class)));
        $writer->note('Music: 500 of 1,850 tracks', 0.27, new \App\Core\Progress\ProgressCount('Music', 500, 1850, 'tracks'));
        $writer->note('counting items on the server');

        $events = $this->events();
        self::assertSame(['label' => 'Music', 'done' => 500, 'total' => 1850, 'unit' => 'tracks'], $events[0]['count'] ?? null);
        self::assertArrayNotHasKey('count', $events[1]);
        self::assertEquals(new \App\Core\Progress\ProgressCount('Music', 500, 1850, 'tracks'), \App\Core\Progress\ProgressCount::fromArray($events[0]['count']));
    }

    /** A lane's line is the parent's only word of it, so a name that is not UTF-8 loses its bytes and not the line. */
    public function testANoteThatIsNotUtf8IsWritten(): void
    {
        $writer = new LaneProgressWriter($this->file, ScanPhases::of('plex'), new \App\Core\Utils\ResultHandler(self::createStub(\App\Core\Logging\LoggerInterface::class)));
        $writer->advance(1, 10, "vid\xFF.mkv");

        self::assertSame(["vid\u{FFFD}.mkv"], array_column($this->events(), 'note'));
    }

    /**
     * A provider's lane tells the parent how many titles it found changed of those it checked, as
     * its rounds count them, so the scan's bar prices the merge, and a chunk that changed nothing
     * new costs no write.
     */
    public function testAChangedCountTravelsAsItsOwnEventCountedAsTheAdvancesAre(): void
    {
        $writer = new LaneProgressWriter($this->file, ScanPhases::of('thetvdb'), new \App\Core\Utils\ResultHandler(self::createStub(\App\Core\Logging\LoggerInterface::class)));
        $writer->countFrom(300, 938);
        $writer->countChanged(40, 100);
        $writer->countChanged(40, 200);
        $writer->countChanged(90, 300);

        $changed = array_values(array_filter($this->events(), static fn(array $event): bool => $event['type'] === 'changed'));
        self::assertSame([[40, 400], [90, 600]], array_map(static fn(array $event): array => [$event['done'], $event['total']], $changed));
    }

    public function testAnUnchangedAdvanceCostsNoWrite(): void
    {
        // A sync service calls advance() on every title; without this the file grows
        // one line per title on a scan that touches thousands.
        $writer = new LaneProgressWriter($this->file, ScanPhases::of('radarr'), new \App\Core\Utils\ResultHandler(self::createStub(\App\Core\Logging\LoggerInterface::class)));
        $writer->advance(5, 10, 'same');
        $writer->advance(5, 10, 'same');
        $writer->advance(5, 10, 'same');

        self::assertCount(1, $this->events());
    }

    public function testTheSummaryCarriesCountsAndOutcome(): void
    {
        $writer = new LaneProgressWriter($this->file, ScanPhases::of('radarr'), new \App\Core\Utils\ResultHandler(self::createStub(\App\Core\Logging\LoggerInterface::class)));
        $writer->summary(['updated' => 7, 'failed' => 1], false, 'Sonarr unreachable', [3, 4]);

        $summary = $this->events()[0];
        self::assertSame('summary', $summary['type']);
        self::assertSame(['updated' => 7, 'failed' => 1], $summary['counts']);
        self::assertFalse($summary['ok']);
        self::assertSame('Sonarr unreachable', $summary['note']);
        self::assertSame([3, 4], $summary['merge']);
        self::assertSame([], $summary['servers'], 'a lane that reads no media server carries no reads');
    }

    /**
     * The connections a lane could not read ride on its summary in the form the scan's process
     * reads back, and a lane that read every connection writes none.
     */
    public function testTheSummaryCarriesTheConnectionsTheLaneCouldNotRead(): void
    {
        $notRead = new \App\Connections\Registry\ConnectionsNotRead(new \App\Core\Utils\DateFormatter());
        $notRead->failed(new \App\Connections\Registry\Connection('lab_radarr', 'Lab Radarr', 'radarr', true, '192.168.1.201', 7878, false, '', 'key', ''), \App\Connections\Registry\ConnectionFailure::Refused);
        $writer = new LaneProgressWriter($this->file, ScanPhases::of('radarr'), new \App\Core\Utils\ResultHandler(self::createStub(\App\Core\Logging\LoggerInterface::class)));
        $writer->summary([], true, notRead: $notRead->toArray());
        $writer->summary([], true, notRead: (new \App\Connections\Registry\ConnectionsNotRead(new \App\Core\Utils\DateFormatter()))->toArray());

        $events = $this->events();
        $readBack = new \App\Connections\Registry\ConnectionsNotRead(new \App\Core\Utils\DateFormatter());
        $readBack->absorb($events[0]['notRead'] ?? null);
        self::assertSame($notRead->sentences('nothing was read from it', 'nothing was read from them'), $readBack->sentences('nothing was read from it', 'nothing was read from them'));
        self::assertNotSame('', $readBack->sentences('it', 'them'));
        self::assertArrayNotHasKey('notRead', $events[1]);
    }

    public function testAMediaServerLanesSummaryCarriesWhatItsPassRead(): void
    {
        $writer = new LaneProgressWriter($this->file, ScanPhases::of('radarr'), new \App\Core\Utils\ResultHandler(self::createStub(\App\Core\Logging\LoggerInterface::class)));
        $reads = new \App\Library\Scanner\Parallel\LaneServerReads(['jf' => ['read' => ['/media/tv'], 'pagesFailed' => 1, 'failedFolders' => null]]);
        $writer->summary(['updated' => 1], true, '', [], null, $reads);

        self::assertSame($reads->toArray(), $this->events()[0]['servers']);
    }

    public function testNoProgressFileIsSilentRatherThanFatal(): void
    {
        $writer = new LaneProgressWriter('', ScanPhases::of('radarr'), new \App\Core\Utils\ResultHandler(self::createStub(\App\Core\Logging\LoggerInterface::class)));
        $writer->advance(1, 2);
        $writer->endPhase();

        self::assertSame('', (string) file_get_contents($this->file));
    }
}
