<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Config\Model\MediaKind;
use App\Config\Registry\LibraryRegistry;
use App\Core\Models\Result;
use App\Library\Files\MediaFileRepository;
use App\Library\Identity\EntryPartStacks;
use App\Library\Identity\FilmPartStacks;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\Identity\MediaItemIdentityResolver;
use App\Library\Identity\PartsReadAgain;
use App\Library\Identity\RenumberedItems;
use App\Library\Paths\MediaTypeClassifier;
use App\Library\Rename\RenamedNameFitter;
use App\Library\Scanner\EpisodeParser;
use App\Library\Scanner\FilmFileRoleParser;
use App\Library\Scanner\MediaKindEntryParsers;
use App\Library\Scanner\MediaPartParser;
use App\Library\Scanner\SeriesEntryParser;
use App\Library\ValueObjects\EntryNumbers;
use App\MetadataProvider\EpisodeMap\EpisodeMapRepository;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderMembers;
use App\MetadataProvider\EpisodeRename\EpisodeRenameOrders;
use App\MetadataProvider\EpisodeRename\EpisodeRenamePlanner;
use App\MetadataProvider\EpisodeRename\EpisodeRenameRepository;
use PHPUnit\Framework\MockObject\Stub;
use Tests\Support\MetadataProvider\FixedSearchMatchHolds;

/**
 * A series in the real schema with its files on disk, and an order to rename it to.
 *
 * {@see episode()} adds a file with the provider's episode the map is sure of, and {@see $order}
 * says where the order has each of the provider's episodes.
 */
abstract class EpisodeRenameDatabaseTest extends LibraryMutationDatabaseTest
{
    protected const string NOW = '2026-11-25 12:00:00';

    protected string $root;

    protected string $show;

    /** @var list<array{0: int, 1: int, 2: string, 3?: int}> Season, number, the provider's id, and the absolute number. */
    protected array $order = [];

    protected bool $absolute = false;

    /** The provider whose order the series is renamed to, whose episodes the map matches the files with. */
    protected string $service = 'themoviedb';

    /** The series the planner holds back as matched only by search, or null for none. */
    protected ?FixedSearchMatchHolds $searchMatchHolds = null;

    private int $next = 100;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = str_replace('\\', '/', (string) realpath(sys_get_temp_dir())) . '/order-' . bin2hex(random_bytes(5));
        $this->show = $this->root . '/Show';
        mkdir($this->show, 0o775, true);
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (2, 'plex-1', 'Plex', 'plex'), (3, 'tmdb-1', 'TMDB', 'themoviedb'), (4, 'sonarr-1', 'Sonarr', 'sonarr')");
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, release_year, created_at, updated_at) VALUES (1, 'Show', '{$this->show}', 'series', 2019, '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, episodes_fetched_at, episode_order, episode_order_request, created_at, updated_at)
            VALUES (1, 3, 'themoviedb', '9', 'search', '" . self::NOW . "', 'aired', 'aired', '" . self::NOW . "', '" . self::NOW . "')");
    }

    protected function tearDown(): void
    {
        $this->clear($this->root);
        parent::tearDown();
    }

    /**
     * Adds a file of one or more episodes and returns its path.
     *
     * @param list<int> $numbers
     * @param list<string> $ids The provider's episode each is, '' for none.
     */
    protected function episode(string $name, int $season, array $numbers, array $ids, string $state = 'sure', bool $onDisk = true): string
    {
        $path = $this->show . '/' . $name;
        if ($onDisk) {
            if (!is_dir(dirname($path))) {
                mkdir(dirname($path), 0o775, true);
            }
            file_put_contents($path, 'bytes of ' . $name);
        }
        $itemId = ++$this->next;
        $this->exec("INSERT OR IGNORE INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (1{$season}, 1, {$season}, '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at) VALUES ({$itemId}, 1, 'media', '" . self::NOW . "', '" . self::NOW . "')");
        foreach ($numbers as $index => $number) {
            $this->exec("INSERT OR IGNORE INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES ({$this->entryId($season, $number)}, 1{$season}, 1, {$number}, '" . self::NOW . "', '" . self::NOW . "')");
            $position = $index + 1;
            $this->exec("INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES ({$this->entryId($season, $number)}, {$itemId}, 1, {$position}, '" . self::NOW . "')");
            $id = $ids[$index] ?? '';
            if ($id !== '') {
                $this->exec("INSERT OR REPLACE INTO metadataprovider_entry_matches (media_entry_id, service, state, provider_id, created_at, updated_at)
                    VALUES ({$this->entryId($season, $number)}, '{$this->service}', '{$state}', '{$id}', '" . self::NOW . "', '" . self::NOW . "')");
            }
        }
        $file = basename($path);
        $this->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
            VALUES ({$itemId}, {$itemId}, '{$path}', '{$file}', 'mkv', 1, 1, '" . self::NOW . "')");

        return $path;
    }

    protected function entryId(int $season, int $number): int
    {
        return 10_000 * ($season + 1) + $number;
    }

    /** The seasons 2 and 1 of a show whose order is one season, and the order. */
    protected function twoSeasonsIntoOne(): void
    {
        foreach ([[1, 1], [1, 2], [2, 1], [2, 2]] as [$season, $number]) {
            $this->episode(sprintf('Season %02d/Show - S%02dE%02d - Title %d%d.mkv', $season, $season, $number, $season, $number), $season, [$number], ["e{$season}{$number}"]);
        }
        $this->order = [[1, 1, 'e11'], [1, 2, 'e12'], [1, 3, 'e21'], [1, 4, 'e22']];
    }

    private function parser(): SeriesEntryParser
    {
        $parser = self::createStub(SeriesEntryParser::class);
        $parser->method('parse')->willReturnCallback(function (string $path): EntryNumbers {
            $read = (new EpisodeParser('/S(?P<season>\d{1,4})E(?P<start>\d{1,4})-E(?P<end>\d{1,4})/i', $this->logger))->parse(basename($path));

            return new EntryNumbers($read->getSeason(), $read->getEpisodes(), $read->getAbsoluteNumbers());
        });

        return $parser;
    }

    protected function renumberedItems(): RenumberedItems
    {
        $libraries = self::createStub(LibraryRegistry::class);
        $libraries->method('getMediaKindForPath')->willReturn(MediaKind::Series);
        $identity = new MediaIdentityRepository($this->main, $this->logger, $this->factory);

        return new RenumberedItems(
            new MediaFileRepository($this->main, $this->logger, $this->factory),
            $identity,
            new MediaItemIdentityResolver(
                $identity,
                new MediaTypeClassifier($libraries),
                new MediaKindEntryParsers($this->parser()),
                new FilmFileRoleParser(),
                new FilmPartStacks($identity, new FilmFileRoleParser(), new MediaPartParser(), new PartsReadAgain($identity, new MediaPartParser(), $this->logger), $this->logger),
                new EntryPartStacks($identity, new MediaPartParser(), new PartsReadAgain($identity, new MediaPartParser(), $this->logger), $this->logger),
                $this->logger,
            ),
            $this->transaction,
            new \App\MediaProcessing\Subtitles\Checks\SubtitleCheckRepository($this->main, $this->logger, $this->factory),
        );
    }

    protected function planner(): EpisodeRenamePlanner
    {
        $parser = $this->parser();
        $fitter = self::createStub(RenamedNameFitter::class);
        $fitter->method('fit')->willReturnCallback(static fn(string $now, string $new): Result => strlen(basename($new)) > 200 ? Result::fileSystemFailure('255 bytes.') : Result::successWithString($new));

        return new EpisodeRenamePlanner($this->renameRepository(), $this->orders(), $this->map(), $parser, $fitter, FileTransferFactory::sameDevice(), $this->searchMatchHolds ?? FixedSearchMatchHolds::none());
    }

    protected function renameRepository(): EpisodeRenameRepository
    {
        return new EpisodeRenameRepository($this->main, $this->factory, $this->logger);
    }

    protected function map(): EpisodeMapRepository
    {
        return new EpisodeMapRepository($this->main, $this->logger, $this->factory);
    }

    protected function orders(): EpisodeRenameOrders&Stub
    {
        $orders = self::createStub(EpisodeRenameOrders::class);
        $orders->method('service')->willReturn('themoviedb');
        $orders->method('of')->willReturnCallback(fn(): Result => Result::successWithArray($this->order === []
            ? ['label' => '', 'members' => null, 'reason' => 'No order', 'service' => $this->service]
            : ['label' => $this->service === 'themoviedb' ? 'TMDB Aired' : 'TVDB Aired', 'reason' => '', 'service' => $this->service, 'members' => new EpisodeOrderMembers($this->absolute, array_map(static fn(array $member): array => [
                'season' => $member[0], 'number' => $member[1], 'absolute' => $member[3] ?? null, 'id' => $member[2], 'name' => '', 'date' => null,
            ], $this->order))]));

        return $orders;
    }

    /** @return array<string, string> What every file under the show holds, by its path below it. */
    protected function onDisk(): array
    {
        $held = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->show, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof \SplFileInfo && $file->isFile()) {
                $held[substr(str_replace('\\', '/', $file->getPathname()), strlen($this->show) + 1)] = (string) file_get_contents($file->getPathname());
            }
        }
        ksort($held);

        return $held;
    }

    private function clear(string $folder): void
    {
        foreach (is_dir($folder) ? new \FilesystemIterator($folder) : [] as $entry) {
            if ($entry instanceof \SplFileInfo) {
                $entry->isDir() ? $this->clear($entry->getPathname()) : unlink($entry->getPathname());
            }
        }
        if (is_dir($folder)) {
            rmdir($folder);
        }
    }
}
