<?php

declare(strict_types=1);

namespace App\Tasks\User\Manage;

use App\Config\Model\MediaKind;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionRunWatch;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Core\ValueCatalog;
use App\Tasks\Contracts\ReadsConnections;
use App\Tasks\Contracts\Schedulable;
use App\Tasks\Contracts\Task;
use App\Tasks\Contracts\Triggerable;
use App\Tasks\Execution\TaskOptionRequirements;

/** @return Result<null> */
#[ReadsConnections(through: [ConnectionRunWatch::class], one: 'its titles were not tagged', many: 'their titles were not tagged')]
#[Task(
    resultProfile: \App\Tasks\Execution\Models\TaskResultProfile::Metadata,
    changeVerb   : 'tagged',
    key          : '5184af5c',
    label        : 'Add Release Group Tags',
    writesFiles  : false,
    schedulable  : Schedulable::Yes,
    triggerable  : Triggerable::Yes,
    changesConnectedApps : true,
    description  : 'The release group Sonarr or Radarr records for each file becomes a tag on its series or movie there. A tag locks nothing by itself until a release profile in Sonarr or Radarr requires the group for that tag.',
    icon         : 'fa-tag',
    category     : 'connections',
    defaults     : [
        'include_extensions'                  => ['avi', 'mp4', 'm4v', 'ts', 'mkv'],
        'check_file_use'                      => false,
        'skip_processed'                      => false,
        'release_groups'                      => self::DEFAULT_TAG_LIST,
        'opt_out_tag'                         => self::DEFAULT_OPT_OUT_TAG,
        self::REMOVE_DUPLICATE_GROUPS         => self::DEFAULT_REMOVE_DUPLICATES,
    ],
    optionsSchema: [
        [
            'key'         => 'release_groups',
            'type'        => 'tag-input',
            'suggest'     => ValueCatalog::ReleaseGroup,
            'label'       => 'Release Groups to Tag',
            'description' => 'The release group Sonarr or Radarr records for a file becomes a tag when it is in this list. Pick from the groups Tabularr holds or type one, and a missing leading hyphen is added.',
        ],
        [
            'key'         => 'opt_out_tag',
            'type'        => 'text',
            'label'       => 'Opt-Out Tag',
            'description' => 'A title carrying this tag in Sonarr or Radarr is skipped. Leave blank to tag every title.',
        ],
        ['key' => self::REMOVE_DUPLICATE_GROUPS, 'type' => 'checkbox', 'label' => 'Remove Duplicate Group Tags',
            'description' => 'A title keeps only the first of the listed release group tags it carries. If ReleaseGroup1 and ReleaseGroup2 are both listed above and a title carries both tags, the second is removed, so a title is never locked to two groups at once.'],
    ],
    mutatesFiles : false,
    requiredConnections: [ConnectionRole::MediaManager],
    connectionKinds: [MediaKind::Series, MediaKind::Movie],
)]
class AddReleaseGroupTags extends AbstractFilenameTagTask
{
    #[\Override]
    public static function optionRefusal(array $options): ?string
    {
        if (!TaskOptionRequirements::isSet($options['release_groups'] ?? null)) {
            return NameMark::fromStars('*Add Release Group Tags* requires *Release Groups to Tag*.');
        }

        return null;
    }

    #[\Override]
    protected function tagsReleaseGroups(): bool
    {
        return true;
    }
}
