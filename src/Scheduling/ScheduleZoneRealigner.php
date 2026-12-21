<?php

declare(strict_types=1);

namespace App\Scheduling;

use App\Config\Config;
use App\Config\Loading\ConfigSettingsHydrator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\MessageAudience;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\Scheduling\Models\Schedule;
use App\Scheduling\Models\ScheduleCadence;

/**
 * Recomputes every schedule's due time after the Timezone setting moved the zone its time of
 * day is read in, as saving each schedule does.
 *
 * A change that leaves the zone as it was, such as Automatic to the zone Automatic already
 * resolves to, moves nothing.
 */
class ScheduleZoneRealigner
{
    /** The setting the schedules' zone follows. */
    public const string SETTING = 'general.timezone';

    /** What moves a schedule the save could not. */
    private const string HOW_TO_MOVE = 'Save each schedule on ' . NameMark::OPEN . SettingsPath::Schedules->value . NameMark::CLOSE . ' and ' . NameMark::OPEN . SettingsPath::SystemSchedules->value . NameMark::CLOSE . ' to move it.';

    public function __construct(
        private readonly ScheduleRepository        $scheduleRepository,
        private readonly AutomaticScheduleInterval $automaticInterval,
        private readonly ScheduleClock             $scheduleClock,
        private readonly Config                    $config,
        private readonly ConfigSettingsHydrator    $hydrator,
        private readonly ResultHandler             $resultHandler,
        private readonly LoggerInterface           $logger,
    ) {}

    /** The schedules' zone now, which a save reads before it stores a new one. */
    public function zoneName(): string
    {
        return $this->scheduleClock->zoneName();
    }

    /**
     * Moves every schedule to its next occurrence from now when the stored zone is not
     * `$previousZone`. A disabled schedule moves too, as its save moves it.
     *
     * Each row that cannot be written is named in the failure, after the rest have moved. Saving
     * the same zone again moves nothing, so the failure says which schedules to save.
     *
     * @return Result<list<string>> the names of the schedules that were moved
     */
    public function realignFrom(string $previousZone): Result
    {
        // This request read the settings before the save wrote them.
        $hydrated = $this->hydrator->hydrate($this->config)->log($this->resultHandler, __METHOD__);
        if ($hydrated->isFailure()) {
            return Result::databaseFailure(NameMark::fromStars('The new *Timezone* could not be read: ') . ReaderMessage::of($hydrated) . ' ' . self::HOW_TO_MOVE)->withFailureReason(MessageAudience::Reader)->withCause($hydrated)->withCategory(LogCategory::forClass(self::class));
        }
        if ($this->zoneName() === $previousZone) {
            return Result::successWithArray([], 'The time zone did not change.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $listed = $this->scheduleRepository->listAll()->log($this->resultHandler, __METHOD__);
        if ($listed->isFailure()) {
            return Result::databaseFailure('The schedules could not be read: ' . ReaderMessage::of($listed) . ' ' . self::HOW_TO_MOVE)->withFailureReason(MessageAudience::Reader)->withCause($listed)->withCategory(LogCategory::forClass(self::class));
        }

        $now = $this->scheduleClock->now();
        $moved = [];
        $left = [];
        /** @var Schedule $schedule */
        foreach ($listed->getValue() as $schedule) {
            $derived = $this->derivedCadence($schedule);
            $nextDue = ($derived ?? $schedule->cadence())->nextDueUtcAfter($now);
            $advanced = $this->scheduleRepository->advanceNextDue($schedule->id, $nextDue, $derived)->log($this->resultHandler, __METHOD__);
            if ($advanced->isFailure()) {
                // One row that would not move is no reason to leave the rest in the old zone.
                $this->logger->warning(
                    'Could not move "' . LogText::name($schedule->scheduleName) . '" to the new time zone: ' . $advanced->getMessage(),
                    LogCategory::forClass(self::class),
                );
                $left[] = $schedule->scheduleName;
                continue;
            }
            $moved[] = $schedule->scheduleName;
        }
        $this->logger->verbose(sprintf(
            'Moved %s from %s to %s: %s.',
            CountFormatter::withNoun(count($moved), 'schedule', 'schedules'),
            $previousZone,
            LogText::name($this->zoneName()),
            implode(', ', $moved),
        ), LogCategory::forClass(self::class));

        if ($left !== []) {
            return Result::databaseFailure('Not moved to it: ' . implode(', ', $left) . '. ' . self::HOW_TO_MOVE)->withFailureReason(MessageAudience::Reader)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithArray($moved, 'Moved ' . CountFormatter::withNoun(count($moved), 'schedule', 'schedules') . '.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** The cadence of a schedule at Automatic, or null for one with a fixed interval. */
    private function derivedCadence(Schedule $schedule): ?ScheduleCadence
    {
        if (!$schedule->isAutomatic()) {
            return null;
        }
        $resolved = $this->automaticInterval->resolve($schedule)->log($this->resultHandler, __METHOD__);

        return $resolved->isSuccess() ? $schedule->automaticCadence($resolved->getValue()->asInt()) : null;
    }
}
