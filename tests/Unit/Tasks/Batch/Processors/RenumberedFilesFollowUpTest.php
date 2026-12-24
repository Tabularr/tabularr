<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Batch\Processors;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileLifecycleRepository;
use App\Library\Files\MediaFileRepository;
use App\Library\Identity\ChangedRows;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\Identity\MediaItemIdentityResolver;
use App\Library\Identity\MusicTagIdentityRefiner;
use App\Library\Merge\MetadataMergeService;
use App\Library\Scanner\CompanionItemReclaimer;
use App\Library\ValueObjects\MovedEpisodes;
use App\MetadataProvider\EpisodeMap\EpisodeMapRepository;
use App\MediaServer\Notify\LibraryChangeBroadcaster;
use App\MetadataProvider\EpisodeMap\RenumberedFileAnswers;
use App\Tasks\Batch\Processors\RenumberedFilesFollowUp;
use PHPUnit\Framework\TestCase;

/** What a run does with a series once it gave the files of it other episode numbers. */
final class RenumberedFilesFollowUpTest extends TestCase
{
    /**
     * No media server has read the files under their new numbers, so the merge leaves its wrong episode marks
     * alone, and the read the run has each server owe judges them. A run that asks no connection to rescan has
     * no server read again, so its own merge judges them.
     */
    public function testTheSeriesIsMergedWithoutJudgingWhatAServerShows(): void
    {
        $merged = [];
        $merge = self::createStub(MetadataMergeService::class);
        $merge->method('mergeTitles')->willReturnCallback(static function (array $titleIds, ?callable $onChunk = null, ?ChangedRows $changes = null, bool $judgeServers = true) use (&$merged): Result {
            $merged[] = [$titleIds, $judgeServers];

            return Result::success();
        });
        $map = self::createStub(EpisodeMapRepository::class);
        $map->method(self::anything())->willReturn(Result::successWithArray([]));
        $identity = self::createStub(MediaIdentityRepository::class);
        $identity->method('findTitleById')->willReturn(Result::successWithArray(['title_path' => '']));
        $reclaimer = new CompanionItemReclaimer(
            self::createStub(MediaFileRepository::class),
            self::createStub(MediaFileLifecycleRepository::class),
            $identity,
            self::createStub(MediaItemIdentityResolver::class),
            self::createStub(LoggerInterface::class),
            self::createStub(MusicTagIdentityRefiner::class),
        );
        $asks = true;
        $broadcaster = self::createStub(LibraryChangeBroadcaster::class);
        $broadcaster->method('asksConnections')->willReturnCallback(static function () use (&$asks): bool {
            return $asks;
        });
        $followUp = new RenumberedFilesFollowUp(new RenumberedFileAnswers($map), $reclaimer, $identity, $merge, $broadcaster, new ResultHandler(self::createStub(LoggerInterface::class)));

        $followUp->after([]);
        self::assertSame([], $merged);

        $followUp->after([9 => new MovedEpisodes(7, [71], [72])]);
        self::assertSame([[[7], false]], $merged);

        $asks = false;
        $followUp->after([9 => new MovedEpisodes(7, [71], [72])]);
        self::assertSame([[[7], false], [[7], true]], $merged);
    }
}
