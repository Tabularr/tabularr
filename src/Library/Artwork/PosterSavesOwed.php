<?php

declare(strict_types=1);

namespace App\Library\Artwork;

use App\Config\AppDataRoot;
use App\Core\Files\FolderListing;

/**
 * The titles whose poster is owed a save ahead of the pages, which {@see PosterSaveDuty} works.
 *
 * Each owing is a file of its own in the runtime folder, so two scans in two processes never write
 * the same file, and the duty deletes a file once it has saved every poster the file names. The
 * writer holds the file's lock while it writes, and a file the duty finds locked, or younger than
 * {@see self::SETTLED_SECONDS}, is left for its next look, because the moment between making a
 * file and locking it would otherwise show an empty file.
 */
class PosterSavesOwed
{
    /** The folder inside the runtime directory. */
    public const string FOLDER = 'poster-saves-owed';

    private const string EXTENSION = '.ledger';

    /** How long a file must be untouched before the duty reads it. */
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
     */
    public function owe(array $mediaTitleIds): void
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
        fwrite($handle, implode("\n", $ids) . "\n");
        fflush($handle);
        @flock($handle, LOCK_UN);
        fclose($handle);
    }

    /**
     * Every settled file, oldest first, with the titles it names.
     *
     * @param list<string> $known files already read, which are left out
     * @return array<string, list<int>> by the file's path
     */
    public function owed(array $known = []): array
    {
        $found = [];
        // Listed by name, because a pattern would read a bracket in the data root's path.
        foreach (@FolderListing::scan($this->directory) ?: [] as $name) {
            $path = $this->directory . '/' . $name;
            if (!str_ends_with($name, self::EXTENSION) || in_array($path, $known, true)) {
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
        foreach (array_keys($found) as $path) {
            $titles = $this->read((string) $path);
            if ($titles !== null) {
                $owed[(string) $path] = $titles;
            }
        }

        return $owed;
    }

    /** Deletes a file whose every poster was saved. */
    public function settle(string $path): void
    {
        @unlink($path);
    }

    /**
     * The titles a file names, or null while another process holds it.
     *
     * @return list<int>|null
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
        foreach (explode("\n", $text === false ? '' : $text) as $line) {
            $id = (int) trim($line);
            if ($id > 0) {
                $titles[] = $id;
            }
        }

        return $titles;
    }
}
