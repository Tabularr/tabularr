<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Connections\Servarr\Services\ServarrReleaseEditor;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileRepository;
use App\Library\Files\MediaFileScopeRepository;
use App\Library\Paths\TitlePathResolver;
use App\Library\Release\MediaFileReleaseRepository;
use App\Library\Release\ReleaseFacts;
use App\Library\Release\ReleaseFactsParser;
use App\MediaManager\Models\MediaManagerReleaseSelection;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use App\Tasks\User\Rename\MediaManagerRenameLauncher;
use App\Web\Controllers\ReleaseInfoController;
use App\Web\Http\Request;
use App\Web\Security\CsrfService;
use App\Web\Services\MixedEditSelectionResolver;
use App\Web\Services\PathActionPlanBuilder;
use App\Web\Services\ReleaseEditService;
use App\Web\Services\ReleaseEditStateFactory;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Fixtures\ReleaseEditFixtureFactory;
use Tests\Support\Files\UnreadableMediaFiles;
use Tests\Support\MediaManager\MediaManagerPorts;
use Tests\Support\Temp\CreatesTemporaryDirectories;

#[AllowMockObjectsWithoutExpectations]
final class ReleaseInfoControllerTest extends TestCase
{
    use UnreadableMediaFiles;
    use CreatesTemporaryDirectories;
    /** @var Stub&MediaFileRepository */
    private MediaFileRepository $mediaFileRepository;
    /** @var Stub&MediaFileScopeRepository */
    private MediaFileScopeRepository $mediaFileScopeRepository;
    /** @var MockObject&MediaFileReleaseRepository */
    private MediaFileReleaseRepository $releaseRepository;
    /** @var Stub&TitlePathResolver */
    private TitlePathResolver $titlePathResolver;
    /** @var Stub&CsrfService */
    private CsrfService $csrfService;
    /** @var MockObject&ViewRenderer */
    private ViewRenderer $viewRenderer;
    private ReleaseInfoController $controller;
    private MediaManagerRenameLauncher&MockObject $renameLauncher;
    private ServarrReleaseEditor&Stub $remote;
    /** @var list<MediaManagerReleaseSelection> */
    private array $remoteSelections = [];

    /** @var array{template: string, data: array<string, mixed>}|null */
    private ?array $rendered = null;

    protected function setUp(): void
    {
        $this->mediaFileRepository = self::createStub(MediaFileRepository::class);
        $this->mediaFileScopeRepository = self::createStub(MediaFileScopeRepository::class);
        $this->releaseRepository = $this->createMock(MediaFileReleaseRepository::class);
        $this->titlePathResolver = self::createStub(TitlePathResolver::class);
        $this->csrfService = self::createStub(CsrfService::class);
        $this->csrfService->method('ensureSessionToken')->willReturn('csrf-token');
        $this->viewRenderer = $this->createMock(ViewRenderer::class);
        $this->renameLauncher = $this->createMock(MediaManagerRenameLauncher::class);
        $this->viewRenderer->method('render')->willReturnCallback(
            function (string $template, array $data): string {
                /** @var array<string, mixed> $data */
                $this->rendered = ['template' => $template, 'data' => $data];

                return '<form id="release-info-form"></form>';
            },
        );

        $remote = self::createStub(ServarrReleaseEditor::class);
        $this->remote = $remote;
        $remote->method('inspect')->willReturnCallback(fn(): MediaManagerReleaseSelection => array_shift($this->remoteSelections) ?? new MediaManagerReleaseSelection());
        $this->controller = new ReleaseInfoController(
            $this->mediaFileRepository,
            $this->mediaFileScopeRepository,
            new ReleaseEditService(
                $this->releaseRepository,
                new ReleaseFactsParser(),
                MediaManagerPorts::servarrReleases($remote, MediaManagerPorts::sonarrRows(self::createStub(MediaManagerSatelliteRepository::class))),
                self::createStub(ResultHandler::class),
                new ReleaseEditStateFactory(),
            ),
            $this->titlePathResolver,
            new MixedEditSelectionResolver($this->mediaFileScopeRepository, $this->titlePathResolver),
            $this->csrfService,
            $this->viewRenderer,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            $this->renameLauncher,
        );
    }

    public function testDialogPartialReportsNoFilesWhenSelectionEmpty(): void
    {
        $response = $this->controller->dialogPartial(new Request('GET', '/x'));

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('No files selected.', $response->getBody());
        self::assertNull($this->rendered);
    }

    /**
     * A file read the database did not answer is not a file the library lost, so Release Info
     * says the database did not answer and shows no fields to save.
     */
    public function testReleaseInfoWhoseFileReadFailsSaysTheDatabaseDidNotAnswer(): void
    {
        $unreadable = $this->unreadableMediaFiles($this->createTemporaryDirectory('unreadable'));
        $this->mediaFileRepository->method('findLiveFilePathsByIds')->willReturnCallback(
            static fn(array $ids): mixed => $unreadable->findLiveFilePathsByIds(array_values(array_filter($ids, is_int(...)))),
        );

        $response = $this->controller->dialogPartial(new Request('GET', '/x', ['file_ids' => ['1', '2']]));

        self::assertSame([true, null], [str_contains($response->getBody(), PathActionPlanBuilder::DATABASE_SILENT), $this->rendered]);
    }

    public function testDialogPartialReportsErrorWhenFolderOutsideTitleTree(): void
    {
        $this->titlePathResolver->method('isTitleOrBelowPath')->willReturn(false);

        $response = $this->controller->dialogPartial(
            new Request('GET', '/x', ['folder_path' => '/random']),
        );

        self::assertStringContainsString('title folder', $response->getBody());
        self::assertNull($this->rendered);
    }

    /** A folder read that fails says the database did not answer, rather than opening on no file. */
    public function testDialogPartialSaysTheDatabaseDidNotAnswerWhenTheFolderReadFails(): void
    {
        $this->titlePathResolver->method('isTitleOrBelowPath')->willReturn(true);
        $this->mediaFileScopeRepository->method('findLiveFileIdsByFolderPath')->willReturn(Result::databaseFailure('database is locked'));

        $response = $this->controller->dialogPartial(new Request('GET', '/x', ['folder_path' => '/lib/Title']));

        self::assertStringContainsString(\App\Web\Services\PathActionPlanBuilder::DATABASE_SILENT, $response->getBody());
        self::assertNull($this->rendered);
    }

    public function testDialogPartialShowsASharedGroupAndMarksAMixedSource(): void
    {
        $this->mediaFileRepository->method('findLiveFilePathsByIds')->willReturn(Result::successWithArray([
            1 => '/media/a.mkv',
            2 => '/media/b.mkv',
        ]));
        $this->releaseRepository->method('findByMediaFileIds')->willReturn(Result::successWithArray([
            1 => [
                'facts' => new ReleaseFacts('webdl', 1080, 'WEBDL-1080p', null, 'LAZY', null, false, false, null),
                'parsed_from' => 'a.mkv',
            ],
            2 => [
                'facts' => new ReleaseFacts('dvd', 1080, 'DVD-1080p', null, 'LAZY', null, false, false, null),
                'parsed_from' => 'b.mkv',
            ],
        ]));

        $this->controller->dialogPartial(
            new Request('GET', '/x', ['file_ids' => ['1', '2']]),
        );

        self::assertSame('partials/ctx-dialog-release-info.php', $this->rendered['template'] ?? null);
        $data = $this->rendered['data'] ?? [];
        self::assertSame('2 files selected', $data['heading'] ?? null);
        self::assertSame(['/media/a.mkv', '/media/b.mkv'], $data['filePaths'] ?? null);
        $fields = $data['fields'] ?? null;
        self::assertIsArray($fields);
        $source = $fields['source'] ?? null;
        $group = $fields['release_group'] ?? null;
        self::assertIsArray($source);
        self::assertIsArray($group);
        self::assertTrue((bool) ($source['mixed'] ?? false));
        self::assertFalse((bool) ($group['mixed'] ?? true));
        self::assertSame('LAZY', $group['value'] ?? null);
    }

    /** Sonarr's and Radarr's spellings of one remux are one quality, even with no file verified. */
    public function testTheTwoRemuxSpellingsShowOneQualityWithNoMediaManagerTarget(): void
    {
        $this->mediaFileRepository->method('findLiveFilePathsByIds')->willReturn(Result::successWithArray([
            1 => '/media/a.mkv',
            2 => '/media/b.mkv',
        ]));
        $this->releaseRepository->method('findByMediaFileIds')->willReturn(Result::successWithArray([
            1 => [
                'facts' => new ReleaseFacts('remux', 1080, 'Bluray-1080p Remux', null, null, null, false, false, null),
                'parsed_from' => 'a.mkv',
            ],
            2 => [
                'facts' => new ReleaseFacts('remux', 1080, 'Remux-1080p', null, null, null, false, false, null),
                'parsed_from' => 'b.mkv',
            ],
        ]));

        $this->controller->dialogPartial(new Request('GET', '/x', ['file_ids' => ['1', '2']]));

        $data = $this->rendered['data'] ?? [];
        self::assertSame(0, $data['remoteCount'] ?? null);
        $fields = $data['fields'] ?? null;
        self::assertIsArray($fields);
        self::assertSame(['mixed' => false, 'value' => 'Bluray-1080p Remux'], $fields['quality_name'] ?? null);
    }

    public function testDialogPartialIncludesFilesUnderSelectedFolders(): void
    {
        $this->titlePathResolver->method('isTitleOrBelowPath')->willReturn(true);
        $this->mediaFileScopeRepository->method('streamLiveFilesByIds')
            ->willReturnCallback(static function (array $ids, callable $onFile): bool {
                $onFile(1, '/media/Other/movie.mkv');

                return true;
            });
        $this->mediaFileScopeRepository->method('streamLiveFilesByFolderPaths')
            ->willReturnCallback(static function (array $folders, callable $onFile): bool {
                self::assertSame(['/media/Show'], $folders);
                $onFile(2, '/media/Show/episode.mkv');

                return true;
            });
        $this->mediaFileRepository->method('findLiveFilePathsByIds')
            ->willReturnCallback(static fn(array $ids): Result => Result::successWithArray((static function (array $ids): array {
                self::assertSame([1, 2], $ids);

                return [1 => '/media/Other/movie.mkv', 2 => '/media/Show/episode.mkv'];
            })($ids)));
        $this->releaseRepository->method('findByMediaFileIds')->willReturn(Result::successWithArray([]));

        $this->controller->dialogPartial(new Request('GET', '/x', [
            'file_ids' => ['1'],
            'folder_paths' => ['/media/Show'],
        ]));

        self::assertSame('2 files selected', $this->rendered['data']['heading'] ?? null);
    }

    public function testPostWritesOnlyChangedFieldsAndStampsEditedAt(): void
    {
        $this->mediaFileRepository->method('findLiveFilePathsByIds')->willReturn(Result::successWithArray([
            1 => '/media/Show.WEBDL-LAZY.mkv',
        ]));
        $this->releaseRepository->method('findByMediaFileIds')->willReturn(Result::successWithArray([
            1 => [
                'facts' => new ReleaseFacts('webdl', 1080, 'WEBDL-1080p', null, 'LAZY', null, false, false, null),
                'parsed_from' => 'Show.WEBDL-LAZY.mkv',
            ],
        ]));
        $this->releaseRepository->expects($this->once())
            ->method('saveEdited')
            ->with(
                self::callback(function (array $updates): bool {
                    self::assertCount(1, $updates);
                    $facts = $this->factsFromUpdate($updates[0] ?? null);
                    self::assertSame('FOO', $facts->releaseGroup);
                    self::assertSame('webdl', $facts->source);

                    return true;
                }),
                self::isString(),
            )
            ->willReturn(Result::successWithInt(1));

        $response = $this->controller->dialogPost(new Request(
            'POST',
            '/x',
            [],
            [],
            [
                'file_ids' => ['1'],
                'changed' => ['release_group'],
                'release_group' => 'FOO',
            ],
        ));

        self::assertSame('', $response->getBody());
        $trigger = $response->getHeaders()['HX-Trigger-After-Swap'] ?? '';
        self::assertStringContainsString('ctx:releaseEdited', $trigger);
        self::assertStringContainsString('"count":1', $trigger);
    }

    /**
     * A file the backfill has not reached has no row yet. Writing the patch on top of
     * ReleaseFacts::empty() stores `edited_at`, and the backfill task skips an edited
     * row, so every fact the user did not type stays null for good.
     */
    public function testPostParsesTheFilenameBeforeApplyingThePatchToAFileWithNoRow(): void
    {
        $this->mediaFileRepository->method('findLiveFilePathsByIds')->willReturn(Result::successWithArray([
            1 => '/media/Show.S01E01.1080p.WEB-DL.DDP5.1.H.264-LAZY.mkv',
        ]));
        $this->releaseRepository->method('findByMediaFileIds')->willReturn(Result::successWithArray([]));
        $this->releaseRepository->expects($this->once())
            ->method('saveEdited')
            ->with(
                self::callback(function (array $updates): bool {
                    self::assertCount(1, $updates);
                    $facts = $this->factsFromUpdate($updates[0] ?? null);
                    self::assertSame('FOO', $facts->releaseGroup, 'the patch is applied');
                    self::assertSame('webdl', $facts->source, 'the filename is parsed first');
                    self::assertSame(1080, $facts->resolution);
                    self::assertSame('WEBDL-1080p', $facts->qualityName);

                    return true;
                }),
                self::isString(),
            )
            ->willReturn(Result::successWithInt(1));

        $this->controller->dialogPost(new Request(
            'POST',
            '/x',
            [],
            [],
            [
                'file_ids' => ['1'],
                'changed' => ['release_group'],
                'release_group' => 'FOO',
            ],
        ));
    }

    /** The dialog shows the same facts the save keeps, rather than blank fields. */
    public function testDialogShowsParsedFactsForAFileWithNoRowYet(): void
    {
        $this->mediaFileRepository->method('findLiveFilePathsByIds')->willReturn(Result::successWithArray([
            1 => '/media/Show.S01E01.1080p.WEB-DL.DDP5.1.H.264-LAZY.mkv',
        ]));
        $this->releaseRepository->method('findByMediaFileIds')->willReturn(Result::successWithArray([]));

        $this->controller->dialogPartial(new Request('GET', '/x', ['file_ids' => ['1']]));

        $fields = $this->rendered['data']['fields'] ?? null;
        self::assertIsArray($fields);
        $source = $fields['source'] ?? null;
        $group = $fields['release_group'] ?? null;
        self::assertIsArray($source);
        self::assertIsArray($group);
        self::assertSame('webdl', $source['value'] ?? null);
        self::assertSame('LAZY', $group['value'] ?? null);
    }

    public function testPostClearsAFieldWhenThePostedValueIsEmpty(): void
    {
        $this->mediaFileRepository->method('findLiveFilePathsByIds')->willReturn(Result::successWithArray([
            1 => '/media/Show.mkv',
        ]));
        $this->releaseRepository->method('findByMediaFileIds')->willReturn(Result::successWithArray([
            1 => [
                'facts' => new ReleaseFacts('webdl', null, null, null, 'LAZY', null, false, false, null),
                'parsed_from' => 'Show.mkv',
            ],
        ]));
        $this->releaseRepository->expects($this->once())
            ->method('saveEdited')
            ->with(self::callback(function (array $updates): bool {
                $facts = $this->factsFromUpdate($updates[0] ?? null);
                self::assertNull($facts->releaseGroup);

                return true;
            }))
            ->willReturn(Result::successWithInt(1));

        $this->controller->dialogPost(new Request(
            'POST',
            '/x',
            [],
            [],
            [
                'file_ids' => ['1'],
                'changed' => ['release_group'],
                'release_group' => '',
            ],
        ));
    }

    public function testPostLeavesUnchangedMixedFieldsAlone(): void
    {
        $this->mediaFileRepository->method('findLiveFilePathsByIds')->willReturn(Result::successWithArray([
            1 => '/media/a.mkv',
            2 => '/media/b.mkv',
        ]));
        $this->releaseRepository->method('findByMediaFileIds')->willReturn(Result::successWithArray([
            1 => [
                'facts' => new ReleaseFacts('webdl', null, null, null, 'LAZY', null, false, false, null),
                'parsed_from' => 'a.mkv',
            ],
            2 => [
                'facts' => new ReleaseFacts('dvd', null, null, null, 'FOO', null, false, false, null),
                'parsed_from' => 'b.mkv',
            ],
        ]));
        $this->releaseRepository->expects($this->once())
            ->method('saveEdited')
            ->with(self::callback(function (array $updates): bool {
                self::assertCount(2, $updates);
                $first = $this->factsFromUpdate($updates[0] ?? null);
                $second = $this->factsFromUpdate($updates[1] ?? null);
                self::assertSame('LAZY', $first->releaseGroup);
                self::assertSame('FOO', $second->releaseGroup);
                self::assertTrue($first->proper);
                self::assertTrue($second->proper);

                return true;
            }))
            ->willReturn(Result::successWithInt(2));

        $this->controller->dialogPost(new Request(
            'POST',
            '/x',
            [],
            [],
            [
                'file_ids' => ['1', '2'],
                'changed' => ['proper'],
                'proper' => '1',
            ],
        ));
    }

    private function factsFromUpdate(mixed $update): ReleaseFacts
    {
        self::assertIsArray($update);
        $facts = $update['facts'] ?? null;
        self::assertInstanceOf(ReleaseFacts::class, $facts);

        return $facts;
    }

    public function testRemoteCheckboxDefaultsOnForConnectedFilesAndOffWithoutMatches(): void
    {
        $this->mediaFileRepository->method('findLiveFilePathsByIds')->willReturn(Result::successWithArray([1 => '/media/1.mkv']));
        $this->releaseRepository->method('findByMediaFileIds')->willReturn(Result::successWithArray([]));
        $this->remoteSelections = [new MediaManagerReleaseSelection([1 => ReleaseEditFixtureFactory::target()], [], [1]), new MediaManagerReleaseSelection()];
        $request = new Request('GET', '/x', ['file_ids' => ['1']]);
        $this->controller->dialogPartial($request);
        self::assertNotNull($this->rendered);
        self::assertSame(1, $this->rendered['data']['connectedCount']);
        self::assertTrue($this->rendered['data']['updateRemote']);
        $this->controller->dialogPartial($request);
        self::assertNotNull($this->rendered);
        self::assertSame(0, $this->rendered['data']['connectedCount']);
    }

    public function testARemoteEditWithRenameCheckedQueuesTheRenameOfTheEditedFiles(): void
    {
        $this->givenOneSonarrFileAcceptsTheEdit();
        $this->renameLauncher->expects(self::once())->method('launchAfterRecordEdit')
            ->with(['/media/1.mkv'])
            ->willReturn(Result::successWithArray(['job_id' => 4]));

        $response = $this->controller->dialogPost(new Request('POST', '/x', [], [], ['file_ids' => ['1'],
            'changed' => ['release_group'], 'release_group' => 'NEW', 'update_remote' => '1', 'rename_in_media_manager' => '1']));

        self::assertStringContainsString('"renameQueued":true', $response->getHeaders()['HX-Trigger-After-Swap'] ?? '');
    }

    /** A refused rename keeps the dialog open on what was saved, says why, and refreshes the table. */
    public function testARefusedRenameSaysWhyInTheDialog(): void
    {
        $this->givenOneSonarrFileAcceptsTheEdit();
        $this->renameLauncher->method('launchAfterRecordEdit')
            ->willReturn(Result::invalidArgumentFailure('Rename Files in Media Manager is turned off while Library Access is Read Only.'));

        $response = $this->controller->dialogPost(new Request('POST', '/x', [], [], ['file_ids' => ['1'],
            'changed' => ['release_group'], 'release_group' => 'NEW', 'update_remote' => '1', 'rename_in_media_manager' => '1']));

        self::assertNotNull($this->rendered);
        self::assertSame(
            'Release info was saved, but the rename was not queued. Rename Files in Media Manager is turned off while Library Access is Read Only.',
            $this->rendered['data']['errorMessage'],
        );
        self::assertSame(['release_group'], $this->rendered['data']['dirtyFields'], 'Save asks for the rename again.');
        self::assertTrue($this->rendered['data']['renameInMediaManager']);
        self::assertStringContainsString('"renameQueued":false', $response->getHeaders()['HX-Trigger-After-Swap'] ?? '');
    }

    public function testARemoteEditWithRenameUncheckedQueuesNothing(): void
    {
        $this->givenOneSonarrFileAcceptsTheEdit();
        $this->renameLauncher->expects(self::never())->method('launchAfterRecordEdit');

        $response = $this->controller->dialogPost(new Request('POST', '/x', [], [], ['file_ids' => ['1'],
            'changed' => ['release_group'], 'release_group' => 'NEW', 'update_remote' => '1']));

        self::assertStringContainsString('"renameQueued":false', $response->getHeaders()['HX-Trigger-After-Swap'] ?? '');
    }

    private function givenOneSonarrFileAcceptsTheEdit(): void
    {
        $this->mediaFileRepository->method('findLiveFilePathsByIds')->willReturn(Result::successWithArray([1 => '/media/1.mkv']));
        $this->releaseRepository->method('findByMediaFileIds')->willReturn(Result::successWithArray([]));
        $this->releaseRepository->method('saveEdited')->willReturn(Result::successWithInt(1));
        $this->remoteSelections = [new MediaManagerReleaseSelection([1 => ReleaseEditFixtureFactory::target()], [], [1])];
        $this->remote->method('update')->willReturn(['updated' => [1], 'failed' => []]);
    }

    /** The files Sonarr or Radarr took are renamed, and Retry Update is left with the failed ones alone. */
    public function testAPartialFailureRenamesTheFilesThatWereUpdatedAndSaysSo(): void
    {
        $this->mediaFileRepository->method('findLiveFilePathsByIds')->willReturnCallback(static fn(array $ids): Result => Result::successWithArray((static function (array $ids): array {
            /** @var list<int> $ids */
            return array_intersect_key([1 => '/media/1.mkv', 2 => '/media/2.mkv'], array_flip($ids));
        })($ids)));
        $this->releaseRepository->method('findByMediaFileIds')->willReturn(Result::successWithArray([]));
        $this->releaseRepository->method('saveEdited')->willReturn(Result::successWithInt(2));
        $this->remoteSelections = [
            new MediaManagerReleaseSelection([1 => ReleaseEditFixtureFactory::target(), 2 => ReleaseEditFixtureFactory::target('radarr', 2)], [], [1, 2]),
            new MediaManagerReleaseSelection([2 => ReleaseEditFixtureFactory::target('radarr', 2)], [], [2])];
        $this->remote->method('update')->willReturn(['updated' => [1], 'failed' => [2 => 'Radarr is offline.']]);
        $this->renameLauncher->expects(self::once())->method('launchAfterRecordEdit')
            ->with(['/media/1.mkv'])
            ->willReturn(Result::successWithArray(['job_id' => 4]));

        $response = $this->controller->dialogPost(new Request('POST', '/x', [], [], ['file_ids' => ['1', '2'],
            'changed' => ['release_group'], 'release_group' => 'NEW', 'update_remote' => '1', 'rename_in_media_manager' => '1']));

        self::assertNotNull($this->rendered);
        self::assertSame(
            NameMark::fromStars('Local release info was saved. 1 file was updated in Sonarr or Radarr. Radarr is offline. *Retry Update* applies only to the files that failed.'),
            $this->rendered['data']['errorMessage'],
        );
        self::assertStringContainsString('"remoteUpdated":1', $response->getHeaders()['HX-Trigger-After-Swap'] ?? '');
        self::assertStringContainsString('"renameQueued":true', $response->getHeaders()['HX-Trigger-After-Swap'] ?? '');
    }

    public function testPartialFailureRetainsEnteredValuesAndRetriesOnlyFailedFiles(): void
    {
        $this->mediaFileRepository->method('findLiveFilePathsByIds')->willReturnCallback(static fn(array $ids): Result => Result::successWithArray((static function (array $ids): array {
            /** @var list<int> $ids */
            return array_intersect_key([1 => '/media/1.mkv', 2 => '/media/2.mkv'], array_flip($ids));
        })($ids)));
        $this->releaseRepository->method('findByMediaFileIds')->willReturn(Result::successWithArray([]));
        // The second save releases the override on the file the remote accepted.
        $this->releaseRepository->expects(self::exactly(2))->method('saveEdited')->willReturn(Result::successWithInt(2));
        $this->remoteSelections = [
            new MediaManagerReleaseSelection([1 => ReleaseEditFixtureFactory::target(), 2 => ReleaseEditFixtureFactory::target('radarr', 2)], [], [1, 2]),
            new MediaManagerReleaseSelection([2 => ReleaseEditFixtureFactory::target('radarr', 2)], [], [2])];
        $this->remote->method('update')->willReturn(['updated' => [1], 'failed' => [2 => 'offline']]);
        $this->controller->dialogPost(new Request('POST', '/x', [], [], ['file_ids' => ['1', '2'],
            'changed' => ['release_group', 'notes'], 'release_group' => 'NEW', 'notes' => 'keep', 'update_remote' => '1']));
        self::assertNotNull($this->rendered);
        /** @var array{fileIds: list<int>, retry: bool, dirtyFields: list<string>, fields: array<string, array{value: mixed}>} $data */
        $data = $this->rendered['data'];
        self::assertSame([2], $data['fileIds']);
        self::assertTrue($data['retry']);
        self::assertSame(['release_group', 'notes'], $data['dirtyFields']);
        self::assertSame('NEW', $data['fields']['release_group']['value']);
        self::assertSame('keep', $data['fields']['notes']['value']);
    }
}
