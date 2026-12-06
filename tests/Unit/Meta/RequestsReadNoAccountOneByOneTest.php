<?php

declare(strict_types=1);

namespace Tests\Unit\Meta;

use App\Connections\Jellyfin\WatchHistory\JellyfinFamilyWatchHistory;
use App\Connections\Plex\WatchHistory\PlexAccountClient;
use App\Connections\Plex\WatchHistory\PlexWatchHistory;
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

    /** A source that asks a reader for an account's marks. */
    private const string READS_AN_ACCOUNT = '/->\s*(?:readSeries|readSeriesOfEach|readMarked|readItems|holdsSeries|getAllLeaves|getAllLeavesOfEach)\s*\(/';

    public function testNoWebRequestReadsTheAccountsOfAMediaServer(): void
    {
        $refused = [];
        foreach ($this->reachedClasses() as $class) {
            if (!isset(self::ALLOWED[$class])) {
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
        $source = $this->sourceOf(SetEpisodeOrderPreview::class);
        self::assertSame([], self::refusals(SetEpisodeOrderPreview::class, self::constructorTypes(SetEpisodeOrderPreview::class), $source));

        $withReader = [...self::constructorTypes(SetEpisodeOrderPreview::class), MediaServerWatchHistories::class];
        self::assertSame([SetEpisodeOrderPreview::class . ' takes ' . MediaServerWatchHistories::class], self::refusals(SetEpisodeOrderPreview::class, $withReader, $source));

        $withCall = $source . "\n\$marks = \$history->readSeries(\$connection, \$baseUrl, \$account, [\$show->remoteId]);\n";
        self::assertSame([SetEpisodeOrderPreview::class . ' calls ->readSeries('], self::refusals(SetEpisodeOrderPreview::class, self::constructorTypes(SetEpisodeOrderPreview::class), $withCall));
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
            foreach (array_unique($calls[0]) as $call) {
                $refused[] = $class . ' calls ' . preg_replace('/\s+/', '', $call);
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
            foreach (self::constructorTypes($class) as $name) {
                if (str_starts_with($name, 'App\\') && class_exists($name)) {
                    $queue[] = $name;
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
