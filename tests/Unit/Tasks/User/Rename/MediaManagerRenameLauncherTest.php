<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Rename;

use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Connections\Servarr\Services\ServarrContextProcessor;
use App\Connections\Servarr\Services\ServarrPathContexts;
use App\Connections\Servarr\Updates\ServarrCommandProcessor;
use App\Connections\Servarr\Updates\ServarrFileRenameProcessor;
use App\Connections\Servarr\Updates\ServarrProcessor;
use App\Core\Models\Result;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\User\Rename\MediaManagerRenameLauncher;
use App\Tasks\User\Rename\RenameFilesInMediaManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Tests\Support\MediaManager\MediaManagerPorts;
use Tests\Support\Tasks\TaskKeys;

/** The launcher queues a rename only for a Sonarr or Radarr title, and only of its changed files. */
final class MediaManagerRenameLauncherTest extends TestCase
{
    private const string TITLE = '/tv/Show (2020) {tvdb-1}';

    private TaskHandler&MockObject $taskHandler;

    protected function setUp(): void
    {
        $this->taskHandler = $this->createMock(TaskHandler::class);
    }

    public function testASonarrTitleQueuesOneRescanFirstRenameOfItsChangedFiles(): void
    {
        $this->taskHandler->expects(self::once())->method('launch')->with([
            'task_key'        => TaskKeys::of(RenameFilesInMediaManager::class),
            'target_paths'   => [self::TITLE . '/E01.mkv', self::TITLE . '/E02.mkv'],
            'trigger_source' => 'auto',
            'options'        => [
                'rescan_first'         => true,
                'ask_connections_to_rescan' => true,
            ],
        ])->willReturn(Result::successWithArray(['job_id' => 9]));

        $launched = $this->launcher('sonarr')->launch(
            self::TITLE,
            [self::TITLE . '/E01.mkv', self::TITLE . '/E02.mkv', self::TITLE . '/E01.mkv'],
        );

        self::assertTrue($launched->isSuccess());
    }

    /** @return iterable<string, array{?string}> */
    public static function titlesWithNoNames(): iterable
    {
        yield 'no connection' => [null];
        yield 'Lidarr' => ['lidarr'];
    }

    #[DataProvider('titlesWithNoNames')]
    public function testATitleNoSonarrOrRadarrOwnsQueuesNothing(?string $type): void
    {
        $this->taskHandler->expects(self::never())->method('launch');

        self::assertTrue($this->launcher($type)->launch(self::TITLE, [self::TITLE . '/E01.mkv'])->isNoOp());
    }

    public function testATitleWithNoChangedFileQueuesNothing(): void
    {
        $this->taskHandler->expects(self::never())->method('launch');

        self::assertTrue($this->launcher('radarr')->launch(self::TITLE, [])->isNoOp());
    }

    public function testAnEditedRecordQueuesARenameThatDoesNotRescanFirst(): void
    {
        $this->taskHandler->expects(self::once())->method('launch')->with([
            'task_key'        => TaskKeys::of(RenameFilesInMediaManager::class),
            'target_paths'   => [self::TITLE . '/E01.mkv'],
            'trigger_source' => 'auto',
            'options'        => ['rescan_first' => false],
        ])->willReturn(Result::successWithArray(['job_id' => 9]));

        self::assertTrue($this->launcher('sonarr')->launchAfterRecordEdit([self::TITLE . '/E01.mkv'])->isSuccess());
    }

    public function testAnEditWithNoRecordQueuesNothing(): void
    {
        $this->taskHandler->expects(self::never())->method('launch');

        self::assertTrue($this->launcher('sonarr')->launchAfterRecordEdit([])->isNoOp());
    }

    private function launcher(?string $type): MediaManagerRenameLauncher
    {
        $contexts = self::createStub(ServarrContextProcessor::class);
        $context = null;
        if ($type !== null) {
            $meta = ServarrTypeMeta::forType($type);
            self::assertNotNull($meta);
            $context = new ServarrContext($meta, self::TITLE, 'http://host', 'key', 1, ucfirst($type));
        }
        $contexts->method('create')->willReturn($context);

        return new MediaManagerRenameLauncher(
            new ServarrPathContexts($contexts),
            MediaManagerPorts::servarrRenamers(MediaManagerPorts::servarrCommands(
                self::createStub(ServarrProcessor::class),
                self::createStub(ServarrCommandProcessor::class),
                self::createStub(ServarrFileRenameProcessor::class),
            )),
            $this->taskHandler,
            new TaskRegistry(),
        );
    }
}
