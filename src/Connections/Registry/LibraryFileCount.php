<?php

declare(strict_types=1);

namespace App\Connections\Registry;

use App\Config\Model\MediaKind;

/**
 * One media server library with what it holds: its files, which are its movies, episodes or
 * tracks, and its titles, which are its movies, series or albums.
 */
final readonly class LibraryFileCount
{
    /** @param list<string> $folders the library's folders as the server names them */
    public function __construct(
        public string    $name,
        public MediaKind $kind,
        public array     $folders,
        public int       $files,
        public int       $titles,
    ) {}
}
