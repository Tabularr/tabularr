<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Connections\Servarr\Services\ServarrReleaseEditor;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Release\MediaFileReleaseRepository;
use App\Library\Release\ReleaseFacts;
use App\Library\Release\ReleaseFactsParser;
use App\MediaManager\Models\MediaManagerReleaseSelection;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use App\Web\Services\ReleaseEditService;
use App\Web\Services\ReleaseEditState;
use App\Web\Services\ReleaseEditStateFactory;
use PHPUnit\Framework\TestCase;
use Tests\Fixtures\ReleaseEditFixtureFactory;
use Tests\Support\MediaManager\MediaManagerPorts;

final class ReleaseEditServiceTest extends TestCase
{
    public function testEffectiveValuesUseExplicitLocalClearsBeforeRemoteAndKeepNotes(): void
    {
        $local = ReleaseEditFixtureFactory::local()->withChanged(['release_group' => null, 'notes' => 'Keep this']);
        $state = $this->state([1 => $local]);
        $facts = $state->effective(1);
        self::assertNull($facts->releaseGroup);
        self::assertSame('Bluray-1080p Remux', $facts->qualityName);
        self::assertSame('nf', $facts->streamingService);
        self::assertSame('Keep this', $facts->notes);
    }

    public function testBulkGroupEditPreservesPerFileQualityAndRevisions(): void
    {
        $repository = $this->createMock(MediaFileReleaseRepository::class);
        $remote = $this->createMock(ServarrReleaseEditor::class);
        $state = $this->state([1 => ReleaseEditFixtureFactory::local(), 2 => ReleaseEditFixtureFactory::local()]);
        $saves = [];
        $repository->expects(self::exactly(2))->method('saveEdited')->willReturnCallback(function (array $updates) use (&$saves): Result {
            /** @var list<array{media_file_id: int, facts: ReleaseFacts, parsed_from: string}> $updates */
            $saves[] = $updates;
            return Result::successWithInt(count($updates));
        });
        $remote->expects(self::once())->method('update')->willReturnCallback(function ($selection, array $payloads): array {
            self::assertSame([1 => ['releaseGroup' => 'NEW'], 2 => ['releaseGroup' => 'NEW']], $payloads);
            return ['updated' => [1], 'failed' => [2 => 'offline']];
        });
        $outcome = $this->service($repository, $remote)->save($state, ['release_group' => 'NEW'], [], true)->getValue();
        self::assertSame(2, $outcome->saved);
        self::assertSame(1, $outcome->remoteUpdated);
        self::assertSame([2 => 'offline'], $outcome->failed);
        [$local, $released] = $saves;
        self::assertSame(['REMOTE-1', 'REMOTE-2'], array_map(static fn(array $u): ?string => $u['facts']->notes, $local));
        self::assertSame([false, true], array_map(static fn(array $u): bool => $u['facts']->repack, $local));
        self::assertSame([true, true], array_map(static fn(array $u): bool => in_array('release_group', $u['facts']->overrides, true), $local));
        // Only the file the remote accepted gives up its override, so the failed file keeps its local value.
        self::assertSame([1], array_column($released, 'media_file_id'));
        self::assertSame('NEW', $released[0]['facts']->releaseGroup);
        self::assertNotContains('release_group', $released[0]['facts']->overrides);
    }

    public function testLocalOnlyAndNotesNeverSendRemoteChanges(): void
    {
        $repository = $this->createMock(MediaFileReleaseRepository::class);
        $repository->expects(self::exactly(2))->method('saveEdited')->willReturn(Result::successWithInt(1));
        $remote = $this->createMock(ServarrReleaseEditor::class);
        $remote->expects(self::once())->method('update')->with(self::anything(), [1 => []])->willReturn(['updated' => [], 'failed' => []]);
        $service = $this->service($repository, $remote);
        $state = $this->state([1 => ReleaseEditFixtureFactory::local()]);
        self::assertSame(1, $service->save($state, ['notes' => 'local'], [], true)->getValue()->localOnly);
        self::assertSame(1, $service->save($state, ['release_group' => 'local'], [], false)->getValue()->localOnly);
    }

    public function testResetRemovesOverrideAndDoesNotPushItBackToRemote(): void
    {
        $repository = $this->createMock(MediaFileReleaseRepository::class);
        $remote = $this->createMock(ServarrReleaseEditor::class);
        $repository->expects(self::once())->method('saveEdited')->willReturnCallback(function (array $updates): Result {
            /** @var list<array{media_file_id: int, facts: ReleaseFacts, parsed_from: string}> $updates */
            self::assertSame('REMOTE-1', $updates[0]['facts']->releaseGroup);
            self::assertNotContains('release_group', $updates[0]['facts']->overrides);
            self::assertSame('keep', $updates[0]['facts']->notes);
            return Result::successWithInt(1);
        });
        $remote->expects(self::once())->method('update')->with(self::anything(), [1 => []])->willReturn(['updated' => [], 'failed' => []]);
        $state = $this->state([1 => ReleaseEditFixtureFactory::local()->withChanged(['release_group' => 'local', 'notes' => 'keep'])]);
        self::assertTrue($this->service($repository, $remote)->save($state, [], ['release_group'], true)->isSuccess());
    }

    public function testOfflineConnectedFileSavesLocallyAndReportsRetryableFailure(): void
    {
        $repository = $this->createMock(MediaFileReleaseRepository::class);
        $repository->expects(self::once())->method('saveEdited')->willReturn(Result::successWithInt(1));
        $remote = $this->createStub(ServarrReleaseEditor::class);
        $remote->method('update')->willReturn(['updated' => [], 'failed' => []]);
        $state = new ReleaseEditState(
            [1 => '/media/1.mkv'],
            [1 => ['facts' => ReleaseEditFixtureFactory::local(), 'parsed_from' => '1.mkv']],
            new MediaManagerReleaseSelection([], [1 => 'offline'], [1]),
        );
        $outcome = $this->service($repository, $remote)->save($state, ['release_group' => 'NEW'], [], true)->getValue();
        self::assertSame([1 => 'offline'], $outcome->failed);
    }

    public function testInvalidRemoteQualityPreventsBothLocalAndRemoteWrites(): void
    {
        $repository = $this->createMock(MediaFileReleaseRepository::class);
        $repository->expects(self::never())->method('saveEdited');
        $remote = $this->createMock(ServarrReleaseEditor::class);
        $remote->expects(self::never())->method('update');
        self::assertTrue($this->service($repository, $remote)->save(
            $this->state([1 => ReleaseEditFixtureFactory::local()]),
            ['quality_name' => 'invented'],
            [],
            true,
        )->isFailure());
    }

    private function service(MediaFileReleaseRepository $repository, ServarrReleaseEditor $remote): ReleaseEditService
    {
        return new ReleaseEditService(
            $repository,
            new ReleaseFactsParser(),
            MediaManagerPorts::servarrReleases($remote, MediaManagerPorts::sonarrRows(self::createStub(MediaManagerSatelliteRepository::class))),
            self::createStub(ResultHandler::class),
            new ReleaseEditStateFactory(),
        );
    }

    public function testLoadRetainsStoredFactsAndParsesOnlyMissingFiles(): void
    {
        $facts = ReleaseEditFixtureFactory::local();
        $repository = $this->createMock(MediaFileReleaseRepository::class);
        $repository->expects(self::once())->method('findByMediaFileIds')->with([1, 2])
            ->willReturn(Result::successWithArray([1 => ['facts' => $facts, 'parsed_from' => 'stored.mkv']]));
        $remote = $this->createMock(ServarrReleaseEditor::class);
        $selection = new MediaManagerReleaseSelection();
        $paths = [1 => '/media/one.mkv', 2 => '/media/Movie.1080p.WEB-DL-GROUP.mkv'];
        $remote->expects(self::once())->method('inspect')->with($paths)->willReturn($selection);

        $result = $this->service($repository, $remote)->load($paths);
        self::assertTrue($result->isSuccess());
        $state = $result->getValue();
        self::assertSame($paths, $state->paths);
        self::assertEquals($selection, $state->remote);
        self::assertSame($facts, $state->local[1]['facts']);
        self::assertSame('stored.mkv', $state->local[1]['parsed_from']);
        self::assertSame('Movie.1080p.WEB-DL-GROUP.mkv', $state->local[2]['parsed_from']);
        self::assertSame(1080, $state->effective(2)->resolution);
    }

    public function testLoadFailureDoesNotInspectRemoteFiles(): void
    {
        $repository = self::createStub(MediaFileReleaseRepository::class);
        $failure = Result::databaseFailure('Read unavailable');
        $repository->method('findByMediaFileIds')->willReturn($failure);
        $remote = $this->createMock(ServarrReleaseEditor::class);
        $remote->expects(self::never())->method('inspect');

        self::assertSame($failure, $this->service($repository, $remote)->load([1 => '/media/one.mkv']));
    }

    public function testEmptyEditReturnsZeroCountsWithoutWrites(): void
    {
        $repository = $this->createMock(MediaFileReleaseRepository::class);
        $repository->expects(self::never())->method('saveEdited');
        $remote = $this->createMock(ServarrReleaseEditor::class);
        $remote->expects(self::never())->method('update');
        $result = $this->service($repository, $remote)->save($this->state([1 => ReleaseEditFixtureFactory::local()]), [], [], true);

        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertSame([0, 0, 0, []], [$outcome->saved, $outcome->remoteUpdated, $outcome->localOnly, $outcome->failed]);
    }

    public function testFailedLocalSavePreventsRemoteUpdates(): void
    {
        $repository = self::createStub(MediaFileReleaseRepository::class);
        $failure = Result::databaseFailure('Save unavailable');
        $repository->method('saveEdited')->willReturn($failure);
        $remote = $this->createMock(ServarrReleaseEditor::class);
        $remote->expects(self::never())->method('update');

        self::assertSame($failure, $this->service($repository, $remote)->save($this->state([1 => ReleaseEditFixtureFactory::local()]), ['release_group' => 'NEW'], [], true));
    }

    public function testResetWinsOverAPatchAndPreservesTheRecordedFilename(): void
    {
        $repository = $this->createMock(MediaFileReleaseRepository::class);
        $repository->expects(self::once())->method('saveEdited')->willReturnCallback(static function (array $updates): Result {
            /** @var list<array{media_file_id: int, facts: ReleaseFacts, parsed_from: string}> $updates */
            self::assertSame('REMOTE-1', $updates[0]['facts']->releaseGroup);
            self::assertNotContains('release_group', $updates[0]['facts']->overrides);
            self::assertSame('recorded-name.mkv', $updates[0]['parsed_from']);
            return Result::successWithInt(1);
        });
        $remote = $this->createMock(ServarrReleaseEditor::class);
        $remote->expects(self::never())->method('update');
        $original = $this->state([1 => ReleaseEditFixtureFactory::local()]);
        $local = [1 => ['facts' => $original->local[1]['facts'], 'parsed_from' => 'recorded-name.mkv']];
        $state = new ReleaseEditState($original->paths, $local, $original->remote);

        self::assertTrue($this->service($repository, $remote)->save($state, ['release_group' => 'discarded'], ['release_group'], false)->isSuccess());
    }

    public function testSeveralRemoteNotesEditsCountAsLocalOnlyAndKeepOverrides(): void
    {
        $repository = self::createStub(MediaFileReleaseRepository::class);
        $repository->method('saveEdited')->willReturn(Result::successWithInt(2));
        $remote = self::createStub(ServarrReleaseEditor::class);
        $remote->method('update')->willReturn(['updated' => [], 'failed' => []]);
        $result = $this->service($repository, $remote)->save($this->state([1 => ReleaseEditFixtureFactory::local(), 2 => ReleaseEditFixtureFactory::local()]), ['notes' => 'local'], [], true);

        self::assertTrue($result->isSuccess());
        self::assertSame(2, $result->getValue()->localOnly);
        self::assertSame([], $result->getValue()->failed);
        self::assertSame(['notes'], $this->state([1 => ReleaseEditFixtureFactory::local()])->effective(1)->overrides);
    }

    public function testLocalQualityWithoutARemoteTargetDoesNotRefuseTheEdit(): void
    {
        $repository = self::createStub(MediaFileReleaseRepository::class);
        $repository->method('saveEdited')->willReturn(Result::successWithInt(1));
        $remote = self::createStub(ServarrReleaseEditor::class);
        $remote->method('update')->willReturn(['updated' => [], 'failed' => []]);
        $state = new ReleaseEditState([1 => '/media/one.mkv'], [1 => ['facts' => ReleaseEditFixtureFactory::local(), 'parsed_from' => '']], new MediaManagerReleaseSelection());
        $result = $this->service($repository, $remote)->save($state, ['quality_name' => 'Local quality'], [], true);

        self::assertTrue($result->isSuccess());
        self::assertSame(1, $result->getValue()->localOnly);
        self::assertTrue($this->service($repository, $remote)->save($state, [], ['release_group'], false)->isInvalidArgumentFailure());
    }

    /** @param array<int, ReleaseFacts> $facts */
    private function state(array $facts): ReleaseEditState
    {
        $paths = $local = $targets = [];
        foreach ($facts as $id => $value) {
            $paths[$id] = '/media/' . $id . '.mkv';
            $local[$id] = ['facts' => $value->withChanged(['notes' => 'REMOTE-' . $id]), 'parsed_from' => $id . '.mkv'];
            if ($value->notes !== null) {
                $local[$id]['facts'] = $value;
            }
            $targets[$id] = ReleaseEditFixtureFactory::target($id === 1 ? 'sonarr' : 'radarr', $id, $id === 1 ? 1 : 3, $id !== 1);
        }
        return new ReleaseEditState($paths, $local, new MediaManagerReleaseSelection($targets, [], array_keys($facts)));
    }
}
