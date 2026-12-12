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
 * A file Sonarr manages is on the episode Sonarr has it on. Sonarr numbers its episodes by
 * TheTVDB's aired order alone, and its import is where a person checks which episode a file holds,
 * so a file name that names another episode is out of date: it never sets Sonarr's name, date, or a
 * server's ID aside and never makes the file wait for a person. A file Sonarr does not manage keeps
 * its own name as its evidence.
 *
 * The series is a Happy Endings-like season of thirteen, whose files are named in another order than
 * the aired one, as a DVD or Blu-ray order names them, while Sonarr has each on the aired episode of
 * its number.
 */
final class EpisodeMatchSonarrPlacementTest extends TestCase
{
    /** The episode titles in the order the files are named in. */
    private const array NAMED = [1 => 'Wax Lion', 'Pink Flamingos', 'Karma Chameleon', 'Wound-Up Penguin', 'Crime Dog', 'Muffin Buffalo', 'Barrel Bear', 'Lovesick Ass', 'Safety Canary', 'Lying Pig', 'Cocktail Bunny', 'Totem Mole', 'Caged Bird'];

    /** The episode titles in TheTVDB's aired order, which Sonarr has the files on. */
    private const array AIRED = [1 => 'Wax Lion', 'Karma Chameleon', 'Wound-Up Penguin', 'Pink Flamingos', 'Crime Dog', 'Muffin Buffalo', 'Cocktail Bunny', 'Lying Pig', 'Barrel Bear', 'Lovesick Ass', 'Safety Canary', 'Totem Mole', 'Caged Bird'];

    /**
     * On TheTVDB's aired order, the order Sonarr numbers by, each file Sonarr manages is the aired
     * episode of its number, sure, with Sonarr's placement among its proofs, though its own name and
     * a media server name another episode.
     */
    public function testAFileSonarrManagesIsSureOnTheAiredOrderWhateverItsNameSays(): void
    {
        $matches = self::match(self::files(managed: true, served: 'named'), self::aired(), sonarrOrder: true);

        foreach (self::AIRED as $n => $name) {
            $match = $matches[100 + $n];
            self::assertSame(['1x' . $n], $match->providerIds, 'S01E' . $n . ' is ' . $name . ' in Sonarr.');
            self::assertSame(EpisodeMatchState::Sure, $match->state, 'S01E' . $n);
            self::assertTrue(EpisodeProof::Sonarr->in($match->proofs), 'S01E' . $n);
            self::assertFalse(EpisodeProof::SonarrDiffers->in($match->proofs), 'S01E' . $n . ' keeps Sonarr\'s name, date, and plot.');
            self::assertFalse(EpisodeProof::Conflict->in($match->proofs), 'S01E' . $n);
            self::assertTrue(EpisodeProof::identifies($match->proofs), 'S01E' . $n . ' stays sure on an order TheTVDB marks randomized.');
        }
        self::assertTrue(EpisodeProof::Name->in($matches[102]->proofs), 'Sonarr names the episode as TheTVDB does.');
        self::assertTrue(EpisodeProof::Date->in($matches[102]->proofs));
    }

    /** Sonarr's placement stands where Sonarr gives the episode no title and no date, so only its number names it. */
    public function testAFileSonarrManagesWithNoTitleInSonarrIsStillSureOnTheAiredOrder(): void
    {
        $files = [];
        foreach (self::NAMED as $n => $name) {
            $files[] = self::file($n, '', null, 'Happy Endings (2011) - S01E' . sprintf('%02d', $n) . ' - ' . $name . '.mkv', managed: true);
        }

        $matches = self::match($files, self::aired(), sonarrOrder: true);

        foreach (array_keys(self::AIRED) as $n) {
            self::assertSame(['1x' . $n], $matches[100 + $n]->providerIds, 'S01E' . $n);
            self::assertSame(EpisodeMatchState::Sure, $matches[100 + $n]->state, 'S01E' . $n);
        }
    }

    /**
     * On another provider's order, as TMDB's Blu-ray order the files are named in, a file Sonarr
     * manages finds its episode by Sonarr's name and date, as a sure match of TheTVDB's episode does,
     * and not by the name of its file, with a media server that follows the file names and without.
     */
    public function testAFileSonarrManagesFindsSonarrsEpisodeOnAnotherOrderByItsNameAndDate(): void
    {
        foreach (['named', 'none'] as $served) {
            $matches = self::match(self::files(managed: true, served: $served), self::named());

            foreach (self::AIRED as $n => $name) {
                $match = $matches[100 + $n];
                self::assertSame(['named-' . $name], $match->providerIds, 'S01E' . $n . ' is ' . $name . ' in Sonarr, served ' . $served . '.');
                self::assertSame(EpisodeMatchState::Sure, $match->state, 'S01E' . $n . ', served ' . $served);
                self::assertFalse(EpisodeProof::SonarrDiffers->in($match->proofs), 'S01E' . $n);
            }
        }
    }

    /** A file Sonarr does not manage keeps its own name as its evidence, as it did before. */
    public function testAFileSonarrDoesNotManageKeepsItsOwnNameAsItsEvidence(): void
    {
        $matches = self::match(self::files(managed: false, served: 'named'), self::named());

        foreach (self::NAMED as $n => $name) {
            self::assertSame(['named-' . $name], $matches[100 + $n]->providerIds, 'S01E' . $n);
            self::assertSame($name !== self::AIRED[$n], EpisodeProof::SonarrDiffers->in($matches[100 + $n]->proofs), 'S01E' . $n);
        }
        self::assertSame(EpisodeMatchState::Review, $matches[102]->state, 'Its name and Sonarr\'s episode at its number differ, so a person chooses.');
    }

    /**
     * A person's answer for a file Sonarr manages counts for nothing, while an answer for a file
     * Sonarr does not manage still takes its episode first.
     */
    public function testAnAnswerForAFileSonarrManagesCountsForNothing(): void
    {
        $files = self::files(managed: true, served: 'none');
        $files[2] = self::file(3, self::AIRED[3], self::date(self::AIRED[3]), 'Happy Endings (2011) - S01E03 - ' . self::NAMED[3] . '.mkv', managed: false);
        $answers = [102 => ['1x7'], 103 => ['1x9']];

        $matches = self::match(array_values($files), self::aired(), sonarrOrder: true, answers: $answers);

        self::assertSame(['1x2'], $matches[102]->providerIds, 'Sonarr has it on S01E02.');
        self::assertSame(EpisodeMatchState::Sure, $matches[102]->state);
        self::assertSame(['1x9'], $matches[103]->providerIds, 'Sonarr does not manage this file, so the answer stands.');
        self::assertSame(EpisodeMatchState::Person, $matches[103]->state);
    }

    /**
     * @param 'named'|'none' $served Whether a media server shows each file as the episode its name gives.
     * @return list<FileEpisode> Each file named after the episode of its number in the named order, with
     *                           Sonarr's name and date of the aired episode of the same number.
     */
    private static function files(bool $managed, string $served): array
    {
        $files = [];
        foreach (self::NAMED as $n => $name) {
            $files[] = self::file(
                $n,
                self::AIRED[$n],
                self::date(self::AIRED[$n]),
                'Happy Endings (2011) - S01E' . sprintf('%02d', $n) . ' - ' . $name . '.mkv',
                $served === 'named' ? ['named-' . $name] : [],
                $managed,
            );
        }

        return $files;
    }

    /** @return list<MetadataProviderEpisode> TheTVDB's aired order, which Sonarr numbers by. */
    private static function aired(): array
    {
        return array_values(array_map(static fn(int $n, string $name): MetadataProviderEpisode => new MetadataProviderEpisode(1, $n, null, '1x' . $n, $name, self::date($name), null), array_keys(self::AIRED), self::AIRED));
    }

    /** @return list<MetadataProviderEpisode> Another provider's order, the one the files are named in. */
    private static function named(): array
    {
        return array_values(array_map(static fn(int $n, string $name): MetadataProviderEpisode => new MetadataProviderEpisode(1, $n, null, 'named-' . $name, $name, self::date($name), null), array_keys(self::NAMED), self::NAMED));
    }

    private static function date(string $name): string
    {
        $at = array_flip(self::AIRED)[$name];

        return date('Y-m-d', strtotime('2011-04-13 +' . (7 * ($at - 1)) . ' days UTC'));
    }

    /** @param list<string> $serverIds */
    private static function file(int $number, string $name, ?string $date, string $fileName, array $serverIds = [], bool $managed = false): FileEpisode
    {
        return new FileEpisode(100 + $number, 1, $number, null, $name, $date, null, [100 + $number], $fileName, $serverIds, '', $managed);
    }

    /**
     * @param list<FileEpisode> $files
     * @param list<MetadataProviderEpisode> $targets
     * @param array<int, list<string>> $answers
     * @return array<int, EpisodeMatch>
     */
    private static function match(array $files, array $targets, bool $sonarrOrder = false, array $answers = []): array
    {
        return (new EpisodeMatchRun($files, $targets, ['Happy Endings'], false, $answers, $sonarrOrder))->run();
    }
}
