<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Resolution;

use App\Config\Model\PathMapper;
use App\Connections\Servarr\Models\ServarrCatalog;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Connections\Servarr\Resolution\ServarrTitlesElsewhere;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\ResultHandler;
use App\Library\Identity\MediaIdentityRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\ProbeGuardFactory;
use Tests\Support\Logging\SpyLogger;

/**
 * Which titles Sonarr or Radarr has under another path, found by the ID of its metadata provider in
 * the list it already sent, and when nothing can be told.
 */
final class ServarrTitlesElsewhereTest extends TestCase
{
    /** @var array<int, array{tvdb: int|null, tmdb: int|null}> the IDs each title holds, by title */
    private array $stored = [];

    /** @var array<string, array{id: int, music: bool}> the titles Tabularr has, by path */
    private array $titles = [];

    private bool $readFails = false;

    /** @var array<string, int> the manager's own ID of each item of the last catalog, by path */
    private static array $itemIds = [];

    /** Sonarr finds a series by its TheTVDB ID, and the ID in the folder name wins over the one the title's sources agreed on. */
    public function testSonarrFindsASeriesByItsTheTvdbIdAndTheFolderNameWins(): void
    {
        $this->stored = [1 => ['tvdb' => 71, 'tmdb' => 5], 2 => ['tvdb' => 72, 'tmdb' => null], 3 => ['tvdb' => 999, 'tmdb' => null]];
        $catalog = self::catalog('tvdbId', [71 => '/tv/Kids/Bluey', 72 => '/tv/Kids/Peppa', 73 => '/tv/Kids/Hilda']);

        $found = $this->find(self::context('sonarr'), $catalog, [1 => '/media/Kids/Bluey', 2 => '/media/Kids/Peppa', 3 => '/media/Kids/Hilda {tvdb-73}', 4 => '/media/Kids/Moomin']);

        self::assertSame([1 => '/tv/Kids/Bluey', 2 => '/tv/Kids/Peppa', 3 => '/tv/Kids/Hilda'], $found);
    }

    /**
     * An ID that changed at the provider: a manager keeps the ID it added a film with, which is the
     * one its folder name holds, so a title whose sources agree on the provider's new ID is still
     * found by the ID in its folder name.
     */
    public function testATitleIsFoundByItsFolderIdAfterTheProviderGaveItAnother(): void
    {
        $this->stored = [1 => ['tvdb' => null, 'tmdb' => 777]];

        self::assertSame([1 => '/movies/Kids/Film (2001) {tmdb-100}'], $this->find(self::context('radarr'), self::catalog('tmdbId', [100 => '/movies/Kids/Film (2001) {tmdb-100}']), [1 => '/media/Kids/Film (2001) {tmdb-100}']));
    }

    /** A title whose ID the manager does not list is not in it, and a list of such titles is empty, which is not nothing. */
    public function testTitlesTheManagerDoesNotListAreNone(): void
    {
        $this->stored = [1 => ['tvdb' => null, 'tmdb' => 11]];

        self::assertSame([], $this->find(self::context('radarr'), self::catalog('tmdbId', [12 => '/movies/Other']), [1 => '/media/Movies/Film']));
    }

    /** Nothing can be told without an ID of the manager's metadata provider, for Lidarr, or after a failed read. */
    public function testNothingCanBeToldWithoutAnIdForLidarrOrAfterAFailedRead(): void
    {
        $catalog = self::catalog('tmdbId', [11 => '/movies/Film']);
        $this->stored = [1 => ['tvdb' => 11, 'tmdb' => null]];
        self::assertNull($this->find(self::context('radarr'), $catalog, [1 => '/media/Movies/Film']), 'A TheTVDB ID is no TMDB ID.');

        $this->stored = [1 => ['tvdb' => null, 'tmdb' => 11]];
        self::assertNull($this->find(self::context('lidarr'), $catalog, [1 => '/media/Music/Album']));

        $this->readFails = true;
        self::assertNull($this->find(self::context('radarr'), $catalog, [1 => '/media/Movies/Film']));
    }

    /** An item whose path the mapping leads to another title Tabularr has belongs to that title. */
    public function testAnItemOfAnotherTitleIsNoTitleUnderAnotherPath(): void
    {
        $this->stored = [1 => ['tvdb' => null, 'tmdb' => 11], 2 => ['tvdb' => null, 'tmdb' => 12]];
        $this->titles = ['/media/Movies/Film' => ['id' => 9, 'music' => false]];
        $mapper = new PathMapper([['remote' => '/movies', 'local' => '/media/Movies']]);

        $found = $this->find(self::context('radarr'), self::catalog('tmdbId', [11 => '/movies/Film', 12 => '/films/Other']), [1 => '/media/4K/Film', 2 => '/media/4K/Other'], $mapper);

        self::assertSame([2 => '/films/Other'], $found);
    }

    /**
     * On Windows a path rooted at `/`, as a Linux Sonarr or Radarr lists its folders, names no
     * folder of this machine without a path mapping: Windows reads it on the drive the process runs
     * from, where a library such as C:\media can hold a folder of that spelling. So it is never
     * taken for a folder the manager moved, and its titles are under another path. Off Windows the
     * disk's answer stands.
     */
    public function testOnWindowsAPathRootedAtTheSlashIsNoFolderOnDisk(): void
    {
        $this->stored = [1 => ['tvdb' => null, 'tmdb' => 11]];
        $catalog = self::catalog('tmdbId', [11 => '/media/Videos/Movies/Film']);
        $everyFolderThere = self::createStub(UnreachableRootGuard::class);
        $everyFolderThere->method('ask')->willReturnCallback(static fn(array $questions): array => array_fill(0, count($questions), true));

        self::assertSame([1 => '/media/Videos/Movies/Film'], $this->find(self::context('radarr'), $catalog, [1 => 'C:/media/Videos/Movies/Film'], guard: $everyFolderThere, platform: HostPlatform::Windows));
        self::assertSame([], $this->find(self::context('radarr'), $catalog, [1 => '/srv/Videos/Movies/Film'], guard: $everyFolderThere, platform: HostPlatform::Linux));
    }

    /**
     * @param array<int, string> $titles
     * @return array<int, string>|null
     */
    private function find(ServarrContext $context, ServarrCatalog $catalog, array $titles, ?PathMapper $mapper = null, ?UnreachableRootGuard $guard = null, ?HostPlatform $platform = null): ?array
    {
        $identities = self::createStub(MediaIdentityRepository::class);
        $identities->method('findProviderIdsOfTitles')->willReturnCallback(fn(): Result => $this->readFails ? Result::databaseFailure('locked') : Result::successWithArray($this->stored));
        $identities->method('findTitleIdentitiesByPaths')->willReturnCallback(fn(): Result => Result::successWithArray($this->titles));

        $found = (new ServarrTitlesElsewhere($identities, $guard ?? ProbeGuardFactory::probesEverything(), new ResultHandler(new SpyLogger()), $platform))
            ->find($context, $mapper ?? new PathMapper([]), $catalog, $titles);
        foreach ($found ?? [] as $titleId => $item) {
            self::assertSame(self::$itemIds[$item['path']] ?? 0, $item['id'], 'The manager\'s own ID of the item comes with its path.');
        }

        return $found === null ? null : array_map(static fn(array $item): string => $item['path'], $found);
    }

    /** @param array<int, string> $paths item paths by provider ID */
    private static function catalog(string $field, array $paths): ServarrCatalog
    {
        $items = [];
        foreach ($paths as $id => $path) {
            $items['key' . $id] = ['id' => 100 + $id, $field => $id, 'path' => $path];
        }
        self::$itemIds = array_combine(array_values($paths), array_map(static fn(int $id): int => 100 + $id, array_keys($paths)));

        return ServarrCatalog::fromItems($items);
    }

    private static function context(string $type): ServarrContext
    {
        $meta = ServarrTypeMeta::forType($type);
        if ($meta === null) {
            self::fail($type . ' has no Servarr type.');
        }

        return new ServarrContext($meta, '/media', 'http://' . $type . '.test', 'key', 1, 'Lab ' . ucfirst($type));
    }
}
