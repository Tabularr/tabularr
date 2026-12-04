<?php

declare(strict_types=1);

namespace App\Library\TitleTags\Remote;

/**
 * A kind of app setting that selects its items by tag, such as a release profile or an indexer.
 *
 * The values are the keys of `mediamanager_tags.roles_json`, in case order, and each maps to the
 * ids and names of settings of that kind that use the tag. A gateway translates its app's field names.
 */
enum RemoteTagRole: string
{
    case AutoTagRule = 'auto_tag_rule';
    case ReleaseProfile = 'release_profile';
    case DelayProfile = 'delay_profile';
    case Indexer = 'indexer';
    case DownloadClient = 'download_client';
    case Notification = 'notification';
    case ImportList = 'import_list';
}
