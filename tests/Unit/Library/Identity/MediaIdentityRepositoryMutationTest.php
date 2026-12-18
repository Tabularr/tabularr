<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Identity;

use App\Core\Models\ResultSubtype;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\ValueObjects\TitleMetadata;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\LibraryMutationDatabaseTest;

/** Pins identity metadata and independent validation before persistent changes. */
final class MediaIdentityRepositoryMutationTest extends LibraryMutationDatabaseTest
{
    public function testTitleMetadataAndSeasonEpisodeProjectionRetainAllFields(): void
    {
        $repo = $this->repository();
        $metadata = new TitleMetadata('/media/Film', 'Film', 2024, 17, 23, 'movie');
        $id = self::assertSucceeded($repo->createTitle($metadata, '2026-01-02 00:00:00'));
        self::assertSame([['title' => 'Film', 'title_normalized' => 'film', 'release_year' => 2024,
            'tvdb_id' => 17, 'tmdb_id' => 23, 'updated_at' => '2026-01-02 00:00:00']], $this->rows(
                'SELECT title, title_normalized, release_year, tvdb_id, tmdb_id, updated_at FROM media_titles',
            ));
        $volume = $repo->findOrCreateMediaVolume($id, 3, '2026-01-02 00:00:00');
        $first = $repo->findOrCreateMediaEntry($id, $volume, 4, '2026-01-02 00:00:00');
        $second = $repo->findOrCreateMediaEntry($id, $volume, 5, '2026-01-02 00:00:00');
        self::assertNotNull($first);
        self::assertNotNull($second);
        self::assertSame([
            $first => ['season' => 3, 'episode' => 4],
            $second => ['season' => 3, 'episode' => 5],
        ], $repo->findSeasonEpisodeByEntryIds([$first, $second, $first, 0, -1]));
        self::assertSame([], $repo->findSeasonEpisodeByEntryIds([]));
        self::assertSame($id, $repo->findTitleByPath('/media/Film')->getValue()['id'] ?? null);
    }

    /** @param list<int> $entries */
    #[DataProvider('invalidLinks')]
    public function testEachInvalidRelinkLeavesTheExistingLinksAndKindUntouched(int $item, int $title, array $entries): void
    {
        $this->seedTrack();
        $result = $this->repository()->replaceItemEntryLinks($item, $title, $entries, '2026-01-02 00:00:00');
        self::assertTrue($result->isFailure());
        self::assertSame(ResultSubtype::InvalidArgumentFailure, $result->getSubtype());
        self::assertSame([['media_entry_id' => 1, 'position' => 1]], $this->rows('SELECT media_entry_id, position FROM media_entry_items'));
        self::assertSame([['kind' => 'media', 'updated_at' => '2026-01-01 00:00:00']], $this->rows('SELECT kind, updated_at FROM media_items'));
    }

    /** @return iterable<string, array{int, int, list<int>}> */
    public static function invalidLinks(): iterable
    {
        yield 'item zero' => [0, 1, [1]];
        yield 'title zero' => [1, 0, [1]];
        yield 'empty' => [1, 1, []];
        yield 'duplicate' => [1, 1, [1, 1]];
        yield 'entry zero' => [1, 1, [0]];
        yield 'missing entry' => [1, 1, [2]];
    }

    public function testOrderedRelinkRetainsPositionsAndCanRecoverAfterARefusedWrite(): void
    {
        $this->seedTrack();
        $repo = $this->repository();
        $second = $repo->findOrCreateMediaEntry(1, 1, 2, '2026-01-01 00:00:00');
        self::assertNotNull($second);
        self::assertSucceeded($repo->replaceItemEntryLinks(1, 1, [$second, 1], '2026-01-02 00:00:00'));
        self::assertSame(
            [['media_entry_id' => $second, 'position' => 1], ['media_entry_id' => 1, 'position' => 2]],
            $this->rows('SELECT media_entry_id, position FROM media_entry_items ORDER BY position'),
        );
        $this->exec("CREATE TRIGGER refuse_link BEFORE INSERT ON media_entry_items
            BEGIN SELECT RAISE(ABORT, 'link refused'); END");
        self::assertSame(ResultSubtype::DatabaseFailure, $repo->replaceItemEntryLinks(1, 1, [1], '2026-01-03 00:00:00')->getSubtype());
        $this->exec('DROP TRIGGER refuse_link');
        self::assertSucceeded($repo->replaceItemEntryLinks(1, 1, [1], '2026-01-04 00:00:00'));
        self::assertSame([['media_entry_id' => 1, 'position' => 1]], $this->rows('SELECT media_entry_id, position FROM media_entry_items'));
    }

    private function repository(): MediaIdentityRepository
    {
        return new MediaIdentityRepository($this->main, $this->logger, $this->factory);
    }
}
