<?php

declare(strict_types=1);

namespace PresetSite\View;

/**
 * What a page that says one thing shows: a sentence, and the link it leads on with.
 */
final readonly class NoticeView
{
    public function __construct(
        public string $title,
        public string $text,
        public string $kicker = 'Presets',
        public string $link = '/',
        public string $label = 'Browse the presets',
    ) {}
}
