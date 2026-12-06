<?php

declare(strict_types=1);

namespace Tests\Unit\Meta;

use App\Connections\Jellyfin\WatchHistory\JellyfinFamilyWatchHistory;
use App\Connections\Plex\EpisodeOrders\PlexMetadataClient;
use App\Connections\Plex\EpisodeOrders\PlexShowOrders;
use App\Connections\Plex\Plexmatch\PlexPlexmatchReader;
use App\Connections\Plex\WatchHistory\PlexAccountClient;
use App\Connections\Plex\WatchHistory\PlexWatchHistory;
use App\Connections\Registry\ConnectionPortRegistry;
use App\Connections\Servarr\Tags\ServarrRemoteTagGateway;
use App\MediaServer\WatchHistory\MediaServerWatchHistories;
use App\MediaServer\WatchHistory\MediaServerWatchHistory;
use App\MediaServer\WatchHistory\PutBack\WatchPutBackService;
use App\MediaServer\WatchHistory\WatchHistoryReach;
use App\MediaServer\WatchHistory\WatchHistoryRestorer;
use App\MediaServer\WatchHistory\WatchHistorySaver;
use App\MediaServer\WatchHistory\WatchHistoryServers;
use App\Web\Controllers\WatchHistoryController;
use App\Web\Services\SetEpisodeOrderPreview;
use PHPUnit\Framework\TestCase;

/**
 * No web request reads a media server once for each account, because such a read holds a web
 * worker for as long as the accounts take one after another: the Set Episode Order in Plex preview
 * of one series on a server with 64 accounts spent 24.7 seconds reading the series once for each,
 * and other pages waited for a worker meanwhile. CODING_STANDARDS "Expensive reads" has the rule:
 * such a read runs in a job or an action a person starts, never on a page load or a preview.
 *
 * A class is reached when a controller of the web pages or of the API takes it in its constructor,
 * or a class it takes does, and so on, the way the container builds them. A reached class may not
 * take a reader of every account's watch history in its constructor, nor ask one for an account's
 * marks, except the few {@see ALLOWED} names with the reason each reads no account's marks.
 */
final class RequestsReadNoAccountOneByOneTest extends TestCase
{
    /** The folders whose controllers serve the web pages and the API. */
    private const array CONTROLLER_FOLDERS = ['src/Web/Controllers', 'src/Web/Api/V1/Controllers'];

    /**
     * The classes that read a media server once for each account, or hold the readers that do.
     *
     * @var list<class-string>
     */
    private const array PER_ACCOUNT_READERS = [
        MediaServerWatchHistories::class,
        MediaServerWatchHistory::class,
        PlexWatchHistory::class,
        PlexAccountClient::class,
        JellyfinFamilyWatchHistory::class,
        WatchHistorySaver::class,
        WatchHistoryRestorer::class,
        WatchPutBackService::class,
    ];

    /**
     * The reached classes that take a reader of every account and read no account's marks, each with why.
     *
     * @var array<class-string, string>
     */
    private const array ALLOWED = [
        WatchHistoryController::class => 'lists the accounts of the one server a person picks in Save Watch History, one listing of the server, and starts the save and the restore as jobs',
        WatchHistoryServers::class    => 'asks only which kinds of connection keep watch history, and reads no server',
        WatchHistoryReach::class      => 'asks only which kinds of connection keep watch history, and reads no server',
    ];

    /**
     * The reached classes that call a method of {@see READS_AN_ACCOUNT} by name on something that
     * reads no account, with the one method each may call and why. Any other such call is refused,
     * and so is a reader taken in the constructor.
     *
     * @var array<class-string, array{method: string, why: string}>
     */
    private const array CALLS_NO_ACCOUNT = [
        PlexShowOrders::class          => ['method' => 'getAllLeaves', 'why' => "reads the episodes of one series once, with the server's own token and no account's"],
        PlexPlexmatchReader::class     => ['method' => 'getAllLeaves', 'why' => "reads the episodes of one series once, with the server's own token and no account's"],
        ServarrRemoteTagGateway::class => ['method' => 'readItems', 'why' => "reads the tags of Sonarr's and Radarr's own items, which hold no watch marks"],
    ];

    /** A source that asks a reader for an account's marks. */
    private const string READS_AN_ACCOUNT = '/->\s*(?:readSeries|readSeriesOfEach|readMarked|readItems|holdsSeries|getAllLeaves|getAllLeavesOfEach)\s*\(/';

    public function testNoWebRequestReadsTheAccountsOfAMediaServer(): void
    {
        $refused = [];
        foreach ($this->reachedClasses() as $class) {
            // A reader is what the others may not take, and it is reached only through one that is refused or allowed.
            if (!isset(self::ALLOWED[$class]) && !in_array($class, self::PER_ACCOUNT_READERS, true)) {
                array_push($refused, ...self::refusals($class, self::constructorTypes($class), $this->sourceOf($class)));
            }
        }

        self::assertSame([], $refused, "A web request reaches these per-account reads, which hold a web worker for as long as the accounts take. Move the read into a job or the action that needs it, read a few accounts at a time, and see CODING_STANDARDS \"Expensive reads\":\n" . implode("\n", $refused));
    }

    /**
     * The guard reads what it means to read: it reaches the classes the Watch History page and the
     * Set Episode Order in Plex dialog take, every name it allows is still reached, and a
     * per-account read put back into the preview is refused, as a reader taken in its constructor or
     * as a call.
     */
    public function testTheGuardRefusesAPerAccountReadPutBackIntoThePreview(): void
    {
        $reached = $this->reachedClasses();

        self::assertContains(SetEpisodeOrderPreview::class, $reached);
        foreach (array_keys(self::ALLOWED) as $class) {
            self::assertContains($class, $reached, 'a class no web request reaches any more leaves ALLOWED');
        }
        foreach (array_keys(self::CALLS_NO_ACCOUNT) as $class) {
            self::assertContains($class, $reached, 'a class no web request reaches any more leaves CALLS_NO_ACCOUNT');
        }
        $source = $this->sourceOf(SetEpisodeOrderPreview::class);
        self::assertSame([], self::refusals(SetEpisodeOrderPreview::class, self::constructorTypes(SetEpisodeOrderPreview::class), $source));

        $withReader = [...self::constructorTypes(SetEpisodeOrderPreview::class), MediaServerWatchHistories::class];
        self::assertSame([SetEpisodeOrderPreview::class . ' takes ' . MediaServerWatchHistories::class], self::refusals(SetEpisodeOrderPreview::class, $withReader, $source));

        $withCall = $source . "\n\$marks = \$history->readSeries(\$connection, \$baseUrl, \$account, [\$show->remoteId]);\n";
        self::assertSame([SetEpisodeOrderPreview::class . ' calls ->readSeries('], self::refusals(SetEpisodeOrderPreview::class, self::constructorTypes(SetEpisodeOrderPreview::class), $withCall));
    }

    /**
     * The guard reaches the classes a registry of connection ports holds, which the container fills
     * with every module's service, and those an interface names, because the preview reads a
     * series through the order service of the Plex module that a registry holds. A per-account
     * reader taken by that service is refused there as anywhere.
     */
    public function testTheGuardReachesTheServicesARegistryHoldsAndRefusesAReaderThere(): void
    {
        $reached = $this->reachedClasses();

        self::assertContains(PlexShowOrders::class, $reached, 'the order service of the Plex module, which the Set Episode Order in Plex preview reads a series through, is reached');
        self::assertContains(PlexMetadataClient::class, $reached);

        $source = $this->sourceOf(PlexShowOrders::class);
        self::assertSame([], self::refusals(PlexShowOrders::class, self::constructorTypes(PlexShowOrders::class), $source));
        self::assertSame(
            [PlexShowOrders::class . ' takes ' . PlexWatchHistory::class],
            self::refusals(PlexShowOrders::class, [...self::constructorTypes(PlexShowOrders::class), PlexWatchHistory::class], $source),
        );
        self::assertSame(
            [PlexShowOrders::class . ' calls ->readSeries('],
            self::refusals(PlexShowOrders::class, self::constructorTypes(PlexShowOrders::class), $source . "\n\$this->history->readSeries(\$connection, \$baseUrl, \$account, [\$show->remoteId]);\n"),
        );
    }

    /**
     * What makes a reached class a per-account read for a web request.
     *
     * @param list<string> $types The classes its constructor takes.
     * @return list<string>
     */
    private static function refusals(string $class, array $types, string $source): array
    {
        $refused = [];
        foreach (array_intersect($types, self::PER_ACCOUNT_READERS) as $reader) {
            $refused[] = $class . ' takes ' . $reader;
        }
        if (!in_array($class, self::PER_ACCOUNT_READERS, true) && preg_match_all(self::READS_AN_ACCOUNT, $source, $calls) > 0) {
            foreach (array_unique(array_map(static fn(string $call): string => (string) preg_replace('/\s+/', '', $call), $calls[0])) as $call) {
                if ($call !== '->' . (self::CALLS_NO_ACCOUNT[$class]['method'] ?? '') . '(') {
                    $refused[] = $class . ' calls ' . $call;
                }
            }
        }

        return $refused;
    }

    /** @return list<string> the classes and interfaces a class's constructor takes */
    private static function constructorTypes(string $class): array
    {
        self::assertTrue(class_exists($class));
        $types = [];
        foreach ((new \ReflectionClass($class))->getConstructor()?->getParameters() ?? [] as $parameter) {
            $type = $parameter->getType();
            foreach ($type instanceof \ReflectionUnionType ? $type->getTypes() : [$type] as $one) {
                if ($one instanceof \ReflectionNamedType && !$one->isBuiltin()) {
                    $types[] = $one->getName();
                }
            }
        }

        return $types;
    }

    /**
     * The concrete classes of the app the controllers reach through their constructors. A type that
     * is an interface or an abstract class reaches every class of the app that implements it, and a
     * registry of connection ports, which takes the services of every connection module as an
     * array the container fills, reaches every class that implements its port, because the
     * container builds them so. The walk stops at a per-account reader, which is refused where it
     * is taken.
     *
     * @return list<class-string>
     */
    private function reachedClasses(): array
    {
        $implementations = $this->implementations();
        $seen = [];
        $queue = $this->controllers();
        self::assertGreaterThan(100, count($queue));
        while ($queue !== []) {
            $class = array_shift($queue);
            if (isset($seen[$class])) {
                continue;
            }
            $seen[$class] = true;
            if (in_array($class, self::PER_ACCOUNT_READERS, true)) {
                continue;
            }
            $port = self::portOf($class);
            $names = [...self::constructorTypes($class), ...($port === null ? [] : [$port])];
            foreach ($names as $name) {
                if (!str_starts_with($name, 'App\\')) {
                    continue;
                }
                if (class_exists($name) && !(new \ReflectionClass($name))->isAbstract()) {
                    $queue[] = $name;
                } elseif (in_array($name, self::PER_ACCOUNT_READERS, true)) {
                    $seen[$name] = true;
                } else {
                    array_push($queue, ...($implementations[$name] ?? []));
                }
            }
        }

        return array_keys($seen);
    }

    /**
     * The port a registry of connection ports holds, as its `@extends ConnectionPortRegistry<Port>`
     * names it, or null for any other class.
     *
     * @param class-string $class
     */
    private static function portOf(string $class): ?string
    {
        $reflection = new \ReflectionClass($class);
        if (!$reflection->isSubclassOf(ConnectionPortRegistry::class) || preg_match('/@extends\s+ConnectionPortRegistry<(\w+)>/', (string) $reflection->getDocComment(), $port) !== 1) {
            return null;
        }
        $file = $reflection->getFileName();
        self::assertIsString($file);
        $imported = preg_match('/^use\s+([\w\\\\]+\\\\' . $port[1] . ');/m', (string) file_get_contents($file), $use) === 1 ? $use[1] : null;

        return $imported ?? $reflection->getNamespaceName() . '\\' . $port[1];
    }

    /**
     * Every concrete class of the app by each interface and parent class it has.
     *
     * @return array<string, list<class-string>>
     */
    private function implementations(): array
    {
        $root = dirname(__DIR__, 3) . '/src';
        $by = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            self::assertInstanceOf(\SplFileInfo::class, $file);
            $path = strtr($file->getPathname(), DIRECTORY_SEPARATOR, '/');
            $name = basename($path, '.php');
            // The views are templates, not classes, and a file that declares no class of its name holds none.
            if (!str_ends_with($path, '.php') || str_contains($path, '/Web/Views/') || preg_match('/^(?:final |abstract |readonly )*class ' . $name . '(?![A-Za-z0-9_])/m', (string) file_get_contents($path)) !== 1) {
                continue;
            }
            $class = 'App\\' . str_replace('/', '\\', substr($path, strlen($root) + 1, -4));
            if (!class_exists($class) || (new \ReflectionClass($class))->isAbstract()) {
                continue;
            }
            foreach ([...class_implements($class), ...class_parents($class)] as $type) {
                $by[$type][] = $class;
            }
        }

        return $by;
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
