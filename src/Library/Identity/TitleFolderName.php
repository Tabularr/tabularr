<?php

declare(strict_types=1);

namespace App\Library\Identity;

use App\Config\Model\MediaKind;
use App\Config\Registry\LibraryRegistry;

/**
 * The folder name a moved title keeps, and how far its folder sits below its library folder,
 * both read from the title depth of the library holding the path. See docs/MEDIA_IDENTITY.md
 * "A title folder moved outside the app keeps its title".
 */
class TitleFolderName
{
    public function __construct(private readonly LibraryRegistry $libraryRegistry) {}

    /**
     * The title folder's name, and an album's with its artist folder where its library keeps
     * one, because an album name such as "Greatest Hits" repeats across artists. The artist
     * folder is the one TitleMetadataParser reads the artist from.
     */
    public function key(string $path, string $kind): string
    {
        $name = basename($path);

        return MediaKind::fromTitleKind($kind) === MediaKind::Music && $this->levels($path) >= 2
            ? basename(dirname($path)) . '/' . $name
            : $name;
    }

    /** The folders the title sits below its library folder, its own included, or one when no library holds it. */
    public function levels(string $path): int
    {
        return $this->libraryRegistry->getTitleDepthForPath($path);
    }
}
