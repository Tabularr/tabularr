<?php

declare(strict_types=1);

namespace App\Tasks\User\Metadata;

use App\Config\Model\MediaKind;
use App\Connections\Registry\ConnectionChange;
use App\Connections\Registry\ConnectionRole;
use App\Core\Utils\Cast;
use App\Core\Utils\NameMark;
use App\MediaServer\MetadataLocks\LockField;
use App\MediaServer\MetadataLocks\LockResult;
use App\MediaServer\MetadataLocks\MetadataLockRun;
use App\MediaServer\MetadataLocks\UnlockOptions;
use App\Tasks\Batch\Models\ReportUnit;
use App\Tasks\Batch\Results\MetadataChangeFact;
use App\Tasks\Contracts\ChangesMediaServer;
use App\Tasks\Contracts\ReadsConnections;
use App\Tasks\Contracts\Schedulable;
use App\Tasks\Contracts\Task;
use App\Tasks\Contracts\TaskOptionValidator;
use App\Tasks\Contracts\Triggerable;
use App\Tasks\Execution\Models\TaskResultProfile;
use App\Tasks\Execution\TaskPresetOptionsValidator;

/**
 * Unlocks titles and summaries of episodes and movies in Plex, Jellyfin, and Emby, and of seasons and
 * series when asked, on every server that holds the series or movie, whose next metadata refresh fetches them
 * again.
 *
 * Undo Lock runs it over one run's locks, whatever their field, and leaves every other lock.
 */
#[ReadsConnections(through: [AbstractMetadataLockTask::class], one: 'the run unlocked nothing on it', many: 'the run unlocked nothing on them')]
#[Task(
    resultProfile: TaskResultProfile::Metadata,
    changeVerb   : 'unlocked',
    resultWords  : ['noun' => 'series or movie', 'nouns' => 'series and movies', 'blocked' => 'not unlocked'],
    key          : 'f716a4f8',
    label        : 'Unlock Titles and Summaries in Media Servers',
    writesFiles  : false,
    schedulable  : Schedulable::UndoesAChoice,
    triggerable  : Triggerable::UndoesAChoice,
    changesConnectedApps: true,
    description  : 'Titles and summaries are unlocked in Plex, Jellyfin, and Emby, whose next metadata refresh fetches them again. Only the locks that Tabularr set are taken away, unless ' . NameMark::OPEN . 'Keep Other Locks' . NameMark::CLOSE . ' is off.',
    icon         : 'fa-lock-open',
    category     : 'metadata',
    defaults     : [
        'include_extensions'         => ['@video'],
        'skip_processed'       => false,
        'check_file_use'       => false,
        self::OPTION_TITLES    => self::DEFAULT_TITLES,
        self::OPTION_SUMMARIES => self::DEFAULT_SUMMARIES,
        self::OPTION_PARENTS   => self::DEFAULT_PARENTS,
        self::OPTION_KEEP      => self::DEFAULT_KEEP,
        self::OPTION_UNDO_OF   => self::DEFAULT_UNDO_OF,
    ],
    optionsSchema: [
        [
            'key'         => self::OPTION_TITLES,
            'type'        => 'checkbox',
            'label'       => 'Unlock Titles',
            'description' => 'The media server\'s next metadata refresh fetches the title again.',
        ],
        [
            'key'         => self::OPTION_SUMMARIES,
            'type'        => 'checkbox',
            'label'       => 'Unlock Summaries',
            'description' => 'The media server\'s next metadata refresh fetches the summary again.',
        ],
        [
            'key'         => self::OPTION_PARENTS,
            'type'        => 'checkbox',
            'label'       => 'Unlock Seasons and Series',
            'description' => 'Applies the unlock to the seasons and the series as well as their episodes, for the fields that Unlock Titles and Unlock Summaries choose. A season and a series stay locked while an episode of the series keeps its lock.',
        ],
        [
            'key'         => self::OPTION_KEEP,
            'type'        => 'checkbox',
            'label'       => 'Keep Other Locks',
            'description' => 'Locks set in the media server by a person or by another app stay.',
        ],
        [
            'key'         => self::OPTION_UNDO_OF,
            'type'        => 'number',
            'label'       => 'Undone Run',
            'description' => 'Only what this run locked is unlocked, whatever the other options say. The ' . NameMark::OPEN . 'Undo Lock' . NameMark::CLOSE . ' button fills it in, and 0 means an ordinary run.',
            'min'         => 0,
            'showInTaskPicker' => false,
            TaskPresetOptionsValidator::OF_ONE_RUN => true,
        ],
    ],
    mutatesFiles : false,
    hiddenSharedOptions: ['ask_connections_to_rescan', 'rename_in_media_manager'],
    requiredConnections: [ConnectionRole::MediaServer],
    connectionKinds: [MediaKind::Movie, MediaKind::Series],
    reportUnit: ReportUnit::Title,
)]
#[ChangesMediaServer(ConnectionChange::MetadataLocks)]
final class UnlockMetadataInPlex extends AbstractMetadataLockTask implements TaskOptionValidator
{
    public const string OPTION_TITLES = 'unlock_titles';
    public const string OPTION_SUMMARIES = 'unlock_summaries';
    public const string OPTION_PARENTS = 'unlock_seasons_and_series';
    public const string OPTION_KEEP = 'keep_other_locks';
    public const string OPTION_UNDO_OF = 'undo_of_run';

    public const bool DEFAULT_TITLES = true;
    public const bool DEFAULT_SUMMARIES = true;
    public const bool DEFAULT_PARENTS = true;
    public const bool DEFAULT_KEEP = true;
    public const int DEFAULT_UNDO_OF = 0;

    #[\Override]
    public static function optionRefusal(array $options): ?string
    {
        return Cast::toBool($options[self::OPTION_TITLES] ?? false) || Cast::toBool($options[self::OPTION_SUMMARIES] ?? false)
            ? null
            : NameMark::fromStars('*Unlock Titles* and *Unlock Summaries* are both off, so there is nothing to do.');
    }

    #[\Override]
    protected function processSeries(MetadataLockRun $run, string $titlePath, array $paths, ?array $preview): LockResult
    {
        $undoOf = Cast::toInt($this->taskRunOptions->get(self::OPTION_UNDO_OF, self::DEFAULT_UNDO_OF));

        return $run->unlock($titlePath, $paths, new UnlockOptions(
            $this->fields([self::OPTION_TITLES => LockField::Title, self::OPTION_SUMMARIES => LockField::Summary]),
            Cast::toBool($this->taskRunOptions->get(self::OPTION_KEEP, self::DEFAULT_KEEP)),
            $this->runOptions->isDryRun(),
            $undoOf > 0 ? $undoOf : null,
            Cast::toBool($this->taskRunOptions->get(self::OPTION_PARENTS, self::DEFAULT_PARENTS)),
        ));
    }

    #[\Override]
    protected function fact(string $fields): MetadataChangeFact
    {
        return MetadataChangeFact::mediaServerFieldsUnlocked($fields);
    }

    #[\Override]
    protected function verb(): string
    {
        return 'unlocked';
    }
}
