<?php

declare(strict_types=1);

namespace App\MediaManager\Models;

/**
 * The changes the app makes to a name a media manager suggests before writing it.
 *
 * With none on, the file gets the suggested name exactly and the media manager does the
 * rename. With any on, the app renames the file itself, because the media manager renames
 * only to its own suggestion.
 */
final readonly class MediaManagerRenameAdjustments
{
    public function __construct(
        public bool $stripSpecialCharacters = false,
        public bool $removeRepeatedYear = false,
    ) {}

    /** Whether the written name can differ from the suggested one. */
    public function any(): bool
    {
        return $this->stripSpecialCharacters || $this->removeRepeatedYear;
    }
}
