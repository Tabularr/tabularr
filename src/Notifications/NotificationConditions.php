<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Core\Health\HealthIssue;
use App\Core\Health\HealthSeverity;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * The conditions that narrow what a subscription receives, one allowlist per event type.
 *
 * A save stores every condition its type takes, with the defaults filled in, and refuses one
 * the type does not take. The flush reads each event's subject through {@see matches()}, so a
 * target receives a delivery only when its conditions hold. An empty list means every task,
 * library or change. A run whose changes the subject cannot tell counts as having changed
 * something, so the condition never hides a run it knows nothing about.
 */
final class NotificationConditions
{
    /** The task keys a task or file event comes from, or none for every task. */
    public const string TASKS = 'tasks';

    /** Who started the run: {@see STARTED_BY_ANYONE}, {@see STARTED_BY_PERSON} or {@see STARTED_BY_APP}. */
    public const string STARTED_BY = 'startedBy';

    /** Whether only a run or a scan that changed something is sent. */
    public const string CHANGED_ONLY = 'changedOnly';

    /** The library ids an event comes from, or none for every library. */
    public const string LIBRARIES = 'libraries';

    /** The change kinds a file event names, or none for every kind. */
    public const string CHANGES = 'changes';

    /** The lowest health severity sent, a {@see HealthSeverity} value. */
    public const string SEVERITY = 'severity';

    public const string STARTED_BY_ANYONE = 'anyone';
    public const string STARTED_BY_PERSON = 'person';
    public const string STARTED_BY_APP = 'app';

    /** @var list<string> */
    public const array STARTED_BY_VALUES = [self::STARTED_BY_ANYONE, self::STARTED_BY_PERSON, self::STARTED_BY_APP];

    /**
     * The `MediaMutationKind` values a file event names, in the order the dialog lists them.
     * `NotificationConditionsTest` holds the list to the enum.
     *
     * @var list<string>
     */
    public const array CHANGE_KINDS = [
        'content_replaced',
        'renamed',
        'moved',
        'trashed',
        'sidecar_added',
        'independent_added',
        'split_into_independent',
        'aux_consumed',
    ];

    /** A task key as the registry writes one, kept loose so a script task's key passes too. */
    private const string TASK_KEY_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9_.:-]{0,63}$/';

    /**
     * The conditions a type takes, each with its default.
     *
     * @return array<string, mixed>
     */
    public static function defaults(NotificationEventType $type): array
    {
        return match ($type) {
            NotificationEventType::TaskFinished => [self::TASKS => [], self::STARTED_BY => self::STARTED_BY_ANYONE, self::CHANGED_ONLY => true],
            NotificationEventType::TaskFailed => [self::TASKS => [], self::STARTED_BY => self::STARTED_BY_ANYONE, self::CHANGED_ONLY => false],
            NotificationEventType::FileChanged => [self::TASKS => [], self::LIBRARIES => [], self::CHANGES => []],
            NotificationEventType::TitleAdded => [self::LIBRARIES => []],
            NotificationEventType::ScanFinished => [self::LIBRARIES => [], self::CHANGED_ONLY => true],
            NotificationEventType::HealthAlert => [self::SEVERITY => HealthSeverity::Warning->value],
            NotificationEventType::EpisodeMismatch, NotificationEventType::UpdateAvailable, NotificationEventType::Test => [],
        };
    }

    /** The label a change kind has in the dialog. */
    public static function changeLabel(string $kind): string
    {
        return match ($kind) {
            'content_replaced' => 'Rewritten',
            'renamed' => 'Renamed',
            'moved' => 'Moved',
            'trashed' => 'Moved to Trash',
            'sidecar_added' => 'Sidecar Added',
            'independent_added' => 'File Added',
            'split_into_independent' => 'Split',
            'aux_consumed' => 'Removed',
            default => $kind,
        };
    }

    /**
     * The type's conditions with every default filled in, or a refusal naming the first
     * condition the type does not take or a value it cannot hold.
     *
     * @param array<string, mixed> $conditions
     * @return Result<array<string, mixed>>
     */
    public static function normalize(NotificationEventType $type, array $conditions): Result
    {
        $defaults = self::defaults($type);
        $option = $type->optionName() ?? $type->value;
        $normalized = $defaults;
        foreach ($conditions as $name => $value) {
            if (!array_key_exists($name, $defaults)) {
                return self::refused($option . ' takes no condition named "' . $name . '".');
            }
            $read = self::value($name, $value);
            if ($read === null) {
                return self::refused($option . ' cannot use that value for "' . $name . '".');
            }
            $normalized[$name] = $read;
        }

        /** @var Result<array<string, mixed>> $result */
        $result = Result::successWithArray($normalized, 'Notification conditions read.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
        return $result;
    }

    /**
     * Whether an event's subject meets a subscription's conditions. A condition missing from
     * `$conditions` takes its default, so a row stored before a condition existed still reads.
     *
     * @param array<string, mixed> $conditions
     */
    public static function matches(NotificationEvent $event, array $conditions): bool
    {
        $conditions = array_replace(self::defaults($event->type), $conditions);
        $subject = $event->subject;

        return match ($event->type) {
            NotificationEventType::TaskFinished, NotificationEventType::TaskFailed => self::taskMatches($conditions, $subject['taskKey'] ?? null)
                && self::startedByMatches($conditions, $subject['startedBy'] ?? null)
                && (!self::flag($conditions, self::CHANGED_ONLY) || ($subject['changed'] ?? null) !== false),
            NotificationEventType::FileChanged => self::taskMatches($conditions, $subject['taskKey'] ?? null)
                && self::librariesMatch($conditions, [$subject['libraryId'] ?? null])
                && self::listed($conditions, self::CHANGES, $subject['change'] ?? null),
            NotificationEventType::TitleAdded => self::librariesMatch($conditions, [$subject['libraryId'] ?? null]),
            NotificationEventType::ScanFinished => self::librariesMatch($conditions, is_array($subject['libraryIds'] ?? null) ? $subject['libraryIds'] : [])
                && (!self::flag($conditions, self::CHANGED_ONLY) || self::scanChanged($subject['counts'] ?? null)),
            NotificationEventType::HealthAlert => self::severityMatches($conditions, $subject['issue'] ?? null),
            NotificationEventType::EpisodeMismatch, NotificationEventType::UpdateAvailable, NotificationEventType::Test => true,
        };
    }

    /** The value a condition holds once read, or null when it cannot hold this one. */
    private static function value(string $name, mixed $value): mixed
    {
        return match ($name) {
            self::TASKS => self::stringList($value, static fn(string $key): bool => preg_match(self::TASK_KEY_PATTERN, $key) === 1),
            self::CHANGES => self::stringList($value, static fn(string $kind): bool => in_array($kind, self::CHANGE_KINDS, true)),
            self::LIBRARIES => self::idList($value),
            self::STARTED_BY => is_string($value) && in_array($value, self::STARTED_BY_VALUES, true) ? $value : null,
            self::SEVERITY => is_string($value) && HealthSeverity::tryFrom($value)?->isProblem() === true ? $value : null,
            self::CHANGED_ONLY => is_bool($value) ? $value : null,
            default => null,
        };
    }

    /**
     * @param \Closure(string): bool $valid
     * @return list<string>|null
     */
    private static function stringList(mixed $value, \Closure $valid): ?array
    {
        if (!is_array($value)) {
            return null;
        }
        $list = [];
        foreach ($value as $item) {
            if (!is_string($item) || !$valid($item)) {
                return null;
            }
            $list[] = $item;
        }

        return array_values(array_unique($list));
    }

    /** @return list<int>|null */
    private static function idList(mixed $value): ?array
    {
        if (!is_array($value)) {
            return null;
        }
        $list = [];
        foreach ($value as $item) {
            if (!is_int($item) || $item < 1) {
                return null;
            }
            $list[] = $item;
        }
        $list = array_values(array_unique($list));
        sort($list);

        return $list;
    }

    /** @param array<string, mixed> $conditions */
    private static function taskMatches(array $conditions, mixed $taskKey): bool
    {
        return self::listed($conditions, self::TASKS, $taskKey);
    }

    /** @param array<string, mixed> $conditions */
    private static function listed(array $conditions, string $name, mixed $value): bool
    {
        $list = is_array($conditions[$name] ?? null) ? $conditions[$name] : [];

        return $list === [] || (is_string($value) && in_array($value, $list, true));
    }

    /**
     * @param array<string, mixed> $conditions
     * @param array<mixed> $libraryIds
     */
    private static function librariesMatch(array $conditions, array $libraryIds): bool
    {
        $wanted = is_array($conditions[self::LIBRARIES] ?? null) ? $conditions[self::LIBRARIES] : [];
        if ($wanted === []) {
            return true;
        }
        foreach ($libraryIds as $libraryId) {
            if (is_int($libraryId) && in_array($libraryId, $wanted, true)) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, mixed> $conditions */
    private static function startedByMatches(array $conditions, mixed $startedBy): bool
    {
        $wanted = $conditions[self::STARTED_BY] ?? self::STARTED_BY_ANYONE;

        return $wanted === self::STARTED_BY_ANYONE || $wanted === $startedBy;
    }

    /** @param array<string, mixed> $conditions */
    private static function severityMatches(array $conditions, mixed $issue): bool
    {
        $lowest = HealthSeverity::tryFrom(is_string($conditions[self::SEVERITY] ?? null) ? $conditions[self::SEVERITY] : '') ?? HealthSeverity::Warning;

        // A reminder is no problem, so no lowest severity sends it.
        return !$issue instanceof HealthIssue || ($issue->severity->isProblem() && $issue->severity->rank() >= $lowest->rank());
    }

    /** Whether a scan's counts show a change, and true for counts it cannot read. */
    private static function scanChanged(mixed $counts): bool
    {
        if (!$counts instanceof NotificationScanCounts) {
            return true;
        }

        return $counts->filesAdded + $counts->filesChanged + $counts->filesRenamed + $counts->filesMoved
            + $counts->filesMissing + $counts->titlesAdded > 0;
    }

    /** @param array<string, mixed> $conditions */
    private static function flag(array $conditions, string $name): bool
    {
        return ($conditions[$name] ?? false) === true;
    }

    /** @return Result<never> */
    private static function refused(string $message): Result
    {
        return Result::invalidArgumentFailure($message, LogLevel::Notice)
            ->withCategory(LogCategory::forClass(self::class));
    }
}
