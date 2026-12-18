<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnectionFactory;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaWriteTransaction;
use App\Library\TitleTags\Sync\TagSyncSettingsRepository;
use App\Library\TitleTags\Sync\TagSyncSettingsService;
use App\Library\TitleTags\TagGroupRepository;
use App\Library\TitleTags\TagGroupService;
use App\Library\TitleTags\TagSets\IncludedTagSets;
use App\Library\TitleTags\TitleTagConfigurationTransfer;
use App\Library\TitleTags\TitleTagIntegrationService;
use App\Library\TitleTags\TitleTagRuleConditionValidator;
use App\Library\TitleTags\TitleTagRuleRepository;
use App\Scheduling\ScheduleRepository;
use App\Scheduling\TitleTagSyncSchedules;
use App\Tasks\Execution\TaskRegistry;
use App\Web\Repositories\StarterRuleRepository;
use App\Web\Services\StarterRuleCopyUpgrade;

/**
 * Builds a {@see TitleTagConfigurationTransfer} over a test database with real group and
 * sync settings services. The caller passes the `Config` the sync settings read their
 * minimum schedule interval from.
 */
final class TitleTagConfigurationTransferFixture
{
    public static function create(
        MainDatabase $mainDatabase,
        LoggerInterface $logger,
        SqliteRunnerFactory $runnerFactory,
        MediaWriteTransaction $transaction,
        TitleTagIntegrationService $integrationService,
        Config $config,
    ): TitleTagConfigurationTransfer {
        (new SqliteConnectionFactory())->configure($mainDatabase->getDb(), $logger);
        return new TitleTagConfigurationTransfer(
            $mainDatabase,
            $logger,
            $runnerFactory,
            $transaction,
            $integrationService,
            new TagGroupService(new TagGroupRepository($mainDatabase, $logger, $runnerFactory), $transaction),
            new TagSyncSettingsService(
                new TagSyncSettingsRepository($mainDatabase, $logger, $runnerFactory),
                $config,
                new TitleTagSyncSchedules(new ScheduleRepository($mainDatabase, $runnerFactory, $logger, resultHandler: new ResultHandler($logger), ), new TaskRegistry(), \Tests\Support\Clock\ZonedScheduleClock::in()),
                $integrationService,
            ),
            new TitleTagRuleConditionValidator(),
            new \App\Library\References\ReferenceDirectory($mainDatabase, $logger, $runnerFactory),
            new TitleTagRuleRepository($mainDatabase, $logger, $runnerFactory, new ResultHandler($logger)),
            self::starterCopies($logger, $config),
        );
    }

    /**
     * The upgrade of starter rule copies the import asks, over the shipped Starter Rules set that
     * `$config`'s app folder holds.
     */
    public static function starterCopies(LoggerInterface $logger, Config $config): StarterRuleCopyUpgrade
    {
        return new StarterRuleCopyUpgrade(new StarterRuleRepository(new IncludedTagSets($config, $logger)), new ResultHandler($logger), $logger);
    }
}
