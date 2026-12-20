<?php

declare(strict_types=1);

namespace App\Tasks\User\Metadata;

use App\Config\Model\MediaKind;
use App\Connections\Registry\ConnectionChange;
use App\Connections\Registry\ConnectionRole;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\NameMark;
use App\MediaServer\MetadataLocks\LockField;
use App\MediaServer\MetadataLocks\LockOptions;
use App\MediaServer\MetadataLocks\LockResult;
use App\MediaServer\MetadataLocks\LockResultKind;
use App\MediaServer\MetadataLocks\MetadataLockRun;
use App\Tasks\Batch\Models\ReportUnit;
use App\Tasks\Batch\Results\MetadataChangeFact;
use App\Tasks\Contracts\ChangesMediaServer;
use App\Tasks\Contracts\ReadsConnections;
use App\Tasks\Contracts\Schedulable;
use App\Tasks\Contracts\Task;
use App\Tasks\Contracts\TaskOptionValidator;
use App\Tasks\Contracts\Triggerable;
use App\Tasks\Execution\Models\TaskResultProfile;

/**
 * Locks the titles and summaries that Plex, Jellyfin, and Emby show now of episodes and movies, and of
 * seasons and series when asked, on every server that holds the series or movie, so no refresh and no
 * change of order replaces them. It writes no text.
 *
 * A dry run keeps what it showed of each item, and the run that carries it out locks an item only
 * while it is the same. A dry run marks every series and movie it reaches, so a series that a dry
 * run stopped by Run for Real never reached is locked as the server shows it when the real run reaches
 * it, as a run with no dry run locks it.
 */
#[ReadsConnections(through: [AbstractMetadataLockTask::class], one: 'the run locked nothing on it', many: 'the run locked nothing on them')]
#[Task(
    resultProfile: TaskResultProfile::Metadata,
    changeVerb   : 'locked',
    resultWords  : ['noun' => 'series or movie', 'nouns' => 'series and movies', 'blocked' => 'not locked'],
    key          : '20c92dd9',
    label        : 'Lock Titles and Summaries in Media Servers',
    writesFiles  : false,
    schedulable  : Schedulable::Yes,
    triggerable  : Triggerable::Yes,
    changesConnectedApps: true,
    description  : 'Plex, Jellyfin, and Emby keep the title and the summary they show now for each episode and movie, through every metadata refresh and every change of episode order. It suits a series that has ended and whose episodes are right today, and a movie whose title is right today.',
    icon         : 'fa-lock',
    category     : 'metadata',
    defaults     : [
        'include_extensions'        => ['@video'],
        'skip_processed'      => false,
        'check_file_use'      => false,
        self::OPTION_TITLES   => self::DEFAULT_TITLES,
        self::OPTION_SUMMARIES => self::DEFAULT_SUMMARIES,
        self::OPTION_PARENTS  => self::DEFAULT_PARENTS,
        self::OPTION_SKIP_WRONG => self::DEFAULT_SKIP_WRONG,
    ],
    optionsSchema: [
        [
            'key'         => self::OPTION_TITLES,
            'type'        => 'checkbox',
            'label'       => 'Lock Titles',
            'description' => 'Each media server keeps the title it shows now, through every metadata refresh and change of order.',
        ],
        [
            'key'         => self::OPTION_SUMMARIES,
            'type'        => 'checkbox',
            'label'       => 'Lock Summaries',
            'description' => 'Each media server keeps the summary it shows now, through every metadata refresh and change of order.',
        ],
        [
            'key'         => self::OPTION_PARENTS,
            'type'        => 'checkbox',
            'label'       => 'Lock Seasons and Series',
            'description' => 'Applies the lock to the seasons and the series as well as their episodes, for the fields that ' . NameMark::OPEN . 'Lock Titles' . NameMark::CLOSE . ' and ' . NameMark::OPEN . 'Lock Summaries' . NameMark::CLOSE . ' choose. A movie has neither.',
        ],
        [
            'key'         => self::OPTION_SKIP_WRONG,
            'type'        => 'checkbox',
            'label'       => 'Skip Wrong Episodes',
            'description' => 'A file that a media server shows as another episode or with no match is left unlocked there, since a lock would keep the wrong text.',
        ],
    ],
    mutatesFiles : false,
    hiddenSharedOptions: ['ask_connections_to_rescan', 'rename_in_media_manager'],
    notice       : [
        'message' => self::STAYS_OPEN,
        'type'    => 'info',
    ],
    requiredConnections: [ConnectionRole::MediaServer],
    connectionKinds: [MediaKind::Movie, MediaKind::Series],
    reportUnit: ReportUnit::Title,
)]
#[ChangesMediaServer(ConnectionChange::MetadataLocks)]
final class LockMetadataInPlex extends AbstractMetadataLockTask implements TaskOptionValidator
{
    public const string OPTION_TITLES = 'lock_titles';
    public const string OPTION_SUMMARIES = 'lock_summaries';
    public const string OPTION_PARENTS = 'lock_seasons_and_series';
    public const string OPTION_SKIP_WRONG = 'skip_wrong_episodes';

    public const bool DEFAULT_TITLES = true;
    public const bool DEFAULT_SUMMARIES = true;
    public const bool DEFAULT_PARENTS = false;
    public const bool DEFAULT_SKIP_WRONG = true;

    /** The mark a dry run keeps of each series or movie it reaches. */
    private const string KEPT_REACHED = 'reached';

    /** What no lock of the task holds. */
    public const string STAYS_OPEN = 'Plex still changes images, cast, directors, and IDs. An image stays only when it was uploaded to Plex by hand.';

    #[\Override]
    public static function optionRefusal(array $options): ?string
    {
        return Cast::toBool($options[self::OPTION_TITLES] ?? false) || Cast::toBool($options[self::OPTION_SUMMARIES] ?? false)
            ? null
            : NameMark::fromStars('*Lock Titles* and *Lock Summaries* are both off, so there is nothing to do.');
    }

    #[\Override]
    protected function processSeries(MetadataLockRun $run, string $titlePath, array $paths, ?array $preview): LockResult
    {
        $recorder = $this->recorder();
        $options = new LockOptions(
            $this->fields([self::OPTION_TITLES => LockField::Title, self::OPTION_SUMMARIES => LockField::Summary]),
            Cast::toBool($this->taskRunOptions->get(self::OPTION_PARENTS, self::DEFAULT_PARENTS)),
            Cast::toBool($this->taskRunOptions->get(self::OPTION_SKIP_WRONG, self::DEFAULT_SKIP_WRONG)),
            $this->runOptions->isDryRun(),
            $recorder?->jobId(),
        );
        $result = $run->lock($titlePath, $paths, $options, $preview);
        if ($options->dryRun && $result->kind === LockResultKind::Would) {
            $recorder?->recordGroup(self::groupKey($titlePath), null, [self::KEPT_REACHED => true, self::KEPT_ITEMS => $result->preview]);
        }

        return $result;
    }

    /**
     * What the dry run this run carries out showed of the series or movie, an empty list for one
     * it reached and showed nothing of, and null for one it never reached, which a dry run that
     * Run for Real stopped leaves. A dry run marks the series it reaches here, before it asks a server.
     */
    #[\Override]
    protected function preview(string $titlePath): Result
    {
        if ($this->runOptions->isDryRun()) {
            $this->recorder()?->recordGroup(self::groupKey($titlePath), null, [self::KEPT_REACHED => true]);
        }
        $dryRunId = $this->runOptions->isDryRun() ? null : $this->runOptions->getRealRunOfJobId();
        if ($dryRunId === null) {
            return parent::preview($titlePath);
        }
        $kept = $this->keptBy($dryRunId, self::groupKey($titlePath));
        if ($kept->isFailure()) {
            return Result::databaseFailure('What the dry run showed of the series or movie could not be read')->withCause($kept)->withCategory(LogCategory::forClass(self::class));
        }

        return $kept->getValue() === []
            ? parent::preview($titlePath)
            : Result::successWithArray(self::items($kept->getValue()), '', LogLevel::Debug);
    }

    #[\Override]
    protected function fact(string $fields): MetadataChangeFact
    {
        return MetadataChangeFact::mediaServerFieldsLocked($fields);
    }

    #[\Override]
    protected function verb(): string
    {
        return 'locked';
    }

    private static function groupKey(string $titlePath): string
    {
        return 'metadata-lock-' . hash('sha256', $titlePath);
    }
}
