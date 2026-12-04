<?php

declare(strict_types=1);

namespace App\Library\Libraries;

/**
 * The files the media servers count in folders no scan has read yet. See
 * {@see UnscannedFileCounter}.
 */
final readonly class UnscannedFileCount
{
    /**
     * @param int $files the movies, episodes and tracks the counted folders hold
     * @param int $musicFiles of those, the tracks of music libraries
     * @param list<string> $countedFolders the folders a media server counted
     * @param list<string> $sources the media servers that counted, by connection name, in the order asked
     * @param list<string> $asked every media server asked, by connection name, in the order asked
     */
    public function __construct(
        public int   $files = 0,
        public int   $musicFiles = 0,
        public array $countedFolders = [],
        public array $sources = [],
        public array $asked = [],
    ) {}
}
