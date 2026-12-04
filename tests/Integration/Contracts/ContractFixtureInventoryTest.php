<?php

declare(strict_types=1);

namespace Tests\Integration\Contracts;

use App\Core\Utils\Cast;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Contracts\ContractFixture;
use Tests\Support\Contracts\ContractFixtureLibrary;
use Tests\Support\Contracts\FixtureNameAnonymizer;
use Tests\Support\Contracts\FixtureRedactor;
use Tests\Support\Contracts\FixtureValueKind;

/**
 * Guards the fixture corpus itself. The properties every recording must have for the
 * contract tests around it to mean anything.
 *
 * Why the corpus needs its own test
 *
 * These files are produced by a tool that is run by hand, against live servers, by someone
 * who may be in a hurry. Four things can go wrong there and none of them announces itself:
 *
 * 1. A secret or a name survives. The recorder refuses to write a file that still
 * contains a known credential, host or title, but "known" is a list, and a list can be
 * short. So the committed files are checked again from the other direction: no value
 * under a credential-shaped key may be anything but the placeholder, no request may
 * name a host other than the canonical one, and every name-bearing value must be one
 * of the pseudonyms the anonymizer published.
 * 2. A case goes missing. The recorder skipped a case whose URL another case had
 * already recorded, print a line, and move on. The manifest closes that: every
 * expected case must be on disk, and every file on disk must be expected.
 * 3. A directory is half re-recorded. Interrupting a re-run against an upgraded
 * product leaves some cases at the new version and some at the old, and a fixture diff
 * then reads as shape drift that never happened.
 * 4. The corpus quietly grows. Fixtures are committed, read in review, and diffed
 * after every upgrade. All of which stop working when a file is a megabyte.
 */
final class ContractFixtureInventoryTest extends TestCase
{
    /** A recording that will not fit on a screen is not going to be read in a review. */
    private const int MAX_FIXTURE_BYTES = 262_144;

    /** The whole corpus. Six products, a few dozen endpoints; larger is a leak of scope. */
    private const int MAX_CORPUS_BYTES = 3_145_728;

    /**
     * @return list<array{string}>
     */
    public static function products(): array
    {
        return array_map(static fn(string $product): array => [$product], ContractFixtureLibrary::PRODUCTS);
    }

    /**
     * The manifest, both directions. A case that has to go must be removed from
     * {@see ContractFixtureLibrary::EXPECTED_CASES}, which is a diff somebody reads.
     */
    #[DataProvider('products')]
    public function testTheFilesOnDiskAreExactlyTheCasesTheManifestDeclares(string $product): void
    {
        $expected = ContractFixtureLibrary::EXPECTED_CASES[$product] ?? [];
        self::assertNotSame([], $expected, $product . ' declares no expected cases.');

        $onDisk = ContractFixtureLibrary::caseNamesOnDisk($product);
        sort($expected);
        sort($onDisk);

        self::assertSame(
            $expected,
            $onDisk,
            $product . ' has drifted from its manifest. Re-run '
            . 'tools/record-integration-fixtures.php --product=' . $product
            . ', or update EXPECTED_CASES if a case is genuinely gone.',
        );
    }

    #[DataProvider('products')]
    public function testEveryRecordingParses(string $product): void
    {
        $fixtures = ContractFixtureLibrary::loadProduct($product);
        self::assertNotSame([], $fixtures, $product . ' has no recordings.');

        foreach ($fixtures as $case => $fixture) {
            self::assertInstanceOf(
                ContractFixture::class,
                $fixture,
                is_string($fixture) ? $fixture : $case . ' did not parse.',
            );
        }
    }

    /**
     * The stamps are the whole reason a re-recording is legible: without them a fixture
     * diff says a shape changed and nothing says between which versions.
     */
    #[DataProvider('products')]
    public function testEveryRecordingIsStampedWithItsProductVersionAndTime(string $product): void
    {
        foreach (ContractFixtureLibrary::replayable($product) as $fixture) {
            self::assertSame($product, $fixture->product, $fixture->case . ' sits in the wrong product directory.');
            self::assertNotSame('', $fixture->productVersion, $fixture->case . ' has no product version.');
            self::assertNotFalse(
                strtotime($fixture->recordedAt),
                $fixture->case . ' has an unreadable recorded_at.',
            );
            self::assertNotSame(
                '',
                $fixture->why,
                $fixture->case . ' does not say what it is for. A fixture nobody can explain is one nobody dares change.',
            );
        }
    }

    /**
     * A recording is a 200 unless its NAME says otherwise.
     *
     * `import-list-exclusions-404` exists precisely to pin that Radarr answers 404 on the
     * route its siblings serve; naming the status is what keeps that from reading as a
     * broken recording, and asserting the name against the status is what keeps the name
     * from becoming decoration.
     */
    #[DataProvider('products')]
    public function testANonSuccessStatusIsDeclaredInTheCaseName(string $product): void
    {
        foreach (ContractFixtureLibrary::replayable($product) as $fixture) {
            self::assertSame(
                ContractFixtureLibrary::expectedStatus($fixture->case),
                $fixture->status,
                $fixture->case . ' recorded HTTP ' . $fixture->status . '. A non-200 has to be '
                . 'deliberate and say so in the case name, e.g. "…-404".',
            );
        }
    }

    /**
     * One version per product directory. See reason 3 in the class docblock.
     */
    #[DataProvider('products')]
    public function testAProductDirectoryHoldsOneRecordingRunRatherThanTwoHalves(string $product): void
    {
        $versions = [];
        foreach (ContractFixtureLibrary::replayable($product) as $fixture) {
            $versions[$fixture->productVersion] = true;
        }

        self::assertCount(
            1,
            $versions,
            $product . ' holds fixtures from more than one product version ('
            . implode(', ', array_keys($versions)) . '). Re-record the whole product.',
        );
    }

    /**
     * Every recorded request names the canonical fixture host and nothing else. The
     * positive form of "no real address was committed".
     */
    #[DataProvider('products')]
    public function testEveryRecordedRequestPointsAtTheCanonicalFixtureHost(string $product): void
    {
        $expected = ContractFixtureLibrary::baseUrl($product);

        foreach (ContractFixtureLibrary::replayable($product) as $fixture) {
            self::assertStringStartsWith(
                $expected . '/',
                $fixture->url,
                $fixture->case . ' names a host other than ' . $expected . '.',
            );
        }
    }

    /**
     * The redaction invariant, checked on the committed bytes: nothing under a
     * credential-shaped key may be anything but the placeholder.
     */
    #[DataProvider('products')]
    public function testNoCredentialShapedFieldSurvivedRedaction(string $product): void
    {
        // Collected rather than asserted in the loop: the *arr payloads carry no
        // credential-shaped key at all, and a loop that asserts nothing is a test that
        // passes for the wrong reason.
        $leaked = [];
        foreach (ContractFixtureLibrary::replayable($product) as $fixture) {
            foreach (self::valuesUnder($fixture->body, ContractFixtureLibrary::SENSITIVE_KEYS, true) as $path => $value) {
                if ($value !== FixtureRedactor::PLACEHOLDER) {
                    $leaked[] = $fixture->product . '/' . $fixture->case . $path;
                }
            }
        }

        self::assertSame([], $leaked, 'Credential-shaped field(s) survived redaction.');
    }

    /**
     * No real title survives. Every name-bearing value in every recording has to be
     * one of the pseudonyms the run published. The same forbidden-list idea as hosts and
     * keys, turned around into an allowlist so the check can be made without committing a
     * single real name to compare against.
     *
     * A fixture hand-edited back toward something real, or one recorded by a build that
     * skipped the anonymizer, fails here.
     *
     * Ids are held to the same standard, for the same reason: `"tvdbId": 301824` is a
     * public handle anyone can paste into a URL to read the title off the page, so leaving
     * it while scrambling the title would have been an index into the thing being hidden.
     *
     * Values the anonymizer would not have touched are exempt by the SAME rules it applies
     * ({@see FixtureNameAnonymizer::isAnonymizableName()} and its siblings), so the two
     * cannot drift apart into a check that fails on a non-candidate or passes over a real
     * one. A value the sampler truncated is matched as a prefix, because that is what the
     * file holds.
     */
    #[DataProvider('products')]
    public function testEveryNameAndIdInEveryRecordingIsAPseudonym(string $product): void
    {
        $pseudonyms = ContractFixtureLibrary::pseudonyms();
        self::assertNotSame(
            [],
            $pseudonyms,
            'No pseudonym list is committed. Re-run tools/record-integration-fixtures.php.',
        );
        $known = array_flip($pseudonyms);

        $real = [];
        foreach (ContractFixtureLibrary::replayable($product) as $fixture) {
            foreach (self::anonymizedValues($fixture->body) as [$pointer, $kind, $value]) {
                foreach (self::piecesToCheck($kind, $value) as $piece) {
                    if (!isset($known[$piece]) && !self::isTruncatedPseudonym($piece, $pseudonyms)) {
                        $real[] = $fixture->product . '/' . $fixture->case . $pointer
                            . ' (' . $kind->name . ') = ' . $piece;
                    }
                }
            }
        }

        self::assertSame([], array_slice($real, 0, 10), 'Value(s) that are not pseudonyms are committed.');
    }

    /**
     * Every string key is triaged, or the build fails.
     *
     * The leaks that survived the first anonymization pass. `movieTitle` on an import-list
     * exclusion, `tag` under a Plex `Role`, `Key` on Jellyfin's `UserData`, `links[].name`,
     * an image's `alt`, `parentSlug`, a `oneLiner` review. Were every one of them a key
     * nobody had thought about. They were found by dumping the corpus and reading 253
     * distinct keys by hand, which works exactly once.
     *
     * So the reading is the test. A string-valued key must be classified: a name, a path,
     * an id, a URL, a name by virtue of its parent, or explicitly listed as the product's
     * own vocabulary. A key in none of those is not "probably fine". It is unreviewed, and
     * an unreviewed key is how each of the above got committed. The failure names the key
     * and shows one value, which is all the triage needs.
     *
     * A container listed anywhere covers what is under it, so `ImageBlurHashes`, whose
     * KEYS are image hashes. Is one entry rather than a list nobody could write down.
     */
    #[DataProvider('products')]
    public function testEveryStringKeyIsClassifiedAsDataOrAsVocabulary(string $product): void
    {
        $unclassified = [];
        foreach (ContractFixtureLibrary::replayable($product) as $fixture) {
            foreach (self::unclassifiedKeys($fixture->body) as $key => $sample) {
                $unclassified[$key] ??= $fixture->product . '/' . $fixture->case
                    . ': "' . $key . '" = ' . var_export($sample, true);
            }
        }

        self::assertSame(
            [],
            array_values($unclassified),
            'Key(s) in no list. Decide what each one holds and add it to ContractFixtureLibrary — '
            . 'NAME_KEYS / PATH_KEYS / ID_KEYS / URL_KEYS / PARENT_NAME_KEYS if it is the user\'s, '
            . 'VOCABULARY_KEYS if it is the product\'s own word.',
        );
    }

    /**
     * A drive-letter path is unambiguous machine identity and cannot appear in a payload
     * from any of these servers by accident.
     */
    #[DataProvider('products')]
    public function testNoRecordingCarriesAWindowsDriveLetterPath(string $product): void
    {
        foreach (ContractFixtureLibrary::replayable($product) as $fixture) {
            $encoded = (string) json_encode($fixture->toArray());
            self::assertSame(
                0,
                preg_match('#"[A-Za-z]:[\\\\/]#', $encoded),
                $fixture->product . '/' . $fixture->case . ' carries an un-rewritten local path.',
            );
        }
    }

    #[DataProvider('products')]
    public function testEveryRecordingIsSmallEnoughToReadInAReview(string $product): void
    {
        $files = glob(ContractFixtureLibrary::directory($product) . '/*.json');
        self::assertIsArray($files);

        foreach ($files as $file) {
            self::assertLessThanOrEqual(
                self::MAX_FIXTURE_BYTES,
                filesize($file),
                basename($file) . ' is larger than a recording should be — the sampler is meant to trim it.',
            );
        }
    }

    public function testTheWholeCorpusStaysSmall(): void
    {
        $files = glob(ContractFixtureLibrary::root() . '/*/*.json');
        self::assertIsArray($files);
        self::assertNotSame([], $files);

        $total = 0;
        foreach ($files as $file) {
            $total += (int) filesize($file);
        }

        self::assertLessThanOrEqual(self::MAX_CORPUS_BYTES, $total, 'The fixture corpus has outgrown "small".');
    }

    /**
     * A trimmed list reports how long it really was, which is what keeps a pagination
     * assertion about the server's arithmetic rather than about the sampler's, and a
     * SALVAGED body reports nothing for its root, because its true length is unknown.
     *
     * The pair is the contract: a count present where none can be known would be a
     * fabricated number, and a count absent where one is knowable loses the evidence.
     */
    #[DataProvider('products')]
    public function testATrimmedListRemembersHowLongItWasUnlessItWasSalvaged(string $product): void
    {
        $wrong = [];
        foreach (ContractFixtureLibrary::replayable($product) as $fixture) {
            foreach ($fixture->trimmed as $pointer => $originalCount) {
                if ($originalCount <= 0) {
                    $wrong[] = $fixture->case . ' reports a trim at ' . $pointer . ' with no count';
                }
            }
            if ($fixture->truncated && array_key_exists('/', $fixture->trimmed)) {
                $wrong[] = $fixture->case . ' was salvaged yet claims to know its root list length';
            }
        }

        self::assertSame([], $wrong);
    }

    /**
     * Exactly one recording is expected to be a salvaged prefix per *arr product. The
     * capped bulk catalog, and nothing else may claim to be one.
     */
    #[DataProvider('products')]
    public function testOnlyTheCappedCatalogFetchIsFlaggedAsSalvaged(string $product): void
    {
        $salvaged = [];
        foreach (ContractFixtureLibrary::replayable($product) as $fixture) {
            if ($fixture->truncated) {
                $salvaged[] = $fixture->case;
            }
        }

        self::assertSame(
            array_values(array_filter($salvaged, static fn(string $case): bool => $case === 'bulk-catalog')),
            $salvaged,
            'Only the byte-capped catalog fetch is abandoned partway; anything else flagged is a truncated response.',
        );
    }

    /**
     * Every string value under one of `$keys`, keyed by its JSON pointer.
     *
     * @param list<string> $keys
     * @param bool         $caseInsensitive credential keys are matched loosely, name keys exactly
     * @return array<string, mixed>
     */
    private static function valuesUnder(mixed $node, array $keys, bool $caseInsensitive, string $pointer = ''): array
    {
        if (!is_array($node)) {
            return [];
        }

        $found = [];
        foreach ($node as $key => $value) {
            $name = Cast::toString($key);
            $childPointer = $pointer . '/' . $name;
            $matches = is_string($key) && (
                $caseInsensitive
                    ? in_array(strtolower($key), $keys, true)
                    : in_array($key, $keys, true)
            );

            if ($matches && is_scalar($value)) {
                $found[$childPointer] = $value;
                continue;
            }
            if ($matches && is_array($value)) {
                foreach ($value as $index => $entry) {
                    if (is_scalar($entry)) {
                        $found[$childPointer . '/' . Cast::toString($index)] = $entry;
                    }
                }
            }
            $found += self::valuesUnder($value, $keys, $caseInsensitive, $childPointer);
        }

        return $found;
    }

    /**
     * Every string value the anonymizer was supposed to reach, with the kind its key gave
     * it. The same walk {@see \Tests\Support\Contracts\FixtureRedactor::redact()} and the
     * recorder's leak check make, through the one shared classifier.
     *
     * @return list<array{string, FixtureValueKind, string}> pointer, kind, value
     */
    private static function anonymizedValues(
        mixed            $node,
        FixtureValueKind $kind = FixtureValueKind::Vocabulary,
        ?string          $parentKey = null,
        string           $pointer = '',
    ): array {
        if (is_string($node)) {
            return $kind->isAnonymized() ? [[$pointer, $kind, $node]] : [];
        }
        if (!is_array($node)) {
            return [];
        }

        $out = [];
        foreach ($node as $key => $value) {
            foreach (self::anonymizedValues(
                $value,
                ContractFixtureLibrary::classify($key, $kind, $parentKey),
                ContractFixtureLibrary::parentKeyFor($key, $parentKey),
                $pointer . '/' . Cast::toString($key),
            ) as $found) {
                $out[] = $found;
            }
        }

        return $out;
    }

    /**
     * The pieces of one committed value that each have to appear in the pseudonym list,
     * with the anonymizer's own eligibility applied so this cannot fail on something that
     * was never a candidate.
     *
     * @return list<string>
     */
    private static function piecesToCheck(FixtureValueKind $kind, string $value): array
    {
        if ($kind === FixtureValueKind::Id) {
            // The anonymizer's own split, so a composite key. Emby's
            // `p-tmdb-Movie-<id>-<hash>`. Is checked in the same two pieces it was minted
            // in, rather than as one string no map could ever hold.
            return array_values(array_filter(
                FixtureNameAnonymizer::idPieces($value),
                static fn(string $piece): bool => FixtureNameAnonymizer::isAnonymizableId($piece),
            ));
        }

        if ($kind === FixtureValueKind::Url) {
            // A relative URL is the product's own artwork route and is committed as
            // recorded; only the part after a real host was ever replaced.
            $rest = FixtureNameAnonymizer::urlRest($value);

            return $rest !== null && FixtureNameAnonymizer::isAnonymizableName($rest) ? [$rest] : [];
        }

        if ($kind === FixtureValueKind::Path) {
            $out = [];
            foreach (self::pathSegments($value) as $segment) {
                // A path segment has the extra bar: a bare `Videos` is a folder label the
                // anonymizer deliberately leaves alone.
                if (FixtureNameAnonymizer::isAnonymizableSegment($segment)) {
                    $out[] = $segment;
                }
            }

            return $out;
        }

        // Whitespace-trimmed only: the anonymizer keys its map by the trimmed value, so a
        // sort name padded with leading spaces (Jellyfin sends plenty) is committed as
        // padding plus a pseudonym. The sampler's ellipsis is deliberately LEFT ON. It is
        // what {@see isTruncatedPseudonym()} recognizes, and stripping it here made every
        // truncated overview look like a name nobody had ever minted.
        $trimmed = trim($value);

        return FixtureNameAnonymizer::isAnonymizableName($trimmed) ? [$trimmed] : [];
    }

    /**
     * A path's segments. Below the fixture media root where it has one, whole where it is
     * relative, with the final extension stripped. The anonymizer harvests a path that
     * way, so it has to be checked that way.
     *
     * @return list<string>
     */
    private static function pathSegments(string $value): array
    {
        $tail = str_starts_with($value, ContractFixtureLibrary::MEDIA_ROOT)
            ? substr($value, strlen(ContractFixtureLibrary::MEDIA_ROOT))
            : $value;
        $segments = array_values(array_filter(explode('/', $tail), static fn(string $s): bool => $s !== ''));
        $last = count($segments) - 1;
        foreach ($segments as $index => $segment) {
            if ($index !== $last) {
                continue;
            }
            // The anonymizer's own stripping, not a second copy of it. The copy was
            // `strrpos('.')`, which cut an album directory called `...And Justice for All`
            // at its third character. So the check compared a two-character stub against
            // the pseudonym list and reported a perfectly good pseudonym as a real name.
            $segments[$index] = FixtureNameAnonymizer::withoutExtension($segment);
        }

        return $segments;
    }

    /**
     * Every string-valued key that no list in {@see ContractFixtureLibrary} accounts for,
     * with one sample value each.
     *
     * `$covered` carries downward: a container that is itself classified answers for
     * everything beneath it, which is what makes `ImageBlurHashes`. Keyed by image hashes
     * nobody can enumerate. One entry rather than an impossible list.
     *
     * @return array<string, string> key => a sample value
     */
    private static function unclassifiedKeys(mixed $node, ?string $parentKey = null, bool $covered = false): array
    {
        if (!is_array($node)) {
            return [];
        }

        $out = [];
        foreach ($node as $key => $value) {
            $name = Cast::toString($key);
            $childCovered = $covered || (is_string($key) && self::isClassified($key, $parentKey));

            if (is_string($value)) {
                if (!$childCovered && is_string($key)) {
                    $out[$name] ??= $value;
                }
                continue;
            }

            $out += self::unclassifiedKeys(
                $value,
                ContractFixtureLibrary::parentKeyFor($key, $parentKey),
                $childCovered,
            );
        }

        return $out;
    }

    /** Whether a key appears in any of the library's lists, as itself or as a container. */
    private static function isClassified(string $key, ?string $parentKey): bool
    {
        return ContractFixtureLibrary::classify($key, FixtureValueKind::Vocabulary, $parentKey)->isAnonymized()
            || in_array($key, ContractFixtureLibrary::VOCABULARY_KEYS, true)
            || array_key_exists($key, ContractFixtureLibrary::PARENT_NAME_KEYS);
    }

    /**
     * Whether a value is the head of some pseudonym. The shape the sampler leaves behind
     * when it cuts a long overview.
     *
     * @param list<string> $pseudonyms
     */
    private static function isTruncatedPseudonym(string $value, array $pseudonyms): bool
    {
        if (!str_ends_with($value, '…')) {
            return false;
        }
        $head = rtrim($value, '…');
        foreach ($pseudonyms as $pseudonym) {
            if (str_starts_with($pseudonym, $head)) {
                return true;
            }
        }

        return false;
    }
}
