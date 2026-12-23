<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Manage;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionChange;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Servarr\Models\ServarrApiFile;
use App\Connections\Servarr\Updates\ServarrProcessor;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\StringUtils;
use App\Library\Paths\TitlePathResolver;
use App\Library\Release\ReleaseFactsParser;
use App\MediaManager\MediaManagerFileReaders;
use App\MediaManager\MediaManagerReleaseProfileEditor;
use App\MediaManager\MediaManagerReleaseProfileEditors;
use App\MediaManager\MediaManagerTitleTaggers;
use App\MediaManager\Models\MediaManagerReleaseProfile;
use App\MediaManager\Models\ReleaseProfileFailure;
use App\MediaManager\ReleaseLocks\ReleaseLockKind;
use App\MediaManager\ReleaseLocks\ReleaseLockPlanner;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\MetadataChangeFact;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\User\Manage\LockTitlesToReleases;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\ProvidesBatchLogPresenter;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\MediaManager\MediaManagerPorts;

/**
 * Add Locking Tags against a Sonarr kept in memory: its series with their tags and files, and its
 * release profiles.
 */
final class LockTitlesToReleasesTest extends TestCase
{
    use ProvidesBatchLogPresenter;

    private const string SHOW = '/library/Show (2020)';
    private const string OTHER = '/library/Other (2021)';

    /** @var array<string, list<string>|null> the tags of each series, null for one Sonarr does not answer for */
    private array $tags = [];

    /** @var array<string, array<string, string>> the group of each file of each series */
    private array $files = [];

    /** @var list<MediaManagerReleaseProfile> */
    private array $profiles = [];

    /** @var list<string> each change Sonarr was sent, in order */
    private array $sent = [];

    /** @var Result<MediaManagerReleaseProfile>|null what Sonarr answers an added profile with, null for a good answer */
    private ?Result $profileAnswer = null;

    private bool $profilesAnswer = true;
    private bool $allowed = true;
    private bool $dryRun = false;
    private SpyLogger $logger;

    protected function setUp(): void
    {
        $this->logger = new SpyLogger();
        $this->tags = [self::SHOW => [], self::OTHER => []];
        $this->files = [self::SHOW => ['Season 01/Show - S01E01 -MARK.mkv' => 'MARK'], self::OTHER => ['Other - S01E01 -MARK.mkv' => 'MARK']];
    }

    /** @param array<string, mixed> $options */
    private function task(array $options = ['release_groups' => ['MARK', 'GROUP']]): LockTitlesToReleases
    {
        $servarr = self::createStub(ServarrProcessor::class);
        $servarr->method('getTags')->willReturnCallback(function (string $path): ?array {
            $tags = $this->tags[self::seriesOf($path)];

            return $tags === null ? null : array_map(static fn(string $label): array => ['id' => 1, 'label' => $label, 'tag' => []], $tags);
        });
        $servarr->method('addTag')->willReturnCallback(function (string $path, string $tag): Result {
            $this->sent[] = 'tag ' . basename(self::seriesOf($path)) . ' ' . $tag;
            $this->tags[self::seriesOf($path)][] = $tag;

            return Result::successWithBool(true);
        });
        $servarr->method('getFilesByTitlePath')->willReturnCallback(fn(string $path): array => array_map(
            static fn(string $name, string $group): ServarrApiFile => ServarrApiFile::fromApiData(['seriesId' => 1, 'relativePath' => $name, 'releaseGroup' => $group], 'seriesId'),
            array_keys($this->files[self::seriesOf($path)]),
            $this->files[self::seriesOf($path)],
        ));
        $editor = self::createStub(MediaManagerReleaseProfileEditor::class);
        $editor->method('releaseProfiles')->willReturnCallback(fn(): Result => $this->profilesAnswer ? Result::successWithArray($this->profiles) : Result::dependencyFailure('Connection refused'));
        $editor->method('addReleaseProfile')->willReturnCallback(function (string $path, string $name, string $term, string $tag): Result {
            $this->sent[] = 'profile ' . $name . ' ' . $tag;
            if ($this->profileAnswer !== null) {
                return $this->profileAnswer;
            }

            return Result::successWithObject($this->profiles[] = new MediaManagerReleaseProfile(count($this->profiles) + 1, $name, true, [$term], [$tag]));
        });
        $connections = self::createStub(ConnectionRegistry::class);
        $connections->method('getConnection')->willReturn(new Connection('sonarr_main', 'Main', 'sonarr', true, 'host', 1, false, '', 'key', '', allowedChanges: $this->allowed ? [ConnectionChange::ReleaseProfiles] : []));
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('isDryRun')->willReturn($this->dryRun);
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn($runOptions);
        $taskOptions = new TaskRunOptions();
        $taskOptions->initialize($options);
        $strings = new StringUtils($this->logger);
        $titles = self::createStub(TitlePathResolver::class);
        $titles->method('getTitlePath')->willReturnCallback(self::seriesOf(...));

        return new LockTitlesToReleases(
            $config,
            $this->logger,
            new ResultHandler($this->logger),
            MediaManagerPorts::router($this->logger),
            new MediaManagerTitleTaggers(MediaManagerPorts::keyed(MediaManagerPorts::servarrRecords($servarr))),
            new ReleaseFactsParser(),
            $taskOptions,
            $this->silentBatchLogPresenter(),
            self::createStub(MediaManagerSatelliteRepository::class),
            new MediaManagerFileReaders(MediaManagerPorts::keyed(MediaManagerPorts::servarrRecords($servarr))),
            $strings,
            new MediaManagerReleaseProfileEditors(['sonarr' => $editor]),
            $connections,
            new ReleaseLockPlanner($strings),
            $titles,
        );
    }

    private static function seriesOf(string $path): string
    {
        return str_starts_with($path, self::OTHER) ? self::OTHER : self::SHOW;
    }

    private static function settle(LockTitlesToReleases $task, string $series = self::SHOW, string $file = '/Season 01/a.mkv'): ProcessOutcome
    {
        $item = new TaskRunFile($series . $file);
        $result = $task->processItem($item);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);

        return $outcome;
    }

    /** @return list<string> the summary of the outcome's report, then each line under it, without the marks of names */
    private static function says(ProcessOutcome $outcome): array
    {
        self::assertNotNull($outcome->report);

        return [NameMark::plain($outcome->report->summary), ...array_map(
            static fn(FileReportDetail $detail): string => NameMark::plain($detail->text !== '' ? $detail->text : $detail->label . ': ' . implode(', ', array_column($detail->items, 'text'))),
            $outcome->report->details,
        )];
    }

    public function testATitleGetsTheTagAndThenTheProfile(): void
    {
        $task = $this->task();
        $outcome = self::settle($task);

        self::assertSame(['tag Show (2020) lock-mark', 'profile Tabularr: Lock to MARK lock-mark'], $this->sent);
        self::assertTrue($outcome->changed);
        self::assertSame(
            ['Media manager tag added: lock-mark', 'Release profile added: Tabularr: Lock to MARK'],
            array_map(static fn(MetadataChangeFact $fact): string => $fact->describe(), $outcome->metadataChanges),
        );
        self::assertSame(['Locked to MARK in Main', 'Added: lock-mark', 'Added the release profile "Tabularr: Lock to MARK".', 'Main now downloads only releases from the group MARK for this title.'], self::says($outcome));

        self::assertSame(self::says($outcome), self::says(self::settle($task, file: '/Season 01/b.mkv')), 'Each file of the title carries the outcome.');
        self::assertCount(2, $this->sent);
    }

    public function testOneProfileServesEveryTitleOfItsTag(): void
    {
        $task = $this->task();
        self::settle($task);
        $outcome = self::settle($task, self::OTHER);

        self::assertSame(['tag Show (2020) lock-mark', 'profile Tabularr: Lock to MARK lock-mark', 'tag Other (2021) lock-mark'], $this->sent);
        self::assertContains('The release profile "Tabularr: Lock to MARK" is there for the tag already.', self::says($outcome));
    }

    public function testASecondRunAddsNothing(): void
    {
        self::settle($this->task());
        $this->sent = [];
        $outcome = self::settle($this->task());

        self::assertSame([], $this->sent);
        self::assertTrue($outcome->isEvaluated() && !$outcome->hasEffect());
        self::assertSame(['The title is already locked to MARK', 'The release profile "Tabularr: Lock to MARK" locks it.'], self::says($outcome));
    }

    public function testADryRunSendsNothingAndListsEachProfileOnce(): void
    {
        $this->dryRun = true;
        $this->allowed = false;
        $task = $this->task();
        $first = self::settle($task);
        $second = self::settle($task, self::OTHER);

        self::assertSame([], $this->sent);
        self::assertTrue($first->wouldChange && $second->wouldChange);
        self::assertSame([], $first->metadataChanges);
        self::assertSame(['Would lock to MARK in Main', 'Added: lock-mark', 'Would add the release profile "Tabularr: Lock to MARK".', 'Main would download only releases from the group MARK for this title.'], array_slice(self::says($first), 0, 4));
        self::assertStringStartsWith("Allow Adding Release Profiles is off in Tabularr's Main connection.", self::says($first)[4]);
        self::assertContains('This run would add the release profile "Tabularr: Lock to MARK" with an earlier title.', self::says($second));
        self::assertNotContains('Would add the release profile "Tabularr: Lock to MARK".', self::says($second));
    }

    public function testWithoutThePermissionNothingIsSent(): void
    {
        $this->allowed = false;
        $outcome = self::settle($this->task());

        self::assertSame([], $this->sent);
        self::assertTrue($outcome->isSkipped());
        self::assertSame(["Allow Adding Release Profiles is off in Tabularr's Main connection", 'Open Main on the Connections page of Settings, and turn on Allow Adding Release Profiles under Sonarr Permissions.'], self::says($outcome));
    }

    public function testATitleOfTwoListedGroupsSaysWhichDecided(): void
    {
        $this->files[self::SHOW] = ['a.mkv' => 'GROUP', 'b.mkv' => 'GROUP', 'c.mkv' => 'MARK', 'd.mkv' => 'OTHER'];
        $outcome = self::settle($this->task());

        self::assertSame('tag Show (2020) lock-group', $this->sent[0]);
        self::assertContains('2 of its 4 files are from GROUP, and 1 from MARK.', self::says($outcome));
    }

    /** A title a person locked to GROUP by hand would download nothing with a second lock. */
    public function testATitleLockedByHandKeepsItsLock(): void
    {
        $this->tags[self::SHOW] = ['my-shows'];
        $this->profiles = [new MediaManagerReleaseProfile(3, 'Mine', true, ['-GROUP'], ['my-shows'])];
        $outcome = self::settle($this->task());

        self::assertSame([], $this->sent);
        self::assertSame(['The title is already locked to GROUP', 'The release profile "Mine" locks it.', 'Its file is from MARK, but the title keeps the lock it has.'], self::says($outcome));
    }

    public function testAProfileThatIsOffStaysOffAndTheRowSaysSo(): void
    {
        $this->profiles = [new MediaManagerReleaseProfile(3, 'Mine', false, ['-MARK'], ['lock-mark'])];
        $first = self::settle($this->task());
        self::assertSame(['tag Show (2020) lock-mark'], $this->sent);
        self::assertSame(['Added 1 tag in Main, whose release profile is off', 'Added: lock-mark', 'The release profile "Mine" is off in Main, so the tag locks nothing until you turn it on.'], self::says($first));

        $again = self::settle($this->task());
        self::assertTrue($again->isSkipped());
        self::assertSame(['The release profile that locks the title to MARK is off', 'The release profile "Mine" locks nothing until you turn it on in Main.'], self::says($again));
        self::assertCount(1, $this->sent);
    }

    public function testATitleWithTheOptOutTagOrNoListedGroupIsLeft(): void
    {
        $this->tags[self::SHOW] = ['dont-auto-tag'];
        self::assertSame(['The title has the opt-out tag dont-auto-tag'], self::says(self::settle($this->task())));
        $this->files[self::OTHER] = ['a.mkv' => 'OTHER', 'b.mkv' => ''];
        self::assertSame(['No file of the title fits the lists'], self::says(self::settle($this->task(), self::OTHER)));
        self::assertSame([], $this->sent);
    }

    /** The locks of the three lists add up, and each has a tag and a profile of its own. */
    public function testATitleCanBeLockedToAGroupAServiceAndAWord(): void
    {
        $this->files[self::SHOW] = ['Show - S01E01 - [AMZN WEBDL-1080p] -MARK.mkv' => 'MARK'];
        $outcome = self::settle($this->task(['release_groups' => ['-mark'], 'streaming_services' => ['nf', 'amzn'], 'words' => ['2160p', '1080p']]));

        self::assertSame([
            'tag Show (2020) lock-mark', 'profile Tabularr: Lock to mark lock-mark',
            'tag Show (2020) lock-amzn', 'profile Tabularr: Lock to AMZN lock-amzn',
            'tag Show (2020) lock-1080p', 'profile Tabularr: Lock to 1080p lock-1080p',
        ], $this->sent);
        self::assertSame('Locked to mark, AMZN, and 1080p in Main', self::says($outcome)[0]);
        self::assertSame([ReleaseLockKind::Word->term('1080p')], $this->profiles[2]->required);
        self::assertSame([], array_slice($this->sent, 6));
    }

    /** The tag is on and locks nothing, and the next run adds the profile alone. */
    public function testAFailureBetweenTheTagAndTheProfileIsFinishedByTheNextRun(): void
    {
        $this->profileAnswer = Result::commandFailure('Main ran out of time.');
        $outcome = self::settle($this->task());
        self::assertTrue($outcome->isFailed());
        self::assertSame(['Could not add the release profile', 'Main ran out of time.', 'Added: lock-mark', 'The tag locks nothing yet, and the next run finishes the lock.'], self::says($outcome));
        self::assertSame(['Media manager tag added: lock-mark'], array_map(static fn(MetadataChangeFact $fact): string => $fact->describe(), $outcome->metadataChanges));

        $this->profileAnswer = null;
        $this->sent = [];
        $outcome = self::settle($this->task());
        self::assertSame(['profile Tabularr: Lock to MARK lock-mark'], $this->sent);
        self::assertSame('Locked to MARK in Main', self::says($outcome)[0]);
    }

    public function testAProfileKeptWithoutItsTagEndsTheProfilesOfTheRun(): void
    {
        $this->profileAnswer = Result::commandFailure('Main kept it without its tag.', LogLevel::Warning)->withFailureReason(ReleaseProfileFailure::KeptWithoutTag);
        $task = $this->task();
        $first = self::settle($task);
        $second = self::settle($task, self::OTHER);

        self::assertTrue($first->isFailed());
        self::assertSame('The media manager kept a release profile without its tag, so Tabularr deleted that profile', self::says($first)[0]);
        self::assertSame(['tag Show (2020) lock-mark', 'profile Tabularr: Lock to MARK lock-mark'], $this->sent);
        self::assertTrue($second->isSkipped());
        self::assertSame('The run added no more release profiles to Main', self::says($second)[0]);
        self::assertSame('Main kept the release profile "Tabularr: Lock to MARK" without its tag, so Tabularr deleted that profile and added no more there.', $task->connectionsNotReadLead());
        self::assertSame('', $this->task()->connectionsNotReadLead());
    }

    public function testAnAppThatDoesNotAnswerIsAFailureAndNoLock(): void
    {
        $this->profilesAnswer = false;
        $item = new TaskRunFile(self::SHOW . '/a.mkv');
        $result = $this->task()->processItem($item);
        self::assertTrue($result->isFailure());
        self::assertStringStartsWith('The media manager did not answer when Tabularr asked for its release profiles', $result->getMessage());

        $this->profilesAnswer = true;
        $this->tags[self::SHOW] = null;
        self::assertTrue($this->task()->processItem($item)->isFailure());
        self::assertSame([], $this->sent);
    }

    public function testARunWithEveryListEmptyIsRefused(): void
    {
        self::assertSame('Add Locking Tags requires Release Groups to Lock, Streaming Services to Lock, or Words to Lock.', NameMark::plain((string) LockTitlesToReleases::optionRefusal(['release_groups' => [' ']])));
        foreach (['release_groups', 'streaming_services', 'words'] as $list) {
            self::assertNull(LockTitlesToReleases::optionRefusal([$list => ['x']]));
        }
    }
}
