<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Cleaning;

/**
 * One section of the regex profile: its name, its kind and its patterns in file order.
 *
 * {@see SubtitleRegexKind::optionKey()} names the task option that turns the category on and off.
 */
final readonly class SubtitleRegexCategory
{
    /** @param array<string, string> $patterns keyed as the ini keys them */
    public function __construct(
        public string $section,
        public SubtitleRegexKind $kind,
        public array $patterns,
    ) {}

    /** The task option key, such as `remove_names`. */
    public function optionKey(): string
    {
        return $this->kind->optionKey($this->section);
    }
}
