<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles;

use App\MediaProcessing\Subtitles\SubtitleTrack;
use App\MediaProcessing\Subtitles\SubtitleTrackCollection;
use PHPUnit\Framework\TestCase;

final class SubtitleTrackCollectionTest extends TestCase
{
    // -------------------------------------------------------------------------
    // Construction
    // -------------------------------------------------------------------------

    public function testEmptyConstructionIsEmpty(): void
    {
        $col = new SubtitleTrackCollection();
        $this->assertTrue($col->isEmpty());
        $this->assertCount(0, $col);
    }

    public function testConstructionWithTracks(): void
    {
        $col = new SubtitleTrackCollection([new SubtitleTrack(), new SubtitleTrack()]);
        $this->assertFalse($col->isEmpty());
        $this->assertCount(2, $col);
    }

    // -------------------------------------------------------------------------
    // add()
    // -------------------------------------------------------------------------

    public function testAddIncreasesCount(): void
    {
        $col = new SubtitleTrackCollection();
        $col->add(new SubtitleTrack());
        $this->assertCount(1, $col);
    }

    public function testAddDoesNotAffectOtherInstances(): void
    {
        $a = new SubtitleTrackCollection();
        $b = new SubtitleTrackCollection();

        $a->add(new SubtitleTrack());

        $this->assertCount(0, $b);
    }

    // -------------------------------------------------------------------------
    // toArray()
    // -------------------------------------------------------------------------

    public function testToArrayReturnsAllTracks(): void
    {
        $t1 = new SubtitleTrack();
        $t1->setLanguage('eng');
        $t2 = new SubtitleTrack();
        $t2->setLanguage('jpn');

        $col = new SubtitleTrackCollection([$t1, $t2]);
        $arr = $col->toArray();

        $this->assertSame('eng', $arr[0]->getLanguage());
        $this->assertSame('jpn', $arr[1]->getLanguage());
    }

    // -------------------------------------------------------------------------
    // filter(). Must not mutate original (#8)
    // -------------------------------------------------------------------------

    public function testFilterReturnsNewInstance(): void
    {
        $col = new SubtitleTrackCollection([new SubtitleTrack(), new SubtitleTrack()]);
        $filtered = $col->filter(fn(SubtitleTrack $t) => false);

        $this->assertNotSame($col, $filtered);
    }

    public function testFilterDoesNotMutateOriginal(): void
    {
        $t1 = new SubtitleTrack();
        $t1->setLanguage('eng');
        $t2 = new SubtitleTrack();
        $t2->setLanguage('jpn');

        $col = new SubtitleTrackCollection([$t1, $t2]);
        $col->filter(fn(SubtitleTrack $t) => $t->getLanguage() === 'eng');

        $this->assertCount(2, $col); // original unchanged
    }

    public function testFilterReturnMatchingTracksOnly(): void
    {
        $t1 = new SubtitleTrack();
        $t1->setLanguage('eng');
        $t2 = new SubtitleTrack();
        $t2->setLanguage('jpn');

        $col = new SubtitleTrackCollection([$t1, $t2]);
        $filtered = $col->filter(fn(SubtitleTrack $t) => $t->getLanguage() === 'eng');

        $this->assertCount(1, $filtered);
        $this->assertSame('eng', $filtered->toArray()[0]->getLanguage());
    }

    public function testFilterWithNoMatchesReturnsEmptyCollection(): void
    {
        $col = new SubtitleTrackCollection([new SubtitleTrack()]);
        $filtered = $col->filter(fn() => false);

        $this->assertTrue($filtered->isEmpty());
    }

    // -------------------------------------------------------------------------
    // Iterable
    // -------------------------------------------------------------------------

    public function testCollectionIsIterable(): void
    {
        $t1 = new SubtitleTrack();
        $t1->setId(1);
        $t2 = new SubtitleTrack();
        $t2->setId(2);

        $col = new SubtitleTrackCollection([$t1, $t2]);
        $ids = [];
        foreach ($col as $track) {
            $ids[] = $track->getId();
        }

        $this->assertSame([1, 2], $ids);
    }
}
