<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags\Sync;

use App\Library\TitleTags\Sync\TagNameIndex;
use PHPUnit\Framework\TestCase;

/** Labels, link names, claims, and what a remote delete does to them before new tags resolve. */
final class TagNameIndexTest extends TestCase
{
    public function testLabelsAndClaimsCompareWithoutCaseOrExtraSpaces(): void
    {
        $index = self::index();

        self::assertSame(1, $index->tagWithLabel('  KIDS ')['id'] ?? null);
        self::assertTrue($index->isTaken('kids'));
        self::assertFalse($index->isTaken('Kids TV'));

        $index->claim('Kids TV');

        self::assertTrue($index->isTaken('kids  tv'));
        self::assertNull($index->tagWithLabel('Kids TV'), 'a claim is not a tag yet');
    }

    public function testOnlyATagNoLinkHoldsIsReachedByLabel(): void
    {
        $index = new TagNameIndex(
            [
                ['id' => 1, 'label' => 'Kids', 'label_normalized' => 'kids', 'is_archived' => 0, 'archive_kind' => null],
                ['id' => 2, 'label' => 'Anime', 'label_normalized' => 'anime', 'is_archived' => 0, 'archive_kind' => null],
            ],
            [['connection_id' => 2, 'connection_name' => 'B', 'remote_name' => '', 'tag_id' => 1]],
        );

        self::assertNull($index->unlinkedTagWithLabel('kids'), 'a link with no name still holds the tag');
        self::assertSame(2, $index->unlinkedTagWithLabel('ANIME')['id'] ?? null);

        $index->markLinked(2);
        self::assertNull($index->unlinkedTagWithLabel('anime'));

        $index->applyRemoteDelete(1, false);
        self::assertSame(1, $index->unlinkedTagWithLabel('kids')['id'] ?? null, 'its gone links no longer hold it');
    }

    public function testALinkWithNoRemoteNameIsNotIndexed(): void
    {
        $index = new TagNameIndex(
            [['id' => 1, 'label' => 'Kids', 'label_normalized' => 'kids', 'is_archived' => 0, 'archive_kind' => null]],
            [['connection_id' => 2, 'connection_name' => 'B', 'remote_name' => '', 'tag_id' => 1]],
        );

        self::assertNull($index->linkedElsewhere('', 1));
    }

    public function testARemoteArchiveAndARemoteDeleteChangeWhatResolves(): void
    {
        $index = self::index();

        $index->applyRemoteDelete(1, false);
        self::assertSame(['archived' => true, 'kind' => 'remote_deleted'], [
            'archived' => $index->tagWithLabel('kids')['archived'] ?? null,
            'kind' => $index->tagWithLabel('kids')['archive_kind'] ?? null,
        ]);
        self::assertTrue($index->linkedElsewhere('kids', 9)['tag']['archived'] ?? false);

        $index->applyRemoteDelete(1, true);
        self::assertNull($index->tagWithLabel('kids'));
        self::assertFalse($index->isTaken('Kids'));
        self::assertNull($index->linkedElsewhere('kids', 9), 'a link to a deleted tag lands nowhere');

        $index->applyRemoteDelete(99, true);
    }

    public function testATagIsFoundByItsIdUntilARemoteDeleteRemovesIt(): void
    {
        $index = self::index();

        self::assertSame('Kids', $index->tagById(1)['label'] ?? null);
        self::assertNull($index->tagById(2));
        $index->applyRemoteDelete(1, true);
        self::assertNull($index->tagById(1));
    }

    /** An unnamed link does not hide the named links that follow it. */
    public function testUnnamedLinkLeavesLaterUnicodeNamesAvailable(): void
    {
        $index = new TagNameIndex(
            [['id' => 1, 'label' => 'Shows', 'label_normalized' => 'shows', 'is_archived' => 0, 'archive_kind' => null]],
            [
                ['connection_id' => 2, 'connection_name' => 'First', 'remote_name' => '', 'tag_id' => 1],
                ['connection_id' => 3, 'connection_name' => 'Second', 'remote_name' => 'ÉTÉ', 'tag_id' => 1],
            ],
        );

        self::assertSame('Second', $index->linkedElsewhere('Été', 9)['connection_name'] ?? null);
        self::assertSame(1, $index->linkedElsewhere('été', 9)['tag']['id'] ?? null);
        self::assertNull($index->linkedElsewhere('été', 3));
    }

    /** Former links choose the lowest connection id and omit missing tags. */
    public function testFormerLinkOrderDoesNotDependOnInsertionOrder(): void
    {
        $index = new TagNameIndex(
            [
                ['id' => 1, 'label' => 'First', 'label_normalized' => 'first', 'is_archived' => 0, 'archive_kind' => null],
                ['id' => 2, 'label' => 'Second', 'label_normalized' => 'second', 'is_archived' => 0, 'archive_kind' => null],
            ],
            [],
            [
                ['connection_id' => 8, 'connection_name' => 'Eight', 'remote_name' => 'ÉTÉ', 'tag_id' => 2],
                ['connection_id' => 1, 'connection_name' => 'Missing', 'remote_name' => 'ÉTÉ', 'tag_id' => 99],
                ['connection_id' => 3, 'connection_name' => 'Three', 'remote_name' => 'ÉTÉ', 'tag_id' => 1],
            ],
        );

        self::assertSame('Three', $index->formerLinkElsewhere('Été', 9)['connection_name'] ?? null);
        self::assertSame(1, $index->formerLinkElsewhere('été', 9)['tag']['id'] ?? null);
        self::assertSame(2, $index->formerLinkElsewhere('été', 3)['tag']['id'] ?? null);
        self::assertNull($index->takeFormerLink('été', 1));
        self::assertSame(1, $index->takeFormerLink('été', 3)['tag']['id'] ?? null);
        self::assertNull($index->takeFormerLink('été', 3));
        self::assertSame(2, $index->takeFormerLink('Été', 8)['tag']['id'] ?? null);
    }

    private static function index(): TagNameIndex
    {
        return new TagNameIndex(
            [['id' => 1, 'label' => 'Kids', 'label_normalized' => 'kids', 'is_archived' => 0, 'archive_kind' => null]],
            [['connection_id' => 2, 'connection_name' => 'B', 'remote_name' => 'kids', 'tag_id' => 1]],
        );
    }
}
