<?php

declare(strict_types=1);

namespace Tests\Support\Contracts;

use App\Core\Utils\Cast;
use Closure;

/**
 * Records one product's cases by driving real client code, keeping whatever requests it made,
 * then redacting, trimming, leak-checking and writing them.
 *
 * It lives here rather than inside `tools/record-integration-fixtures.php` so that the parts
 * with rules, the manifest check, deduplication, naming and the leak check, are analyzed by
 * PHPStan and covered by unit tests. The tool keeps the argument parsing and the list of cases.
 *
 * Nothing is written during the first phase. {@see viaClient()} and {@see direct()} stage what
 * they recorded, and {@see flush()} writes. The name substitution map is built by harvesting the
 * raw payloads as they arrive, and a title first seen in the last recording of the run has to be
 * replaced in the first one too. Writing eagerly would leave whichever fixture came before the
 * harvest carrying the real name, a hole that depends on the order the cases happen to run in.
 * Staging costs a few megabytes of memory and removes the question. It is also why the tool
 * stages every product before flushing any of them, because a user's Sonarr and their Plex hold
 * the same shows.
 *
 * The leak check is a refusal rather than a warning. A fixture is written only if its encoded
 * bytes contain none of the forbidden strings: the live API keys, the real base URLs, the real
 * media roots, and every real name the anonymizer collected. Redaction is supposed to have
 * handled all of them, and "supposed to" is how a credential gets committed. A case that fails
 * the check is reported and left unwritten, so the operator sees a gap rather than finding out
 * later from `git log -p`.
 *
 * Both sides of that comparison are normalized first, separator runs to a single `/` and then
 * lowercased. Without it, `Z:\Media` in a payload sails past a forbidden `Z:/Media`, and a root
 * that reached one product in a different case sails past too.
 *
 * Duplicates are not failures. Two cases can end up at one URL, because Lidarr's track files are
 * the same endpoint whether `ServarrFilesClient` or `LidarrTrackFileClient` asks. The second
 * does not overwrite the first and does not vanish either. Its `why` is folded into the one that
 * gets written, so the rationale survives in the file that exists. It is counted apart from a
 * refusal and does not affect the exit code.
 *
 * Discovery reads the raw body. The recorder chains: the catalog gives an item id, the item
 * gives a quality-profile id, a listing page gives the rating keys the batch route is asked for.
 * Those reads take the body as the server sent it, before redaction blanked an id and before the
 * sampler cut the list, so the chain is not limited by the committed form of its own previous
 * step.
 */
final class CaseRecorder
{
    /** @var array<string, list<mixed>> case => raw decoded bodies, in request order */
    private array $rawBodies = [];

    private string $lastCase = '';

    private string $version = 'unknown';

    /** @var array<string, string> */
    private array $substitutions;

    /** @var list<string> extra sensitive key names for the case(s) being recorded now */
    private array $extraKeys = [];

    /** @var array<string, string> request key => the case name already staged for it */
    private array $seenRequests = [];

    /**
     * @var array<string, array{
     *     why: string, version: string, exchange: RecordedExchange,
     *     sampler: FixtureSampler, keys: list<string>
     * }> case name => what will be written for it
     */
    private array $staged = [];

    private int $written = 0;

    private int $duplicates = 0;

    /** @var list<string> */
    private array $failures = [];

    /** @var list<ContractFixture> everything that passed the leak check this run */
    private array $built = [];

    /**
     * @param array<string, string> $substitutions exact string => replacement (secrets, hosts)
     * @param array<string, string> $pathRoots     real root => placeholder root
     * @param list<string>          $forbidden     strings that must not survive into a file
     * @param Closure               $report        `callable(string): void`, the progress sink
     * @param string|null           $root          where fixtures are written and pruned,
     *                                             {@see ContractFixtureLibrary::root()} when null
     * @param list<string>          $onlyCases     the cases this run records, every other one
     *                                             asking nothing and keeping its file, or every
     *                                             case when empty
     */
    public function __construct(
        private readonly string                $product,
        private readonly RecordingHttpClient   $http,
        array                                  $substitutions,
        private readonly array                 $pathRoots,
        private readonly FixtureSampler        $sampler,
        private readonly string                $recordedAt,
        private readonly array                 $forbidden,
        private readonly bool                  $dryRun,
        private readonly FixtureNameAnonymizer $anonymizer,
        private readonly Closure               $report,
        private readonly ?string               $root = null,
        private readonly array                 $onlyCases = [],
    ) {
        $this->substitutions = $substitutions;
    }

    /**
     * Whether this run records the case, which a run narrowed to some cases says only of those,
     * so a run that asks a provider for two new answers sends two requests and rewrites two files.
     */
    public function wants(string $case): bool
    {
        return $this->onlyCases === [] || in_array($case, $this->onlyCases, true);
    }

    /** The version string stamped onto every fixture staged from here on. */
    public function version(string $version): void
    {
        $this->version = $version;
    }

    /**
     * Adds an exact-string rewrite for the rest of the run.
     *
     * It is used for identity that is not a credential but is still this machine's, such as a
     * Jellyfin user's GUID. Those are canonicalized rather than erased, because they appear in
     * the request URLs that are the replay key. Erase one and the committed URL matches nothing
     * a test can ask for. Canonicalize it and the test passes the same fake back.
     */
    public function substitute(string $from, string $to): void
    {
        $trimmed = trim($from);
        if ($trimmed !== '') {
            $this->substitutions[$trimmed] = $to;
        }
    }

    /**
     * Extra key names to blank for the cases recorded next. Pass `[]` to clear.
     *
     * @param list<string> $keys
     */
    public function extraSensitiveKeys(array $keys): void
    {
        $this->extraKeys = $keys;
    }

    /**
     * Records every request a piece of real client code makes.
     *
     * `$sampler` overrides the run's default for this case alone. One thing needs it, the pages
     * the `Fields=` contract is measured on. Delivered there means any item on the page carried
     * the field, and a field a server fills in for one title in ten is absent from three sampled
     * items by luck rather than by policy, so those pages keep a wider sample and the omission
     * table describes the server rather than the draw.
     *
     * @param callable(): mixed $drive invokes the client, and its return value is ignored,
     *        because what is being recorded is the conversation rather than the outcome
     */
    public function viaClient(string $case, string $why, callable $drive, ?FixtureSampler $sampler = null): void
    {
        if (!$this->wants($case)) {
            return;
        }
        $this->http->reset();
        $drive();
        $this->stage($case, $why, $this->http->exchanges(), $sampler);
    }

    /**
     * Records one GET the recorder issues itself.
     *
     * It is reserved for the endpoints no client method can be pointed at without paying for
     * the whole catalog. `$maxBytes` abandons the transfer partway and the leading complete
     * records are salvaged, as {@see RecordedExchange::decode()} describes. The URL is still
     * composed from production's own context object at the call site, so a replayed client that
     * builds a different one still misses.
     *
     * `log_failure` goes off with the cap. Abandoning the transfer is the plan, cURL reports it
     * as `Callback aborted`, and the transport would otherwise write an ERROR line into the
     * app's main log for something that worked as intended.
     *
     * @param list<string> $headers
     */
    public function direct(string $case, string $why, string $url, array $headers, int $maxBytes = 0): void
    {
        if (!$this->wants($case)) {
            return;
        }
        $this->http->reset();

        if ($maxBytes <= 0) {
            $this->http->get($url, $headers);
            $this->stage($case, $why, $this->http->exchanges());

            return;
        }

        $sink = fopen('php://temp', 'w+b');
        if ($sink === false) {
            $this->fail($case, 'could not open a scratch stream');

            return;
        }
        $this->http->getToStream($url, $sink, $headers, ['max_bytes' => $maxBytes, 'log_failure' => false]);
        fclose($sink);

        $this->stage($case, $why, $this->http->exchanges());
    }

    /**
     * Builds, checks and writes everything staged. Call once, after every product has been
     * recorded, so the name map is complete.
     */
    public function flush(): void
    {
        // The discovery bodies have done their job, because every id they were kept for is
        // already in a staged request. They are the largest thing here, since a Jellyfin page is
        // 500 items and an *arr catalog is a two-megabyte prefix, and holding them through the
        // write pushes a staged run past the CLI memory limit.
        $this->rawBodies = [];

        // Settle first. A pseudonym that reproduces another harvested name would put that name
        // into the file, and only the completed map can tell.
        $this->anonymizer->settle();

        $substitutions = $this->substitutions;
        $names = $this->anonymizer->substitutions();
        $ids = $this->anonymizer->idSubstitutions();
        $urls = $this->anonymizer->urlSubstitutions();
        $forbidden = $this->forbidden;

        foreach ($this->staged as $name => $entry) {
            $writer = new FixtureWriter(
                new FixtureRedactor(
                    $substitutions,
                    [...ContractFixtureLibrary::SENSITIVE_KEYS, ...$entry['keys']],
                    $this->pathRoots,
                    $names,
                    $ids,
                    $urls,
                ),
                $entry['sampler'],
                $this->root,
            );

            $fixture = $writer->build(
                $this->product,
                $name,
                $entry['version'],
                $entry['why'],
                $entry['exchange'],
                $this->recordedAt,
            );

            $leak = self::leaked($fixture, $forbidden)
                ?? self::nameLeaked($fixture, $this->anonymizer->reals(), $this->anonymizer->realIds());
            if ($leak !== null) {
                $this->fail($name, 'REFUSED — ' . $leak . ' survived redaction');
                continue;
            }

            $this->built[] = $fixture;

            if ($this->dryRun) {
                $this->written++;
                ($this->report)('    ~ ' . $name . ' (dry run) ' . $fixture->method . ' ' . $fixture->url);
                continue;
            }

            $error = $writer->write($fixture);
            if ($error !== null) {
                $this->fail($name, $error);
                continue;
            }

            $this->written++;
            ($this->report)('    + ' . $name . '  ' . $fixture->method . ' ' . $fixture->url);
        }
    }

    /**
     * A list out of the most recently recorded case's raw body, walking `$keys`.
     *
     * @return list<mixed>
     */
    public function lastList(string ...$keys): array
    {
        return $this->listFrom($this->lastCase, ...$keys);
    }

    /**
     * The most recently recorded case's raw body as a key/value map.
     *
     * @return array<string, mixed>
     */
    public function lastMap(): array
    {
        $body = $this->rawBodies[$this->lastCase][0] ?? null;
        if (!is_array($body)) {
            return [];
        }

        $out = [];
        foreach ($body as $key => $value) {
            $out[Cast::toString($key)] = $value;
        }

        return $out;
    }

    /**
     * A list out of a named case's raw body.
     *
     * A Plex body is unwrapped from its `MediaContainer` on the way, and a Jellyfin body that is
     * already a bare list is returned as-is, so a caller names only the child it wants,
     * `Metadata`, `Items` or `Directory`, or nothing at all.
     *
     * @return list<mixed>
     */
    public function listFrom(string $case, string ...$keys): array
    {
        $node = $this->rawBodies[$case][0] ?? null;
        if (!is_array($node)) {
            return [];
        }

        $container = $node['MediaContainer'] ?? null;
        if (is_array($container)) {
            $node = $container;
        }

        foreach ($keys as $key) {
            $child = $node[$key] ?? null;
            if (!is_array($child)) {
                return [];
            }
            $node = $child;
        }

        return array_values($node);
    }

    public function written(): int
    {
        return $this->written;
    }

    /** Cases that resolved to a URL another case had already recorded. Not a failure. */
    public function duplicates(): int
    {
        return $this->duplicates;
    }

    /**
     * Cases that could not be recorded or written, with the reason. A non-empty list is
     * what makes the recorder exit non-zero.
     *
     * @return list<string>
     */
    public function failures(): array
    {
        return $this->failures;
    }

    /**
     * Every fixture built this run that passed the leak check. They are the same objects that
     * were written, or that would have been on a dry run.
     *
     * @return list<ContractFixture>
     */
    public function builtFixtures(): array
    {
        return $this->built;
    }

    /**
     * Deletes every recording in this product's directory that this run did not write.
     *
     * A case removed from {@see ContractFixtureLibrary::EXPECTED_CASES}, or one whose endpoint
     * the product no longer serves, otherwise sits on disk forever being replayed by nobody, and
     * the inventory test's "every file is expected" direction turns that into a failure somebody
     * has to go and understand.
     *
     * It is refused on a dry run, where nothing was written to reconcile against, refused on a
     * run narrowed to some cases, which leaves the others' files as they are, and refused when
     * any case in this product failed, because a partial run's "did not write" means "could not"
     * rather than "no longer wanted".
     *
     * @return list<string> the case names deleted
     */
    public function prune(): array
    {
        if ($this->dryRun || $this->onlyCases !== [] || $this->failures !== []) {
            return [];
        }

        $kept = [];
        foreach ($this->built as $fixture) {
            $kept[$fixture->case] = true;
        }

        $deleted = [];
        foreach (ContractFixtureLibrary::caseNamesOnDisk($this->product, $this->root) as $case) {
            if (isset($kept[$case])) {
                continue;
            }
            if (@unlink(ContractFixtureLibrary::path($this->product, $case, $this->root))) {
                $deleted[] = $case;
                ($this->report)('    - ' . $case . ' (pruned: this run did not record it)');
            }
        }

        return $deleted;
    }

    /**
     * Stages the exchanges of one case, harvesting names out of them on the way.
     *
     * A case that made several requests, such as Jellyfin's `getItemsByIds()` retry without a
     * user context or a two-lookup artist search, gets one entry per request, suffixed `-2` and
     * `-3`. Both halves belong to the recording, and the first request is the one the contract
     * is about.
     *
     * @param list<RecordedExchange> $exchanges
     */
    private function stage(string $case, string $why, array $exchanges, ?FixtureSampler $sampler = null): void
    {
        $this->lastCase = $case;
        $this->rawBodies[$case] = [];

        if ($exchanges === []) {
            $this->fail($case, 'the client made no request');

            return;
        }

        foreach ($exchanges as $index => $exchange) {
            $raw = $exchange->decode()->value;
            $this->rawBodies[$case][] = $raw;
            $this->anonymizer->harvest($raw);

            $name = $index === 0 ? $case : $case . '-' . ($index + 1);

            $expected = ContractFixtureLibrary::EXPECTED_CASES[$this->product] ?? [];
            if (!in_array($name, $expected, true)) {
                $this->fail(
                    $name,
                    'is not in ContractFixtureLibrary::EXPECTED_CASES[' . $this->product . '] — '
                    . 'add it there so the inventory test knows to expect it',
                );
                continue;
            }

            $duplicateOf = $this->seenRequests[$exchange->method . ' ' . $exchange->url] ?? null;
            if ($duplicateOf !== null) {
                $this->foldWhyInto($duplicateOf, $name, $why);
                continue;
            }

            $this->seenRequests[$exchange->method . ' ' . $exchange->url] = $name;
            $this->staged[$name] = [
                'why'      => $why,
                'version'  => $this->version,
                'exchange' => $exchange,
                'sampler'  => $sampler ?? $this->sampler,
                'keys'     => $this->extraKeys,
            ];
        }
    }

    /**
     * Folds a duplicate case's rationale into the one that will be written for that URL.
     *
     * The recording is the same bytes either way. What the second case had that the first did
     * not is its `why`, and that is the part a reader needs.
     */
    private function foldWhyInto(string $existingCase, string $duplicateCase, string $why): void
    {
        $this->duplicates++;
        $existing = $this->staged[$existingCase] ?? null;
        if ($existing !== null && !str_contains($existing['why'], $why)) {
            $existing['why'] .= ' ALSO: ' . $why;
            $this->staged[$existingCase] = $existing;
        }

        ($this->report)(
            '    = ' . $duplicateCase . ' is the same request as ' . $existingCase
            . ' — its rationale was folded in',
        );
    }

    /**
     * The first forbidden string still present in the encoded fixture, or null.
     *
     * @param list<string> $forbidden
     */
    private static function leaked(ContractFixture $fixture, array $forbidden): ?string
    {
        $encoded = self::normalize(
            (string) json_encode($fixture->toArray(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        );
        foreach ($forbidden as $needle) {
            $trimmed = trim($needle);
            if (strlen($trimmed) >= 4 && str_contains($encoded, self::normalize($trimmed))) {
                return $trimmed;
            }
        }

        return null;
    }

    /**
     * The first harvested name still present in a value of the fixture, or null.
     *
     * The check is scoped to what the substitution reached rather than to the encoded bytes, for
     * three reasons:
     *
     *  - the encoded fixture contains this suite's own `why` prose, so a case explaining "the
     *    administrator lookup" is refused the moment a Jellyfin user is called `administrator`;
     *  - it contains the API's vocabulary, such as `X-Plex-Container-Start`, `IncludeItemTypes`
     *    and `episodeFileId`, which a name is allowed to coincide with, because the name map
     *    does not rewrite keys or routes;
     *  - and it contains values that are vocabulary too, such as `"Type": "Movie"` and the
     *    client's own `Fields=` list, neither of which is substituted and neither of which is a
     *    leak.
     *
     * Names are matched exactly in case and must stand on their own, with no letter or digit
     * either side. Anything looser refuses a whole run over `seriesId`.
     *
     * The needles go into chunked alternations rather than a `strpos` each, because a run
     * harvests thousands of names and there are thousands of values.
     *
     * Ids are checked the same way but against their own values only. A four-digit provider id
     * turning up inside a scrambled title is a coincidence at those odds rather than evidence,
     * and treating it as evidence would refuse a whole run for nothing.
     *
     * @param list<string> $names
     * @param list<string> $ids
     */
    private static function nameLeaked(ContractFixture $fixture, array $names, array $ids): ?string
    {
        // Scoped to what the substitution reached: values under a key the classifier calls the
        // user's, plus the search parameters of the request. Anything wider reads the API's own
        // vocabulary, such as `"Type": "Movie"` and `Fields=…,Genres,…`, and refuses a whole run
        // because the user happens to have a library called `Movie`.
        $byKind = self::anonymizedValues($fixture->body);
        $search = [];
        foreach (ContractFixtureLibrary::NAME_QUERY_PARAMS as $parameter) {
            foreach ($fixture->queryList($parameter) as $value) {
                $search[] = $value;
            }
        }

        $named = [
            ...($byKind[FixtureValueKind::Name->name] ?? []),
            ...($byKind[FixtureValueKind::Path->name] ?? []),
            ...($byKind[FixtureValueKind::Url->name] ?? []),
            ...$search,
        ];
        $identified = [...($byKind[FixtureValueKind::Id->name] ?? []), ...$search];

        return self::firstPresent($names, $named) ?? self::firstPresent($ids, $identified);
    }

    /**
     * The first of `$needles` standing on its own inside any of `$values`, or null.
     *
     * Needles are matched exactly in case and must be delimited by something that is neither a
     * letter nor a digit. Anything looser refuses a whole run over `seriesId`.
     *
     * They go into chunked alternations rather than a `strpos` each, because a run harvests
     * thousands of names and there are thousands of values.
     *
     * @param list<string> $needles
     * @param list<string> $values
     */
    private static function firstPresent(array $needles, array $values): ?string
    {
        if ($needles === [] || $values === []) {
            return null;
        }
        // Provider-token frames are blanked first. `{imdb-…}` belongs in the committed file, and
        // `imdb` is also a real Lidarr `links[].name`, so without this the check refuses a
        // fixture for holding the very thing it was told to preserve.
        $haystack = implode(
            "\n",
            array_map(FixtureNameAnonymizer::withoutProviderTokens(...), $values),
        );
        if (trim($haystack) === '') {
            return null;
        }

        foreach (FixtureNameAnonymizer::alternationChunks($needles) as $chunk) {
            $alternation = implode('|', $chunk);
            $matches = [];
            if (preg_match('/(?<![A-Za-z0-9])(' . $alternation . ')(?![A-Za-z0-9])/', $haystack, $matches) === 1) {
                return $matches[1];
            }
        }

        return null;
    }

    /**
     * Every string value in a decoded payload that the substitution was supposed to reach,
     * grouped by the kind its key gave it.
     *
     * The same classifier {@see FixtureRedactor::redact()} walks with, so the check and the
     * substitution cannot disagree about what a value is.
     *
     * @return array<string, list<string>> {@see FixtureValueKind} name => values
     */
    private static function anonymizedValues(
        mixed            $node,
        FixtureValueKind $kind = FixtureValueKind::Vocabulary,
        ?string          $parentKey = null,
    ): array {
        if (is_string($node)) {
            return $kind->isAnonymized() ? [$kind->name => [$node]] : [];
        }
        if (!is_array($node)) {
            return [];
        }

        $out = [];
        foreach ($node as $key => $entry) {
            $found = self::anonymizedValues(
                $entry,
                ContractFixtureLibrary::classify($key, $kind, $parentKey),
                ContractFixtureLibrary::parentKeyFor($key, $parentKey),
            );
            foreach ($found as $name => $values) {
                foreach ($values as $value) {
                    $out[$name][] = $value;
                }
            }
        }

        return $out;
    }

    /**
     * The comparison form: one separator, one case.
     *
     * A run of separators collapses to a single `/` rather than one for one. JSON escapes a
     * backslash, so `Z:\Media` reaches an encoded fixture as `Z:\\Media`, two literal
     * backslashes, and a one-for-one rewrite turns that into `Z://Media` while the needle
     * becomes `Z:/Media`, which is a miss. Collapsing runs lands both spellings on the same
     * string.
     */
    private static function normalize(string $value): string
    {
        return strtolower(Cast::toString(preg_replace('#[\\\\/]+#', '/', $value)));
    }

    private function fail(string $case, string $reason): void
    {
        $this->failures[] = $this->product . '/' . $case . ': ' . $reason;
        ($this->report)('    ! ' . $case . ' — ' . $reason);
    }
}
