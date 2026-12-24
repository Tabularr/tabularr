<?php

declare(strict_types=1);

namespace App\Tasks\User\Manage;

use App\Config\Config;
use App\Config\Model\MediaKind;
use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionChange;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionRunWatch;
use App\Connections\Registry\OnlyConnectionOutages;
use App\Core\AppVersion;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ListWords;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\StringUtils;
use App\Core\ValueCatalog;
use App\Library\Paths\TitlePathResolver;
use App\Library\Release\ReleaseFactsParser;
use App\MediaManager\MediaManagerFileReaders;
use App\MediaManager\MediaManagerPathRouter;
use App\MediaManager\MediaManagerReleaseProfileEditors;
use App\MediaManager\MediaManagerTitleTaggers;
use App\MediaManager\Models\MediaManagerReleaseProfile;
use App\MediaManager\Models\ReleaseProfileFailure;
use App\MediaManager\ReleaseLocks\ReleaseLockKind;
use App\MediaManager\ReleaseLocks\ReleaseLockPlan;
use App\MediaManager\ReleaseLocks\ReleaseLockPlanner;
use App\MediaManager\ReleaseLocks\ReleaseLockState;
use App\MediaManager\ReleaseLocks\ReleaseProfileTerm;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Contracts\LeadsWithConnectionsNotReadInterface;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Models\BatchMode;
use App\Tasks\Batch\Models\ReportUnit;
use App\Tasks\Batch\Models\RunTitles;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\FileReportTagTone;
use App\Tasks\Batch\Results\ItemResult;
use App\Tasks\Batch\Results\MetadataChangeFact;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\ProcessOutcomeBuilder;
use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Batch\Results\TaskSkip;
use App\Tasks\Contracts\ReadsConnections;
use App\Tasks\Contracts\Schedulable;
use App\Tasks\Contracts\Task;
use App\Tasks\Contracts\Triggerable;
use App\Tasks\Execution\Models\TaskResultProfile;
use App\Tasks\Execution\TaskOptionRequirements;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Logging\BatchLogPresenter;

/**
 * Locks a series or movie in Sonarr or Radarr to a release group, a streaming service, or a word:
 * it gives the title a tag such as `lock-mark` and sees that a release profile requires MARK of
 * every title with that tag, so the app downloads only such releases for the title.
 *
 * A title gets at most one lock from each list, and {@see ReleaseLockPlanner} says which. The tag goes
 * on before the profile is added, because a tag alone locks nothing, so a run that stops between
 * the two leaves a title the next run finishes. A profile a person made is never changed.
 *
 * The class is not named after its label, because `bin/clean-retired-task-files.php` deletes an
 * `AddLockingTags.php`, the file of an earlier task, on every update.
 */
#[ReadsConnections(through: [ConnectionRunWatch::class], one: 'its titles were not locked', many: 'their titles were not locked')]
#[Task(
    resultProfile: TaskResultProfile::Metadata,
    changeVerb   : 'locked',
    resultWords  : ['noun' => 'series or movie', 'nouns' => 'series and movies', 'blocked' => 'not locked'],
    key          : '9c14f09e',
    label        : 'Add Locking Tags',
    writesFiles  : false,
    schedulable  : Schedulable::Yes,
    triggerable  : Triggerable::Yes,
    changesConnectedApps : true,
    description  : 'Sonarr or Radarr downloads each series or movie only from one release group or one streaming service, or only with a word you choose. Tabularr adds the tag and the release profile for it.',
    icon         : 'fa-anchor',
    category     : 'connections',
    defaults     : [
        'include_extensions'      => ['avi', 'mp4', 'm4v', 'ts', 'mkv'],
        'check_file_use'          => false,
        'skip_processed'          => false,
        self::RELEASE_GROUPS      => self::DEFAULT_TAG_LIST,
        self::STREAMING_SERVICES  => self::DEFAULT_TAG_LIST,
        self::WORDS               => self::DEFAULT_TAG_LIST,
        'opt_out_tag'             => self::DEFAULT_OPT_OUT_TAG,
    ],
    optionsSchema: [
        [
            'key'         => self::RELEASE_GROUPS,
            'type'        => 'tag-input',
            'suggest'     => ValueCatalog::ReleaseGroup,
            'label'       => 'Release Groups to Lock',
            'description' => 'A title is locked to the group in this list that most of its files come from, as Sonarr or Radarr records it.',
        ],
        [
            'key'         => self::STREAMING_SERVICES,
            'type'        => 'tag-input',
            'suggest'     => ValueCatalog::StreamingService,
            'label'       => 'Streaming Services to Lock',
            'description' => 'A title is locked to the service in this list that most of its file names carry, such as AMZN.',
        ],
        [
            'key'         => self::WORDS,
            'type'        => 'tag-input',
            'label'       => 'Words to Lock',
            'description' => 'A title is locked to the word in this list that most of its file names carry, such as 1080p or DUAL. The word has to stand in the names of the releases too.',
        ],
        [
            'key'         => 'opt_out_tag',
            'type'        => 'text',
            'label'       => 'Opt-Out Tag',
            'description' => 'A title carrying this tag in Sonarr or Radarr is skipped. Leave blank to lock every title that fits.',
        ],
    ],
    notice       : [
        'message' => 'A locked title downloads nothing else, so it can miss an episode that its release group never releases. To unlock a title, take its tag off in Sonarr or Radarr.',
        'type'    => 'info',
    ],
    mutatesFiles : false,
    requiredConnections: [ConnectionRole::MediaManager],
    connectionKinds: [MediaKind::Series, MediaKind::Movie],
    reportUnit   : ReportUnit::Title,
)]
class LockTitlesToReleases extends AbstractFilenameTagTask implements LeadsWithConnectionsNotReadInterface
{
    public const string RELEASE_GROUPS = 'release_groups';
    public const string STREAMING_SERVICES = 'streaming_services';
    public const string WORDS = 'words';

    #[SkipReason(when: 'Sonarr or Radarr has no series or movie at the title\'s folder.', blocked: true)]
    private const string NOT_HELD = '{manager} does not hold this title';

    #[SkipReason(when: '*Allow Adding Release Profiles* is off in the connection. A dry run needs no permission.', blocked: true)]
    private const string NOT_ALLOWED = "Allow Adding Release Profiles is off in Tabularr's {manager} connection";

    #[SkipReason(when: 'A release profile that is on already holds the title to one release group, streaming service, or word, whoever made it. The details name the profile.')]
    private const string LOCKED_ALREADY = 'The title is already locked to {value}';

    #[SkipReason(when: 'Two release profiles hold the title to two release groups or two streaming services, so every release fails one of them. Tabularr removes neither, because a person can have added both.', blocked: true)]
    private const string LOCKED_TWICE = 'The title is locked to {values} at once, so no release fits it';

    #[SkipReason(when: 'The title has the tag, and the release profile of that tag is off in Sonarr or Radarr. Tabularr never turns on a release profile a person turned off.', blocked: true)]
    private const string LOCK_IS_OFF = 'The release profile that locks the title to {value} is off';

    #[SkipReason(when: 'None of the title\'s files comes from a release group or a streaming service in the lists, and no file name carries a word in them.')]
    private const string NONE_LISTED = 'No file of the title fits the lists';

    #[SkipReason(when: 'Two names give the same tag, as `E.N.D` and `E-N-D` both give `lock-e-n-d`, and a release profile already uses the tag for the other one.', blocked: true)]
    private const string TAG_TAKEN = 'The tag {tag} already locks titles to {value}';

    #[SkipReason(when: 'A tag in Sonarr and Radarr holds only the letters A to Z, digits, and hyphens, and the name has none of them.', blocked: true)]
    private const string NO_TAG = '{manager} cannot hold a tag for {value}';

    #[SkipReason(when: 'Sonarr or Radarr kept a release profile without its tag earlier in the run, so Tabularr adds no more profiles there.', blocked: true)]
    private const string ENDED = 'The run added no more release profiles to {manager}';

    private const string NO_FILES_ANSWER = 'The media manager did not answer when Tabularr asked for the files of this title';
    private const string NO_PROFILES_ANSWER = 'The media manager did not answer when Tabularr asked for its release profiles';
    private const string PROFILE_NOT_ADDED = 'Could not add the release profile';
    private const string PROFILE_WITHOUT_TAG = 'The media manager kept a release profile without its tag, so Tabularr deleted that profile';
    private const string PROFILE_LEFT = 'The media manager may hold a release profile without a tag, which holds for every title';

    /**
     * What the run did with each title of the batch, as a call that makes the outcome of one of its
     * files, keyed by the title's folder.
     *
     * @var array<string, \Closure(): Result<ProcessOutcome>>
     */
    private array $settled = [];

    /**
     * The release profiles of each connection, read once a run, with the ones the run added or, on a
     * dry run, would add. Keyed by the connection's config key.
     *
     * @var array<string, list<MediaManagerReleaseProfile>>
     */
    private array $profiles = [];

    /**
     * Why the run adds no more release profiles to a connection, as one sentence, by config key.
     *
     * @var array<string, string>
     */
    private array $ended = [];

    public function __construct(
        Config           $config,
        LoggerInterface  $logger,
        ResultHandler    $resultHandler,
        MediaManagerPathRouter   $router,
        MediaManagerTitleTaggers $taggers,
        ReleaseFactsParser $releaseFactsParser,
        TaskRunOptions   $taskRunOptions,
        BatchLogPresenter $presenter,
        MediaManagerSatelliteRepository $mediaManagerFiles,
        MediaManagerFileReaders $fileReaders,
        StringUtils $stringUtils,
        private readonly MediaManagerReleaseProfileEditors $profileEditors,
        private readonly ConnectionRegistry $connections,
        private readonly ReleaseLockPlanner $planner,
        private readonly TitlePathResolver $titlePathResolver,
    ) {
        parent::__construct($config, $logger, $resultHandler, $router, $taggers, $releaseFactsParser, $taskRunOptions, $presenter, $mediaManagerFiles, $fileReaders, $stringUtils);
    }

    #[\Override]
    public static function optionRefusal(array $options): ?string
    {
        return array_any([self::RELEASE_GROUPS, self::STREAMING_SERVICES, self::WORDS], static fn(string $list): bool => TaskOptionRequirements::isSet($options[$list] ?? null))
            ? null
            : NameMark::fromStars('*Add Locking Tags* requires *Release Groups to Lock*, *Streaming Services to Lock*, or *Words to Lock*.');
    }

    #[\Override]
    protected function tagsReleaseGroups(): bool
    {
        return true;
    }

    #[\Override]
    public function getDefaultBatchMode(): string
    {
        return BatchMode::TITLE;
    }

    #[\Override]
    public function beforeRunOfTitles(RunTitles $titles, ?\Closure $report = null): void
    {
        parent::beforeRunOfTitles($titles, $report);
        $this->settled = [];
        $this->profiles = [];
        $this->ended = [];
    }

    #[\Override]
    public function beforeBatch(BatchContext $batch): void
    {
        parent::beforeBatch($batch);
        $this->settled = [];
    }

    /** The sentence that opens the run's closing line when an app kept a release profile without its tag. */
    #[\Override]
    public function connectionsNotReadLead(): string
    {
        return implode(' ', $this->ended);
    }

    #[\Override]
    public function connectionsNotReadKeys(): array
    {
        return [];
    }

    #[\Override]
    public function leadOnlyOutages(): ?OnlyConnectionOutages
    {
        return null;
    }

    /** The first file of a title locks the title, and every file of it carries the outcome. */
    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $title = $this->titleOf($taskRunFile);
        $this->settled[$title] ??= $this->settleTitle($taskRunFile);

        return ($this->settled[$title])();
    }

    /** The title folder of the file, whose season folder is no title of its own. */
    private function titleOf(TaskRunFile $file): string
    {
        $title = $file->getTitlePath() ?? $this->titlePathResolver->getTitlePath($file->getRealPath());

        return $title !== '' ? $title : self::titleKey($file);
    }

    /** @return \Closure(): Result<ProcessOutcome> */
    private function settleTitle(TaskRunFile $file): \Closure
    {
        $path = $file->getRealPath();
        $tagger = $this->tagger($path, 'getTags');
        $editor = $this->router->serviceFor($this->profileEditors, $path, 'releaseProfiles');
        $key = $this->router->connectionKey($path);
        $connection = $this->connections->getConnection($key);
        if ($tagger === null || $editor === null || $connection === null) {
            return $this->skipped($file, TaskSkip::of(self::NO_MEDIA_MANAGER));
        }
        $manager = $this->router->connectionName($path);

        $tags = $tagger->tagLabels($path);
        if ($tags === null) {
            return $this->notAnswered($manager, static fn(string $line, LogLevel $level): Result => Result::dependencyFailure(self::NO_TAGS_ANSWER . "\n" . $line, $level));
        }
        $optOutTag = $this->optOutTagAmong($tags);
        if ($optOutTag !== null) {
            return $this->skipped($file, TaskSkip::of(self::OPTED_OUT, tag: $optOutTag));
        }
        $files = $this->titleFiles($file);
        if ($files === false) {
            return $this->notAnswered($manager, static fn(string $line, LogLevel $level): Result => Result::dependencyFailure(self::NO_FILES_ANSWER . "\n" . $line, $level));
        }
        if ($files === null) {
            return $this->skipped($file, TaskSkip::of(self::NOT_HELD, manager: $manager));
        }
        if (!isset($this->profiles[$key])) {
            $read = $editor->releaseProfiles($path)->log($this->resultHandler, __METHOD__);
            if ($read->isFailure()) {
                return $this->notAnswered($manager, static fn(string $line, LogLevel $level): Result => Result::dependencyFailure(self::NO_PROFILES_ANSWER . "\n" . $line, $level));
            }
            $this->profiles[$key] = $read->getValue();
        }

        $plans = $this->plans($files, $tags, $this->profiles[$key]);
        $toLock = array_values(array_filter($plans, static fn(ReleaseLockPlan $plan): bool => $plan->state === ReleaseLockState::ToLock));
        if ($toLock === []) {
            return $this->left($file, $plans, $manager);
        }
        $allowed = $connection->allows(ConnectionChange::ReleaseProfiles);
        $dryRun = $this->runOptions->isDryRun();
        if (!$allowed && !$dryRun) {
            return $this->skipped($file, TaskSkip::of(self::NOT_ALLOWED, manager: $connection->name)->withDetail(FileReportDetail::text(ConnectionChange::ReleaseProfiles->turnOnIn($connection))));
        }
        if (isset($this->ended[$key]) && !$dryRun) {
            return $this->skipped($file, TaskSkip::of(self::ENDED, manager: $manager)->withDetail(FileReportDetail::text($this->ended[$key])));
        }

        $facts = [];
        $added = [];
        $lines = [];
        foreach ($toLock as $plan) {
            if ($plan->addsTag) {
                $sent = $dryRun ? Result::successWithBool(true) : $tagger->addTag($path, $plan->tag)->log($this->resultHandler, __METHOD__);
                if ($sent->isFailure()) {
                    return $this->failed($file, Result::commandFailure('Could not update the tags')->withCause($sent), $facts, $added);
                }
                if (!$sent->getValue()) {
                    $skip = TaskSkip::of(self::TAG_NOT_TAKEN)->withDetail(FileReportDetail::output($sent->getMessage()));

                    return $facts === [] ? $this->skipped($file, $skip) : $this->failed($file, Result::commandFailure('Could not update the tags')->withCause($sent), $facts, $added);
                }
                $added[] = $plan->tag;
                $facts[] = MetadataChangeFact::mediaManagerTagAdded($plan->tag);
            }
            if ($plan->profile === null) {
                $name = self::profileName($plan->value);
                $sent = $dryRun
                    ? Result::successWithObject(new MediaManagerReleaseProfile(0, $name, true, [$plan->kind->term($plan->value)], [$plan->tag]))
                    : $editor->addReleaseProfile($path, $name, $plan->kind->term($plan->value), $plan->tag)->log($this->resultHandler, __METHOD__);
                if ($sent->isFailure()) {
                    return $this->profileNotAdded($file, $sent, $key, $manager, $name, $facts, $added);
                }
                $this->profiles[$key][] = $sent->getValue();
                $facts[] = MetadataChangeFact::releaseProfileAdded($name);
            }
            array_push($lines, ...$this->lockLines($plan, $manager, $dryRun));
        }
        foreach ($plans as $plan) {
            if ($plan->state !== ReleaseLockState::ToLock && $plan->state !== ReleaseLockState::NoneListed) {
                $lines[] = $this->reason($plan, $manager)->reason . '.';
            }
        }
        if (!$allowed) {
            $lines[] = ConnectionChange::ReleaseProfiles->isOffIn($connection);
        }

        $locked = array_values(array_filter($toLock, static fn(ReleaseLockPlan $plan): bool => $plan->profile === null || $plan->profile->enabled));
        $verb = $dryRun ? 'Would lock to ' : 'Locked to ';
        $report = FileReport::summary($locked !== []
            ? $verb . self::values($locked) . ' in ' . $manager
            : ($dryRun ? 'Would add ' : 'Added ') . CountFormatter::withNoun(count($added), 'tag', 'tags') . ' in ' . $manager . ', whose release profile is off');
        if ($added !== []) {
            $report = $report->withDetail(self::addedTags($added));
        }
        foreach ($lines as $line) {
            $report = $report->withDetail(FileReportDetail::text($line));
        }
        $this->reportUnit($file, $report);
        $this->logger->info(($dryRun ? 'Would lock ' : 'Locked ') . LogText::name(basename(PathNormalizer::toUnix($this->titleOf($file)))) . ' to ' . LogText::name(self::values($toLock)) . '.');

        return static function () use ($dryRun, $facts, $report): Result {
            $builder = new ProcessOutcomeBuilder();
            if ($dryRun) {
                return Result::successWithObject($builder->markWouldChange()->report($report)->build());
            }
            foreach ($facts as $fact) {
                $builder->recordMetadataChange($fact);
            }

            return Result::successWithObject($builder->report($report)->build());
        };
    }

    /**
     * What each list with a value in it means for the title.
     *
     * @param array<string, string> $files The release group of each file of the title, by its path.
     * @param list<string> $tags
     * @param list<MediaManagerReleaseProfile> $profiles
     * @return non-empty-list<ReleaseLockPlan>
     */
    private function plans(array $files, array $tags, array $profiles): array
    {
        $names = array_map(static fn(int|string $path): string => basename(PathNormalizer::toUnix((string) $path)), array_keys($files));
        $plans = [];
        // A group is often typed with the hyphen it stands behind in a release name.
        $groups = array_values(array_filter(array_map(static fn(string $group): string => ltrim($group, '-'), $this->listed(self::RELEASE_GROUPS))));
        if ($groups !== []) {
            $recorded = array_values(array_map(static fn(string $group): array => trim($group) === '' ? [] : [trim($group)], $files));
            $plans[] = $this->planner->plan(ReleaseLockKind::ReleaseGroup, $groups, $recorded, $tags, $profiles);
        }
        $services = $this->listed(self::STREAMING_SERVICES);
        if ($services !== []) {
            $carried = array_map(function (string $name) use ($services): array {
                $service = $this->releaseFactsParser->parse($name, $services)->streamingService;

                return $service === null ? [] : [$service];
            }, $names);
            $plans[] = $this->planner->plan(ReleaseLockKind::StreamingService, array_map(strtoupper(...), $services), $carried, $tags, $profiles, array_map(strtoupper(...), SettingsRegistry::RELEASE_STREAMING_SERVICES));
        }
        $words = $this->listed(self::WORDS);
        if ($words !== [] || $plans === []) {
            $carried = array_map(static fn(string $name): array => array_values(array_filter($words, static fn(string $word): bool => ReleaseProfileTerm::matches(ReleaseLockKind::Word->term($word), $name))), $names);
            $plans[] = $this->planner->plan(ReleaseLockKind::Word, $words, $carried, $tags, $profiles);
        }

        return $plans;
    }

    /** @return list<string> The values of a list option as a person spelled them, each once. */
    private function listed(string $option): array
    {
        $listed = [];
        $raw = $this->taskRunOptions->get($option, self::DEFAULT_TAG_LIST);
        foreach (is_array($raw) ? $raw : [] as $value) {
            $value = is_scalar($value) ? trim((string) $value) : '';
            if ($value !== '') {
                $listed[strtolower($value)] ??= $value;
            }
        }

        return array_values($listed);
    }

    /**
     * The outcome of a title with nothing to add. A problem a person can mend leads, then a lock that
     * is there, and the other lists' reasons follow as lines of their own.
     *
     * @param non-empty-list<ReleaseLockPlan> $plans
     * @return \Closure(): Result<ProcessOutcome>
     */
    private function left(TaskRunFile $file, array $plans, string $manager): \Closure
    {
        $rank = static fn(ReleaseLockPlan $plan): int => match ($plan->state) {
            ReleaseLockState::Locked => 1,
            ReleaseLockState::NoneListed => 2,
            default => 0,
        };
        usort($plans, static fn(ReleaseLockPlan $a, ReleaseLockPlan $b): int => $rank($a) <=> $rank($b));
        $skip = $this->reason($plans[0], $manager);
        foreach ($plans as $index => $plan) {
            if ($index > 0 && $plan->state !== ReleaseLockState::NoneListed) {
                $skip = $skip->withDetail(FileReportDetail::text($this->reason($plan, $manager)->reason . '.'));
            }
            foreach ($this->heldLines($plan, $manager) as $line) {
                $skip = $skip->withDetail(FileReportDetail::text($line));
            }
        }

        return $rank($plans[0]) === 0 ? $this->skipped($file, $skip) : $this->unchanged($file, $skip);
    }

    /** Why the title keeps what it has under one list. */
    private function reason(ReleaseLockPlan $plan, string $manager): TaskSkip
    {
        return match ($plan->state) {
            ReleaseLockState::Locked      => TaskSkip::of(self::LOCKED_ALREADY, value: ListWords::joined([$plan->value, ...$plan->others])),
            ReleaseLockState::LockedTwice => TaskSkip::of(self::LOCKED_TWICE, values: ListWords::joined([$plan->value, ...$plan->others])),
            ReleaseLockState::Off         => TaskSkip::of(self::LOCK_IS_OFF, value: $plan->value),
            ReleaseLockState::TagTaken    => TaskSkip::of(self::TAG_TAKEN, tag: $plan->tag, value: ListWords::joined($plan->others)),
            ReleaseLockState::NoTag       => TaskSkip::of(self::NO_TAG, manager: $manager, value: $plan->value),
            ReleaseLockState::NoneListed, ReleaseLockState::ToLock => TaskSkip::of(self::NONE_LISTED),
        };
    }

    /**
     * What a person reads about a lock the run adds: the profile, what the app downloads from now
     * on, and which files decided it.
     *
     * @return list<string>
     */
    private function lockLines(ReleaseLockPlan $plan, string $manager, bool $dryRun): array
    {
        $lines = [match (true) {
            $plan->profile === null => sprintf('%s the release profile "%s".', $dryRun ? 'Would add' : 'Added', self::profileName($plan->value)),
            $plan->profile->id === 0 => sprintf('This run would add %s with an earlier title.', self::profileOf($plan->profile)),
            $plan->profile->enabled => sprintf('%s is there for the tag already.', ucfirst(self::profileOf($plan->profile))),
            default => sprintf('%s is off in %s, so the tag locks nothing until you turn it on.', ucfirst(self::profileOf($plan->profile)), $manager),
        }];
        if ($plan->profile === null || $plan->profile->enabled) {
            $lines[] = sprintf('%s %s only releases %s for this title.', $manager, $dryRun ? 'would download' : 'now downloads', match ($plan->kind) {
                ReleaseLockKind::ReleaseGroup => 'from the group ' . $plan->value,
                ReleaseLockKind::StreamingService => 'from the streaming service ' . $plan->value,
                ReleaseLockKind::Word => 'with ' . $plan->value . ' in their names',
            });
        }

        return [...$lines, ...self::decidedBy($plan), ...self::limits($plan->profile, $manager)];
    }

    /**
     * What a person reads about a lock the title has: the profile that locks it, and that the title
     * keeps it where most of its files are something else.
     *
     * @return list<string>
     */
    private function heldLines(ReleaseLockPlan $plan, string $manager): array
    {
        if ($plan->profile === null || $plan->state === ReleaseLockState::TagTaken) {
            return [];
        }
        $lines = $plan->state === ReleaseLockState::Off
            ? [sprintf('%s locks nothing until you turn it on in %s.', ucfirst(self::profileOf($plan->profile)), $manager)]
            : [sprintf('%s locks it.', ucfirst(self::profileOf($plan->profile)))];

        return [...$lines, ...self::decidedBy($plan), ...self::limits($plan->profile, $manager)];
    }

    /**
     * How many of the title's files have the value, where not all of them do.
     *
     * @return list<string>
     */
    private static function decidedBy(ReleaseLockPlan $plan): array
    {
        $most = (string) (array_key_first($plan->counts) ?? '');
        if ($most !== '' && strcasecmp($most, $plan->value) !== 0) {
            return [self::filesWith($plan, $most) . ', but the title keeps the lock it has.'];
        }
        if ($most === '' || $plan->counts[$most] === $plan->files) {
            return [];
        }
        $others = [];
        foreach (array_slice($plan->counts, 1, null, true) as $value => $count) {
            $others[] = CountFormatter::format($count) . ($plan->kind === ReleaseLockKind::Word ? ' with ' : ' from ') . $value;
        }

        return [self::filesWith($plan, $most) . ($others === [] ? '' : ', and ' . ListWords::joined($others)) . '.'];
    }

    /** The files of the title with one value, such as "2 of its 4 files are from MARK" or "Its file has 1080p in its name". */
    private static function filesWith(ReleaseLockPlan $plan, string $value): string
    {
        $count = $plan->counts[$value];
        $all = $count === $plan->files;
        $which = $all ? 'Its ' . CountFormatter::noun($count, 'file', 'files') : sprintf('%s of its %s files', CountFormatter::format($count), CountFormatter::format($plan->files));

        return $which . ' ' . ($plan->kind === ReleaseLockKind::Word
            ? sprintf($count === 1 ? 'has %s in its name' : 'have %s in their names', $value)
            : ($count === 1 ? 'is from ' : 'are from ') . $value);
    }

    /**
     * Where a release profile a person made reaches further or less far than the title's lock.
     *
     * @return list<string>
     */
    private static function limits(?MediaManagerReleaseProfile $profile, string $manager): array
    {
        $lines = [];
        if ($profile !== null && $profile->tags === []) {
            $lines[] = sprintf('That release profile has no tag, so it holds for every title in %s.', $manager);
        }
        if ($profile !== null && $profile->someIndexersOnly) {
            $lines[] = 'That release profile holds only for the indexers it names.';
        }

        return $lines;
    }

    /** The name of a release profile Tabularr adds, which says in Sonarr and Radarr where it comes from. */
    private static function profileName(string $value): string
    {
        return AppVersion::NAME . ': Lock to ' . $value;
    }

    /** A profile as a sentence names it. Radarr before version 5 gives its restrictions no name. */
    private static function profileOf(MediaManagerReleaseProfile $profile): string
    {
        return $profile->name === '' ? 'a release profile with no name' : 'the release profile "' . $profile->name . '"';
    }

    /** @param non-empty-list<ReleaseLockPlan> $plans */
    private static function values(array $plans): string
    {
        return ListWords::joined(array_map(static fn(ReleaseLockPlan $plan): string => $plan->value, $plans));
    }

    /** @param list<string> $tags */
    private static function addedTags(array $tags): FileReportDetail
    {
        return FileReportDetail::tags('Added', array_map(static fn(string $tag): array => ['text' => $tag], $tags), FileReportTagTone::Added);
    }

    /**
     * The failed outcome of a title whose tag went on and whose release profile did not. An app that
     * keeps a profile without its tag would do so for the next one too, so the run adds no more there.
     *
     * @param Result<MediaManagerReleaseProfile> $failure
     * @param list<MetadataChangeFact> $facts
     * @param list<string> $added
     * @return \Closure(): Result<ProcessOutcome>
     */
    private function profileNotAdded(TaskRunFile $file, Result $failure, string $key, string $manager, string $name, array $facts, array $added): \Closure
    {
        $reason = $failure->getFailureReason();
        if ($reason === ReleaseProfileFailure::KeptWithoutTag) {
            $this->ended[$key] = sprintf('%s kept the release profile "%s" without its tag, so Tabularr deleted that profile and added no more there.', $manager, $name);
        } elseif ($reason === ReleaseProfileFailure::LeftWithoutTag) {
            $this->ended[$key] = sprintf('%s may hold the release profile "%s" without a tag, which holds for every title, so delete it in %s.', $manager, $name, $manager);
        }

        return $this->failed($file, (match ($reason) {
            ReleaseProfileFailure::KeptWithoutTag => Result::commandFailure(self::PROFILE_WITHOUT_TAG, LogLevel::Error),
            ReleaseProfileFailure::LeftWithoutTag => Result::commandFailure(self::PROFILE_LEFT, LogLevel::Error),
            default => Result::commandFailure(self::PROFILE_NOT_ADDED, LogLevel::Warning),
        })->withCause($failure), $facts, $added);
    }

    /**
     * The failed outcome of a title, with the tags the app took before the failure, which the next run
     * finds and finishes.
     *
     * @param Result<never> $failure
     * @param list<MetadataChangeFact> $facts
     * @param list<string> $added
     * @return \Closure(): Result<ProcessOutcome>
     */
    private function failed(TaskRunFile $file, Result $failure, array $facts, array $added): \Closure
    {
        $report = FileReport::failure($failure->withCategory(LogCategory::forClass(self::class))->log($this->resultHandler, __METHOD__));
        if ($added !== []) {
            $report = $report->withDetail(self::addedTags($added))
                ->withDetail(FileReportDetail::text('The tag locks nothing yet, and the next run finishes the lock.'));
        }

        $this->reportUnit($file, $report);

        return static function () use ($facts, $report): Result {
            $builder = new ProcessOutcomeBuilder();
            foreach ($facts as $fact) {
                $builder->recordMetadataChange($fact);
            }

            return Result::successWithObject($builder->markFailed()->report($report)->build());
        };
    }

    /**
     * @param \Closure(string, LogLevel): Result<never> $failure The failure, given its second line and its level.
     * @return \Closure(): Result<ProcessOutcome>
     */
    private function notAnswered(string $manager, \Closure $failure): \Closure
    {
        return fn(): Result => $failure($manager . ' gave no answer.', $this->failureLevel($manager));
    }

    /** @return \Closure(): Result<ProcessOutcome> */
    private function skipped(TaskRunFile $file, TaskSkip $skip): \Closure
    {
        $this->reportUnit($file, $skip);

        return static fn(): Result => ItemResult::skipped($skip, null);
    }

    /** @return \Closure(): Result<ProcessOutcome> */
    private function unchanged(TaskRunFile $file, TaskSkip $skip): \Closure
    {
        $this->reportUnit($file, $skip);

        return static fn(): Result => ItemResult::unchanged($skip);
    }
}
