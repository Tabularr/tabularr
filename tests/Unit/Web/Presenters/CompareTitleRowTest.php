<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Config\Model\MediaKind;
use App\Core\Utils\NameMark;
use App\Web\Presenters\CompareTitleRow;
use PHPUnit\Framework\TestCase;

/**
 * What a card of Only on TVDB or Only on TMDB says when the ID a media manager names is gone from the site. A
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
        self::assertStringEndsWith(NameMark::fromStars('*Search Match* below changes only Tabularr\'s match.'), $text);
    }

    /**
     * The warning leads with a sentence that says what happened, with the two things the site did
     * set apart, and the view runs the row's advice on after it, which CompareProvidersViewTest holds.
     */
    public function testAGoneIdLeadsWithASentenceThatSaysWhatHappened(): void
    {
        $gist = CompareTitleRow::goneHtml('TMDB', false, 'Radarr', '13989', true);

        self::assertSame('Radarr names TMDB 13989 for this title, but that ID no longer exists, so TMDB <b>deleted</b> the record or <b>merged</b> it into another title&#039;s record.', $gist);
        self::assertSame('', CompareTitleRow::goneHtml('TMDB', true, 'Radarr', '13989', true), 'A person\'s mark stands before the ID.');
        self::assertSame('', CompareTitleRow::goneHtml('TMDB', false, 'Radarr', '13989', false), 'An ID that is there is no warning.');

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
