<?php

declare(strict_types=1);

namespace Tests\Integration\Library\Scanner;

use App\Core\Process\ProcessEnvironment;
use App\Core\Process\ProcessIdentity;
use App\Core\Process\ProcessPresence;
use App\Core\Utils\Cast;
use App\Core\Utils\PathNormalizer;
use App\Library\Watch\WatchEventMapper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SQLite3;
use Tests\Support\Library\ConfigJsonLibraries;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * After any sequence of changes on disk, a plain scan, a targeted scan, and the watch scans
 * the watcher's events lead to end with the rows a scan of a fresh database finds.
 *
 * Each case draws a seeded sequence of creates, moves, renames, replacements, deletes, copies,
 * letter case changes, odd modification times, and a library folder that goes away for a step and
 * comes back, scans after each step through `bin/run.php` as a person or the watcher would, and
 * then scans the final tree into a second data root. The live rows of the two must match: path,
 * size, time, edge hash, library, title folder, item kind, part, and episode numbers. A file no
 * step touched must keep its row, through a step its library folder was away too.
 *
 * Every title gets a tag and a metadata choice as a person makes them, when a scan first finds
 * it. No step may remove a title, a tag, or a choice, because only a purge a person confirms
 * removes them.
 *
 * In watch mode a file is also replaced by one of the same size with the same modified second,
 * which the watch scan catches by reading the edge hash of each file its events named. A plain or
 * a targeted scan takes such a file as unchanged by design, so those modes leave it out, and no
 * library folder goes away in the step that replaced one of its files that way.
 * `TABULARR_SCAN_PROPERTY_SEEDS` runs more seeds per mode.
 */
final class ScanConvergencePropertyTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const int STEPS = 4;
    private const int CHANGES_PER_STEP = 3;

    private string $media = '';
    private string $tv = '';
    private string $movies = '';
    private int $shows = 0;
    private int $films = 0;
    /** @var list<string> */
    private array $log = [];
    /** The folder outside every library that an away library folder waits in. */
    private string $awayFolder = '';
    /** @var array<string, string> Each library folder that is away, by the place it waits at. */
    private array $away = [];
    /** @var array<int, string> The folder of each title a person's tag and choice were put on, by title id. */
    private array $personsWork = [];
    /** @var list<string> The files this step replaced by one of the same size and modified second. */
    private array $replacedUnseen = [];

    /** @return iterable<string, array{string, int}> */
    public static function sequences(): iterable
    {
        $seeds = max(1, (int) (getenv('TABULARR_SCAN_PROPERTY_SEEDS') ?: 1));
        foreach (['plain', 'targeted', 'watch'] as $offset => $mode) {
            for ($i = 0; $i < $seeds; $i++) {
                $seed = 1000 + $offset * 100 + $i;
                yield $mode . ' seed ' . $seed => [$mode, $seed];
            }
        }
    }

    #[DataProvider('sequences')]
    public function testEverySequenceEndsWithTheRowsOfAFreshScan(string $mode, int $seed): void
    {
        mt_srand($seed);
        $root = $this->createTemporaryDirectory('scan-convergence');
        $this->media = $root . '/media';
        $this->tv = $this->media . '/TV';
        $this->movies = $this->media . '/Movies';
        $this->awayFolder = $root . '/away';
        $this->away = [];
        $this->personsWork = [];
        mkdir($this->tv, 0777, true);
        mkdir($this->movies, 0777, true);
        for ($i = 0; $i < 3; $i++) {
            $this->newShow();
            $this->newFilm();
        }

        $incremental = $root . '/incremental';
        $this->writeConfig($incremental);
        $this->scan($incremental, []);
        $personsLosses = $this->personsLosses($incremental, 'the first scan');

        $changes = $this->changes($mode);
        $names = array_keys($changes);
        $touched = [];
        $identityLosses = [];
        for ($step = 1; $step <= self::STEPS; $step++) {
            // A folder that came back is scanned whole: the watcher queues one watch scan of a
            // watched folder that returns, and a person who scans folders scans that one.
            $cameBack = $mode === 'plain' ? [] : $this->bringBackWhatIsAway();
            $this->bringBackWhatIsAway();
            $this->replacedUnseen = [];
            $before = $this->liveIds($incremental);
            $events = [];
            for ($k = 0; $k < self::CHANGES_PER_STEP; $k++) {
                for ($try = 0; $try < 10; $try++) {
                    $name = $names[mt_rand(0, count($names) - 1)];
                    $paths = $changes[$name]();
                    if ($paths !== null) {
                        $this->log[] = 'step ' . $step . ': ' . $name . ' ' . implode(' -> ', array_map($this->relative(...), $paths));
                        $events = [...$events, ...$paths];
                        break;
                    }
                }
            }
            clearstatcache();
            $touched = [...$touched, ...$events];
            $targets = array_values(array_unique([...$this->targetsFor($mode, $events), ...array_filter($cameBack, is_dir(...))]));
            if ($mode === 'watch') {
                $this->launchWatchScan($incremental, $targets, $events);
            } else {
                $this->scan($incremental, $targets);
            }

            foreach ($before as $path => $id) {
                if (!$this->isUnder($path, $touched) && ($this->liveIds($incremental)[$path] ?? null) !== $id) {
                    $identityLosses[] = 'step ' . $step . ': ' . $this->relative($path) . ' lost row ' . $id;
                }
            }
            $personsLosses = [...$personsLosses, ...$this->personsLosses($incremental, 'step ' . $step)];
        }
        if ($this->away !== []) {
            $this->bringBackWhatIsAway();
            $this->scan($incremental, []);
            $personsLosses = [...$personsLosses, ...$this->personsLosses($incremental, 'the scan after the last folder came back')];
        }

        $fresh = $root . '/fresh';
        $this->writeConfig($fresh);
        $this->scan($fresh, []);

        $have = $this->liveRows($incremental);
        $want = $this->liveRows($fresh);
        $differences = [];
        foreach (array_unique([...array_keys($have), ...array_keys($want)]) as $path) {
            if (($have[$path] ?? null) !== ($want[$path] ?? null)) {
                $differences[] = $path . "\n  after the sequence: " . ($have[$path] ?? 'no live row')
                    . "\n  fresh scan:         " . ($want[$path] ?? 'no live row');
            }
        }
        $story = implode("\n", $this->log);
        self::assertSame([], $differences, "The rows differ from a fresh scan after:\n" . $story);
        self::assertSame([], $identityLosses, "A file no step touched lost its row after:\n" . $story);
        self::assertSame([], $personsLosses, "A title, or a tag or a choice a person made on one, was removed after:\n" . $story);
        self::assertNotSame([], $want, 'the fresh scan found no file, so nothing was compared');
        self::assertNotSame([], $this->personsWork, 'no title held a tag and a choice, so nothing was guarded');
    }

    /** @return array<string, \Closure(): ?list<string>> each change, answering the paths it changed or null when it cannot apply */
    private function changes(string $mode): array
    {
        $sameSizeAndTime = $mode !== 'watch' ? [] : [
            'replace a file with one of the same size and modified second' => function (): ?array {
                $file = $this->pick($this->files($this->media));
                $size = $file === null ? false : filesize($file);
                $mtime = $file === null ? false : filemtime($file);
                if ($file === null || $size === false || $mtime === false || $size === 0) {
                    return null;
                }
                $bytes = '';
                while (strlen($bytes) < $size) {
                    $bytes .= pack('N', mt_rand());
                }
                file_put_contents($file, substr($bytes, 0, $size));
                touch($file, $mtime);
                $this->replacedUnseen[] = $file;

                return [$file];
            },
        ];

        return $sameSizeAndTime + [
            'add an episode' => function (): ?array {
                $season = $this->pick($this->folders($this->tv, 2));
                if ($season === null) {
                    return null;
                }
                $path = $season . '/' . $this->episodeName(basename(dirname($season)), $this->seasonOf($season), mt_rand(4, 40));
                return file_exists($path) ? null : [$this->put($path)];
            },
            'delete a file' => function (): ?array {
                $file = $this->pick($this->files($this->media));
                return $file === null || !unlink($file) ? null : [$file];
            },
            'rename a file' => function (): ?array {
                $file = $this->pick($this->files($this->media));
                $to = $file === null ? '' : (string) preg_replace('/\.mkv$/', ' Proper.mkv', $file);
                return $file === null || file_exists($to) ? null : $this->move($file, $to);
            },
            'move an episode to another season' => function (): ?array {
                $file = $this->pick($this->files($this->tv));
                if ($file === null) {
                    return null;
                }
                $other = $this->pick(array_values(array_filter($this->folders(dirname($file, 2), 1), static fn(string $s): bool => $s !== dirname($file))));
                return $other === null || file_exists($other . '/' . basename($file)) ? null : $this->move($file, $other . '/' . basename($file));
            },
            'move an episode to another show' => function (): ?array {
                $file = $this->pick($this->files($this->tv));
                $season = $this->pick($this->folders($this->tv, 2));
                if ($file === null || $season === null || dirname($file, 2) === dirname($season)) {
                    return null;
                }
                $to = $season . '/' . $this->episodeName(basename(dirname($season)), 1, mt_rand(41, 90));
                return file_exists($to) ? null : $this->move($file, $to);
            },
            'replace a file with one of another size' => function (): ?array {
                $file = $this->pick($this->files($this->media));
                return $file === null || !unlink($file) ? null : [$this->put($file)];
            },
            'delete a season' => function (): ?array {
                $season = $this->pick($this->folders($this->tv, 2));
                if ($season === null) {
                    return null;
                }
                array_map(unlink(...), $this->files($season));
                return rmdir($season) ? [$season] : null;
            },
            'rename a show folder' => function (): ?array {
                $show = $this->pick($this->folders($this->tv, 1));
                $to = $show === null ? '' : dirname($show) . '/' . preg_replace('/ \((\d{4})\)$/', ' Redux ($1)', basename($show));
                return $show === null || file_exists($to) ? null : $this->move($show, $to);
            },
            'rename a film folder' => function (): ?array {
                $film = $this->pick($this->folders($this->movies, 1));
                $to = $film === null ? '' : dirname($film) . '/The ' . basename($film);
                return $film === null || file_exists($to) ? null : $this->move($film, $to);
            },
            'change the letter case of a file' => function (): ?array {
                $file = $this->pick($this->files($this->media));
                return $file === null ? null : $this->move($file, dirname($file) . '/' . $this->otherCase(basename($file)));
            },
            'change the letter case of a folder' => function (): ?array {
                $folder = $this->pick([...$this->folders($this->tv, 1), ...$this->folders($this->tv, 2), ...$this->folders($this->movies, 1)]);
                return $folder === null ? null : $this->move($folder, dirname($folder) . '/' . $this->otherCase(basename($folder)));
            },
            'swap two file names' => function (): ?array {
                $first = $this->pick($this->files($this->media));
                $second = $this->pick($this->files($this->media));
                if ($first === null || $second === null || $first === $second) {
                    return null;
                }
                rename($first, $first . '.swap');
                rename($second, $first);
                rename($first . '.swap', $second);
                return [$first, $second, $first . '.swap'];
            },
            'copy a file' => function (): ?array {
                $file = $this->pick($this->files($this->tv));
                $season = $this->pick($this->folders($this->tv, 2));
                if ($file === null || $season === null) {
                    return null;
                }
                $to = $season . '/' . $this->episodeName(basename(dirname($season)), 3, mt_rand(41, 90));
                if (file_exists($to) || !copy($file, $to)) {
                    return null;
                }
                touch($to, (int) filemtime($file));
                return [$to];
            },
            'take a library folder away' => function (): ?array {
                $library = $this->pick([$this->tv, $this->movies]);
                $title = $library === null ? null : $this->pick($this->folders($library, 1));
                // A file replaced by one of the same size and second is caught only by the watch scan
                // its event named it to. A folder that goes before that scan reads it takes the name
                // with it, and the scan of the folder that came back takes the file as unchanged.
                if ($library === null || $title === null || $this->away !== [] || $this->isUnderAny($this->replacedUnseen, $library)) {
                    return null;
                }
                // The scan this step runs is aimed at one title of the folder that went, as a
                // watch event or a person's scan of that title is, or at every library.
                $waitsAt = $this->awayFolder . '/' . basename($library);
                $this->move($library, $waitsAt);
                $this->away[$waitsAt] = $library;

                return [$title];
            },
            // A folder that is away takes no new title, because writing into the place it left makes another folder.
            'add a show' => fn(): ?array => is_dir($this->tv) ? [$this->newShow()] : null,
            'add a film' => fn(): ?array => is_dir($this->movies) ? [$this->newFilm()] : null,
            'move a file away and back' => function (): ?array {
                $file = $this->pick($this->files($this->media));
                return $file === null ? null : [...$this->move($file, $file . '.away'), ...$this->move($file . '.away', $file)];
            },
            'date a file a year ahead' => function (): ?array {
                $file = $this->pick($this->files($this->media));
                return $file === null || !touch($file, time() + 400 * 86400) ? null : [$file];
            },
            'date a file 1970' => function (): ?array {
                $file = $this->pick($this->files($this->media));
                return $file === null || !touch($file, 0) ? null : [$file];
            },
        ];
    }

    /**
     * The folders a scan of this mode is given: none for a plain scan of every library, the
     * nearest folder still on disk for a person's targeted scan, and the title folder the
     * watcher maps each event to.
     *
     * @param list<string> $events
     * @return list<string>
     */
    private function targetsFor(string $mode, array $events): array
    {
        $folders = [];
        foreach ($events as $event) {
            if ($mode !== 'plain' && $this->isUnder($event, array_values($this->away))) {
                $folders[$event] = true;
                continue;
            }
            if ($mode === 'watch') {
                $folder = WatchEventMapper::mapToScanFolder($event, [
                    ['path' => $this->tv, 'title_depth' => 1],
                    ['path' => $this->movies, 'title_depth' => 1],
                ]);
            } elseif ($mode === 'targeted') {
                $folder = is_dir($event) ? $event : dirname($event);
                while (!is_dir($folder) && strlen($folder) > strlen($this->media)) {
                    $folder = dirname($folder);
                }
            } else {
                return [];
            }
            if ($folder !== null) {
                $folders[$folder] = true;
            }
        }

        return array_keys($folders);
    }

    /** @param list<string> $directories None scans every library. */
    private function scan(string $dataRoot, array $directories): void
    {
        $environment = ProcessEnvironment::forChild(['TABULARR_DATA_DIR' => $dataRoot, 'TABULARR_DB_PATH' => '']);
        self::assertTrue($environment->isSuccess(), $environment->getMessage());
        $command = [PHP_BINARY, dirname(__DIR__, 4) . '/bin/run.php', '--run', 'library-scan'];
        if ($directories === []) {
            $command = [...$command, '--option', 'run_all=true'];
        }
        foreach ($directories as $directory) {
            $command = [...$command, '--dir', $directory];
        }
        $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $environment->getValue());
        self::assertIsResource($process);
        fclose($pipes[0]);
        $output = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), $output . "\n" . implode("\n", $this->log));
        $this->awaitLaunchedJobs($dataRoot);
    }

    /**
     * Launches the watch scan of these folders as the watcher does, naming the files the events
     * named, and waits for it and what it queues.
     *
     * @param list<string> $folders
     * @param list<string> $events
     */
    private function launchWatchScan(string $dataRoot, array $folders, array $events): void
    {
        $environment = ProcessEnvironment::forChild(['TABULARR_DATA_DIR' => $dataRoot, 'TABULARR_DB_PATH' => '']);
        self::assertTrue($environment->isSuccess(), $environment->getMessage());
        $input = json_encode(['folders' => $folders, 'files' => $events], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $command = [PHP_BINARY, dirname(__DIR__, 3) . '/Support/Scanner/launch_watch_scan.php', $input];
        $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $environment->getValue());
        self::assertIsResource($process);
        fclose($pipes[0]);
        $output = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), $output . "\n" . implode("\n", $this->log));
        $this->awaitLaunchedJobs($dataRoot);
    }

    /**
     * A scan that adds a title queues Update Library Statistics, which holds the database until it ends.
     * Each worker is asked for by its start mark too, because Windows soon gives the number of one that
     * ended to another process.
     */
    private function awaitLaunchedJobs(string $dataRoot): void
    {
        $deadline = microtime(true) + 60;
        do {
            $database = $this->open($dataRoot);
            $running = $database->querySingle('SELECT COUNT(*) FROM jobs WHERE finished_at IS NULL');
            $workers = $database->query('SELECT worker_pid, worker_start_mark FROM jobs WHERE worker_pid IS NOT NULL');
            self::assertNotFalse($workers);
            $alive = false;
            while (($row = $workers->fetchArray(SQLITE3_NUM)) !== false) {
                $alive = $alive || (new ProcessIdentity(Cast::toInt($row[0]), Cast::toString($row[1])))->presence() !== ProcessPresence::Gone;
            }
            $workers->finalize();
            $database->close();
            if ($running === 0 && !$alive) {
                return;
            }
            usleep(100_000);
        } while (microtime(true) < $deadline);
        self::fail('A job a scan launched was still running after 60 seconds.');
    }

    /** @return array<string, string> each live row by its path below the media folder */
    private function liveRows(string $dataRoot): array
    {
        $database = $this->open($dataRoot);
        $result = $database->query(
            "SELECT f.file_path, f.file_size, f.file_mtime, hex(f.edge_hash) AS edge_hash, l.name AS library,
                    t.title_path, i.kind, i.part_number,
                    (SELECT group_concat(v.number || 'x' || e.number, ',') FROM media_entry_items ei
                        JOIN media_entries e ON e.id = ei.media_entry_id
                        JOIN media_volumes v ON v.id = e.media_volume_id
                        WHERE ei.media_item_id = i.id) AS entries
               FROM media_files f
               LEFT JOIN libraries l ON l.id = f.library_id
               LEFT JOIN media_items i ON i.id = f.media_item_id
               LEFT JOIN media_titles t ON t.id = i.media_title_id
              WHERE f.deleted_at IS NULL",
        );
        self::assertNotFalse($result);
        $rows = [];
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $path = $this->relative(Cast::toString($row['file_path']));
            $rows[$path] = sprintf(
                'size %s, time %s, edge hash %s, library %s, title %s, %s part %s, entries %s%s',
                Cast::toString($row['file_size']),
                Cast::toString($row['file_mtime']),
                Cast::toString($row['edge_hash']),
                Cast::toString($row['library']),
                $this->relative(Cast::toString($row['title_path'])),
                Cast::toString($row['kind']),
                Cast::toString($row['part_number']),
                Cast::toString($row['entries']),
                isset($rows[$path]) ? ', and a second live row at this path' : '',
            );
        }
        $result->finalize();
        $database->close();
        ksort($rows, SORT_STRING);

        return $rows;
    }

    /** @return array<string, int> each live row's id by its path */
    private function liveIds(string $dataRoot): array
    {
        $database = $this->open($dataRoot);
        $result = $database->query('SELECT id, file_path FROM media_files WHERE deleted_at IS NULL');
        self::assertNotFalse($result);
        $ids = [];
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $ids[Cast::toString($row['file_path'])] = Cast::toInt($row['id']);
        }
        $result->finalize();
        $database->close();

        return $ids;
    }

    /**
     * Puts each library folder that is away back where its library names it.
     *
     * @return list<string> The library folders that came back.
     */
    private function bringBackWhatIsAway(): array
    {
        $cameBack = array_values($this->away);
        foreach ($this->away as $waitsAt => $library) {
            self::assertTrue(rename($waitsAt, $library), 'could not bring back ' . $library);
            $this->log[] = 'back: ' . $this->relative($library);
        }
        $this->away = [];
        clearstatcache();

        return $cameBack;
    }

    /**
     * Gives each title that holds none a manual tag and a metadata choice, as a person makes
     * them, and answers what was removed since the last look: a title, or a tag or a choice of one.
     *
     * @return list<string>
     */
    private function personsLosses(string $dataRoot, string $after): array
    {
        $database = new SQLite3($dataRoot . '/databases/tabularr.db', SQLITE3_OPEN_READWRITE);
        $database->busyTimeout(10_000);
        $now = gmdate('Y-m-d H:i:s');
        self::assertTrue($database->exec(
            "INSERT OR IGNORE INTO tags (id, tag_key, label, label_normalized, created_at, updated_at) VALUES (1, 'mine', 'Mine', 'mine', '{$now}', '{$now}')",
        ), $database->lastErrorMsg());

        $result = $database->query(
            'SELECT t.id, t.title_path,
                    (SELECT COUNT(*) FROM media_title_tags g WHERE g.media_title_id = t.id) AS tags,
                    (SELECT COUNT(*) FROM media_title_metadata_choices c WHERE c.media_title_id = t.id) AS choices
               FROM media_titles t',
        );
        self::assertNotFalse($result);
        $losses = [];
        $held = [];
        $new = [];
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $id = Cast::toInt($row['id']);
            $held[$id] = $this->relative(Cast::toString($row['title_path']));
            if (!isset($this->personsWork[$id])) {
                $new[] = $id;
            } elseif (Cast::toInt($row['tags']) < 1 || Cast::toInt($row['choices']) < 1) {
                $losses[] = sprintf('%s: title %d at %s holds %d tags and %d choices', $after, $id, $held[$id], Cast::toInt($row['tags']), Cast::toInt($row['choices']));
            }
        }
        $result->finalize();
        foreach ($this->personsWork as $id => $path) {
            if (!isset($held[$id])) {
                $losses[] = sprintf('%s: title %d, last at %s, is gone', $after, $id, $path);
            }
        }
        // A title new to this step may hold the person's work already, because a scan merges the
        // title of a show folder renamed by hand into the title of its new folder and carries it.
        foreach ($new as $id) {
            self::assertTrue($database->exec(
                "INSERT OR IGNORE INTO media_title_tags (media_title_id, tag_id, source_kind, source_key, changed_at) VALUES ({$id}, 1, 'person', '', '{$now}')",
            ), $database->lastErrorMsg());
            self::assertTrue($database->exec(
                "INSERT OR IGNORE INTO media_title_metadata_choices (media_title_id, first_source, chosen_at) VALUES ({$id}, 'tmdb', '{$now}')",
            ), $database->lastErrorMsg());
        }
        $database->close();
        $this->personsWork = $held;

        return $losses;
    }

    private function open(string $dataRoot): SQLite3
    {
        $database = new SQLite3($dataRoot . '/databases/tabularr.db', SQLITE3_OPEN_READONLY);
        $database->busyTimeout(10_000);

        return $database;
    }

    /** A config.json with a TV and a Movies library, and media tools that are not there, so no host tool decides the rows. */
    private function writeConfig(string $dataRoot): void
    {
        mkdir($dataRoot . '/databases', 0777, true);
        $template = (string) file_get_contents(dirname(__DIR__, 4) . '/src/Config/.config.json.template');
        $config = json_decode(str_starts_with($template, "\xEF\xBB\xBF") ? substr($template, 3) : $template, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($config);
        self::assertIsArray($config['global_config']);
        $config['global_config']['db_dir'] = $dataRoot . '/databases';
        foreach (['mediainfo', 'ffprobe', 'ffmpeg', 'mkvmerge', 'mkvextract', 'mkvpropedit'] as $tool) {
            // Under global_config, where the app reads it, so no program of this computer reads a made-up file.
            $config['global_config']['tools.' . $tool . '_path'] = $dataRoot . '/no-tools/' . $tool;
        }
        $config['libraries'] = [
            ['id' => 'tv', 'name' => 'TV', 'paths' => [['path' => $this->tv, 'media_type' => 'series', 'inotify_enabled' => false, 'media_servers' => []]]],
            ['id' => 'movies', 'name' => 'Movies', 'paths' => [['path' => $this->movies, 'media_type' => 'movie', 'inotify_enabled' => false, 'media_servers' => []]]],
        ];
        file_put_contents($dataRoot . '/config.json', json_encode($config, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        // A new database imports its libraries and connections from the copy, not from config.json.
        ConfigJsonLibraries::moveIntoTheCopy($dataRoot . '/config.json');
    }

    // The tree

    private function newShow(): string
    {
        $this->shows++;
        $show = $this->tv . '/Show ' . $this->shows . ' (2010)';
        for ($season = 1; $season <= 2; $season++) {
            for ($episode = 1; $episode <= 3; $episode++) {
                $this->put(sprintf('%s/Season %02d/%s', $show, $season, $this->episodeName(basename($show), $season, $episode)));
            }
        }

        return $show;
    }

    private function newFilm(): string
    {
        $this->films++;
        $name = 'Film ' . $this->films . ' (2001)';

        return dirname($this->put($this->movies . '/' . $name . '/' . $name . '.mkv'));
    }

    private function put(string $path): string
    {
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        $bytes = '';
        $size = mt_rand(3000, 9000);
        while (strlen($bytes) < $size) {
            $bytes .= pack('N', mt_rand());
        }
        file_put_contents($path, substr($bytes, 0, $size));

        return $path;
    }

    private function episodeName(string $showFolder, int $season, int $episode): string
    {
        return sprintf('%s - S%02dE%02d.mkv', preg_replace('/ \(\d{4}\)$/', '', $showFolder), $season, $episode);
    }

    private function seasonOf(string $seasonFolder): int
    {
        return preg_match('/(\d+)$/', basename($seasonFolder), $match) === 1 ? (int) $match[1] : 1;
    }

    private function otherCase(string $name): string
    {
        return $name === strtolower($name) ? strtoupper($name) : strtolower($name);
    }

    /** @return list<string> */
    private function move(string $from, string $to): array
    {
        if (!is_dir(dirname($to))) {
            mkdir(dirname($to), 0777, true);
        }
        self::assertTrue(rename($from, $to), 'could not rename ' . $from);

        return [$from, $to];
    }

    /** @return list<string> */
    private function files(string $folder): array
    {
        $files = [];
        foreach (is_dir($folder) ? (scandir($folder) ?: []) : [] as $name) {
            $path = $folder . '/' . $name;
            if ($name === '.' || $name === '..') {
                continue;
            }
            $files = is_dir($path) ? [...$files, ...$this->files($path)] : [...$files, $path];
        }
        sort($files);

        return $files;
    }

    /** @return list<string> the folders `$depth` levels below `$folder` */
    private function folders(string $folder, int $depth): array
    {
        $found = [];
        foreach (is_dir($folder) ? (scandir($folder) ?: []) : [] as $name) {
            if ($name !== '.' && $name !== '..' && is_dir($folder . '/' . $name)) {
                $found[] = $folder . '/' . $name;
            }
        }
        sort($found);
        if ($depth <= 1) {
            return $found;
        }

        return array_merge([], ...array_map(fn(string $child): array => $this->folders($child, $depth - 1), $found));
    }

    /**
     * @template T
     * @param list<T> $items
     * @return T|null
     */
    private function pick(array $items): mixed
    {
        return $items === [] ? null : $items[mt_rand(0, count($items) - 1)];
    }

    /** @param list<string> $paths */
    private function isUnderAny(array $paths, string $folder): bool
    {
        return array_any($paths, fn(string $path): bool => $this->isUnder($path, [$folder]));
    }

    /** @param list<string> $changed */
    private function isUnder(string $path, array $changed): bool
    {
        $folded = strtolower(PathNormalizer::normalize($path));
        foreach ($changed as $change) {
            $change = strtolower(PathNormalizer::normalize($change));
            if ($folded === $change || str_starts_with($folded, $change . '/')) {
                return true;
            }
        }

        return false;
    }

    private function relative(string $path): string
    {
        $path = PathNormalizer::normalize($path);
        $media = PathNormalizer::normalize($this->media);

        return str_starts_with($path, $media) ? substr($path, strlen($media)) : $path;
    }
}
