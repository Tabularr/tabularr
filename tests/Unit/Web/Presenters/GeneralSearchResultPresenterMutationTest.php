<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Models\GeneralSearchResult;
use App\Web\Presenters\GeneralSearchResultPresenter;
use PHPUnit\Framework\TestCase;

/** Search headlines preserve partial ordinals and omit absent release years. */
final class GeneralSearchResultPresenterMutationTest extends TestCase
{
    /** Search results omit unavailable years without suppressing internal title text. */
    public function testAbsentAndZeroYearsDoNotAppearInEitherLine(): void
    {
        foreach ([null, 0, -1] as $year) {
            self::assertSame('Title', GeneralSearchResultPresenter::title($this->hit('movie', 'Title', $year)));
            self::assertSame(['Episode'], GeneralSearchResultPresenter::meta($this->hit('episode', 'Title', $year)));
        }
        self::assertSame('Title (2000) part (2026)', GeneralSearchResultPresenter::title($this->hit('album', 'Title (2000) part', 2026)));
    }

    /** Partial episode ordinals retain their available number. */
    public function testPartialAndAbsentEpisodeOrdinalsDoNotBecomeZero(): void
    {
        self::assertSame('S03: Title', GeneralSearchResultPresenter::title($this->hit('episode', 'Title', null, 3)));
        self::assertSame('E00: Title', GeneralSearchResultPresenter::title($this->hit('episode', 'Title', null, null, 0)));
        self::assertSame('-', GeneralSearchResultPresenter::title($this->hit('episode', '', null)));
        self::assertSame('Title', GeneralSearchResultPresenter::title($this->hit('episode', 'Title', null)));
    }

    /** Search fixtures pin the requested identity without external metadata. */
    private function hit(string $type, string $title, ?int $year, ?int $volume = null, ?int $entry = null): GeneralSearchResult
    {
        return new GeneralSearchResult(
            entityType: $type,
            entityId: 1,
            mediaTitleId: 1,
            title: $title,
            parentTitle: '',
            artist: '',
            titlePath: '/library/example',
            releaseYear: $year,
            tvdbId: null,
            tmdbId: null,
            imdbId: null,
            volumeNumber: $volume,
            entryNumber: $entry,
        );
    }
}
