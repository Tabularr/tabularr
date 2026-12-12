<?php

declare(strict_types=1);

namespace App\MediaServer\Sync;

use App\Core\Utils\PathNormalizer;

/**
 * What the reads Set Episode Order in Media Servers kept of one connection's series hold, as one
 * sync pass over that connection checks them. A kept read names each file of its series by the
 * path the server gave then, so a pass that sees a file of the series at a path the read does not
 * hold, as after a rename, finds the read out of date. The pass reads the kept paths once, when it
 * first needs them, and finds each read out of date at most once.
 */
final class MediaServerKeptReadWatch
{
    /** @var array<int, array<string, true>>|null The paths each kept read holds, by title, or null until they are read. */
    private ?array $paths = null;

    /**
     * Whether a file of the series at `$path` shows the series' kept read out of date. It is so the
     * first time only, because the caller forgets the read then.
     *
     * @param \Closure(): array<int, list<string>> $read The paths each kept read holds, by title.
     */
    public function outdates(int $titleId, string $path, \Closure $read): bool
    {
        if ($this->paths === null) {
            $this->paths = [];
            foreach ($read() as $keptTitle => $paths) {
                $this->paths[$keptTitle] = array_fill_keys(array_map(PathNormalizer::normalize(...), $paths), true);
            }
        }
        if (!isset($this->paths[$titleId]) || isset($this->paths[$titleId][PathNormalizer::normalize($path)])) {
            return false;
        }
        unset($this->paths[$titleId]);

        return true;
    }
}
