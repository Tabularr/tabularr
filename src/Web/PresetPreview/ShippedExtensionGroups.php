<?php

declare(strict_types=1);

namespace App\Web\PresetPreview;

use App\Library\Extensions\ExtensionGroupDefaults;
use App\Library\Extensions\ExtensionGroups;

/**
 * The extension groups as the app ships them, since a preview has no settings.
 */
final readonly class ShippedExtensionGroups implements ExtensionGroups
{
    public function getMergedGroups(): array
    {
        return ExtensionGroupDefaults::merge([]);
    }
}
