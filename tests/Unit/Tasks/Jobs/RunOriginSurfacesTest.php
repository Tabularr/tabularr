<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Jobs;

use App\Config\Config;
use App\Core\AppAddress;
use App\Core\Events\EventRecorder;
use App\Core\Events\EventType;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\References\ReferenceDirectory;
use App\Notifications\ChatFact;
use App\Notifications\ChatNotification;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\Support\TaskEndNotifier;
use App\Tasks\Execution\Support\TaskRunEventRecorder;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJob;
use App\Web\Api\V1\Resources\JobResource;
use App\Web\Api\V1\Resources\OptionKeys;
use App\Web\Presenters\TaskDashboardRowPresenter;
use App\Web\Presenters\TaskMonitorSidePanel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Notifications\ChatDeliveryFactory;

/**
 * Every surface a person reads says who started a run from the job's origin. A caller's
 * label follows in parentheses where a surface shows it, and a label naming another origin
 * never makes an API call or a script read as a person, a schedule or the CLI.
 */
final class RunOriginSurfacesTest extends TestCase
{
    use AssertsResults;

    /**
     * Each origin with its chat Started By, its jobs page text, whether a person started it,
     * and the sentence its finished Events row ends with.
     *
     * @var array<string, array{string, string, bool, string}>
     */
    private const array ORIGINS = [
        'manual'           => ['You', 'Started manually', true, ''],
        'search-bar'       => ['You', 'Started manually from the search bar', true, ''],
        'scan-all'         => ['You', 'Started manually by Scan Libraries', true, ''],
        'schedule-manual'  => ['You', 'Started manually from its schedule', true, ''],
        'cli'              => ['Command Line', 'Started manually from the command line', true, ''],
        'read-detailed-retry' => ['You', 'Started manually by Read Detailed MediaInfo and Run Again', true, ''],
        'schedule'         => ['Schedule', 'Started on schedule', false, 'A schedule started this run.'],
        'schedule-catchup' => ['Schedule', 'Started on schedule as a catch-up run', false, 'A schedule started this run to catch up a missed time.'],
        'watch'            => ['File Watcher', 'Started automatically after files changed', false, 'The file watcher started this run after files changed.'],
        'recent-changes'   => ['Get Recent Changes from Managers and Servers', 'Started automatically by Get Recent Changes from Managers and Servers', false, NameMark::OPEN . 'Get Recent Changes from Managers and Servers' . NameMark::CLOSE . ' started this run after a connection reported a change.'],
        'auto'             => ['Tabularr', 'Started automatically', false, 'Tabularr started this run on its own.'],
        'auto-missing'     => ['Tabularr', 'Started automatically', false, 'Tabularr started this run to fill in missing details.'],
        'bazarr'           => ['Bazarr', 'Started automatically by a Bazarr download', false, 'Bazarr started this run after downloading subtitles.'],
        'sonarr'           => ['Sonarr', 'Started automatically by a Sonarr import', false, 'Sonarr started this run after importing new files.'],
        'radarr'           => ['Radarr', 'Started automatically by a Radarr import', false, 'Radarr started this run after importing new files.'],
        'lidarr'           => ['Lidarr', 'Started automatically by a Lidarr import', false, 'Lidarr started this run after importing new music.'],
        'external'         => ['API', 'Started automatically by the API', false, 'An API call started this run.'],
        'script'           => ['Trigger', 'Started automatically by a script trigger', false, 'A script trigger started this run.'],
    ];

    /** @return iterable<string, array{string}> */
    public static function origins(): iterable
    {
        foreach (array_keys(self::ORIGINS) as $origin) {
            yield $origin => [$origin];
        }
    }

    #[DataProvider('origins')]
    public function testEachSurfaceNamesTheOriginWhateverTheLabel(string $origin): void
    {
        [$startedBy, $pageText, $byPerson, $finishedSentence] = self::ORIGINS[$origin];
        // The origin's own label, every other origin's, and a caller's own word.
        foreach ([$origin, ...array_keys(self::ORIGINS), 'servarr'] as $label) {
            $suffix = $label === $origin ? '' : ' (' . $label . ')';
            $job = self::job($origin, $label);
            $case = $origin . ' labeled ' . $label;

            // A notification carries the v1 job, whose origin and label are snake_case words.
            $chatSuffix = $label === $origin ? '' : ' (' . str_replace('-', '_', $label) . ')';
            self::assertSame($startedBy . $chatSuffix, self::chatStartedBy('task.finished', $job), $case);
            self::assertSame($startedBy . $chatSuffix, self::chatStartedBy('scan.finished', $job), $case);
            self::assertSame($pageText . $suffix, TaskMonitorSidePanel::startedLabel($job), $case);
            self::assertSame($origin === 'schedule-catchup', new TaskDashboardRowPresenter()->catchUpBadge($job) !== '', $case);
            self::assertSame($byPerson, TaskRunEventRecorder::isStartedByPerson($job->origin), $case);
            self::assertSame($byPerson, $this->recordsStartRow($job), $case);
            self::assertSame(trim('Done. ' . $finishedSentence), $this->finishedRow($job), $case);

            $answer = self::jobResource()->toArray($job);
            self::assertSame([str_replace('-', '_', $origin), str_replace('-', '_', $label)], [$answer['origin'], $answer['triggerSource']], $case);
        }
    }

    /** The job answer, for a task whose options name no library or connection. */
    private static function jobResource(): JobResource
    {
        $registry = new TaskRegistry();

        return new JobResource($registry, new OptionKeys(self::createStub(ReferenceDirectory::class), $registry, new ResultHandler(new SpyLogger())));
    }

    private static function job(string $origin, string $label): TaskJob
    {
        return self::assertSucceeded(TaskJob::fromRow(['id' => 7, 'task_key' => 'inspect', 'origin' => $origin, 'trigger_source' => $label]));
    }

    /** The Started By fact of the chat message the job's notification sends. */
    private static function chatStartedBy(string $type, TaskJob $job): ?string
    {
        $data = ['job' => self::jobResource()->toArray($job)];
        $chat = ChatNotification::fromEnvelope((string) json_encode(ChatDeliveryFactory::envelope($type, 'Done.', $data)), new AppAddress(self::createStub(Config::class)));
        self::assertNotNull($chat);
        $facts = array_filter($chat->facts, static fn(ChatFact $fact): bool => $fact->label === 'Started By');

        return array_values($facts)[0]->value ?? null;
    }

    /** Whether the worker's start of the job records a row on the Events page. */
    private function recordsStartRow(TaskJob $job): bool
    {
        $events = self::createStub(EventRecorder::class);
        $recorded = false;
        $events->method('record')->willReturnCallback(static function (EventType $type) use (&$recorded): void {
            $recorded = $type === EventType::TaskStarted;
        });
        new TaskRunEventRecorder($events, self::createStub(TaskEndNotifier::class), self::createStub(\App\Library\Paths\TitlePathResolver::class))->started($job->id, $job->origin, self::definition(), ['/gone/target']);

        return $recorded;
    }

    /** The finished Events row of a notable run, which names a background run's starter. */
    private function finishedRow(TaskJob $job): string
    {
        $events = $this->createMock(EventRecorder::class);
        $sentence = '';
        $events->expects($this->once())->method('record')->willReturnCallback(static function (EventType $type, string $message) use (&$sentence): void {
            $sentence = $message;
        });
        new TaskRunEventRecorder($events, self::createStub(TaskEndNotifier::class), self::createStub(\App\Library\Paths\TitlePathResolver::class))
            ->finished($job->id, $job->origin, self::definition(), 'completed', 'Done.', new SystemTaskOutcome('Done.'));

        return $sentence;
    }

    private static function definition(): TaskDefinition
    {
        $definition = self::createStub(TaskDefinition::class);
        $definition->method('getLabel')->willReturn('Inspect files');

        return $definition;
    }
}
