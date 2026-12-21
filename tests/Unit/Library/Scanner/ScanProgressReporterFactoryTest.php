<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner;

use App\Connections\Registry\Connection;
use App\Library\Scanner\Progress\MetadataProviderStep;
use App\Library\ValueObjects\ScanGates;
use App\Library\ValueObjects\ScanPhase;
use PHPUnit\Framework\TestCase;
use Tests\Support\Scanner\BuildsScanProgressReporterFactories;
use Tests\Support\Scanner\ScanPhases;
use Tests\Support\StubConnectionRegistry;

final class ScanProgressReporterFactoryTest extends TestCase
{
    use BuildsScanProgressReporterFactories;
    public function testPlanIncludesOnlyUsableEnabledConnections(): void
    {
        $phases = $this->planFor(
            StubConnectionRegistry::connection('sonarr'),
            StubConnectionRegistry::connection('plex', address: ''),
            StubConnectionRegistry::connection('jellyfin', apiKey: ''),
            StubConnectionRegistry::connection('emby'),
        );

        self::assertSame(
            [ScanPhase::reconcile(), ScanPhase::companions(), ScanPhase::mediaInfo(), ScanPhases::of('sonarr'), ScanPhases::of('emby'), ScanPhase::unlisted(), ScanPhase::merge()],
            $phases,
        );
    }

    /**
     * A connection still carrying the template's `replace-me` prompt authenticates against
     * nothing, so planning a phase for it promises enrichment that cannot happen. The
     * factory used to test `apiKey !== ''`, which the placeholder passes.
     */
    public function testPlaceholderApiKeyIsNotAConfiguredProvider(): void
    {
        $phases = $this->planFor(
            StubConnectionRegistry::connection('plex', apiKey: Connection::PLACEHOLDER_API_KEY),
        );

        self::assertSame([ScanPhase::reconcile(), ScanPhase::companions(), ScanPhase::mediaInfo(), ScanPhase::merge()], $phases);
    }

    /** A disabled connection is not a provider, however complete it otherwise looks. */
    public function testDisabledConnectionIsNotAConfiguredProvider(): void
    {
        $phases = $this->planFor(StubConnectionRegistry::connection('emby', enabled: false));

        self::assertSame([ScanPhase::reconcile(), ScanPhase::companions(), ScanPhase::mediaInfo(), ScanPhase::merge()], $phases);
    }

    /**
     * Tdarr authenticates without a key, so it must not be discounted for lacking one,
     * and it is not a metadata provider either, so it adds no phase. Both halves matter:
     * the plan must neither gain a Tdarr phase nor lose the others because of it.
     */
    public function testKeylessTdarrNeitherAddsNorRemovesPhases(): void
    {
        $phases = $this->planFor(
            StubConnectionRegistry::connection('tdarr', apiKey: ''),
            StubConnectionRegistry::connection('sonarr'),
        );

        self::assertSame([ScanPhase::reconcile(), ScanPhase::companions(), ScanPhase::mediaInfo(), ScanPhases::of('sonarr'), ScanPhase::unlisted(), ScanPhase::merge()], $phases);
    }

    /**
     * The plan an install with nothing connected gets: purely local work. This is the case
     * `ScanPlan::fromGates()`'s old nullable argument silently turned into "every provider
     * is present", which is how the task monitor came to render a checklist naming Plex,
     * Jellyfin, Emby and Servarr on installs that had none of them.
     */
    public function testNoConnectionsPlansOnlyLocalPhases(): void
    {
        $phases = $this->planFor();

        self::assertSame([ScanPhase::reconcile(), ScanPhase::companions(), ScanPhase::mediaInfo(), ScanPhase::merge()], $phases);
    }

    /** Only an enabled connection of a type the gates ask for is named, by its own name. */
    public function testTheConnectionsTheGatesAskForWithNoApiKeyAreNamed(): void
    {
        $factory = self::buildScanProgressReporterFactory(StubConnectionRegistry::of([
            StubConnectionRegistry::connection('sonarr', apiKey: ''),
            StubConnectionRegistry::connection('radarr', apiKey: Connection::PLACEHOLDER_API_KEY),
            StubConnectionRegistry::connection('lidarr', apiKey: '', enabled: false),
            StubConnectionRegistry::connection('plex', apiKey: ''),
            StubConnectionRegistry::connection('tdarr', apiKey: ''),
        ])->providers());

        self::assertSame('the connections "Sonarr" and "Radarr" have no API key', $factory->missingApiKeys(new ScanGates(forcePopulateServarr: true)));
        self::assertSame('the connection "Plex" has no API key', $factory->missingApiKeys(new ScanGates(forcedMediaServers: ['plex'])));
        self::assertSame('', $factory->missingApiKeys(new ScanGates(forcedMediaServers: ['emby'])));
        self::assertSame('', $factory->missingApiKeys(new ScanGates(forcePopulateMediaInfo: true)));
    }

    /**
     * A scan whose enrichment runs in lanes expects each provider with a searching pass as a lane
     * from its start, and the refresh, which never runs as a lane, as a stage of its own.
     */
    public function testAScanInLanesExpectsItsProvidersAsLanes(): void
    {
        $registry = StubConnectionRegistry::withTypes('sonarr', 'thetvdb', 'themoviedb')->providers();
        foreach ([[true, ScanGates::scan(), ['thetvdb', 'themoviedb']], [false, ScanGates::scan(), []], [true, ScanGates::refreshMetadataProviders(), []]] as [$lanes, $gates, $expected]) {
            $config = self::createStub(\App\Config\Config::class);
            $config->method('settingBool')->willReturnCallback(static fn(string $key): bool => $key === 'scan.parallel_enrichment' && $lanes);
            $reporter = self::buildScanProgressReporterFactory($registry, config: $config)->create($gates, new \App\Library\Scanner\NullScanProgressListener());

            $lanes = [];
            foreach ($reporter->steps() as $step) {
                if ($step instanceof MetadataProviderStep && $step->runsAhead()) {
                    $lanes[] = $step->phase->value;
                }
            }
            self::assertSame($expected, $lanes);
        }
    }

    /** @return list<ScanPhase> */
    private function planFor(Connection ...$connections): array
    {
        $factory = self::buildScanProgressReporterFactory(StubConnectionRegistry::of(array_values($connections))->providers());

        return $factory->plan(ScanGates::scanAndUpdate())->phases;
    }
}
