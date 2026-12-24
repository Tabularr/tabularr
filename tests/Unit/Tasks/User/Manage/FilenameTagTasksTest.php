<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Manage;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Connections\Servarr\Models\ServarrApiFile;
use App\Connections\Servarr\Updates\ServarrProcessor;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\StringUtils;
use App\Core\ValueCatalog;
use App\Library\Release\ReleaseFactsParser;
use App\MediaManager\MediaManagerFileReaders;
use App\MediaManager\MediaManagerTitleTaggers;
use App\MediaManager\Models\MediaManagerFileRecord;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Contracts\RunStartProcessorInterface;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\FileReportTagTone;
use App\Tasks\Batch\Results\ItemResolution;
use App\Tasks\Batch\Results\MetadataChangeKind;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Execution\TaskOptionRequirements;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\User\Manage\AbstractFilenameTagTask;
use App\Tasks\User\Manage\AddReleaseGroupTags;
use App\Tasks\User\Manage\AddStreamingServiceTags;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\ProvidesBatchLogPresenter;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\MediaManager\MediaManagerPorts;
use Tests\Support\Tasks\TaskKeys;

/**
 * Add Release Group Tags and Add Streaming Service Tags ask Sonarr or Radarr to pin a title's release group or streaming service.
 *
 * It is a Metadata task: it never touches the file, but adding the tag IS its intended
 * durable change, so a run that tagged something reports `changed` with a
 * {@see MetadataChangeFact} as its evidence. A bare `evaluated` rendered as
 * "1 file processed" on the dashboard. A run that pinned two tags was
 * indistinguishable from one that did nothing (job #283).
 *
 * What is pinned here: the `dont-auto-tag` opt-out short-circuits to Skipped touching
 * nothing; a recognized release group is added exactly once and reports `changed` carrying
 * a media_manager_tag_added fact; a filename with nothing to pin stays an evaluated no-op with no
 * facts (the no-op must keep reading as a no-op); a dry run reports the projection and
 * records NO fact; and duplicate release-group tags are deduplicated down to the first,
 * which is itself a recorded removal.
 */
#[AllowMockObjectsWithoutExpectations]
final class FilenameTagTasksTest extends TestCase
{
    use \Tests\Support\Logging\AssertsNormalLogs;

    use ProvidesBatchLogPresenter;
    use \Tests\Support\Temp\CreatesTemporaryDirectories;

    /** @var ServarrProcessor&MockObject */
    private ServarrProcessor $servarr;
    /** @var Config&Stub */
    private Config $config;
    /** @var RunOptions&Stub */
    private RunOptions $runOptions;
    private TaskRunOptions $taskRunOptions;

    /**
     * The release group Sonarr records for a path, null for none, and false for a file Sonarr does
     * not track. A path not listed has the group its name gives.
     *
     * @var array<string, string|false|null>
     */
    private array $sonarrGroups = [];

    /**
     * Sonarr's answer for the paths of a title's files: a title it holds no item for, unless a
     * test makes it a request that got no answer.
     *
     * @var Result<list<string>>
     */
    private Result $knownFiles;

    protected function setUp(): void
    {
        $this->servarr = $this->createMock(ServarrProcessor::class);
        $this->knownFiles = Result::noOp('Main has not matched the title yet.');
        $this->servarr->method('getKnownFilePathsByTitlePath')->willReturnCallback(fn(): Result => $this->knownFiles);
        $this->config = self::createStub(Config::class);
        $this->runOptions = self::createStub(RunOptions::class);
        $this->config->method('runOptions')->willReturn($this->runOptions);
        $this->runOptions->method('isDryRun')->willReturn(false);
        $this->taskRunOptions = new TaskRunOptions();
    }

    /** Only an accepted tag write reports a durable change. */
    #[\PHPUnit\Framework\Attributes\DataProvider('reportCases')]
    public function testEachResultCarriesItsReport(string $case): void
    {
        $dry = $case === 'dry';
        $run = self::createStub(RunOptions::class);
        $run->method('isDryRun')->willReturn($dry);
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn($run);
        $this->config = $config;
        $this->taskRunOptions->initialize(['release_groups' => ['-group', '-other'], 'remove_duplicate_release_group_tags' => true]);
        $tags = match ($case) {
            'unchanged' => ['-group', 'manual'],
            'opt out' => ['dont-auto-tag'],
            'remove', 'remove refused', 'remove failed' => ['-group', '-other'],
            default => [],
        };
        $this->servarr->method('getTags')->willReturn(array_map(static fn(string $label): array => ['id' => 1, 'label' => $label, 'tag' => []], $tags));
        $operation = str_starts_with($case, 'remove') ? 'removeTag' : 'addTag';
        $this->servarr->method($operation)->willReturn(match ($case) {
            'failed', 'remove failed' => Result::commandFailure('remote tool rejected /private/title'),
            'refused', 'remove refused' => Result::successWithBool(false, 'The title folder has no external id'),
            default => Result::successWithBool(true),
        });
        $result = $this->makeTask($case === 'no tagger' ? null : 'sonarr')->processItem(new TaskRunFile('/private/Show/Show.NF-GROUP.mkv'));
        if (in_array($case, ['failed', 'remove failed'], true)) {
            self::assertTrue($result->isFailure());
            $report = \App\Tasks\Batch\Results\FileReport::failure($result);
            self::assertSame('Could not update the tags', $report->summary);
            self::assertStringNotContainsString('/private', $report->summary);
            self::assertStringContainsString('remote tool rejected', $report->details[0]->text);
            return;
        }
        self::assertTrue($result->isSuccess());
        if ($case === 'opt out') {
            self::assertSame('', $result->getMessage());
            self::assertSame(LogLevel::Info, $result->getLogLevel());
            self::assertNull($result->getCategory());
        }
        $outcome = $result->getValue();
        $skip = in_array($case, ['opt out', 'refused', 'remove refused', 'no tagger'], true);
        self::assertSame($skip ? \App\Tasks\Batch\Results\ItemResolution::Skipped : \App\Tasks\Batch\Results\ItemResolution::Evaluated, $outcome->resolution);
        self::assertSame(in_array($case, ['added', 'remove'], true), $outcome->changed);
        self::assertSame($dry, $outcome->wouldChange);
        self::assertFalse($outcome->matched);
        self::assertSame(match ($case) {
            'added' => 'Added 1 tag in Main',
            'dry' => 'Would add 1 tag in Main',
            'remove' => 'Removed 1 duplicate tag in Main',
            'unchanged' => 'The title already has its tag',
            'no tagger' => 'No media manager covers this title',
            'opt out' => 'The title has the opt-out tag dont-auto-tag',
            default => 'The media manager did not take the tag change',
        }, $outcome->report?->summary);
        if (in_array($case, ['refused', 'remove refused'], true)) {
            self::assertSame('The title folder has no external id', $outcome->report->details[0]->text);
        }
        if (in_array($case, ['added', 'dry', 'remove', 'unchanged'], true)) {
            $row = $outcome->report->details[0];
            self::assertSame(match ($case) {
                'remove' => 'Removed', 'unchanged' => 'Tags', default => 'Added',
            }, $row?->label);
            self::assertSame(match ($case) {
                'remove' => \App\Tasks\Batch\Results\FileReportTagTone::Removed, 'unchanged' => \App\Tasks\Batch\Results\FileReportTagTone::Kept, default => \App\Tasks\Batch\Results\FileReportTagTone::Added,
            }, $row->tone);
            self::assertSame($case === 'remove' ? ['-other'] : ['-group'], array_column($row->items, 'text'));
        }
    }

    /**
     * A file that gives no listed group or platform says so, not that tags are present. Add Release
     * Group Tags says Sonarr records no group for it, and Add Streaming Service Tags that no tag applies.
     */
    public function testAFileWithNoListedGroupOrPlatformSaysNoTagApplies(): void
    {
        $this->taskRunOptions->initialize(['release_groups' => ['-group'], 'streaming_services' => ['nf']]);
        $this->servarr->method('getTags')->willReturn([]);

        foreach ([false => 'Main records no release group for this file', true => 'No tag applies to this file'] as $services => $line) {
            $result = $this->makeTask(services: (bool) $services)->processItem(new TaskRunFile('/private/Show/Show.mkv'));

            self::assertTrue($result->isSuccess());
            $outcome = $result->getValue();
            self::assertSame([true, false, $line], [$outcome->isEvaluated(), $outcome->hasEffect(), $outcome->report?->summary]);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function reportCases(): iterable
    {
        foreach (['added', 'dry', 'remove', 'unchanged', 'opt out', 'refused', 'failed', 'remove refused', 'remove failed', 'no tagger'] as $case) {
            yield $case => [$case];
        }
    }


    /** Accepted tags stay visible when the next call fails or is refused. */
    #[DataProvider('partialApplyCases')]
    public function testAStoppedApplyKeepsOnlyAcceptedTags(string $scenario, bool $refused): void
    {
        $this->taskRunOptions->initialize(['release_groups' => ['-group', '-other', '-third'], 'remove_duplicate_release_group_tags' => true]);
        $tags = match ($scenario) {
            'removed' => ['-group', '-other'],
            'removal' => ['-group', '-other', '-third'],
            default => [],
        };
        $this->servarr->method('getTags')->willReturn(array_map(static fn(string $label): array => ['id' => 1, 'label' => $label, 'tag' => []], $tags));
        $expectedCalls = match ($scenario) {
            'removed' => [['removeTag', '-other'], ['addTag', 'nf']],
            'removal' => [['removeTag', '-other'], ['removeTag', '-third']],
            'added' => [['addTag', '-group'], ['addTag', 'nf']],
            default => [['addTag', '-group']],
        };
        $calls = [];
        $stopped = $refused
            ? Result::successWithBool(false, 'The title folder has no external id')
            : Result::commandFailure('The adapter rejected the tag');
        self::assertSame($refused, $stopped->isSuccess());
        foreach (['removeTag', 'addTag'] as $operation) {
            $count = count(array_filter($expectedCalls, static fn(array $call): bool => $call[0] === $operation));
            $this->servarr->expects($this->exactly($count))->method($operation)->willReturnCallback(
                static function (string $path, string $tag) use ($operation, &$calls, $expectedCalls, $stopped): Result {
                    $calls[] = [$operation, $tag];
                    return count($calls) === count($expectedCalls) ? $stopped : Result::successWithBool(true);
                },
            );
        }
        $path = $this->createTemporaryDirectory('partial-locking-tags') . '/Show.NF-GROUP.mkv';
        file_put_contents($path, 'video');
        $item = new TaskRunFile($path);
        $batch = new BatchContext([$item]);
        $logger = new SpyLogger();

        $this->makeTask('sonarr', $logger)->processBatch($batch);

        self::assertSame($expectedCalls, $calls);
        $outcome = $batch->getOutcome($item);
        self::assertNotNull($outcome);
        self::assertSame($scenario === 'first' && $refused ? ItemResolution::Skipped : ItemResolution::Failed, $outcome->resolution);
        self::assertFalse($outcome->hasEffect());
        $accepted = array_slice($expectedCalls, 0, -1);
        self::assertSame(array_column($accepted, 1), array_column($outcome->metadataChanges, 'detail'));
        self::assertSame(array_map(static fn(array $call): MetadataChangeKind => $call[0] === 'addTag'
            ? MetadataChangeKind::MediaManagerTagAdded : MetadataChangeKind::MediaManagerTagRemoved, $accepted), array_column($outcome->metadataChanges, 'kind'));
        self::assertNotNull($outcome->report);
        self::assertSame($scenario === 'first' && $refused ? 'The media manager did not take the tag change' : 'Could not update the tags', $outcome->report->summary);
        $rows = array_values(array_filter($outcome->report->details, static fn(FileReportDetail $detail): bool => $detail->kind === FileReportDetail::TAGS));
        if ($scenario === 'first') {
            self::assertSame([], $rows);
        } else {
            self::assertSame([
                ['label' => $scenario === 'added' ? 'Added' : 'Removed',
                    'tone' => $scenario === 'added' ? FileReportTagTone::Added : FileReportTagTone::Removed,
                    'tags' => array_column($accepted, 1)],
                ['label' => $scenario === 'removal' ? 'Not removed' : 'Not added', 'tone' => FileReportTagTone::Fact,
                    'tags' => [$expectedCalls[count($expectedCalls) - 1][1]]],
            ], array_map(static fn(FileReportDetail $row): array => ['label' => $row->label, 'tone' => $row->tone, 'tags' => array_column($row->items, 'text')], $rows));
            self::assertSame(($refused ? 'The title folder has no external id' : 'The adapter rejected the tag'), $outcome->report->details[0]->text);
            $failureLine = 'Could not update the tags | cause: ' . $stopped->getMessage();
            self::assertSame(1, count(array_filter($logger->messagesAt(LogLevel::Error), static fn(string $line): bool => $line === $failureLine)));
        }
        self::assertSame('video', file_get_contents($path));
    }

    /** @return iterable<string, array{string, bool}> */
    public static function partialApplyCases(): iterable
    {
        foreach (['removal', 'first'] as $scenario) {
            yield $scenario . ' then failed' => [$scenario, false];
            yield $scenario . ' then refused' => [$scenario, true];
        }
    }

    public function testDeclaredTagListsStartEmptyAndStreamingServicesKeepTheirCatalog(): void
    {
        $groups = (new TaskRegistry())->get(TaskKeys::of(AddReleaseGroupTags::class));
        $definition = (new TaskRegistry())->get(TaskKeys::of(AddStreamingServiceTags::class));
        self::assertNotNull($groups);
        self::assertNotNull($definition);
        self::assertSame([], $definition->getDefaultOptions()['streaming_services']);
        self::assertSame([], $groups->getDefaultOptions()['release_groups']);
        self::assertArrayNotHasKey('streaming_services', $groups->getDefaultOptions());
        self::assertArrayNotHasKey('release_groups', $definition->getDefaultOptions());
        $fields = array_column($definition->getOptionsSchema(), null, 'key');
        self::assertIsArray($fields['streaming_services']);
        self::assertSame(ValueCatalog::StreamingService, $fields['streaming_services']['suggest']);
        $groupFields = array_column($groups->getOptionsSchema(), null, 'key');
        self::assertIsArray($groupFields['release_groups']);
        self::assertSame(ValueCatalog::ReleaseGroup, $groupFields['release_groups']['suggest'] ?? null, 'Release Groups to Tag offers the groups Tabularr holds');
        self::assertFalse($groups->getDefaultOptions()['remove_duplicate_release_group_tags']);
        self::assertIsArray($groupFields['remove_duplicate_release_group_tags']);
        self::assertIsString($groupFields['remove_duplicate_release_group_tags']['description'] ?? null);
        self::assertStringContainsString('If ReleaseGroup1 and ReleaseGroup2 are both listed above and a title carries both tags, the second is removed', $groupFields['remove_duplicate_release_group_tags']['description']);
        self::assertFalse($definition->getDefaultOptions()['remove_duplicate_streaming_service_tags']);
        self::assertIsArray($fields['remove_duplicate_streaming_service_tags']);
        self::assertSame('Remove Duplicate Service Tags', $fields['remove_duplicate_streaming_service_tags']['label'] ?? null);
        self::assertSame('checkbox', $fields['remove_duplicate_streaming_service_tags']['type'] ?? null);
        self::assertIsString($fields['remove_duplicate_streaming_service_tags']['description'] ?? null);
        self::assertStringStartsWith('A title keeps only the first of the listed streaming service tags it carries. If NF and AMZN are both listed above and a title carries both tags, the second is removed', $fields['remove_duplicate_streaming_service_tags']['description']);
        self::assertArrayNotHasKey('remove_duplicate_streaming_service_tags', $groups->getDefaultOptions());
    }

    /** @param array<string, mixed> $options */
    #[DataProvider('emptyTagLists')]
    public function testEmptyTagListsRefuseALaunch(array $options): void
    {
        foreach ([AddReleaseGroupTags::class => NameMark::fromStars('*Add Release Group Tags* requires *Release Groups to Tag*.'), AddStreamingServiceTags::class => NameMark::fromStars('*Add Streaming Service Tags* requires *Streaming Services to Tag*.')] as $class => $refusal) {
            $definition = (new TaskRegistry())->get(TaskKeys::of($class));
            self::assertNotNull($definition);
            self::assertSame($refusal, TaskOptionRequirements::refusal($definition, $options));
        }
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function emptyTagLists(): iterable
    {
        yield 'defaults' => [[]];
        yield 'cleared' => [['release_groups' => [], 'streaming_services' => []]];
        yield 'blank entries' => [['release_groups' => [' ', ''], 'streaming_services' => ['']]];
    }

    public function testAStreamingServiceTagLeavesTheGroupTagsAlone(): void
    {
        $this->taskRunOptions->initialize(['streaming_services' => ['nf'], 'release_groups' => []]);
        $this->servarr->method('getTags')->willReturn([
            ['id' => 1, 'label' => '-alpha', 'tag' => []],
            ['id' => 2, 'label' => '-beta', 'tag' => []],
        ]);
        $path = '/library/Show/Show.NF-OTHER.mkv';
        $this->servarr->expects($this->once())->method('addTag')->with($path, 'nf')->willReturn(Result::successWithBool(true));
        $this->servarr->expects($this->never())->method('removeTag');

        $definition = (new TaskRegistry())->get(TaskKeys::of(AddStreamingServiceTags::class));
        self::assertNotNull($definition);
        self::assertNull(TaskOptionRequirements::refusal($definition, $this->taskRunOptions->all()));
        $result = $this->makeTask()->processItem(new TaskRunFile($path));

        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertTrue($outcome->changed);
        self::assertSame(['nf'], array_column($outcome->metadataChanges, 'detail'));
        self::assertSame([MetadataChangeKind::MediaManagerTagAdded], array_column($outcome->metadataChanges, 'kind'));
    }

    /**
     * Empty and absent lists never add a tag or remove one an earlier run added.
     *
     * @param array<string, mixed> $options
     */
    #[DataProvider('emptyTagLists')]
    public function testEmptyTagListsNeverAddOrRemoveTags(array $options): void
    {
        $this->taskRunOptions->initialize($options);
        $this->servarr->method('getTags')->willReturn([
            ['id' => 1, 'label' => '-andy', 'tag' => []],
            ['id' => 2, 'label' => '-aric', 'tag' => []],
        ]);
        $this->servarr->expects($this->never())->method('addTag');
        $this->servarr->expects($this->never())->method('removeTag');

        $result = $this->makeTask()->processItem(new TaskRunFile('/library/Show/Show.NF-ANDY.mkv'));

        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertFalse($outcome->hasEffect());
        self::assertSame([], $outcome->metadataChanges);
    }

    /**
     * The task a run's options name: Add Streaming Service Tags when they list streaming
     * services and no release group, and Add Release Group Tags otherwise.
     */
    private function makeTask(?string $type = 'sonarr', ?LoggerInterface $logger = null, ?bool $services = null): AbstractFilenameTagTask
    {
        $logger ??= self::createStub(LoggerInterface::class);
        $services ??= $this->taskRunOptions->getStringList('streaming_services', []) !== [] && $this->taskRunOptions->getStringList('release_groups', []) === [];
        $class = $services ? AddStreamingServiceTags::class : AddReleaseGroupTags::class;
        return new $class(
            $this->config,
            $logger,
            new ResultHandler($logger),
            MediaManagerPorts::router(self::createStub(LoggerInterface::class), $type),
            new MediaManagerTitleTaggers(MediaManagerPorts::keyed(MediaManagerPorts::servarrRecords($this->servarr))),
            new ReleaseFactsParser(),
            $this->taskRunOptions,
            $this->silentBatchLogPresenter(),
            $this->mediaManagerFiles(),
            new MediaManagerFileReaders(MediaManagerPorts::keyed(MediaManagerPorts::servarrRecords($this->servarr))),
            new StringUtils($logger),
        );
    }

    /**
     * Sonarr and Radarr hold the group E.N.D as the tag -e-n-d, so a title that has it needs
     * nothing, and it counts as a listed tag beside another group's.
     */
    public function testAGroupWithADotIsKnownByTheTagSonarrHoldsForIt(): void
    {
        $this->taskRunOptions->initialize(['release_groups' => ['E.N.D', 'MARK']]);
        $this->sonarrGroups = ['/library/Show/a.mkv' => 'E.N.D', '/library/Show/b.mkv' => 'MARK'];
        $this->servarr->method('getTags')->willReturn([['id' => 1, 'label' => '-e-n-d', 'tag' => []]]);
        $this->servarr->expects($this->never())->method('addTag');
        $task = $this->makeTask();

        foreach (['/library/Show/a.mkv', '/library/Show/b.mkv'] as $path) {
            $result = $task->processItem(new TaskRunFile($path));
            self::assertTrue($result->isSuccess(), $result->getMessage());
            $outcome = $result->getValue();
            self::assertInstanceOf(ProcessOutcome::class, $outcome);
            self::assertSame('The title already has its tag', $outcome->report?->summary);
        }
    }

    public function testAGroupWithADotGetsTheTagSonarrCanHold(): void
    {
        $this->taskRunOptions->initialize(['release_groups' => ['e.n.d']]);
        $this->sonarrGroups = ['/library/Show/a.mkv' => 'E.N.D'];
        $this->servarr->method('getTags')->willReturn([]);
        $this->servarr->expects(self::once())->method('addTag')->with('/library/Show/a.mkv', '-e-n-d')->willReturn(Result::successWithBool(true));

        self::assertTrue($this->makeTask()->processItem(new TaskRunFile('/library/Show/a.mkv'))->getValue()->changed);
    }

    /**
     * Sonarr's record of each file: the group `$sonarrGroups` names for its path, else the group
     * its name gives, as Sonarr records for a file it imported under that name.
     */
    private function mediaManagerFiles(): MediaManagerSatelliteRepository
    {
        $paths = [];
        $repository = self::createStub(MediaManagerSatelliteRepository::class);
        $repository->method('findMediaFileIdByPath')->willReturnCallback(static function (string $path) use (&$paths): Result {
            $paths[] = $path;

            return Result::successWithInt(count($paths));
        });
        $repository->method('findFileByMediaFileId')->willReturnCallback(function (int $id) use (&$paths): ?MediaManagerFileRecord {
            $path = $paths[$id - 1] ?? '';
            $group = array_key_exists($path, $this->sonarrGroups)
                ? $this->sonarrGroups[$path]
                : (new ReleaseFactsParser())->parse(basename($path))->releaseGroup;
            if ($group === false) {
                return null;
            }

            return MediaManagerFileRecord::fromRow([
                'id' => $id, 'media_file_id' => $id, 'connection_id' => 1, 'service' => 'sonarr', 'remote_file_id' => (string) $id,
                'release_group' => $group, 'custom_format_score' => 0, 'created_at' => '', 'updated_at' => '',
            ])->getValue();
        });

        return $repository;
    }

    /** A rejected tag creates no durable change fact and preserves the file. */
    public function testRejectedTagDoesNotRecordAChange(): void
    {
        $path = $this->createTemporaryDirectory('locking-tags') . '/Movie-GROUP.mkv';
        file_put_contents($path, 'video');
        $this->taskRunOptions->initialize(['release_groups' => ['-group']]);
        $this->servarr->method('getTags')->willReturn([]);
        $this->servarr->method('addTag')->willReturn(Result::commandFailure('rejected'));
        $result = $this->makeTask()->processItem(new TaskRunFile($path));
        $outcome = $result->isSuccess() ? $result->getValue() : null;

        self::assertTrue($result->isFailure());
        self::assertSame('Could not update the tags', \App\Tasks\Batch\Results\FileReport::failure($result)->summary);
        self::assertSame('video', file_get_contents($path));
    }

    public function testDontAutoTagOptOutSkipsWithoutTouchingServarr(): void
    {
        $this->servarr->method('getTags')->willReturn([
            ['id' => 1, 'label' => 'dont-auto-tag', 'tag' => []],
        ]);
        $this->servarr->expects($this->never())->method('addTag');
        $this->servarr->expects($this->never())->method('removeTag');

        $result = $this->makeTask()->processItem(new TaskRunFile('/library/Show/S01E01.mkv'));

        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->isSkipped(), 'dont-auto-tag must skip the title');
    }

    public function testARecognizedReleaseGroupIsAddedOnceAndReportsChangedWithItsFact(): void
    {
        $this->servarr = $this->createMock(ServarrProcessor::class);
        $this->servarr->method('getTags')->willReturn([]);
        // A pinned group extracted from the name; the tag form is '-' + lowercase.
        $this->config = self::createStub(Config::class);
        $this->runOptions = self::createStub(RunOptions::class);
        $this->config->method('runOptions')->willReturn($this->runOptions);
        $this->runOptions->method('isDryRun')->willReturn(false);
        $this->taskRunOptions->initialize(['release_groups' => ['-group']]);

        $this->servarr->expects($this->once())->method('addTag')
            ->with('/library/Show/S01E01-GROUP.mkv', '-group')->willReturn(Result::successWithBool(true));

        $result = $this->makeTask()->processItem(new TaskRunFile('/library/Show/S01E01-GROUP.mkv'));

        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->isEvaluated());
        self::assertTrue($outcome->changed, 'the tag IS the change this task exists to make');
        self::assertCount(1, $outcome->metadataChanges);
        self::assertSame(MetadataChangeKind::MediaManagerTagAdded, $outcome->metadataChanges[0]->kind);
        self::assertSame('-group', $outcome->metadataChanges[0]->detail);
    }

    public function testAFilenameWithNothingToPinIsEvaluatedWithoutCallingServarr(): void
    {
        $this->servarr->method('getTags')->willReturn([]);
        $this->servarr->expects($this->never())->method('addTag');
        $this->servarr->expects($this->never())->method('removeTag');

        $result = $this->makeTask()->processItem(new TaskRunFile('/library/Show/S01E01.mkv'));

        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->isEvaluated());
        self::assertFalse($outcome->changed, 'nothing was pinned, so the run must still read as a no-op');
        self::assertSame([], $outcome->metadataChanges);
    }

    /**
 * The `release_groups` field asks for the leading hyphen, but every comparison in the
 * task is against '-' + lowercase group, so an entry typed without it would match
 * nothing while the run still reported a clean pass. Normalizing at the read site is
 * what makes a hyphen-less entry work instead of silently doing nothing.
 */
    public function testAReleaseGroupTypedWithoutItsLeadingHyphenStillMatches(): void
    {
        $this->servarr = $this->createMock(ServarrProcessor::class);
        $this->servarr->method('getTags')->willReturn([]);
        $this->config = self::createStub(Config::class);
        $this->runOptions = self::createStub(RunOptions::class);
        $this->config->method('runOptions')->willReturn($this->runOptions);
        $this->runOptions->method('isDryRun')->willReturn(false);
        // The user typed "group", not "-group".
        $this->taskRunOptions->initialize(['release_groups' => ['group']]);

        $this->servarr->expects($this->once())->method('addTag')
            ->with('/library/Show/S01E01-GROUP.mkv', '-group')->willReturn(Result::successWithBool(true));

        $result = $this->makeTask()->processItem(new TaskRunFile('/library/Show/S01E01-GROUP.mkv'));

        self::assertTrue($result->isSuccess());
    }

    /**
 * A hyphen-less entry must not become a second, distinct allowlist member. The
 * dedup pass compares the allowlist against existing tags, so "group" and "-group"
 * both normalizing to '-group' has to collapse to one entry.
 */
    public function testHyphenLessAndHyphenatedFormsOfOneGroupCollapse(): void
    {
        $this->config = self::createStub(Config::class);
        $this->runOptions = self::createStub(RunOptions::class);
        $this->config->method('runOptions')->willReturn($this->runOptions);
        $this->runOptions->method('isDryRun')->willReturn(false);
        $this->taskRunOptions->initialize(['release_groups' => ['alpha', '-alpha', '-beta'], 'remove_duplicate_release_group_tags' => true]);

        $this->servarr->method('getTags')->willReturn([
            ['id' => 1, 'label' => '-alpha', 'tag' => []],
            ['id' => 2, 'label' => '-beta', 'tag' => []],
        ]);
        // Exactly one removal: '-alpha' is kept, '-beta' goes. If 'alpha' had survived as
        // its own member the found-list would still be the same two labels, so what this
        // really pins is that normalization never widens the allowlist.
        $this->servarr->expects($this->once())->method('removeTag')
            ->with('/library/Show/S01E01.mkv', '-beta')->willReturn(Result::successWithBool(true));

        $result = $this->makeTask()->processItem(new TaskRunFile('/library/Show/S01E01.mkv'));

        self::assertTrue($result->isSuccess());
    }

    public function testDuplicateReleaseGroupTagsAreDeduplicatedToTheFirst(): void
    {
        $this->config = self::createStub(Config::class);
        $this->runOptions = self::createStub(RunOptions::class);
        $this->config->method('runOptions')->willReturn($this->runOptions);
        $this->runOptions->method('isDryRun')->willReturn(false);
        // Both existing tags are pinned release groups, so the second must be removed.
        $this->taskRunOptions->initialize(['release_groups' => ['-alpha', '-beta'], 'remove_duplicate_release_group_tags' => true]);

        $this->servarr->method('getTags')->willReturn([
            ['id' => 1, 'label' => '-alpha', 'tag' => []],
            ['id' => 2, 'label' => '-beta', 'tag' => []],
        ]);
        $this->servarr->expects($this->once())->method('removeTag')
            ->with('/library/Show/S01E01.mkv', '-beta')->willReturn(Result::successWithBool(true));

        $logger = new \Tests\Support\Logging\SpyLogger();
        $result = $this->makeTask(logger: $logger)->processItem(new TaskRunFile('/library/Show/S01E01.mkv'));

        self::assertTrue($result->isSuccess());
        $this->assertNormalLog($logger, 'Found 2 release group tags on title: [-alpha, -beta]. Keeping "-alpha", removing: [-beta].');
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->changed, 'a repair removal is work the run accomplished');
        self::assertCount(1, $outcome->metadataChanges);
        self::assertSame(MetadataChangeKind::MediaManagerTagRemoved, $outcome->metadataChanges[0]->kind);
        self::assertSame('-beta', $outcome->metadataChanges[0]->detail);
    }

    /**
 * A dry run reaches Servarr for nothing. Reporting the projection is the easy half;
 * the half that matters is recording NO fact. Each fact becomes a durable
 * media_file_events row, and a dry run must not write its imagination into the
 * permanent log.
 */
    public function testADryRunReportsTheProjectionAndRecordsNoFact(): void
    {
        $this->servarr = $this->createMock(ServarrProcessor::class);
        $this->servarr->method('getTags')->willReturn([]);
        $this->config = self::createStub(Config::class);
        $this->runOptions = self::createStub(RunOptions::class);
        $this->config->method('runOptions')->willReturn($this->runOptions);
        $this->runOptions->method('isDryRun')->willReturn(true);
        $this->taskRunOptions->initialize(['release_groups' => ['-group']]);

        $this->servarr->expects($this->never())->method('addTag');

        $logger = new \Tests\Support\Logging\SpyLogger();
        $result = $this->makeTask(logger: $logger)->processItem(new TaskRunFile('/library/Show/S01E01-GROUP.mkv'));

        self::assertTrue($result->isSuccess());
        $this->assertNormalLog($logger, "Dry run: would add tag '-group'");
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->wouldChange);
        self::assertFalse($outcome->changed);
        self::assertSame([], $outcome->metadataChanges, 'a dry run must record no durable fact');
    }

    public function testDryRunDuplicateRemovalIsInformational(): void
    {
        $this->config = self::createStub(Config::class);
        $this->runOptions = self::createStub(RunOptions::class);
        $this->config->method('runOptions')->willReturn($this->runOptions);
        $this->runOptions->method('isDryRun')->willReturn(true);
        $this->taskRunOptions->initialize(['release_groups' => ['-alpha', '-beta'], 'remove_duplicate_release_group_tags' => true]);
        $this->servarr->method('getTags')->willReturn([
            ['id' => 1, 'label' => '-alpha', 'tag' => []],
            ['id' => 2, 'label' => '-beta', 'tag' => []],
        ]);
        $this->servarr->expects(self::never())->method('removeTag');
        $logger = new \Tests\Support\Logging\SpyLogger();
        $result = $this->makeTask(logger: $logger)->processItem(new TaskRunFile('/library/Show/S01E01.mkv'));
        self::assertTrue($result->isSuccess());
        self::assertTrue($result->getValue()->wouldChange);
        self::assertFalse($result->getValue()->changed);
        $this->assertNormalLog($logger, "Dry run: would remove duplicate tag '-beta'.");
    }

    /**
     * Add Streaming Service Tags removes the extra service tags through the same deduplication,
     * keeping the service listed first whatever case the title carries it in, and leaves the
     * release group tags alone.
     */
    public function testDuplicateStreamingServiceTagsAreDeduplicatedToTheFirstListed(): void
    {
        $this->taskRunOptions->initialize(['streaming_services' => ['nf', 'amzn'], 'release_groups' => [], 'remove_duplicate_streaming_service_tags' => true]);
        $this->servarr->method('getTags')->willReturn([
            ['id' => 1, 'label' => 'AMZN', 'tag' => []],
            ['id' => 2, 'label' => 'nf', 'tag' => []],
            ['id' => 3, 'label' => '-alpha', 'tag' => []],
        ]);
        $this->servarr->expects($this->never())->method('addTag');
        $this->servarr->expects($this->once())->method('removeTag')->with('/library/Show/Show.S01E01.mkv', 'amzn')->willReturn(Result::successWithBool(true));

        $logger = new \Tests\Support\Logging\SpyLogger();
        $result = $this->makeTask(logger: $logger)->processItem(new TaskRunFile('/library/Show/Show.S01E01.mkv'));

        self::assertTrue($result->isSuccess());
        $this->assertNormalLog($logger, 'Found 2 streaming service tags on title: [nf, amzn]. Keeping "nf", removing: [amzn].');
        $outcome = $result->getValue();
        self::assertTrue($outcome->changed);
        self::assertSame(['amzn'], array_column($outcome->metadataChanges, 'detail'));
        self::assertSame('Removed 1 duplicate tag in Main', $outcome->report?->summary);
    }

    /** A dry run of the streaming service task names the duplicate tag it would remove, and removes none. */
    public function testADryRunOfTheStreamingServiceTaskSaysDuplicateTags(): void
    {
        $this->config = self::createStub(Config::class);
        $this->runOptions = self::createStub(RunOptions::class);
        $this->config->method('runOptions')->willReturn($this->runOptions);
        $this->runOptions->method('isDryRun')->willReturn(true);
        $this->taskRunOptions->initialize(['streaming_services' => ['nf', 'amzn', 'dsnp'], 'release_groups' => [], 'remove_duplicate_streaming_service_tags' => true]);
        $this->servarr->method('getTags')->willReturn([
            ['id' => 1, 'label' => 'nf', 'tag' => []],
            ['id' => 2, 'label' => 'amzn', 'tag' => []],
            ['id' => 3, 'label' => 'dsnp', 'tag' => []],
        ]);
        $this->servarr->expects(self::never())->method('removeTag');

        $logger = new \Tests\Support\Logging\SpyLogger();
        $result = $this->makeTask(logger: $logger)->processItem(new TaskRunFile('/library/Show/Show.S01E01.mkv'));

        self::assertTrue($result->isSuccess());
        self::assertTrue($result->getValue()->wouldChange);
        $this->assertNormalLog($logger, "Dry run: would remove duplicate tag 'amzn'.");
        $this->assertNormalLog($logger, "Dry run: would remove duplicate tag 'dsnp'.");
        self::assertSame('Would remove 2 duplicate tags in Main', $result->getValue()->report?->summary);
    }

    /** Remove Duplicate Service Tags starts off, so two listed service tags on a title both stay. */
    public function testStreamingServiceDuplicateRemovalStartsOff(): void
    {
        $this->taskRunOptions->initialize(['streaming_services' => ['nf', 'amzn'], 'release_groups' => []]);
        $this->servarr->method('getTags')->willReturn([
            ['id' => 1, 'label' => 'nf', 'tag' => []],
            ['id' => 2, 'label' => 'amzn', 'tag' => []],
        ]);
        $this->servarr->expects(self::never())->method('removeTag');

        self::assertTrue($this->makeTask()->processItem(new TaskRunFile('/library/Show/Show.S01E01.mkv'))->isSuccess());
    }

    /** One filename feeds both tasks, and each adds only its own kind of tag. */
    public function testEachTaskTagsItsOwnKindFromOneFilename(): void
    {
        $this->servarr->method('getTags')->willReturn([]);
        $added = [];
        $this->servarr->expects($this->exactly(2))->method('addTag')->willReturnCallback(static function (string $path, string $tag) use (&$added): Result {
            $added[] = $tag;

            return Result::successWithBool(true);
        });
        $this->taskRunOptions->initialize(['release_groups' => ['-flux'], 'streaming_services' => ['nf']]);

        foreach ([false, true] as $services) {
            $result = $this->makeTask(services: $services)->processItem(new TaskRunFile('/library/Show/S01E01.NF-FLUX.mkv'));
            self::assertTrue($result->isSuccess());
            self::assertTrue($result->getValue()->changed);
        }

        self::assertSame(['-flux', 'nf'], $added);
    }

    // opt_out_tag and the duplicate switch

    public function testTheOptOutTagOptionReplacesDontAutoTag(): void
    {
        $this->servarr->method('getTags')->willReturn([['id' => 1, 'label' => 'Keep-Manual', 'tag' => []]]);
        $this->servarr->expects($this->never())->method('addTag');
        $this->taskRunOptions->initialize(['opt_out_tag' => 'keep-manual', 'release_groups' => ['-group']]);

        $outcome = $this->makeTask()->processItem(new TaskRunFile('/library/Show/S01E01-GROUP.mkv'))->getValue();

        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->isSkipped(), 'the configured tag opts the title out, matched case-insensitively');
    }

    public function testABlankOptOutTagTagsEveryTitle(): void
    {
        $this->servarr->method('getTags')->willReturn([['id' => 1, 'label' => 'dont-auto-tag', 'tag' => []]]);
        $this->servarr->expects($this->once())->method('addTag')->willReturn(Result::successWithBool(true));
        $this->taskRunOptions->initialize(['opt_out_tag' => '', 'release_groups' => ['-group']]);

        self::assertTrue($this->makeTask()->processItem(new TaskRunFile('/library/Show/S01E01-GROUP.mkv'))->isSuccess());
    }

    public function testTurningOffDuplicateRemovalLeavesBothReleaseGroupTags(): void
    {
        $this->servarr->method('getTags')->willReturn([
            ['id' => 1, 'label' => '-alpha', 'tag' => []],
            ['id' => 2, 'label' => '-beta', 'tag' => []],
        ]);
        $this->servarr->expects($this->never())->method('removeTag');
        $this->taskRunOptions->initialize(['release_groups' => ['-alpha', '-beta'], 'remove_duplicate_release_group_tags' => false]);

        self::assertTrue($this->makeTask()->processItem(new TaskRunFile('/library/Show/S01E01.mkv'))->isSuccess());
    }
    /** Existing locking tags prevent duplicate or conflicting additions regardless of letter case. */
    #[\PHPUnit\Framework\Attributes\DataProvider('existingLockingTags')]
    public function testExistingLockingTagsRemainEvaluatedWithoutChanges(string $filename, string $label): void
    {
        $this->taskRunOptions->initialize([
            'release_groups' => ['-alpha', '-beta'], 'streaming_services' => ['nf', 'amzn'],
            'remove_duplicate_release_group_tags' => false,
        ]);
        $this->servarr->method('getTags')->willReturn([['id' => 1, 'label' => $label, 'tag' => []]]);
        $this->servarr->expects(self::never())->method('addTag');
        $this->servarr->expects(self::never())->method('removeTag');

        $result = $this->makeTask()->processItem(new TaskRunFile($this->createTemporaryDirectory('locking-conflict') . '/' . $filename));

        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertSame(\App\Tasks\Batch\Results\ItemResolution::Evaluated, $outcome->resolution);
        self::assertFalse($outcome->changed);
        self::assertSame([], $outcome->metadataChanges);
    }

    /** @return array<string, array{string, string}> */
    public static function existingLockingTags(): array
    {
        return [
            'same release group' => ['Movie-ALPHA.mkv', '-ALPHA'],
            'different release group' => ['Movie-ALPHA.mkv', '-BETA'],
            'same platform' => ['Movie.NF.mkv', 'NF'],
            'different platform' => ['Movie.NF.mkv', 'AMZN'],
        ];
    }

    /** The configured opt-out tag ignores surrounding spaces and letter case. */
    public function testOptOutNormalizesTheConfiguredTag(): void
    {
        $this->taskRunOptions->initialize(['opt_out_tag' => '  KEEP-MANUAL  ', 'release_groups' => ['-alpha']]);
        $this->servarr->method('getTags')->willReturn([['id' => 1, 'label' => 'keep-manual', 'tag' => []]]);
        $this->servarr->expects(self::never())->method('addTag');

        $result = $this->makeTask()->processItem(new TaskRunFile($this->createTemporaryDirectory('locking-optout') . '/Movie-ALPHA.mkv'));

        self::assertTrue($result->isSuccess());
        self::assertTrue($result->getValue()->isSkipped());
    }

    /** A dry run with no matching tag reports no projected change. */
    public function testDryRunWithNothingToTagIsEvaluated(): void
    {
        $options = self::createStub(RunOptions::class);
        $options->method('isDryRun')->willReturn(true);
        $this->config = self::createStub(Config::class);
        $this->config->method('runOptions')->willReturn($options);
        $this->servarr->method('getTags')->willReturn([]);
        $this->servarr->expects(self::never())->method('addTag');

        $result = $this->makeTask()->processItem(new TaskRunFile($this->createTemporaryDirectory('locking-empty') . '/Movie.mkv'));

        self::assertTrue($result->isSuccess());
        self::assertFalse($result->getValue()->wouldChange);
        self::assertFalse($result->getValue()->changed);
        self::assertSame([], $result->getValue()->metadataChanges);
    }

    /** Unrelated tags do not hide an existing conflict after release-group deduplication. */
    public function testDeduplicationPreservesUnrelatedTagsAndUppercaseGroups(): void
    {
        $path = $this->createTemporaryDirectory('locking-dedup') . '/Movie.NF.mkv';
        $this->taskRunOptions->initialize(['release_groups' => ['-alpha', '-beta'], 'streaming_services' => ['nf', 'amzn'], 'remove_duplicate_release_group_tags' => true]);
        $this->servarr->method('getTags')->willReturn([
            ['id' => 1, 'label' => '-ALPHA', 'tag' => []],
            ['id' => 2, 'label' => '-BETA', 'tag' => []],
            ['id' => 3, 'label' => 'AMZN', 'tag' => []],
        ]);
        $this->servarr->expects(self::once())->method('removeTag')->with($path, '-beta')->willReturn(Result::successWithBool(true));
        $this->servarr->expects(self::never())->method('addTag');

        $result = $this->makeTask()->processItem(new TaskRunFile($path));

        self::assertTrue($result->isSuccess());
        self::assertSame(['-beta'], array_map(static fn($fact): string => $fact->detail, $result->getValue()->metadataChanges));
    }

    /** A single release-group tag leaves unrelated platform tags available to the conflict guard. */
    public function testOneReleaseGroupDoesNotDiscardOtherTags(): void
    {
        $this->taskRunOptions->initialize(['release_groups' => ['-alpha'], 'streaming_services' => ['nf', 'amzn']]);
        $this->servarr->method('getTags')->willReturn([
            ['id' => 1, 'label' => '-ALPHA', 'tag' => []], ['id' => 2, 'label' => 'AMZN', 'tag' => []],
        ]);
        $this->servarr->expects(self::never())->method('addTag');
        $this->servarr->expects(self::never())->method('removeTag');

        $result = $this->makeTask()->processItem(new TaskRunFile($this->createTemporaryDirectory('locking-single') . '/Movie.NF.mkv'));

        self::assertTrue($result->isSuccess());
        self::assertFalse($result->getValue()->changed);
    }

    /** The group comes from Sonarr's record of the file, so a name that gives another group is not believed. */
    public function testTheReleaseGroupComesFromSonarrNotTheFileName(): void
    {
        $path = '/library/Show/Season 01/Show S01E01 1080p WEB-DL-GROUP.mkv';
        $this->sonarrGroups[$path] = 'MARK';
        $this->taskRunOptions->initialize(['release_groups' => ['-group', 'MARK']]);
        $this->servarr->method('getTags')->willReturn([]);
        $this->servarr->expects(self::once())->method('addTag')->with($path, '-mark')->willReturn(Result::successWithBool(true));

        self::assertTrue($this->makeTask()->processItem(new TaskRunFile($path))->getValue()->changed);
    }

    /** A file Sonarr records no group for gets no tag, whatever its name gives, and the line says why. */
    #[\PHPUnit\Framework\Attributes\DataProvider('filesWithoutASonarrGroup')]
    public function testAFileSonarrGivesNoGroupForGetsNoTag(string|false|null $group): void
    {
        $path = '/library/Show/Season 01/Show S01E01 1080p WEB-DL-GROUP.mkv';
        $this->sonarrGroups[$path] = $group;
        $this->taskRunOptions->initialize(['release_groups' => ['-group']]);
        $this->servarr->method('getTags')->willReturn([]);
        $this->servarr->expects(self::never())->method('addTag');

        $outcome = $this->makeTask()->processItem(new TaskRunFile($path))->getValue();

        self::assertFalse($outcome->changed);
        self::assertSame('Main records no release group for this file', $outcome->report?->summary);
    }

    /**
     * A run that Sonarr's On Import trigger starts reaches a file Sonarr imported a second ago,
     * before any scan stored Sonarr's record of it, as run #1347 did on 2026-12-08 with an
     * episode by playWEB. The run asks Sonarr for the series' files, once, and tags the group
     * Sonarr records for the file. A stored record with no group is asked about the same way.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('storedCopiesWithoutTheGroup')]
    public function testAFileSonarrJustImportedIsTaggedWithTheGroupSonarrRecords(?false $stored): void
    {
        $path = '/library/Only Murders in the Building (2021)/Season 06/Only Murders in the Building (2021) - S06E01 - [DSNP][WEBDL-1080p][EAC3 5.1][h264] - The Changing of the Guard -playWEB.mkv';
        $this->sonarrGroups[$path] = $stored;
        $this->taskRunOptions->initialize(['release_groups' => ['-playweb']]);
        $this->servarr->method('getTags')->willReturn([]);
        $this->servarr->expects(self::once())->method('getFilesByTitlePath')->with($path)->willReturn([
            ServarrApiFile::fromApiData(['seriesId' => 5825, 'relativePath' => 'Season 06/Only Murders in the Building (2021) - S05E10 - Finale -NTb.mkv', 'releaseGroup' => 'NTb'], 'seriesId'),
            ServarrApiFile::fromApiData(['seriesId' => 5825, 'relativePath' => 'Season 06/' . basename($path), 'releaseGroup' => 'playWEB'], 'seriesId'),
        ]);
        $this->servarr->expects(self::once())->method('addTag')->with($path, '-playweb')->willReturn(Result::successWithBool(true));

        self::assertTrue($this->makeTask()->processItem(new TaskRunFile($path))->getValue()->changed);
    }

    /** @return iterable<string, array{false|null}> */
    public static function storedCopiesWithoutTheGroup(): iterable
    {
        yield 'no stored record yet' => [false];
        yield 'a stored record with no group' => [null];
    }

    /**
     * A run asks Sonarr once for the files of a title, however many of its files Tabularr holds
     * no group for, so a Sonarr that does not answer costs one wait a title rather than one a file,
     * and the next run asks again.
     */
    #[DataProvider('sonarrAnswers')]
    public function testARunAsksSonarrOnceATitleForTheGroupsItHoldsNone(bool $answers): void
    {
        $folder = '/library/Show (2020)/Season 01';
        $paths = [];
        foreach (['S01E01', 'S01E02', 'S01E03'] as $episode) {
            $paths[] = $path = $folder . '/Show (2020) - ' . $episode . ' - [WEBDL-1080p] -GROUP.mkv';
            $this->sonarrGroups[$path] = false;
        }
        $this->taskRunOptions->initialize(['release_groups' => ['-group']]);
        $this->servarr->method('getTags')->willReturn([]);
        $this->servarr->method('addTag')->willReturn(Result::successWithBool(true));
        $this->servarr->expects(self::exactly(2))->method('getFilesByTitlePath')->willReturn($answers ? array_map(
            static fn(string $path): ServarrApiFile => ServarrApiFile::fromApiData(['seriesId' => 1, 'relativePath' => 'Season 01/' . basename($path), 'releaseGroup' => 'GROUP'], 'seriesId'),
            $paths,
        ) : null);
        $task = $this->makeTask();

        foreach ([1, 2] as $run) {
            self::assertInstanceOf(RunStartProcessorInterface::class, $task);
            $task->beforeRun($paths);
            foreach ($paths as $path) {
                self::assertSame($answers, $task->processItem(new TaskRunFile($path))->getValue()->changed, 'run ' . $run);
            }
        }
    }

    /** @return iterable<string, array{bool}> */
    public static function sonarrAnswers(): iterable
    {
        yield 'Sonarr answers' => [true];
        yield 'Sonarr does not answer' => [false];
    }

    /**
     * Sonarr answers no file list both for a title it does not hold and when it did not answer, so
     * the run asks it once a title for the title's files to tell the two apart. A file whose
     * group Sonarr did not answer for fails and names Sonarr, rather than reading as a file Sonarr
     * records no group for, as every file of run #40 on 2026-12-08 did while Sonarr was stopped.
     */
    #[DataProvider('titlesSonarrGivesNoFilesFor')]
    public function testAFileWhoseGroupSonarrDidNotAnswerForFailsAndSaysSo(bool $answered): void
    {
        $folder = '/library/Show (2020)/Season 01';
        $paths = [];
        foreach (['S01E01', 'S01E02'] as $episode) {
            $paths[] = $path = $folder . '/Show (2020) - ' . $episode . ' - [WEBDL-1080p] -GROUP.mkv';
            $this->sonarrGroups[$path] = false;
        }
        if (!$answered) {
            $this->knownFiles = Result::dependencyFailure('Connection refused');
        }
        $this->taskRunOptions->initialize(['release_groups' => ['-group']]);
        $this->servarr->method('getTags')->willReturn([]);
        $this->servarr->expects(self::once())->method('getFilesByTitlePath')->willReturn(null);
        $this->servarr->expects(self::never())->method('addTag');
        $task = $this->makeTask();
        $task->beforeRun($paths);

        foreach ($paths as $path) {
            $result = $task->processItem(new TaskRunFile($path));
            if ($answered) {
                self::assertSame('Main records no release group for this file', $result->getValue()->report?->summary);
                continue;
            }
            self::assertTrue($result->isFailure());
            $report = \App\Tasks\Batch\Results\FileReport::failure($result);
            self::assertSame('The media manager did not answer when Tabularr asked for the release group of this file', $report->summary);
            self::assertSame('Main gave no answer.', $report->details[0]->text ?? null);
        }
    }

    /**
     * A title whose tags Sonarr did not answer for fails each of its files and says so, rather than
     * reading as a title with no tags, which would pass over its Opt-Out Tag. The run asks once a
     * title, so a Sonarr that does not answer costs one wait a title, where run #33 on 2026-12-08
     * waited ten seconds for each file.
     */
    public function testATitleWhoseTagsSonarrDidNotAnswerForFailsEachFileAfterOneRequest(): void
    {
        $folder = '/library/Show (2020)/Season 01';
        $paths = [$folder . '/Show.S01E01.NF-GROUP.mkv', $folder . '/Show.S01E02.NF-GROUP.mkv'];
        $this->taskRunOptions->initialize(['release_groups' => ['-group']]);
        $this->servarr->expects(self::once())->method('getTags')->willReturn(null);
        $this->servarr->expects(self::never())->method('addTag');
        $task = $this->makeTask();
        $task->beforeRun($paths);

        $levels = [];
        foreach ($paths as $path) {
            $result = $task->processItem(new TaskRunFile($path));
            self::assertTrue($result->isFailure());
            $report = \App\Tasks\Batch\Results\FileReport::failure($result);
            self::assertSame('The media manager did not answer when Tabularr asked for the tags of this title', $report->summary);
            self::assertSame('Main gave no answer.', $report->details[0]->text ?? null);
            $levels[] = $result->getLogLevel();
        }
        // The run's message names the media manager once, so only its first file is a warning.
        self::assertSame([\App\Core\Models\LogLevel::Warning, \App\Core\Models\LogLevel::Debug], $levels);
    }

    /**
     * A dry run counts a title's new tag once, as a real run adds it once, so the title's later
     * files read as already tagged rather than each saying it would add the same tag.
     */
    public function testADryRunCountsATitlesNewTagOnce(): void
    {
        $dry = self::createStub(RunOptions::class);
        $dry->method('isDryRun')->willReturn(true);
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn($dry);
        $this->config = $config;
        $folder = '/library/Show (2020)/Season 01';
        $paths = [$folder . '/Show.S01E01.NF-GROUP.mkv', $folder . '/Show.S01E02.NF-GROUP.mkv'];
        $this->taskRunOptions->initialize(['streaming_services' => ['nf']]);
        $this->servarr->method('getTags')->willReturn([]);
        $this->servarr->expects(self::never())->method('addTag');
        $task = $this->makeTask(services: true);
        $task->beforeRun($paths);

        $seen = [];
        foreach ($paths as $path) {
            $outcome = $task->processItem(new TaskRunFile($path))->getValue();
            $seen[] = [$outcome->wouldChange, $outcome->report?->summary];
        }

        self::assertSame([[true, 'Would add 1 tag in Main'], [false, 'The title already has its tag']], $seen);
    }

    /** @return iterable<string, array{bool}> */
    public static function titlesSonarrGivesNoFilesFor(): iterable
    {
        yield 'a title Sonarr does not hold' => [true];
        yield 'a Sonarr that did not answer' => [false];
    }

    /** Only when Sonarr itself records no group for the file does the run skip with that reason. */
    public function testAFileSonarrRecordsNoGroupForLiveIsStillSkipped(): void
    {
        $path = '/library/Show/Season 01/Show S01E01 1080p WEB-DL-GROUP.mkv';
        $this->sonarrGroups[$path] = false;
        $this->taskRunOptions->initialize(['release_groups' => ['-group']]);
        $this->servarr->method('getTags')->willReturn([]);
        $this->servarr->method('getFilesByTitlePath')->willReturn([
            ServarrApiFile::fromApiData(['seriesId' => 1, 'relativePath' => 'Season 01/' . basename($path), 'releaseGroup' => ''], 'seriesId'),
        ]);
        $this->servarr->expects(self::never())->method('addTag');

        $outcome = $this->makeTask()->processItem(new TaskRunFile($path))->getValue();

        self::assertSame('Main records no release group for this file', $outcome->report?->summary);
    }

    /** @return iterable<string, array{string|false|null}> */
    public static function filesWithoutASonarrGroup(): iterable
    {
        yield 'a file Sonarr tracks with no group' => [null];
        yield 'a file Sonarr does not track' => [false];
    }

    /** Remove Duplicate Group Tags starts off, so two listed group tags on a title both stay. */
    public function testDuplicateRemovalStartsOff(): void
    {
        $this->servarr->method('getTags')->willReturn([
            ['id' => 1, 'label' => '-alpha', 'tag' => []],
            ['id' => 2, 'label' => '-beta', 'tag' => []],
        ]);
        $this->servarr->expects(self::never())->method('removeTag');
        $this->taskRunOptions->initialize(['release_groups' => ['-alpha', '-beta']]);

        self::assertTrue($this->makeTask()->processItem(new TaskRunFile('/library/Show/S01E01.mkv'))->isSuccess());
    }

    /** The group listed first stays, whatever order the title carries its tags in. */
    public function testDuplicateRemovalKeepsTheGroupListedFirst(): void
    {
        $this->servarr->method('getTags')->willReturn([
            ['id' => 1, 'label' => '-alpha', 'tag' => []],
            ['id' => 2, 'label' => '-beta', 'tag' => []],
        ]);
        $this->servarr->expects(self::once())->method('removeTag')->with('/library/Show/S01E01.mkv', '-alpha')->willReturn(Result::successWithBool(true));
        $this->taskRunOptions->initialize(['release_groups' => ['-beta', '-alpha'], 'remove_duplicate_release_group_tags' => true]);

        self::assertTrue($this->makeTask()->processItem(new TaskRunFile('/library/Show/S01E01.mkv'))->getValue()->changed);
    }
}
