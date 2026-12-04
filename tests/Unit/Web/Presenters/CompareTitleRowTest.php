<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Config\Model\MediaKind;
use App\Web\Presenters\CompareTitleRow;
use PHPUnit\Framework\TestCase;

/**
 * What a card of Missing Titles says when the ID a media manager names is gone from the site. A
 * media manager lists a series under its TVDB ID and a movie under its TMDB ID and cannot change
 * that ID, so only a gone ID of that kind leaves the person something to do in the manager.
 */
final class CompareTitleRowTest extends TestCase
{
    public function testAGoneIdTheManagerListsTheTitleUnderSaysToAddTheTitleAgain(): void
    {
        $text = CompareTitleRow::knows('TMDB', false, 'Radarr', '550', namedGone: true, kind: MediaKind::Movie);

        self::assertStringStartsWith('Search TMDB for the title it was merged into rather than adding this title again.', $text, 'The gist leads the warning, so the advice starts with what to do.');
        self::assertStringContainsString('Radarr lists the movie under that ID and cannot change it, so remove the movie in Radarr without deleting its files, and add it again under the new ID.', $text);
        self::assertStringEndsWith('Search Match below changes only Tabularr\'s match.', $text);
    }

    /**
     * The warning is one paragraph: a sentence that says what happened, with the two things the site
     * did set apart, and the advice after it following a space, in the same text and color.
     */
    public function testAGoneIdIsOneParagraphOfItsGistAndTheAdvice(): void
    {
        $gist = CompareTitleRow::goneHtml('TMDB', false, 'Radarr', '13989', true);

        self::assertSame('Radarr names TMDB 13989 for this title, but that ID no longer exists, so TMDB <b>deleted</b> the record or <b>merged</b> it into another title&#039;s record.', $gist);
        self::assertSame('', CompareTitleRow::goneHtml('TMDB', true, 'Radarr', '13989', true), 'A person\'s mark stands before the ID.');
        self::assertSame('', CompareTitleRow::goneHtml('TMDB', false, 'Radarr', '13989', false), 'An ID that is there is no warning.');

        $row = new CompareTitleRow(4, MediaKind::Movie, '24: Redemption', 2008, '6167', '', 'Search TMDB & add', '', '', namedGone: true, goneHtml: $gist);
        self::assertSame($gist . ' Search TMDB &amp; add', $row->goneMessageHtml());
    }

    public function testAGoneIdTheManagerOnlyReadsLeavesNothingToDoThere(): void
    {
        $text = CompareTitleRow::knows('TMDB', false, 'Sonarr', '314622', namedGone: true, kind: MediaKind::Series);

        self::assertStringContainsString('Sonarr lists the series under its TVDB ID and reads TMDB 314622 from its own metadata source, so it names the new ID once that source does, and nothing is left to do in Sonarr.', $text);
        self::assertStringNotContainsString('remove the', $text);
    }

    public function testAnIdThatIsNotGoneSaysTheSiteMayListTheTitleUnderAnotherName(): void
    {
        self::assertSame('Sonarr names TMDB 314622, so TMDB may list it under another name.', CompareTitleRow::knows('TMDB', false, 'Sonarr', '314622', kind: MediaKind::Series));
    }
}
