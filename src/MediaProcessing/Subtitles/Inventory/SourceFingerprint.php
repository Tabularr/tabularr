<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Inventory;

/**
 * The size and modification time that date a subtitle source.
 *
 * An external source is dated by its subtitle file and an embedded one by its video. A task
 * refuses an entry whose fingerprint changed since the preview the user approved.
 *
 * `text` tells the text itself, where it was read. A page that holds a person's edits sends it back,
 * because the size and the time of a file do not say whether the text the edits belong to is still
 * there: a run that writes a video again keeps the text of every track it leaves alone, and a program
 * can write another text of the same size within one second.
 */
final readonly class SourceFingerprint
{
    public function __construct(
        public int $size,
        public int $mtime,
        public ?string $text = null,
    ) {}

    /**
     * The same date with the text that was read, which is in the format of `$extension`. A byte order
     * mark and the kind of line ending do not count, because a conversion of the video to MP4 writes
     * both another way and leaves the text.
     */
    public function ofText(string $text, string $extension): self
    {
        $plain = str_replace("\r\n", "\n", str_starts_with($text, "\u{FEFF}") ? substr($text, 3) : $text);

        return new self($this->size, $this->mtime, hash('xxh128', $extension . "\0" . $plain));
    }

    /** @return array{size: int, mtime: int, text?: string} what an open page keeps and sends back */
    public function toPage(): array
    {
        return ['size' => $this->size, 'mtime' => $this->mtime] + ($this->text === null ? [] : ['text' => $this->text]);
    }

    public function equals(self $other): bool
    {
        return $this->size === $other->size && $this->mtime === $other->mtime;
    }
}
