<?php

declare(strict_types=1);

namespace Tests\Unit\Web\PlexProvider;

use App\Config\SettingsRegistry;
use App\Web\Http\Request;
use App\Web\PlexProvider\PlexProviderActivity;
use App\Web\PlexProvider\PlexProviderAdmission;
use App\Web\PlexProvider\PlexProviderAsker;
use PHPUnit\Framework\TestCase;
use Tests\Support\FullDiskStream;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class PlexProviderActivityTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $path;

    private float $now = 1_000_000.0;

    protected function setUp(): void
    {
        $this->path = $this->createTemporaryDirectory('plex-provider') . '/runtime/' . PlexProviderActivity::FILE_NAME;
    }

    public function testTheBurstIsAnsweredAndThenTheRateHoldsOverEveryWorker(): void
    {
        for ($i = 0; $i < SettingsRegistry::PLEX_PROVIDER_REQUEST_BURST; $i++) {
            self::assertTrue($this->activity()->admit($this->asker('a' . $i)), 'Another object, as another worker has, shares the allowance.');
        }
        self::assertFalse($this->activity()->admit($this->asker('b')));

        $this->now += 1.0;
        for ($i = 0; $i < SettingsRegistry::PLEX_PROVIDER_REQUESTS_PER_SECOND; $i++) {
            self::assertTrue($this->activity()->admit($this->asker('c')));
        }
        self::assertFalse($this->activity()->admit($this->asker('c')));
    }

    /**
     * Plex's Refresh All Metadata of 255 series on a lab server sent about 1,000 requests in 25
     * seconds, 40 a second, and Plex never asks again for an item it was refused, so every one has
     * to be answered.
     */
    public function testARefreshOfAFewHundredSeriesIsAnsweredWhole(): void
    {
        $refused = 0;
        for ($i = 0; $i < 1000; $i++) {
            $refused += $this->activity()->admit($this->asker('plex')) ? 0 : 1;
            $this->now += 1 / 40;
        }

        self::assertSame(0, $refused);
    }

    /** A caller that asks without end at five times the rate is still refused most of what it asks. */
    public function testAFloodIsStillStopped(): void
    {
        $admitted = 0;
        for ($i = 0; $i < 5000; $i++) {
            $admitted += $this->activity()->admit($this->asker('flood')) ? 1 : 0;
            $this->now += 1 / (5 * SettingsRegistry::PLEX_PROVIDER_REQUESTS_PER_SECOND);
        }

        self::assertLessThan(3000, $admitted);
        self::assertGreaterThanOrEqual(SettingsRegistry::PLEX_PROVIDER_REQUEST_BURST, $admitted);
    }

    /**
     * A refusal is kept for the Recent Requests list only for the first ones of each minute, over
     * every worker, so a caller that asks without end makes the app write no row for each request.
     */
    public function testOnlyTheFirstRefusalsOfEachMinuteAreToBeKept(): void
    {
        for ($i = 0; $i < SettingsRegistry::PLEX_PROVIDER_REQUEST_BURST; $i++) {
            self::assertSame(PlexProviderAdmission::Admitted, $this->activity()->admission($this->asker('a')));
        }
        $kept = SettingsRegistry::PLEX_PROVIDER_REFUSALS_KEPT_A_MINUTE;
        $asked = fn(int $count): array => array_count_values(array_map(fn(): string => $this->activity()->admission($this->asker('a'))->name, range(1, $count)));

        self::assertSame(['RefusedAndKept' => $kept, 'Refused' => 25], $asked($kept + 25));
        self::assertSame(['Refused' => 5], $asked(5), 'The same minute keeps no more.');

        // A minute on, the allowance holds 60 times the rate again, and the refusals after it start a new count.
        $this->now += 60.0;
        $admitted = min(60 * SettingsRegistry::PLEX_PROVIDER_REQUESTS_PER_SECOND, SettingsRegistry::PLEX_PROVIDER_REQUEST_BURST);
        self::assertSame(['Admitted' => $admitted, 'RefusedAndKept' => $kept, 'Refused' => 3], $asked($admitted + $kept + 3));
    }

    public function testARefusalThatCannotBeCountedIsNotKept(): void
    {
        mkdir($this->path, 0777, true);

        self::assertSame(PlexProviderAdmission::Refused, $this->activity()->admission($this->asker('a')));
    }

    public function testAnIdleHourFillsNoMoreThanTheBurst(): void
    {
        self::assertTrue($this->activity()->admit($this->asker('a')));
        $this->now += 3600.0;
        $answers = array_map(fn(int $i): bool => $this->activity()->admit($this->asker('a' . $i)), range(0, SettingsRegistry::PLEX_PROVIDER_REQUEST_BURST));

        self::assertSame(SettingsRegistry::PLEX_PROVIDER_REQUEST_BURST, count(array_filter($answers)));
    }

    public function testAClockThatGoesBackGivesNothing(): void
    {
        for ($i = 0; $i < SettingsRegistry::PLEX_PROVIDER_REQUEST_BURST; $i++) {
            $this->activity()->admit($this->asker('a'));
        }
        $this->now -= 5000.0;

        self::assertFalse($this->activity()->admit($this->asker('a')));
    }

    public function testAFileThatCannotBeWrittenAllowsNothing(): void
    {
        mkdir($this->path, 0777, true);

        self::assertFalse($this->activity()->admit($this->asker('a')));
    }

    /**
     * Another caller that uses up its allowance leaves a connected Plex's own whole, and the Plex
     * that asks from its connection's address is answered while the other caller is refused.
     */
    public function testAConnectedPlexHasAnAllowanceNoOtherCallerCanUseUp(): void
    {
        for ($i = 0; $i < SettingsRegistry::PLEX_PROVIDER_REQUEST_BURST; $i++) {
            $this->activity()->admit($this->asker('flood-' . $i));
        }
        self::assertFalse($this->activity()->admit($this->asker('flood')));
        $this->activity()->chargeEpisodes(10_000);

        for ($i = 0; $i < SettingsRegistry::PLEX_PROVIDER_REQUEST_BURST; $i++) {
            self::assertTrue($this->activity()->admit(new PlexProviderAsker('attic', 'Attic'), 'lab-plex'), 'The connected Plex has its own allowance.');
        }
        self::assertFalse($this->activity()->admit(new PlexProviderAsker('attic', 'Attic'), 'lab-plex'), 'It is a limit still.');
        self::assertTrue($this->activity()->admit(new PlexProviderAsker('den', 'Den'), 'den-plex'), 'Each connected Plex has one of its own.');
        self::assertFalse($this->activity()->admit($this->asker('flood')));
    }

    /** The refusals kept for each minute are counted for each caller, so a flood keeps none of a connected Plex's out. */
    public function testEachCallerKeepsTheFirstRefusalsOfItsOwnMinute(): void
    {
        for ($i = 0; $i < SettingsRegistry::PLEX_PROVIDER_REQUEST_BURST + SettingsRegistry::PLEX_PROVIDER_REFUSALS_KEPT_A_MINUTE; $i++) {
            $this->activity()->admission($this->asker('flood'));
        }
        self::assertSame(PlexProviderAdmission::Refused, $this->activity()->admission($this->asker('flood')));
        for ($i = 0; $i < SettingsRegistry::PLEX_PROVIDER_REQUEST_BURST; $i++) {
            $this->activity()->admission(new PlexProviderAsker('attic', 'Attic'), 'lab-plex');
        }

        self::assertSame(PlexProviderAdmission::RefusedAndKept, $this->activity()->admission(new PlexProviderAsker('attic', 'Attic'), 'lab-plex'));
        $this->activity()->chargeEpisodes(SettingsRegistry::PLEX_PROVIDER_EPISODES_A_REQUEST * 5, 'den-plex');
        self::assertSame(PlexProviderAdmission::Admitted, $this->activity()->admission($this->asker('den'), 'den-plex'), 'A charge takes from its own caller.');
        self::assertSame(PlexProviderAdmission::Refused, $this->activity()->admission($this->asker('flood')));
    }

    /**
     * A Plex that asks from its connection's address keeps its line however many names other callers
     * give, from its first request, though no sync or check has recorded its id, and another caller
     * that claims its id changes nothing on its line.
     */
    public function testAPlexThatAsksFromItsConnectionsAddressKeepsItsLineFromTheStart(): void
    {
        $activity = new PlexProviderActivity($this->path, fn(): float => $this->now, static fn(): array => []);
        $activity->admit(new PlexProviderAsker('attic', 'Attic'), 'lab-plex');
        for ($i = 0; $i < 30; $i++) {
            $this->now += 1;
            $activity->admit($this->asker('made-up-' . $i));
        }
        $activity->admit(new PlexProviderAsker('attic', 'Not Attic'));

        $attic = array_values(array_filter($activity->servers(), static fn(array $line): bool => $line['machine'] === 'attic'));
        self::assertCount(1, $attic);
        self::assertSame(['name' => 'Attic', 'asked' => 1_000_000], array_intersect_key($attic[0], ['name' => 1, 'asked' => 1]));
        self::assertCount(8, $activity->servers());
    }

    public function testWhoAskedIsKeptForTheLastFewServersAlone(): void
    {
        $activity = $this->activity();
        $activity->admit(new PlexProviderAsker('attic', 'Attic'));
        for ($i = 0; $i < 30; $i++) {
            $activity->admit($this->asker('made-up-' . $i));
        }
        $this->now += 60;
        $activity->admit(new PlexProviderAsker('attic', ''));

        self::assertLessThanOrEqual(8, count($activity->servers()));
        self::assertSame(['machine' => 'attic', 'asked' => 1_000_060], array_intersect_key($activity->servers()[0], ['machine' => 1, 'asked' => 1]));
    }

    /**
     * A caller that has the address can name a new server with each request, so a server Tabularr
     * has a connection to keeps its line however many others ask after it, and the ids of the
     * connected servers are read once a minute at most.
     */
    public function testAConnectedServerKeepsItsLine(): void
    {
        $reads = 0;
        $activity = new PlexProviderActivity($this->path, fn(): float => $this->now, static function () use (&$reads): array {
            $reads++;

            return ['attic', 'den'];
        });
        $activity->admit(new PlexProviderAsker('attic', 'Attic'));
        $activity->admit(new PlexProviderAsker('den', 'Den'));
        for ($i = 0; $i < 30; $i++) {
            $activity->admit($this->asker('made-up-' . $i));
        }

        $machines = array_column($activity->servers(), 'machine');
        self::assertCount(8, $machines);
        self::assertSame(['made-up-29', 'made-up-28', 'made-up-27', 'made-up-26', 'made-up-25', 'made-up-24', 'den', 'attic'], [...array_slice($machines, 0, 6), ...array_slice($machines, -2)]);
        self::assertSame(1_000_000, $activity->servers()[6]['asked'], 'The line keeps when the server asked.');
        self::assertSame(1, $reads);

        $this->now += 61;
        $activity->admit($this->asker('made-up-30'));
        self::assertSame(2, $reads);
        self::assertSame(['den', 'attic'], array_slice(array_column($activity->servers(), 'machine'), -2));
    }

    /** A server whose connection is gone takes turns with the others again. */
    public function testAServerWithoutAConnectionIsPushedOutAsBefore(): void
    {
        $activity = new PlexProviderActivity($this->path, fn(): float => $this->now, static fn(): array => ['den']);
        $activity->admit(new PlexProviderAsker('attic', 'Attic'));
        for ($i = 0; $i < 30; $i++) {
            $activity->admit($this->asker('made-up-' . $i));
        }

        self::assertNotContains('attic', array_column($activity->servers(), 'machine'));
    }

    public function testAServerThatDoesNotNameItselfIsAnsweredAndNotKept(): void
    {
        self::assertTrue($this->activity()->admit($this->asker('')));
        $this->activity()->noteFormerAddress($this->asker(''));

        self::assertSame([], $this->activity()->servers());
    }

    public function testAnAddressThatWasReplacedIsNotedOnceAMinute(): void
    {
        $activity = $this->activity();
        $activity->admit(new PlexProviderAsker('attic', 'Attic'));
        $activity->noteFormerAddress(new PlexProviderAsker('attic', 'Attic'));
        $this->now += 30;
        $activity->noteFormerAddress(new PlexProviderAsker('attic', 'Attic'));
        self::assertSame([1_000_000, 1_000_000], [$activity->servers()[0]['asked'], $activity->servers()[0]['former']]);

        $this->now += 60;
        $activity->noteFormerAddress(new PlexProviderAsker('attic', 'Attic'));
        self::assertSame(1_000_090, $activity->servers()[0]['former']);
    }

    public function testAnOldAddressTakesTheLineOfNoServer(): void
    {
        $activity = $this->activity();
        for ($i = 0; $i < 8; $i++) {
            $activity->admit($this->asker('real-' . $i));
        }
        $before = $activity->servers();
        for ($i = 0; $i < 20; $i++) {
            $activity->noteFormerAddress($this->asker('made-up-' . $i));
        }

        self::assertSame($before, $activity->servers(), 'Whoever has an old address can claim any name.');
    }

    public function testADiskThatIsFullAllowsNothing(): void
    {
        FullDiskStream::register();
        $activity = new PlexProviderActivity(FullDiskStream::PATH, fn(): float => $this->now);
        self::assertTrue($activity->admit($this->asker('a')));

        FullDiskStream::$full = true;
        self::assertFalse($activity->admit($this->asker('a')), 'What is not counted is not allowed.');
        FullDiskStream::$full = false;
        self::assertSame('a', $activity->servers()[0]['machine'], 'What was there stays.');
    }

    public function testANewAddressForgetsWhoAskedAndKeepsTheAllowance(): void
    {
        for ($i = 0; $i < SettingsRegistry::PLEX_PROVIDER_REQUEST_BURST; $i++) {
            $this->activity()->admit($this->asker('a'));
        }
        $this->activity()->countSeason();
        self::assertSame(1, $this->activity()->seasons());
        $this->activity()->forgetAsked();

        self::assertSame([[], 0], [$this->activity()->servers(), $this->activity()->seasons()]);
        self::assertFalse($this->activity()->admit($this->asker('a')));
    }

    public function testWhatAServerCallsItselfIsCutToWhatAPageShows(): void
    {
        $asker = PlexProviderAsker::of(new Request('GET', '/plex-provider/x', [], [
            'X-Plex-Client-Identifier' => '<b>id</b>' . str_repeat('x', 300),
            'X-Plex-Device-Name'       => "Attic <script>\n" . str_repeat('y', 300),
        ]));

        self::assertSame(64, strlen($asker->machineId));
        self::assertStringStartsWith('bidbxxx', $asker->machineId);
        self::assertLessThanOrEqual(40, strlen($asker->name));
        self::assertStringStartsWith('Attic scriptyyy', $asker->name);
    }

    private function asker(string $machine): PlexProviderAsker
    {
        return new PlexProviderAsker($machine, '');
    }

    private function activity(): PlexProviderActivity
    {
        return new PlexProviderActivity($this->path, fn(): float => $this->now);
    }
}
