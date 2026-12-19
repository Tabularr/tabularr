<?php

declare(strict_types=1);

namespace Tests\Integration\Web\Controllers;

use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\MediaTable\Presets\UiPresetRepository;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\TrackEdit\Recipe\TrackRecipeCodec;
use App\Tasks\TrackEdit\TrackPresetChain;
use App\Tasks\TrackEdit\TrackSourceMatcher;
use App\Tasks\User\Convert\EditTracks;
use App\Web\Controllers\TrackEditorController;
use App\Web\Http\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Web\ControllerDatabaseTest;

/** Pins track editing markup and plan authorization against the current file inventory. */
final class TrackEditorControllerDatabaseTest extends ControllerDatabaseTest
{
    protected function setUp(): void
    {
        parent::setUp();
        $handler = self::createStub(TaskHandler::class);
        $handler->method('launch')->willReturn(Result::commandFailure('Unexpected launch.'));
        $this->replaceService(TaskHandler::class, $handler);
    }

    public function testDialogRendersTheSelectedFileAndItsTracks(): void
    {
        $this->assertHtml(
            $this->service(TrackEditorController::class)->editTracksDialogPartial(new Request('GET', '/', ['file_ids' => [1]])),
            200,
            ['episode.mkv', 'Main \u0026 audio', 'Edit Tracks'],
        );
    }

    public function testMixedSelectionRendersFolderFiles(): void
    {
        $this->assertHtml(
            $this->service(TrackEditorController::class)->editTracksDialogPartial(new Request('GET', '/', ['file_ids' => [1], 'folder_paths' => [$this->libraryPath . '/Example']])),
            200,
            ['episode.mkv', 'unscanned.mkv'],
        );
    }

    /** @param array<string, mixed> $query */
    #[DataProvider('missingSelections')]
    public function testUnavailableSelectionsRenderDialogFeedback(array $query, string $message): void
    {
        $this->assertHtml($this->service(TrackEditorController::class)->editTracksDialogPartial(new Request('GET', '/', $query)), 200, [$message]);
    }

    /** @return list<array{array<string, mixed>, string}> */
    public static function missingSelections(): array
    {
        return [[['file_ids' => []], 'No files selected.'], [['file_ids' => [999]], 'None of the selected files is in the library.'],
            [['file_ids' => [2]], 'None of the selected files is in the library.'], [['folder_paths' => ['/outside']], 'only available for title folders']];
    }

    /** @param array<string, mixed> $body */
    #[DataProvider('previewBodies')]
    public function testPreviewRendersTheCompiledRecipe(array $body): void
    {
        $this->assertHtml(
            $this->service(TrackEditorController::class)->editTracksPreview(new Request('POST', '/', body: $body)),
            200,
            ['data-preview-payload', 'episode.mkv', 'match_counts', 'issues'],
        );
    }

    /** @return list<array{array<string, mixed>}> */
    public static function previewBodies(): array
    {
        $recipe = TrackRecipeCodec::emptyRecipe();
        return [
            [['file_ids' => [1], 'presets' => [['recipe' => $recipe]]]],
            [['preview_request' => json_encode(['file_ids' => [1], 'presets' => [['id' => 0, 'recipe' => $recipe]]], JSON_THROW_ON_ERROR)]],
        ];
    }

    /** @param array<string, mixed> $body */
    #[DataProvider('previewFailures')]
    public function testPreviewValidationRendersAnError(array $body, string $message): void
    {
        $this->assertHtml(
            $this->service(TrackEditorController::class)->editTracksPreview(new Request('POST', '/', body: $body)),
            400,
            ['data-preview-error=', $message],
        );
    }

    /** @return list<array{array<string, mixed>, string}> */
    public static function previewFailures(): array
    {
        return [[['preview_request' => 'null'], 'No files selected.'], [['preview_request' => '{'], 'No files selected.'],
            [['file_ids' => [1]], 'Choose at least one preset.'],
            [['file_ids' => [1], 'presets' => [['recipe' => ['version' => 99]]]], 'This preset was made for another version of Tabularr. Import it again, or make it again in the Tracks Preset Builder.']];
    }

    public function testPreviewSkipsDeletedAndUnscannedFiles(): void
    {
        $this->assertHtml(
            $this->service(TrackEditorController::class)->editTracksPreview(new Request('POST', '/', body: ['file_ids' => [2, 3], 'presets' => [['recipe' => TrackRecipeCodec::emptyRecipe()]]])),
            200,
            ['preset_all_skipped', 'The file is no longer in the library.', 'The tracks of this file have not been read.'],
        );
    }

    #[DataProvider('titleFormatOperations')]
    public function testTitleFormatOperationsUsePersistedPresets(string $operation): void
    {
        $controller = $this->service(TrackEditorController::class);
        $response = $controller->saveTitleFormat(new Request('POST', '/', body: ['name' => 'Audio name', 'template' => '{language}']));
        $id = \App\Core\Utils\Cast::toString($this->responseValue($response, 'saved_preset_id'));
        if ($operation === 'update') {
            $response = $controller->saveTitleFormat(new Request('POST', '/', body: ['id' => $id, 'name' => 'Renamed', 'template' => '{format}']));
            $this->assertJsonResponse($response, 200, ['ok' => true, 'saved_preset_id' => $id, 'formats' => [['id' => $id, 'name' => 'Renamed', 'template' => '{format}']]]);
            return;
        }
        if ($operation === 'delete') {
            $this->assertJsonResponse($controller->deleteTitleFormat(new Request('DELETE', '/', routeParams: ['id' => $id])), 200, ['ok' => true, 'formats' => []]);
            return;
        }
        $this->assertJsonResponse($response, 200, ['ok' => true, 'saved_preset_id' => $id, 'formats' => [['id' => $id, 'name' => 'Audio name', 'template' => '{language}']]]);
    }

    /** @return list<array{string}> */
    public static function titleFormatOperations(): array
    {
        return [['save'], ['update'], ['delete']];
    }

    public function testTitleFormatValidationReturnsRepositoryMessage(): void
    {
        $this->assertJsonResponse(
            $this->service(TrackEditorController::class)->saveTitleFormat(new Request('POST', '/', body: ['name' => '', 'template' => 'x'])),
            400,
            ['ok' => false, 'error' => 'Title format name is required.'],
        );
    }

    public function testATitleFormatThatWasNotDeletedSaysTheDatabaseReportedAnError(): void
    {
        $repository = self::createStub(UiPresetRepository::class);
        $repository->method('deleteTrackTitleFormat')->willReturn(Result::databaseFailure('Delete failed'));
        $this->replaceService(UiPresetRepository::class, $repository);
        $this->assertJsonResponse(
            $this->service(TrackEditorController::class)->deleteTitleFormat(new Request('DELETE', '/', routeParams: ['id' => '1'])),
            400,
            ['ok' => false, 'error' => ReaderMessage::DATABASE_ERROR],
        );
    }

    #[DataProvider('authorizationFailures')]
    public function testLaunchRejectsAChangedOrUnavailableInventory(string $change, string $message): void
    {
        $plan = $this->plan();
        switch ($change) {
            case 'missing': $plan['entries'][0]['media_file_id'] = 999;
                break;
            case 'deleted':
                $plan['entries'][0]['media_file_id'] = 2;
                $plan['entries'][0]['path'] = $this->libraryPath . '/Example/old.mkv';
                break;
            case 'path': $plan['entries'][0]['path'] .= '.other';
                break;
            case 'unscanned':
                $plan['entries'][0]['media_file_id'] = 3;
                $plan['entries'][0]['path'] = $this->libraryPath . '/Example/unscanned.mkv';
                break;
            case 'empty':
                foreach (['video', 'audio', 'text'] as $kind) {
                    $this->db->exec('DELETE FROM mediainfo_' . $kind . '_tracks');
                }
                break;
            case 'duplicate': $this->db->exec('UPDATE mediainfo_audio_tracks SET stream_order = 0');
                break;
            case 'order': $plan['entries'][0]['tracks'][0]['source_stream_order'] = 99;
                break;
            case 'kind': $plan['entries'][0]['tracks'][0]['stream_kind'] = 'text';
                break;
            case 'uid': $plan['entries'][0]['tracks'][0]['uid'] = 'wrong';
                break;
            case 'no source': unset($plan['entries'][0]['source']);
                break;
            case 'gained': array_pop($plan['entries'][0]['source']);
                break;
            case 'audio': array_pop($plan['entries'][0]['tracks']);
                break;
            case 'video': array_shift($plan['entries'][0]['tracks']);
                break;
        }
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::never())->method('launch');
        $this->replaceService(TaskHandler::class, $handler);
        $this->assertJsonResponse(
            $this->service(TrackEditorController::class)->editTracksLaunch(new Request('POST', '/', body: ['plan' => $plan])),
            400,
            ['ok' => false, 'error' => $message],
        );
    }

    /** @return list<array{string, string}> */
    public static function authorizationFailures(): array
    {
        return [
            ['no source', TrackSourceMatcher::NO_SOURCE],
            ['gained', TrackSourceMatcher::OTHER_COUNT],
            ['missing', NameMark::fromStars('The file changed after *Edit Tracks* opened. Close it and open it again.')], ['deleted', NameMark::fromStars('The file changed after *Edit Tracks* opened. Close it and open it again.')],
            ['path', NameMark::fromStars('The file changed after *Edit Tracks* opened. Close it and open it again.')], ['unscanned', NameMark::fromStars('The tracks of this file have not been read. Scan it, then open *Edit Tracks* again.')],
            ['empty', 'MediaInfo contains no streams.'], ['duplicate', NameMark::fromStars('Two tracks of this file share one position, so it cannot be edited. Scan it, then open *Edit Tracks* again.')],
            ['order', NameMark::fromStars('The tracks of this file changed after *Edit Tracks* opened. Close it and open it again.')], ['kind', NameMark::fromStars('The tracks of this file changed after *Edit Tracks* opened. Close it and open it again.')],
            ['uid', NameMark::fromStars('The tracks of this file changed after *Edit Tracks* opened. Close it and open it again.')], ['audio', 'A file keeps at least one audio track. To keep only the video, run Extract Video.'],
            ['video', 'A file keeps at least one video track. To keep only the audio, run Extract Audio.'],
        ];
    }

    public function testInvalidPlanReturnsTheParserFailure(): void
    {
        $this->assertJsonResponse(
            $this->service(TrackEditorController::class)->editTracksLaunch(new Request('POST', '/', body: ['plan' => ['version' => 1]])),
            400,
            ['ok' => false, 'error' => 'Plan version must be 2.'],
        );
    }

    #[DataProvider('launchResults')]
    public function testAuthorizedLaunchReturnsTheTaskResult(bool $failed): void
    {
        $plan = $this->plan();
        $presets = [['id' => 0, 'recipe' => TrackRecipeCodec::emptyRecipe()]];
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::once())->method('launch')->with([
            'task_key' => TaskKeys::of(EditTracks::class), 'preset_ids' => [], 'applied_presets' => TrackPresetChain::fromRequest($presets), 'plan' => $plan,
            'options' => ['check_file_use' => false, 'ask_connections_to_rescan' => true, 'convert_to_mkv' => true],
            'trigger_source' => 'manual',
        ])->willReturn($failed ? Result::commandFailure('Queue failed') : Result::successWithArray(['id' => 42]));
        $this->replaceService(TaskHandler::class, $handler);
        $response = $this->service(TrackEditorController::class)->editTracksLaunch(new Request('POST', '/', body: [
            'plan' => $plan, 'presets' => $presets, 'check_file_use' => '0', 'ask_connections_to_rescan' => '1', 'convert_to_mkv' => '1',
        ], headers: ['Host' => ' localhost:8321 ']));
        $this->assertJsonResponse($response, $failed ? 400 : 200, $failed ? ['ok' => false, 'error' => 'Queue failed'] : ['ok' => true, 'job' => ['id' => 42]]);
    }

    /** @return list<array{bool}> */
    public static function launchResults(): array
    {
        return [[false], [true]];
    }

    /** @return array{version: int, entries: list<array{media_file_id: int, path: string, container: string, tracks: list<array{source_stream_order: int, uid: string, stream_kind: string, title_edit: array{operation: string}, flags: array<string, string>}>, source: list<array<string, int|string>>}>} */
    private function plan(): array
    {
        return ['version' => 2, 'entries' => [['media_file_id' => 1, 'path' => $this->libraryPath . '/Example/episode.mkv', 'container' => 'mkv', 'tracks' => [
            ['source_stream_order' => 0, 'uid' => 'video-uid', 'stream_kind' => 'video', 'title_edit' => ['operation' => 'leave'], 'flags' => []],
            ['source_stream_order' => 1, 'uid' => 'audio-uid', 'stream_kind' => 'audio', 'title_edit' => ['operation' => 'leave'], 'flags' => []],
        ], 'source' => [
            ['source_stream_order' => 0, 'uid' => 'video-uid', 'stream_kind' => 'video', 'language' => '', 'title' => ''],
            ['source_stream_order' => 1, 'uid' => 'audio-uid', 'stream_kind' => 'audio', 'language' => 'eng', 'title' => 'Main & audio'],
            ['source_stream_order' => 2, 'uid' => '', 'stream_kind' => 'text', 'language' => 'eng', 'title' => ''],
        ]]]];
    }
}
