<?php

declare(strict_types=1);

namespace Tests\Unit\Meta;

use App\Core\Database\Schema\TableChangeCounts;
use PHPUnit\Framework\TestCase;

/**
 * Every class a web request reaches that writes a table a stored count watches writes through the
 * kernel's own connection, so the stored counts that read the table are counted again before the
 * next page reads them.
 *
 * {@see \App\Core\Database\Changes\OwnWrites} learns what a request wrote from the statements run on
 * the connection {@see \App\Core\Database\MainDatabase} holds, with runtime.db attached to it. A write
 * through a connection a class opens itself is a commit of another connection, which leaves every
 * stored count that reads the table stale until a page counts it again, at once while no task run
 * runs and only when the running run ends otherwise. The tables are those
 * {@see TableChangeCounts::MAIN} and {@see TableChangeCounts::RUNTIME} watch.
 *
 * A class is reached when a controller of the web pages or of the API takes it in its constructor,
 * or a class it takes does, and so on, the way the container builds them. It writes a watched table
 * when its source holds an INSERT, an UPDATE, a DELETE, or a REPLACE of one, and it opens a
 * connection of its own when its source builds a `SqliteConnection`, an `SQLite3`, or a `PDO`, or it
 * takes the `SqliteConnectionFactory` that opens one.
 */
final class RequestWritersUseTheKernelConnectionTest extends TestCase
{
    /** The folders whose controllers serve the web pages and the API. */
    private const array CONTROLLER_FOLDERS = ['src/Web/Controllers', 'src/Web/Api/V1/Controllers'];

    /**
     * The writers that write a copy of the database, never the database a page reads, each with why.
     *
     * @var array<class-string, string>
     */
    private const array WRITE_A_COPY = [
        \App\Backup\SupportExport\SupportExportSanitizer::class => 'strips the credentials out of the copy a support export hands on',
    ];

    /** A source that opens an SQLite connection of its own. */
    private const string OPENS_A_CONNECTION = '/new\s+[\\\\\w]*\b(?:SqliteConnection|SQLite3|PDO)\s*\(|\bSqliteConnectionFactory\s+\$/';

    public function testEveryRequestWriterOfAWatchedTableUsesTheKernelConnection(): void
    {
        $ownConnection = [];
        foreach ($this->writersOfWatchedTables() as $class => $tables) {
            if (!isset(self::WRITE_A_COPY[$class]) && preg_match(self::OPENS_A_CONNECTION, $this->sourceOf($class)) === 1) {
                $ownConnection[] = $class . ' writes ' . implode(', ', $tables);
            }
        }

        self::assertSame([], $ownConnection, "These classes write a table a stored count watches for a web request through a connection they open themselves, so the counts that read it stay stale after the request. Write through MainDatabase's connection:\n" . implode("\n", $ownConnection));
    }

    /**
     * The guard reads what it means to read: the request writers it finds include the ones known
     * to write a watched table, and a class that opens its own connection is told apart.
     */
    public function testTheGuardFindsTheKnownWritersAndTheClassesThatOpenTheirOwnConnection(): void
    {
        $writers = $this->writersOfWatchedTables();

        self::assertArrayHasKey(\App\Library\Identity\MediaIdentityRepository::class, $writers);
        self::assertContains('media_titles', $writers[\App\Library\Identity\MediaIdentityRepository::class]);
        foreach (array_keys(self::WRITE_A_COPY) as $class) {
            self::assertArrayHasKey($class, $writers, 'a class that no longer writes a watched table for a request leaves WRITE_A_COPY');
        }
        self::assertArrayHasKey(\App\Connections\Registry\ConnectionRepository::class, $writers);
        self::assertGreaterThan(20, count($writers));
        self::assertSame(1, preg_match(self::OPENS_A_CONNECTION, $this->sourceOf(\App\Core\Database\StaleReadSnapshot::class)));
        self::assertSame(1, preg_match(self::OPENS_A_CONNECTION, $this->sourceOf(\App\Backup\BackupService::class)));
        self::assertSame(0, preg_match(self::OPENS_A_CONNECTION, $this->sourceOf(\App\Connections\Registry\ConnectionRepository::class)));
    }

    /**
     * The reached classes that write a watched table, each with the tables it writes.
     *
     * @return array<class-string, list<string>>
     */
    private function writersOfWatchedTables(): array
    {
        $tables = array_merge(array_keys(TableChangeCounts::MAIN), array_keys(TableChangeCounts::RUNTIME));
        $writes = '/\b(?:INSERT(?:\s+OR\s+\w+)?\s+INTO|REPLACE\s+INTO|UPDATE(?:\s+OR\s+\w+)?|DELETE\s+FROM)\s+(?:main\.|runtime\.)?["`]?(' . implode('|', array_map(static fn(string $table): string => preg_quote($table, '/'), $tables)) . ')\b/i';
        $writers = [];
        foreach ($this->reachedClasses() as $class) {
            if (preg_match_all($writes, $this->sourceOf($class), $matches) > 0) {
                $written = array_values(array_unique(array_map('strtolower', $matches[1])));
                sort($written);
                $writers[$class] = $written;
            }
        }
        ksort($writers);

        return $writers;
    }

    /**
     * The concrete classes of the app the controllers reach through their constructors.
     *
     * @return list<class-string>
     */
    private function reachedClasses(): array
    {
        $seen = [];
        $queue = $this->controllers();
        self::assertGreaterThan(100, count($queue));
        while ($queue !== []) {
            $class = array_shift($queue);
            if (isset($seen[$class])) {
                continue;
            }
            $seen[$class] = true;
            $constructor = (new \ReflectionClass($class))->getConstructor();
            foreach ($constructor?->getParameters() ?? [] as $parameter) {
                $type = $parameter->getType();
                $named = $type instanceof \ReflectionUnionType ? $type->getTypes() : [$type];
                foreach ($named as $one) {
                    if (!$one instanceof \ReflectionNamedType || $one->isBuiltin()) {
                        continue;
                    }
                    $name = $one->getName();
                    if (str_starts_with($name, 'App\\') && class_exists($name)) {
                        $queue[] = $name;
                    }
                }
            }
        }

        return array_keys($seen);
    }

    /** @return list<class-string> */
    private function controllers(): array
    {
        $root = dirname(__DIR__, 3);
        $controllers = [];
        foreach (self::CONTROLLER_FOLDERS as $folder) {
            $files = glob($root . '/' . $folder . '/*Controller.php');
            self::assertIsArray($files);
            foreach ($files as $file) {
                $class = 'App\\' . str_replace('/', '\\', substr($folder, 4)) . '\\' . basename($file, '.php');
                if (class_exists($class) && !(new \ReflectionClass($class))->isAbstract()) {
                    $controllers[] = $class;
                }
            }
        }

        return $controllers;
    }

    private function sourceOf(string $class): string
    {
        self::assertTrue(class_exists($class));
        $file = (new \ReflectionClass($class))->getFileName();
        self::assertIsString($file);

        return (string) file_get_contents($file);
    }
}
