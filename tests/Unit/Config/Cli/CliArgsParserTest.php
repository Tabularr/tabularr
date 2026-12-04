<?php

declare(strict_types=1);

namespace Tests\Unit\Config\Cli;

use App\Config\Cli\CliArgsParser;
use App\Config\Cli\OptionSpecRegistry;
use App\Config\Model\MountMap;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PHPUnit\Runner\CodeCoverage;
use SebastianBergmann\CodeCoverage\Data\RawCodeCoverageData;
use Symfony\Component\Process\Process;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class CliArgsParserTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private CliArgsParser $parser;

    protected function setUp(): void
    {
        $this->parser = new CliArgsParser(new OptionSpecRegistry());
    }

    /**
 * @param string[] $argv
 * @return array<string, mixed>
 */
    private function parse(array $argv): array
    {
        return $this->parser->parse($argv, 'run');
    }

    /**
     * Rejected arguments have distinct diagnostics and a failure exit status.
     * @return iterable<string, array{list<string>, string}>
     */
    public static function rejectedArguments(): iterable
    {
        yield 'unknown flag' => [['--unknown-wo68'], "Unknown option: --unknown-wo68\nRun 'probe.php --help' for usage.\n"];
        yield 'repeated scalar' => [['--batch-mode=one', '--batch-mode', 'two'], "Option --batch-mode cannot be repeated.\n"];
        yield 'repeated false flag' => [['--debug=false', '--debug'], "Option --debug cannot be repeated.\n"];
        yield 'negative integer' => [['--mediainfo-workers=-1'], "Invalid value for --mediainfo-workers: must be non-negative integer\n"];
        yield 'nonnumeric integer' => [['--mediainfo-workers=abc'], "Invalid value for --mediainfo-workers: must be non-negative integer\n"];
        yield 'invalid boolean' => [['--debug=perhaps'], "Invalid value for --debug: expects true/false/yes/no/1/0 or no value (flag)\n"];
        yield 'empty path' => [['--dir='], "Invalid value for --dir: invalid path\n"];
    }

    /**
     * Invalid arguments fail in a child process without ending the test runner.
     * @param list<string> $arguments
     */
    #[DataProvider('rejectedArguments')]
    public function testRejectedArgumentsExitWithADiagnostic(array $arguments, string $diagnostic): void
    {
        self::assertSame([1, '', $diagnostic], $this->runParser($arguments));
    }

    /** Unsafe paths print the path refusal and the option diagnostic. */
    public function testUnsafePathExitsWithBothDiagnostics(): void
    {
        self::assertSame([
            1,
            'Invalid characters in path. Aborting...',
            "Invalid value for --dir: invalid path\n",
        ], $this->runParser(['--dir=missing;unsafe']));
    }

    /** Help lists visible registry options and exits before validating another flag. */
    public function testHelpExitsSuccessfullyBeforeAnUnknownOption(): void
    {
        [$status, $output, $error] = $this->runParser(['--unknown-wo68', '-h']);
        $lines = ['Usage: probe.php [options]', '', 'To start probe.php on this copy of Tabularr:', '  php bin/probe.php', '', 'Options:'];
        $rows = [];
        foreach ((new OptionSpecRegistry())->all() as $spec) {
            if ($spec->helpText !== '') {
                $rows[] = ['--' . $spec->cliKey . ' ' . $spec->helpArg, $spec->helpText];
            }
        }
        $rows[] = ['--help, -h', 'Show this help message'];
        $width = max(array_map(static fn(array $row): int => strlen($row[0]), $rows));
        foreach ($rows as [$flag, $description]) {
            $lines[] = '  ' . str_pad($flag, $width) . '   ' . $description;
        }
        $lines = array_merge($lines, ['', 'Example for --filters:', "  --filters 'mediainfo:Video[1].Format=HEVC'", "  --filters 'mediainfo:AudioCount>1'", '', '']);
        self::assertSame([0, implode("\n", $lines), ''], [$status, $output, $error]);
    }

    /** Flags and both value syntaxes preserve quoted strings and repeated value order. */
    public function testMixedSyntaxPreservesQuotedValuesAndRepeatOrder(): void
    {
        self::assertSame([
            'debug' => true,
            'batch-mode' => 'a=b c',
            'filters' => ['first', 'second value', 'third'],
        ], $this->parse(['run.php', '--debug', '--batch-mode="a=b c"', '--filters=first', '--filters', "'second value'", '--filters=third']));
    }

    /** String normalization removes control characters and retains printable markup. */
    public function testStringsLoseControlCharactersButKeepMarkup(): void
    {
        self::assertSame(['batch-mode' => '<name>&value'], $this->parse(['run.php', "--batch-mode=<na\x00me>&va\x7Flue"]));
    }

    /** The injected topology maps a client path onto its server directory. */
    public function testPathsUseTheInjectedMountMap(): void
    {
        $directory = $this->createTemporaryDirectory('cli-map');
        $parser = new CliArgsParser(new OptionSpecRegistry(), new MountMap(['z:' => $directory]));
        self::assertSame(['dir' => [$directory]], $parser->parse(['probe.php', '--dir=z:'], 'probe'));
    }

    /**
     * Child coverage includes exit paths in the same report as ordinary parsing.
     * @param list<string> $arguments
     * @return array{int|null, string, string}
     */
    private function runParser(array $arguments): array
    {
        $coveragePath = $this->createTemporaryFile('cli-exit', 'coverage.dat');
        $code = 'require ' . var_export(dirname(__DIR__, 4) . '/vendor/autoload.php', true) . ';';
        if (CodeCoverage::instance()->isActive()) {
            $code .= 'xdebug_start_code_coverage(XDEBUG_CC_UNUSED | XDEBUG_CC_DEAD_CODE);'
                . 'register_shutdown_function(static function (): void {'
                . '$raw = \\SebastianBergmann\\CodeCoverage\\Data\\RawCodeCoverageData::fromLineCoverage(xdebug_get_code_coverage());'
                . 'file_put_contents(' . var_export($coveragePath, true) . ', serialize($raw)); });';
        }
        $code .= '$parser = new \\App\\Config\\Cli\\CliArgsParser(new \\App\\Config\\Cli\\OptionSpecRegistry());'
            . '$parser->parse(' . var_export(array_merge(['probe.php'], $arguments), true) . ', "probe");';
        $process = new Process([PHP_BINARY, '-r', $code]);
        $process->run();
        if (CodeCoverage::instance()->isActive()) {
            $raw = unserialize((string) file_get_contents($coveragePath), ['allowed_classes' => [RawCodeCoverageData::class]]);
            assert($raw instanceof RawCodeCoverageData);
            CodeCoverage::instance()->codeCoverage()->append($raw);
        }
        return [$process->getExitCode(), $process->getOutput(), $process->getErrorOutput()];
    }

    public function testBooleanFlagWithoutValueIsTrue(): void
    {
        $this->assertSame(['dry-run' => true], $this->parse(['run.php', '--dry-run']));
    }

    public function testExplicitBooleanValues(): void
    {
        $this->assertSame(['debug' => true], $this->parse(['run.php', '--debug', 'true']));
        $this->assertSame(['debug' => false], $this->parse(['run.php', '--debug', 'false']));
        $this->assertSame(['debug' => true], $this->parse(['run.php', '--debug', 'yes']));
        $this->assertSame(['debug' => false], $this->parse(['run.php', '--debug', 'off']));
    }

    public function testIntegerOption(): void
    {
        $this->assertSame(['mediainfo-workers' => 6], $this->parse(['run.php', '--mediainfo-workers', '6']));
    }

    /**
 * `--diff` was the only float-typed flag and is now RebuildTrackSizeMetadata's
 * `size_diff_ratio` task option, so no spec is float-typed and `OptionSpec` no
 * longer has the type. Fractional values reach the CLI through `--option
 * size_diff_ratio=0.025`, which {@see \App\Config\Cli\TaskOptionArgParser} decodes
 * as JSON. Covered by TaskOptionArgParserTest, not here.
 */
    public function testStringOption(): void
    {
        $this->assertSame(['file-source' => 'disk'], $this->parse(['run.php', '--file-source', 'disk']));
    }

    public function testEqualsSyntax(): void
    {
        $this->assertSame(['batch-mode' => 'season'], $this->parse(['run.php', '--batch-mode=season']));
    }

    public function testSurroundingQuotesAreStripped(): void
    {
        $this->assertSame(['batch-mode' => 'season'], $this->parse(['run.php', '--batch-mode', "'season'"]));
    }

    public function testRepeatableOptionAccumulates(): void
    {
        $this->assertSame(['filters' => ['a', 'b']], $this->parse(['run.php', '--filters', 'a', '--filters', 'b']));
    }

    public function testRepeatableOptionSplitsOnNewlinesAndSkipsCommentsAndBlanks(): void
    {
        $result = $this->parse(['run.php', '--filters', "a\nb\n\n#comment\n c "]);
        $this->assertSame(['filters' => ['a', 'b', 'c']], $result);
    }

    public function testPositionalArgumentsAreSkipped(): void
    {
        $this->assertSame(['debug' => true], $this->parse(['run.php', 'some-positional', '--debug']));
    }

    public function testPathRepeatableAcceptsExistingDirectory(): void
    {
        $dir = sys_get_temp_dir();
        $result = $this->parse(['run.php', '--dir', $dir]);
        $this->assertArrayHasKey('dir', $result);
        $this->assertSame([$dir], $result['dir']);
    }

    public function testEmptyArgvYieldsEmptyOptions(): void
    {
        $this->assertSame([], $this->parse(['run.php']));
    }

    // The `=` form: splitting, and the quote stripping around it

    // Every assertion below was written against a named surviving mutant.
    // The `=` form's quote stripping (lines 85-87) had no test at all. The one that
    // existed used the space form. So nine mutants sat on four lines of it.

    /** Kills `81:IncrementInteger`. `explode('=', $arg, 3)` truncates the value at the second `=`. */
    public function testEqualsSyntaxKeepsEverythingAfterTheFirstEquals(): void
    {
        $this->assertSame(['batch-mode' => 'a=b'], $this->parse(['run.php', '--batch-mode=a=b']));
    }

    /**
 * Kills `85:GreaterThanOrEqualToNegotiation`, `86:IncrementInteger` (`$value[1]`),
 * `87:Identical` (`$q !== "'"`), `87:LogicalOrNegation`, `87:UnwrapSubstr`,
 * `87:DecrementInteger` and `87:IncrementInteger`. Each leaves the quotes on.
 */
    public function testEqualsSyntaxStripsSingleQuotes(): void
    {
        $this->assertSame(['batch-mode' => 'season'], $this->parse(['run.php', "--batch-mode='season'"]));
    }

    /**
 * Kills `87:Identical` (`$q !== '"'`) and `104:Identical`. The single-quote arm
 * short-circuits that one, so only a double-quoted value reaches it.
 */
    public function testBothQuoteStylesAreStripped(): void
    {
        $this->assertSame(['batch-mode' => 'season'], $this->parse(['run.php', '--batch-mode="season"']));
        $this->assertSame(['batch-mode' => 'season'], $this->parse(['run.php', '--batch-mode', '"season"']));
    }

    /**
 * A value that is *only* the two quote characters is still a quoted empty string.
 * Kills `85:GreaterThanOrEqualTo` and `102:GreaterThanOrEqualTo` (`strlen > 2`),
 * which is the exact-length edge of the guard.
 */
    public function testAQuotedEmptyStringIsStrippedToEmpty(): void
    {
        $this->assertSame(['batch-mode' => ''], $this->parse(['run.php', "--batch-mode=''"]));
        $this->assertSame(['batch-mode' => ''], $this->parse(['run.php', '--batch-mode', "''"]));
    }

    /**
 * Stripping keys on the first character being a *quote*, not merely on the first and
 * last characters matching. Kills `87:LogicalOrAllSubExprNegation` and
 * `104:LogicalOrAllSubExprNegation`, which turn the quote test into a tautology and
 * then eat the outer characters of any value that begins and ends with the same one.
 */
    public function testAnUnquotedValueWhoseEndsMatchIsLeftAlone(): void
    {
        $this->assertSame(['batch-mode' => 'ss'], $this->parse(['run.php', '--batch-mode=ss']));
        $this->assertSame(['batch-mode' => 'ss'], $this->parse(['run.php', '--batch-mode', 'ss']));
    }

    /**
 * Both ends must carry the quote. Kills `87:LogicalAnd` and `104:LogicalAnd`, which
 * demote the closing-quote check to an alternative and so strip the first and last
 * character off a value that merely *starts* with a quote.
 */
    public function testAnUnbalancedLeadingQuoteIsNotStripped(): void
    {
        $this->assertSame(['batch-mode' => "'season"], $this->parse(['run.php', "--batch-mode='season"]));
        $this->assertSame(['batch-mode' => "'season"], $this->parse(['run.php', '--batch-mode', "'season"]));
    }

    // Where the value comes from

    /**
 * The lookahead reads the *next* argument, not the previous one. Kills `98:Plus`
 * (`$argv[$i - 1]`): with it, `--filters` swallows the `--debug` behind it because
 * the decision is made from the value that preceded it.
 */
    public function testAnOptionFollowedByAnotherOptionIsAFlagNotAValue(): void
    {
        $this->assertSame(
            ['batch-mode' => 'season', 'filters' => [true], 'debug' => true],
            $this->parse(['run.php', '--batch-mode', 'season', '--filters', '--debug']),
        );
    }

    /**
 * Two options must both survive the parse. Kills `157:ArrayOneItem`, which returns
 * only the first entry. Invisible to every other test here, because each of them
 * asserts a single-key array.
 */
    public function testTwoOptionsBothLandInTheResult(): void
    {
        $this->assertSame(['debug' => true, 'dry-run' => true], $this->parse(['run.php', '--debug', '--dry-run']));
    }

    // Repeatable values: the newline split, and what must not enter it

    /**
 * A repeatable option with no value is the boolean `true`, and stays `true`.
 * Kills `132:LogicalAnd` (the `is_string($value) || $value !== ''` form, which
 * hands a bool to `str_contains()`) and `166:ReturnRemoval` in `normalizeValue()`,
 * which lets the flag fall through to the string branch and become `'1'`.
 */
    public function testABareRepeatableFlagStaysBooleanTrue(): void
    {
        $this->assertSame(['filters' => [true]], $this->parse(['run.php', '--filters']));
    }

    /**
 * The `#` comment rule belongs to the newline-split branch only: a single value that
 * merely looks like a comment is still a value. Kills the three mutants at line 132
 * that route an ordinary one-line value into the split branch.
 * `LogicalAnd` (`&&` to `||`), `LogicalOrAllSubExprNegation` and
 * `LogicalOrSingleSubExprNegation`. Where it is then discarded as a comment.
 */
    public function testASingleValueBeginningWithHashIsNotTreatedAsAComment(): void
    {
        $this->assertSame(['filters' => ['#comment']], $this->parse(['run.php', '--filters', '#comment']));
    }

    /**
 * Bare-CR line endings split too. Kills `134:UnwrapStrReplace`: without the
 * normalization `explode("\n", …)` sees one line, and the control-char strip in
 * `normalizeValue()` then silently welds the two entries into `ab`.
 */
    public function testCarriageReturnOnlyLineEndingsSplitIntoSeparateValues(): void
    {
        $this->assertSame(['filters' => ['a', 'b']], $this->parse(['run.php', '--filters', "a\rb"]));
    }

    // normalizeValue(): the casts that decide a refusal

    // `invalidOption()` is `never`. It writes to STDERR and exits. So these assert the
    // values the parser must ACCEPT; a mutant that widens the refusal takes the PHPUnit
    // process down with it, which is how it is killed. The mutants that only widen what
    // is accepted are unkillable from here.

    /** Kills `192:UnwrapStrToLower`. Without the fold, `TRUE` is not a recognized boolean and the parser exits. */
    public function testBooleanValuesAreCaseInsensitive(): void
    {
        $this->assertSame(['debug' => true], $this->parse(['run.php', '--debug', 'TRUE']));
        $this->assertSame(['debug' => false], $this->parse(['run.php', '--debug', 'Off']));
    }

    /** Zero is a valid non-negative integer. Kills `185:LessThan` (`<= 0`), which refuses it. */
    public function testZeroIsAcceptedForAnIntegerOption(): void
    {
        $this->assertSame(['file-time-limit-seconds' => 0], $this->parse(['run.php', '--file-time-limit-seconds=0']));
    }

    /**
 * The bound is checked on the *integer cast*, not on the raw string: `-0.5` casts to
 * `0` and is accepted. Kills `185:CastInt`, which compares the numeric string itself
 * and refuses it.
 */
    public function testTheNonNegativeBoundIsCheckedOnTheIntegerCast(): void
    {
        $this->assertSame(['file-time-limit-seconds' => 0], $this->parse(['run.php', '--file-time-limit-seconds=-0.5']));
    }

    // sanitizePath(): an existing path is taken verbatim

    /**
 * A path that already exists is returned as given. Not canonicalized. Kills
 * `218:ReturnRemoval` and `217:LogicalOrAllSubExprNegation`/`217:LogicalOrNegation`,
 * all of which drop a directory through to the `realpath()` tail and rewrite it.
 *
 * The expectation is built from the input rather than hardcoded, so this asserts the
 * *absence of rewriting* on any platform instead of freezing the development host's separators.
 */
    public function testAnExistingDirectoryIsNotCanonicalized(): void
    {
        $nonCanonical = sys_get_temp_dir() . '/.';
        $this->assertTrue(is_dir($nonCanonical), 'fixture precondition: the temp directory exists');

        $this->assertSame(['dir' => [$nonCanonical]], $this->parse(['run.php', '--dir', $nonCanonical]));
    }

    /**
 * The same for an existing *file*, which is what separates `file_exists()` from
 * `is_dir()`. Kills `217:LogicalOr` (`&&`) and `217:LogicalOrSingleSubExprNegation`
 * (`!file_exists(…) || is_dir(…)`): both send a plain file to `realpath()`.
 */
    public function testAnExistingFileIsNotCanonicalized(): void
    {
        $name = 'cli-args-parser-' . uniqid('', true) . '.txt';
        $canonical = sys_get_temp_dir() . '/' . $name;
        file_put_contents($canonical, 'x');

        try {
            $nonCanonical = sys_get_temp_dir() . '/./' . $name;
            $this->assertFileExists($nonCanonical);

            $this->assertSame(['file' => [$nonCanonical]], $this->parse(['run.php', '--file', $nonCanonical]));
        } finally {
            @unlink($canonical);
        }
    }

    /**
     * A path that names nothing is taken as given, with no question to the disk, which a silent
     * hard mount would hold with no limit.
     */
    public function testAMissingPathIsTakenAsGiven(): void
    {
        $missing = sys_get_temp_dir() . '/no-such-' . uniqid('', true) . '/./Film (2020)';

        $this->assertSame(['dir' => [$missing]], $this->parse(['run.php', '--dir', $missing]));
    }

    /** A folder whose name holds a character a shell acts on is accepted while it exists. */
    public function testAnExistingPathWithAShellCharacterIsAccepted(): void
    {
        $folder = $this->createTemporaryDirectory('cli-args-parser') . '/Film; Part 2';
        mkdir($folder);

        $this->assertSame(['dir' => [$folder]], $this->parse(['run.php', '--dir', $folder]));
    }

    /** An excluded path that is dropped runs a task on files it was told to leave. */
    public function testAPathThatIsNotUtf8IsKept(): void
    {
        $args = $this->parse(['run.php', '--dir', "/media/Am\xE9lie", '--file', "/media/Film \xE9.mkv", '--exclude-paths', "Am\xE9lie\x07"]);

        self::assertSame(["/media/Am\xE9lie"], $args['dir']);
        self::assertSame(["/media/Film \xE9.mkv"], $args['file']);
        self::assertSame(["Am\xE9lie"], $args['exclude-paths']);
    }
}
