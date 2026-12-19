<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Triggers;

use App\Auth\ApiTokenRepository;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Tasks\Execution\TaskPresetRepository;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\System\BackUpDatabaseSystemTask;
use App\Tasks\Triggers\Trigger;
use App\Tasks\Triggers\TriggerOutcome;
use App\Tasks\Triggers\TriggerReceiptRepository;
use App\Tasks\Triggers\TriggerRefusalCause;
use App\Tasks\Triggers\TriggerRepository;
use App\Tasks\Triggers\TriggerUid;
use App\Tasks\User\Convert\EditTracks;
use App\Tasks\User\Manage\AddReleaseGroupTags;
use App\Tasks\User\Manage\MoveFiles;
use App\Tasks\User\Subtitles\CleanSubtitleFiles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Connections\WebhookReadersFactory;
use Tests\Support\Tasks\TaskKeys;

/**
 * Triggers stored on the real schema, with every refusal a save can meet, and the preset
 * delete that a trigger blocks.
 */
final class TriggerRepositoryTest extends TestCase
{
    use \Tests\Support\AssertsResults;

    private SqliteConnection $db;
    private TriggerRepository $triggers;
    private TriggerReceiptRepository $receipts;
    private TaskPresetRepository $presets;
    private ApiTokenRepository $tokens;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $this->db->exec('PRAGMA foreign_keys = ON');
        $this->db->exec("ATTACH DATABASE ':memory:' AS runtime");
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);
        $mainDatabase->method('getDatabasePath')->willReturn(':memory:');
        $logger = self::createStub(LoggerInterface::class);
        $runners = new SqliteRunnerFactory();
        (new CurrentSchema($mainDatabase, new SchemaDdlOperations($mainDatabase, $logger)))->create();
        (new RuntimeSchema())->ensure($this->db);
        $this->db->exec('DELETE FROM task_presets');

        $resultHandler = new ResultHandler($logger);
        $registry = new TaskRegistry();
        $this->presets = new TaskPresetRepository($mainDatabase, $runners, $logger, $resultHandler, $registry);
        $this->tokens = new ApiTokenRepository($mainDatabase, $logger, $runners);
        $this->receipts = new TriggerReceiptRepository($mainDatabase, $runners, $logger);
        $this->triggers = new TriggerRepository(
            $mainDatabase,
            $runners,
            $logger,
            $resultHandler,
            $registry,
            $this->presets,
            $this->tokens,
            WebhookReadersFactory::create(),
            $this->receipts,
        );
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /**
     * A preset whose only rule is a track's position is refused when a trigger is saved turned
     * on, edited, or turned on, and a trigger a settings import stores turned off keeps it.
     */
    public function testATriggerOfAPresetThatRemovesByPositionAloneIsRefused(): void
    {
        $task = TaskKeys::of(\App\Tasks\User\Audio\RemoveAudioTracks::class);
        $sentence = NameMark::fromStars('*Remove Audio Tracks* cannot be started by a trigger with *Audio Positions to Remove* as its only rule, because another app calls a trigger again for the same video, and each call removes the audio track that moved into that position.');
        $preset = self::assertSucceeded($this->presets->createPreset('Second track', $task, '', ['track_positions' => ['2']]));

        $refused = $this->triggers->create('On import', 'sonarr', $task, [$preset], null, true);
        self::assertTrue($refused->isInvalidArgumentFailure());
        self::assertSame($sentence, $refused->getMessage());

        $id = self::assertSucceeded($this->triggers->create('On import', 'sonarr', $task, [$preset], null, false));
        self::assertSame($sentence, $this->triggers->setEnabled($id, true)->getMessage());
        self::assertFalse(self::assertSucceeded($this->triggers->getById($id))->isEnabled);
        self::assertSame($sentence, $this->triggers->update($id, 'On import', 'sonarr', $task, [$preset], null)->getMessage());

        self::assertSucceeded($this->presets->updatePreset($preset, ['preset_name' => 'Second track', 'task_key' => $task, 'options' => ['track_positions' => ['2'], 'languages_to_remove' => ['fr']]]));
        self::assertSucceeded($this->triggers->setEnabled($id, true));
        self::assertSucceeded($this->triggers->update($id, 'On import', 'sonarr', $task, [$preset], null));
    }

    /** @param list<string> $scopes */
    private function token(array $scopes = ['triggers:fire'], string $value = 'tbr_trigger'): int
    {
        return self::assertSucceeded($this->tokens->create('Sonarr', $value, $scopes, [], null));
    }

    private function preset(string $name, string $taskKey): int
    {
        return self::assertSucceeded($this->presets->createPreset($name, $taskKey));
    }

    public function testTheSourcesAreTheWebhookReadersThenBazarrAndAScript(): void
    {
        self::assertSame(['radarr', 'sonarr', 'lidarr', 'bazarr', 'script'], $this->triggers->sources());
    }

    public function testACreatedTriggerReadsBackWithItsOrderedPresets(): void
    {
        $editTracks = TaskKeys::of(EditTracks::class);
        $first = $this->preset('Audio first', $editTracks);
        $second = $this->preset('Subtitles second', $editTracks);
        $token = $this->token();

        $id = self::assertSucceeded($this->triggers->create('Sonarr imports', 'sonarr', $editTracks, [$second, $first], $token, true));
        $trigger = self::assertSucceeded($this->triggers->getById($id));

        self::assertSame('Sonarr imports', $trigger->name);
        self::assertSame('sonarr', $trigger->source);
        self::assertSame($editTracks, $trigger->taskKey);
        self::assertSame([$second, $first], $trigger->presetIds);
        self::assertSame($token, $trigger->tokenId);
        self::assertTrue($trigger->isEnabled);
        self::assertSame('POST', $trigger->httpMethod());
        self::assertSame([$id], array_map(static fn(Trigger $t): int => $t->id, self::assertSucceeded($this->triggers->listAll())));
    }

    /** Another token, another source, and the switch end a run of refused calls, and a rename does not. */
    public function testAnEditThatChangesWhoMayCallEndsTheRunOfRefusals(): void
    {
        $task = TaskKeys::of(CleanSubtitleFiles::class);
        $token = $this->token();
        $id = self::assertSucceeded($this->triggers->create('Sonarr imports', 'sonarr', $task, [], $token, true));
        $edits = [
            'a rename' => [fn() => $this->triggers->update($id, 'Renamed', 'sonarr', $task, [], $token), 1],
            'another source' => [fn() => $this->triggers->update($id, 'Renamed', 'radarr', $task, [], $token), 0],
            'another token' => [fn() => $this->triggers->update($id, 'Renamed', 'radarr', $task, [], null), 0],
            'a switch off in an edit' => [fn() => $this->triggers->update($id, 'Renamed', 'radarr', $task, [], null, true), 0],
            'the switch' => [fn() => $this->triggers->setEnabled($id, true), 0],
        ];
        foreach ($edits as $edit => [$apply, $counted]) {
            self::assertSucceeded($this->receipts->countRefusal($id, TriggerRefusalCause::OtherToken));
            self::assertSucceeded($apply());
            self::assertSame($counted, $this->db->querySingle('SELECT counted FROM runtime.trigger_refusals WHERE trigger_id = ' . $id), $edit);
        }
    }

    /**
     * A settings import keeps the number another app's webhook URL holds. A number another
     * trigger holds is refused and stores nothing, and the next free number follows the
     * highest one stored.
     */
    public function testACreateWithAGivenUidKeepsItAndATakenUidIsRefused(): void
    {
        $task = TaskKeys::of(CleanSubtitleFiles::class);
        $uid = '0123456789abcdef0123456789abcdef';

        $kept = self::assertSucceeded($this->triggers->create('Bazarr cleans', 'bazarr', $task, [$this->preset('Anime', $task)], null, false, $uid));
        $taken = $this->triggers->create('Radarr cleans', 'radarr', $task, [], null, false, $uid);
        $fresh = self::assertSucceeded($this->triggers->create('Radarr cleans', 'radarr', $task, [], null, false, 'not a uid'));

        self::assertSame([$kept, 1], [self::assertSucceeded($this->triggers->getByUid($uid))->id, count(self::assertSucceeded($this->triggers->getById($kept))->presetIds)]);
        self::assertTrue($taken->isInvalidArgumentFailure());
        self::assertSame('Another trigger already has the uid ' . $uid . '.', $taken->getMessage());
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', self::assertSucceeded($this->triggers->getById($fresh))->uid);
        self::assertNotSame($uid, self::assertSucceeded($this->triggers->getById($fresh))->uid);
        self::assertTrue($this->triggers->getByUid(str_repeat('f', 32))->isFileNotFoundFailure());
    }

    /** A trigger names the path an app may still call until Copy URL says the new one is copied. */
    public function testARetiredHookPathFindsItsTriggerUntilItIsForgotten(): void
    {
        $id = self::assertSucceeded($this->triggers->create('Sonarr imports', 'sonarr', TaskKeys::of(CleanSubtitleFiles::class), [], null, false));
        self::assertSucceeded($this->triggers->retireHookPath($id, '/hooks/triggers/12'));

        self::assertSame($id, self::assertSucceeded($this->triggers->getByRetiredHookPath('/hooks/triggers/12'))->id);
        self::assertSame('/hooks/triggers/12', self::assertSucceeded($this->triggers->getById($id))->retiredHookPath);
        self::assertSucceeded($this->triggers->forgetRetiredHookPath($id));
        self::assertTrue($this->triggers->getByRetiredHookPath('/hooks/triggers/12')->isFileNotFoundFailure());
        self::assertNull(self::assertSucceeded($this->triggers->getById($id))->retiredHookPath);
    }

    public function testAMissingTriggerIsAFileNotFoundFailure(): void
    {
        self::assertTrue($this->triggers->getById(404)->isFileNotFoundFailure());
    }

    public function testATakenNameIsRefusedIgnoringCase(): void
    {
        $task = TaskKeys::of(CleanSubtitleFiles::class);
        $first = self::assertSucceeded($this->triggers->create('Sonarr imports', 'sonarr', $task, [], null, false));
        $second = self::assertSucceeded($this->triggers->create('Radarr imports', 'radarr', $task, [], null, false));

        $created = $this->triggers->create('SONARR IMPORTS', 'radarr', $task, [], null, false);
        $renamed = $this->triggers->update($second, 'sonarr imports', 'radarr', $task, [], null);

        self::assertTrue($created->isInvalidArgumentFailure());
        self::assertSame('A trigger named "SONARR IMPORTS" already exists.', $created->getMessage());
        // The wizard shows the refusal, and a warning line would add an Events row.
        self::assertSame(LogLevel::Notice, $created->getLogLevel());
        self::assertTrue($renamed->isInvalidArgumentFailure());
        self::assertTrue($this->triggers->update($first, 'Sonarr Imports', 'sonarr', $task, [], null)->isSuccess(), 'a trigger keeps its own name in another case');
        self::assertSame($first, self::assertSucceeded($this->triggers->findIdByName('sonarr imports')));
        self::assertSame(0, self::assertSucceeded($this->triggers->findIdByName('Lidarr imports')));
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function refusedFields(): iterable
    {
        yield 'no name' => ['', 'sonarr', 'A trigger name is required.'];
        yield 'an unknown source' => ['Imports', 'plex', 'Unknown trigger source "plex". Supported: radarr, sonarr, lidarr, bazarr, script.'];
    }

    #[DataProvider('refusedFields')]
    public function testAFieldThatCannotFireIsRefused(string $name, string $source, string $message): void
    {
        $refused = $this->triggers->create($name, $source, TaskKeys::of(AddReleaseGroupTags::class), [], null, true);

        self::assertTrue($refused->isInvalidArgumentFailure());
        self::assertSame($message, $refused->getMessage());
        self::assertSame([], self::assertSucceeded($this->triggers->listAll()));
    }

    public function testAnUnknownTaskIsRefused(): void
    {
        $refused = $this->triggers->create('Imports', 'sonarr', 'ffffffff', [], null, true);

        self::assertTrue($refused->isInvalidArgumentFailure());
        self::assertSame('The task ffffffff does not exist.', $refused->getMessage());
    }

    /**
     * Move Files refuses every launch without its plan, and a database backup has nothing to
     * do with a path, so a trigger saved with either would only ever fail.
     *
     * @param class-string $class
     */
    #[DataProvider('tasksATriggerCannotStartProvider')]
    public function testATaskRunTaskDoesNotOfferIsRefused(string $class, string $label): void
    {
        $refused = $this->triggers->create('Imports', 'sonarr', TaskKeys::of($class), [], null, true);

        self::assertTrue($refused->isInvalidArgumentFailure());
        self::assertSame($label . ' cannot be started by a trigger.', $refused->getMessage());
        self::assertSame([], self::assertSucceeded($this->triggers->listAll()));
    }

    /** @return array<string, array{class-string, string}> */
    public static function tasksATriggerCannotStartProvider(): array
    {
        return [
            'a plan-driven file operation' => [MoveFiles::class, 'Move Files'],
            'unattended upkeep'            => [BackUpDatabaseSystemTask::class, 'Back Up Database'],
        ];
    }

    /**
     * A trigger of a task that needs a person's judgment of each file is refused when it would
     * be on, and kept turned off, as a settings import brings one in. An edit keeps it off, and
     * turning it on is refused with the sentence its row shows.
     */
    public function testATriggerOfATaskATriggerCannotStartIsKeptOnlyTurnedOff(): void
    {
        $retime = 'e4fe9391';

        $refused = $this->triggers->create('Retimes', 'sonarr', $retime, [], null, true);
        self::assertTrue($refused->isInvalidArgumentFailure());
        self::assertSame('A trigger cannot start Retime Subtitle Files, because it changes each file by a judgment a person makes about that file, such as how far to move its subtitles or where to split it.', $refused->getMessage());

        $id = self::assertSucceeded($this->triggers->create('Retimes', 'sonarr', $retime, [], null, false));
        $turnedOn = $this->triggers->setEnabled($id, true);
        self::assertTrue($turnedOn->isInvalidArgumentFailure());
        self::assertSame('A trigger cannot start Retime Subtitle Files, because it changes each file by a judgment a person makes about that file, such as how far to move its subtitles or where to split it. The trigger stays off, and you can change its task or delete it.', $turnedOn->getMessage());
        self::assertFalse(self::assertSucceeded($this->triggers->getById($id))->isEnabled);
    }

    public function testAnEditOfAnOldTriggerOfATaskATriggerCannotStartTurnsItOff(): void
    {
        $this->db->exec("INSERT INTO triggers (uid, name, source, task_key, is_enabled, created_at, updated_at) VALUES ('" . TriggerUid::generate() . "', 'Retimes', 'sonarr', 'e4fe9391', 1, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
        $id = self::assertSucceeded($this->triggers->findIdByName('Retimes'));

        self::assertSucceeded($this->triggers->update($id, 'Retimes', 'sonarr', 'e4fe9391', [], null));

        self::assertFalse(self::assertSucceeded($this->triggers->getById($id))->isEnabled);
        self::assertTrue($this->triggers->setEnabled($id, false)->isSuccess(), 'Turning it off stays allowed.');
    }

    /**
     * Such a trigger shows as off on the Triggers page and in the API while its stored switch
     * is still on, so an edit that gives it a task a trigger may start leaves it off, and the
     * person turns it on, rather than the edit turning on a trigger that nobody saw as on.
     */
    public function testAnOldTriggerOfATaskATriggerCannotStartStaysOffWhenItsTaskChanges(): void
    {
        $this->db->exec("INSERT INTO triggers (uid, name, source, task_key, is_enabled, created_at, updated_at) VALUES ('" . TriggerUid::generate() . "', 'Retimes', 'sonarr', 'e4fe9391', 1, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
        $id = self::assertSucceeded($this->triggers->findIdByName('Retimes'));

        self::assertSucceeded($this->triggers->update($id, 'Retimes', 'sonarr', '48523bc2', [], null));

        self::assertFalse(self::assertSucceeded($this->triggers->getById($id))->isEnabled);
        self::assertSucceeded($this->triggers->setEnabled($id, true));
        self::assertTrue(self::assertSucceeded($this->triggers->getById($id))->isEnabled);
    }

    public function testRemuxAndTheRereadsStayOfferedToATrigger(): void
    {
        foreach (['48523bc2', '180b9ff0', '3dd385ff'] as $task) {
            self::assertTrue($this->triggers->create('Imports ' . $task, 'sonarr', $task, [], null, true)->isSuccess(), $task);
        }
    }

    public function testOnlyEditTracksTakesSeveralPresets(): void
    {
        $task = TaskKeys::of(CleanSubtitleFiles::class);
        $one = $this->preset('Clean one', $task);
        $two = $this->preset('Clean two', $task);

        $refused = $this->triggers->create('Bazarr cleans', 'bazarr', $task, [$one, $two], null, true);

        self::assertTrue($refused->isInvalidArgumentFailure());
        self::assertStringEndsWith('takes at most one preset.', $refused->getMessage());
        self::assertTrue($this->triggers->create('Bazarr cleans', 'bazarr', $task, [$one], null, true)->isSuccess());
    }

    public function testAPresetOfAnotherTaskIsRefused(): void
    {
        $other = $this->preset('Tagging', TaskKeys::of(AddReleaseGroupTags::class));

        $refused = $this->triggers->create('Bazarr cleans', 'bazarr', TaskKeys::of(CleanSubtitleFiles::class), [$other], null, true);

        self::assertTrue($refused->isInvalidArgumentFailure());
        self::assertSame('The preset "Tagging" belongs to another task.', $refused->getMessage());
    }

    public function testATokenMustBeUsableAndHoldTheFireScope(): void
    {
        $task = TaskKeys::of(CleanSubtitleFiles::class);
        $launchOnly = $this->token(['tasks:run'], 'tbr_launch');
        $revoked = $this->token(['triggers:fire'], 'tbr_revoked');
        self::assertSucceeded($this->tokens->revoke($revoked));

        self::assertSame('API token "Sonarr" lacks the triggers:fire scope.', $this->triggers->create('A', 'sonarr', $task, [], $launchOnly, true)->getMessage());
        self::assertSame('API token "Sonarr" is revoked or expired.', $this->triggers->create('B', 'sonarr', $task, [], $revoked, true)->getMessage());
        self::assertSame('API token 999 does not exist.', $this->triggers->create('C', 'sonarr', $task, [], 999, true)->getMessage());
    }

    public function testAnUpdateKeepsTheIdAndReplacesThePresets(): void
    {
        $task = TaskKeys::of(CleanSubtitleFiles::class);
        $before = $this->preset('Clean before', $task);
        $after = $this->preset('Clean after', $task);
        $id = self::assertSucceeded($this->triggers->create('Bazarr cleans', 'bazarr', $task, [$before], null, true));

        self::assertSucceeded($this->triggers->update($id, 'Bazarr subtitles', 'script', $task, [$after], $this->token()));
        $trigger = self::assertSucceeded($this->triggers->getById($id));

        self::assertSame('Bazarr subtitles', $trigger->name);
        self::assertSame('script', $trigger->source);
        self::assertSame([$after], $trigger->presetIds);
        self::assertTrue($trigger->isEnabled, 'an update leaves the enabled state alone');
        self::assertTrue($this->triggers->update(404, 'Gone', 'script', $task, [], null)->isFileNotFoundFailure());
    }

    /** One trigger is Setup's for a connection, and an edit of the trigger keeps that. */
    public function testAConnectionHasOneTriggerOfSetups(): void
    {
        $task = TaskKeys::of(CleanSubtitleFiles::class);
        $first = self::assertSucceeded($this->triggers->create('Sonarr: Library Scan', 'sonarr', $task, [], null, true, connectionKey: 'sonarr'));
        $second = self::assertSucceeded($this->triggers->create('Mine', 'sonarr', $task, [], null, true));
        self::assertNull($this->triggerOf('radarr'));
        self::assertNull(self::assertSucceeded($this->triggers->getById($second))->connectionKey);

        self::assertSucceeded($this->triggers->update($first, 'Renamed', 'sonarr', $task, [], null));
        self::assertSame($first, $this->triggerOf('sonarr'));

        self::assertSucceeded($this->triggers->setConnectionKey($second, 'sonarr'));
        self::assertSame($second, $this->triggerOf('sonarr'));
        self::assertNull(self::assertSucceeded($this->triggers->getById($first))->connectionKey);

        self::assertSucceeded($this->triggers->setConnectionKey($second, 'sonarr_two'));
        self::assertNull($this->triggerOf('sonarr'));
    }

    /** The id of the trigger Setup keeps for a connection, or null. */
    private function triggerOf(string $connectionKey): ?int
    {
        $found = $this->triggers->findByConnectionKey($connectionKey);
        self::assertTrue($found->isSuccess(), $found->getMessage());
        $trigger = $found->getValue();

        return $trigger instanceof Trigger ? $trigger->id : null;
    }

    public function testEnablingAndDisablingIsStored(): void
    {
        $id = self::assertSucceeded($this->triggers->create('Imports', 'sonarr', TaskKeys::of(CleanSubtitleFiles::class), [], null, false));

        self::assertSucceeded($this->triggers->setEnabled($id, true));
        self::assertTrue(self::assertSucceeded($this->triggers->getById($id))->isEnabled);
        self::assertTrue($this->triggers->setEnabled(404, true)->isFileNotFoundFailure());
    }

    /** A trigger Tabularr turned off keeps its sentence while it stays off and loses it when a person turns it on. */
    public function testTheSentenceOfATriggerTurnedOffLastsUntilItIsTurnedOn(): void
    {
        $id = self::assertSucceeded($this->triggers->create('Imports', 'sonarr', TaskKeys::of(CleanSubtitleFiles::class), [], null, true));

        self::assertSucceeded($this->triggers->turnOffWithReason($id, 'Turned off for a reason.'));
        self::assertSucceeded($this->triggers->setEnabled($id, false));
        $off = self::assertSucceeded($this->triggers->getById($id));
        self::assertSame([false, 'Turned off for a reason.'], [$off->isEnabled, $off->offReason]);

        self::assertSucceeded($this->triggers->setEnabled($id, true));
        $on = self::assertSucceeded($this->triggers->getById($id));
        self::assertSame([true, null], [$on->isEnabled, $on->offReason]);
    }

    /**
     * The sentence says why Tabularr turned a trigger of one task off, so a trigger that a person
     * gives another task while it is off loses it, and one saved with its task unchanged keeps it.
     */
    public function testTheSentenceOfATriggerTurnedOffGoesWhenItsTaskChanges(): void
    {
        $clean = TaskKeys::of(CleanSubtitleFiles::class);
        $editTracks = TaskKeys::of(EditTracks::class);
        $id = self::assertSucceeded($this->triggers->create('Cleans', 'sonarr', $clean, [], null, true));
        self::assertSucceeded($this->triggers->turnOffWithReason($id, 'Turned off for a reason.'));

        self::assertSucceeded($this->triggers->update($id, 'Cleans renamed', 'sonarr', $clean, [], null));
        self::assertSame('Turned off for a reason.', self::assertSucceeded($this->triggers->getById($id))->offReason);

        self::assertSucceeded($this->triggers->update($id, 'Cleans renamed', 'sonarr', $editTracks, [$this->preset('Audio first', $editTracks)], null));
        $changed = self::assertSucceeded($this->triggers->getById($id));
        self::assertSame([false, null], [$changed->isEnabled, $changed->offReason]);
    }

    public function testDeletingATriggerDeletesItsPresetLinksAndReceipts(): void
    {
        $task = TaskKeys::of(CleanSubtitleFiles::class);
        $preset = $this->preset('Clean', $task);
        $id = self::assertSucceeded($this->triggers->create('Bazarr cleans', 'bazarr', $task, [$preset], null, true));
        $kept = self::assertSucceeded($this->triggers->create('Script cleans', 'script', $task, [], null, true));
        self::assertSucceeded($this->receipts->record($id, TriggerOutcome::Test, null, 0, 'Reached.'));
        self::assertSucceeded($this->receipts->record($kept, TriggerOutcome::Test, null, 0, 'Reached.'));

        self::assertSucceeded($this->triggers->delete($id));

        self::assertTrue($this->triggers->getById($id)->isFileNotFoundFailure());
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM trigger_task_presets'));
        self::assertSame([], self::assertSucceeded($this->receipts->listForTrigger($id)));
        self::assertCount(1, self::assertSucceeded($this->receipts->listForTrigger($kept)));
        self::assertTrue($this->presets->deletePreset($preset)->isSuccess(), 'the preset is free once its trigger is gone');
    }

    public function testAPresetATriggerUsesRefusesDeleteNamingEveryTrigger(): void
    {
        $task = TaskKeys::of(CleanSubtitleFiles::class);
        $preset = $this->preset('Clean', $task);
        self::assertSucceeded($this->triggers->create('Script cleans', 'script', $task, [$preset], null, true));
        self::assertSucceeded($this->triggers->create('Bazarr cleans', 'bazarr', $task, [$preset], null, true));

        $refused = $this->presets->deletePreset($preset);

        self::assertTrue($refused->isInvalidArgumentFailure());
        self::assertSame('"Clean" is used by the triggers "Bazarr cleans" and "Script cleans". Choose another preset in them first.', $refused->getMessage());
        self::assertTrue(self::assertSucceeded($this->presets->getById($preset))->id === $preset);
    }

    public function testDeletingATokenLeavesItsTriggerWaitingForAnother(): void
    {
        $token = $this->token();
        $id = self::assertSucceeded($this->triggers->create('Imports', 'sonarr', TaskKeys::of(CleanSubtitleFiles::class), [], $token, true));

        $this->db->exec('DELETE FROM api_tokens');

        self::assertNull(self::assertSucceeded($this->triggers->getById($id))->tokenId);
    }

    /** @return iterable<string, array{class-string, array<string, mixed>}> */
    public static function requiredOptions(): iterable
    {
        yield 'task validator' => [AddReleaseGroupTags::class, ['release_groups' => ['Netflix']]];
        yield 'requires one of' => [\App\Tasks\User\Audio\RemoveAudioTracks::class, ['languages_to_remove' => ['fr']]];
    }

    /** @param array<string, mixed> $options */
    #[DataProvider('requiredOptions')]
    public function testUnlaunchableOptionsRefuseCreateAndUpdateAndCanBeRepaired(string $class, array $options): void
    {
        $task = TaskKeys::of($class);
        $definition = (new TaskRegistry())->get($task);
        self::assertNotNull($definition);
        $reason = \App\Tasks\Execution\TaskOptionRequirements::refusal($definition, []);
        self::assertNotNull($reason);
        $refused = $this->triggers->create('Required', 'sonarr', $task, [], null, true);
        self::assertTrue($refused->isInvalidArgumentFailure());
        self::assertSame($reason, $refused->getMessage());
        self::assertSame(LogLevel::Notice, $refused->getLogLevel());
        $preset = self::assertSucceeded($this->presets->createPreset('Required options', $task, '', $options));
        $id = self::assertSucceeded($this->triggers->create('Required', 'sonarr', $task, [$preset], null, true));
        self::assertSucceeded($this->presets->updatePreset($preset, ['preset_name' => 'Required options', 'task_key' => $task, 'options' => []]));
        self::assertSame([$preset], self::assertSucceeded($this->triggers->getById($id))->presetIds);
        self::assertCount(1, self::assertSucceeded($this->triggers->listAll()));
        $refusedUpdate = $this->triggers->update($id, 'Required', 'sonarr', $task, [$preset], null);
        self::assertTrue($refusedUpdate->isInvalidArgumentFailure());
        self::assertSame($reason, $refusedUpdate->getMessage());
        self::assertSucceeded($this->presets->updatePreset($preset, ['preset_name' => 'Required options', 'task_key' => $task, 'options' => $options]));
        self::assertSucceeded($this->triggers->update($id, 'Repaired', 'sonarr', $task, [$preset], null));
        self::assertSame('Repaired', self::assertSucceeded($this->triggers->getById($id))->name);
    }

    /** @param array<string, mixed> $options */
    #[DataProvider('requiredOptions')]
    public function testAnEmptyPresetCannotBeSaved(string $class, array $options): void
    {
        $task = TaskKeys::of($class);
        $preset = self::assertSucceeded($this->presets->createPreset('Empty options', $task));
        $refused = $this->triggers->create('Required', 'sonarr', $task, [$preset], null, true);
        self::assertTrue($refused->isInvalidArgumentFailure());
        self::assertSame([], self::assertSucceeded($this->triggers->listAll()));
        self::assertSucceeded($this->presets->updatePreset($preset, ['preset_name' => 'Empty options', 'task_key' => $task, 'options' => $options]));
        self::assertSucceeded($this->triggers->create('Required', 'sonarr', $task, [$preset], null, true));
    }

}
