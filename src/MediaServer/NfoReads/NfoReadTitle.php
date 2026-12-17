<?php

declare(strict_types=1);

namespace App\MediaServer\NfoReads;

use App\Config\Model\MediaKind;

/** A title whose NFO files a run wrote, as one media server is asked about it. */
final readonly class NfoReadTitle
{
    /**
     * @param string $folder The folder the files are in on this machine: a series' folder, or the folder of a movie's video.
     * @param list<string> $files The files the run wrote, on this machine.
     * @param list<array{library: string, id: string}> $items What the server holds of the title, by its own ids.
     */
    public function __construct(
        public int $titleId,
        public MediaKind $kind,
        public string $folder,
        public array $files,
        public array $items,
    ) {}
}
