<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionRole;
use App\Core\Utils\NameMark;
use App\Library\ValueObjects\ScanGates;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\System\DatabaseOptimizeSystemTask;
use App\Tasks\System\LibraryScanSystemTask;
use App\Tasks\System\MediaServerSyncSystemTask;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The scan family is named by its `ScanGates` presets and the media server tasks by their
 * connection type, so no caller spells a scan task's key.
 */
final class TaskRegistryScanFamilyTest extends TestCase
{
    private TaskRegistry $registry;

    protected function setUp(): void
    {
        $this->registry = new TaskRegistry();
    }

    /** The hidden Libraries option names Include All Libraries as Run Task does. */
    public function testTheLibrariesOptionNamesScanAllLibraries(): void
    {
        $schema = $this->registry->get($this->registry->scanKeyFor('scan'))?->getOptionsSchema() ?? [];
        $scanAll = array_column($schema, 'label', 'key')['run_all'] ?? null;
        $description = array_column($schema, 'description', 'key')['library_ids'] ?? null;

        self::assertSame('Include All Libraries', $scanAll);
        self::assertIsString($description);
        self::assertStringContainsString(NameMark::fromStars('When this is empty and *Include All Libraries* is off'), $description);
    }

    /**
     * The scan family is the six fixed presets, then each media server's and metadata
     * provider's Update from task, then the metadata provider refresh.
     */
    public function testTheScanFamilyIsTheFixedPresetsThenEachMediaServer(): void
    {
        self::assertSame([
            'scan',
            'scan-and-update',
            'deep-scan-and-update',
            'force-populate-servarr',
            'force-read-nfo',
            'force-absolute-numbers',
            'force-populate-plex',
            'force-populate-jellyfin',
            'force-populate-emby',
            'force-populate-thetvdb',
            'force-populate-themoviedb',
            'refresh-metadata-providers',
        ], array_map(static fn(TaskDefinition $definition): ?string => $definition->getScanPreset(), $this->registry->scanFamily()));
    }

    public function testEveryScanFamilyTaskRunsLibraryScanAndIsASystemTask(): void
    {
        foreach ($this->registry->scanFamily() as $definition) {
            self::assertSame(LibraryScanSystemTask::class, $definition->getClassName(), $definition->getLabel());
            self::assertTrue($definition->isSystemTask(), $definition->getLabel());
            self::assertTrue($this->registry->isScanFamily($definition->getKey()), $definition->getLabel());
            self::assertSame($definition, $this->registry->forScanPreset((string) $definition->getScanPreset()));
        }
    }

    public function testATaskOutsideTheFamilyIsNoScan(): void
    {
        self::assertFalse($this->registry->isScanFamily($this->registry->keyFor(DatabaseOptimizeSystemTask::class)));
        self::assertFalse($this->registry->isScanFamily('ffffffff'));
    }

    /** A preset no task declares launches under Library Scan. */
    public function testAPresetWithoutItsOwnTaskRunsUnderLibraryScan(): void
    {
        $scan = $this->registry->forScanPreset('scan');
        self::assertNotNull($scan);

        foreach (['force-populate-mediainfo', 'force-populate-all', 'force-populate-sonarr'] as $preset) {
            self::assertNull($this->registry->forScanPreset($preset), $preset);
            self::assertSame($scan, $this->registry->scanTaskFor($preset), $preset);
            self::assertSame($scan->getKey(), $this->registry->scanKeyFor($preset), $preset);
        }
        self::assertSame($this->registry->forScanPreset('deep-scan-and-update')?->getKey(), $this->registry->scanKeyFor('deep-scan-and-update'));
    }

    /** Search Missing has no task of its own and runs under the provider's Update from task. */
    public function testSearchMissingRunsUnderTheProvidersGetLatestTask(): void
    {
        foreach (ConnectionRole::MetadataProvider->types() as $type) {
            $preset = ScanGates::searchMissingPreset($type);
            $update = $this->registry->forScanPreset(ScanGates::mediaServerPreset($type));
            self::assertNotNull($update, $type);
            self::assertNull($this->registry->forScanPreset($preset), $preset);
            self::assertSame($update, $this->registry->scanTaskFor($preset), $preset);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function mediaServerTypes(): iterable
    {
        yield 'plex' => ['plex'];
        yield 'jellyfin' => ['jellyfin'];
        yield 'emby' => ['emby'];
    }

    #[DataProvider('mediaServerTypes')]
    public function testEachMediaServerHasAGetLatestAndASyncTask(string $type): void
    {
        $update = $this->registry->forScanPreset('force-populate-' . $type);
        $sync = $this->registry->forMediaServerSync($type);

        self::assertNotNull($update);
        self::assertNotNull($sync);
        self::assertSame($type, $update->getMediaServerType());
        self::assertSame($type, $sync->getMediaServerType());
        self::assertSame(MediaServerSyncSystemTask::class, $sync->getClassName());
        self::assertNull($sync->getScanPreset());
    }

    public function testEveryShippedMediaServerMintsBothKeys(): void
    {
        foreach (ConnectionRole::MediaServer->types() as $type) {
            self::assertNotNull($this->registry->forMediaServerSync($type), $type);
            self::assertNotNull($this->registry->forScanPreset(ScanGates::mediaServerPreset($type)), $type);
        }
    }

    public function testATypeThatIsNoMediaServerHasNoSyncTask(): void
    {
        self::assertNull($this->registry->forMediaServerSync('sonarr'));
    }

    /** Optimize Databases waits for the scans a schedule can start, named by preset. */
    public function testDatabaseOptimizeConflictsWithTheScheduledScanPresets(): void
    {
        $optimize = $this->registry->forClass(DatabaseOptimizeSystemTask::class);
        self::assertNotNull($optimize);

        $expected = array_map(
            fn(string $preset): string => (string) $this->registry->forScanPreset($preset)?->getKey(),
            SettingsRegistry::SCHEDULE_SCAN_PRESETS,
        );
        self::assertSame($expected, $optimize->getConflictsWith());
    }

    /**
     * Library Scan, Scan & Update and Deep Scan & Update never run at once, because each settles
     * its changed files with the media servers. Each one names the other two as conflicts.
     */
    public function testTheScheduledScanPresetsConflictWithEachOther(): void
    {
        $keys = array_map(
            fn(string $preset): string => (string) $this->registry->forScanPreset($preset)?->getKey(),
            SettingsRegistry::SCHEDULE_SCAN_PRESETS,
        );
        foreach ($keys as $key) {
            $definition = $this->registry->get($key);
            self::assertNotNull($definition);
            $conflicts = $this->registry->conflictingTaskKeys($definition);
            foreach ($keys as $other) {
                if ($other !== $key) {
                    self::assertContains($other, $conflicts, $key . ' waits for ' . $other);
                }
            }
        }
    }

    public function testSystemKeysAreExactlyTheSystemScopedTasks(): void
    {
        $expected = [];
        foreach ($this->registry->all() as $key => $definition) {
            if ($definition->isSystemTask()) {
                $expected[] = $key;
            }
        }

        self::assertSame($expected, $this->registry->systemKeys());
    }
}
