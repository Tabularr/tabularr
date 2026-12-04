<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Tasks\Scripts\ScriptTask;
use App\Tasks\Scripts\ScriptTaskState;
use App\Web\Presenters\ScriptTaskRowPresenter;
use App\Web\Presenters\StateDotTone;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Each state's row on Settings → Script Tasks: what it shows and which actions it offers. */
final class ScriptTaskRowPresenterTest extends TestCase
{
    /** @return iterable<string, array{ScriptTaskState, string, StateDotTone, bool, bool}> */
    public static function states(): iterable
    {
        yield 'new' => [ScriptTaskState::New, 'New', StateDotTone::Info, true, false];
        yield 'on' => [ScriptTaskState::On, 'On', StateDotTone::Live, true, false];
        yield 'off' => [ScriptTaskState::Off, 'Off', StateDotTone::Muted, true, false];
        yield 'changed' => [ScriptTaskState::Changed, 'Changed', StateDotTone::Warning, true, false];
        yield 'failed' => [ScriptTaskState::Failed, 'Failed', StateDotTone::Warning, false, false];
        yield 'missing' => [ScriptTaskState::Missing, 'Missing', StateDotTone::Muted, false, true];
    }

    #[DataProvider('states')]
    public function testEachStatesRow(ScriptTaskState $state, string $label, StateDotTone $tone, bool $canSwitch, bool $removable): void
    {
        $failed = $state === ScriptTaskState::Failed;
        $row = self::row($state, probeError: $failed ? 'The file declares a function.' : null);
        $fingerprints = $state === ScriptTaskState::Missing ? [] : ['FindSampleFiles.php' => 'bb'];

        $view = ScriptTaskRowPresenter::rows([$row], $fingerprints)[0];

        self::assertSame($label, $view['state']);
        self::assertSame($tone, $view['tone']);
        self::assertSame($canSwitch, $view['canSwitch']);
        self::assertSame($removable, $view['removable']);
        self::assertSame($state === ScriptTaskState::On, $view['on']);
        self::assertFalse($view['checking']);
        self::assertSame($failed ? '' : 'Find Sample Files', $view['label'], 'A refused file holds no declaration to name it.');
        self::assertSame('5d117bce', $view['key']);
        self::assertSame($failed ? 'The file declares a function.' : '', $view['error']);
    }

    /** @return iterable<string, array{ScriptTaskState, string, bool}> */
    public static function notes(): iterable
    {
        yield 'new' => [ScriptTaskState::New, 'Waits for you to switch it on.', false];
        yield 'on' => [ScriptTaskState::On, '', false];
        yield 'off' => [ScriptTaskState::Off, '', true];
        yield 'changed' => [ScriptTaskState::Changed, '', false];
        yield 'failed' => [ScriptTaskState::Failed, '', false];
        yield 'missing' => [ScriptTaskState::Missing, 'The file is gone from the tasks folder.', true];
    }

    /** A New row says what it waits for and does not fade, and a Missing row says where its file is. */
    #[DataProvider('notes')]
    public function testEachStatesNoteAndWhetherItsRowFades(ScriptTaskState $state, string $note, bool $quiet): void
    {
        $row = self::row($state, probeError: $state === ScriptTaskState::Failed ? 'The file declares a function.' : null);

        $view = ScriptTaskRowPresenter::rows([$row], $state === ScriptTaskState::Missing ? [] : ['FindSampleFiles.php' => 'bb'])[0];

        self::assertSame($note, $view['note']);
        self::assertSame($quiet, $view['quiet']);
    }

    /** A row being checked has nothing to say yet, and fades unless it runs. */
    public function testARowBeingCheckedHasNoNote(): void
    {
        [$new] = ScriptTaskRowPresenter::rows([self::row(ScriptTaskState::New)], ['FindSampleFiles.php' => 'cc']);
        [$on] = ScriptTaskRowPresenter::rows([self::row(ScriptTaskState::On)], ['FindSampleFiles.php' => 'cc']);
        [$unseen] = ScriptTaskRowPresenter::rows([], ['FindSampleFiles.php' => 'cc']);

        self::assertSame(['', true], [$new['note'], $new['quiet']]);
        self::assertSame(['', false], [$on['note'], $on['quiet']]);
        self::assertSame(['', true], [$unseen['note'], $unseen['quiet']]);
    }

    /** Switching on asks only for a version the user has not switched on before. */
    public function testOnlyAVersionNeverSwitchedOnNeedsConfirming(): void
    {
        $off = self::row(ScriptTaskState::Off, approvedSha256: 'bb');
        $new = self::row(ScriptTaskState::New);

        [$offView] = ScriptTaskRowPresenter::rows([$off], ['FindSampleFiles.php' => 'bb']);
        [$newView] = ScriptTaskRowPresenter::rows([$new], ['FindSampleFiles.php' => 'bb']);

        self::assertFalse($offView['needsConfirm']);
        self::assertTrue($newView['needsConfirm']);
        self::assertSame('bb', $newView['sha256']);
    }

    public function testAFileWithNoAnswerForItsFingerprintIsBeingChecked(): void
    {
        $views = ScriptTaskRowPresenter::rows([self::row(ScriptTaskState::Off, approvedSha256: 'bb')], ['FindSampleFiles.php' => 'cc', 'Another.php' => 'dd']);

        self::assertSame(['Another.php', 'FindSampleFiles.php'], array_column($views, 'fileName'));
        self::assertTrue($views[0]['checking']);
        self::assertFalse($views[0]['canSwitch']);
        self::assertTrue($views[1]['checking']);
        self::assertFalse($views[1]['canSwitch']);
    }

    /** A file the app cannot read shows the check's reason, and is not left reading Checking. */
    public function testAFileTheAppCannotReadShowsWhy(): void
    {
        $reason = 'Could not read FindSampleFiles.php in /data/tasks. Give the account Tabularr runs as permission to read it.';
        $row = self::row(ScriptTaskState::Failed, probeError: $reason, unreadable: true);

        $view = ScriptTaskRowPresenter::rows([$row], ['FindSampleFiles.php' => null])[0];

        self::assertFalse($view['checking']);
        self::assertSame('Failed', $view['state']);
        self::assertSame($reason, $view['error']);
    }

    /** A file that could be read when it was checked and cannot be now needs another check. */
    public function testAnAnsweredFileThatTheAppCannotReadNowIsBeingChecked(): void
    {
        $view = ScriptTaskRowPresenter::rows([self::row(ScriptTaskState::New)], ['FindSampleFiles.php' => null])[0];

        self::assertTrue($view['checking']);
    }

    /** A Changed row says what changed: the fingerprint, and each `#[Task]` argument that differs. */
    public function testAChangedRowListsWhatChanged(): void
    {
        $row = self::row(ScriptTaskState::Changed, approvedSha256: 'aaaaaaaaaaaaaaaa', probeLabel: 'Find Short Samples');

        $view = ScriptTaskRowPresenter::rows([$row], ['FindSampleFiles.php' => 'bb'])[0];

        self::assertSame(['Fingerprint aaaaaaaaaaaa when switched on, now bb.'], $view['changes']);
        self::assertSame('label', $view['changedArguments']);
        self::assertSame('Find Sample Files', $view['label']);
    }

    /** A Missing row whose file is back is being checked, which gives it back its state, so it cannot be removed. */
    public function testAMissingFileThatReturnedIsBeingChecked(): void
    {
        $view = ScriptTaskRowPresenter::rows([self::row(ScriptTaskState::Missing)], ['FindSampleFiles.php' => 'bb'])[0];

        self::assertTrue($view['checking']);
        self::assertFalse($view['canSwitch']);
        self::assertFalse($view['removable']);
    }

    private static function row(
        ScriptTaskState $state,
        ?string $approvedSha256 = null,
        ?string $probeError = null,
        string $probeLabel = 'Find Sample Files',
        bool $unreadable = false,
    ): ScriptTask {
        $declaration = static fn(string $label): array => ['class' => 'Tabularr\\ScriptTasks\\FindSampleFiles', 'task' => ['key' => '5d117bce', 'label' => $label, 'description' => '']];
        $approved = $approvedSha256 === null ? null : $declaration('Find Sample Files');

        return new ScriptTask(
            id: 1,
            fileName: 'FindSampleFiles.php',
            taskKey: '5d117bce',
            state: $state,
            approvedSha256: $approvedSha256,
            approvedDefinition: $approved,
            approvedAt: $approved === null ? null : '2026-11-03 10:00:00',
            probeSha256: $unreadable ? null : 'bb',
            probeDefinition: $probeError === null ? $declaration($probeLabel) : null,
            probeError: $probeError,
            probedAt: '2026-11-03 10:00:00',
            stateBeforeMissing: null,
            stateChangedAt: '2026-11-03 10:00:00',
            createdAt: '2026-11-03 10:00:00',
        );
    }
}
