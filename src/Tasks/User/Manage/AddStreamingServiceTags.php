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
    key          : 'ae01d58d',
    label        : 'Add Streaming Service Tags',
    writesFiles  : false,
    schedulable  : Schedulable::Yes,
    triggerable  : Triggerable::Yes,
    changesConnectedApps : true,
    description  : 'The streaming service in each filename becomes a tag on its series or movie in Sonarr or Radarr. The tag alone locks nothing, and ' . NameMark::OPEN . 'Add Locking Tags' . NameMark::CLOSE . ' locks a title.',
    icon         : 'fa-tower-broadcast',
    category     : 'connections',
    defaults     : [
        'include_extensions' => ['avi', 'mp4', 'm4v', 'ts', 'mkv'],
        'check_file_use'     => false,
        'skip_processed'     => false,
        'streaming_services' => self::DEFAULT_TAG_LIST,
        'opt_out_tag'        => self::DEFAULT_OPT_OUT_TAG,
        self::REMOVE_DUPLICATE_SERVICES => self::DEFAULT_REMOVE_DUPLICATES,
    ],
    optionsSchema: [
        [
            'key'         => 'streaming_services',
            'type'        => 'tag-input',
            'suggest'     => ValueCatalog::StreamingService,
            'label'       => 'Streaming Services to Tag',
            'description' => 'The streaming service in a filename becomes a tag when its code is in this list.',
        ],
        [
            'key'         => 'opt_out_tag',
            'type'        => 'text',
            'label'       => 'Opt-Out Tag',
            'description' => 'A title carrying this tag in Sonarr or Radarr is skipped. Leave blank to tag every title.',
        ],
        ['key' => self::REMOVE_DUPLICATE_SERVICES, 'type' => 'checkbox', 'label' => 'Remove Duplicate Service Tags',
            'description' => 'A title keeps only the first of the listed streaming service tags it carries. If NF and AMZN are both listed above and a title carries both tags, the second is removed, so a title is never tagged for two services at once.'],
    ],
    mutatesFiles : false,
    requiredConnections: [ConnectionRole::MediaManager],
    connectionKinds: [MediaKind::Series, MediaKind::Movie],
)]
class AddStreamingServiceTags extends AbstractFilenameTagTask
{
    #[\Override]
    public static function optionRefusal(array $options): ?string
    {
        if (!TaskOptionRequirements::isSet($options['streaming_services'] ?? null)) {
            return NameMark::fromStars('*Add Streaming Service Tags* requires *Streaming Services to Tag*.');
        }

        return null;
    }

    #[\Override]
    protected function tagsReleaseGroups(): bool
    {
        return false;
    }
}
