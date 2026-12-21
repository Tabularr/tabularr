<?php

declare(strict_types=1);

namespace App\Library\Rename;

/**
 * What became of one rename a stopped run left unfinished: a trade of names, the subtitles and other
 * files of one video, or the files whose library rows had not followed their new names yet.
 */
final readonly class StoppedRename
{
    /**
     * @param int $jobId The run that left it, or 0 when the row does not name one.
     * @param array<string, string> $videos The path each video has now, by the path it had before the run.
     * @param int $besideCount How many subtitles and other files beside the videos have other names or folders now.
     * @param string|null $why Why it is not finished yet, as it reads after "because", or null when it is.
     * @param bool $isNews Whether nobody was told yet, as a person was when an earlier attempt failed for the same reason.
     * @param bool $isTrade Whether the videos traded names, rather than one whose subtitles and other files follow it.
     * @param list<string> $gone The path before the run of each video that is at neither its name nor in its hidden folder, because something else moved it.
     * @param bool $isLibraryOnly Whether the files had their new names already and only the library lists them by those now, so `$videos` holds every such file.
     * @param array<string, string> $folders The path each title folder the run renamed has now, by the path it had before, for one whose title and files the library lists there only now.
     */
    public function __construct(
        public int $jobId,
        public array $videos,
        public int $besideCount,
        public ?string $why,
        public bool $isNews,
        public bool $isTrade,
        public array $gone = [],
        public bool $isLibraryOnly = false,
        public array $folders = [],
    ) {}

    /** Whether each video has the path it had before the run. */
    public function wentBack(): bool
    {
        return array_all($this->videos, static fn(string $now, string|int $before): bool => $now === (string) $before);
    }
}
