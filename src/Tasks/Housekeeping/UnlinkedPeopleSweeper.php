<?php

declare(strict_types=1);

namespace App\Tasks\Housekeeping;

use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DbClock;
use App\Library\Identity\PeopleRepository;

/**
 * Deletes the people no credit names whose row is {@see SettingsRegistry::UNLINKED_PERSON_GRACE_HOURS} old.
 *
 * A person row that no title or track credits shows nowhere in the app. The grace leaves a
 * person a running sync has just resolved alone until its credit is written, because the
 * Plex sync stamps a resolved row older than half the grace with the real clock, and reads
 * a person from its cache for an hour at most.
 */
class UnlinkedPeopleSweeper
{
    public function __construct(
        private readonly PeopleRepository $people,
        private readonly LoggerInterface $logger,
    ) {}

    /** @return Result<int> people deleted */
    public function run(): Result
    {
        $cutoff = (new \DateTimeImmutable(DbClock::now(), new \DateTimeZone('UTC')))
            ->modify('-' . SettingsRegistry::UNLINKED_PERSON_GRACE_HOURS . ' hours')
            ->format(DbClock::FORMAT);

        $swept = $this->people->deleteUnlinkedPeopleOlderThan($cutoff);
        if ($swept->isFailure()) {
            return $swept;
        }

        $deleted = $swept->getValue();
        if ($deleted > 0) {
            $this->logger->info(
                'Deleted ' . CountFormatter::withNoun($deleted, 'person', 'people') . ' no credit names.',
                LogCategory::forClass(self::class),
            );
        }

        return Result::successWithInt($deleted, 'Unlinked people swept.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }
}
