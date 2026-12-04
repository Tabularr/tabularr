<?php

declare(strict_types=1);

namespace Tests\Unit\Config\Cli;

use App\Config\Cli\OptionValueShape;
use App\Config\Cli\TaskOptionArgParser;
use App\Core\Models\LogLevel;
use PHPUnit\Framework\TestCase;

/**
 * `--option key=value` parsing.
 *
 * The value rules exist because a command line has no types: without JSON there is no
 * way to say `true` rather than `"true"`, and a task that reads a bool would get a
 * non-empty string (i.e. truthy) for `false`.
 */
final class TaskOptionArgParserTest extends TestCase
{
    private const array LIST = ['languages' => OptionValueShape::List];

    private TaskOptionArgParser $parser;

    protected function setUp(): void
    {
        $this->parser = new TaskOptionArgParser();
    }

    /**
 * getopt hands back a bare string for ONE occurrence and a list for several.
 * Both shapes must work or `--option x=1` behaves differently from
 * `--option x=1 --option y=2`.
 */
    public function testAcceptsBothGetoptShapes(): void
    {
        $this->assertSame(['a' => 1], $this->parser->parse('a=1'));
        $this->assertSame(['a' => 1, 'b' => 2], $this->parser->parse(['a=1', 'b=2']));
    }

    /**
     * A command line cannot carry a NUL byte, but JSON writes one as `\u0000`, so an option whose
     * value holds one once it is read is left out whole and refused, and the other options stay.
     */
    public function testAnOptionWhoseJsonHoldsANulByteIsLeftOutAndRefused(): void
    {
        $raw = ['paths=["/media/a","/media/b\u0000"]', 'force_remux=true', 'target="/m\u0000"', 'upgrades_json=[{"path":"/x\u0000"}]'];
        $shapes = ['paths' => OptionValueShape::List, 'upgrades_json' => OptionValueShape::Text];

        self::assertSame(['force_remux' => true], $this->parser->parse($raw, $shapes));
        $refusals = $this->parser->nulByteRefusals($raw);
        self::assertCount(3, $refusals);
        self::assertSame(LogLevel::Warning, $refusals[0]->getLogLevel());
        self::assertStringStartsWith('The value of --option paths at `1`, /media/b\0, holds a NUL byte', $refusals[0]->getMessage());
        self::assertSame([], $this->parser->nulByteRefusals(['paths=["/media/a"]', 'x=1']));
    }

    public function testAbsentFlagYieldsNoOptions(): void
    {
        $this->assertSame([], $this->parser->parse(null));
        $this->assertSame([], $this->parser->parse(false));
        $this->assertSame([], $this->parser->parse([]));
    }

    public function testJsonScalarsKeepTheirType(): void
    {
        $this->assertSame(['force_remux' => true], $this->parser->parse('force_remux=true'));
        $this->assertSame(['force_remux' => false], $this->parser->parse('force_remux=false'));
        $this->assertSame(['bitrate_threshold_kbps' => 5000], $this->parser->parse('bitrate_threshold_kbps=5000'));
        $this->assertSame(['size_diff_ratio' => 0.025], $this->parser->parse('size_diff_ratio=0.025'));
    }

    public function testAListOptionDecodesAJsonList(): void
    {
        $this->assertSame(['languages' => ['en', 'eng']], $this->parser->parse('languages=["en","eng"]', self::LIST));
    }

    public function testAListOptionTakesTheCommaShorthand(): void
    {
        $this->assertSame(['languages' => ['en', 'eng']], $this->parser->parse('languages=en,eng', self::LIST));
        $this->assertSame(['languages' => ['en', 'eng']], $this->parser->parse('languages=en, eng', self::LIST));
        $this->assertSame(['languages' => ['en']], $this->parser->parse('languages=en', self::LIST));
    }

    /** A text option holding JSON, such as the records of Clean Up After Media Manager Upgrades, stays text. */
    public function testATextOptionTakesTheValueAsWritten(): void
    {
        $json = '[{"type":"radarr","file":"/films/a,b.mkv"}]';
        $shapes = ['upgrades_json' => OptionValueShape::Text];

        $this->assertSame(['upgrades_json' => $json], $this->parser->parse('upgrades_json=' . $json, $shapes));
        $this->assertSame(['upgrades_json' => 'a,b'], $this->parser->parse('upgrades_json=a,b', $shapes));
        $this->assertSame(['upgrades_json' => 'true'], $this->parser->parse('upgrades_json=true', $shapes));
    }

    /** Only an option declared as a list takes a list. A scalar keeps a JSON list as text. */
    public function testAScalarOptionNeverBecomesAList(): void
    {
        $this->assertSame(['note' => '["en","eng"]'], $this->parser->parse('note=["en","eng"]'));
        $this->assertSame(['note' => 'en,eng'], $this->parser->parse('note=en,eng'));
        $this->assertSame(['note' => '{"a":1}'], $this->parser->parse('note={"a":1}'));
    }

    public function testNonJsonValueFallsBackToString(): void
    {
        $this->assertSame(['note' => 'hello'], $this->parser->parse('note=hello'));
        $this->assertSame(['note' => ''], $this->parser->parse('note='));
    }

    /** A value may legitimately contain '='. A regex, a JSON object. Split once. */
    public function testOnlyTheFirstEqualsSplitsThePair(): void
    {
        $this->assertSame(['pattern' => 'a=b=c'], $this->parser->parse('pattern=a=b=c'));
    }

    /** JSON is the escape hatch when a value contains a literal comma. */
    public function testJsonPreservesALiteralCommaInsideAValue(): void
    {
        $this->assertSame(['exclude_filenames' => ['a,b']], $this->parser->parse('exclude_filenames=["a,b"]', ['exclude_filenames' => OptionValueShape::List]));
    }

    public function testLaterOccurrenceOfTheSameKeyWins(): void
    {
        $this->assertSame(['a' => 2], $this->parser->parse(['a=1', 'a=2']));
    }

    public function testEntriesWithoutAKeyOrEqualsAreIgnoredAndReported(): void
    {
        $this->assertSame([], $this->parser->parse(['novalue', '=orphan']));
        $this->assertSame(['novalue', '=orphan'], $this->parser->malformed(['novalue', '=orphan']));
        $this->assertSame([], $this->parser->malformed(['a=1']));
    }

    public function testKeysAreTrimmed(): void
    {
        $this->assertSame(['a' => 1], $this->parser->parse(' a =1'));
    }

    // A skipped entry must not end the parse

    // Both guards below are `continue`, and Infection's Continue_ mutator turns each
    // into `break`. Every existing test above passes a uniformly well-formed list, so
    // neither guard was ever reached with a later entry still to come.

    /** Kills `56:Continue_`. A non-string entry stops the whole parse under `break`. */
    public function testANonStringEntryIsSkippedWithoutDroppingTheEntriesAfterIt(): void
    {
        $this->assertSame(['a' => 1, 'b' => 2], $this->parser->parse(['a=1', 123, 'b=2']));
    }

    /** Kills `56:Continue_`. An entry carrying no `=` at all stops the parse under `break`. */
    public function testAnEntryWithoutAnEqualsIsSkippedWithoutDroppingTheEntriesAfterIt(): void
    {
        $this->assertSame(['a' => 1, 'b' => 2], $this->parser->parse(['a=1', 'no-equals-here', 'b=2']));
    }

    /** Kills `61:Continue_`. An entry with an empty key stops the parse under `break`. */
    public function testAnEmptyKeyIsSkippedWithoutDroppingTheEntriesAfterIt(): void
    {
        $this->assertSame(['a' => 1, 'b' => 2], $this->parser->parse(['a=1', '=orphan', 'b=2']));
    }

    /**
 * The value is trimmed, not just the key. Kills `64:UnwrapTrim`: a JSON value
 * tolerates surrounding whitespace and a comma list is trimmed per part, so only a
 * plain string value shows the difference.
 */
    public function testValuesAreTrimmed(): void
    {
        $this->assertSame(['greeting' => 'hello'], $this->parser->parse('greeting= hello '));
    }

    // malformed(): the same getopt shapes, reported rather than parsed

    /**
 * `malformed()` accepts getopt's single-string shape too. Kills
 * `82:ArrayItemRemoval`, which reduces the non-array branch to an empty list and so
 * reports nothing at all for one bad occurrence.
 */
    public function testMalformedAcceptsASingleStringOccurrence(): void
    {
        $this->assertSame(['no-equals'], $this->parser->malformed('no-equals'));
    }

    /**
 * A non-string occurrence is reported by type. Kills `83:LogicalOr`: with `&&` the
 * short-circuit is gone and `str_contains()` is handed an int, which is a TypeError
 * under `strict_types`.
 */
    public function testMalformedReportsANonStringOccurrenceByType(): void
    {
        $this->assertSame(['integer'], $this->parser->malformed([123]));
    }

    /**
 * A key that is only whitespace is malformed. The emptiness is judged after
 * trimming, on the slice before the first `=`. Kills three mutants on that one
 * expression: `83:UnwrapTrim` (no trim, so `' '` is not empty),
 * `83:IncrementInteger` and `83:DecrementInteger` (both move the slice off the key
 * and onto characters that are not blank).
 */
    public function testMalformedReportsAWhitespaceOnlyKey(): void
    {
        $this->assertSame([' =x'], $this->parser->malformed([' =x']));
    }

    /**
 * A comma list drops empty parts and comes back as a clean list. Kills
 * `103:UnwrapArrayFilter` (the empty part survives) and `103:UnwrapArrayValues`
 * (the filter's gap in the keys survives), which `assertSame` separates.
 */
    public function testACommaListDropsEmptyPartsAndReindexes(): void
    {
        $this->assertSame(['tags' => ['a', 'b']], $this->parser->parse('tags=a,,b', ['tags' => OptionValueShape::List]));
    }
}
