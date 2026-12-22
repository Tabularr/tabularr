<?php

declare(strict_types=1);

namespace App\Library\Identity;

use App\Config\Model\MediaKind;
use App\Core\Files\FileExtension;
use App\Core\Utils\PathNormalizer;
use App\Library\Extensions\AudioVideoExtensions;
use App\Library\Paths\MediaTypeClassifier;

/**
 * Whether a file may make a title of its own when no title holds its title path.
 *
 * In a music library only audio and video make a title. A picture, an nfo, or a cue sheet joins
 * the album whose folder holds it and otherwise has no title, because an artist folder holds no
 * album. On a Movie path a file kept loose that is neither video nor audio makes none either, so a
 * subtitle, an NFO file, or a poster beside a film kept loose joins the film's title, as
 * {@see LooseSideFileTitles} finds it, and otherwise has no title. A file in a film's folder still
 * makes the film's title, and every other kind of path is unchanged. See docs/MEDIA_IDENTITY.md
 * "A file without a title".
 */
class TitleMakingFileRule
{
    public function __construct(
        private readonly AudioVideoExtensions $audioVideoExtensions,
        private readonly MediaTypeClassifier  $mediaTypeClassifier,
    ) {}

    /**
     * Whether a file of this library kind and extension makes a title where none is. A caller
     * that holds the file's path and title path passes them, so a file kept loose on a Movie
     * path, whose title path is its own path, is told apart.
     */
    public function makesTitle(?MediaKind $mediaKind, string $fileExtension, string $filePath = '', string $titlePath = ''): bool
    {
        if ($this->audioVideoExtensions->contains($fileExtension)) {
            return true;
        }

        return match ($mediaKind) {
            MediaKind::Music => false,
            MediaKind::Movie => $titlePath === '' || $titlePath !== PathNormalizer::normalize($filePath),
            default          => true,
        };
    }

    /** {@see makesTitle()} for a path and its title path, reading the kind from the library that holds it. */
    public function makesTitleAt(string $filePath, string $titlePath = ''): bool
    {
        return $this->makesTitle(
            $this->mediaTypeClassifier->getMediaKind($filePath),
            FileExtension::of($filePath),
            $filePath,
            $titlePath,
        );
    }
}
