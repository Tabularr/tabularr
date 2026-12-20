<?php

declare(strict_types=1);

namespace App\MediaServer\Sync;

use App\Core\Utils\PathNormalizer;

/**
 * The folders that titles of one connection left whole, as one sync pass over that connection looks for
 * them among the files the server lists and Tabularr does not track. The pass reads the folders once, when
 * it first meets such a file, and names each folder once, so a pass asks the server nothing for it.
 */
final class MediaServerLeftFolderWatch
{
    /** @var array<string, string>|null The folders by their on-disk key, or null until they are read. */
    private ?array $folders = null;

    /**
     * The folder a title left that one of these paths of a file lies in, or null, which it is too for a
     * folder this pass named already.
     *
     * @param list<string> $paths
     * @param \Closure(): list<string> $read The folders titles of the connection left.
     */
    public function folderOf(array $paths, \Closure $read): ?string
    {
        if ($this->folders === null) {
            $this->folders = [];
            foreach ($read() as $folder) {
                $this->folders[PathNormalizer::onDiskKey($folder)] = $folder;
            }
        }
        foreach ($this->folders === [] ? [] : $paths as $path) {
            for ($folder = dirname($path); $folder !== dirname($folder); $folder = dirname($folder)) {
                $key = PathNormalizer::onDiskKey($folder);
                if (isset($this->folders[$key])) {
                    $left = $this->folders[$key];
                    unset($this->folders[$key]);

                    return $left;
                }
            }
        }

        return null;
    }
}
