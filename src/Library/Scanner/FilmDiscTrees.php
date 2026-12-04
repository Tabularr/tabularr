<?php

declare(strict_types=1);

namespace App\Library\Scanner;

use App\Config\Model\MediaKind;
use App\Library\Paths\MediaTypeClassifier;

/**
 * Answers whether a path is one of a film's disc files, which a task that rewrites or renames
 * files in place leaves alone.
 *
 * It asks {@see FilmFileRoleParser} in a movie library only, so the rule has one spelling.
 */
final class FilmDiscTrees
{
    public function __construct(
        private readonly MediaTypeClassifier $mediaTypeClassifier,
        private readonly FilmFileRoleParser  $filmFileRoles,
    ) {}

    /** Whether $path, in the title at $titlePath, sits inside a film's disc folder. */
    public function holds(string $path, string $titlePath): bool
    {
        return $titlePath !== ''
            && $this->mediaTypeClassifier->getMediaKind($path) === MediaKind::Movie
            && $this->filmFileRoles->parse($path, $titlePath) === FilmFileRole::DiscMember;
    }
}
