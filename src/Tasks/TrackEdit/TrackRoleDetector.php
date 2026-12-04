<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit;

/**
 * Decides whether a track is a commentary, SDH or forced track, from its title and flags.
 *
 * The compiler and the builder's tips both read these rules, so a tip describes what the
 * engine does. Matching ignores case. A word matches when no letter touches it on either
 * side, so `[CC]`, `CC_DSNP` and `SDH2` match while `McCaleb` does not. The word lists are
 * measured against the reference library.
 */
final class TrackRoleDetector
{
    /** A title containing this text, anywhere and in any case, marks a commentary track. */
    public const string COMMENTARY_TEXT = 'commentary';

    /** @var list<string> Words in a title that mark an SDH track. */
    public const array SDH_WORDS = ['SDH', 'CC', 'HoH'];

    /** @var list<string> Words in a title that mark a forced track. */
    public const array FORCED_WORDS = ['Forced'];

    /** @var list<string> Words that mark a signs track, which counts as forced. */
    public const array SIGNS_WORDS = ['Signs', 'Sign'];

    /** @var list<string> Words that mark a songs subtitle, which counts as forced as a signs track does. */
    public const array FORCED_SONG_WORDS = ['Songs', 'Song', ...self::SIGNS_AND_SONGS_WORDS];

    /** @var list<string> Words that name signs and songs at once. */
    private const array SIGNS_AND_SONGS_WORDS = ['S&S', 'S & S'];

    /** @var list<string> Words that mark a full track, which a signs or a songs word does not make forced. */
    public const array DIALOGUE_WORDS = ['Dialogue', 'Dialogues', 'Dialog', 'Dialogs'];

    /** The other word that marks a full track. */
    public const string FULL_WORD = 'Full';

    /** @var list<string> Words that say a full track has its songs or lacks them, as in "With Songs". */
    public const array SONGS_ASIDE_WORDS = ['With', 'Without', 'No', 'W'];

    /** @var list<string> Titles that identify descriptive audio. */
    public const array DESCRIPTIVE_WORDS = ['Audio Description', 'Descriptive Audio', 'Described Audio', 'AD'];

    /** @var list<string> Titles that identify songs without full dialogue. */
    public const array SONG_WORDS = ['Song', 'Songs', 'Lyrics', 'Karaoke'];

    /** @var list<string> The flags {@see flagsOfTitle()} can give. */
    public const array FLAGS_OF_TITLES = ['commentary', 'visual_impaired', 'hearing_impaired'];

    public function isCommentaryByTitle(TrackSnapshot $track): bool
    {
        return stripos($track->title, self::COMMENTARY_TEXT) !== false;
    }

    public function isSdhByTitle(TrackSnapshot $track): bool
    {
        return $this->containsWord($track->title, self::SDH_WORDS);
    }

    /** Explicit full titles include Full and Dialogue with Signs, or a standalone Dialogue label. */
    public function isFullDialogueByTitle(TrackSnapshot $track): bool
    {
        return $this->containsWord($track->title, [self::FULL_WORD])
            || ($this->containsWord($track->title, self::DIALOGUE_WORDS)
                && ($this->containsWord($track->title, self::SIGNS_WORDS)
                    || in_array(strtolower(trim($track->title)), array_map(strtolower(...), self::DIALOGUE_WORDS), true)));
    }

    public function isSongsOnly(TrackSnapshot $track): bool
    {
        return $this->containsWord($track->title, self::SONG_WORDS)
            && !$this->containsWord($track->title, [...self::DIALOGUE_WORDS, self::FULL_WORD]);
    }

    public function isDescriptive(TrackSnapshot $track): bool
    {
        return $track->flag('visual_impaired') === TrackFlagState::KnownTrue
            || $this->containsWord($track->title, self::DESCRIPTIVE_WORDS);
    }

    /** Combined roles remain independent in a deterministic selection signature. */
    public function selectionSignature(TrackSnapshot $track): string
    {
        $roles = [];
        if ($this->isCommentary($track)) {
            $roles[] = 'commentary';
        }
        if ($track->streamKind === StreamKind::Audio && $this->isDescriptive($track)) {
            $roles[] = 'descriptive';
        }
        if ($track->streamKind === StreamKind::Text) {
            if ($this->isForced($track)) {
                $roles[] = 'forced';
            }
            if ($this->isSdh($track)) {
                $roles[] = 'sdh';
            }
            if ($this->isSongsOnly($track)) {
                $roles[] = 'songs';
            }
        }
        return $roles === [] ? 'regular' : implode('+', $roles);
    }

    /** A commentary track carries the commentary flag or says commentary in its title. */
    public function isCommentary(TrackSnapshot $track): bool
    {
        if ($track->flag('commentary') === TrackFlagState::KnownTrue) {
            return true;
        }

        return $this->isCommentaryByTitle($track);
    }

    /** Descriptive audio carries the visual impaired flag. */
    public function isDescriptiveAudio(TrackSnapshot $track): bool
    {
        return $track->streamKind === StreamKind::Audio && $track->flag('visual_impaired') === TrackFlagState::KnownTrue;
    }

    /** An SDH track carries the hearing impaired flag or has an SDH word in its title. */
    public function isSdh(TrackSnapshot $track): bool
    {
        if ($track->flag('hearing_impaired') === TrackFlagState::KnownTrue) {
            return true;
        }

        return $this->isSdhByTitle($track);
    }

    /**
     * A title marks a forced track when it has the word Forced, or a signs or a songs word
     * without a word that marks a full track.
     *
     * A title such as "Dialogue & Signs" names a full track, and setting forced on it would
     * make a player show every line. A songs word marks subtitles alone, and not in a title
     * such as "With Songs" or one that names a commentary.
     */
    public function isForcedByTitle(TrackSnapshot $track): bool
    {
        return $this->titleNamesForced($track->streamKind, $track->title);
    }

    /** Whether a title marks a track of the kind forced, for a title no track carries yet. */
    public function titleNamesForced(StreamKind $kind, string $title): bool
    {
        if ($this->containsWord($title, self::FORCED_WORDS)) {
            return true;
        }

        if ($this->containsWord($title, [...self::DIALOGUE_WORDS, self::FULL_WORD])) {
            return false;
        }

        return $this->containsWord($title, self::SIGNS_WORDS) || $this->namesSongs($kind, $title);
    }

    /** Whether a subtitle's title names songs, rather than a full track with its songs or without them. */
    private function namesSongs(StreamKind $kind, string $title): bool
    {
        return $kind === StreamKind::Text
            && $this->containsWord($title, self::FORCED_SONG_WORDS)
            && !$this->containsWord($title, self::SONGS_ASIDE_WORDS)
            && stripos($title, self::COMMENTARY_TEXT) === false;
    }

    /**
     * What a forced track shows, by its title: `:signs` when it names signs and no songs,
     * `:songs` when it names songs and no signs, and '' for anything else. `S&S` names both.
     */
    public function forcedPart(TrackSnapshot $track): string
    {
        if ($this->containsWord($track->title, [...self::DIALOGUE_WORDS, self::FULL_WORD])) {
            return '';
        }
        $signs = $this->containsWord($track->title, self::SIGNS_WORDS);
        $songs = $this->containsWord($track->title, self::FORCED_SONG_WORDS);
        if ($signs === $songs || $this->containsWord($track->title, self::SIGNS_AND_SONGS_WORDS)) {
            return '';
        }

        return $signs ? ':signs' : ($this->namesSongs($track->streamKind, $track->title) ? ':songs' : '');
    }

    /**
     * The flags a title gives a track, as the roles read it. The forced flag is not among them,
     * because setting it changes what a player shows.
     *
     * @return list<string>
     */
    public function flagsOfTitle(StreamKind $kind, string $title): array
    {
        $flags = [];
        if ($kind !== StreamKind::Video && stripos($title, self::COMMENTARY_TEXT) !== false) {
            $flags[] = 'commentary';
        }
        if ($kind === StreamKind::Audio && $this->containsWord($title, self::DESCRIPTIVE_WORDS)) {
            $flags[] = 'visual_impaired';
        }
        if ($kind === StreamKind::Text && $this->containsWord($title, self::SDH_WORDS)) {
            $flags[] = 'hearing_impaired';
        }

        return $flags;
    }

    /** A forced track carries the forced flag or has a title that marks it forced. */
    public function isForced(TrackSnapshot $track): bool
    {
        if ($track->flag('forced') === TrackFlagState::KnownTrue) {
            return true;
        }

        return $this->isForcedByTitle($track);
    }

    /**
     * A title that is not valid UTF-8 fails a `/u` match, so it is matched again with ASCII
     * letters as the boundary. The library holds such titles.
     *
     * @param list<string> $words
     */
    private function containsWord(string $title, array $words): bool
    {
        if ($title === '') {
            return false;
        }
        $alternatives = implode('|', array_map(static fn(string $word): string => preg_quote($word, '/'), $words));
        $matched = preg_match('/(?<!\p{L})(?:' . $alternatives . ')(?!\p{L})/iu', $title);
        if ($matched === false) {
            $matched = preg_match('/(?<![a-z])(?:' . $alternatives . ')(?![a-z])/i', $title);
        }

        return $matched === 1;
    }
}
