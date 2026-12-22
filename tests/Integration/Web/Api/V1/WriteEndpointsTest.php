<?php

declare(strict_types=1);

namespace Tests\Integration\Web\Api\V1;

use App\Auth\ApiToken;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Library\Restore\FileRestoreService;
use App\Realtime\Mercure\MercurePublisher;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\System\FileRestoreSystemTask;
use App\Tasks\User\Manage\AddReleaseGroupTags;
use App\Tasks\User\Manage\MoveToTrash;
use App\Web\Api\ApiAuthGuard;
use App\Web\Api\ApiAuthResult;
use App\Web\Api\V1\Controllers\ConnectionController;
use App\Web\Api\V1\Controllers\EventController;
use App\Web\Api\V1\Controllers\FileController;
use App\Web\Api\V1\Controllers\FilterPresetController;
use App\Web\Api\V1\Controllers\JobOutputController;
use App\Web\Api\V1\Controllers\JobsController;
use App\Web\Api\V1\Controllers\LibraryController;
use App\Web\Api\V1\Controllers\SpecController;
use App\Web\Api\V1\Controllers\SystemController;
use App\Web\Api\V1\Controllers\TagController;
use App\Web\Api\V1\Controllers\TaskPresetsController;
use App\Web\Api\V1\Controllers\TasksController;
use App\Web\Api\V1\Controllers\TitleController;
use App\Web\Api\V1\Controllers\TriggersController;
use App\Web\Api\V1\Controllers\VolumeController;
use App\Web\Api\V1\V1LibraryRoutes;
use App\Web\Api\V1\V1Routes;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Routing\Router;
use SQLite3;
use Tests\Support\Tasks\StoredRuns;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Web\ControllerDatabaseTest;
use Tests\Support\Web\OpenApiResponseValidator;

/**
 * The writes of `/api/v1` reach the services the UI calls, through the real routes against
 * a migrated database, and every answer, refusals included, matches its operation's schema
 * in `api/openapi.yaml`. The task engine is the one stub, so a launch is recorded rather
 * than run.
 */
final class WriteEndpointsTest extends ControllerDatabaseTest
{
    private ?Router $router = null;

    /** @var list<array<mixed>> */
    private array $launches = [];

    /** @var Result<mixed>|null */
    private ?Result $nextLaunch = null;

    protected function setUp(): void
    {
        parent::setUp();
        $now = '2026-09-01 00:00:00';
        $this->insert('jobs', ['id' => 40, 'task_key' => TaskKeys::scan('scan'), 'status' => 'queued']);
        $this->insert('tag_groups', ['id' => 1, 'name' => 'People', 'name_normalized' => 'people', 'created_at' => $now, 'updated_at' => $now]);
        $this->insert('tags', ['id' => 1, 'tag_key' => 'drama', 'label' => 'Drama', 'label_normalized' => 'drama', 'created_at' => $now, 'updated_at' => $now]);
        $this->insert('tags', ['id' => 2, 'tag_key' => 'later', 'label' => 'Later', 'label_normalized' => 'later', 'created_at' => $now, 'updated_at' => $now]);
        $this->insert('media_title_tags', ['media_title_id' => 1, 'tag_id' => 1, 'source_kind' => 'person', 'source_key' => '', 'changed_at' => $now]);

        $handler = self::createStub(TaskHandler::class);
        $handler->method('launch')->willReturnCallback(function (array $input): Result {
            $this->launches[] = $input;

            return $this->nextLaunch ?? Result::successWithArray(['job_id' => 40]);
        });
        $this->replaceService(TaskHandler::class, $handler);
        $mercure = self::createStub(MercurePublisher::class);
        $mercure->method('publishEvent')->willReturn(Result::success());
        $this->replaceService(MercurePublisher::class, $mercure);
    }

    /**
     * A file name may hold U+2061 and U+2062, the characters a name's mark is made of, and the API
     * answers its path and name as stored, so a caller that sends the path back names the same
     * file, while the sentences Tabularr wrote, such as a job's error message, read as plain words.
     */
    public function testAPathThatHoldsTheMarkCharactersIsReadAndSentBackAsItIs(): void
    {
        $name = "a\u{2061}b\u{2062}.mkv";
        $odd = $this->libraryPath . '/Example/' . $name;
        file_put_contents($odd, 'fixture');
        $this->seedFile(7, 1, $odd);
        $sentence = NameMark::fromStars('Stopped, because *Settings → Media Tools* names no tool.');
        StoredRuns::giveTargets($this->db, 40, (string) json_encode([$odd], JSON_UNESCAPED_UNICODE));
        $this->db->exec("UPDATE jobs SET error_message = '" . SQLite3::escapeString($sentence) . "' WHERE id = 40");

        $read = $this->call('GET', '/api/v1/files/7');
        self::assertSame([$odd, $name], [$this->responseValue($read, 'data.path'), $this->responseValue($read, 'data.name')]);
        $path = $this->responseValue($read, 'data.path');
        self::assertIsString($path);
        self::assertSame(7, $this->responseValue($this->call('GET', '/api/v1/files/lookup', null, null, ['path' => $path]), 'data.id'));

        $launched = $this->call('POST', '/api/v1/jobs', ['taskKey' => TaskKeys::of(AddReleaseGroupTags::class), 'targetPaths' => [$path], 'options' => ['release_groups' => ['GRP']]]);
        self::assertSame([$odd], $this->launchOf($launched)['target_paths'] ?? null);
        self::assertSame([$odd], $this->responseValue($launched, 'data.targetPaths'));
        self::assertSame('Stopped, because Settings → Media Tools names no tool.', $this->responseValue($launched, 'data.errorMessage'));
    }

    public function testALibraryScanQueuesOneJobOverTheLibrarysFolders(): void
    {
        $response = $this->call('POST', '/api/v1/libraries/small/scan', ['mode' => 'scan_and_update']);

        self::assertSame([202, '/api/v1/jobs/40', 40], [$response->getStatusCode(), $response->getHeaders()['Location'] ?? null, $this->responseValue($response, 'data.id')]);
        self::assertSame([
            'task_key' => TaskKeys::scan('scan-and-update'), 'target_paths' => [$this->libraryPath],
            'trigger_source' => 'external', 'scan_gates' => 'scan-and-update',
        ], $this->launches[0]);
        self::assertSame('scan', $this->launchOf($this->call('POST', '/api/v1/libraries/small/scan'))['scan_gates']);

        self::assertSame(404, $this->call('POST', '/api/v1/libraries/9/scan')->getStatusCode());
        $typo = $this->call('POST', '/api/v1/libraries/small/scan', ['mode' => 'deep']);
        self::assertSame(['validation_failed', '/mode'], [$this->responseValue($typo, 'code'), $this->responseValue($typo, 'errors.0.field')]);
    }

    public function testATitleRescanScansItsFolderAndASkippedLaunchIsAConflict(): void
    {
        $response = $this->call('POST', '/api/v1/titles/1/rescan');

        self::assertSame(202, $response->getStatusCode());
        self::assertSame([[$this->libraryPath . '/Example'], 'scan-and-update'], [$this->launches[0]['target_paths'], $this->launches[0]['scan_gates']]);

        $this->nextLaunch = Result::noOp('A scan already holds these paths.');
        self::assertSame('conflict', $this->responseValue($this->call('POST', '/api/v1/titles/1/rescan', ['mode' => 'scan']), 'code'));
        $this->nextLaunch = Result::invalidArgumentFailure('Library Scan cannot run: the library is read only.');
        self::assertSame('task_launch_failed', $this->responseValue($this->call('POST', '/api/v1/titles/1/rescan'), 'code'));
        self::assertSame(404, $this->call('POST', '/api/v1/titles/99/rescan')->getStatusCode());
    }

    public function testATitleWithNoFolderIsNotRescannedOverEveryLibrary(): void
    {
        $this->seedTitle(5, 'No Folder', '', ['kind' => 'movie']);

        self::assertSame('conflict', $this->responseValue($this->call('POST', '/api/v1/titles/5/rescan'), 'code'));
        self::assertSame([], $this->launches);
    }

    public function testTrashQueuesMoveToTrashForTheLiveVersionOnly(): void
    {
        $response = $this->call('POST', '/api/v1/files/1/trash', ['askConnectionsToRescan' => true]);

        self::assertSame(202, $response->getStatusCode());
        self::assertSame([TaskKeys::of(MoveToTrash::class), [1], 'external', [
            'ask_connections_to_rescan' => true, 'unmonitor_in_media_manager' => false, 'dry_run' => false,
        ]], [$this->launches[0]['task_key'], $this->launches[0]['media_file_ids'], $this->launches[0]['trigger_source'], $this->launches[0]['options']]);

        $ended = $this->call('POST', '/api/v1/files/2/trash');
        self::assertSame('conflict', $this->responseValue($ended, 'code'));
        self::assertCount(1, $this->launches);
        $typo = $this->call('POST', '/api/v1/files/1/trash', ['askConnectionToRescan' => true]);
        self::assertSame(['/askConnectionToRescan', 'unknown_field'], [$this->responseValue($typo, 'errors.0.field'), $this->responseValue($typo, 'errors.0.code')]);
    }

    public function testRestoreQueuesRestoreFileForAnEndedVersionOnly(): void
    {
        $restore = $this->createMock(FileRestoreService::class);
        $restore->expects(self::never())->method('restore');
        $this->replaceService(FileRestoreService::class, $restore);

        $response = $this->call('POST', '/api/v1/files/2/restore');

        self::assertSame([202, '/api/v1/jobs/40', 40], [$response->getStatusCode(), $response->getHeaders()['Location'] ?? null, $this->responseValue($response, 'data.id')]);
        self::assertSame([
            'task_key' => TaskKeys::of(FileRestoreSystemTask::class), 'media_file_id' => 2,
            'options' => ['restore_media_file_id' => 2], 'target_paths' => [$this->libraryPath . '/Example/old.mkv'],
            'trigger_source' => 'external',
        ], $this->launches[0]);

        self::assertSame('conflict', $this->responseValue($this->call('POST', '/api/v1/files/1/restore'), 'code'));
        self::assertSame(404, $this->call('POST', '/api/v1/files/99/restore')->getStatusCode());
        $this->nextLaunch = Result::invalidArgumentFailure('Restore File Version cannot run: the library is read only.');
        self::assertSame('task_launch_failed', $this->responseValue($this->call('POST', '/api/v1/files/2/restore'), 'code'));
        self::assertCount(2, $this->launches);
    }

    public function testATagIsCreatedEditedAndDeleted(): void
    {
        $created = $this->call('POST', '/api/v1/tags', ['name' => 'Watch Soon', 'color' => 'style-cyan', 'group' => 'People']);
        self::assertSame(201, $created->getStatusCode());
        $id = $this->responseValue($created, 'data.key');
        self::assertIsString($id);
        self::assertSame(['/api/v1/tags/' . $id, 'style-cyan', 'People'], [$created->getHeaders()['Location'] ?? null, $this->responseValue($created, 'data.color'), $this->responseValue($created, 'data.group')]);
        self::assertSame(['/group', 'unknown_value'], [$this->responseValue($this->call('POST', '/api/v1/tags', ['name' => 'Lost', 'group' => 'Nobody']), 'errors.0.field'), $this->responseValue($this->call('POST', '/api/v1/tags', ['name' => 'Lost', 'group' => 'Nobody']), 'errors.0.code')]);

        $edited = $this->call('PATCH', '/api/v1/tags/' . $id, ['description' => 'Next up', 'color' => null, 'group' => null, 'archived' => true], 'application/merge-patch+json');
        self::assertSame(['Watch Soon', 'Next up', null, null, true], [
            $this->responseValue($edited, 'data.name'), $this->responseValue($edited, 'data.description'),
            $this->responseValue($edited, 'data.color'), $this->responseValue($edited, 'data.group'), $this->responseValue($edited, 'data.archived'),
        ]);

        self::assertSame('validation_failed', $this->responseValue($this->call('POST', '/api/v1/tags', ['name' => 'drama']), 'code'));
        self::assertSame('bad_request', $this->responseValue($this->call('PATCH', '/api/v1/tags/' . $id, ['name' => 'X'], 'text/plain'), 'code'));
        self::assertSame(204, $this->call('DELETE', '/api/v1/tags/' . $id)->getStatusCode());
        self::assertSame(404, $this->call('DELETE', '/api/v1/tags/' . $id)->getStatusCode());
    }

    public function testATitlesManualTagsAreReplacedAndTheOthersStay(): void
    {
        $response = $this->call('PATCH', '/api/v1/titles/1/tags', ['manualTagKeys' => ['later']], 'application/merge-patch+json');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame([['key' => 'later', 'name' => 'Later', 'sources' => ['manual']]], $this->responseValue($response, 'data'));
        self::assertSame('unknown_value', $this->responseValue($this->call('PATCH', '/api/v1/titles/1/tags', ['manualTagKeys' => ['2']]), 'errors.0.code'));
        self::assertSame('required', $this->responseValue($this->call('PATCH', '/api/v1/titles/1/tags', []), 'errors.0.code'));
    }

    public function testATaskPresetIsCreatedPatchedAndDeleted(): void
    {
        $key = TaskKeys::of(AddReleaseGroupTags::class);
        $refused = $this->call('POST', '/api/v1/task-presets', ['taskKey' => $key, 'name' => 'Nothing']);
        self::assertSame('validation_failed', $this->responseValue($refused, 'code'));
        self::assertSame('/options/streaming_platform', $this->responseValue(
            $this->call('POST', '/api/v1/task-presets', ['taskKey' => $key, 'options' => ['streaming_platform' => ['nf']]]),
            'errors.0.field',
        ));

        $typed = $this->call('POST', '/api/v1/task-presets', ['taskKey' => $key, 'name' => 'Typed', 'options' => ['release_groups' => ['GRP'], 'dry_run' => 'y']]);
        self::assertSame(['/options/dry_run', 'invalid'], [$this->responseValue($typed, 'errors.0.field'), $this->responseValue($typed, 'errors.0.code')]);

        $created = $this->call('POST', '/api/v1/task-presets', ['taskKey' => $key, 'name' => 'Groups', 'options' => ['release_groups' => ['GRP']]]);
        self::assertSame(201, $created->getStatusCode());
        $uid = $this->responseValue($created, 'data.uid');
        self::assertIsString($uid);
        self::assertSame('/api/v1/task-presets/' . $uid, $created->getHeaders()['Location'] ?? null);

        $patched = $this->call('PATCH', '/api/v1/task-presets/' . $uid, ['name' => 'One group', 'options' => ['release_groups' => ['NTB']]], 'application/merge-patch+json');
        self::assertSame(['One group', ['release_groups' => ['NTB']]], [$this->responseValue($patched, 'data.name'), $this->responseValue($patched, 'data.options')]);
        self::assertSame('validation_failed', $this->responseValue($this->call('PATCH', '/api/v1/task-presets/' . $uid, ['taskKey' => $key]), 'code'));
        $typedPatch = $this->call('PATCH', '/api/v1/task-presets/' . $uid, ['options' => ['dry_run' => 'false']], 'application/merge-patch+json');
        self::assertSame('/options/dry_run', $this->responseValue($typedPatch, 'errors.0.field'));

        self::assertSame([$uid], array_column((array) $this->responseValue($this->call('GET', '/api/v1/task-presets', null, null, ['taskKey' => $key]), 'data'), 'uid'));
        self::assertSame(204, $this->call('DELETE', '/api/v1/task-presets/' . $uid)->getStatusCode());
        self::assertSame(404, $this->call('GET', '/api/v1/task-presets/' . $uid)->getStatusCode());
    }

    /** A preset names its libraries by key in, stores their row ids, and answers the keys. */
    public function testAPresetNamesItsLibrariesByKey(): void
    {
        $created = $this->call('POST', '/api/v1/task-presets', ['taskKey' => TaskKeys::scan('scan'), 'name' => 'Small only', 'options' => ['library_ids' => ['small']]]);

        self::assertSame([201, ['small']], [$created->getStatusCode(), $this->responseValue($created, 'data.options.library_ids')]);
        self::assertSame('{"library_ids":["1"]}', $this->db->querySingle("SELECT options_json FROM task_presets WHERE preset_name = 'Small only'"));
        $unknown = $this->call('POST', '/api/v1/task-presets', ['taskKey' => TaskKeys::scan('scan'), 'name' => 'Nowhere', 'options' => ['library_ids' => ['nowhere']]]);
        self::assertSame(['/options/library_ids/0', 'unknown_value'], [$this->responseValue($unknown, 'errors.0.field'), $this->responseValue($unknown, 'errors.0.code')]);
    }

    public function testAPatchThatClearsEveryOptionStoresNone(): void
    {
        $created = $this->call('POST', '/api/v1/task-presets', ['taskKey' => TaskKeys::of(MoveToTrash::class), 'options' => ['ask_connections_to_rescan' => true]]);
        $uid = $this->responseValue($created, 'data.uid');
        self::assertIsString($uid);

        $patched = $this->call('PATCH', '/api/v1/task-presets/' . $uid, ['options' => ['ask_connections_to_rescan' => null]], 'application/merge-patch+json');

        self::assertSame(200, $patched->getStatusCode());
        self::assertStringContainsString('"options":{}', $patched->getBody());
    }

    public function testATriggerIsCreatedWithoutATokenEditedAndDeleted(): void
    {
        $key = TaskKeys::of(AddReleaseGroupTags::class);
        $preset = $this->responseValue($this->call('POST', '/api/v1/task-presets', ['taskKey' => $key, 'options' => ['release_groups' => ['nf']]]), 'data.uid');
        self::assertIsString($preset);

        $created = $this->call('POST', '/api/v1/triggers', ['name' => 'Sonarr import', 'source' => 'sonarr', 'taskKey' => $key, 'presetUids' => [$preset]]);
        self::assertSame(201, $created->getStatusCode());
        $id = $this->responseValue($created, 'data.uid');
        self::assertIsString($id);
        self::assertSame(['/api/v1/triggers/' . $id, '/hooks/triggers/' . $id], [$created->getHeaders()['Location'] ?? null, $this->responseValue($created, 'data.hookPath')]);
        self::assertSame([[$preset], true, false, 'POST'], [
            $this->responseValue($created, 'data.presetUids'), $this->responseValue($created, 'data.enabled'),
            $this->responseValue($created, 'data.hasToken'), $this->responseValue($created, 'data.hookMethod'),
        ]);

        $edited = $this->call('PATCH', '/api/v1/triggers/' . $id, ['name' => 'Sonarr', 'enabled' => false], 'application/merge-patch+json');
        self::assertSame(['Sonarr', false, [$preset]], [$this->responseValue($edited, 'data.name'), $this->responseValue($edited, 'data.enabled'), $this->responseValue($edited, 'data.presetUids')]);

        self::assertSame('validation_failed', $this->responseValue($this->call('POST', '/api/v1/triggers', ['name' => 'Other', 'source' => 'nowhere', 'taskKey' => $key]), 'code'));
        self::assertSame('unknown_value', $this->responseValue($this->call('PATCH', '/api/v1/triggers/' . $id, ['presetUids' => ['missing']]), 'errors.0.code'));
        self::assertSame(204, $this->call('DELETE', '/api/v1/triggers/' . $id)->getStatusCode());
        self::assertSame(404, $this->call('PATCH', '/api/v1/triggers/' . $id, ['enabled' => true])->getStatusCode());
    }

    /**
     * A trigger whose task a trigger can no longer start answers `enabled: false`, as the
     * Triggers page shows it, though its stored switch is on until its first call. A patch that
     * would leave such a trigger on, by turning it on or by giving an enabled trigger such a task,
     * is refused and writes nothing. Turning it on is refused with the sentence the page shows,
     * which says the trigger stays off, and giving it the task says the trigger keeps its task,
     * because nothing changed. A patch that turns it off with the new task is taken.
     */
    public function testATriggerOfATaskATriggerCannotStartIsOffAndCannotBeTurnedOn(): void
    {
        $retime = TaskKeys::of(\App\Tasks\User\Subtitles\SyncSubtitleFiles::class);
        $refusal = \App\Tasks\Triggers\TriggerTaskRefusal::forTask(new \App\Tasks\Execution\TaskRegistry(), $retime);
        self::assertStringEndsWith('The trigger stays off, and you can change its task or delete it.', $refusal);
        $kept = \App\Tasks\Triggers\TriggerTaskRefusal::forNewTask(new \App\Tasks\Execution\TaskRegistry(), $retime);
        self::assertStringStartsWith('A trigger cannot start Retime Subtitle Files, because', $kept);
        self::assertStringEndsWith('. The trigger keeps its task.', $kept);
        $this->insert('triggers', ['uid' => str_repeat('a', 32), 'name' => 'Retimes', 'source' => 'sonarr', 'task_key' => $retime, 'is_enabled' => 1, 'created_at' => '2026-09-01 00:00:00', 'updated_at' => '2026-09-01 00:00:00']);
        $clean = TaskKeys::of(\App\Tasks\User\Subtitles\CleanSubtitleFiles::class);
        $created = $this->call('POST', '/api/v1/triggers', ['name' => 'Bazarr cleans', 'source' => 'bazarr', 'taskKey' => $clean]);
        $on = $this->responseValue($created, 'data.uid');
        self::assertIsString($on, $created->getBody());

        $read = $this->call('GET', '/api/v1/triggers/' . str_repeat('a', 32));
        self::assertFalse($this->responseValue($read, 'data.enabled'), 'The stored switch is on, and the trigger is off.');
        OpenApiResponseValidator::assertMatches($read, '/triggers/{uid}', 'GET');

        $turnOn = $this->call('PATCH', '/api/v1/triggers/' . str_repeat('a', 32), ['name' => 'Renamed', 'enabled' => true], 'application/merge-patch+json');
        $giveTask = $this->call('PATCH', '/api/v1/triggers/' . $on, ['taskKey' => $retime], 'application/merge-patch+json');
        foreach (['turning it on' => [$turnOn, $refusal], 'giving an enabled trigger the task' => [$giveTask, $kept]] as $what => [$response, $detail]) {
            self::assertSame([400, 'validation_failed', $detail], [$response->getStatusCode(), $this->responseValue($response, 'code'), $this->responseValue($response, 'detail')], $what);
            OpenApiResponseValidator::assertMatches($response, '/triggers/{uid}', 'PATCH');
        }
        self::assertSame('Retimes', $this->responseValue($this->call('GET', '/api/v1/triggers/' . str_repeat('a', 32)), 'data.name'), 'A refused patch writes nothing.');
        self::assertSame($clean, $this->responseValue($this->call('GET', '/api/v1/triggers/' . $on), 'data.taskKey'));

        $turnedOff = $this->call('PATCH', '/api/v1/triggers/' . $on, ['taskKey' => $retime, 'enabled' => false], 'application/merge-patch+json');
        self::assertSame([200, $retime, false], [$turnedOff->getStatusCode(), $this->responseValue($turnedOff, 'data.taskKey'), $this->responseValue($turnedOff, 'data.enabled')]);
    }

    /**
     * A trigger that reads off because of its task stays off when a patch gives it a task a
     * trigger may start, and turns on only when the patch says so, also while its stored switch
     * is still on from before its task refused triggers.
     */
    public function testATriggerThatReadsOffTurnsOnOnlyWhenAPatchSaysSo(): void
    {
        $retime = TaskKeys::of(\App\Tasks\User\Subtitles\SyncSubtitleFiles::class);
        $clean = TaskKeys::of(\App\Tasks\User\Subtitles\CleanSubtitleFiles::class);
        foreach (['a' => null, 'b' => true] as $letter => $enabled) {
            $uid = str_repeat($letter, 32);
            $this->insert('triggers', ['uid' => $uid, 'name' => 'Retimes ' . $letter, 'source' => 'sonarr', 'task_key' => $retime, 'is_enabled' => 1, 'created_at' => '2026-09-01 00:00:00', 'updated_at' => '2026-09-01 00:00:00']);

            $patched = $this->call('PATCH', '/api/v1/triggers/' . $uid, ['taskKey' => $clean] + ($enabled === null ? [] : ['enabled' => $enabled]), 'application/merge-patch+json');

            self::assertSame([200, $clean, $enabled === true], [$patched->getStatusCode(), $this->responseValue($patched, 'data.taskKey'), $this->responseValue($patched, 'data.enabled')], $letter);
        }
    }

    public function testATokenNeedsTheWriteScope(): void
    {
        $token = new ApiToken(5, 'Script', 'tbr_script', ['library:read', 'tasks:read'], null, null, '', '', []);
        $guard = self::createStub(ApiAuthGuard::class);
        $guard->method('authenticate')->willReturnCallback(static fn(Request $request, string $scope): ApiAuthResult => $token->hasScope($scope)
            ? ApiAuthResult::success($token)
            : ApiAuthResult::forbidden($token, 'lacks ' . $scope));
        $this->replaceService(ApiAuthGuard::class, $guard);
        $headers = ['Authorization' => 'Bearer tbr_script'];

        self::assertSame(403, $this->call('POST', '/api/v1/libraries/small/scan', null, null, [], $headers)->getStatusCode());
        self::assertSame(403, $this->call('POST', '/api/v1/tags', ['name' => 'Nope'], 'application/json', [], $headers)->getStatusCode());
        self::assertSame(403, $this->call('DELETE', '/api/v1/triggers/0123456789abcdef0123456789abcdef', null, null, [], $headers)->getStatusCode());
        self::assertSame([], $this->launches);
    }

    /**
     * Dispatches a request through the real v1 routes and validates the answer against the
     * operation its path names. A numeric segment stands for `{id}` and a uid for `{uid}`.
     *
     * @param array<string, mixed>|null $body Sent as JSON with `$contentType`, or no body when null.
     * @param array<string, string> $query
     * @param array<string, string> $headers
     */
    private function call(string $method, string $path, ?array $body = null, ?string $contentType = 'application/json', array $query = [], array $headers = []): Response
    {
        if ($body !== null && $contentType !== null) {
            $headers['Content-Type'] = $contentType;
        }
        $response = $this->router()->dispatch(new Request($method, $path, $query, $headers, $body ?? []));
        self::assertNotNull($response, 'No route answers ' . $method . ' ' . $path);
        $operation = OpenApiResponseValidator::operationPath($path, $method);
        OpenApiResponseValidator::assertMatches($response, $operation, $method);

        return $response;
    }

    /**
     * The launch a `202` recorded.
     *
     * @return array<mixed>
     */
    private function launchOf(Response $response): array
    {
        self::assertSame(202, $response->getStatusCode());
        $launch = end($this->launches);
        self::assertIsArray($launch);

        return $launch;
    }

    private function router(): Router
    {
        if ($this->router === null) {
            $this->router = new Router();
            V1Routes::register(
                $this->router,
                $this->service(SpecController::class),
                $this->service(SystemController::class),
                $this->service(TasksController::class),
                $this->service(JobsController::class),
                $this->service(TriggersController::class),
                $this->service(JobOutputController::class),
                $this->service(TaskPresetsController::class),
            );
            V1LibraryRoutes::register(
                $this->router,
                $this->service(LibraryController::class),
                $this->service(TitleController::class),
                $this->service(VolumeController::class),
                $this->service(FileController::class),
                $this->service(TagController::class),
                $this->service(EventController::class),
                $this->service(ConnectionController::class),
                $this->service(FilterPresetController::class),
            );
        }

        return $this->router;
    }
}
