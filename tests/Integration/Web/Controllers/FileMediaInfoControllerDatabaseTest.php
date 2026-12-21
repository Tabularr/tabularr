<?php

declare(strict_types=1);

namespace Tests\Integration\Web\Controllers;

use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\MediaInfo\Database\MediaInfoRepository;
use App\Tasks\Staging\StagedOutputLocator;
use App\Web\Controllers\FileMediaInfoController;
use App\Web\Http\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Web\ControllerDatabaseTest;

/** Pins MediaInfo envelopes, CLI markup and the XML dump against persisted rows. */
final class FileMediaInfoControllerDatabaseTest extends ControllerDatabaseTest
{
    use \Tests\Support\StubsTrashCopies;

    public function testStoredMediaInfoReturnsVideoAudioAndSubtitles(): void
    {
        $response = $this->service(FileMediaInfoController::class)->mediainfo($this->request(1));
        self::assertSame([200, true, null, 'AVC', 'AAC', 'Main & audio', 'UTF-8'], [
            $response->getStatusCode(), $this->responseValue($response, 'ok'), $this->responseValue($response, 'error'), $this->responseValue($response, 'data.video_codec'),
            $this->responseValue($response, 'data.audio_tracks.0.format'), $this->responseValue($response, 'data.audio_tracks.0.title'), $this->responseValue($response, 'data.text_tracks.0.format'),
        ]);
    }

    #[DataProvider('emptyStoredIds')]
    public function testAbsentMediaInfoReturnsAnEmptySuccessfulEnvelope(int $id, ?string $containerMime): void
    {
        $this->assertJsonResponse(
            $this->service(FileMediaInfoController::class)->mediainfo($this->request($id)),
            200,
            ['ok' => true, 'data' => [
                'needs_transcode' => false, 'audio_tracks' => [], 'video_codec' => null, 'video_mime' => null, 'media_file_id' => $id, 'container_mime' => $containerMime, 'needs_video_encode' => false, 'starts_far_from_zero' => false,
            ], 'error' => null],
        );
    }

    /** @return list<array{int, ?string}> */
    public static function emptyStoredIds(): array
    {
        return [[3, 'video/x-matroska'], [2, 'video/x-matroska'], [999, null]];
    }

    /** @param 'mediainfo'|'trashedVersionMediaInfo' $action */
    #[DataProvider('invalidActions')]
    public function testInvalidIdReturnsAValidationEnvelope(string $action): void
    {
        $this->assertJsonResponse(
            $this->service(FileMediaInfoController::class)->$action($this->request(0)),
            400,
            ['ok' => false, 'error' => ['code' => 'validation_error', 'message' => 'Invalid media_file_id', 'meta' => []]],
        );
    }

    /** @return list<array{string}> */
    public static function invalidActions(): array
    {
        return [['mediainfo'], ['trashedVersionMediaInfo']];
    }

    public function testFailedMediaInfoResultReturnsADatabaseError(): void
    {
        $repo = self::createStub(MediaInfoRepository::class);
        $repo->method('findRecordByMediaFileId')->willReturn(Result::databaseFailure('MediaInfo read failed'));
        $this->replaceService(MediaInfoRepository::class, $repo);
        $this->assertJsonResponse(
            $this->service(FileMediaInfoController::class)->mediainfo($this->request(1)),
            500,
            ['ok' => false, 'error' => ['code' => 'db_error', 'message' => ReaderMessage::DATABASE_ERROR, 'meta' => []]],
        );
    }

    /** @param 'trashedVersionMediaInfo'|'stagedOutputMediaInfo' $action */
    #[DataProvider('emptyPreviewActions')]
    public function testMissingPreviewSourcesKeepThePlayerAvailable(string $action, int $id): void
    {
        $this->assertEmptyPreview($this->service(FileMediaInfoController::class)->$action($this->request($id)));
    }

    /** @return list<array{string, int}> */
    public static function emptyPreviewActions(): array
    {
        return [['trashedVersionMediaInfo', 1], ['trashedVersionMediaInfo', 2], ['trashedVersionMediaInfo', 999], ['stagedOutputMediaInfo', 0], ['stagedOutputMediaInfo', 999]];
    }

    public function testDeletedVersionProbesItsRecoverableTrashCopy(): void
    {
        file_put_contents($this->root . '/trash/old.mkv', 'x');
        $runner = $this->createMock(CommandRunner::class);
        $runner->expects(self::once())->method('run')->with(self::callback(fn(CommandLine $command): bool
            => basename($command->argv()[count($command->argv()) - 1]) === 'old.mkv'))->willReturn(Result::success());
        $runner->method('output')->willReturn('{"media":{"track":[{"@type":"General","Format":"Matroska"},{"@type":"Video","Format":"AVC"}]}}');
        $this->replaceService(CommandRunner::class, $runner);
        $response = $this->service(FileMediaInfoController::class)->trashedVersionMediaInfo($this->request(2));
        self::assertSame([200, true, 'AVC'], [$response->getStatusCode(), $this->responseValue($response, 'ok'), $this->responseValue($response, 'data.video_codec')]);
    }

    public function testCliInvalidIdRendersValidationFeedback(): void
    {
        $this->assertHtml($this->service(FileMediaInfoController::class)->cliViewerPartial($this->request(0)), 200, ['Invalid file ID.']);
    }

    public function testFailedLibraryReadRendersSecurityFeedback(): void
    {
        $repository = self::createStub(\App\Library\Libraries\LibraryRepository::class);
        $repository->method('listPathStrings')->willReturn(Result::databaseFailure('Library read failed'));
        $this->replaceService(\App\Library\Libraries\LibraryRepository::class, $repository);
        $this->assertHtml($this->service(FileMediaInfoController::class)->cliViewerPartial($this->request(1)), 200, ['Unable to verify file path security']);
    }

    #[DataProvider('previewOutputs')]
    public function testProbeFailuresAndEmptyOutputsKeepThePlayerAvailable(string $output, bool $failed): void
    {
        file_put_contents($this->root . '/trash/clip.mkv', 'x');
        $runner = self::createStub(CommandRunner::class);
        $runner->method('run')->willReturn($failed ? Result::commandFailure('Probe failed') : Result::success());
        $runner->method('output')->willReturn($output);
        $this->replaceService(CommandRunner::class, $runner);
        $this->replaceService(\App\Library\Files\TrashCopyRepository::class, self::trashCopies([1 => $this->root . '/trash/clip.mkv']));
        $this->assertEmptyPreview($this->service(FileMediaInfoController::class)->trashCompanionMediaInfo(new Request('GET', '/', [], [], [], ['id' => 1])), 'video/x-matroska');
    }

    /** @return list<array{string, bool}> */
    public static function previewOutputs(): array
    {
        return [['', true], ['', false], ['invalid json', false], ['null', false], ['{}', false]];
    }

    public function testStagedOutputUsesTheProbeAndPresentsTheParsedTracks(): void
    {
        $locator = self::createStub(StagedOutputLocator::class);
        $locator->method('playablePath')->willReturn($this->libraryPath . '/Example/episode.mkv');
        $this->replaceService(StagedOutputLocator::class, $locator);
        $runner = $this->createMock(CommandRunner::class);
        $runner->expects(self::once())->method('run')->with(self::callback(fn(CommandLine $command): bool
            => array_slice($command->argv(), 1) === ['-f', '--Output=JSON', $this->libraryPath . '/Example/episode.mkv']))->willReturn(Result::success());
        $runner->method('output')->willReturn('{"media":{"track":[{"@type":"General","Format":"Matroska"},{"@type":"Video","Format":"AVC"}]}}');
        $this->replaceService(CommandRunner::class, $runner);
        $response = $this->service(FileMediaInfoController::class)->stagedOutputMediaInfo(new Request('GET', '/', routeParams: ['id' => '1', 'index' => '0']));
        self::assertSame([200, true, 'AVC'], [$response->getStatusCode(), $this->responseValue($response, 'ok'), $this->responseValue($response, 'data.video_codec')]);
    }

    /** @param list<string> $arguments */
    #[DataProvider('cliTools')]
    public function testCliToolCommandsRenderEscapedOutput(string $tool, string $format, array $arguments): void
    {
        $runner = $this->createMock(CommandRunner::class);
        $path = realpath($this->libraryPath . '/Example/episode.mkv');
        $runner->expects(self::once())->method('run')->with(self::callback(static fn(CommandLine $command): bool
            => basename($command->argv()[0]) === $tool && array_slice($command->argv(), 1) === [...$arguments, $path]))->willReturn(Result::success());
        $runner->method('output')->willReturn($format === 'json' ? '{"value":"<codec> & more"}' : '<codec> & more');
        $this->replaceService(CommandRunner::class, $runner);
        $this->assertHtml(
            $this->service(FileMediaInfoController::class)->cliViewerPartial($this->request(1, ['tool' => $tool, 'format' => $format])),
            200,
            ['cli-viewer-pre', '&lt;codec&gt; &amp; more', $format === 'json' ? "{\n" : '<pre'],
        );
    }

    /** @return list<array{string, string, list<string>}> */
    public static function cliTools(): array
    {
        return [['mediainfo', 'text', []], ['mediainfo', 'json', ['--Output=JSON']], ['mkvmerge', 'text', ['-i']], ['mkvmerge', 'json', ['-J']],
            ['ffprobe', 'text', ['-v', 'quiet', '-show_format', '-show_streams']], ['ffprobe', 'json', ['-v', 'quiet', '-print_format', 'json', '-show_format', '-show_streams']]];
    }

    #[DataProvider('cliFailures')]
    public function testCliFailuresRenderTheirMessage(string $output, bool $failed, string $message): void
    {
        $runner = self::createStub(CommandRunner::class);
        $runner->method('run')->willReturn($failed ? Result::commandFailure('Tool <failed>') : Result::success());
        $runner->method('output')->willReturn($output);
        $this->replaceService(CommandRunner::class, $runner);
        $this->assertHtml(
            $this->service(FileMediaInfoController::class)->cliViewerPartial($this->request(1, ['format' => 'json'])),
            200,
            [$message],
        );
    }

    /** @return list<array{string, bool, string}> */
    public static function cliFailures(): array
    {
        return [['', true, 'Command failed: Tool &lt;failed&gt;'], ['not JSON <output>', false, 'not JSON &lt;output&gt;'], ['partial <output>', true, 'partial &lt;output&gt;']];
    }

    public function testXmlDumpIncludesTheIdentityAndAllTrackKinds(): void
    {
        $this->insert('media_volumes', ['id' => 1, 'media_title_id' => 1, 'number' => 1, 'created_at' => '2026-09-01', 'updated_at' => '2026-09-01']);
        $this->insert('media_entries', ['id' => 1, 'media_volume_id' => 1, 'media_title_id' => 1, 'number' => 1, 'created_at' => '2026-09-01', 'updated_at' => '2026-09-01']);
        $this->insert('media_entry_items', ['media_entry_id' => 1, 'media_item_id' => 10, 'media_title_id' => 1, 'created_at' => '2026-09-01']);
        $response = $this->service(FileMediaInfoController::class)->internalXmlPartial($this->request(1));
        $xml = new \SimpleXMLElement($response->getBody());
        self::assertSame([200, 'application/xml; charset=UTF-8', 'episode.mkv', 'Example & Friends', '1', '1', 'AVC', 'AAC', 'UTF-8'], [
            $response->getStatusCode(), $response->getHeaders()['Content-Type'], (string) $xml->media_file['filename'],
            (string) $xml->media_title['title'], (string) $xml->media_volume['number'], (string) $xml->media_entry['number'],
            (string) $xml->mediainfo_video_tracks->track['format'], (string) $xml->mediainfo_audio_tracks->track['format'], (string) $xml->mediainfo_text_tracks->track['format'],
        ]);
    }

    private function assertEmptyPreview(\App\Web\Http\Response $response, ?string $containerMime = null): void
    {
        $this->assertJsonResponse($response, 200, ['ok' => true, 'data' => [
            'needs_transcode' => false, 'audio_tracks' => [], 'video_codec' => null, 'video_mime' => null, 'container_mime' => $containerMime, 'needs_video_encode' => false, 'starts_far_from_zero' => false, 'text_tracks' => [],
        ], 'error' => null]);
    }

    /** @param array<string, mixed> $query */
    private function request(int $id, array $query = []): Request
    {
        return new Request('GET', '/', $query, routeParams: ['mediaFileId' => (string) $id]);
    }
}
