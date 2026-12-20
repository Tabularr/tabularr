<?php

declare(strict_types=1);

namespace Tests\Unit\MediaManager;

use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Paths\TitlePathResolver;
use App\MediaManager\MediaManagerFileRenamer;
use App\MediaManager\MediaManagerFileRenamers;
use App\MediaManager\MediaManagerNoItemReason;
use App\MediaManager\MediaManagerTitleRescan;
use App\MediaManager\MediaManagerTitleRescans;
use App\MediaManager\MediaManagerTitles;
use App\MediaManager\Models\MediaManagerTitle;
use App\MediaManager\UnfinishedManagerRenames;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\MediaManager\FakeManagerTitle;
use Tests\Support\MediaManager\MediaManagerPorts;

/** A rename that Sonarr or Radarr may still make is left to it, and one it does not know about is not. */
final class UnfinishedManagerRenamesTest extends TestCase
{
    /** @return iterable<string, array{Result<mixed>, Result<bool>, ?string}> */
    public static function answers(): iterable
    {
        yield 'the rename is left' => [Result::successWithObject(new FakeManagerTitle('/tv/Show')), Result::successWithBool(true), 'has not finished the rename of the files yet'];
        yield 'nothing is left' => [Result::successWithObject(new FakeManagerTitle('/tv/Show')), Result::successWithBool(false), null];
        yield 'the queue gives no answer' => [Result::successWithObject(new FakeManagerTitle('/tv/Show')), Result::commandFailure('refused'), 'did not answer, and it may still rename the files'];
        yield 'the title gives no answer' => [Result::commandFailure('refused'), Result::successWithBool(false), 'did not answer, and it may still rename the files'];
        yield 'it lists no such title' => [Result::noOp('none')->withFailureReason(MediaManagerNoItemReason::NotMatched), Result::successWithBool(true), null];
    }

    /**
     * @param Result<MediaManagerTitle> $title
     * @param Result<bool> $left
     */
    #[DataProvider('answers')]
    public function testOnlyARenameTheMediaManagerMayStillMakeWaits(Result $title, Result $left, ?string $why): void
    {
        $answer = $this->renames($title, $left, true)->whyWait('/tv/Show/Season 01/S01E01.mkv');

        $why === null ? self::assertNull($answer) : self::assertStringContainsString($why, (string) $answer);
    }

    public function testATitleNoMediaManagerHasDoesNotWait(): void
    {
        self::assertNull($this->renames(Result::commandFailure('not asked'), Result::successWithBool(true), false)->whyWait('/tv/Show/S01E01.mkv'));
    }

    /**
     * @param Result<MediaManagerTitle> $title
     * @param Result<bool> $left
     */
    private function renames(Result $title, Result $left, bool $managed): UnfinishedManagerRenames
    {
        $titlePaths = self::createStub(TitlePathResolver::class);
        $titlePaths->method('getTitlePath')->willReturn('/tv/Show');
        $contexts = MediaManagerPorts::pathContexts($managed ? 'sonarr' : null);
        $rescan = self::createStub(MediaManagerTitleRescan::class);
        $rescan->method('resolveTitle')->willReturn($title);
        $renamer = self::createStub(MediaManagerFileRenamer::class);
        $renamer->method('mayStillRename')->willReturn($left);
        $logger = new SpyLogger();

        return new UnfinishedManagerRenames(
            $titlePaths,
            $contexts,
            new MediaManagerTitles($contexts, new MediaManagerTitleRescans(['sonarr' => $rescan]), $logger),
            new MediaManagerFileRenamers(['sonarr' => $renamer]),
            new ResultHandler($logger),
        );
    }
}
