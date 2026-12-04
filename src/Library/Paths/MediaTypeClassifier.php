<?php

declare(strict_types=1);

namespace App\Library\Paths;

use App\Config\Model\MediaKind;
use App\Config\Registry\LibraryRegistry;

/**
 * Answers which kind of media lives at a path, movie, series or music.
 *
 * The classification is a function of which configured library the path falls under, and the
 * file is never inspected. `LibraryRegistry` owns the lookup from path to media type, and this
 * class is the facade callers compare {@see MediaKind} cases from.
 */
class MediaTypeClassifier
{
    public function __construct(
        private readonly LibraryRegistry $libraryRegistry,
    ) {}

    /** The kind of media at the path, or null when its library is left at Unknown or none owns it. */
    public function getMediaKind(string $realPath): ?MediaKind
    {
        return $this->libraryRegistry->getMediaKindForPath($realPath);
    }
}
