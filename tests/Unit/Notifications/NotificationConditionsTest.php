<?php

declare(strict_types=1);

namespace Tests\Unit\Notifications;

use App\Core\Health\HealthIssue;
use App\Core\Health\HealthSeverity;
use App\Notifications\NotificationConditions;
use App\Notifications\NotificationEvent;
use App\Notifications\NotificationEventType;
use App\Notifications\NotificationScanCounts;
use App\Tasks\Batch\Results\MediaMutationKind;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The allowlist each event type takes, the defaults a save fills in, and the flush's reading. */
final class NotificationConditionsTest extends TestCase
{
    public function testTheChangeKindsAreTheMutationKindsInTheDialogsOrder(): void
    {
        $values = array_map(static fn(MediaMutationKind $kind): string => $kind->value, MediaMutationKind::cases());
        sort($values);
        $listed = NotificationConditions::CHANGE_KINDS;
        sort($listed);

        self::assertSame($values, $listed);
        foreach (NotificationConditions::CHANGE_KINDS as $kind) {
            self::assertNotSame($kind, NotificationConditions::changeLabel($kind), $kind . ' has no label.');
        }
    }

    public function testTheDefaultsAreTheOnesTheOwnerApproved(): void
    {
        self::assertSame(
            ['tasks' => [], 'startedBy' => 'anyone', 'changedOnly' => true],
            NotificationConditions::defaults(NotificationEventType::TaskFinished),
        );
        self::assertSame(
            ['tasks' => [], 'startedBy' => 'anyone', 'changedOnly' => false],
            NotificationConditions::defaults(NotificationEventType::TaskFailed),
        );
        self::assertSame(['tasks' => [], 'libraries' => [], 'changes' => []], NotificationConditions::defaults(NotificationEventType::FileChanged));
        self::assertSame(['libraries' => []], NotificationConditions::defaults(NotificationEventType::TitleAdded));
        self::assertSame(['libraries' => [], 'changedOnly' => true], NotificationConditions::defaults(NotificationEventType::ScanFinished));
        self::assertSame(['severity' => 'warning'], NotificationConditions::defaults(NotificationEventType::HealthAlert));
        self::assertSame([], NotificationConditions::defaults(NotificationEventType::UpdateAvailable));
    }

    public function testASaveStoresEveryConditionWithTheDefaultsFilledIn(): void
    {
        $read = NotificationConditions::normalize(NotificationEventType::FileChanged, ['libraries' => [3, 3, 1], 'changes' => ['renamed']]);

        self::assertTrue($read->isSuccess(), $read->getMessage());
        self::assertSame(['tasks' => [], 'libraries' => [1, 3], 'changes' => ['renamed']], $read->getValue());
    }

    /**
     * @return iterable<string, array{NotificationEventType, array<string, mixed>, string}>
     */
    public static function refusedProvider(): iterable
    {
        yield 'a condition the type does not take' => [NotificationEventType::TitleAdded, ['severity' => 'error'], 'takes no condition named "severity"'];
        yield 'an update with any condition' => [NotificationEventType::UpdateAvailable, ['libraries' => []], 'takes no condition named "libraries"'];
        yield 'an unknown change kind' => [NotificationEventType::FileChanged, ['changes' => ['exploded']], 'cannot use that value for "changes"'];
        yield 'a library that is not an id' => [NotificationEventType::ScanFinished, ['libraries' => ['Movies']], 'cannot use that value for "libraries"'];
        yield 'an unknown starter' => [NotificationEventType::TaskFinished, ['startedBy' => 'robot'], 'cannot use that value for "startedBy"'];
        yield 'a flag that is not a boolean' => [NotificationEventType::TaskFinished, ['changedOnly' => 'yes'], 'cannot use that value for "changedOnly"'];
        yield 'an unknown severity' => [NotificationEventType::HealthAlert, ['severity' => 'catastrophic'], 'cannot use that value for "severity"'];
        yield 'a reminder as the lowest severity' => [NotificationEventType::HealthAlert, ['severity' => 'reminder'], 'cannot use that value for "severity"'];
        yield 'a task key with a space' => [NotificationEventType::TaskFailed, ['tasks' => ['two words']], 'cannot use that value for "tasks"'];
    }

    /** @param array<string, mixed> $conditions */
    #[DataProvider('refusedProvider')]
    public function testASaveRefusesWhatTheTypeDoesNotTake(NotificationEventType $type, array $conditions, string $reason): void
    {
        $read = NotificationConditions::normalize($type, $conditions);

        self::assertTrue($read->isFailure());
        self::assertStringContainsString($reason, $read->getMessage());
        self::assertTrue(str_starts_with($read->getMessage(), $type->optionName() . ' '), 'The refusal names the event first.');
    }

    public function testATaskEventMeetsItsTasksStarterAndChange(): void
    {
        $conditions = ['tasks' => ['02abd637'], 'startedBy' => 'person', 'changedOnly' => true];

        self::assertTrue(NotificationConditions::matches(NotificationEvent::taskFinished(1, 'Stats', '', '02abd637', true, true), $conditions));
        self::assertFalse(NotificationConditions::matches(NotificationEvent::taskFinished(1, 'Other', '', 'f00dcafe', true, true), $conditions));
        self::assertFalse(NotificationConditions::matches(NotificationEvent::taskFinished(1, 'Stats', '', '02abd637', false, true), $conditions));
        self::assertFalse(NotificationConditions::matches(NotificationEvent::taskFinished(1, 'Stats', '', '02abd637', true, false), $conditions));
        self::assertTrue(
            NotificationConditions::matches(NotificationEvent::taskFinished(1, 'Stats', '', '02abd637', true, null), $conditions),
            'A run whose change is unknown counts as changed.',
        );
        self::assertTrue(
            NotificationConditions::matches(NotificationEvent::taskFinished(1, 'Stats', '', '02abd637', true, false)->withChanged(true), $conditions),
            'The run recorder\'s answer replaces the one raised at the terminal write.',
        );
    }

    public function testAMissingConditionTakesItsDefault(): void
    {
        $unchanged = NotificationEvent::taskFinished(1, 'Remux', '', 'f00dcafe', true, false);

        self::assertFalse(NotificationConditions::matches($unchanged, []));
        self::assertTrue(NotificationConditions::matches(NotificationEvent::taskFailed(1, 'Remux', '', 'f00dcafe', true, false), []));
    }

    public function testAFileEventMeetsItsLibrariesAndChanges(): void
    {
        $conditions = ['tasks' => [], 'libraries' => [2], 'changes' => ['renamed', 'moved']];

        self::assertTrue(NotificationConditions::matches(NotificationEvent::fileChanged('moved', 1, 'k', 'Remux', 'a.mkv', 4, [5], 2), $conditions));
        self::assertFalse(NotificationConditions::matches(NotificationEvent::fileChanged('trashed', 1, 'k', 'Remux', 'a.mkv', 4, [], 2), $conditions));
        self::assertFalse(NotificationConditions::matches(NotificationEvent::fileChanged('moved', 1, 'k', 'Remux', 'a.mkv', 4, [5], 3), $conditions));
        self::assertFalse(
            NotificationConditions::matches(NotificationEvent::fileChanged('moved', 1, 'k', 'Remux', 'a.mkv', 4, [5], null), $conditions),
            'A file outside every library is in none of the chosen ones.',
        );
    }

    public function testAScanMeetsItsLibrariesWhenAnyOfThemIsChosen(): void
    {
        $found = new NotificationScanCounts(9, 0, 0, 0, 0, 0, 1, 0);
        $nothing = new NotificationScanCounts(9, 0, 0, 0, 0, 0, 0, 0);
        $conditions = ['libraries' => [2], 'changedOnly' => true];

        self::assertTrue(NotificationConditions::matches(NotificationEvent::scanFinished(1, 'Scan', [1, 2], $found), $conditions));
        self::assertFalse(NotificationConditions::matches(NotificationEvent::scanFinished(1, 'Scan', [1, 3], $found), $conditions));
        self::assertFalse(NotificationConditions::matches(NotificationEvent::scanFinished(1, 'Scan', [2], $nothing), $conditions));
        self::assertTrue(NotificationConditions::matches(NotificationEvent::scanFinished(1, 'Scan', [2], $nothing), ['libraries' => [], 'changedOnly' => false]));
    }

    public function testAHealthAlertMeetsTheLowestSeverity(): void
    {
        $warning = NotificationEvent::healthAlert(new HealthIssue('disk.low', HealthSeverity::Warning, 'Disk space is low', 'Free some space.'));
        $error = NotificationEvent::healthAlert(new HealthIssue('tool.ffmpeg', HealthSeverity::Error, 'FFmpeg is missing', 'Install FFmpeg.'));

        self::assertTrue(NotificationConditions::matches($warning, ['severity' => 'warning']));
        self::assertFalse(NotificationConditions::matches($warning, ['severity' => 'error']));
        self::assertTrue(NotificationConditions::matches($error, ['severity' => 'error']));
    }

    /** A reminder, such as no password set, is no problem, so no health alert is ever sent for it. */
    public function testAReminderNeverMeetsAHealthAlert(): void
    {
        $reminder = NotificationEvent::healthAlert(new HealthIssue('security.authentication_off', HealthSeverity::Reminder, 'No password is set', 'Set a password.'));

        self::assertFalse(NotificationConditions::matches($reminder, ['severity' => 'warning']));
        self::assertFalse(NotificationConditions::matches($reminder, []));
        self::assertFalse(NotificationConditions::matches($reminder, ['severity' => 'reminder']));
    }

    public function testATitleMeetsItsLibrary(): void
    {
        self::assertTrue(NotificationConditions::matches(NotificationEvent::titleAdded(1, 'Title', 'Movies', 2), ['libraries' => [2]]));
        self::assertFalse(NotificationConditions::matches(NotificationEvent::titleAdded(1, 'Title', 'Movies', 3), ['libraries' => [2]]));
        self::assertTrue(NotificationConditions::matches(NotificationEvent::titleAdded(1, 'Title', 'Movies', 3), ['libraries' => []]));
    }
}
