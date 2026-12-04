<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Pipeline\Models;

use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The lazy DB-identity block on {@see TaskRunFile}: a closure that fetches the
 * `media_files. Media_items. Media_titles. Media_entries` row on first access, and
 * the coercion of that row into the item's typed fields.
 *
 * This is the front door to the durable-identity chain (`docs/MEDIA_IDENTITY.md`), and a
 * misread here is not a crash. It is a task acting on the wrong title, or on none.
 * An Infection baseline over `src/MediaProcessing/Core` left every one of these
 * lines escaped: two tests reached the resolver through a single getter, so nothing said
 * the other five resolve at all, and nothing exercised the row coercion.
 */
final class TaskRunFileDbIdentityTest extends TestCase
{
    use \Tests\Support\DataRoot\PinsADataRootForDiagnostics;

    private const array ROW = [
        'media_file_id'   => 11,
        'media_entry_ids' => [44, 55],
        'library_id'      => 6,
        'title_path'      => '/media/Shows/Some Show',
    ];

    /** @param array<string, mixed>|null $row */
    private function itemResolving(?array $row, int &$calls = 0): TaskRunFile
    {
        $item = new TaskRunFile('/media/Shows/Some Show/S01E01.mkv');
        $calls = 0;
        $item->setDbIdentityResolver(static function () use ($row, &$calls): ?array {
            ++$calls;
            if ($row === null) {
                return null;
            }
            $logger = new \Tests\Support\Logging\SpyLogger();
            $decoded = TaskRunFile::identityFromRow($row)->log(new \App\Core\Utils\ResultHandler($logger), __METHOD__);
            self::assertTrue($decoded->isSuccess());
            if (($row['media_entry_ids'] ?? null) === 'not json') {
                self::assertCount(1, $logger->messagesAt(\App\Core\Models\LogLevel::Warning));
            }
            return $decoded->getValue();
        });
        return $item;
    }

    // every getter resolves, not just the first one written

    /**
     * @return iterable<string, array{string, int|string|list<int>|null}>
     */
    public static function identityGetters(): iterable
    {
        yield 'media file id' => ['getMediaFileId', 11];
        yield 'media entry ids' => ['getMediaEntryIds', [44, 55]];
        yield 'primary media entry id' => ['getPrimaryMediaEntryId', 44];
        yield 'library id' => ['getLibraryId', 6];
        yield 'title path' => ['getTitlePath', '/media/Shows/Some Show'];
    }

    /** @param int|string|list<int>|null $expected */
    #[DataProvider('identityGetters')]
    public function testEachGetterTriggersTheResolveOnItsOwn(string $getter, int|string|array|null $expected): void
    {
        // One getter per test, on a fresh item: a getter that forgot to resolve would
        // answer null while its neighbors still worked.
        $calls = 0;
        $item = $this->itemResolving(self::ROW, $calls);

        self::assertSame($expected, $item->{$getter}());
        self::assertSame(1, $calls);
    }

    public function testTheResolverIsCalledOnceNoMatterHowManyGettersAreRead(): void
    {
        $calls = 0;
        $item = $this->itemResolving(self::ROW, $calls);

        $item->getMediaFileId();
        $item->getMediaEntryIds();
        $item->getPrimaryMediaEntryId();
        $item->getLibraryId();
        $item->getTitlePath();

        self::assertSame(1, $calls);
    }

    public function testAResolverThatFindsNothingIsStillOnlyAskedOnce(): void
    {
        // An untracked file must not re-query on every getter, that is a per-item
        // lookup turning into seven.
        $calls = 0;
        $item = $this->itemResolving(null, $calls);

        $item->getMediaFileId();
        $item->getLibraryId();
        $item->getTitlePath();

        self::assertSame(1, $calls);
        self::assertNull($item->getMediaFileId());
    }

    public function testAttachingANewResolverMakesTheNextAccessAskAgain(): void
    {
        $item = new TaskRunFile('/media/a.mkv');
        $item->setDbIdentityResolver(static fn(): array => ['media_file_id' => 1]);
        self::assertSame(1, $item->getMediaFileId());

        // A re-attach is how a re-scan hands the item a fresh row; without the
        // resolved-flag reset the item would answer from the stale one forever.
        $item->setDbIdentityResolver(static fn(): array => ['media_file_id' => 2]);

        self::assertSame(2, $item->getMediaFileId());
    }

    public function testWithNoResolverEveryIdentityFieldIsNull(): void
    {
        $item = new TaskRunFile('/media/a.mkv');

        self::assertNull($item->getMediaFileId());
        self::assertSame([], $item->getMediaEntryIds());
        self::assertNull($item->getPrimaryMediaEntryId());
        self::assertNull($item->getLibraryId());
        self::assertNull($item->getTitlePath());
    }

    // the row that is not a row

    public function testAnEmptyRowLeavesEveryFieldNullRatherThanZero(): void
    {
        // `[]` is what a resolver returns for a file the DB does not know. Coercing it
        // would give the item media_file_id 0, which is a row id no query matches and
        // every `!== null` check accepts.
        $item = $this->itemResolving([]);

        self::assertNull($item->getMediaFileId());
        self::assertSame([], $item->getMediaEntryIds());
        self::assertNull($item->getTitlePath());
    }

    public function testARowMissingEveryKeyLeavesEveryFieldNull(): void
    {
        $item = $this->itemResolving(['something_else' => 1]);

        self::assertNull($item->getMediaFileId());
        self::assertSame([], $item->getMediaEntryIds());
        self::assertNull($item->getLibraryId());
        self::assertNull($item->getTitlePath());
    }

    // coercion: SQLite hands back strings

    public function testStringIdsFromSqliteBecomeIntegers(): void
    {
        // A PDO/SQLite3 row can carry every column as a string. `getLibraryId() === 6`
        // is how callers compare, and '6' fails that.
        $item = $this->itemResolving([
            'media_file_id'  => '11',
            'library_id'     => '6',
            'title_path'     => 12345,
        ]);

        self::assertSame(11, $item->getMediaFileId());
        self::assertSame(6, $item->getLibraryId());
        self::assertSame('12345', $item->getTitlePath());
    }

    public function testAnExplicitNullColumnStaysNullRatherThanBecomingZero(): void
    {
        $item = $this->itemResolving([
            'media_file_id'  => 11,
            'library_id'     => null,
            'title_path'     => null,
        ]);

        self::assertSame(11, $item->getMediaFileId());
        self::assertNull($item->getLibraryId());
        self::assertNull($item->getTitlePath());
    }

    // media_entry_ids: the one column that is a list

    public function testEntryIdsArriveAsAJsonStringWhenTheQueryAggregatedThem(): void
    {
        $item = $this->itemResolving(['media_entry_ids' => '[7,8,9]']);

        self::assertSame([7, 8, 9], $item->getMediaEntryIds());
        self::assertSame(7, $item->getPrimaryMediaEntryId());
    }

    public function testAnUnparseableEntryIdStringYieldsNoEntriesRatherThanFailing(): void
    {
        $item = $this->itemResolving(['media_entry_ids' => 'not json']);

        self::assertSame([], $item->getMediaEntryIds());
        self::assertNull($item->getPrimaryMediaEntryId());
    }

    public function testAScalarEntryIdColumnYieldsNoEntries(): void
    {
        // Neither a list nor a JSON list. The column is unusable, and inventing an
        // entry from it would attach the file to a title it has no link to.
        $item = $this->itemResolving(['media_entry_ids' => 7]);

        self::assertSame([], $item->getMediaEntryIds());
    }

    public function testEntryIdsAreCoercedToIntegersAndKeptInOrder(): void
    {
        $item = $this->itemResolving(['media_entry_ids' => ['5', 3, '9']]);

        self::assertSame([5, 3, 9], $item->getMediaEntryIds());
        // The FIRST is the primary. The order the query returned them in is meaning,
        // not decoration.
        self::assertSame(5, $item->getPrimaryMediaEntryId());
    }

    public function testNonPositiveAndUnusableEntryIdsAreDropped(): void
    {
        // 0 is what a LEFT JOIN with no match casts to, and it is not a row id.
        $item = $this->itemResolving(['media_entry_ids' => [0, 44, -1, 'x', null, 55]]);

        self::assertSame([44, 55], $item->getMediaEntryIds());
    }

    public function testTheSurvivingEntryIdsAreReIndexedAsAList(): void
    {
        // array_filter preserves keys; anything that json_encodes this list would emit
        // an object instead of an array without the re-index.
        $item = $this->itemResolving(['media_entry_ids' => [0, 44, 0, 55]]);

        self::assertSame([0, 1], array_keys($item->getMediaEntryIds()));
        self::assertSame(44, $item->getPrimaryMediaEntryId());
    }

    public function testAnEmptyEntryListLeavesNoPrimaryEntry(): void
    {
        // Title-level items legitimately have no entries.
        $item = $this->itemResolving(['media_entry_ids' => []]);

        self::assertSame([], $item->getMediaEntryIds());
        self::assertNull($item->getPrimaryMediaEntryId());
    }
}
