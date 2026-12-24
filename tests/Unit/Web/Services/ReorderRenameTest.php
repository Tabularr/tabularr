<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Core\Models\Result;
use App\Core\Process\ProcessIdentity;
use App\Core\Utils\ResultHandler;
use App\MetadataProvider\EpisodeRename\EpisodeRenameRepository;
use App\MetadataProvider\EpisodeRename\OwedReorder;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Web\Services\EpisodeOrderReview;
use App\Web\Services\ReorderRename;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;

/** What a rename a person asked for is held against when it is carried out later than it was asked for. */
final class ReorderRenameTest extends TestCase
{
    public function testTheRequestIsForTheFolderTheSeriesIsInNow(): void
    {
        $asked = new OwedReorder(4, 30, '/tv/Show', 'themoviedb', [51 => ['e3']], '', new ProcessIdentity(7, 'mark'), 1);

        $now = $this->over(Result::successWithArray(['title' => 'Show', 'titlePath' => '/anime/Show (2020)', 'kind' => 'series']))->inItsFolderNow($asked)->getValue();
        self::assertEquals($asked->inFolder('/anime/Show (2020)'), $now);
        self::assertSame([[51 => ['e3']], 4], [$now?->answers, $now?->id]);

        $gone = $this->over(Result::successWithArray([]))->inItsFolderNow($asked);
        self::assertTrue($gone->isSuccess());
        self::assertNull($gone->getValue());
        self::assertTrue($this->over(Result::databaseFailure('database is locked'))->inItsFolderNow($asked)->isDatabaseFailure());
    }

    /** @param Result<array{title?: string, titlePath?: string, kind?: string}> $title */
    private function over(Result $title): ReorderRename
    {
        $titles = self::createStub(EpisodeRenameRepository::class);
        $titles->method('title')->willReturn($title);

        return new ReorderRename(self::createStub(EpisodeOrderReview::class), $titles, self::createStub(TaskHandler::class), new TaskRegistry(), new ResultHandler(new SpyLogger()));
    }
}
