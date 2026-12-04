<?php

declare(strict_types=1);

namespace App\Library\TitleTags\Sync;

/** Identifies settings refusals that the sync preview presents with specific guidance. */
enum TagSyncSettingsRefusal
{
    case MissingFilters;
}
