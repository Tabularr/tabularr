<?php

declare(strict_types=1);

namespace App\MediaManager\Models;

/** A field the media manager did not keep as sent, with the value it holds instead. */
final readonly class MediaManagerTitleRefusal
{
    public function __construct(
        public string $key,
        public string $label,
        public string $keptValue,
        public string $keptLabel,
    ) {}
}
