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
 * task it reaches one from must be marked, or listed with why it reads no connection. The walk stops at {@see \App\Tasks\Execution\TaskHandler} and at a
 * launcher, which start another task rather than read anything, and it cannot follow a list of
 * services the container hands in, so a task can read a connection the walk does not see. The
 * marker is then what holds it.
 */
final class TasksThatReadConnectionsTest extends TestCase
{
    /** Why a task that only adds files to the library reads no connection. */
    private const string FOLLOWS_A_FOLDER = 'it reads nothing for its own work, and only a file of a title folder the library does not hold has LiveFileRegistrar ask whether a title moved there, where no answer adds the file as a new one';

    /**
     * Why Write and Remove .plexmatch Files are not marked: the run reads Sonarr and the metadata
     * providers only for a series no library scan has read yet, as a scan would (`NewTitleReads`),
     * and Remove never does. A connection that does not answer there leaves the series without its
     * orders, which the run skips with its own reason, as it did before the reads.
     */
    private const string READS_A_NEW_SERIES = 'it reads Sonarr and the metadata providers only for a series no scan has read, as a scan would, and a connection that does not answer leaves that series skipped for its unread orders';

    /**
     * The tasks the walk reaches a connection's client from although they read none, each with why.
     */
    private const array READ_NONE = [
        \App\Tasks\System\BackupCopyRestoreSystemTask::class => self::FOLLOWS_A_FOLDER,
        \App\Tasks\System\FileRestoreSystemTask::class => self::FOLLOWS_A_FOLDER,
        \App\Tasks\User\Convert\EditTracks::class => self::FOLLOWS_A_FOLDER,
        \App\Tasks\User\Manage\AcceptStagedOutput::class => self::FOLLOWS_A_FOLDER,
        \App\Tasks\User\Manage\JoinVideoParts::class => self::FOLLOWS_A_FOLDER,
        \App\Tasks\User\Manage\SplitMultiEpisodeFile::class => self::FOLLOWS_A_FOLDER,
        \App\Tasks\User\Metadata\WritePlexmatchFiles::class => self::READS_A_NEW_SERIES,
        \App\Tasks\User\Metadata\RemovePlexmatchFiles::class => self::READS_A_NEW_SERIES,
        \App\Tasks\System\BackUpDatabaseSystemTask::class => 'a backup restores nothing, and the walk passes through the settings restore, which a restore task runs',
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

    public function testEveryTaskThatReachesAConnectionIsMarkedOrListedWithWhy(): void
    {
        $unseen = [];
        $stale = [];
        foreach (self::tasks() as $class) {
            $marked = (new ReflectionClass($class))->getAttributes(ReadsConnections::class) !== [];
            $listed = isset(self::READ_NONE[$class]);
            if ($marked && $listed) {
                $stale[] = $class;
            }
            if (!$marked && !$listed && $this->reachesAConnection($class)) {
                $unseen[] = $class;
            }
        }

        self::assertSame([], $unseen, 'A task that reaches a connection\'s client is marked with #[ReadsConnections], or listed in READ_NONE with why.');
        self::assertSame([], $stale, 'A marked task leaves the list.');
    }

    /**
     * A task listed as reading none is one the walk still reaches a connection's client from, so
     * the list holds only the tasks that need a reason, and a task whose last path to a client went
     * leaves it.
     */
    public function testATaskListedAsReadingNoneStillReachesAConnection(): void
    {
        $gone = array_values(array_filter(
            array_keys(self::READ_NONE),
            fn(string $class): bool => !$this->reachesAConnection($class),
        ));

        self::assertSame([], $gone);
    }

    /**
     * A system task that names the connections it could not read also says whether they are its only
     * problem, so Settings → Status does not count the run beside the row that names the connection.
     * A task over files says it through the batch engine, which asks
     * {@see \App\Tasks\Batch\Contracts\LeadsWithConnectionsNotReadInterface}.
     */
    public function testASystemTaskSaysWhenAnUnavailableConnectionIsItsOnlyProblem(): void
    {
        $silent = [];
        foreach (self::tasks() as $class) {
            $reflection = new ReflectionClass($class);
            if ($reflection->getAttributes(ReadsConnections::class) === [] || !$reflection->implementsInterface(\App\Tasks\Execution\Contracts\ExecutableTask::class)) {
                continue;
            }
            // It ends without errors whatever it could not read, because the next run reads it.
            if ($class === \App\Tasks\System\FinishMediaServerReadsSystemTask::class) {
                continue;
            }
            $source = (string) file_get_contents((string) $reflection->getFileName());
            if (!str_contains($source, 'onlyOutages')) {
                $silent[] = $class;
            }
        }

        self::assertSame([], $silent, 'The task hands `onlyOutages` to its SystemTaskOutcome, from ConnectionReach::onlyOutages().');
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
