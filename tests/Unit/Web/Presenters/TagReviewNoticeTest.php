<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Library\TitleTags\Sync\TagNameResolution;
use App\Library\TitleTags\Sync\TagReviewLanding;
use App\Library\TitleTags\Sync\TagSyncPlanRow;
use App\Library\TitleTags\Sync\TagSyncRowKind;
use App\Web\Presenters\TagReviewNotice;
use PHPUnit\Framework\TestCase;

/** The sentence after an import names where one app tag landed, and counts several. */
final class TagReviewNoticeTest extends TestCase
{
    public function testOneAppTagNamesTheTagItLandedOnAndWhy(): void
    {
        self::assertSame(
            'anime is linked to the new tag Anime. It tags 3 titles.',
            TagReviewNotice::imported([$this->planned('anime', TagNameResolution::created('Anime', false, null))], 3),
        );
        self::assertSame(
            'waiting_for_subs is linked to Waiting For Subs, the earlier tag of Sonarr Main. It tags 1 title. Its tag is restored from Archived.',
            TagReviewNotice::imported([$this->planned('waiting_for_subs', TagNameResolution::formerLink(5, 'Waiting For Subs', 'Sonarr Main', true))], 1),
        );
        self::assertSame(
            'kids is linked to Kids, which Radarr Main also links.',
            TagReviewNotice::imported([$this->planned('kids', TagNameResolution::linkedName(2, 'Kids', 'Radarr Main', false))], 0),
        );
        self::assertSame(
            'hbo is linked to HBO.',
            TagReviewNotice::imported([$this->planned('hbo', TagNameResolution::label(4, 'HBO', false))], 0),
        );
        self::assertSame(
            'anime is linked to Favorite. It tags 2 titles.',
            TagReviewNotice::imported([TagReviewLanding::chosen('Sonarr Main', 'anime', 8, 'Favorite')], 2),
        );
    }

    /**
     * A right-to-left name keeps its own direction in the sentence, so "סרטים בעברית 4K" reads
     * whole and the words around it keep their order, and a name in a left-to-right script stays
     * as it is.
     */
    public function testEachRightToLeftNameIsIsolatedInTheSentence(): void
    {
        $name = 'סרטים בעברית 4K';
        $isolated = "\u{2068}" . $name . "\u{2069}";

        self::assertSame(
            $isolated . ' is linked to the new tag ' . $isolated . '. It tags 2 titles.',
            TagReviewNotice::imported([$this->planned($name, TagNameResolution::created($name, false, null))], 2),
        );
        self::assertSame(
            'kids is linked to Kids, which ' . "\u{2068}סרטים 2\u{2069}" . ' also links.',
            TagReviewNotice::imported([$this->planned('kids', TagNameResolution::linkedName(2, 'Kids', 'סרטים 2', false))], 0),
        );
    }

    public function testSeveralAppTagsAreCounted(): void
    {
        $created = $this->planned('anime', TagNameResolution::created('Anime', false, null));
        $linked = $this->planned('kids', TagNameResolution::label(4, 'Kids', false));

        self::assertSame('2 connection tags imported, 1 as new tags. They make 1,204 assignments.', TagReviewNotice::imported([$created, $linked], 1204));
        self::assertSame('2 connection tags linked to tags here.', TagReviewNotice::imported([$linked, $linked], 0));
    }

    public function testSkippedSaysTheTagsStayOut(): void
    {
        self::assertSame('1 connection tag skipped. The sync leaves it out until you restore it.', TagReviewNotice::skipped(1));
        self::assertSame('3 connection tags skipped. The sync leaves them out until you restore them.', TagReviewNotice::skipped(3));
    }

    private function planned(string $remoteName, TagNameResolution $resolution): TagReviewLanding
    {
        $row = TagSyncPlanRow::landing(TagSyncRowKind::Review, '1', $remoteName, 1, $resolution, null, null, null, null, null);

        return TagReviewLanding::planned('Sonarr Main', $row, $resolution->tagId ?? 99);
    }

    public function testLinkedBatchesKeepTheirTitleCountAndChosenResolutions(): void
    {
        $linked = $this->planned('kids', TagNameResolution::label(4, 'Kids', false));
        self::assertSame('2 connection tags linked to tags here. They make 3 assignments.', TagReviewNotice::imported([$linked, $linked], 3));
        self::assertSame('kids is linked to Kids.', TagReviewNotice::imported([$this->planned('kids', TagNameResolution::chosen(4, 'Kids', false))], 0));
    }
}
