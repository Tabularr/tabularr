<?php

declare(strict_types=1);

namespace Tests\Unit\Connections;

use App\Config\Model\MediaKind;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypeDescriptor;
use App\Connections\Registry\ConnectionTypes;
use App\Connections\Registry\ScanRequests;
use App\Core\Events\EventRecorder;
use App\Core\Events\EventType;
use App\Kernel\Definitions\ConnectionsDefinitions;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\Support\TaskRunEventRecorder;
use App\Tasks\Jobs\TaskHistorySearch;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Connections\FakeConnectionModule;

/** Task trigger wording uses the installed media manager's label and library kind. */
final class TaskTriggerCatalogTest extends TestCase
{
    public function testLidarrNamesItsMusicImportTrigger(): void
    {
        $events = $this->createMock(EventRecorder::class);
        $events->expects(self::once())->method('record')->with(
            EventType::TaskFinished,
            'Done. Lidarr started this run after importing new music.',
            7,
        );
        $definition = self::createStub(TaskDefinition::class);
        $definition->method('getLabel')->willReturn('Inspect files');
        new TaskRunEventRecorder($events, self::createStub(\App\Tasks\Execution\Support\TaskEndNotifier::class), self::createStub(\App\Library\Paths\TitlePathResolver::class))->finished(
            7,
            'lidarr',
            $definition,
            'completed',
            'Done.',
            new SystemTaskOutcome('Done.'),
        );
        self::assertSame('Started automatically by a Lidarr import', TaskHistorySearch::startedLabel('lidarr'));
    }

    #[DataProvider('catalogTriggers')]
    public function testInstalledTypeGetsItsTriggerSentenceAndLabel(
        ConnectionRole $role,
        ?MediaKind $libraryKind,
        string $sentence,
        string $label,
    ): void {
        $previousDescriptors = FakeConnectionModule::$descriptors;
        FakeConnectionModule::$descriptors = [new ConnectionTypeDescriptor(
            type: 'fakeimporter',
            role: $role,
            label: 'Catalog Importer',
            defaultPort: 1234,
            logo: null,
            scanRequestsDefault: ScanRequests::All,
            libraryKind: $libraryKind,
        )];

        try {
            ConnectionTypes::install([...ConnectionsDefinitions::MODULES, FakeConnectionModule::class]);
            $events = $this->createMock(EventRecorder::class);
            $events->expects($this->once())->method('record')->with(EventType::TaskFinished, $sentence, 7);
            $definition = self::createStub(TaskDefinition::class);
            $definition->method('getLabel')->willReturn('Inspect files');

            new TaskRunEventRecorder($events, self::createStub(\App\Tasks\Execution\Support\TaskEndNotifier::class), self::createStub(\App\Library\Paths\TitlePathResolver::class))->finished(
                7,
                'fakeimporter',
                $definition,
                'completed',
                'Done.',
                new SystemTaskOutcome('Done.'),
            );
            self::assertSame($label, TaskHistorySearch::startedLabel('fakeimporter'));
        } finally {
            FakeConnectionModule::$descriptors = $previousDescriptors;
            ConnectionTypes::install(ConnectionsDefinitions::MODULES);
        }
    }

    /** @return iterable<string, array{ConnectionRole, ?MediaKind, string, string}> */
    public static function catalogTriggers(): iterable
    {
        yield 'movie manager' => [ConnectionRole::MediaManager, MediaKind::Movie, 'Done. Catalog Importer started this run after importing new files.', 'Started automatically by a Catalog Importer import'];
        yield 'series manager' => [ConnectionRole::MediaManager, MediaKind::Series, 'Done. Catalog Importer started this run after importing new files.', 'Started automatically by a Catalog Importer import'];
        yield 'music manager' => [ConnectionRole::MediaManager, MediaKind::Music, 'Done. Catalog Importer started this run after importing new music.', 'Started automatically by a Catalog Importer import'];
        yield 'manager without a library kind' => [ConnectionRole::MediaManager, null, 'Done. Catalog Importer started this run after importing new files.', 'Started automatically by a Catalog Importer import'];
        yield 'media server' => [ConnectionRole::MediaServer, null, 'Done.', 'Started by Fakeimporter'];
        yield 'processing connection' => [ConnectionRole::Processing, null, 'Done.', 'Started by Fakeimporter'];
    }
}
