<?php

declare(strict_types=1);

namespace App\Library\Artwork;

use App\Config\AppDataRoot;
use App\Core\Files\FolderListing;

/**
 * The titles whose poster is owed a save ahead of the pages, which the Save Posters task saves.
 *
 * A scan's final merge owes the titles the scan or the Get Latest run fetched. Each owing is a
 * file of its own in the runtime folder, so two scans in two processes never write the same file.
 * A run of the task deletes the files it read once it is done with every title they name, also
 * with those it had no room for, and {@see \App\Tasks\System\SavePostersDuty} deletes the files
 * none of whose titles needs a poster saved. The writer holds the file's lock while it writes, and
 * a file that is locked, or younger than {@see self::SETTLED_SECONDS}, is left for the next look,
 * because the moment between making a file and locking it would otherwise show an empty file.
 *
 * A file says whether a person started the run that wrote it, because the posters of such a run are
 * saved at once, also in the first minutes after Tabularr started.
 */
class PosterSavesOwed
{
    /** The first line of a file whose scan or Get Latest run a person started. */
    private const string BY_A_PERSON = 'person';

    /** The folder inside the runtime directory. */
    public const string FOLDER = AppDataRoot::POSTER_SAVES_OWED_FOLDER;

    private const string EXTENSION = '.ledger';

    /** How long a file must be untouched before it is read. */
    private const int SETTLED_SECONDS = 2;

    public function __construct(private readonly string $directory) {}

    public static function atDefaultPath(): self
    {
        return new self(AppDataRoot::runtimeDir() . '/' . self::FOLDER);
    }

    /**
     * Owes the poster of each title. A folder or a file that cannot be made owes nothing, and the
     * pages then fetch those posters when they first show them, as they do for any other.
     *
     * @param list<int> $mediaTitleIds
     * @param bool $byAPerson whether a person started the run that fetched the titles
     */
    public function owe(array $mediaTitleIds, bool $byAPerson): void
    {
        $ids = array_values(array_unique(array_filter($mediaTitleIds, static fn(int $id): bool => $id > 0)));
        if ($ids === [] || (!is_dir($this->directory) && !@mkdir($this->directory, 0o775, true) && !is_dir($this->directory))) {
            return;
        }
        $handle = @fopen($this->directory . '/' . (int) getmypid() . '-' . bin2hex(random_bytes(8)) . self::EXTENSION, 'xe');
        if ($handle === false) {
            return;
        }
        @flock($handle, LOCK_EX);
        fwrite($handle, ($byAPerson ? self::BY_A_PERSON . "\n" : '') . implode("\n", $ids) . "\n");
        fflush($handle);
        @flock($handle, LOCK_UN);
        fclose($handle);
    }

    /**
     * Every settled file, oldest first, with the titles it names, when it was written, and whether a
     * person started the run that wrote it.
     *
     * @return array<string, array{titles: list<int>, at: int, byAPerson: bool}> by the file's path
     */
    public function owed(): array
    {
        $found = [];
        // Listed by name, because a pattern would read a bracket in the data root's path.
        foreach (@FolderListing::scan($this->directory) ?: [] as $name) {
            $path = $this->directory . '/' . $name;
            if (!str_ends_with($name, self::EXTENSION)) {
                continue;
            }
            clearstatcache(true, $path);
            $touched = @filemtime($path);
            if ($touched !== false && time() - $touched >= self::SETTLED_SECONDS) {
                $found[$path] = $touched;
            }
        }
        asort($found);
        $owed = [];
        foreach ($found as $path => $at) {
            $file = $this->read((string) $path);
            if ($file !== null) {
                $owed[(string) $path] = [...$file, 'at' => $at];
            }
        }

        return $owed;
    }

    /**
     * Every title these files name once, in the order given, without a title that is no longer in
     * the library.
     *
     * @param array<string, array{titles: list<int>, at: int, byAPerson: bool}> $owed as {@see owed()} gives them
     * @param list<int> $newestFirst every title of the library, as {@see TitleAgeRepository} reads them
     * @return list<int>
     */
    public static function titlesOf(array $owed, array $newestFirst): array
    {
        $named = [];
        foreach ($owed as $file) {
            $named += array_fill_keys($file['titles'], true);
        }

        return array_values(array_filter($newestFirst, static fn(int $id): bool => isset($named[$id])));
    }

    /**
     * Deletes the files, so their titles are no longer owed.
     *
     * @param list<string> $paths
     */
    public function settle(array $paths): void
    {
        foreach ($paths as $path) {
            @unlink($path);
        }
    }

    /**
     * What a file says, or null while another process holds it.
     *
     * @return array{titles: list<int>, byAPerson: bool}|null
     */
    private function read(string $path): ?array
    {
        $handle = @fopen($path, 'rbe');
        if ($handle === false) {
            return null;
        }
        if (!@flock($handle, LOCK_SH | LOCK_NB)) {
            fclose($handle);

            return null;
        }
        $text = stream_get_contents($handle);
        @flock($handle, LOCK_UN);
        fclose($handle);
        $titles = [];
        $lines = explode("\n", $text === false ? '' : $text);
        foreach ($lines as $line) {
            $id = (int) trim($line);
            if ($id > 0) {
                $titles[] = $id;
            }
        }

        return ['titles' => $titles, 'byAPerson' => $lines[0] === self::BY_A_PERSON];
    }
}
