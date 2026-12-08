<?php

declare(strict_types=1);

namespace Tests\Unit\Library\EpisodeGuard;

use App\Library\EpisodeGuard\ShownEpisode;
use App\Library\EpisodeGuard\ShownEpisodeKind;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The wrong episode guard's rule: the server's id, name, and date all have to speak against the file. */
final class ShownEpisodeTest extends TestCase
{
    #[DataProvider('cases')]
    public function testTheGuardSpeaksOnlyWhereEveryPartDisagrees(?ShownEpisodeKind $kind, bool $idContradicts, bool $unidentified, string $title, ?string $date): void
    {
        $shown = new ShownEpisode(1, $idContradicts, $unidentified, $title, $date, ['Salt and Copper', 'Salt & Copper'], ['2024-02-01', '2024-02-02'], null);

        self::assertSame($kind, $shown->kind());
    }

    /** @return iterable<string, array{ShownEpisodeKind|null, bool, bool, string, string|null}> */
    public static function cases(): iterable
    {
        yield 'another episode' => [ShownEpisodeKind::Another, true, false, 'The Amber Gate', '2024-01-01'];
        yield 'the id agrees' => [null, false, false, 'The Amber Gate', '2024-01-01'];
        yield 'the name agrees' => [null, true, false, 'Salt and Copper', '2024-01-01'];
        yield 'a similar name agrees' => [null, true, false, 'Salt and Copper!', '2024-01-01'];
        yield 'the date agrees' => [null, true, false, 'The Amber Gate', '2024-02-03'];
        yield 'no date to compare' => [null, true, false, 'The Amber Gate', null];
        yield 'a name that says nothing, for a file whose name does' => [ShownEpisodeKind::Another, true, false, 'Episode 4', '2024-01-01'];
        yield 'matched to nothing' => [ShownEpisodeKind::Unmatched, false, true, 'Episode 2', null];
        yield 'matched to nothing, with the right name from another source' => [null, false, true, 'Salt and Copper', null];
    }

    public function testTwoNamesThatSayNothingContradictNothing(): void
    {
        self::assertNull((new ShownEpisode(1, true, false, 'Episode 4', '2024-01-01', ['Episode 17'], ['2024-06-01'], null))->kind());
    }

    public function testAnUnmatchedEpisodeWithNoNameToShowIsLeftAlone(): void
    {
        self::assertNull((new ShownEpisode(1, false, true, 'Episode 16', null, ['Episode 16', 'TBA'], ['2024-06-01'], null))->kind());
    }

    public function testAPartOfAJoinedNameAgrees(): void
    {
        self::assertNull((new ShownEpisode(1, true, false, 'Pizza Delivery', '2024-01-01', ['Boating School / Pizza Delivery'], ['2024-06-01'], null))->kind());
    }

    /**
     * Happy Endings' file titled "Of Mice and Jazz-Kwon-Do" is shown by Plex as "Dave of the Dead",
     * which aired the same night. Where the file's own name names the episode, a server's other ID
     * and name make it wrong, though the dates agree.
     */
    public function testAFileWhoseNameNamesTheEpisodeIsShownWrongOnTheSameDay(): void
    {
        $shown = static fn(bool $titleNamed): ?ShownEpisodeKind => (new ShownEpisode(1, true, false, 'Dave of the Dead', '2011-05-04', ['Of Mice & Jazz-Kwon-Do'], ['2011-05-04'], null, 7, $titleNamed))->kind();

        self::assertNull($shown(false), 'A date that agrees leaves the server alone.');
        self::assertSame(ShownEpisodeKind::Another, $shown(true));
    }
}
