<?php

declare(strict_types=1);

namespace Tests\Support\Contracts;

use App\Core\Utils\Cast;

/**
 * Replaces the user's library with someone else's, without changing its shape.
 *
 * A committed recording carries film and series titles, artist and album names, the folder
 * layout under the media root, and the release groups in every filename. Once this repository
 * is pushed, those are in the history for good, so a name is not left alone because it happens
 * not to be a credential.
 *
 * Nor is an id. `"tvdbId": 301824` is a public, stable handle on one series, and anyone can
 * paste it into a URL and read the title off the page. Keeping the ids while scrambling the
 * titles leaves the index into the titles in place. So this mints two maps:
 *
 *  - a name map, holding shape-preserving pseudonyms for titles, people and folder names, and
 *  - an id map, holding digits-for-digits and hex-for-hex replacements for external ids.
 *
 * Both are plain substitution maps, handed to {@see FixtureRedactor} alongside the secrets and
 * hosts, so the same string is rewritten identically wherever it turns up.
 * `NameStartsWith=<artist>` and `term=tvdb:<id>` are replay lookup keys, so an artist or an id
 * that changed in the body but not in the URL would leave the test asking for something no
 * recording answers.
 *
 * An id has more spellings than a name, and all of them resolve to the same map entry:
 *
 * | where                       | spelling                        |
 * |-----------------------------|---------------------------------|
 * | the bare field              | `"tvdbId": 301824`              |
 * | the folder token            | `… (2016) {tvdb-301824}`        |
 * | the Plex guid               | `"id": "tvdb://301824"`         |
 * | the *arr lookup parameter   | `?term=tvdb%3A301824`           |
 *
 * The bare field is an integer in the *arr payloads, which is why {@see FixtureRedactor} maps
 * ints as well as strings under an id key. A string-only pass rewrites three of those four and
 * leaves the field itself.
 *
 * A pseudonym is the same length as what it replaces and keeps every character's class. Letters
 * stay letters of the same case, digits stay digits, and punctuation and spacing are untouched.
 * A fixture whose titles had become `[redacted]` would parse and prove nothing, because length,
 * casing and separators are what a title parser, a rename rule and a path matcher consume.
 *
 * Three kinds of run are preserved verbatim, because the tests are about them:
 *
 *  - years, meaning 1870 to 2099 standing alone, so `(2016)` survives, a year read off a title
 *    still means something, and the `year` column can be checked against the string;
 *  - release-format vocabulary in a filename, such as `[Bluray-1080p]`, `[DTS 5.1]`, `[x265]`,
 *    `[10bit]`, `[HDR10]` and `[JA]`. Those are what a quality parser reads, and scrambling them
 *    turns every recorded filename into one no parser can grade. The trailing `-GROUP` is not
 *    vocabulary and is scrambled;
 *  - file extensions, for the same reason and so a committed path still names a file type
 *    something can open.
 *
 * The `{tvdb-…}` token is not preserved whole. The frame stays and the id inside it goes through
 * the id map, so the token still parses and no longer says which series it is.
 *
 * The pseudonym for a value is a pure function of that value, so re-recording an unchanged
 * server produces an unchanged file and a fixture diff still reads as shape drift. It is not
 * reversible in any useful way, because the mapping never leaves the recording process and the
 * committed side is the pseudonyms alone.
 *
 * Names are collected during harvesting and minted in {@see settle()} rather than on sight. A
 * name's pseudonym has to carry the mapped form of every id inside it, and the id may be
 * harvested from a different product later in the run. Minting eagerly makes the result depend
 * on the order the cases happened to run in, in a tool whose output is committed.
 */
final class FixtureNameAnonymizer
{
    /**
     * Runs kept as they are inside a minted value.
     *
     * Three alternatives sit in one pattern, so a single scan finds them all:
     *
     *  1. a bare year, guarded on both sides so it cannot bite a chunk out of a longer number.
     *     `301824` must be scrambled whole rather than turned into `30` plus `1824`;
     *  2. a bracketed run of release-format vocabulary ({@see FORMAT_TOKEN});
     *  3. a file extension at the end of a segment.
     *
     * The `{provider-id}` token is not here. Keeping it verbatim is how every folder name in the
     * corpus kept saying which series it was. {@see spans()} handles it instead: the frame
     * survives and the id inside is mapped.
     */
    private const string PRESERVED = '/(?<!\d)(?:18[7-9]\d|19\d\d|20\d\d)(?!\d)'
        . '|\[' . self::FORMAT_TOKEN . '(?:[-. ]' . self::FORMAT_TOKEN . ')*\]'
        . '|\.' . self::EXTENSION . '(?![A-Za-z0-9])/i';

    /**
     * The file extensions this suite recognizes, as one alternation.
     *
     * It is shared by {@see PRESERVED}, which keeps an extension inside a minted value, and
     * {@see withoutExtension()}, which strips one before harvesting a filename's stem. A
     * `strrpos('.')` in the second cuts an album directory called `...And Justice for All
     * (1988)` at its third character, the two dots that are left fail every eligibility test,
     * and every album folder in the music library goes unharvested, its title partly replaced by
     * whatever inner words happen to be in the map and its year scrambled by an unrelated id
     * that matched it. The only sign is a count of how many committed `(NNNN)` runs are not
     * years.
     */
    private const string EXTENSION = '(?:mkv|mp4|m4v|avi|mov|ts|m2ts|webm|flac|mp3|m4a|ogg|opus|wav|jpg|jpeg|png|webp|gif|svg|srt|ass|sub|idx|nfo)';

    /**
     * One word of release-format vocabulary, as it appears inside a `[…]` group of a
     * Servarr-renamed filename: resolution, source, video and audio codec, channel layout, bit
     * depth, HDR flag, language code, and the app's own `[CMvN]` marker.
     *
     * It is an explicit list rather than anything in brackets. A release group is bracketed on
     * some naming schemes too, and a catch-all would preserve the one token in a filename that
     * most needs replacing.
     */
    private const string FORMAT_TOKEN = '(?:'
        . '480p|576p|720p|1080[pi]|2160p|4K'
        . '|Bluray|BluRay|BDRip|BRRip|Remux|WEB-?DL|WEBRip|HDTV|SDTV|DVD|HDDVD'
        . '|x264|x265|h\.?264|h\.?265|HEVC|AVC|AV1|XviD|VP9|MPEG2'
        . '|DTS-HD ?MA|DTS-X|DTS-ES|DTS-HD|DTS|TrueHD|Atmos|EAC3|DDP|AC3|AAC|FLAC|Opus|MP3|LPCM|PCM'
        . '|\d\.\d'
        . '|\d{1,2}-?bit'
        . '|HDR10\+|HDR10|HDR|DoVi|DV|SDR|HLG|PQ'
        // Language codes in both the two- and three-letter spellings Servarr emits.
        . '|EN|ENG|JA|JPN|FR|FRA|FRE|DE|DEU|GER|ES|SPA|IT|ITA|PT|POR|RU|RUS|ZH|ZHO|CHI'
        . '|KO|KOR|NL|NLD|DUT|SV|SWE|NO|NOR|DA|DAN|FI|FIN|PL|POL|TR|TUR|AR|ARA|HI|HIN'
        . '|TH|THA|VI|VIE|CS|CES|HU|HUN|EL|ELL|HE|HEB|UK|UKR|RO|RON'
        . '|CMvN'
        . ')';

    /**
     * A value that is nothing but release-format vocabulary, brackets optional.
     *
     * A name key can hold the product's own words after all. Jellyfin titles a video stream
     * `1080p HEVC` under `Title`, and Servarr will happily put `x265` in one. Minting those as
     * names does two kinds of damage. The word gets rewritten wherever else it appears, and the
     * leak check then finds `1080p` inside `[Bluray-1080p]`, which the filename mint preserves
     * on purpose, and refuses the fixture. A dry run came back with fifteen refusals reading
     * `1080p survived redaction`, every one of them the anonymizer objecting to its own correct
     * output.
     */
    private const string FORMAT_ONLY = '/^\[?' . self::FORMAT_TOKEN . '(?:[-. ]' . self::FORMAT_TOKEN . ')*\]?'
        . '(?:\s*\[?' . self::FORMAT_TOKEN . '(?:[-. ]' . self::FORMAT_TOKEN . ')*\]?)*$/i';

    /** Shortest name worth substituting. */
    private const int MIN_NAME_LENGTH = 2;

    /** Shortest external id worth substituting, which is also {@see FixtureRedactor}'s floor. */
    private const int MIN_ID_LENGTH = 4;

    /**
     * Shortest path segment worth substituting, and the length at which one bare word is assumed
     * to be a title rather than a folder label.
     *
     * A media root's upper segments are structure rather than identity: `Series`, `Videos`,
     * `Music`, `Movies`, `Kids`. Substituting those is harmful in both directions. The map
     * rewrites the word wherever else it appears, and `SeriesName` is a Jellyfin field name,
     * and the leak check then refuses every fixture in the run because `seriesId` contains
     * `series`.
     *
     * This is why the four-character-and-a-letter bar survives for segments and not for
     * name-keyed values. Under a name key the server has already said the value is a name, so
     * `BT` and `11.22.63` are names and get replaced. In a path nothing has, so the segment has
     * to look like one: it has a space, or a digit, or is long enough that a generic word is
     * unlikely.
     */
    private const int MIN_SEGMENT_LENGTH = 4;

    private const int MIN_BARE_SEGMENT_LENGTH = 8;

    /**
     * Shortest value the leak check and {@see settle()} treat as distinctive.
     *
     * Both scan for one harvested value turning up inside another string. At two and three
     * characters that is chance rather than evidence. With thousands of names in the map,
     * something two characters long occurs inside almost every pseudonym, `settle()` would
     * re-mint forever and the leak check would refuse every run. A short name is still
     * substituted, it is just not evidence of a leak when it reappears.
     */
    private const int MIN_DISTINCTIVE_LENGTH = 4;

    /** The quoted bytes one alternation holds, well under PCRE's compiled pattern limit. */
    private const int ALTERNATION_BYTES = 16_000;

    /**
     * Real name => pseudonym.
     *
     * The key type is `array-key` rather than `string`. PHP turns an all-digit key into an int,
     * and a title really can be `2012`, so the honest type is the one that says so and every
     * place that reads these keys back casts. Declaring `string` here is a claim PHPStan cannot
     * check and `strlen()` finds out about at runtime.
     *
     * @var array<array-key, string>
     */
    private array $map = [];

    /** @var array<array-key, string> real external id => pseudonym id, typed as {@see $map} is */
    private array $ids = [];

    /** @var array<string, true> every name pseudonym minted so far, for collision checks */
    private array $minted = [];

    /** @var array<string, true> every id pseudonym minted so far */
    private array $mintedIds = [];

    /** @var array<string, int> real value => the seed attempt its pseudonym was minted at */
    private array $attempts = [];

    /** @var array<array-key, true> names seen but not yet minted, as the class docblock explains */
    private array $pending = [];

    /**
     * Which entries of {@see $map} are URL paths rather than names.
     *
     * They are minted together, in one collision registry and one settle pass, and handed to the
     * redactor apart, because a URL path must only ever be substituted into a URL. Without the
     * split, a Lidarr artist link gives the map an entry `/<artist>/`, `strtr()` prefers that
     * longer key over the bare `<artist>` folder segment, and a committed `Path` comes out
     * holding `/fixtures/media/…/<a URL's pseudonym>/…`. That is correctly anonymized and
     * completely wrong, a path with a URL spliced into it, and the inventory check catches it
     * only because the published list spells a URL pseudonym with its slashes.
     *
     * @var array<array-key, true>
     */
    private array $urlKeys = [];

    /** @var list<string>|null chunked alternations over the id map, built once per settle */
    private ?array $idAlternations = null;

    /**
     * Whether {@see settle()} has already run over the current map.
     *
     * The recorder flushes once per product and the map is shared across all of them, so without
     * this the same O(n²) pass runs six times over an unchanged map, nineteen minutes of a run
     * that should take three.
     */
    private bool $settled = false;

    /** @var list<string> real media roots, lowercased and forward-slashed */
    private array $mediaRoots;

    /**
     * @param list<string> $mediaRoots the real roots whose sub-paths are folder and file
     *                                 names rather than structure, so everything below one
     *                                 of these is harvested segment by segment
     */
    public function __construct(array $mediaRoots)
    {
        $roots = [];
        foreach ($mediaRoots as $root) {
            $normalized = rtrim(strtolower(str_replace('\\', '/', trim($root))), '/');
            if ($normalized !== '') {
                $roots[] = $normalized;
            }
        }
        // Longest first, so a nested root does not lose a segment to its parent.
        usort($roots, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));
        $this->mediaRoots = $roots;
    }

    /**
     * Whether a value under a name key is worth substituting.
     *
     * Shared with the inventory test, which asserts that every eligible value in a committed
     * fixture is a pseudonym. If the two disagreed, the assertion would either fail on a value
     * that was never a candidate or pass over one that should have been.
     *
     * Two characters, and at least one of them alphanumeric. The bar is lower than for a path
     * segment ({@see MIN_SEGMENT_LENGTH}) because a name key has already said what the value is,
     * so `BT` is an artist and `11.22.63` is a series. The alphanumeric requirement is not a
     * judgment about names. `-` and `_+` are real Jellyfin sort names, and there is nothing in
     * them a same-shape pseudonym could change, so calling them candidates would only fail the
     * inventory check forever.
     */
    public static function isAnonymizableName(string $value): bool
    {
        $trimmed = trim($value);

        return mb_strlen($trimmed) >= self::MIN_NAME_LENGTH
            && preg_match('/[\p{L}\p{N}]/u', $trimmed) === 1
            && !self::isFormatVocabulary($trimmed);
    }

    /**
     * Whether a value is the release-format vocabulary and nothing else, such as `1080p`,
     * `1080p HEVC` or `[Bluray-1080p][DTS 5.1]`.
     *
     * See {@see FORMAT_ONLY}. A name key is a strong hint rather than a promise, and this is the
     * one thing that regularly turns up under one without being anybody's.
     */
    public static function isFormatVocabulary(string $value): bool
    {
        $trimmed = trim($value);

        // A bare file extension counts. `strtr()` replaces a map key anywhere it occurs, and
        // once a name may be two characters long, a three-letter name that happens to spell
        // `srt` rewrites the extension of every subtitle path in the corpus. The committed file
        // then ends `.egc`, which strips as no extension at all, and the inventory check reports
        // a perfectly good pseudonym as a real name. An extension is format wherever it appears,
        // like `1080p`.
        return preg_match(self::FORMAT_ONLY, $trimmed) === 1
            || preg_match('/^' . self::EXTENSION . '$/i', $trimmed) === 1;
    }

    /**
     * A value with its `{provider-id}` tokens blanked out.
     *
     * This is what the leak check searches, and what {@see settle()} compares against. Both ask
     * whether a real name still appears, and for the provider words the answer is always yes.
     * `imdb` is a real Lidarr `links[].name`, and it also sits inside every `{imdb-tt1022603}`
     * token in the corpus. Thirteen fixtures were refused for holding a token frame the
     * anonymizer had been told to preserve.
     *
     * Only the tokens are blanked. Blanking the other preserved runs as well stops
     * {@see settle()} from seeing a collision. A year is preserved inside a pseudonym, so
     * blanking years hides that the pseudonym for `Folder136 Q0 (2013)` still contains the real
     * name `Q0 (2013)`, and turns the class's own collision guard off. The format tokens need no
     * blanking either, because {@see isFormatVocabulary()} keeps them out of the name map in the
     * first place.
     */
    public static function withoutProviderTokens(string $value): string
    {
        return Cast::toString(preg_replace(self::TOKEN, ' ', $value));
    }

    /**
     * Whether a path segment is somebody's title rather than a folder label.
     *
     * See {@see MIN_SEGMENT_LENGTH}. Four characters and a letter to be a candidate at all, then
     * a space or a digit, which real titles have and `Movies` does not, or enough length that a
     * single bare word is unlikely to be generic. `Quarry Lights` qualifies and `Anime` does
     * not.
     */
    public static function isAnonymizableSegment(string $value): bool
    {
        $trimmed = trim($value);
        if (mb_strlen($trimmed) < self::MIN_SEGMENT_LENGTH || preg_match('/\p{L}/u', $trimmed) !== 1) {
            return false;
        }
        // A folder called `1080p` is how the library is organized, not who is in it.
        if (self::isFormatVocabulary($trimmed)) {
            return false;
        }

        return str_contains($trimmed, ' ')
            || preg_match('/\d/', $trimmed) === 1
            || mb_strlen($trimmed) >= self::MIN_BARE_SEGMENT_LENGTH;
    }

    /**
     * Whether an EXTERNAL ID is worth substituting.
     *
     * The floor matches {@see FixtureRedactor}'s substitution floor, because below it an
     * exact-string replacement stops being a replacement and starts being confetti.
     */
    public static function isAnonymizableId(string $value): bool
    {
        $trimmed = trim($value);

        return strlen($trimmed) >= self::MIN_ID_LENGTH && preg_match('/[A-Za-z0-9]/', $trimmed) === 1;
    }

    /**
     * Walks a raw decoded payload and collects every name, path, id and outbound URL in it.
     *
     * It is fed the raw body rather than the redacted one. It runs before redaction, and the
     * paths it reads still carry their real roots, which is how it knows which segments are the
     * user's folders rather than structure.
     *
     * Classification is {@see ContractFixtureLibrary::classify()}'s, the same one the redactor
     * and the inventory test use, so what is harvested, what is substituted and what is checked
     * cannot drift apart.
     */
    public function harvest(
        mixed            $payload,
        FixtureValueKind $kind = FixtureValueKind::Vocabulary,
        ?string          $parentKey = null,
    ): void {
        // Anything new invalidates a settled map: a name added now may be reproduced by a
        // pseudonym minted earlier, and an id added now belongs inside names minted earlier.
        $this->settled = false;

        if (is_string($payload) || is_int($payload)) {
            $this->note($kind, (string) $payload);

            return;
        }
        if (!is_array($payload)) {
            return;
        }

        foreach ($payload as $key => $value) {
            $this->harvest(
                $value,
                ContractFixtureLibrary::classify($key, $kind, $parentKey),
                ContractFixtureLibrary::parentKeyFor($key, $parentKey),
            );
        }
    }

    /**
     * Mints everything collected, then re-mints any pseudonym that reproduces another harvested
     * name, until none does.
     *
     * The re-minting closes a real hole. A pseudonym keeps the original's preserved runs, a year
     * or a format token, and substitutes the rest within its character class. So the pseudonym
     * for a long folder name legitimately contains `(2013)`, and the handful of characters
     * before it are redrawn. One time in ten a digit lands back on itself and the long pseudonym
     * reproduces a shorter harvested name in full, which puts the short name in the committed
     * file.
     *
     * Minting cannot see this coming, because the shorter name may be harvested later, so it is
     * settled once the whole run is known. That is also what makes the result order-independent
     * and therefore reproducible.
     *
     * Call once, after the last {@see harvest()} and before anything is written. The accessors
     * call it themselves, so a caller does not have to remember.
     */
    public function settle(): void
    {
        if ($this->settled) {
            return;
        }

        // Ids first and completely: a name's pseudonym has to carry the mapped form of
        // every id inside it, so the id map must be final before one name is minted.
        $this->idAlternations = null;
        foreach (self::keysOf($this->pending) as $name) {
            $this->mint($name);
        }
        $this->pending = [];

        for ($round = 0; $round < 8; $round++) {
            // A round normally finds nothing, and "nothing" has to be cheap: comparing
            // every pseudonym against every name is thousands squared. So the names go
            // into chunked alternations and the whole set of pseudonyms is scanned in one
            // pass per chunk; only the few names that turn up anywhere are then traced back
            // to the pseudonym holding them.
            $distinctive = array_values(array_filter(
                self::keysOf($this->map),
                static fn(string $name): bool => mb_strlen($name) >= self::MIN_DISTINCTIVE_LENGTH,
            ));
            $suspects = self::valuesAppearingIn(
                implode("\n", array_map(self::withoutProviderTokens(...), $this->map)),
                $distinctive,
            );
            if ($suspects === []) {
                break;
            }

            $collisions = 0;
            foreach ($this->map as $key => $pseudonym) {
                $real = (string) $key;
                $searchable = self::withoutProviderTokens($pseudonym);
                foreach ($suspects as $other) {
                    if ($other !== $real && str_contains($searchable, $other)) {
                        $this->remint($real);
                        $collisions++;
                        break;
                    }
                }
            }
            if ($collisions === 0) {
                break;
            }
        }

        $this->settled = true;
    }

    /**
     * Which of `$needles` occur anywhere in `$haystack`, found in chunked alternations.
     *
     * @param list<string> $needles
     * @return list<string>
     */
    private static function valuesAppearingIn(string $haystack, array $needles): array
    {
        $found = [];
        foreach (self::alternationChunks($needles) as $chunk) {
            $alternation = implode('|', $chunk);
            $matches = [];
            if (preg_match_all('/' . $alternation . '/', $haystack, $matches) > 0) {
                foreach ($matches[0] as $match) {
                    $found[$match] = true;
                }
            }
        }

        return self::keysOf($found);
    }

    /**
     * The needles quoted for a `/`-delimited pattern, in chunks of at most 200 that stay under
     * {@see ALTERNATION_BYTES}, because a long name list, such as a provider's translated
     * overviews, compiles past PCRE's pattern size limit in one chunk of 200.
     *
     * The delimiter argument is not optional. Titles hold `/`, as in `AC/DC`, and
     * `preg_quote()` leaves it alone unless told what the pattern is delimited by.
     *
     * @param list<string> $needles
     * @return list<list<string>>
     */
    public static function alternationChunks(array $needles): array
    {
        $chunks = [];
        $chunk = [];
        $bytes = 0;
        foreach ($needles as $needle) {
            $quoted = preg_quote($needle, '/');
            if ($chunk !== [] && (count($chunk) >= 200 || $bytes + strlen($quoted) > self::ALTERNATION_BYTES)) {
                $chunks[] = $chunk;
                $chunk = [];
                $bytes = 0;
            }
            $chunk[] = $quoted;
            $bytes += strlen($quoted) + 1;
        }
        if ($chunk !== []) {
            $chunks[] = $chunk;
        }

        return $chunks;
    }

    /**
     * The name substitution map, ready to merge into {@see FixtureRedactor}'s.
     *
     * The key type is `array-key` rather than `string` because PHP makes it so. A title of
     * `2012` is an int key however it was written. See {@see $map}.
     *
     * @return array<array-key, string>
     */
    public function substitutions(): array
    {
        $this->settle();

        return array_diff_key($this->map, $this->urlKeys);
    }

    /**
     * The URL-path substitution map, the part of an outbound link after its host, mapped to a
     * same-shape replacement.
     *
     * It is separate from the names, for the reason {@see $urlKeys} gives.
     *
     * @return array<array-key, string>
     */
    public function urlSubstitutions(): array
    {
        $this->settle();

        return array_intersect_key($this->map, $this->urlKeys);
    }

    /**
     * The id substitution map, kept apart from the names because it reaches different values. An
     * id is substituted under an id key, inside a name, and in the `term` lookup parameter,
     * while a name never touches an id-keyed value.
     *
     * @return array<array-key, string>
     */
    public function idSubstitutions(): array
    {
        $this->settle();

        return $this->ids;
    }

    /**
     * The real names this run collected, handed to the recorder's leak check, so a name that
     * survived substitution refuses the write as a credential would.
     *
     * Only the distinctive ones. See {@see MIN_DISTINCTIVE_LENGTH}.
     *
     * @return list<string>
     */
    public function reals(): array
    {
        $this->settle();

        return array_values(array_filter(
            self::keysOf($this->map),
            // It also has to hold a letter. A bare four-digit number standing alone in some
            // other value is a coincidence at those odds rather than evidence, and `5165` and
            // `4497` are real album titles that turned up by chance. The number is still
            // substituted, it is just not proof of anything when it reappears.
            static fn(string $name): bool => mb_strlen($name) >= self::MIN_DISTINCTIVE_LENGTH
                && preg_match('/\p{L}/u', $name) === 1,
        ));
    }

    /**
     * The real external IDS this run collected, for the same check against id-bearing
     * values.
     *
     * @return list<string>
     */
    public function realIds(): array
    {
        $this->settle();

        // Distinctive means at least six characters, or a letter somewhere. A GUID is written in
        // hyphen-delimited groups of four, so a four- or five-digit provider id matches inside
        // one as often as chance allows: a dry run was refused on `4497` and `5165`, both of
        // them sitting in the middle of an unrelated MusicBrainz id. The backstop gives up
        // nothing real, because the inventory test checks that every id in every committed file
        // is a published pseudonym and that has no such hole.
        return array_values(array_filter(
            self::keysOf($this->ids),
            static fn(string $id): bool => strlen($id) >= 6 || preg_match('/[A-Za-z]/', $id) === 1,
        ));
    }

    /**
     * Every pseudonym, names and ids alike, sorted.
     *
     * It is committed beside the fixtures so the inventory test can assert that every anonymized
     * value in every recording is one of them, which is the check that a fixture has not been
     * hand-edited back toward something real. It holds no real value, only what replaced them.
     *
     * @return list<string>
     */
    public function pseudonyms(): array
    {
        $this->settle();

        $out = [...array_values($this->map), ...array_values($this->ids)];
        sort($out);

        return array_values(array_unique($out));
    }

    /**
     * One value, filed by what its key said it was.
     */
    private function note(FixtureValueKind $kind, string $value): void
    {
        if ($kind === FixtureValueKind::Name) {
            $this->noteName($value);
        } elseif ($kind === FixtureValueKind::Path) {
            $this->notePath($value);
        } elseif ($kind === FixtureValueKind::Id) {
            $this->noteId($value);
        } elseif ($kind === FixtureValueKind::Url) {
            $this->noteUrl($value);
        }
    }

    private function noteName(string $value): void
    {
        // A name-keyed value that is actually a path is harvested as a path.
        //
        // Radarr's `folderName` and Jellyfin's `Path` are full absolute paths under a name key,
        // and minting one as a single string produces a pseudonym for the whole thing, root
        // included. Substitution then rewrites `/srv/library/media` into gibberish before the
        // root rewrite ever sees it, and every path assertion in the suite fails on a fixture
        // that no longer starts with the placeholder root. Segments, always.
        if ($this->isUnderAMediaRoot($value)) {
            $this->notePath($value);

            return;
        }

        $this->noteTokenIds($value);
        $trimmed = trim($value);
        if (self::isAnonymizableName($trimmed) && !isset($this->map[$trimmed])) {
            $this->pending[$trimmed] = true;
        }
    }

    /**
     * A path-bearing value, harvested segment by segment below whichever media root it sits
     * under.
     *
     * The root itself is left to {@see FixtureRedactor}'s path rewriting. A path that is under
     * no configured root is left alone entirely, because it is the server's own directory rather
     * than the user's library.
     */
    private function notePath(string $value): void
    {
        $probe = strtolower(str_replace('\\', '/', $value));
        foreach ($this->mediaRoots as $root) {
            if (!str_starts_with($probe, $root)) {
                continue;
            }
            $this->noteTokenIds($value);
            $tail = str_replace('\\', '/', substr($value, strlen($root)));
            $segments = array_values(array_filter(explode('/', $tail), static fn(string $s): bool => $s !== ''));
            $last = count($segments) - 1;
            foreach ($segments as $index => $segment) {
                // The extension is format, not identity, and harvesting the STEM rather
                // than the whole filename is what lets one map entry cover the video, its
                // `.srt` sidecar and the `.nfo` beside them.
                $name = $index === $last ? self::withoutExtension($segment) : $segment;
                if (self::isAnonymizableSegment($name) && !isset($this->map[$name])) {
                    $this->pending[$name] = true;
                }
            }

            return;
        }
    }

    /**
     * An external id, in whichever spelling arrived.
     */
    private function noteId(string $value): void
    {
        foreach (self::idPieces($value) as $piece) {
            $this->mintId($piece);
        }
    }

    /**
     * The parts of an id-bearing value that are identity, with the provider's own words left
     * out.
     *
     * Shared with the inventory test, which asserts that every committed id piece is a published
     * pseudonym, so what is minted and what is checked cannot drift apart.
     *
     * Two shapes arrive:
     *
     *  - a plain id, possibly with a scheme, such as `tmdb://176068`, `tvdb:301824` or
     *    `tt0983213`. Only the bare id is minted; see {@see bareId()}.
     *  - Emby's composite presentation key, `p-<provider>-<Type>-<id>-<hash>`. It reads like an
     *    opaque handle and is not, because that middle field is the item's real provider id,
     *    sitting two lines from a `ProviderIds` entry that has already been replaced. Both the
     *    id and the trailing hash are minted, while `p`, the provider name and the item type are
     *    Emby's words and survive.
     *
     * @return list<string>
     */
    public static function idPieces(string $value): array
    {
        $matches = [];
        if (preg_match(self::COMPOSITE_ID, trim($value), $matches) !== 1) {
            return [self::bareId($value)];
        }

        $out = [self::bareId(Cast::toString($matches[1]))];
        $hash = Cast::toString($matches[2] ?? '');
        if ($hash !== '') {
            $out[] = $hash;
        }

        return $out;
    }

    /**
     * Emby's `PresentationUniqueKey`: `p-<provider>-<Type>-<id>[-<hash>]`.
     *
     * The id group is lazy so the optional 32-hex tail is recognized when it is there. Because
     * it is lazy rather than anchored on a hyphen, an id that contains hyphens, such as a
     * MusicBrainz GUID under `p-musicbrainz-MusicAlbum-…`, is still taken whole.
     */
    private const string COMPOSITE_ID = '/^p-[A-Za-z0-9]+-[A-Za-z]+-(.+?)(?:-([0-9a-fA-F]{32}))?$/';

    /**
     * An outbound absolute URL: the host is replaced by a constant, so only the part after
     * it needs a pseudonym.
     *
     * A relative value is the product's own artwork route and is not harvested at all.
     */
    private function noteUrl(string $value): void
    {
        $rest = self::urlRest($value);
        if ($rest !== null && self::isAnonymizableName($rest) && !isset($this->map[$rest])) {
            $this->noteTokenIds($rest);
            $this->pending[$rest] = true;
            $this->urlKeys[$rest] = true;
        }
    }

    /**
     * Mints the ids inside a `{provider-id}` token, so a folder name's pseudonym can carry
     * their mapped form rather than a scramble.
     */
    private function noteTokenIds(string $value): void
    {
        $matches = [];
        if (preg_match_all(self::TOKEN, $value, $matches) < 1) {
            return;
        }
        foreach ($matches[2] as $inner) {
            $this->mintId(Cast::toString($inner));
        }
    }

    /** A Servarr folder token: `{tvdb-301824}`, `{imdb-tt0983213}`, `{edition-Extended}`. */
    private const string TOKEN = '/\{([A-Za-z]+)-([^}]*)\}/';

    /**
     * The identifying part of an id value, meaning the last path segment, with any scheme and
     * every segment before it left alone.
     *
     * `tmdb://176068` becomes `176068`, `plex://movie/5d7768…` becomes `5d7768…`,
     * `tvdb:301824` becomes `301824`, and `tt0983213` is already one.
     *
     * Everything before the final segment is the provider's route rather than identity.
     * `plex://movie/<hash>` says a Plex movie and then which one, and scrambling `movie` would
     * rewrite Plex's own word and break the guid parsing this suite records. It is also what
     * lets `PlexApiContractTest` still find a `tmdb` guid in the recording.
     *
     * Trailing separators are stripped first, because an Instagram handle arrives as `someone/`
     * and splitting on the last slash would otherwise leave nothing to mint.
     *
     * Slashes are taken first and then colons, with no separate scheme strip. Taking the last
     * `/` already lands past a `scheme://`, and the colon pass then catches the one form that
     * has no slash at all, `tvdb:301824`.
     */
    public static function bareId(string $value): string
    {
        $path = rtrim(trim($value), '/:');

        $slash = strrpos($path, '/');
        if ($slash !== false) {
            $path = substr($path, $slash + 1);
        }

        $colon = strrpos($path, ':');

        return $colon === false ? $path : substr($path, $colon + 1);
    }

    /**
     * The part of an absolute URL after its host, or null when the value is not one.
     *
     * @return string|null the path, query and fragment, always starting with `/`
     */
    public static function urlRest(string $value): ?string
    {
        $matches = [];
        if (preg_match('#^[A-Za-z][A-Za-z0-9+.-]*://[^/?\#]+(/[^\s]*)$#', trim($value), $matches) !== 1) {
            return null;
        }

        return Cast::toString($matches[1]);
    }

    private function isUnderAMediaRoot(string $value): bool
    {
        $probe = strtolower(str_replace('\\', '/', $value));
        foreach ($this->mediaRoots as $root) {
            if (str_starts_with($probe, $root)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Mints the pseudonym for one real name, once.
     */
    private function mint(string $real): void
    {
        $value = trim($real);
        if (!self::isAnonymizableName($value) || isset($this->map[$value])) {
            return;
        }
        // A value that is also an external id takes the id pseudonym rather than a second one of
        // its own. Radarr's `titleSlug` is literally the tmdbId, and two independent scrambles
        // of one number would be two answers to the same question in one file.
        if (isset($this->ids[$value])) {
            return;
        }

        // A collision would merge two identities into one, so the seed is perturbed until the
        // mint is unique, and never equal to something real, which would put a name back into
        // the file by the front door.
        $this->draw($value, 0);
    }

    /**
     * Draws a fresh pseudonym for a value already in the map, one seed further along.
     */
    private function remint(string $value): void
    {
        $previous = $this->map[$value] ?? null;
        if ($previous !== null) {
            unset($this->minted[$previous]);
        }

        $this->draw($value, ($this->attempts[$value] ?? 0) + 1);
    }

    /**
     * Finds a same-shape replacement that is neither already minted nor equal to something
     * real, starting from `$from` and perturbing the seed until one lands.
     */
    private function draw(string $value, int $from): void
    {
        for ($attempt = $from; $attempt < $from + 32; $attempt++) {
            $candidate = $this->pseudonymFor($value, $attempt);
            if (!isset($this->minted[$candidate]) && !isset($this->map[$candidate]) && $candidate !== $value) {
                $this->map[$value] = $candidate;
                $this->minted[$candidate] = true;
                $this->attempts[$value] = $attempt;

                return;
            }
        }

        // Unreachable in practice, at 32 independent draws over a same-length alphabet. A value
        // left unmapped is caught by the recorder's leak check rather than written.
    }

    /**
     * Mints the pseudonym for one external id, once.
     */
    private function mintId(string $real): void
    {
        $value = trim($real);
        if (!self::isAnonymizableId($value) || isset($this->ids[$value])) {
            return;
        }
        $this->idAlternations = null;

        for ($attempt = 0; $attempt < 32; $attempt++) {
            $candidate = self::idPseudonymFor($value, $attempt);
            // Never equal to a real id, or two titles would share one identity, and never a
            // repeat, or the reverse.
            if ($candidate !== $value && !isset($this->mintedIds[$candidate]) && !isset($this->ids[$candidate])) {
                $this->ids[$value] = $candidate;
                $this->mintedIds[$candidate] = true;

                return;
            }
        }
    }

    /**
     * The same-shape replacement for a name: same length, same character classes, with
     * preserved runs spliced back in and every id inside it mapped rather than scrambled.
     */
    private function pseudonymFor(string $value, int $attempt): string
    {
        $spans = $this->spans($value);
        $seed = hash('sha256', $attempt . "\0" . $value, true);

        // Walked as characters rather than bytes. Substituting the tail bytes of a UTF-8
        // sequence individually produces a file that is not valid JSON, and a title written in a
        // non-Latin script would otherwise pass through untouched, which is no anonymization at
        // all for the titles that stand out most.
        $characters = mb_str_split($value);
        $count = count($characters);
        $out = '';
        $offset = 0;
        $index = 0;

        while ($index < $count) {
            $span = $spans[$offset] ?? null;
            if ($span !== null) {
                [$end, $replacement] = $span;
                $out .= $replacement ?? substr($value, $offset, $end - $offset);
                while ($index < $count && $offset < $end) {
                    $offset += strlen($characters[$index]);
                    $index++;
                }
                continue;
            }

            $out .= self::substituteCharacter($characters[$index], $seed, $offset, $offset === 0);
            $offset += strlen($characters[$index]);
            $index++;
        }

        return $out;
    }

    /**
     * Byte offset => `[end offset, replacement or null]` for every run of `$value` that is not
     * scrambled.
     *
     * Three passes run, and the first to claim an offset keeps it:
     *
     *  1. `{provider-id}` tokens, replaced frame-intact with the mapped id. They go first,
     *     because `{tvdb-2016}` holds something that looks like a year and the frame says
     *     unambiguously that it is not one.
     *  2. {@see PRESERVED} runs, meaning years, format tokens and extensions, kept verbatim.
     *  3. any bare id that turned up inside the value, replaced by its mapped form.
     *
     * Running three before two breaks the year rule. Some other title's `tmdbId` is `2016`, so
     * every `(2016)` in every folder name matches the id map and comes out as `(5604)`. A year
     * is preserved because tests read it back off the string, a four-digit id that happens to
     * look like one is the ambiguous case, and the unambiguous rule wins.
     *
     * @return array<int, array{int, string|null}>
     */
    private function spans(string $value): array
    {
        $spans = [];
        $taken = [];

        $claim = static function (int $start, int $end, ?string $replacement) use (&$spans, &$taken): void {
            for ($at = $start; $at < $end; $at++) {
                if (isset($taken[$at])) {
                    return;
                }
            }
            for ($at = $start; $at < $end; $at++) {
                $taken[$at] = true;
            }
            $spans[$start] = [$end, $replacement];
        };

        $matches = [];
        if (preg_match_all(self::TOKEN, $value, $matches, PREG_OFFSET_CAPTURE) > 0) {
            foreach ($matches[0] as $position => $whole) {
                $text = Cast::toString($whole[0]);
                $inner = Cast::toString($matches[2][$position][0] ?? '');
                $mapped = $this->ids[$inner] ?? null;
                $claim(
                    (int) $whole[1],
                    (int) $whole[1] + strlen($text),
                    // No mapping means the id was below the substitution floor, and a
                    // three-character id identifies nobody. The frame is kept either way.
                    $mapped === null ? $text : str_replace('-' . $inner . '}', '-' . $mapped . '}', $text),
                );
            }
        }

        if (preg_match_all(self::PRESERVED, $value, $matches, PREG_OFFSET_CAPTURE) > 0) {
            foreach ($matches[0] as $match) {
                $start = (int) $match[1];
                $claim($start, $start + strlen(Cast::toString($match[0])), null);
            }
        }

        foreach ($this->idsAppearingIn($value) as [$real, $start]) {
            $claim($start, $start + strlen($real), $this->ids[$real] ?? null);
        }

        return $spans;
    }

    /**
     * Where each mapped id occurs in `$value`, if any.
     *
     * The alternations are chunked and the pattern set is cached. This runs once per minted name
     * and a run mints thousands, so an `strpos()` per id per name is the difference between a
     * three-minute recording and a twenty-minute one.
     *
     * @return list<array{string, int}> the id, and the byte offset it starts at
     */
    private function idsAppearingIn(string $value): array
    {
        if ($this->ids === []) {
            return [];
        }
        if ($this->idAlternations === null) {
            $this->idAlternations = array_map(
                static fn(array $chunk): string => '/' . implode('|', array_map(
                    static fn(string $id): string => preg_quote($id, '/'),
                    $chunk,
                )) . '/',
                array_chunk(self::keysOf($this->ids), 200),
            );
        }

        $found = [];
        foreach ($this->idAlternations as $pattern) {
            $matches = [];
            if (preg_match_all($pattern, $value, $matches, PREG_OFFSET_CAPTURE) < 1) {
                continue;
            }
            foreach ($matches[0] as $match) {
                // A list of pairs rather than a map keyed by the id. An all-digit id used as an
                // array key comes back an int, and every read of it then has to remember that.
                // Pairs cannot forget.
                $found[] = [Cast::toString($match[0]), (int) $match[1]];
            }
        }

        return $found;
    }

    /**
     * The keys of a map, as strings.
     *
     * PHP turns an all-digit array key into an int, so `array_keys()` on a map whose keys are
     * ids or numeric titles hands back a `list<int|string>` that the string functions downstream
     * refuse under `strict_types`. Every read of a key in this class goes through here.
     *
     * @param array<array-key, mixed> $map
     * @return list<string>
     */
    private static function keysOf(array $map): array
    {
        return array_map(static fn(int|string $key): string => (string) $key, array_keys($map));
    }

    /**
     * A filename without its final extension, and only when the tail really is one.
     *
     * See {@see EXTENSION}. Cutting at the last dot instead treats `...And Justice for All
     * (1988)` as a two-character stem plus a very long extension.
     */
    public static function withoutExtension(string $segment): string
    {
        $matches = [];
        if (preg_match('/^(.+)\.' . self::EXTENSION . '$/i', $segment, $matches) !== 1) {
            return $segment;
        }

        return Cast::toString($matches[1]);
    }

    /**
     * Pools a multi-byte character is redrawn from, keyed by its width in bytes.
     *
     * Same width means the pseudonym keeps the original's byte length as well as its character
     * count. Two bytes covers the Latin-1 accents and Cyrillic, and three covers CJK and kana,
     * which is where a real music library needs it.
     *
     * @var array<int, list<string>>
     */
    private const array WIDE_POOLS = [
        2 => ['á', 'é', 'í', 'ó', 'ú', 'ñ', 'ü', 'ö', 'ä', 'å', 'ø', 'ç', 'â', 'ê', 'î', 'ô'],
        3 => ['あ', 'か', 'さ', 'た', 'な', 'は', 'ま', 'や', 'ら', 'わ', '空', '海', '山', '川', '木', '石'],
    ];

    /**
     * One character, replaced within its own class.
     *
     * Multi-byte characters are redrawn too, from a pool of the same byte width. Passing them
     * through leaves a title written entirely in kana unchanged by the anonymizer, so the one
     * kind of title that stands out most is the one kind not anonymized at all. A width the
     * pools do not cover is still passed through, because a wrong-width replacement would break
     * the byte length the shape guarantee rests on.
     */
    private static function substituteCharacter(string $character, string $seed, int $index, bool $leading): string
    {
        $draw = ord($seed[$index % strlen($seed)]);

        if ($character >= 'a' && $character <= 'z') {
            return self::alphabetAt('abcdefghijklmnopqrstuvwxyz', $draw);
        }
        if ($character >= 'A' && $character <= 'Z') {
            return self::alphabetAt('ABCDEFGHIJKLMNOPQRSTUVWXYZ', $draw);
        }
        if ($character >= '0' && $character <= '9') {
            // A leading digit that was not a zero must not become one. An all-numeric id travels
            // through a fixture as a JSON integer, and `0123` read back as one is 123, a value
            // one character shorter than the shape guarantee promises.
            return self::alphabetAt($leading && $character !== '0' ? '123456789' : '0123456789', $draw);
        }

        $pool = self::WIDE_POOLS[strlen($character)] ?? null;

        return $pool === null ? $character : $pool[$draw % count($pool)];
    }

    /**
     * The same-shape replacement for an external id: digits for digits, hex for hex, separators
     * untouched.
     *
     * A leading run of letters is kept when digits follow it, because that run is the provider's
     * marker rather than the identity. `tt0983213` stays an IMDb id and `Q143513` stays a
     * Wikidata one, so the code under test still recognizes what it is holding. Where no digits
     * follow, as in an Instagram handle or a Wikipedia article slug, there is no marker to keep
     * and every letter is redrawn, which is the case that matters, because those spell the title
     * out in words.
     */
    private static function idPseudonymFor(string $value, int $attempt): string
    {
        $seed = hash('sha256', $attempt . "\0id\0" . $value, true);
        $hex = self::isHexish($value);

        $prefix = 0;
        if (!$hex) {
            $matches = [];
            if (preg_match('/^[A-Za-z]+/', $value, $matches) === 1
                && preg_match('/\d/', substr($value, strlen($matches[0]))) === 1
            ) {
                $prefix = strlen($matches[0]);
            }
        }

        // An all-digit id must not gain a leading zero. It travels through a fixture as a JSON
        // integer, and `0022883` read back as one is 22883, five digits where the shape
        // guarantee promised seven and a different number besides. Only the all-digit case
        // matters, because `tt0983213`'s zero is inside the id rather than in front of it.
        $numeric = ctype_digit($value);

        $out = '';
        $length = strlen($value);
        for ($index = 0; $index < $length; $index++) {
            $character = $value[$index];
            if ($index < $prefix) {
                $out .= $character;
                continue;
            }
            $draw = ord($seed[$index % strlen($seed)]);

            if ($character >= '0' && $character <= '9') {
                $alphabet = $hex ? '0123456789abcdef' : '0123456789';
                if ($numeric && $index === 0 && $character !== '0') {
                    $alphabet = '123456789';
                }
                $out .= self::alphabetAt($alphabet, $draw);
                continue;
            }
            if ($character >= 'a' && $character <= 'z') {
                $out .= self::alphabetAt($hex ? 'abcdef' : 'abcdefghijklmnopqrstuvwxyz', $draw);
                continue;
            }
            if ($character >= 'A' && $character <= 'Z') {
                $out .= self::alphabetAt($hex ? 'ABCDEF' : 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', $draw);
                continue;
            }

            $out .= $character;
        }

        return $out;
    }

    /**
     * Whether an id is written in hexadecimal, such as a MusicBrainz GUID, a Plex ratingKey or
     * an Emby item GUID.
     *
     * A hex letter has to be present. Without that test `19913`, an ordinary TMDb id, is
     * all-hex-digits by coincidence and would be redrawn over an alphabet containing letters.
     * Digits that stopped being digits are what the shape guarantee forbids.
     */
    private static function isHexish(string $value): bool
    {
        $alphanumeric = Cast::toString(preg_replace('/[^A-Za-z0-9]/', '', $value));

        return strlen($alphanumeric) >= 8
            && preg_match('/^[0-9a-fA-F]+$/', $alphanumeric) === 1
            && preg_match('/[a-fA-F]/', $alphanumeric) === 1;
    }

    /** One character out of an alphabet, chosen by the draw. */
    private static function alphabetAt(string $alphabet, int $draw): string
    {
        return $alphabet[$draw % strlen($alphabet)];
    }
}
