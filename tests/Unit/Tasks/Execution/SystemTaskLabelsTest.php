<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypes;
use App\Tasks\Execution\Models\TaskEffect;
use App\Tasks\Execution\TaskConnectionPreflight;
use App\Tasks\Execution\TaskRegistry;
use PHPUnit\Framework\TestCase;
use Tests\Support\StubConnectionRegistry;

/**
 * A system task that Run Task offers carries an effect label as a user task does, so a person
 * knows what it does before choosing it, and a task that works through one metadata provider
 * carries that provider's chip, as a task that works through one media server does.
 */
final class SystemTaskLabelsTest extends TestCase
{
    public function testEverySystemTaskRunTaskOffersHasAnEffect(): void
    {
        $missing = [];
        foreach ((new TaskRegistry())->all() as $key => $definition) {
            if ($definition->isSystemTask() && $definition->isTaskPickerEligible() && $definition->effect() === null) {
                $missing[] = $key . ' ' . $definition->getLabel();
            }
        }

        self::assertSame([], $missing, 'Run Task shows these system tasks with no effect label.');
    }

    public function testEachSystemTaskNamesWhatItChanges(): void
    {
        $registry = new TaskRegistry();
        $effect = static fn(string $key): ?TaskEffect => $registry->get($key)?->effect();

        self::assertSame(TaskEffect::Irreversible, $effect('ee46c31f'), 'Find Unrecorded Trash Files can delete files for good.');
        self::assertSame(TaskEffect::LibraryData, $effect('bb3ab062'), 'Library Scan changes no file.');
        self::assertSame(TaskEffect::LibraryData, $effect(ConnectionTypes::find('themoviedb')->updateTaskKey ?? ''));
        self::assertSame(TaskEffect::AddsFiles, $effect('eaed39c0'), 'Save Watch History writes a file.');
        self::assertSame(TaskEffect::AddsFiles, $effect('09d9afa7'), 'Export Table View as CSV writes a file.');
        self::assertSame(TaskEffect::ConnectedApps, $effect('15411cb5'), 'Sync Title Tags adds and removes tags in the connected apps.');
        self::assertSame(TaskEffect::Modifies, $effect('54e25720'), 'Compress Update Backups replaces each backup with its archive, which holds the same data.');
        self::assertNull($effect('a5f0a296'), 'A system task Run Task does not offer shows no labels, so it needs none.');
        self::assertFalse(TaskEffect::LibraryData->warns());
    }

    public function testATaskOfOneMetadataProviderShowsThatProvidersChip(): void
    {
        $registry = new TaskRegistry();
        $preflight = new TaskConnectionPreflight(StubConnectionRegistry::withTypes('themoviedb', 'thetvdb', 'plex')->providers());
        $tmdb = $registry->get(ConnectionTypes::find('themoviedb')->updateTaskKey ?? '');
        $tvdb = $registry->get(ConnectionTypes::find('thetvdb')->updateTaskKey ?? '');
        self::assertNotNull($tmdb);
        self::assertNotNull($tvdb);

        self::assertSame([ConnectionRole::MetadataProvider], $tmdb->getRequiredConnections());
        self::assertSame([['type' => 'themoviedb', 'label' => 'TMDB']], $preflight->connectedServices($tmdb));
        self::assertSame([['type' => 'thetvdb', 'label' => 'TVDB']], $preflight->connectedServices($tvdb));

        $withoutTvdb = new TaskConnectionPreflight(StubConnectionRegistry::withTypes('themoviedb')->providers());
        self::assertSame('No TVDB is connected', $withoutTvdb->missing($tvdb));
        self::assertNull($withoutTvdb->missing($tmdb));
    }
}
