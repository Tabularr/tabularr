<?php

declare(strict_types=1);

namespace App\Scheduling;

use App\Connections\Registry\ConnectionRepository;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Scheduling\Models\Schedule;

/**
 * Why a connection's own tag sync schedule is skipped. TITLE_TAG_SYNC.md "Schedules and scans"
 * states the rule.
 *
 * A row whose connection is disabled or deleted keeps its interval and its pause. The
 * scheduler advances it without a run while the connection is gone, and the Schedules page
 * shows the sentence on it, so the row resumes by itself when the connection comes back.
 * This is a class of its own because {@see TitleTagSyncSchedules} is reached from the
 * connection purge, which {@see ConnectionRepository} runs, and reading connections there
 * would close that loop.
 */
final class TitleTagSyncScheduleSkips
{
    private const string CATEGORY = self::class;

    public function __construct(
        private readonly ScheduleRepository $scheduleRepository,
        private readonly ConnectionRepository $connectionRepository,
    ) {}

    /**
     * The sentence of every tag sync row that is skipped now, keyed by schedule id.
     *
     * @return Result<array<int, string>>
     */
    public function reasons(): Result
    {
        $rows = $this->scheduleRepository->listBySystemKeyPrefix(TitleTagSyncSchedules::KEY_PREFIX);
        if ($rows->isFailure()) {
            return $rows;
        }
        if ($rows->getValue() === []) {
            return Result::successWithArray([], 'No tag sync schedule.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        $states = $this->connectionRepository->listStates();
        if ($states->isFailure()) {
            return $states;
        }

        $reasons = [];
        foreach ($rows->getValue() as $schedule) {
            $state = $states->getValue()[TitleTagSyncSchedules::connectionIdOf($schedule->systemKey)] ?? null;
            $reason = self::reason($state);
            if ($reason !== '') {
                $reasons[$schedule->id] = $reason;
            }
        }

        return Result::successWithArray($reasons, sprintf('%s skipped.', CountFormatter::withNoun(count($reasons), 'tag sync schedule', 'tag sync schedules')), LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * The sentence for one row, or '' when the row runs. A row this class does not own is
     * never skipped here, and costs no query.
     *
     * @return Result<string>
     */
    public function reasonFor(Schedule $schedule): Result
    {
        if (!TitleTagSyncSchedules::owns($schedule->systemKey)) {
            return Result::successWithString('', '', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        $reasons = $this->reasons();
        if ($reasons->isFailure()) {
            return $reasons;
        }

        return Result::successWithString($reasons->getValue()[$schedule->id] ?? '', '', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /** @param array{name: string, enabled: bool, deleted: bool}|null $state */
    private static function reason(?array $state): string
    {
        return match (true) {
            $state === null => 'Skipped while its connection is deleted.',
            $state['deleted'] => sprintf('Skipped while %s is deleted.', $state['name']),
            !$state['enabled'] => sprintf('Skipped while %s is disabled.', $state['name']),
            default => '',
        };
    }
}
