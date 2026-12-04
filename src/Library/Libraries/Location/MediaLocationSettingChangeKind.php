<?php

declare(strict_types=1);

namespace App\Library\Libraries\Location;

/**
 * What a {@see MediaLocationSettingChange} does to config.json or an API token. The Review
 * step groups the added mappings by their two sides and lists every other kind as a sentence.
 */
enum MediaLocationSettingChangeKind: string
{
    case SettingMoved = 'setting_moved';
    case MappingAdded = 'mapping_added';
    case MappingMoved = 'mapping_moved';
    case MappingDropped = 'mapping_dropped';
    case MountMoved = 'mount_moved';
    case MountRemoved = 'mount_removed';
}
