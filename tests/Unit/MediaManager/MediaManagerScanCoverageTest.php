<?php

declare(strict_types=1);

namespace Tests\Unit\MediaManager;

use App\Config\Config;
use App\Config\Model\MountMap;
use App\Connections\Registry\Connection;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\MountMapResolver;
use App\Core\Utils\ResultHandler;
use App\MediaManager\MediaManagerPathContexts;
use App\MediaManager\MediaManagerScanCoverage;
use App\MediaManager\Repositories\MediaManagerTitleRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\StubConnectionRegistry;

/**
 * A media manager is left out of a scan unless a library path over a scanned folder is assigned
 * to a usable connection of its type.
 */
final class MediaManagerScanCoverageTest extends TestCase
{
    private SpyLogger $logger;

    /** @var array<string, list<string>> the library paths assigned to each type */
    private array $assigned = [
        'radarr' => ['/media/Videos/Movies'],
        'sonarr' => ['/media/Series', '/media/Anime'],
        'lidarr' => ['/media/Music'],
    ];

    /** @var Result<int>|null what the title count answers, or null when nothing may count */
    private ?Result $count = null;

    protected function setUp(): void
    {
        $this->logger = new SpyLogger();
    }

    /**
     * A path lies over a folder that is it, inside it, or around it, so a scan of a season
     * folder, a title folder, a library path, and a folder above several all keep its manager.
     *
     * @param list<string> $folders
     * @param list<string> $leftOut
     */
    #[DataProvider('scans')]
    public function testAManagerIsKeptOnlyForAFolderItIsAssignedTo(array $folders, array $leftOut): void
    {
        self::assertSame($leftOut, $this->coverage()->typesLeftOut(['radarr', 'sonarr', 'lidarr'], $folders));
    }

    /** @return iterable<string, array{list<string>, list<string>}> */
    public static function scans(): iterable
    {
        yield 'a season folder' => [['/media/Series/Show (2020)/Season 01'], ['radarr', 'lidarr']];
        yield 'a file' => [['/media/Videos/Movies/A (2020)/A.mkv'], ['sonarr', 'lidarr']];
        yield 'a title folder of a second path' => [['/media/Anime/Show'], ['radarr', 'lidarr']];
        yield 'the library path' => [['/media/Music/'], ['radarr', 'sonarr']];
        yield 'a folder above one library path' => [['/media/Videos'], ['sonarr', 'lidarr']];
        yield 'a folder above several library paths' => [['/media'], []];
        yield 'the file system root' => [['/'], []];
        yield 'folders of two managers' => [['/media/Music/10cc', '/media/Videos/Movies/A (2020)'], ['sonarr']];
        yield 'a sibling that shares the prefix' => [['/media/Musical'], ['radarr', 'sonarr', 'lidarr']];
        yield 'a folder under no assigned path' => [['/media/Home'], ['radarr', 'sonarr', 'lidarr']];
        yield 'an unassigned folder beside an assigned one' => [['/media/Home', '/media/Music/10cc'], ['radarr', 'sonarr']];
        yield 'a blank folder' => [[' '], []];
        yield 'no folder' => [[], []];
    }

    /** A changed title path outside the scanned folders keeps the manager that would read it. */
    public function testAChangedTitlePathKeepsItsManager(): void
    {
        self::assertSame(
            ['radarr', 'lidarr'],
            $this->coverage()->typesLeftOut(['radarr', 'sonarr', 'lidarr'], ['/links/Show', '/media/Series/Show (2020)']),
        );
    }

    /** A folder spelled through a client mount is the server folder it maps to, in either direction. */
    public function testAClientMountSpellingIsMatched(): void
    {
        $coverage = $this->coverage(mounts: ['Z:' => '/media', '//nas/share' => '/media']);

        self::assertSame(['sonarr', 'lidarr'], $coverage->typesLeftOut(['radarr', 'sonarr', 'lidarr'], ['Z:\\Videos\\Movies\\A (2020)']));
        self::assertSame(['sonarr', 'lidarr'], $coverage->typesLeftOut(['radarr', 'sonarr', 'lidarr'], ['z:/videos/..', '//NAS/Share/Videos']));
        self::assertSame([], $coverage->typesLeftOut(['radarr', 'sonarr', 'lidarr'], ['Z:/']));
    }

    /** Names compare as the host compares them, so another letter case is one folder on Windows and macOS and two on Linux. */
    public function testAnotherLetterCaseIsMatchedWhereTheHostMatchesIt(): void
    {
        foreach ([HostPlatform::Windows, HostPlatform::MacOs] as $platform) {
            self::assertSame(['radarr', 'sonarr'], $this->coverage(platform: $platform)->typesLeftOut(['radarr', 'sonarr', 'lidarr'], ['/MEDIA/music/10cc']), $platform->name);
            self::assertSame(['sonarr', 'lidarr'], $this->coverage(platform: $platform)->typesLeftOut(['radarr', 'sonarr', 'lidarr'], ['/Media/VIDEOS']), $platform->name);
        }
        self::assertSame(['radarr', 'sonarr', 'lidarr'], $this->coverage(platform: HostPlatform::Linux)->typesLeftOut(['radarr', 'sonarr', 'lidarr'], ['/MEDIA/music/10cc']));
    }

    /** macOS finds a name in either Unicode form. */
    public function testADecomposedNameIsMatchedOnAMac(): void
    {
        $this->assigned = ['sonarr' => ["/media/S\u{00E9}ries"]];

        self::assertSame([], $this->coverage(platform: HostPlatform::MacOs)->typesLeftOut(['sonarr'], ["/media/Se\u{0301}ries/Show"]));
    }

    /** Paths assigned to different managers, one inside the other, each keep their own manager for the inner folder. */
    public function testNestedLibraryPathsKeepBothManagers(): void
    {
        $this->assigned = ['radarr' => ['/media'], 'lidarr' => ['/media/Music']];

        self::assertSame(['sonarr'], $this->coverage()->typesLeftOut(['radarr', 'sonarr', 'lidarr'], ['/media/Music/10cc']));
        self::assertSame(['sonarr', 'lidarr'], $this->coverage()->typesLeftOut(['radarr', 'sonarr', 'lidarr'], ['/media/Videos']));
    }

    /** Each left-out type is logged once at info with its connections, and a kept type is not. */
    public function testEachLeftOutManagerIsLoggedWithItsReason(): void
    {
        $coverage = $this->coverage([
            self::connection('radarr', 'Radarr Main'),
            self::connection('sonarr', 'Sonarr Main'),
            self::connection('sonarr', 'Sonarr 4K'),
        ]);

        self::assertSame(['sonarr'], $coverage->typesLeftOut(['radarr', 'sonarr'], ['/media/Videos/Movies/A']));
        self::assertSame(
            ['Sonarr takes no part in this scan, because no library path over the scanned folders is assigned to Sonarr Main, Sonarr 4K.'],
            $this->messagesAt(LogLevel::Info),
        );
        self::assertSame([], $this->messagesAt(LogLevel::Warning));
    }

    /** A type with no usable connection is not planned, so it is neither left out nor named. */
    public function testATypeWithNoUsableConnectionIsNotNamed(): void
    {
        self::assertSame([], $this->coverage([])->typesLeftOut(['radarr'], ['/media/Home']));
        self::assertSame([], $this->messagesAt(LogLevel::Info));
    }

    /** The warning is the sentence a pass that read nothing logs, with the titles in the location. */
    public function testTheWarningCountsTheTitlesInTheLocation(): void
    {
        $this->count = Result::successWithInt(3);

        $this->coverage()->warnNothingAssigned(['/media/Home']);

        self::assertSame(
            ['No Servarr data was read: all 3 title(s) in scope sit under a library path that is not assigned to a Sonarr, Radarr, or Lidarr connection that is enabled and holds its API key.'],
            $this->messagesAt(LogLevel::Warning),
        );
    }

    public function testALocationWithNoTitleWarnsOfNothing(): void
    {
        $this->count = Result::successWithInt(0);

        $this->coverage()->warnNothingAssigned(['/media/Home']);

        self::assertSame([], $this->messagesAt(LogLevel::Warning));
    }

    /**
     * @param list<Connection>|null $connections
     * @param array<string, string> $mounts
     */
    private function coverage(?array $connections = null, array $mounts = [], HostPlatform $platform = HostPlatform::Linux): MediaManagerScanCoverage
    {
        $registry = $connections === null ? StubConnectionRegistry::withTypes('radarr', 'sonarr', 'lidarr') : StubConnectionRegistry::of($connections);
        $contexts = self::createStub(MediaManagerPathContexts::class);
        $contexts->method('libraryPathsOf')->willReturnCallback(fn(string $type): array => $this->assigned[$type] ?? []);
        $config = self::createStub(Config::class);
        $config->method('getMountMap')->willReturn(new MountMap($mounts));
        $titles = $this->createMock(MediaManagerTitleRepository::class);
        $titles->expects($this->count === null ? self::never() : self::once())->method('countTitlesOver')
            ->with(['/media/Home'])->willReturn($this->count ?? Result::successWithInt(0));

        return new MediaManagerScanCoverage(
            $registry->providers(),
            $contexts,
            new MountMapResolver($config, $this->logger),
            $titles,
            new ResultHandler($this->logger),
            $this->logger,
            $platform,
        );
    }

    private static function connection(string $type, string $name): Connection
    {
        return new Connection(strtolower(str_replace(' ', '_', $name)), $name, $type, true, $type . '.lab', 1, false, '', 'key', '');
    }

    /** @return list<string> */
    private function messagesAt(LogLevel $level): array
    {
        $lines = [];
        foreach ($this->logger->entries as $entry) {
            if ($entry['level'] === $level && is_string($entry['message'])) {
                $lines[] = $entry['message'];
            }
        }

        return $lines;
    }
}
