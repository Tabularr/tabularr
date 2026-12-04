<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags;

use App\Core\Utils\RowCast;
use App\Library\TitleTags\Remote\TitleTagOwedPushRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\TitleTagStorageTest;

/**
 * A rule that takes a tag off a title queues its removal from the app for the next Sync Title Tags
 * run, and until then the app still holds the tag. A scan that pulls the title in between must not
 * take that tag as the app's own, which lab guest 722 saw a Scan & Update do on 2026-12-01.
 */
final class TitleTagQueuedRemovalPullTest extends TitleTagStorageTest
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->exec('DELETE FROM media_title_tags');
        $this->exec('DELETE FROM tag_owed_pushes');
        $this->exec("INSERT INTO tag_owed_pushes (mapping_id, media_title_id, operation, available_at, created_at, updated_at)
            VALUES (1, 11, 'remove', '2000-01-01', '2000-01-01', '2000-01-01')");
    }

    /** @param list<int>|null $scope */
    #[DataProvider('pullScopes')]
    public function testATagWhoseRemovalIsQueuedIsNotTakenAsTheAppsOwn(?array $scope): void
    {
        self::assertSucceeded($this->fixture->integration->syncInbound($scope));

        self::assertSame([10, 12], $this->taggedTitles(), 'Title 11 waits for its removal to be sent.');
    }

    /** @return iterable<string, array{list<int>|null}> */
    public static function pullScopes(): iterable
    {
        yield 'the whole library, as Sync Title Tags pulls' => [null];
        yield 'the titles a scan touched' => [[10, 11, 12]];
    }

    /** A title that already held the tag as the app's own loses that row while the removal waits. */
    public function testAnEarlierAppRowGoesWhileTheRemovalWaits(): void
    {
        $this->exec("INSERT INTO media_title_tags (media_title_id, tag_id, source_kind, source_key, created_at, updated_at)
            VALUES (11, 1, 'integration', 'mapping:1', '2026-01-01', '2026-01-01')");

        self::assertSucceeded($this->fixture->integration->syncInbound([11]));

        self::assertSame([], $this->taggedTitles());
    }

    /** A removal the app refused is no longer waiting, so the tag the app keeps counts as its own again. */
    public function testARefusedRemovalLetsTheAppsTagCountAgain(): void
    {
        $this->exec('UPDATE tag_owed_pushes SET attempts = ' . TitleTagOwedPushRepository::REFUSED_ATTEMPTS);

        self::assertSucceeded($this->fixture->integration->syncInbound());

        self::assertSame([10, 11, 12], $this->taggedTitles());
    }

    /** A queued addition says nothing against the app's tag. */
    public function testAQueuedAdditionLeavesTheTagTheAppsOwn(): void
    {
        $this->exec("UPDATE tag_owed_pushes SET operation = 'add'");

        self::assertSucceeded($this->fixture->integration->syncInbound());

        self::assertSame([10, 11, 12], $this->taggedTitles());
    }

    /** @return list<int> */
    private function taggedTitles(): array
    {
        return array_map(
            static fn(array $row): int => RowCast::int($row['media_title_id'] ?? null),
            $this->rows("SELECT media_title_id FROM media_title_tags WHERE source_kind = 'integration' AND tag_id = 1 ORDER BY media_title_id"),
        );
    }
}
