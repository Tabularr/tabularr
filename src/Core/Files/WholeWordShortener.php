<?php

declare(strict_types=1);

namespace App\Core\Files;

use App\Core\Platform\HostPlatform;
use App\Core\Utils\InvalidUtf8;
use App\Core\Utils\MountMapResolver;
use App\Core\Utils\PathNormalizer;

/**
 * Fits a name to a Windows path limit by cutting its titles at whole words, for Shorten Long
 * Paths for Windows. It is pure and never touches the disk.
 *
 * {@see FileNameTitle} finds the title, and everything it protects stays: the episode marker,
 * an absolute number, the year, every tag in brackets or braces, the release group, and the
 * extension. The episode or movie title loses words from its end, one at a time, and a cut title
 * ends after a whole word with `...`. A word ends at a space, the wide space U+3000, a dot, or an
 * underscore, and holds a letter or a digit, so a lone dash is not one. A title with none of these
 * is one word, and it is cut after a whole character instead, so a Japanese or Thai title, which
 * has no spaces, can be shortened. A cut keeps at least the fewest characters the
 * {@see TitleCutRules} ask for, counted as a reader sees characters and without the three dots,
 * so a title keeps the first whole words that reach that floor. A title no longer than its floor
 * is never cut, and a cut that would not make the name shorter is never made.
 *
 * A scene name such as `Show.S01E01.Title.1080p.WEB.x264-GRP.mkv` and a name made by Sonarr's
 * or Radarr's default format, such as `Movie (2019) Bluray-1080p.mkv`, keep their quality,
 * source, codec, and release group outside the title, because {@see ReleaseNameWords} ends the
 * title before the first of them, so a cut at a dot inside the title drops none of them.
 *
 * The show's title before an episode's marker is cut the same way only when the rules allow it,
 * and only once the episode title is at its fewest. A name no cut fits is returned with the
 * counts that say how much shorter its folders would have to be. A name its folder holds whose
 * path is within the limit is kept as it is, and a name this cuts also leaves room, within the
 * {@see FittedFileName::MAX_LENGTH} its folder allows one name, for the longest sidecar beside it.
 * The folder's {@see NameLengthUnit} decides how a name is counted, so a Windows host counts a
 * name on a network share in bytes and a name on a local drive in UTF-16 units.
 *
 * Every other task fits names through {@see FileNameShortener}, which cuts by characters.
 */
final class WholeWordShortener
{
    /** What a cut drops from the end of the words it keeps before it adds `...`. */
    private const string TRAILING = '/[ ._\-,;:\x{3000}]+$/u';

    /** The characters that end a word: a space, the wide space U+3000, a dot, and an underscore. */
    private const string SEPARATORS = ' \x{3000}._';

    private readonly NetworkShareLookup $shares;

    /**
     * @param ?HostPlatform $host the host that writes the name, the running one when null
     * @param ?NetworkShareLookup $shares tells a folder on a network share from one on a local
     *        drive, which decides the unit a name is counted in, and one for `$host` when null
     */
    public function __construct(?HostPlatform $host = null, ?NetworkShareLookup $shares = null)
    {
        $this->shares = $shares ?? new NetworkShareLookup(platform: $host ?? HostPlatform::current());
    }

    /**
     * @param list<string>|null $sidecarSuffixes the suffixes of the sidecars that follow a
     *        video, or null for a file that has none
     * @param bool $pairedSidecar the file is a sidecar, which is never cut because a cut one
     *        no longer pairs with its video
     * @param ?string $folder the folder as this host writes to it, whose file system decides the
     *        unit a name is counted in, or `$clientFolder` when null
     */
    public function fit(
        string $clientFolder,
        string $name,
        ?array $sidecarSuffixes,
        bool $pairedSidecar,
        int $pathLimit,
        string $namingFormat,
        TitleCutRules $rules,
        ?string $folder = null,
    ): WholeWordFit {
        $unit = $this->shares->nameLengthUnit($folder ?? $clientFolder);
        $extension = pathinfo($name, PATHINFO_EXTENSION);
        $extension = $extension === '' ? '' : '.' . $extension;
        [$reserveLength, $reserveUnits, $reserveSuffix] = FileNameShortener::sidecarReserve($sidecarSuffixes, $extension, $unit);
        $folderUnits = MountMapResolver::utf16Length(PathNormalizer::join($clientFolder, $name)) - MountMapResolver::utf16Length($name);
        $withinPath = static fn(string $candidate): bool => $folderUnits + MountMapResolver::utf16Length($candidate) + $reserveUnits <= $pathLimit;
        $fits = static fn(string $candidate): bool => FittedFileName::length($candidate, $unit) + $reserveLength <= FittedFileName::MAX_LENGTH && $withinPath($candidate);
        $shorter = static fn(string $candidate): bool => MountMapResolver::utf16Length($candidate) < MountMapResolver::utf16Length($name)
            && FittedFileName::length($candidate, $unit) < FittedFileName::length($name, $unit);

        $notUtf8 = InvalidUtf8::isIn($name);
        $neverCut = $pairedSidecar || $notUtf8;
        $title = FileNameTitle::fromName($name, $namingFormat);
        [$titleEnds, $titleInCharacters] = $neverCut ? [[], false] : self::wordEnds($title);
        $show = $neverCut ? null : FileNameTitle::beforeIdentity($name, $title);
        [$showEnds, $showInCharacters] = $show === null ? [[], false] : self::wordEnds($show);
        $titleCount = count($titleEnds);
        $showCount = count($showEnds);

        // The name with the episode title at its fewest characters, and then with the show's title
        // at its fewest too where the rules allow it. A cut at the fewest that is no shorter than
        // the name, as when the one word it drops is shorter than the three dots, is never made,
        // so the title then keeps every word.
        $fewestNotShorter = false;
        $titleFewest = self::fewestWords($title->title, $titleEnds, $rules->fewestTitleCharacters);
        $atFewestTitle = $titleFewest < $titleCount ? self::cut($title, $titleEnds, $titleFewest) : $name;
        if (!$shorter($atFewestTitle)) {
            [$fewestNotShorter, $titleFewest, $atFewestTitle] = [$titleFewest < $titleCount, $titleCount, $name];
        }
        $showFewest = $rules->shortenShowTitle && $show !== null ? self::fewestWords($show->title, $showEnds, $rules->fewestShowTitleCharacters) : $showCount;
        $atFewest = $show !== null && $showFewest < $showCount ? self::cutShow($show, $showEnds, $showFewest, $atFewestTitle) : $atFewestTitle;
        if ($atFewest !== $atFewestTitle && !$shorter($atFewest)) {
            [$showFewest, $atFewest] = [$showCount, $atFewestTitle];
        }

        $fitted = null;
        $titleKept = $titleFewest;
        $showKept = $showFewest;
        // A current name that a file name can hold is judged by its path alone, because a name in
        // an alphabet of two or three bytes a letter is close to the 255 bytes Linux allows long
        // before its path is long. Only a name this cuts keeps the room for a sidecar beside it.
        if ($withinPath($name) && FittedFileName::fits($name, $unit)) {
            [$fitted, $titleKept, $showKept] = [$name, $titleCount, $showCount];
        } elseif (!$neverCut) {
            for ($words = $titleCount - 1; $fitted === null && $words >= $titleFewest; $words--) {
                $candidate = self::cut($title, $titleEnds, $words);
                if ($shorter($candidate) && $fits($candidate)) {
                    [$fitted, $titleKept, $showKept] = [$candidate, $words, $showCount];
                }
            }
            for ($words = $showCount - 1; $fitted === null && $show !== null && $words >= $showFewest; $words--) {
                $candidate = self::cutShow($show, $showEnds, $words, $atFewestTitle);
                if ($shorter($candidate) && $fits($candidate)) {
                    [$fitted, $showKept] = [$candidate, $words];
                }
            }
        }

        return new WholeWordFit(
            currentName: $name,
            fittedName: $fitted,
            neverCut: $neverCut,
            notUtf8: $notUtf8,
            titleKind: $title->kind,
            titleCharacters: self::characters($title->title),
            titleCharactersKept: self::keptCharacters($title->title, $titleEnds, $titleKept),
            showCharacters: $show === null ? 0 : self::characters($show->title),
            showCharactersKept: $show === null ? 0 : self::keptCharacters($show->title, $showEnds, $showKept),
            pathLimit: $pathLimit,
            reserveUnits: $reserveUnits,
            reserveSuffix: $reserveSuffix,
            folderUnits: $folderUnits,
            pathUnits: $folderUnits + MountMapResolver::utf16Length($name),
            fittedPathUnits: $fitted === null ? 0 : $folderUnits + MountMapResolver::utf16Length($fitted),
            fewestPathUnits: $folderUnits + MountMapResolver::utf16Length($atFewest),
            fewestNameLength: FittedFileName::length($atFewest, $unit) + $reserveLength,
            titleInCharacters: $titleInCharacters,
            showInCharacters: $showInCharacters,
            fewestWouldNotBeShorter: $fewestNotShorter,
            unit: $unit,
        );
    }

    /**
     * The byte offset at which each word of the title ends, and whether those are the ends of
     * its characters, because the title has no word of its own to end at.
     *
     * @return array{list<int>, bool}
     */
    private static function wordEnds(FileNameTitle $title): array
    {
        $text = $title->title;
        preg_match_all('/[^' . self::SEPARATORS . ']+/u', $text, $tokens, PREG_OFFSET_CAPTURE);
        $ends = [];
        foreach ($tokens[0] as [$token, $offset]) {
            if (preg_match('/[\pL\pN]/u', $token) === 1) {
                $ends[] = $offset + strlen($token);
            }
        }
        if (count($ends) !== 1) {
            return [$ends, false];
        }

        // One word: it ends after each of its characters instead, a character being what a
        // reader sees as one, so a Thai vowel mark or a joined emoji stays with the letter it is on.
        preg_match_all('/\X/u', $text, $characters, PREG_OFFSET_CAPTURE);
        $ends = [];
        foreach ($characters[0] as [$character, $offset]) {
            $ends[] = $offset + strlen($character);
        }

        return [$ends, true];
    }

    /**
     * The fewest words of `$title` a cut keeps: the first count of whole words whose text, without
     * the separators after the last of them, has at least `$floor` characters, or every word when
     * no cut reaches the floor and drops a word, so a title no longer than its floor is never cut.
     *
     * @param list<int> $ends
     */
    private static function fewestWords(string $title, array $ends, int $floor): int
    {
        $count = count($ends);
        for ($words = 1; $words < $count; $words++) {
            if (self::keptCharacters($title, $ends, $words) >= $floor) {
                return $words;
            }
        }

        return $count;
    }

    /**
     * How many characters the first `$words` words of `$title` hold without the separators after
     * the last of them, which is what a cut to that many words keeps before its three dots, or the
     * whole title's characters when the cut keeps every word.
     *
     * @param list<int> $ends
     */
    private static function keptCharacters(string $title, array $ends, int $words): int
    {
        if ($words >= count($ends)) {
            return self::characters($title);
        }
        if ($words < 1) {
            return 0;
        }

        return self::characters(preg_replace(self::TRAILING, '', substr($title, 0, $ends[$words - 1])) ?? '');
    }

    /** How many characters `$text` holds, a character being what a reader sees as one. */
    private static function characters(string $text): int
    {
        return (int) preg_match_all('/\X/u', $text);
    }

    /**
     * The first `$words` words of `$title`, without the separators that followed the last of
     * them, and `...`.
     *
     * @param list<int> $ends
     */
    private static function keep(string $title, array $ends, int $words): string
    {
        return (preg_replace(self::TRAILING, '', substr($title, 0, $ends[$words - 1])) ?? '') . '...';
    }

    /** @param list<int> $ends */
    private static function cut(FileNameTitle $title, array $ends, int $words): string
    {
        return $title->before . self::keep($title->title, $ends, $words) . $title->after;
    }

    /**
     * `$name` with the show's title cut to `$words` words. The show's title lies in the part
     * before the episode title, which a cut of the episode title leaves as it was, so its
     * place in `$name` is the place {@see FileNameTitle::beforeIdentity()} found in the
     * current name.
     *
     * @param list<int> $ends
     */
    private static function cutShow(FileNameTitle $show, array $ends, int $words, string $name): string
    {
        return $show->before . self::keep($show->title, $ends, $words) . substr($name, strlen($show->before) + strlen($show->title));
    }
}
