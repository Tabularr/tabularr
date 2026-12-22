<?php

declare(strict_types=1);

namespace App\MediaProcessing\Splitting;

/**
 * The files an exact cut writes beside its part and needs only until the part is written: the pieces
 * of the video, their list, and the working copies of the tracks.
 *
 * Each name is recorded as an output of the source before FFmpeg writes it, so a run that is stopped
 * leaves nothing that the stop or the next run on the file does not remove. {@see discard()} deletes a
 * file and gives its name back, and {@see discardAll()} does it for every file still there, which a
 * cut that fails halfway needs, because each is as large as the video of a part.
 */
final class ExactCutFiles
{
    /** @var array<string, true> */
    private array $paths = [];

    /**
     * @param \Closure(string): void $record Records a name as an output of the source.
     * @param \Closure(string): void $discard Deletes the file, if there is one, and gives the name back.
     */
    public function __construct(
        private readonly \Closure $record,
        private readonly \Closure $discard,
    ) {}

    public function record(string $path): void
    {
        $this->paths[$path] = true;
        ($this->record)($path);
    }

    /** Deletes files no later step needs and gives their names back. */
    public function discard(string ...$paths): void
    {
        foreach ($paths as $path) {
            unset($this->paths[$path]);
            ($this->discard)($path);
        }
    }

    public function discardAll(): void
    {
        $this->discard(...array_keys($this->paths));
    }
}
