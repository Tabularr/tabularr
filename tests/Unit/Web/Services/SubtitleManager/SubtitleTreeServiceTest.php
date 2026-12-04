<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services\SubtitleManager;

use App\Config\SettingsRegistry;
use App\Web\Http\Request;
use App\Web\Services\SubtitleManager\SubtitleManagerScope;
use App\Web\Services\SubtitleManager\SubtitleTreeService;
use App\Web\Services\SubtitleManager\SubtitleTreeTrack;
use App\Web\Services\SubtitleManager\SubtitleTreeVideo;
use PHPUnit\Framework\TestCase;
use Tests\Support\Subtitles\BuildsSubtitleTree;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class SubtitleTreeServiceTest extends TestCase
{
    use BuildsSubtitleTree;
    use CreatesTemporaryDirectories;

    protected function setUp(): void
    {
        $this->seedSubtitleSeason($this->createTemporaryDirectory('subtitle-tree'));
    }

    protected function tearDown(): void
    {
        $this->closeLibraryDatabases();
    }

    public function testAFolderScopeListsItsVideosWithoutReadingASubtitle(): void
    {
        $result = $this->treeService()->tree(SubtitleManagerScope::fromRequest(new Request('GET', '/partials/subtitles', ['folder_path' => $this->season])));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $tree = $result->getValue();
        self::assertSame(['S01E01', 'S01E02'], array_map(static fn(SubtitleTreeVideo $video): string => $video->code, $tree->videos));
        self::assertSame('.en.srt', $tree->videos[0]->tracks[0]->name);
        self::assertNull($tree->videos[0]->tracks[0]->cueCount, 'The first paint reads no subtitle file.');
        self::assertFalse($tree->videos[0]->detailsRead);
        self::assertSame(SettingsRegistry::SUBTITLE_MANAGER_MAX_VIDEOS, $tree->limit);
    }

    public function testAFolderOpenedOnASubtitleFileNamesItsRow(): void
    {
        $db = $this->libraryDatabase($this->treeRoot . '/db')->getDb();
        $subtitle = $this->seedFile($db, $this->season . '/Harbor Lights - S01E01 - Pilot Light.en.srt');
        $gone = $this->seedFile($db, $this->season . '/Harbor Lights - S01E02 - Low Water.en.srt', deletedAt: '2026-09-27 12:00:00');

        $scope = SubtitleManagerScope::fromRequest(new Request('GET', '/partials/subtitles', ['folder_path' => $this->season, 'opened_ids' => [(string) $subtitle, (string) $gone]]));
        $tree = $this->treeService()->tree($scope)->getValue();

        self::assertSame([$tree->videos[0]->tracks[0]->id], $tree->openedIds);
        self::assertSame(2, count($tree->videos), 'The other videos of the folder stay listed.');
    }

    public function testAFolderAboveATitleIsRefused(): void
    {
        $result = $this->treeService(false)->tree(SubtitleManagerScope::fromRequest(new Request('GET', '/partials/subtitles', ['folder_path' => $this->treeRoot])));

        self::assertTrue($result->isFailure());
        self::assertSame(SubtitleTreeService::FOLDER_OUT_OF_SCOPE, $result->getMessage());
    }

    public function testFileIdsBeyondTheLimitAreCutAndMarked(): void
    {
        $ids = [$this->episodes[2], ...range(900_000, 900_000 + SettingsRegistry::SUBTITLE_MANAGER_MAX_VIDEOS)];

        $result = $this->treeService()->tree(SubtitleManagerScope::ofFiles(...$ids));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertTrue($result->getValue()->truncated);
        self::assertSame([$this->episodes[2]], array_map(static fn(SubtitleTreeVideo $video): int => $video->videoId, $result->getValue()->videos));
    }

    public function testOneVideoWithDetailsReadsItsExternalFilesAndStaysOpenAsAsked(): void
    {
        $result = $this->treeService()->videoWithDetails($this->episodes[1], true);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $video = $result->getValue();
        self::assertTrue($video->open);
        self::assertTrue($video->detailsRead);
        self::assertSame([2], array_map(static fn(SubtitleTreeTrack $track): ?int => $track->cueCount, $video->tracks));
        self::assertFalse($this->treeService()->videoWithDetails($this->episodes[1], false)->getValue()->open);
    }

    public function testAFileScopeFollowsAVideoThatATaskReplaced(): void
    {
        $replacement = $this->replaceSecondEpisode();

        $result = $this->treeService()->tree(SubtitleManagerScope::ofFiles($this->episodes[1], $this->episodes[2]));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(
            [$this->episodes[1], $replacement],
            array_map(static fn(SubtitleTreeVideo $video): int => $video->videoId, $result->getValue()->videos),
            'A refresh after an Apply keeps the rewritten video, under its new id.',
        );
        self::assertSame(609, $result->getValue()->videos[1]->tracks[0]->cueCount);
    }

    public function testOneReplacedVideoIsReadUnderItsNewId(): void
    {
        $replacement = $this->replaceSecondEpisode();

        $result = $this->treeService()->videoWithDetails($this->episodes[2], true);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame($replacement, $result->getValue()->videoId);
    }

    public function testAVideoThatIsGoneIsAFailure(): void
    {
        self::assertTrue($this->treeService()->videoWithDetails(987_654, true)->isFailure());
    }
}
