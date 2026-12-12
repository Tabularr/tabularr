<?php

declare(strict_types=1);

namespace Tests\Unit\MetadataProvider\EpisodeMap;

use App\MetadataProvider\EpisodeMap\EpisodeMatch;
use App\MetadataProvider\EpisodeMap\EpisodeMatchRun;
use App\MetadataProvider\EpisodeMap\EpisodeMatchState;
use App\MetadataProvider\EpisodeMap\EpisodeProof;
use App\MetadataProvider\EpisodeMap\FileEpisode;
use App\MetadataProvider\Models\MetadataProviderEpisode;
use PHPUnit\Framework\TestCase;

/**
 * On a TMDB order, a file Sonarr manages takes, sure, the TMDB episode that TMDB itself links to the
 * TheTVDB episode Sonarr has the file on, even where TMDB's title and date of that episode differ
 * from Sonarr's (owner, 2026-12-12, OPEN_PICKS 559 2). The match waits for a person only where TMDB
 * has no link to that episode, or links it to more than one, which Tabularr keeps as no link. The link
 * is the file's converted ID, which the map reads only while it is of the TheTVDB episode the file's
 * TheTVDB match is sure of, see {@see \App\MetadataProvider\EpisodeMap\EpisodeMapRepository::conversions()}.
 *
 * The series is Frasier's season 11, whose episodes 10 to 12 TMDB lists as "Untitled Draft Ten" and
 * two more, with no air date, while Sonarr gives TheTVDB's titles and dates.
 */
final class EpisodeMatchTmdbLinkTest extends TestCase
{
    /** TheTVDB's titles of season 11, which Sonarr gives each file. */
    private const array SONARR = [8 => 'Murder Most Maris', 9 => 'Guns N\' Neuroses', 10 => 'Caught in the Act', 11 => 'Frasier-Lite', 12 => 'Match Game'];

    /** TMDB's titles of the same episodes, three of them placeholders it never put right. */
    private const array TMDB = [8 => 'Murder Most Maris', 9 => 'Guns N\' Neuroses', 10 => 'Untitled Draft Ten', 11 => 'Untitled Draft Eleven', 12 => 'Untitled Draft Twelve'];

    /** A file Sonarr manages with TMDB's link to its TheTVDB episode is sure on that TMDB episode. */
    public function testAFileSonarrManagesTakesTheEpisodeTmdbLinksToSonarrsEpisode(): void
    {
        $matches = self::match(self::files(managed: true));

        foreach (array_keys(self::SONARR) as $n) {
            $match = $matches[100 + $n];
            self::assertSame(['tmdb-' . $n], $match->providerIds, 'S11E' . $n);
            self::assertSame(EpisodeMatchState::Sure, $match->state, 'S11E' . $n);
            self::assertFalse(EpisodeProof::Conflict->in($match->proofs), 'S11E' . $n);
        }
        foreach ([10, 11, 12] as $n) {
            self::assertTrue(EpisodeProof::ConvertedId->in($matches[100 + $n]->proofs), 'S11E' . $n . ' is TMDB\'s link.');
            self::assertTrue(EpisodeProof::Sonarr->in($matches[100 + $n]->proofs), 'S11E' . $n . ' follows Sonarr\'s episode.');
        }
    }

    /**
     * The link wins over a title and a date that name another TMDB episode, because it is TMDB's own
     * answer for the episode Sonarr has the file on.
     */
    public function testTheLinkWinsOverATitleThatNamesAnotherEpisode(): void
    {
        $files = self::files(managed: true);
        // TMDB links Sonarr's S11E10 to its S11E9 and S11E9 to S11E10, as a swap on TMDB's side.
        $files[1] = self::file(9, 'tmdb-10', true);
        $files[2] = self::file(10, 'tmdb-9', true);

        $matches = self::match(array_values($files));

        self::assertSame(['tmdb-10'], $matches[109]->providerIds);
        self::assertSame(EpisodeMatchState::Sure, $matches[109]->state);
        self::assertSame(['tmdb-9'], $matches[110]->providerIds);
        self::assertSame(EpisodeMatchState::Sure, $matches[110]->state);
    }

    /** Without TMDB's link, the episodes whose titles and dates differ still wait for a person. */
    public function testWithoutALinkTheEpisodesThatDifferWait(): void
    {
        $matches = self::match(self::files(managed: true, converted: false));

        self::assertSame(EpisodeMatchState::Sure, $matches[108]->state);
        foreach ([10, 11, 12] as $n) {
            self::assertSame(EpisodeMatchState::Review, $matches[100 + $n]->state, 'S11E' . $n);
        }
    }

    /** A file Sonarr does not manage is matched as before, its own name first, so its converted ID is no Sonarr proof. */
    public function testAFileSonarrDoesNotManageIsNotTakenByTheLink(): void
    {
        $unmanaged = self::match(self::files(managed: false));
        self::assertFalse(EpisodeProof::Sonarr->in($unmanaged[110]->proofs));
    }

    /** @return list<FileEpisode> */
    private static function files(bool $managed, bool $converted = true): array
    {
        $files = [];
        foreach (array_keys(self::SONARR) as $n) {
            $files[] = self::file($n, $converted ? 'tmdb-' . $n : '', $managed);
        }

        return $files;
    }

    private static function file(int $n, string $convertedId, bool $managed): FileEpisode
    {
        $name = self::SONARR[$n];

        return new FileEpisode(
            100 + $n,
            11,
            $n,
            null,
            $name,
            self::date($n),
            null,
            [100 + $n],
            'Frasier (1993) - S11E' . sprintf('%02d', $n) . ' - ' . $name . '.mkv',
            [],
            $convertedId,
            $managed,
        );
    }

    private static function date(int $n): string
    {
        return (new \DateTimeImmutable('2003-11-25 UTC'))->modify('+' . (7 * ($n - 8)) . ' days')->format('Y-m-d');
    }

    /**
     * @param list<FileEpisode> $files
     * @return array<int, EpisodeMatch>
     */
    private static function match(array $files): array
    {
        $targets = [];
        foreach (self::TMDB as $n => $name) {
            $targets[] = new MetadataProviderEpisode(11, $n, null, 'tmdb-' . $n, $name, $n >= 10 ? null : self::date($n), null);
        }

        return (new EpisodeMatchRun($files, $targets, ['Frasier'], false))->run();
    }
}
