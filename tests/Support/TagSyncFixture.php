<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Config\Config;
use App\Connections\Registry\ConnectionReach;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnectionFactory;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaWriteTransaction;
use App\Library\TitleTags\Remote\RemoteTagGatewayRegistry;
use App\Library\TitleTags\Remote\TitleTagOwedPushRepository;
use App\Library\TitleTags\Remote\TitleTagPushEnqueuer;
use App\Library\TitleTags\Remote\TitleTagRemoteRefresher;
use App\Library\TitleTags\Sync\RuleTagSendService;
use App\Library\TitleTags\Sync\TagAppearancePicker;
use App\Library\TitleTags\Sync\TagLinkService;
use App\Library\TitleTags\Sync\TagNameResolver;
use App\Library\TitleTags\Sync\TagNameSmartCaseConverter;
use App\Library\TitleTags\Sync\TagReviewService;
use App\Library\TitleTags\Sync\TagSkipRepository;
use App\Library\TitleTags\Sync\TagSyncCreatedTagRepository;
use App\Library\TitleTags\Sync\TagSyncEngine;
use App\Library\TitleTags\Sync\TagSyncPlanner;
use App\Library\TitleTags\Sync\TagSyncReapplyService;
use App\Library\TitleTags\Sync\TagSyncRepository;
use App\Library\TitleTags\Sync\TagSyncRunner;
use App\Library\TitleTags\Sync\TagSyncSettingsRepository;
use App\Library\TitleTags\Sync\TagSyncSettingsService;
use App\Library\TitleTags\TagGroupRepository;
use App\Library\TitleTags\TagGroupService;
use App\Library\TitleTags\TagSets\IncludedTagSets;
use App\Library\TitleTags\TitleTagAssignmentRepository;
use App\Library\TitleTags\TitleTagDeleteService;
use App\Library\TitleTags\TitleTagIntegrationService;
use App\Library\TitleTags\TitleTagRepository;
use App\Library\TitleTags\TitleTagRuleRepository;
use App\Library\TitleTags\TitleTagService;
use App\MediaTable\Presets\UiPresetRepository;
use App\Scheduling\ScheduleRepository;
use App\Scheduling\TitleTagSyncSchedules;
use App\Tasks\Execution\TaskRegistry;
use App\Web\Presenters\TagAppsIsland;
use App\Web\Presenters\TagPaneIsland;
use App\Web\Query\TagPageSummaryQuery;
use App\Web\Query\TagViewQuery;
use App\Web\Security\CsrfService;
use App\Web\Templating\ViewRenderer;

/**
 * The tag sync's real collaborators over a test database: the tag and link services, the
 * settings with their schedule rows, and the engine. {@see runner()} adds the per-connection
 * loop around a refresher the caller builds with its own gateway, {@see review()} the
 * review actions, and {@see paneIsland()} the Title Tags page's pane over all of it.
 */
final class TagSyncFixture
{
    private function __construct(
        public readonly TitleTagIntegrationService $integration,
        public readonly TagSyncSettingsService $settings,
        public readonly TitleTagSyncSchedules $schedules,
        public readonly TagSyncEngine $engine,
        public readonly TitleTagService $tags,
        public readonly TitleTagRepository $tagRepository,
        private readonly LoggerInterface $logger,
        private readonly MainDatabase $mainDatabase,
        private readonly SqliteRunnerFactory $factory,
        private readonly MediaWriteTransaction $transaction,
        private readonly TagGroupRepository $groupRepository,
        private readonly TitleTagOwedPushRepository $owedPushes,
        private readonly Config $config,
    ) {}

    public static function create(
        MainDatabase $mainDatabase,
        LoggerInterface $logger,
        SqliteRunnerFactory $factory,
        MediaWriteTransaction $transaction,
        Config $config,
        ?RemoteTagGatewayRegistry $gateways = null,
    ): self {
        (new SqliteConnectionFactory())->configure($mainDatabase->getDb(), $logger);
        $owedPushes = new TitleTagOwedPushRepository($mainDatabase, $logger, $factory);
        $tagRepository = new TitleTagRepository($mainDatabase, $logger, $factory);
        $presets = new UiPresetRepository($mainDatabase, $logger, new ResultHandler($logger), $factory);
        $tags = new TitleTagService(
            $tagRepository,
            new TitleTagAssignmentRepository($mainDatabase, $logger, $factory),
            $presets,
            new InMemoryTitleTagPinStore(),
            $transaction,
            new TitleTagPushEnqueuer($mainDatabase, $logger, $factory, $owedPushes),
            RemoteTagPushFixture::drainer($mainDatabase, $logger, $factory, $transaction),
            new ResultHandler($logger),
        );
        $syncRepository = new TagSyncRepository($mainDatabase, $logger, $factory);
        $resolver = new TagNameResolver(new TagNameSmartCaseConverter());
        $integration = new TitleTagIntegrationService(
            $mainDatabase,
            $logger,
            $factory,
            $transaction,
            $owedPushes,
            $gateways ?? RemoteTagPushFixture::registry(),
        );
        $schedules = new TitleTagSyncSchedules(new ScheduleRepository($mainDatabase, $factory, $logger, resultHandler: new \App\Core\Utils\ResultHandler($logger), ), new TaskRegistry(), \Tests\Support\Clock\ZonedScheduleClock::in());
        $settings = new TagSyncSettingsService(new TagSyncSettingsRepository($mainDatabase, $logger, $factory), $config, $schedules, $integration);
        $groupRepository = new TagGroupRepository($mainDatabase, $logger, $factory);

        return new self(
            $integration,
            $settings,
            $schedules,
            new TagSyncEngine(
                $settings,
                $syncRepository,
                new TagSyncPlanner($resolver, new TagAppearancePicker()),
                new TagGroupService($groupRepository, $transaction),
                $groupRepository,
                $tags,
                $tagRepository,
                $presets,
                $integration,
                $transaction,
                new TagSkipRepository($mainDatabase, $logger, $factory),
            ),
            $tags,
            $tagRepository,
            $logger,
            $mainDatabase,
            $factory,
            $transaction,
            $groupRepository,
            $owedPushes,
            $config,
        );
    }

    public function review(): TagReviewService
    {
        return new TagReviewService(
            $this->settings,
            $this->engine,
            new TagSkipRepository($this->mainDatabase, $this->logger, $this->factory),
            $this->integration,
            $this->tagRepository,
            $this->tags,
            $this->groupRepository,
            $this->transaction,
            RemoteTagPushFixture::drainer($this->mainDatabase, $this->logger, $this->factory, $this->transaction),
            $this->owedPushes,
            new ResultHandler($this->logger),
        );
    }

    /** The explicit settings save that reapplies enabled options to newly created tags. */
    public function reapply(): TagSyncReapplyService
    {
        return new TagSyncReapplyService(
            $this->settings,
            new TagSyncCreatedTagRepository($this->mainDatabase, $this->logger, $this->factory),
            new TagNameSmartCaseConverter(),
            new TagAppearancePicker(),
            $this->tags,
            $this->tagRepository,
            $this->transaction,
        );
    }

    /** The service that changes directions of existing app links. */
    public function links(): TagLinkService
    {
        return new TagLinkService(
            $this->mainDatabase,
            $this->logger,
            $this->factory,
            $this->settings,
            $this->integration,
            $this->tagRepository,
            new TagSkipRepository($this->mainDatabase, $this->logger, $this->factory),
            $this->owedPushes,
            $this->transaction,
        );
    }

    /** The tag delete, whose pushes go to `$gateway` and fail for a connection it cannot resolve. */
    public function deleter(?RecordingRemoteTagGateway $gateway = null): TitleTagDeleteService
    {
        return new TitleTagDeleteService(
            $this->tagRepository,
            new TitleTagRuleRepository($this->mainDatabase, $this->logger, $this->factory, resultHandler: new \App\Core\Utils\ResultHandler($this->logger), ),
            new UiPresetRepository($this->mainDatabase, $this->logger, new ResultHandler($this->logger), $this->factory),
            $this->integration,
            new TagSkipRepository($this->mainDatabase, $this->logger, $this->factory),
            $this->owedPushes,
            RemoteTagPushFixture::drainer($this->mainDatabase, $this->logger, $this->factory, $this->transaction, $this->owedPushes, $gateway),
            $this->transaction,
        );
    }

    public function viewQuery(): TagViewQuery
    {
        return new TagViewQuery(
            $this->mainDatabase,
            $this->logger,
            $this->factory,
            $this->engine,
            $this->settings,
            $this->review(),
            new TagSkipRepository($this->mainDatabase, $this->logger, $this->factory),
            new ResultHandler($this->logger),
            $this->ruleTagSends(),
        );
    }

    /** The rule dialog's sends, over the fixture's links and the stored app rules. */
    public function ruleTagSends(): RuleTagSendService
    {
        return new RuleTagSendService(
            $this->mainDatabase,
            $this->logger,
            $this->factory,
            $this->links(),
            $this->settings,
        );
    }

    /** The page's pane, with its nav and cards, rendered by the caller's renderer. */
    public function paneIsland(ViewRenderer $renderer, CsrfService $csrf, ?IncludedTagSets $tagSets = null): TagPaneIsland
    {
        $resultHandler = new ResultHandler($this->logger);
        $groups = new TagGroupService($this->groupRepository, $this->transaction);
        $summary = new TagPageSummaryQuery($this->mainDatabase, $this->logger, $this->factory, $this->settings, $this->engine, $groups, $resultHandler);

        return new TagPaneIsland(
            $summary,
            $this->viewQuery(),
            $this->settings,
            new UiPresetRepository($this->mainDatabase, $this->logger, $resultHandler, $this->factory),
            new TagAppsIsland($summary, $renderer, $csrf, $resultHandler),
            $renderer,
            $resultHandler,
            $tagSets ?? new IncludedTagSets($this->config, $this->logger),
        );
    }

    public function runner(TitleTagRemoteRefresher $refresher, ?ConnectionReach $reach = null): TagSyncRunner
    {
        return new TagSyncRunner($this->settings, $refresher, $this->engine, $this->schedules, new ResultHandler($this->logger), $reach);
    }
}
