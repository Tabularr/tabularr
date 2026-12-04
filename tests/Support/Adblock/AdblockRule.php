<?php

declare(strict_types=1);

namespace Tests\Support\Adblock;

/**
 * One network filter from an ad-block list, in the uBlock Origin syntax, that can block a
 * first-party request to the app.
 *
 * `parse()` returns null for every line that cannot: comments, cosmetic filters, filters
 * anchored to a host, filters limited to third-party requests or to named sites, and
 * modifiers that rewrite a request rather than block it. A line with an option this class
 * does not know is also null, and `unknownOptions()` names it so the recorder can report it.
 */
final readonly class AdblockRule
{
    /** Request types, with each alias mapped to the name `appliesTo()` is called with. */
    private const array TYPES = [
        'script'         => 'script',
        'stylesheet'     => 'stylesheet',
        'css'            => 'stylesheet',
        'image'          => 'image',
        'font'           => 'font',
        'media'          => 'media',
        'xmlhttprequest' => 'xmlhttprequest',
        'xhr'            => 'xmlhttprequest',
        'fetch'          => 'xmlhttprequest',
        'subdocument'    => 'subdocument',
        'frame'          => 'subdocument',
        'document'       => 'document',
        'doc'            => 'document',
        'object'         => 'object',
        'ping'           => 'ping',
        'beacon'         => 'ping',
        'websocket'      => 'websocket',
        'other'          => 'other',
    ];

    /** Options that leave a rule applying to a first-party request. */
    private const array NEUTRAL_OPTIONS = [
        'important', 'match-case', 'first-party', '1p', '~third-party', '~3p', 'strict1p', 'all',
        'redirect', 'empty', 'mp4',
    ];

    /** Options whose rule never blocks a first-party request to the app. */
    private const array EXCLUDING_OPTIONS = [
        'third-party', '3p', '~first-party', '~1p', 'strict3p', 'csp', 'removeparam', 'generichide',
        'ghide', 'elemhide', 'ehide', 'specifichide', 'shide', 'inline-script', 'inline-font',
        'popup', 'popunder', 'cname', 'badfilter', 'genericblock',
    ];

    /** Value options whose rule never blocks a first-party request to the app. */
    private const array EXCLUDING_VALUE_OPTIONS = [
        'to', 'denyallow', 'header', 'method', 'ipaddress', 'csp', 'removeparam', 'permissions',
        'replace', 'urltransform', 'uritransform', 'urlskip', 'redirect-rule', 'rewrite',
    ];

    /**
     * @param list<string> $types
     * @param list<string> $excludedTypes
     */
    private function __construct(
        public string $text,
        public bool $exception,
        public bool $important,
        private string $regex,
        private string $literal,
        private array $types,
        private array $excludedTypes,
    ) {}

    public static function parse(string $line): ?self
    {
        $line = trim($line);
        if (!self::isNetworkFilter($line)) {
            return null;
        }

        $exception = str_starts_with($line, '@@');
        $body = $exception ? substr($line, 2) : $line;
        if ($body === '' || $body[0] === '|') {
            return null;
        }

        [$pattern, $options] = self::split($body);
        if (self::unknownOptions($line) !== []) {
            return null;
        }

        $types = [];
        $excludedTypes = [];
        $important = false;
        $matchCase = false;
        foreach ($options as $option) {
            $negated = str_starts_with($option, '~');
            $name = ltrim($option, '~');
            [$key, $value] = array_pad(explode('=', $name, 2), 2, null);
            if (in_array($option, self::EXCLUDING_OPTIONS, true)
                || ($value !== null && in_array($key, self::EXCLUDING_VALUE_OPTIONS, true))) {
                return null;
            }
            if (($key === 'domain' || $key === 'from') && !self::excludesOnlyNamedSites((string) $value)) {
                return null;
            }
            if (isset(self::TYPES[$name])) {
                if ($negated) {
                    $excludedTypes[] = self::TYPES[$name];
                } else {
                    $types[] = self::TYPES[$name];
                }
            }
            $important = $important || $option === 'important';
            $matchCase = $matchCase || $option === 'match-case';
        }

        $regex = self::regexFor($pattern, $matchCase);
        if ($regex === null) {
            return null;
        }

        return new self($line, $exception, $important, $regex, self::literalOf($pattern), $types, $excludedTypes);
    }

    /**
     * Names the options in a network filter line that this class does not recognize.
     *
     * @return list<string>
     */
    public static function unknownOptions(string $line): array
    {
        $line = trim($line);
        if (!self::isNetworkFilter($line)) {
            return [];
        }
        $body = str_starts_with($line, '@@') ? substr($line, 2) : $line;
        $unknown = [];
        foreach (self::split($body)[1] as $option) {
            $name = ltrim($option, '~');
            $key = explode('=', $name, 2)[0];
            $known = isset(self::TYPES[$name])
                || in_array($option, self::NEUTRAL_OPTIONS, true)
                || in_array($option, self::EXCLUDING_OPTIONS, true)
                || in_array($key, self::EXCLUDING_VALUE_OPTIONS, true)
                || in_array($key, ['domain', 'from', 'redirect', 'reason'], true);
            if (!$known) {
                $unknown[] = $option;
            }
        }

        return $unknown;
    }

    /** Reports whether the rule matches a request of the given type to the given URL. */
    public function appliesTo(string $url, string $type): bool
    {
        if ($this->types !== [] && !in_array($type, $this->types, true)) {
            return false;
        }
        if (in_array($type, $this->excludedTypes, true)) {
            return false;
        }

        if ($this->literal !== '' && stripos($url, $this->literal) === false) {
            return false;
        }

        return preg_match($this->regex, $url) === 1;
    }

    /**
     * Splits a filter body into its pattern and its options.
     *
     * A body that opens and closes with a slash is a regular expression, so its options
     * start after the last `/$`. Any other body has its options after the last `$`.
     *
     * @return array{0: string, 1: list<string>}
     */
    private static function split(string $body): array
    {
        $at = false;
        if (str_starts_with($body, '/') && !str_ends_with($body, '/')) {
            $slash = strrpos($body, '/$');
            $at = $slash === false || $slash === 0 ? false : $slash + 1;
        }
        if ($at === false && !(str_starts_with($body, '/') && str_ends_with($body, '/') && strlen($body) > 1)) {
            $dollar = strrpos($body, '$');
            $at = $dollar !== false && preg_match('/^~?[a-z0-9_-]+(?:[=,]|$)/i', substr($body, $dollar + 1)) === 1
                ? $dollar
                : false;
        }
        if ($at === false) {
            return [$body, []];
        }

        $options = array_values(array_filter(
            array_map(static fn(string $o): string => strtolower(trim($o)), explode(',', substr($body, $at + 1))),
            static fn(string $o): bool => $o !== '',
        ));

        return [substr($body, 0, $at), $options];
    }

    /** Reports whether a line is a network filter rather than a comment or a cosmetic filter. */
    private static function isNetworkFilter(string $line): bool
    {
        if ($line === '' || $line[0] === '!' || $line[0] === '[') {
            return false;
        }

        return preg_match('/#[@?$%^]*#/', $line) !== 1 && !str_contains($line, '$$');
    }

    private static function excludesOnlyNamedSites(string $sites): bool
    {
        foreach (explode('|', $sites) as $site) {
            if (!str_starts_with($site, '~')) {
                return false;
            }
        }

        return true;
    }

    /** Returns the longest text every match contains, or an empty string for a regular expression. */
    private static function literalOf(string $pattern): string
    {
        if (strlen($pattern) > 1 && str_starts_with($pattern, '/') && str_ends_with($pattern, '/')) {
            return '';
        }
        $pieces = preg_split('/[*^|]+/', $pattern) ?: [];
        usort($pieces, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));

        return $pieces[0] ?? '';
    }

    /** Compiles a pattern, returning null for one PCRE cannot compile. */
    private static function regexFor(string $pattern, bool $matchCase): ?string
    {
        $flags = $matchCase ? '' : 'i';
        if (strlen($pattern) > 1 && str_starts_with($pattern, '/') && str_ends_with($pattern, '/')) {
            $regex = '~' . str_replace('~', '\~', substr($pattern, 1, -1)) . '~' . $flags;
        } else {
            $endAnchor = str_ends_with($pattern, '|');
            $plain = trim($endAnchor ? substr($pattern, 0, -1) : $pattern, '*');
            $quoted = strtr(preg_quote($plain, '~'), ['\*' => '.*', '\^' => '(?:[^\w%.\-]|$)']);
            $regex = '~' . $quoted . ($endAnchor ? '$' : '') . '~' . $flags;
        }

        return @preg_match($regex, '') === false ? null : $regex;
    }
}
