<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks;

use App\Tasks\Contracts\ReadsConnections;
use App\Tasks\Contracts\Task;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionUnionType;

/**
 * Every task that reads a connection leads its message with the connections that did not answer,
 * as {@see \App\Connections\Registry\ConnectionsNotRead} words them, and asks a connection the
 * connection monitor holds unavailable nothing, which {@see ReadsConnections} marks.
 *
 * A task reaches a connection through services several layers down, so the test walks each
 * task's constructor, and the constructors of what it injects, to a connection's client, and a
 * task it reaches one from must be marked, waiting with the row of work that moves it, or listed with why it
 * reads no connection. The walk stops at {@see \App\Tasks\Execution\TaskHandler} and at a
 * launcher, which start another task rather than read anything, and it cannot follow a list of
 * services the container hands in, so a task can read a connection the walk does not see. The
 * marker is then what holds it.
 */
final class TasksThatReadConnectionsTest extends TestCase
{
    /**
     * The tasks that read a connection and do not go through ConnectionsNotRead yet, each with the
     * row of work that moves it. A task moved leaves this list for the marker.
     */
    private const array WAITING = [
        \App\Tasks\System\LibraryScanSystemTask::class => '482-CONNECTION-DOWN-MESSAGES-EVERY-TASK 1: the scan\'s closing line and its saved state',
        \App\Tasks\System\SetEpisodeOrderSystemTask::class => '482-CONNECTION-DOWN-MESSAGES-EVERY-TASK 3: the failure kind through the episode order writers',
        \App\Tasks\System\FinishRestoresSystemTask::class => '482-CONNECTION-DOWN-MESSAGES-EVERY-TASK 4: telling Sonarr, Radarr, or Lidarr about a change',
        \App\Tasks\User\Manage\AskConnectionsToRescan::class => '482-CONNECTION-DOWN-MESSAGES-EVERY-TASK 4: telling Sonarr, Radarr, or Lidarr about a change',
        \App\Tasks\User\Manage\CopyFiles::class => '482-CONNECTION-DOWN-MESSAGES-EVERY-TASK 4: telling Sonarr, Radarr, or Lidarr about a change',
        \App\Tasks\User\Manage\DeleteTitle::class => '482-CONNECTION-DOWN-MESSAGES-EVERY-TASK 4: telling Sonarr, Radarr, or Lidarr about a change',
        \App\Tasks\User\Manage\ImportFiles::class => '482-CONNECTION-DOWN-MESSAGES-EVERY-TASK 4: telling Sonarr, Radarr, or Lidarr about a change',
        \App\Tasks\User\Manage\MoveFiles::class => '482-CONNECTION-DOWN-MESSAGES-EVERY-TASK 4: telling Sonarr, Radarr, or Lidarr about a change',
        \App\Tasks\User\Manage\MoveToTrash::class => '482-CONNECTION-DOWN-MESSAGES-EVERY-TASK 4: telling Sonarr, Radarr, or Lidarr about a change',
        \App\Tasks\User\Manage\RenameFiles::class => '482-CONNECTION-DOWN-MESSAGES-EVERY-TASK 4: telling Sonarr, Radarr, or Lidarr about a change',
        \App\Tasks\User\Manage\UploadFiles::class => '482-CONNECTION-DOWN-MESSAGES-EVERY-TASK 4: telling Sonarr, Radarr, or Lidarr about a change',
        \App\Tasks\User\Rename\RenameFilesInMediaManager::class => '482-CONNECTION-DOWN-MESSAGES-EVERY-TASK 4: telling Sonarr, Radarr, or Lidarr about a change',
        \App\Tasks\User\Rename\RenameFromTemplate::class => '482-CONNECTION-DOWN-MESSAGES-EVERY-TASK 4: telling Sonarr, Radarr, or Lidarr about a change',
        \App\Tasks\User\Rename\RenameTemporaryEpisodeNames::class => '482-CONNECTION-DOWN-MESSAGES-EVERY-TASK 4: telling Sonarr, Radarr, or Lidarr about a change',
        \App\Tasks\User\Rename\RenameToEpisodeOrder::class => '482-CONNECTION-DOWN-MESSAGES-EVERY-TASK 4: telling Sonarr, Radarr, or Lidarr about a change',
        \App\Tasks\User\Rename\ShortenFilenames::class => '482-CONNECTION-DOWN-MESSAGES-EVERY-TASK 4: telling Sonarr, Radarr, or Lidarr about a change',
        \App\Tasks\User\Rename\SyncTitleFolderName::class => '482-CONNECTION-DOWN-MESSAGES-EVERY-TASK 4: telling Sonarr, Radarr, or Lidarr about a change',
        \App\Tasks\User\Subtitles\RenameSubtitles::class => '482-CONNECTION-DOWN-MESSAGES-EVERY-TASK 4: telling Sonarr, Radarr, or Lidarr about a change',
        \App\Tasks\User\Subtitles\UploadSubtitles::class => '482-CONNECTION-DOWN-MESSAGES-EVERY-TASK 4: telling Sonarr, Radarr, or Lidarr about a change',
        \App\Tasks\User\Find\FindUntrackedEpisodeFiles::class => '490-REVIEW-CONNECTIONS-AND-RESTART 2: a task that reads Sonarr, Radarr, or Lidarr itself',
        \App\Tasks\User\Find\FindUpgradableFormatScore::class => '490-REVIEW-CONNECTIONS-AND-RESTART 2: a task that reads Sonarr, Radarr, or Lidarr itself',
        \App\Tasks\User\Find\ShowCustomFormatScore::class => '490-REVIEW-CONNECTIONS-AND-RESTART 2: a task that reads Sonarr, Radarr, or Lidarr itself',
        \App\Tasks\User\Manage\AddReleaseGroupTags::class => '490-REVIEW-CONNECTIONS-AND-RESTART 2: a task that reads Sonarr, Radarr, or Lidarr itself',
        \App\Tasks\User\Manage\AddStreamingServiceTags::class => '490-REVIEW-CONNECTIONS-AND-RESTART 2: a task that reads Sonarr, Radarr, or Lidarr itself',
        \App\Tasks\User\Manage\UpdateMediaManagerFileLanguages::class => '490-REVIEW-CONNECTIONS-AND-RESTART 2: a task that reads Sonarr, Radarr, or Lidarr itself',
        \App\Tasks\User\Rename\TitleFolderReport::class => '490-REVIEW-CONNECTIONS-AND-RESTART 2: a task that reads Sonarr, Radarr, or Lidarr itself',
    ];

    /**
     * The tasks the walk reaches a connection's client from although they read none, each with why.
     */
    private const array READ_NONE = [
        \App\Tasks\System\BackUpDatabaseSystemTask::class => 'a backup restores nothing, and the walk passes through the settings restore, which a restore task runs',
        \App\Tasks\System\ChangeMediaLocationSystemTask::class => 'it rewrites stored paths and library settings, and a media server is read by the sync it starts',
        \App\Tasks\System\FileCleanupSystemTask::class => 'it reads the online presets, which are no connection',
        \App\Tasks\System\InstallUpdateSystemTask::class => 'it reads the update feed, which is no connection',
        \App\Tasks\System\UpdateCheckSystemTask::class => 'it reads the update feed, which is no connection',
        \App\Tasks\System\KeepAsOneTitleSystemTask::class => 'it changes stored titles, and a media server is read by the sync it starts',
        \App\Tasks\System\PurgeScannedDataSystemTask::class => 'it deletes stored rows, and a media server is read by the sync it starts',
    ];

    public function testEveryMarkedTaskGoesThroughConnectionsNotRead(): void
    {
        $missing = [];
        foreach (self::tasks() as $class) {
            $marks = (new ReflectionClass($class))->getAttributes(ReadsConnections::class);
            if ($marks === []) {
                continue;
            }
            $through = [$class, ...$marks[0]->newInstance()->through];
            $uses = array_filter($through, self::goesThroughConnectionsNotRead(...));
            if ($uses === []) {
                $missing[] = $class;
            }
        }

        self::assertSame([], $missing, 'A task marked as reading connections names those that did not answer through ConnectionsNotRead, in itself or in a class its marker names.');
    }

    /**
     * A task that holds a run's ConnectionsNotRead itself reads connections, so it carries the
     * marker, which a task the walk cannot follow keeps only so.
     */
    public function testEveryTaskThatGoesThroughConnectionsNotReadIsMarked(): void
    {
        $unmarked = array_values(array_filter(
            self::tasks(),
            static fn(string $class): bool => self::goesThroughConnectionsNotRead($class) && (new ReflectionClass($class))->getAttributes(ReadsConnections::class) === [],
        ));

        self::assertSame([], $unmarked, 'A task that names the connections it could not read is marked with #[ReadsConnections].');
    }

    public function testEveryTaskThatReachesAConnectionIsMarkedWaitingOrListedWithWhy(): void
    {
        $unseen = [];
        $stale = [];
        foreach (self::tasks() as $class) {
            $marked = (new ReflectionClass($class))->getAttributes(ReadsConnections::class) !== [];
            $listed = isset(self::WAITING[$class]) || isset(self::READ_NONE[$class]);
            if ($marked && $listed) {
                $stale[] = $class;
            }
            if (!$marked && !$listed && $this->reachesAConnection($class)) {
                $unseen[] = $class;
            }
        }

        self::assertSame([], $unseen, 'A task that reaches a connection\'s client is marked with #[ReadsConnections], or listed in WAITING with its row or in READ_NONE with why.');
        self::assertSame([], $stale, 'A marked task leaves the lists.');
    }

    /** A task waiting for its row that goes through ConnectionsNotRead now is marked and leaves the list. */
    public function testAWaitingTaskThatMovedLeavesTheList(): void
    {
        $moved = array_values(array_filter(
            array_keys(self::WAITING),
            self::goesThroughConnectionsNotRead(...),
        ));

        self::assertSame([], $moved);
    }

    /**
     * Whether the class holds a run's {@see \App\Connections\Registry\ConnectionsNotRead}, which it
     * names, or makes through {@see \App\Connections\Registry\ConnectionReach::notRead()}.
     *
     * @param class-string $class
     */
    private static function goesThroughConnectionsNotRead(string $class): bool
    {
        $source = (string) file_get_contents((string) (new ReflectionClass($class))->getFileName());

        return str_contains($source, 'ConnectionsNotRead') || str_contains($source, '->notRead()');
    }

    /**
     * Every task class under src/Tasks: a task registered with #[Task], and a system task, which
     * implements {@see \App\Tasks\Execution\Contracts\ExecutableTask} and is registered by its key.
     *
     * @return list<class-string>
     */
    private static function tasks(): array
    {
        $root = dirname(__DIR__, 3) . '/src/Tasks';
        $tasks = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $source = (string) file_get_contents($file->getPathname());
            if (!str_contains($source, '#[Task(') && !str_contains($source, 'implements ExecutableTask')) {
                continue;
            }
            $class = 'App\\Tasks\\' . str_replace(['/', '\\'], '\\', substr($file->getPathname(), strlen($root) + 1, -4));
            // The engine's adapters run a task and are none themselves.
            if (!class_exists($class) || str_starts_with($class, 'App\\Tasks\\Execution\\')) {
                continue;
            }
            $reflection = new ReflectionClass($class);
            if (!$reflection->isAbstract() && ($reflection->getAttributes(Task::class) !== [] || $reflection->implementsInterface(\App\Tasks\Execution\Contracts\ExecutableTask::class))) {
                $tasks[] = $class;
            }
        }
        sort($tasks);

        return $tasks;
    }

    /** @var array<string, bool> */
    private array $reaches = [];

    /** @var array<string, list<string>>|null the concrete classes of each interface and abstract class of src */
    private ?array $implementations = null;

    /** Whether the class's constructor, or one of what it injects, reaches a connection's client. */
    private function reachesAConnection(string $class, int $depth = 0): bool
    {
        if (isset($this->reaches[$class])) {
            return $this->reaches[$class];
        }
        if (self::isAConnectionClient($class)) {
            return $this->reaches[$class] = true;
        }
        if ($depth > 25 || !str_starts_with($class, 'App\\') || $class === \App\Tasks\Execution\TaskHandler::class || str_ends_with($class, 'Launcher')) {
            return $this->reaches[$class] = false;
        }
        $this->reaches[$class] = false;
        foreach ($this->dependenciesOf($class) as $dependency) {
            if ($this->reachesAConnection($dependency, $depth + 1)) {
                return $this->reaches[$class] = true;
            }
        }

        return false;
    }

    /** A client of a service a connection names, or the request helpers every client goes through. */
    private static function isAConnectionClient(string $class): bool
    {
        return preg_match('/^App\\\\Connections\\\\(?!Registry\\\\)[A-Za-z]+\\\\/', $class) === 1
            || in_array($class, [\App\Connections\Registry\ConnectionProbe::class, \App\Connections\Registry\ConnectionHttp::class], true);
    }

    /** @return list<string> */
    private function dependenciesOf(string $class): array
    {
        if (!class_exists($class) && !interface_exists($class)) {
            return [];
        }
        $reflection = new ReflectionClass($class);
        if ($reflection->isInterface() || $reflection->isAbstract()) {
            return $this->implementationsOf($class);
        }
        $types = [];
        foreach ($reflection->getConstructor()?->getParameters() ?? [] as $parameter) {
            $type = $parameter->getType();
            foreach ($type instanceof ReflectionUnionType ? $type->getTypes() : [$type] as $named) {
                if ($named instanceof ReflectionNamedType && !$named->isBuiltin()) {
                    $types[] = $named->getName();
                }
            }
        }

        return $types;
    }

    /** @return list<string> */
    private function implementationsOf(string $type): array
    {
        if ($this->implementations === null) {
            $this->implementations = [];
            $root = dirname(__DIR__, 3) . '/src';
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
                if (!$file instanceof \SplFileInfo) {
                    continue;
                }
                $path = str_replace('\\', '/', $file->getPathname());
                if ($file->getExtension() !== 'php' || str_contains($path, '/Views/')) {
                    continue;
                }
                $source = (string) file_get_contents($path);
                if (preg_match('/^(?:final |abstract |readonly )*class \w+/m', $source) !== 1) {
                    continue;
                }
                $class = 'App\\' . str_replace('/', '\\', substr($path, strlen($root) + 1, -4));
                if (!class_exists($class)) {
                    continue;
                }
                $reflection = new ReflectionClass($class);
                if ($reflection->isAbstract()) {
                    continue;
                }
                foreach ($reflection->getInterfaceNames() as $interface) {
                    $this->implementations[$interface][] = $class;
                }
                for ($parent = $reflection->getParentClass(); $parent !== false; $parent = $parent->getParentClass()) {
                    $this->implementations[$parent->getName()][] = $class;
                }
            }
        }

        return $this->implementations[$type] ?? [];
    }
}
