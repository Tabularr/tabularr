<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Manage;

use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Library\Cleanup\TrashPathProvider;
use App\Library\Identity\JoinableStackReader;
use App\Library\Rename\SidecarFiles;
use App\MediaProcessing\Joining\PartJoiner;
use App\MediaProcessing\Joining\SubtitlePartJoiner;
use App\MediaProcessing\Pipeline\Services\FileInstaller;
use App\MediaProcessing\Subtitles\SubtitleTextNormalizer;
use App\MediaProcessing\Subtitles\Timing\SubtitleRetimer;
use App\Tasks\Staging\StagedInstallPreparer;
use App\Tasks\Staging\StagedOutputHolder;
use App\Tasks\Staging\StagedOutputInstaller;
use App\Tasks\User\Manage\JoinVideoParts;
use PHPUnit\Framework\TestCase;
use Tests\Support\FileTransferFactory;
use Tests\Support\OutputTempPaths;
use Tests\Support\RunOptionsFactory;
use Tests\Support\Tasks\LiveFileQueryFactory;
use Tests\Support\Tasks\SeedsAQueryPrefilterLibrary;

/** The search query finds part 1 of each stack whose later part is live, and nothing else. */
final class JoinVideoPartsSearchQueryTest extends TestCase
{
    use SeedsAQueryPrefilterLibrary;

    protected function setUp(): void
    {
        $this->createPrefilterLibrary();
    }

    protected function tearDown(): void
    {
        $this->closePrefilterLibrary();
    }

    public function testOnlyPartOneOfALiveStackIsFound(): void
    {
        $film = $this->seedPart('film/M - cd1.mkv', 1, 'movie');
        $this->seedPart('film/M - cd2.mkv', 2, 'movie');
        $gap = $this->seedPart('gap/D - cd1.mkv', 1, 'movie');
        $this->seedPart('gap/D - cd3.mkv', 3, 'movie');
        $episode = $this->seedPart('show/S01E01 - pt1.mkv', 1, 'series', entry: 1);
        $this->seedPart('show/S01E01 - pt2.mkv', 2, 'series', entry: 1);
        $this->seedPart('show/S01E02.mkv', 1, 'series', entry: 2);
        $this->seedPart('whole/W.mkv', 1, 'movie');
        $this->seedPart('gone/G - cd1.mkv', 1, 'movie');
        $this->seedPart('gone/G - cd2.mkv', 2, 'movie', deletedAt: $this->prefilterNow);
        // A second part that holds no episode of the first part's, in a series, is no part of it.
        $this->seedPart('kinds/K - cd1.mkv', 1, 'series', entry: 3);
        $this->seedPart('kinds/K - cd2.mkv', 2, 'series');

        self::assertSame(
            [$this->prefilterFilePath($film), $this->prefilterFilePath($gap), $this->prefilterFilePath($episode)],
            $this->prefilterSelection($this->task()->getSearchQuery()),
        );
    }

    private function seedPart(string $name, int $part, string $titleKind, ?string $deletedAt = null, int $entry = 0): int
    {
        $id = $this->seedPrefilterFile($name, null, deletedAt: $deletedAt);
        $item = RowCast::int($this->prefilterDb->querySingle("SELECT media_item_id FROM media_files WHERE id = {$id}"));
        self::assertTrue($this->prefilterDb->exec("UPDATE media_items SET part_number = {$part}, kind = 'media' WHERE id = {$item}"));
        self::assertTrue($this->prefilterDb->exec("UPDATE media_titles SET kind = '{$titleKind}' WHERE id = (SELECT media_title_id FROM media_items WHERE id = {$item})"));
        if ($entry > 0) {
            $title = RowCast::int($this->prefilterDb->querySingle("SELECT media_title_id FROM media_items WHERE id = {$item}"));
            $now = $this->prefilterNow;
            $this->prefilterDb->exec("INSERT OR IGNORE INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES ({$title}, {$title}, 1, '{$now}', '{$now}')");
            $this->prefilterDb->exec("INSERT OR IGNORE INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES ({$entry}, {$title}, {$title}, {$entry}, '{$now}', '{$now}')");
            $this->prefilterDb->exec("INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES ({$entry}, {$item}, {$title}, 1, '{$now}')");
        }

        return $id;
    }

    private function task(): JoinVideoParts
    {
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn(RunOptionsFactory::with(['dry_run' => true]));
        $logger = self::createStub(LoggerInterface::class);

        return new JoinVideoParts(
            $config,
            $logger,
            new ResultHandler($logger),
            self::createStub(JoinableStackReader::class),
            self::createStub(PartJoiner::class),
            new SubtitlePartJoiner(new SubtitleRetimer(), new SubtitleTextNormalizer($logger)),
            self::createStub(SidecarFiles::class),
            self::createStub(FileInstaller::class),
            FileTransferFactory::sameDevice(),
            OutputTempPaths::alwaysReturning('/unused'),
            self::createStub(TrashPathProvider::class),
            self::createStub(StagedOutputInstaller::class),
            LiveFileQueryFactory::create(),
            new LanguageUtils(),
            self::createStub(StagedOutputHolder::class),
            self::createStub(StagedInstallPreparer::class),
            new \App\Tasks\Plans\TaskPlanRegistry(),
            new \App\Tasks\Execution\TaskRunOptions(),
        );
    }
}
