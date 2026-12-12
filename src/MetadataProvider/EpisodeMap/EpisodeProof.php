<?php

declare(strict_types=1);

namespace App\MetadataProvider\EpisodeMap;

/**
 * What an episode match rests on, a bit of a mask that `metadataprovider_entry_matches.proofs_json` stores by name.
 *
 * {@see agreeing()} counts the proofs that make a match sure. `Number` is never one of them, since
 * two sources may number different episodes alike, and `Conflict` refutes the match. `SonarrDiffers`
 * is none either, because it says what the merge takes of Sonarr and not why the match holds.
 * `Sonarr` makes a match sure on its own, see {@see self::Sonarr}.
 */
enum EpisodeProof: int
{
    /** A media server names the provider's episode id, and a name or a date agrees. */
    case ServerId = 1;

    /** The provider answers with this episode for the id another provider holds it under. */
    case ConvertedId = 2;

    /** Both sides name the episode alike, by letters and digits. */
    case Name = 4;

    /** The names share most of their words, clearly ahead of any other episode's. */
    case Similar = 8;

    /** Both sides date the episode alike. */
    case Date = 16;

    /** The file runs as long as the provider's episode, and few others do. */
    case Runtime = 32;

    /** The episode stands as far from its matched neighbors on both sides. */
    case Place = 64;

    /** The provider numbers the episode as the file does. */
    case Number = 128;

    /** A name and a date, a far date alone, or the unlike name of a special, say this is another episode. */
    case Conflict = 256;

    /**
     * The file's own name names this episode, and Sonarr another, so Sonarr's name, date, and plot are
     * not the entry's. A media server that matched the file agrees with its name. Only a file Sonarr
     * does not manage has it, because a file Sonarr manages is on the episode Sonarr has it on.
     */
    case SonarrDiffers = 512;

    /**
     * Sonarr lists the file on this episode of TheTVDB's aired order, the only order Sonarr numbers
     * by, so the match is sure: Sonarr's import is where a person checks which episode a file holds,
     * and a file name that names another episode is out of date.
     */
    case Sonarr = 1024;

    /** How many agreeing proofs a mask holds. The two name proofs count as one. */
    public static function agreeing(int $mask): int
    {
        $count = ($mask & (self::Name->value | self::Similar->value)) !== 0 ? 1 : 0;
        foreach ([self::ServerId, self::ConvertedId, self::Date, self::Runtime, self::Place] as $proof) {
            $count += ($mask & $proof->value) !== 0 ? 1 : 0;
        }

        return $count;
    }

    /**
     * Whether a mask holds a proof of which episode the file is that does not rest on a number: a
     * name, a similar name, a date, an ID converted from another provider, or Sonarr's placement of
     * the file, which a person checked when Sonarr imported it. A match on an order
     * whose numbers its provider does not trust stays sure on one of these, see
     * `EpisodeMapBuilder::doubted()`, and a media server's cell counts a sure match as proof by the
     * same five, see `ShownEpisodeRepository::PROVED`.
     */
    public static function identifies(int $mask): bool
    {
        return ($mask & (self::Name->value | self::Similar->value | self::Date->value | self::ConvertedId->value | self::Sonarr->value)) !== 0;
    }

    /**
     * The proofs of a mask by the names the builders show, in the order of their strength.
     *
     * @return list<string>
     */
    public static function labelsOf(int $mask): array
    {
        return array_values(array_map(
            static fn(self $proof): string => $proof->label(),
            array_filter(self::cases(), static fn(self $proof): bool => $proof->in($mask)),
        ));
    }

    /** @param list<string> $labels */
    public static function maskOf(array $labels): int
    {
        $mask = 0;
        foreach (self::cases() as $proof) {
            $mask |= in_array($proof->label(), $labels, true) ? $proof->value : 0;
        }

        return $mask;
    }

    public function label(): string
    {
        return match ($this) {
            self::ServerId    => 'Server ID',
            self::ConvertedId => 'Converted ID',
            self::Name        => 'Name',
            self::Similar     => 'Similar Name',
            self::Date        => 'Date',
            self::Runtime     => 'Runtime',
            self::Place       => 'Place',
            self::Number      => 'Number',
            self::Conflict    => 'Conflict',
            self::SonarrDiffers => 'Sonarr Differs',
            self::Sonarr      => 'Sonarr',
        };
    }

    public function in(int $mask): bool
    {
        return ($mask & $this->value) !== 0;
    }
}
