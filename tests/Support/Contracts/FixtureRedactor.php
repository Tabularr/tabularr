<?php

declare(strict_types=1);

namespace Tests\Support\Contracts;

use App\Core\Utils\Cast;

/**
 * Strips credentials and machine identity out of a recorded payload before it is committed,
 * without changing its shape.
 *
 * A fixture exists to prove that the real parsing code still reads a real payload. Drop a key,
 * collapse an object or blank a path and the fixture stops describing the server, the test
 * still passes, and it now proves nothing. Every mechanism here is therefore a value
 * substitution: same keys, same nesting, same list lengths, same types.
 *
 * Three mechanisms run on every string the payload contains, in this order:
 *
 *  1. Substitutions, exact strings replaced longest-first. Two kinds go in: credentials from
 *     `ConnectionRegistry`, replaced by {@see PLACEHOLDER}, and each connection's real base
 *     URL, replaced by its canonical `http://sonarr.fixture` form, so a committed fixture names
 *     nobody's server and the replay URL is stable wherever it appears, in the request line and
 *     in an artwork link inside a body. Longest-first matters, because a short secret that is a
 *     prefix of a long one would otherwise chew the long one in half and leave the tail in the
 *     file.
 *  2. Keys, meaning values under a key whose name says credential, such as `apiKey`, `token` or
 *     `machineIdentifier`, matched case-insensitively. A server can hand back a credential the
 *     caller never sent, and the key name is the only warning.
 *  3. Path roots, longest-match rewrites of the media and data roots this machine holds, so
 *     `/mnt/user/Media` becomes `/fixtures/media`, wherever in the string they appear. The
 *     remainder of the path is kept verbatim, because the structure under the root is what the
 *     path-matching code being tested consumes.
 *
 * Two regex sweeps run last, one for a query-string credential such as `?apikey=…` and one for
 * anything shaped like an email address. Neither is expected in these payloads. Both are cheap,
 * and the cost of being wrong once is a committed secret.
 *
 * Three more mechanisms are scoped by what a value is. They run only where
 * {@see ContractFixtureLibrary::classify()} says the value is the user's, a name, a path, an
 * external id or an outbound link, and never on a key, a route or the product's own vocabulary:
 *
 *  4. Names, through {@see FixtureNameAnonymizer}, under a name or path key.
 *  5. External ids under an id key, ints included, and inside names, so `301824` changes
 *     identically in `tvdbId`, in `{tvdb-301824}`, in `tvdb://301824` and in
 *     `?term=tvdb:301824`.
 *  6. Absolute URLs under a URL key, replaced wholesale rather than substituted.
 *     {@see redactUrlValue()} says why substitution cannot work there.
 */
final class FixtureRedactor
{
    public const string PLACEHOLDER = '[redacted]';

    /** @var array<string, string> search => replacement, longest search first */
    private array $substitutions;

    /** @var list<string> lowercased key names whose scalar value is always erased */
    private array $keys;

    /** @var array<string, string> lowercased, forward-slashed prefix => replacement */
    private array $pathRoots;

    /** @var array<string, string> name => pseudonym, applied to values only */
    private array $names;

    /** @var array<string, string> external id => pseudonym id, applied to values only */
    private array $ids;

    /** @var array<string, string> URL path => pseudonym path, applied to URL values only */
    private array $urls;

    /**
     * The id map minus the entries that are shaped like a year, for use on prose.
     *
     * A title or a folder name is not an id field, and inside one a bare `2019` is
     * overwhelmingly a year. {@see FixtureNameAnonymizer} preserves years inside a minted value,
     * but a value that was never minted never sees that rule and reaches this class as a raw
     * `strtr()` over the id map. Three album folders in the corpus are shaped `_ (2019)`, with
     * no letter for anything to mint from, so the year meets the id map unprotected and comes
     * out `(3319)` because an unrelated title's tmdbId is `2019`.
     *
     * An id field still gets the full map. `"tvdbId": 2019` is an id whatever it looks like, and
     * so is `?term=tvdb:2019`. The distinction is the value's kind, which is the one thing this
     * class already knows.
     *
     * @var array<string, string>
     */
    private array $proseIds;

    /** A four-digit run that is plausibly a release year rather than a provider id. */
    private const string YEAR = '/^(?:18[7-9]\d|19\d\d|20\d\d)$/';

    /**
     * The all-numeric ids again, keyed as integers.
     *
     * PHP turns an all-digit array key into an int, so an id map that is `array<string, string>`
     * on paper holds int keys in fact, and the *arr payloads spell `tvdbId` as a JSON number.
     * This is the lookup that answers for that spelling, kept apart so the string map stays a
     * string map for `strtr()`.
     *
     * @var array<int, string>
     */
    private array $numericIds;

    /**
     * @param array<string, string>    $substitutions exact string => what replaces it, a
     *        credential or a host, applied everywhere including keys and routes
     * @param list<string>             $keys          key names (any case) whose values are secret
     * @param array<string, string>    $pathRoots     real path prefix => committed placeholder root
     * @param array<array-key, string> $names         name => pseudonym, applied to values only
     * @param array<array-key, string> $ids           external id => pseudonym, values only.
     *        {@see $numericIds} says why the key type is honest rather than tidy
     * @param array<array-key, string> $urls          URL path => pseudonym path, applied only
     *        to a URL value and never into a filesystem path, which these did while they shared
     *        one map
     */
    public function __construct(
        array $substitutions = [],
        array $keys = [],
        array $pathRoots = [],
        array $names = [],
        array $ids = [],
        array $urls = [],
    ) {
        $clean = [];
        foreach ($substitutions as $search => $replacement) {
            $trimmed = trim($search);
            // A one- or two-character "secret" would rewrite the payload into confetti. Nothing
            // this app treats as a credential or a host is that short.
            if (strlen($trimmed) >= 4) {
                $clean[$trimmed] = $replacement;
            }
        }
        uksort($clean, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));
        $this->substitutions = $clean;

        $this->keys = array_values(array_unique(array_map(
            static fn(string $key): string => strtolower(trim($key)),
            $keys,
        )));

        $roots = [];
        foreach ($pathRoots as $real => $placeholder) {
            $normalized = rtrim(strtolower(str_replace('\\', '/', trim($real))), '/');
            if ($normalized !== '') {
                $roots[$normalized] = rtrim($placeholder, '/');
            }
        }
        // Longest root first, so `/mnt/user/Media/Movies` is not swallowed by `/mnt/user`.
        uksort($roots, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));
        $this->pathRoots = $roots;

        // Two characters, not four. The floor above exists because a short secret would rewrite
        // the payload into confetti. A name arrives already scoped to a key the server said
        // holds one, so `BT` is an artist rather than a coincidence. Applying the credential
        // floor here leaves every two- and three-character artist name in the corpus real.
        $this->names = self::withEncodedForms($names, 2);
        $this->ids = self::withEncodedForms($ids, 4);
        $this->urls = self::withEncodedForms($urls, 2);

        // A year-shaped id is dropped from the map used on prose, for the reason
        // {@see $proseIds} gives.
        $this->proseIds = self::withEncodedForms(
            array_filter(
                $ids,
                static fn(int|string $key): bool => preg_match(self::YEAR, (string) $key) !== 1,
                ARRAY_FILTER_USE_KEY,
            ),
            4,
        );

        $numeric = [];
        foreach ($ids as $from => $to) {
            $key = (string) $from;
            // Both sides have to be all-digits: the JSON field is a number, so a pseudonym
            // that is not one cannot go back into it without changing the field's type.
            if (ctype_digit($key) && ctype_digit($to)) {
                $numeric[(int) $key] = $to;
            }
        }
        $this->numericIds = $numeric;
    }

    /**
     * A value map plus the percent-encoded spelling of each entry.
     *
     * A name or an id reaches a URL percent-encoded. Both encodings are registered as their own
     * pairs, so one `strtr()` handles the query without the URL ever being taken apart and put
     * back together. A pseudonym keeps the original's character classes, so its encoded form
     * has the same shape.
     *
     * @param array<array-key, string> $map
     * @return array<string, string>
     */
    private static function withEncodedForms(array $map, int $minimum): array
    {
        $clean = [];
        foreach ($map as $from => $to) {
            $trimmed = trim((string) $from);
            if (strlen($trimmed) < $minimum) {
                continue;
            }
            $clean[$trimmed] = $to;
            foreach ([urlencode($trimmed) => urlencode($to), rawurlencode($trimmed) => rawurlencode($to)] as $encoded => $encodedTo) {
                if ($encoded !== $trimmed) {
                    $clean[$encoded] = $encodedTo;
                }
            }
        }

        return $clean;
    }

    /**
     * The substitution map for a set of credentials, each erased wherever it appears.
     *
     * @param list<string> $secrets
     * @return array<string, string>
     */
    public static function secrets(array $secrets): array
    {
        $out = [];
        foreach ($secrets as $secret) {
            $trimmed = trim($secret);
            if ($trimmed !== '') {
                $out[$trimmed] = self::PLACEHOLDER;
            }
        }

        return $out;
    }

    /**
     * Walks a decoded payload and returns it with every secret substituted.
     *
     * Keys are rewritten as well as values, because a payload can key a map by a path or a
     * host, and a key left un-redacted is as much of a leak as a value. Keys take the
     * structural pass only, because a key is the API's word and never the user's.
     *
     * What a value is, a name, a path, an id, a URL or the product's vocabulary, is decided by
     * {@see ContractFixtureLibrary::classify()}, the one classifier the anonymizer and the
     * inventory test also use.
     */
    public function redact(
        mixed            $value,
        FixtureValueKind $kind = FixtureValueKind::Vocabulary,
        ?string          $parentKey = null,
    ): mixed {
        if (is_string($value)) {
            return $this->redactValueOfKind($value, $kind);
        }

        // An integer under an id key is substituted too. The *arr payloads send
        // `"tvdbId": 301824` as a number while the folder token, the Plex guid and the lookup
        // parameter all spell it as text, so a string-only pass rewrites three of the four
        // spellings and leaves the field itself sitting there.
        if (is_int($value) && $kind === FixtureValueKind::Id) {
            $mapped = $this->numericIds[$value] ?? null;

            return $mapped === null ? $value : (int) $mapped;
        }

        if (!is_array($value)) {
            return $value;
        }

        $out = [];
        foreach ($value as $key => $entry) {
            // Keys take the structural pass only. A name map must never touch them. The user's
            // libraries are called `Movies` and `Music`, and substituting those everywhere
            // rewrites `/Library/VirtualFolders` into `/Vvigary/VirtualFolders` and
            // `IncludeItemTypes=Movie` into gibberish. A library's name is a value, and the
            // API's own vocabulary is not.
            $outKey = is_string($key) ? $this->redactString($key) : $key;
            // An object or list under an erased key goes whole, because its children carry
            // keys of their own that no list names.
            $out[$outKey] = $this->isSensitiveKey($key) && (is_scalar($entry) || (is_array($entry) && $entry !== []))
                ? self::PLACEHOLDER
                : $this->redact(
                    $entry,
                    ContractFixtureLibrary::classify($key, $kind, $parentKey),
                    ContractFixtureLibrary::parentKeyFor($key, $parentKey),
                );
        }

        return $out;
    }

    /**
     * One string value, given what its key said it is.
     *
     * A key, a route segment and a query parameter name are the API's vocabulary and get the
     * structural pass alone. A value gets whatever its kind calls for.
     */
    public function redactValueOfKind(string $value, FixtureValueKind $kind): string
    {
        if ($kind === FixtureValueKind::Url) {
            return $this->redactUrlValue($value);
        }
        if ($kind === FixtureValueKind::Id) {
            return $this->redactString($this->ids === [] ? $value : strtr($value, $this->ids));
        }
        if ($kind === FixtureValueKind::Name || $kind === FixtureValueKind::Path) {
            return $this->redactValue($value);
        }

        return $this->redactString($value);
    }

    /**
     * An absolute outbound URL, replaced by one of the same shape pointing at
     * {@see ContractFixtureLibrary::URL_HOST_PLACEHOLDER}.
     *
     * It is replaced rather than substituted, because a link's path spells the title however
     * the destination site spells it, as in
     * `lyricsite.example/albums/Quarry-lights/Harbour-lanterns`, and no map built out of the
     * payload's own strings will ever match that. The scheme survives, the shape of the path
     * survives, and nothing else does.
     *
     * A relative value under the same key is the product's own artwork route, such as
     * `/MediaCover/1/poster.jpg`, and is left as recorded. There is nothing of anybody's in it,
     * and it is what the image-proxy code is checked against.
     */
    private function redactUrlValue(string $value): string
    {
        $rest = FixtureNameAnonymizer::urlRest($value);
        if ($rest === null) {
            return $this->redactString($value);
        }

        $scheme = substr($value, 0, (int) strpos($value, '://') + 3);
        $replacement = $this->urls[$rest] ?? $rest;

        return $this->redactString($scheme . ContractFixtureLibrary::URL_HOST_PLACEHOLDER . $replacement);
    }

    /**
     * One string, with substitutions applied, path roots rewritten, and the two regex sweeps
     * run. It is public because the recorder also passes request URLs through it, and a URL is
     * not part of any payload tree.
     */
    public function redactString(string $value): string
    {
        // One `strtr()` pass, not a `str_replace()` per entry. The name anonymizer puts
        // thousands of entries in this map and the payloads are production-sized pages, so a
        // loop is O(entries × strings) and burns ten minutes of CPU on a single run. `strtr()`
        // does the whole map in one C-level pass, tries the longest key first, which is the
        // ordering this needs anyway, and never re-scans what it just wrote, so a replacement
        // cannot be replaced again by a later entry.
        $out = $this->substitutions === [] ? $value : strtr($value, $this->substitutions);

        $out = $this->rewritePathRoots($out);

        $out = Cast::toString(preg_replace(
            '/([?&](?:api_?key|x-plex-token|token|access_?token)=)[^&#]*/i',
            '$1' . self::PLACEHOLDER,
            $out,
        ));

        return Cast::toString(preg_replace(
            '/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i',
            '[redacted-email]',
            $out,
        ));
    }

    /**
     * One value that holds a name or a path, meaning everything {@see redactString()} does plus
     * the name and id substitutions.
     *
     * The two maps go into one `strtr()` rather than two passes. `strtr()` takes the longest
     * match at each position and never re-scans what it wrote, so a folder name that is itself
     * a map entry is replaced whole, carrying the mapped ids its pseudonym was minted with,
     * while an id sitting in a string that is not an entry is still caught on its own. Two
     * passes would let the second one chew through the first one's output.
     *
     * The id half is {@see $proseIds} rather than the full map. In a title or a folder name a
     * bare four-digit run is a year, and treating it as somebody else's provider id scrambles
     * it, as it did for three release years in the corpus.
     */
    public function redactValue(string $value): string
    {
        $map = $this->names + $this->proseIds;
        $out = $map === [] ? $value : strtr($value, $map);

        return $this->redactString($out);
    }

    /**
     * A URL with its query values anonymized and everything else left alone.
     *
     * `NameStartsWith=<artist>` and `term=tvdb:<id>` are replay lookup keys, so the artist and
     * the id have to change in the URL as they change in the body. The parameter names, the
     * route and every other parameter must not change at all.
     */
    public function redactUrl(string $url): string
    {
        $structural = $this->redactString($url);
        $map = $this->names + $this->ids;
        if ($map === []) {
            return $structural;
        }

        return Cast::toString(preg_replace_callback(
            '/(?<=[?&])([^=&]+)=([^&]*)/',
            fn(array $m): string => $m[1] . '=' . ($this->carriesAName($m[1]) ? strtr($m[2], $map) : $m[2]),
            $structural,
        ));
    }

    /**
     * Whether a query parameter's value is the user's data rather than the API's own
     * vocabulary. {@see ContractFixtureLibrary::NAME_QUERY_PARAMS} holds the list.
     */
    public function carriesAName(string $parameter): bool
    {
        return in_array($parameter, ContractFixtureLibrary::NAME_QUERY_PARAMS, true);
    }

    /**
     * Rewrites every configured root wherever it appears.
     *
     * Roots are compared case- and separator-insensitively, because Windows reports `Z:\Media`
     * while the same share reaches Plex as `/mnt/user/media`. The original tail is spliced back
     * on, because the tail is the part a path-matching test is about.
     *
     * A path is not always the whole value. It turns up inside an error message, inside a
     * `sceneName`, and inside a JSON blob a server embedded as a string. A prefix-only rewrite
     * leaves every one of those untouched, and a leak check that compares raw bytes does not see
     * them either.
     *
     * Once a root has matched, backslashes in the rest of the string become forward slashes.
     * That is the same normalization the prefix case always did, applied from the match onward
     * rather than from the start, so a value that merely mentions a Windows path stops being
     * half-escaped in the committed file.
     */
    private function rewritePathRoots(string $value): string
    {
        if ($this->pathRoots === []) {
            return $value;
        }

        $probe = strtolower(str_replace('\\', '/', $value));

        // Cheap reject first: the character-by-character walk below is the expensive part
        // of redacting a production-sized page, and almost no string in one holds a root.
        $holdsRoot = false;
        foreach ($this->pathRoots as $root => $_placeholder) {
            if (str_contains($probe, $root)) {
                $holdsRoot = true;
                break;
            }
        }
        if (!$holdsRoot) {
            return $value;
        }

        $length = strlen($value);
        $out = '';
        $offset = 0;
        $matchedAny = false;

        while ($offset < $length) {
            $matched = null;
            foreach ($this->pathRoots as $root => $placeholder) {
                if (substr_compare($probe, $root, $offset, strlen($root)) === 0) {
                    $matched = [$root, $placeholder];
                    break;
                }
            }

            if ($matched !== null) {
                [$root, $placeholder] = $matched;
                $out .= $placeholder;
                $offset += strlen($root);
                $matchedAny = true;
                continue;
            }

            $character = $value[$offset];
            $out .= $matchedAny && $character === '\\' ? '/' : $character;
            $offset++;
        }

        return $out;
    }

    private function isSensitiveKey(int|string $key): bool
    {
        return is_string($key) && in_array(strtolower($key), $this->keys, true);
    }
}
