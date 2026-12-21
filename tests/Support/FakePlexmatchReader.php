<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Connections\Registry\Connection;
use App\Core\Models\Result;
use App\MediaServer\Plexmatch\PlexmatchEpisode;
use App\MediaServer\Plexmatch\PlexmatchLibrary;
use App\MediaServer\Plexmatch\PlexmatchReader;
use App\MediaServer\Plexmatch\PlexmatchShow;

/**
 * A Plex server that reads a `.plexmatch` as Plex 1.43.3 does: a folder scan takes the lines, an
 * emptied file takes them back, and a file that is gone changes nothing.
 */
final class FakePlexmatchReader implements PlexmatchReader
{
    public bool $answers = true;

    /** @var null|\Closure(): void called after a scan */
    public ?\Closure $onScan = null;

    /** Whether a scan request is taken. */
    public bool $scans = true;

    public bool $readsNfo = false;

    public string $defaultOrder = 'tmdbAiring';

    public string $order = '';

    /** @var list<string> the folders of the server's library of series, as it names them */
    public array $locations = ['/data'];

    /** @var list<array{string, string}> more libraries of series, each its key and its order, over the same folders */
    public array $moreLibraries = [];

    /** Whether the server still holds the series. */
    public bool $holds = true;

    /** @var list<array{id: string, name: string, tmdb: string}> */
    public array $orders = [['id' => 'tmdbAiring', 'name' => 'The Movie Database (Aired)', 'tmdb' => 'aired']];

    /** @var list<string> the folders scanned */
    public array $scanned = [];

    /** @var array<string, string> the place each line gave its file, by path in the series folder */
    private array $hints = [];

    /** @var list<string> the numbers the server has an episode for */
    public array $known = [];

    /** @param (callable(string, array<string, string>): void)|null $afterScan Told the places after a scan, by the server's path. */
    public function __construct(private readonly string $localFolder, private readonly string $serverFolder, private $afterScan = null) {}

    public function types(): array
    {
        return ['plex'];
    }

    public function tmdbOrder(string $order): string
    {
        return match (true) {
            $order === 'tmdbAiring'                 => 'aired',
            str_starts_with($order, 'tmdbGroup-')   => substr($order, 10),
            default                                 => '',
        };
    }

    public function libraries(Connection $connection, string $baseUrl): Result
    {
        return $this->answers
            ? Result::successWithArray(['7' => new PlexmatchLibrary('7', 'TV', $this->readsNfo, $this->defaultOrder, $this->locations), ...array_combine(
                array_column($this->moreLibraries, 0),
                array_map(fn(array $one): PlexmatchLibrary => new PlexmatchLibrary($one[0], 'TV ' . $one[0], false, $one[1], $this->locations), $this->moreLibraries),
            )])
            : Result::dependencyFailure('No answer.');
    }

    public function show(Connection $connection, string $baseUrl, string $remoteId): Result
    {
        return match (true) {
            !$this->answers => Result::dependencyFailure('No answer.'),
            !$this->holds   => Result::success(),
            default         => Result::successWithObject(new PlexmatchShow($remoteId, '7', $this->order, $this->orders)),
        };
    }

    public function scanFolder(Connection $connection, string $baseUrl, string $libraryKey, string $serverFolder): Result
    {
        if (!$this->answers || !$this->scans) {
            return Result::dependencyFailure('No answer.');
        }
        $this->scanned[] = $libraryKey . ' ' . $serverFolder;
        $file = $this->localFolder . '/.plexmatch';
        if (is_file($file)) {
            $this->hints = [];
            foreach (explode("\n", (string) file_get_contents($file)) as $line) {
                if (preg_match('/^ep: S(\d+)E(\d+): (.+)$/', $line, $found) === 1) {
                    $this->hints[$found[3]] = (int) $found[1] . ':' . (int) $found[2];
                }
            }
        }
        if ($this->onScan !== null) {
            ($this->onScan)();
        }
        if ($this->afterScan !== null) {
            ($this->afterScan)($serverFolder, $this->places());
        }

        return Result::successWithBool(true);
    }

    public function episodes(Connection $connection, string $baseUrl, string $remoteId): Result
    {
        if (!$this->answers) {
            return Result::dependencyFailure('No answer.');
        }
        $episodes = [];
        foreach ($this->places() as $path => $place) {
            [$season, $number] = explode(':', $place);
            $episodes[$this->serverFolder . '/' . $path] = new PlexmatchEpisode((int) $season, (int) $number, $this->known === [] || in_array($place, $this->known, true));
        }

        return Result::successWithArray($episodes);
    }

    /** @return array<string, string> by path in the series folder */
    public function places(): array
    {
        $places = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->localFolder, \FilesystemIterator::SKIP_DOTS)) as $file) {
            $path = $file instanceof \SplFileInfo ? str_replace('\\', '/', substr($file->getPathname(), strlen($this->localFolder) + 1)) : '';
            if (str_ends_with($path, '.mkv')) {
                $own = preg_match('/S(\d+)E(\d+)/', $path, $found) === 1 ? (int) $found[1] . ':' . (int) $found[2] : '0:0';
                $places[$path] = $this->hints[$path] ?? $own;
            }
        }
        ksort($places);

        return $places;
    }
}
