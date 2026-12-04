<?php

declare(strict_types=1);

namespace Tests\Unit\MediaManager;

use App\Core\Models\Result;
use App\Library\Release\ReleaseFacts;
use App\MediaManager\MediaManagerReleaseEditor;
use App\MediaManager\MediaManagerReleaseEditors;
use App\MediaManager\MediaManagerReleases;
use App\MediaManager\Models\MediaManagerFileRecord;
use App\MediaManager\Models\MediaManagerReleaseChange;
use App\MediaManager\Models\MediaManagerReleaseSelection;
use App\MediaManager\Models\MediaManagerReleaseTarget;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use PHPUnit\Framework\TestCase;

/** Each file and target of a release edit reaches the editor of its own media manager type. */
final class MediaManagerReleasesTest extends TestCase
{
    use \Tests\Support\AssertsResults;

    public function testWithNoEditorEveryFileIsUnavailableWithNoMatch(): void
    {
        $selection = (new MediaManagerReleases(new MediaManagerReleaseEditors([]), self::createStub(MediaManagerSatelliteRepository::class)))
            ->inspect([4 => '/a.mkv', 9 => '/b.mkv']);

        self::assertSame([[], [4 => MediaManagerReleases::NO_MATCH, 9 => MediaManagerReleases::NO_MATCH], []], [$selection->targets, $selection->unavailable, $selection->connectedIds]);
    }

    /** A file no editor serves is listed among the files no connection was asked about, in path order. */
    public function testAFileNoEditorServesIsUnavailableInPathOrderBeforeTheConnectedFiles(): void
    {
        $satellites = self::createStub(MediaManagerSatelliteRepository::class);
        $satellites->method('findFileByMediaFileId')->willReturnCallback(static fn(int $id): ?MediaManagerFileRecord => match ($id) {
            1, 3, 4 => self::assertSucceeded(MediaManagerFileRecord::fromRow(['media_file_id' => $id, 'service' => $id === 3 ? 'radarr' : 'sonarr'])),
            5 => self::assertSucceeded(MediaManagerFileRecord::fromRow(['media_file_id' => 5, 'service' => 'lidarr'])),
            default => null,
        });
        $editor = $this->createMock(MediaManagerReleaseEditor::class);
        $editor->expects(self::once())->method('inspect')->with([1 => '/1', 3 => '/3', 4 => '/4'])
            ->willReturn(new MediaManagerReleaseSelection([], [4 => 'moved', 3 => 'disabled'], [4]));

        $selection = (new MediaManagerReleases(new MediaManagerReleaseEditors(['sonarr' => $editor, 'radarr' => $editor]), $satellites))
            ->inspect([1 => '/1', 2 => '/2', 3 => '/3', 4 => '/4', 5 => '/5']);

        self::assertSame(
            [2 => MediaManagerReleases::NO_MATCH, 3 => 'disabled', 5 => MediaManagerReleases::NO_MATCH, 4 => 'moved'],
            $selection->unavailable,
        );
        self::assertSame([4], $selection->connectedIds);
    }

    public function testSeveralEditorsSplitFilesByRowType(): void
    {
        $satellites = self::createStub(MediaManagerSatelliteRepository::class);
        $satellites->method('findFileByMediaFileId')->willReturnCallback(static fn(int $id): ?MediaManagerFileRecord => match ($id) {
            1 => self::assertSucceeded(MediaManagerFileRecord::fromRow(['media_file_id' => 1, 'service' => 'sonarr'])),
            2 => self::assertSucceeded(MediaManagerFileRecord::fromRow(['media_file_id' => 2, 'service' => 'melody'])),
            3 => self::assertSucceeded(MediaManagerFileRecord::fromRow(['media_file_id' => 3, 'service' => 'lidarr'])),
            default => null,
        });
        $first = $this->createMock(MediaManagerReleaseEditor::class);
        $first->expects(self::once())->method('inspect')->with([1 => '/1'])
            ->willReturn(new MediaManagerReleaseSelection([1 => $this->target('sonarr')], [], [1]));
        $second = $this->createMock(MediaManagerReleaseEditor::class);
        $melody = $this->target('melody');
        $second->expects(self::once())->method('inspect')->with([2 => '/2'])
            ->willReturn(new MediaManagerReleaseSelection([2 => $melody], [], [2]));

        $selection = (new MediaManagerReleases(new MediaManagerReleaseEditors(['sonarr' => $first, 'melody' => $second]), $satellites))
            ->inspect([1 => '/1', 2 => '/2', 3 => '/3', 4 => '/4']);

        self::assertSame([1, 2], array_keys($selection->targets));
        self::assertSame($melody, $selection->targets[2]);
        self::assertSame([3 => MediaManagerReleases::NO_MATCH, 4 => MediaManagerReleases::NO_MATCH], $selection->unavailable);
        self::assertSame([1, 2], $selection->connectedIds);
    }

    public function testPrepareReachesTheTargetsEditorOrRefusesATypeWithNone(): void
    {
        $facts = new ReleaseFacts(null, null, null, null, 'GROUP', null, false, false, null);
        $change = new MediaManagerReleaseChange(['group' => 'GROUP'], ['release_group'], $facts);
        $editor = $this->createMock(MediaManagerReleaseEditor::class);
        $editor->expects(self::once())->method('prepare')->with(self::anything(), $facts, ['release_group'])->willReturn(Result::successWithObject($change));
        $releases = new MediaManagerReleases(new MediaManagerReleaseEditors(['melody' => $editor]), self::createStub(MediaManagerSatelliteRepository::class));

        self::assertSame($change, $releases->prepare($this->target('melody'), $facts, ['release_group'])->getValue());
        $refused = $releases->prepare($this->target('lidarr'), $facts, ['release_group']);
        self::assertTrue($refused->isInvalidArgumentFailure());
        self::assertSame('Lidarr cannot edit a release.', $refused->getMessage());
    }

    public function testUpdateSendsEachChangeToItsTargetsEditorAndMergesTheReports(): void
    {
        $facts = new ReleaseFacts(null, null, null, null, null, null, false, false, null);
        $change = new MediaManagerReleaseChange([], [], $facts);
        $selection = new MediaManagerReleaseSelection([1 => $this->target('sonarr'), 2 => $this->target('melody'), 3 => $this->target('lidarr')]);
        $first = $this->createMock(MediaManagerReleaseEditor::class);
        $first->expects(self::once())->method('update')->with($selection, [1 => $change])->willReturn(['updated' => [1], 'failed' => []]);
        $second = $this->createMock(MediaManagerReleaseEditor::class);
        $second->expects(self::once())->method('update')->with($selection, [2 => $change])->willReturn(['updated' => [], 'failed' => [2 => 'offline']]);
        $releases = new MediaManagerReleases(new MediaManagerReleaseEditors(['sonarr' => $first, 'melody' => $second]), self::createStub(MediaManagerSatelliteRepository::class));

        self::assertSame(
            ['updated' => [1], 'failed' => [2 => 'offline']],
            $releases->update($selection, [1 => $change, 2 => $change, 3 => $change, 4 => $change]),
        );
    }

    private function target(string $type): MediaManagerReleaseTarget
    {
        $target = self::createStub(MediaManagerReleaseTarget::class);
        $target->method('type')->willReturn($type);

        return $target;
    }
}
