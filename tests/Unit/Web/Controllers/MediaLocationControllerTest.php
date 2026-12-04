<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Libraries\Location\MediaLocationMove;
use App\Library\Libraries\Location\MediaLocationMovePreview;
use App\Library\Libraries\Location\MediaLocationMover;
use App\Library\Libraries\Location\MediaLocationSettingChange;
use App\Library\Libraries\Location\MediaLocationSettingChangeKind;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\System\ChangeMediaLocationSystemTask;
use App\Web\Controllers\MediaLocationController;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * The Change Media Location dialog's three endpoints: the preview partial, the launch of the
 * task, and the count behind the path dialog's question about moved files.
 */
#[AllowMockObjectsWithoutExpectations]
final class MediaLocationControllerTest extends TestCase
{
    private const string TASK_KEY = 'f728f9a2';

    // preview()

    /** A pair that describes no move renders its reason and never reaches the mover. */
    public function testAPreviewOfAnInvalidPairRendersTheReason(): void
    {
        $mover = $this->createMock(MediaLocationMover::class);
        $mover->expects(self::never())->method('preview');

        $html = $this->controller(mover: $mover)->preview(self::pairRequest('', 'Z:'))->getBody();

        self::assertStringContainsString('role="alert"', $html);
        self::assertStringContainsString('Both the current location and the new location are required', $html);
        self::assertStringNotContainsString('data-media-location-ready', $html);
    }

    /** A move that can run is the Review step, which lists what changes and carries the marker that opens it. */
    public function testAPreviewThatCanRunCarriesItsLocations(): void
    {
        $preview = self::preview(refusals: [], hazards: ['241 paths reach 260 characters or more after the move, the longest 328.']);
        $mover = $this->createMock(MediaLocationMover::class);
        $mover->expects(self::once())->method('preview')
            ->with(self::anything(), MediaLocationMover::QUICK_SAMPLE_TOTAL)
            ->willReturn(Result::successWithObject($preview));

        $html = $this->controller(mover: $mover)->preview(self::pairRequest('/srv/library/media/', 'Z:\\'))->getBody();

        self::assertStringContainsString('Records to Update', $html);
        self::assertMatchesRegularExpression('#<dt class="stat-tile__label">Files</dt><dd class="stat-tile__value">704,342</dd>#', $html);
        self::assertStringContainsString('Other records: 2 library paths.', $html);
        self::assertStringContainsString('<li title="/srv/library/media/TV moves to Z:/TV" data-title-value>TV</li>', $html);
        self::assertStringContainsString('395&nbsp;of 400&nbsp;sampled files are at the new location', $html);
        self::assertStringContainsString('<code>Z:/TV/Show/missing.mkv</code>', $html);
        self::assertStringContainsString('241&nbsp;paths reach 260&nbsp;characters', $html);
        self::assertStringContainsString('2&nbsp;connections gain a path mapping from /srv/library/media to Z:.', $html);
        self::assertStringContainsString('>Sonarr Main</span>', $html);
        self::assertStringContainsString('The setting trash_dir moves to Z:/Trash.', $html);
        self::assertStringContainsString('Emby is disabled, so its new mapping cannot be tested', $html);
        self::assertStringNotContainsString('The paths cannot be updated', $html);
        self::assertMatchesRegularExpression('#data-media-location-ready\s+data-old-prefix="/srv/library/media"\s+data-new-prefix="Z:"\s+data-library-id="0"#', $html);
    }

    /**
     * A refused move is only its refusals, with no marker, so the dialog stays on Locations. It
     * lists nothing that would change, because nothing will.
     */
    public function testARefusedPreviewIsOnlyItsRefusals(): void
    {
        $mover = self::createStub(MediaLocationMover::class);
        $mover->method('preview')->willReturn(Result::successWithObject(self::preview(refusals: ['Z: does not open as a folder.'])));

        $html = $this->controller(mover: $mover)->preview(self::pairRequest('/srv/library/media', 'Z:'))->getBody();

        self::assertStringContainsString('The paths cannot be updated', $html);
        self::assertStringContainsString('Z: does not open as a folder.', $html);
        self::assertStringNotContainsString('data-media-location-ready', $html);
        self::assertStringNotContainsString('Records to Update', $html);
        self::assertStringNotContainsString('Z:/TV', $html);
        self::assertStringNotContainsString('sampled files', $html);
    }

    public function testAPreviewThatCannotBeReadSaysSo(): void
    {
        $mover = self::createStub(MediaLocationMover::class);
        $mover->method('preview')->willReturn(Result::databaseFailure('disk I/O error'));

        $html = $this->controller(mover: $mover)->preview(self::pairRequest('/srv/library/media', 'Z:'))->getBody();

        self::assertStringContainsString('The preview could not be read. The&nbsp;database reported an error.', $html);
        self::assertStringNotContainsString('I/O', $html);
        self::assertStringNotContainsString('data-media-location-ready', $html);
    }

    // move()

    /** The task is queued with the normalized pair as its options and a summary naming both. */
    public function testAMoveQueuesTheTaskWithBothLocations(): void
    {
        $taskHandler = $this->createMock(TaskHandler::class);
        $taskHandler->expects(self::once())->method('launch')->with([
            'task_key'       => self::TASK_KEY,
            'options'        => ['old_prefix' => '/srv/library/media', 'new_prefix' => 'Z:', 'library_id' => 0],
            'target_summary' => '/srv/library/media to Z:',
            'trigger_source' => 'manual',
        ])->willReturn(Result::successWithArray(['job_id' => 42, 'status' => 'queued']));

        $response = $this->controller(taskHandler: $taskHandler)->move(self::pairRequest('/srv/library/media/', 'Z:\\'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['ok' => true, 'job_id' => 42], self::json($response));
    }

    /** A move scoped to one library carries that library to the task, which repeats the check. */
    public function testAScopedMoveQueuesTheTaskWithItsLibrary(): void
    {
        $taskHandler = $this->createMock(TaskHandler::class);
        $taskHandler->expects(self::once())->method('launch')->with(self::callback(
            static fn(array $input): bool => is_array($input['options'] ?? null) && ($input['options']['library_id'] ?? null) === 7,
        ))->willReturn(Result::successWithArray(['job_id' => 43, 'status' => 'queued']));
        $request = new Request('POST', '/settings/libraries/media-location/move', [], [], ['old_prefix' => '/media/movies', 'new_prefix' => '/mnt/movies', 'library_id' => '7']);

        self::assertSame(200, $this->controller(taskHandler: $taskHandler)->move($request)->getStatusCode());
    }

    public function testAMoveOfAnInvalidPairQueuesNothing(): void
    {
        $taskHandler = $this->createMock(TaskHandler::class);
        $taskHandler->expects(self::never())->method('launch');

        $response = $this->controller(taskHandler: $taskHandler)->move(self::pairRequest('/media', '/media/library'));

        self::assertSame(400, $response->getStatusCode());
        self::assertSame(
            ['ok' => false, 'error' => 'The new location /media/library overlaps the current location /media. Choose a location outside it.'],
            self::json($response),
        );
    }

    public function testAMoveThatCannotBeQueuedReportsWhy(): void
    {
        $taskHandler = self::createStub(TaskHandler::class);
        $taskHandler->method('launch')->willReturn(Result::invalidArgumentFailure('The task is disabled.'));

        $response = $this->controller(taskHandler: $taskHandler)->move(self::pairRequest('/srv/library/media', 'Z:'));

        self::assertSame(400, $response->getStatusCode());
        self::assertSame(['ok' => false, 'error' => 'The task is disabled.'], self::json($response));
    }

    // filesLeftBehind()

    /** Both paths reach the mover normalized, and the answer names them that way. */
    public function testFilesLeftBehindCountsUnderTheNormalizedOldPath(): void
    {
        $mover = $this->createMock(MediaLocationMover::class);
        $mover->expects(self::once())->method('filesLeftBehind')->with('/media/old', 'Z:/new')
            ->willReturn(Result::successWithInt(1234));

        $response = $this->controller(mover: $mover)->filesLeftBehind(new Request('POST', '/settings/libraries/media-location/files-left-behind', [], [], [
            'orig_path' => '/media/old/',
            'path'      => ' Z:\\new\\ ',
        ]));

        self::assertSame(['ok' => true, 'files' => 1234, 'old_path' => '/media/old', 'new_path' => 'Z:/new'], self::json($response));
    }

    public function testFilesLeftBehindReportsAFailedCount(): void
    {
        $mover = self::createStub(MediaLocationMover::class);
        $mover->method('filesLeftBehind')->willReturn(Result::databaseFailure('database is locked'));

        $response = $this->controller(mover: $mover)->filesLeftBehind(new Request('POST', '/', [], [], ['orig_path' => '/a', 'path' => '/b']));

        self::assertSame(500, $response->getStatusCode());
        self::assertSame(['ok' => false, 'error' => ReaderMessage::DATABASE_BUSY], self::json($response));
    }

    /**
     * @param list<string> $refusals
     * @param list<string> $hazards
     */
    private static function preview(array $refusals, array $hazards = []): MediaLocationMovePreview
    {
        $move = MediaLocationMove::fromInput('/srv/library/media', 'Z:')->getValue();

        return new MediaLocationMovePreview(
            $move,
            ['/srv/library/media/Movies', '/srv/library/media/TV'],
            ['media_files.file_path' => 704342, 'media_titles.title_path' => 9876, 'library_paths.path' => 2, 'staged_outputs.source_path' => 0],
            400,
            395,
            ['Z:/TV/Show/missing.mkv'],
            $refusals,
            $hazards,
            [
                new MediaLocationSettingChange(MediaLocationSettingChangeKind::SettingMoved, 'trash_dir', to: 'Z:/Trash'),
                new MediaLocationSettingChange(MediaLocationSettingChangeKind::MappingAdded, 'Sonarr Main', '/srv/library/media', to: 'Z:'),
                new MediaLocationSettingChange(MediaLocationSettingChangeKind::MappingAdded, 'Emby', '/srv/library/media', to: 'Z:'),
            ],
            ['Emby'],
        );
    }

    private static function pairRequest(string $old, string $new): Request
    {
        return new Request('POST', '/settings/libraries/media-location/preview', [], [], ['old_prefix' => $old, 'new_prefix' => $new]);
    }

    private function controller(?MediaLocationMover $mover = null, ?TaskHandler $taskHandler = null): MediaLocationController
    {
        $logger = new SpyLogger();
        $registry = self::createStub(TaskRegistry::class);
        $registry->method('keyFor')->willReturnCallback(
            static fn(string $class): string => $class === ChangeMediaLocationSystemTask::class ? self::TASK_KEY : '',
        );

        return new MediaLocationController(
            $mover ?? self::createStub(MediaLocationMover::class),
            $taskHandler ?? self::createStub(TaskHandler::class),
            $registry,
            new CheckedViewRenderer(__DIR__ . '/../../../../src/Web/Views'),
            new ResultHandler($logger),
            $logger,
        );
    }

    /** @return array<string, mixed> */
    private static function json(Response $response): array
    {
        $decoded = json_decode($response->getBody(), true);
        self::assertIsArray($decoded);

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }
}
