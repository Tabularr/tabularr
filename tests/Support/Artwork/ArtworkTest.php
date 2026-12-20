<?php

declare(strict_types=1);

namespace Tests\Support\Artwork;

use App\Config\Config;
use App\Config\Model\MediaKind;
use App\Config\SettingsRegistry;
use App\Connections\Jellyfin\Cover\JellyfinFamilyArtworkClient;
use App\Connections\Jellyfin\Cover\JellyfinFamilyArtworkSource;
use App\Connections\Plex\Cover\PlexArtworkClient;
use App\Connections\Plex\Cover\PlexArtworkSource;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRepository;
use App\Connections\Servarr\Cover\ServarrArtworkSource;
use App\Connections\Servarr\Cover\ServarrCoverClient;
use App\Connections\Tmdb\TmdbArtwork;
use App\Connections\Tmdb\TmdbModule;
use App\Connections\Tvdb\TvdbArtwork;
use App\Connections\Tvdb\TvdbModule;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Files\FileTransfer;
use App\Core\Files\LongNamePolicy;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Http\HttpClient;
use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\ResultHandler;
use App\Library\Artwork\ArtworkExporter;
use App\Library\Artwork\ArtworkSourceRepository;
use App\Library\Artwork\FolderCoverReader;
use App\Library\Artwork\ProviderArtworkSources;
use App\Library\Artwork\TitleArtworkFactsReader;
use App\Library\Artwork\TitleArtworkResolver;
use App\Library\Artwork\TitleSourceOrder;
use App\Library\Cleanup\TrashPathProvider;
use App\Library\Files\MediaFileRepository;
use App\Library\Merge\MetadataSourcePrecedence;
use App\Library\MetadataChoices\MetadataChoiceResolver;
use App\Library\MetadataChoices\TitleMetadataChoiceRepository;
use App\Library\Paths\TitlePathResolver;
use App\Library\Scanner\FilmFileRoleParser;
use App\MediaManager\MediaManagerArtworkSources;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaServer\MediaServerArtworkSources;
use App\MediaServer\Repositories\MediaServerSweepRepository;
use App\MetadataProvider\MetadataProviderArtworkRegistry;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\User\Metadata\ExportArtwork;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLongNameConfig;
use Tests\Support\Files\ProbeGuardFactory;
use Tests\Support\FileTransferFactory;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\RunOptionsFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\TitleTagPolicyFixture;
use Tests\Support\ToolPaths;

/** Builds the real artwork walk and file writer over disposable SQLite and HTTP responses. */
abstract class ArtworkTest extends TestCase
{
    use CreatesTemporaryDirectories;
    /** The titles the test holds back as matched only by search, or null for none. */
    protected ?\Tests\Support\MetadataProvider\FixedSearchMatchHolds $searchMatchHolds = null;

    /** The safety policies of a test that has one, set before the subject is built. */
    protected ?\App\Library\TitleTags\TitleTagPolicyService $titleTagPolicies = null;

    public const string PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+j2i8AAAAASUVORK5CYII=';
    public const string JPEG = '/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////2wBDAf//////////////////////////////////////////////////////////////////////////////////////wAARCAABAAEDASIAAhEBAxEB/8QAFQABAQAAAAAAAAAAAAAAAAAAAAX/xAAUEAEAAAAAAAAAAAAAAAAAAAAA/9oADAMBAAIQAxAAAAF//8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABBQJ//8QAFBEBAAAAAAAAAAAAAAAAAAAAAP/aAAgBAwEBPwF//8QAFBEBAAAAAAAAAAAAAAAAAAAAAP/aAAgBAgEBPwF//8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQAGPwJ//8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPyF//9oADAMBAAIAAwAAABD/xAAUEQEAAAAAAAAAAAAAAAAAAAAA/9oACAEDAQE/EB//xAAUEQEAAAAAAAAAAAAAAAAAAAAA/9oACAECAQE/EB//xAAUEAEAAAAAAAAAAAAAAAAAAAAA/9oACAEBAAE/EB//2Q==';

    protected SqliteConnection $db;
    protected MainDatabase&Stub $main;
    protected SpyLogger $logger;
    protected ResultHandler $results;
    protected ArtworkSourceRepository $sources;
    protected TitleArtworkResolver $resolver;
    protected ProviderArtworkSources $providerSources;
    protected TitleSourceOrder $titleOrder;
    protected TitleArtworkFactsReader $facts;
    protected TitlePathResolver&Stub $paths;
    protected TaskRunOptions $options;
    protected string $root;
    protected string $title;
    /** @var list<string> */
    protected array $requests = [];
    /** @var list<list<string>> */
    protected array $requestHeaders = [];
    /** @var list<string> */
    protected array $precedence = ['plex', 'jellyfin', 'emby', 'servarr', 'mediainfo'];
    /** @var array<string, Connection> */
    protected array $connections = [];
    /** @var (\Closure(string, list<string>): array{ok: bool, status: int, body: string, error: string|null, errno: int, content_type: string, headers?: array<string, string>})|null */
    protected ?\Closure $response = null;
    protected ?LongNamePolicy $namePolicy = null;
    /** The bytes ffmpeg copies out of a music file's embedded cover, or null for a run that fails. */
    protected ?string $embeddedCover = null;
    /** @var list<string> The commands ffmpeg was run with. */
    protected array $ffmpegRuns = [];
    /** What ffmpeg writes when it copies no cover, by default what it writes for a file that holds no picture. */
    protected string $ffmpegError = "Stream map '0:v:0' matches no streams.";
    /** Whether ffmpeg starts at all, which it does not where it is missing. */
    protected bool $ffmpegStarts = true;

    /** The clock the album cover reader measures its waits on. */
    protected \Tests\Support\Clock\SettableMonotonicClock $readerClock;
    /** Whether the ffmpeg run reaches its time limit, as one on a share that stopped answering does. */
    protected bool $ffmpegTimesOut = false;
    /** Whether the cover ffmpeg copies out is over the size limit, so the run is ended. */
    protected bool $ffmpegOutputTooLarge = false;
    /** The guard every question about an album's files goes through, see {@see silenceTheAlbumFolder()}. */
    protected UnreachableRootGuard $rootGuard;

    #[\Override]
    protected function setUp(): void
    {
        $this->root = $this->createTemporaryDirectory('artwork-export');
        $this->title = $this->root . '/Title';
        mkdir($this->title);
        $this->db = new SqliteConnection(':memory:');
        foreach ([
            'media_titles (id INTEGER PRIMARY KEY, title_path TEXT, kind TEXT)',
            'mediamanager_titles (media_title_id INTEGER, remote_id TEXT, artist_remote_id TEXT, connection_id INTEGER, artwork_flags INTEGER)',
            'mediaserver_titles (id INTEGER PRIMARY KEY, media_title_id INTEGER, remote_id TEXT, artist_remote_id TEXT, connection_id INTEGER, service TEXT, remote_library_id TEXT, library_type TEXT, artwork_flags INTEGER, remote_updated_at TEXT, matched_another_work INTEGER NOT NULL DEFAULT 0)',
            'mediaserver_volumes (id INTEGER PRIMARY KEY, media_volume_id INTEGER, remote_id TEXT, connection_id INTEGER, service TEXT, remote_library_id TEXT)',
            'connections (id INTEGER PRIMARY KEY, config_key TEXT, type TEXT, deleted_at TEXT, enabled INTEGER NOT NULL DEFAULT 1)',
            'metadataprovider_titles (media_title_id INTEGER, connection_id INTEGER, poster_path TEXT, backdrop_path TEXT, banner_path TEXT, artwork_flags INTEGER, fetched_at TEXT)',
            'media_files (id INTEGER PRIMARY KEY, media_item_id INTEGER, file_path TEXT, filename TEXT, edge_hash TEXT, file_size INTEGER, file_mtime INTEGER, deleted_at TEXT)',
            'media_items (id INTEGER PRIMARY KEY, media_title_id INTEGER)',
            'mediainfo_music_tags (media_file_id INTEGER, cover INTEGER)',
            'media_entry_items (media_item_id INTEGER, media_entry_id INTEGER, position INTEGER)',
            'media_entries (id INTEGER PRIMARY KEY, media_volume_id INTEGER, number INTEGER, media_title_id INTEGER)',
            'media_volumes (id INTEGER PRIMARY KEY, number INTEGER, media_title_id INTEGER)',
        ] as $table) {
            self::assertTrue($this->db->exec('CREATE TABLE ' . $table));
        }
        self::assertTrue($this->db->exec(CurrentSchema::titleMetadataChoicesDdl()));
        $this->main = self::createStub(MainDatabase::class);
        $this->main->method('getDb')->willReturn($this->db);
        $this->logger = new SpyLogger();
        $this->results = new ResultHandler($this->logger);
        $factory = new SqliteRunnerFactory();
        $this->sources = new ArtworkSourceRepository($this->main, $factory, $this->logger);
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('getConnection')->willReturnCallback(fn(string $key): ?Connection => $this->connections[$key] ?? null);
        $registry->method('buildConnectionBaseUrl')->willReturnCallback(static fn(Connection $connection): string => 'http://' . $connection->address);
        $precedence = self::createStub(MetadataSourcePrecedence::class);
        $precedence->method('resolveValues')->willReturnCallback(fn(): array => $this->precedence);
        $http = self::createStub(HttpClient::class);
        $http->method('get')->willReturnCallback(function (string $url, array $headers = []): array {
            $this->requests[] = $url;
            $sent = array_values(array_filter($headers, is_string(...)));
            $this->requestHeaders[] = $sent;
            return $this->response === null ? self::http(200, base64_decode(self::PNG)) : ($this->response)($url, $sent);
        });
        $this->resolver = new TitleArtworkResolver(
            $this->logger,
            $registry,
            new ConnectionRepository($this->main, $factory, $this->logger, new MediaServerSweepRepository($this->main, $factory, $this->logger), new \App\Connections\Registry\ConnectionDataClearRepository($this->main, $this->logger, $factory)),
            new MediaManagerArtworkSources(array_fill_keys(['sonarr', 'radarr', 'lidarr'], new ServarrArtworkSource(new ServarrCoverClient($http)))),
            new MediaServerArtworkSources(['plex' => new PlexArtworkSource(new PlexArtworkClient($http, new \Tests\Support\Logging\SpyLogger())), ...array_fill_keys(['jellyfin', 'emby'], new JellyfinFamilyArtworkSource(new JellyfinFamilyArtworkClient($http, new \Tests\Support\Logging\SpyLogger())))]),
            new MetadataProviderArtworkRegistry([TmdbModule::TYPE => new TmdbArtwork($http), TvdbModule::TYPE => new TvdbArtwork($http)]),
            $this->sources,
            $this->providerSources = new ProviderArtworkSources($this->sources, $registry, $order = new TitleSourceOrder($precedence, new MetadataChoiceResolver(new TitleMetadataChoiceRepository($this->main, $this->logger, $factory), self::createStub(Config::class), new \App\Library\MetadataChoices\LibraryPathChoices(\Tests\Support\Config\FixedLibraryRegistry::of([]))), $this->results)),
            $this->titleOrder = $order,
            $this->facts = new TitleArtworkFactsReader($this->sources, $this->providerSources, $order),
            $this->results,
            new FolderCoverReader($this->ffmpeg(), ToolPaths::offPath(), $this->results, $this->logger, $this->rootGuard = ProbeGuardFactory::probesEverything(), \Tests\Support\ToolAvailabilityFactory::configured(['ffmpeg' => $this->ffmpegProgram()]), $this->readerClock = new \Tests\Support\Clock\SettableMonotonicClock()),
        );
        $this->paths = self::createStub(TitlePathResolver::class);
        $this->paths->method('getTitlePath')->willReturnCallback(fn(string $path): string => $this->title);
        $this->paths->method('extractSeasonFolder')->willReturnCallback(static function (string $path): ?string {
            preg_match_all('#/(Season\s*\d+|Specials)(?=/)#i', $path, $matches);
            return $matches[1] === [] ? null : end($matches[1]);
        });
        $this->options = new TaskRunOptions();
        $this->options->initialize(ExportArtwork::DEFAULTS);
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->db->close();
    }

    /** The path the tests' ffmpeg is configured at, a file of its own until a test takes it away. */
    private function ffmpegProgram(): string
    {
        $path = $this->root . '/tools/ffmpeg';
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
            file_put_contents($path, 'ffmpeg');
            chmod($path, 0755);
        }

        return $path;
    }

    /** Takes the configured ffmpeg away, as an uninstalled one is. */
    protected function takeFfmpegAway(): void
    {
        unlink($this->ffmpegProgram());
    }

    /** An ffmpeg that answers {@see $embeddedCover} and records each command it was run with. */
    private function ffmpeg(): CommandRunner
    {
        $runner = self::createStub(CommandRunner::class);
        // Clearing the output forgets how the run ended too, as the real runner does.
        $ended = false;
        $runner->method('clearOutput')->willReturnCallback(static function () use (&$ended): void {
            $ended = false;
        });
        $runner->method('run')->willReturnCallback(function (CommandLine $command) use (&$ended): Result {
            $this->ffmpegRuns[] = implode(' ', $command->argv());
            $ended = true;

            return $this->embeddedCover === null || !$this->ffmpegStarts || $this->ffmpegTimesOut || $this->ffmpegOutputTooLarge ? Result::commandFailure('ffmpeg failed: ' . $this->ffmpegError) : Result::success();
        });
        $runner->method('stdout')->willReturnCallback(fn(): string => $this->embeddedCover ?? '');
        $runner->method('stderr')->willReturnCallback(fn(): string => $this->embeddedCover === null ? $this->ffmpegError : '');
        $runner->method('programRan')->willReturnCallback(fn(): bool => $this->ffmpegStarts && !$this->ffmpegTimesOut && !$this->ffmpegOutputTooLarge);
        $runner->method('outputLimitReached')->willReturnCallback(function () use (&$ended): bool {
            return $ended && $this->ffmpegOutputTooLarge;
        });
        $runner->method('timedOut')->willReturnCallback(fn(): bool => $this->ffmpegTimesOut);

        return $runner;
    }

    /**
     * Makes the album folder give no answer, as a share whose server went silent gives none, so the
     * guard asks nothing about its files until {@see answerFromTheAlbumFolderAgain()}.
     */
    protected function silenceTheAlbumFolder(): void
    {
        $this->rootGuard->recordChildProbe($this->title . '/cover.jpg', SettingsRegistry::UNREACHABLE_ROOT_SLOW_PROBE_MS + 1);
        self::assertFalse($this->rootGuard->shouldProbe($this->title . '/cover.jpg'));
    }

    protected function answerFromTheAlbumFolderAgain(): void
    {
        $this->rootGuard->retryNow([$this->title . '/cover.jpg']);
    }

    /**
     * A file of title 1, an album's cover image or music file, with the cover flag MediaInfo
     * records for it.
     */
    protected function seedAlbumFile(int $id, string $relative, ?int $cover = null, string $stamp = 'edge'): string
    {
        $path = $this->title . '/' . $relative;
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        if (!is_file($path)) {
            file_put_contents($path, 'file');
        }
        self::assertTrue($this->db->exec('INSERT OR IGNORE INTO media_items (id, media_title_id) VALUES (1, 1)'));
        $statement = $this->db->prepare('INSERT OR REPLACE INTO media_files (id, media_item_id, file_path, filename, edge_hash, file_size, file_mtime) VALUES (:id, 1, :path, :name, :stamp, 4, 1)');
        self::assertNotFalse($statement);
        $statement->bindValue(':id', $id, SQLITE3_INTEGER);
        $statement->bindValue(':path', $path, SQLITE3_TEXT);
        $statement->bindValue(':name', basename($path), SQLITE3_TEXT);
        $statement->bindValue(':stamp', $stamp, SQLITE3_TEXT);
        $result = $statement->execute();
        self::assertNotFalse($result);
        $result->finalize();
        $statement->close();
        if ($cover !== null) {
            self::assertTrue($this->db->exec('INSERT INTO mediainfo_music_tags (media_file_id, cover) VALUES (' . $id . ', ' . $cover . ')'));
        }

        return $path;
    }

    protected function seedTitle(MediaKind $kind = MediaKind::Movie): void
    {
        $statement = $this->db->prepare('INSERT OR REPLACE INTO media_titles VALUES (1, :path, :kind)');
        self::assertNotFalse($statement);
        $statement->bindValue(':path', $this->title, SQLITE3_TEXT);
        $statement->bindValue(':kind', $kind->titleKind(), SQLITE3_TEXT);
        $result = $statement->execute();
        self::assertNotFalse($result);
        $result->finalize();
        $statement->close();
    }

    protected function link(string $type, int $connectionId = 1, ?int $flags = null, string $remoteId = '50', string $name = ''): void
    {
        $key = 'connection_' . $connectionId;
        $this->connections[$key] = new Connection($key, $name, $type, true, $type . '.test', 80, false, '', 'token', '');
        $statement = $this->db->prepare('INSERT OR REPLACE INTO connections (id, config_key, type) VALUES (:id, :key, :type)');
        self::assertNotFalse($statement);
        $statement->bindValue(':id', $connectionId, SQLITE3_INTEGER);
        $statement->bindValue(':key', $key, SQLITE3_TEXT);
        $statement->bindValue(':type', $type, SQLITE3_TEXT);
        $result = $statement->execute();
        self::assertNotFalse($result);
        $result->finalize();
        $statement->close();
        $table = in_array($type, ['sonarr', 'radarr', 'lidarr'], true) ? 'mediamanager_titles' : 'mediaserver_titles';
        $sql = $table === 'mediamanager_titles'
            ? 'INSERT INTO mediamanager_titles (media_title_id, remote_id, connection_id, artwork_flags) VALUES (1, :remote, :connection, :flags)'
            : 'INSERT INTO mediaserver_titles (media_title_id, remote_id, connection_id, service, remote_library_id, library_type, artwork_flags) VALUES (1, :remote, :connection, :service, \'1\', \'movie\', :flags)';
        $statement = $this->db->prepare($sql);
        self::assertNotFalse($statement);
        $statement->bindValue(':remote', $remoteId, SQLITE3_TEXT);
        $statement->bindValue(':connection', $connectionId, SQLITE3_INTEGER);
        $statement->bindValue(':flags', $flags, $flags === null ? SQLITE3_NULL : SQLITE3_INTEGER);
        if ($table !== 'mediamanager_titles') {
            $statement->bindValue(':service', $type, SQLITE3_TEXT);
        }
        $result = $statement->execute();
        self::assertNotFalse($result);
        $result->finalize();
        $statement->close();
    }

    /** @return array{ok: bool, status: int, body: string, error: string|null, errno: int, content_type: string} */
    protected static function http(int $status, string $body = '', string $type = 'image/png'): array
    {
        return ['ok' => $status === 200, 'status' => $status, 'body' => $body, 'error' => null, 'errno' => 0, 'content_type' => $type];
    }

    protected function exporter(?FileTransfer $transfer = null, bool $trashFailure = false): ArtworkExporter
    {
        $trash = self::createStub(TrashPathProvider::class);
        $trash->method('getTrashFile')->willReturnCallback(fn(string $path): Result => $trashFailure ? Result::fileSystemFailure('Trash unavailable') : Result::successWithString($this->root . '/trash/' . basename($path) . '.trashed'));
        return new ArtworkExporter($this->resolver, $this->sources, new MediaFileRepository($this->main, $this->logger, new SqliteRunnerFactory()), $this->paths, $transfer ?? FileTransferFactory::sameDevice(), $trash, $this->results, new ByteFormatter(), $this->namePolicy ?? FixedLongNameConfig::policy(), new FilmFileRoleParser(), $this->titleTagPolicies ?? TitleTagPolicyFixture::unprotected());
    }

    protected function task(bool $dryRun = false, ?FileTransfer $transfer = null, bool $trashFailure = false): ExportArtwork
    {
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn(RunOptionsFactory::with(['dry_run' => $dryRun]));
        return new ExportArtwork($config, $this->logger, $this->results, $this->paths, $this->exporter($transfer, $trashFailure), $this->options, $this->searchMatchHolds ?? \Tests\Support\MetadataProvider\FixedSearchMatchHolds::none());
    }

    protected function video(string $name = 'Movie.mkv', int $id = 1): TaskRunFile
    {
        $path = $this->title . '/' . $name;
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, 'video');
        $file = new TaskRunFile($path);
        $file->setDbIdentityResolver(static fn(): array => ['media_file_id' => $id, 'media_entry_ids' => [], 'title_path' => dirname($path)]);
        return $file;
    }
}
