<?php

declare(strict_types=1);

namespace Tests\Unit\Tools;

use FilesystemIterator;
use MutantComparison;
use MutantRecord;
use MutantSnapshot;
use MutateParseException;
use MutateResolve;
use MutateSummary;
use MutateUsageException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Tests\Support\Temp\CreatesTemporaryDirectories;

require_once __DIR__ . '/../../../tools/mutate-resolve.php';

/**
 * The gate on the mutation tool. `tools/mutate-resolve.php` decides what
 * `tools/mutate.php` points Infection at, and what it says about the result.
 *
 * Every `summary-*.log` under `fixtures/mutate/` is real output from this repository's
 * own runs on 2026-09-02. `summary-clean.log` is `src/Core/Utils/ByteFormatter.php`,
 * `summary-escapes.log` is `src/Web/Controllers/TrackPresetController.php`,
 * `summary-timeouts.log` is `src/Core/Utils/JsonArrayStream.php` (whose refill-then-rescan
 * loops spin when a `return` is removed), and `summary-all-uncovered.log` is ByteFormatter
 * mutated while `CastTest` ran. The two damaged ones are that same output damaged the
 * way the incident damaged it: a run killed before it finished writing, and two runs
 * appended to one file. `summary-unknown-counter.log` is hand-written, because a counter
 * this tool has never seen is by definition not in any output yet.
 *
 * Half of this file asserts that the parser throws or that the tool refuses. Infection
 * exits 0 for a run that generated no mutants and for a run in which nothing was
 * covered. It even prints "[OK] No source code from the diff was executed by the test
 * framework" in a green box. A mutation tool that believes an exit code then reports a
 * pass for having proved nothing.
 */
final class MutateResolveTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** @var list<string> */
    private array $scratch = [];

    protected function tearDown(): void
    {
        foreach ($this->scratch as $directory) {
            self::removeTree($directory);
        }

        $this->scratch = [];

        parent::tearDown();
    }

    /**
     * The fixture floor. If the directory moves or empties, every "the parser reads this
     * correctly" test below silently starts reading nothing, so assert the corpus first.
     */
    public function testTheFixtureCorpusIsPresent(): void
    {
        $files = glob(__DIR__ . '/fixtures/mutate/*.log') ?: [];

        self::assertGreaterThanOrEqual(
            8,
            count($files),
            'the mutate fixture corpus has collapsed — the tests below would be reading nothing',
        );

        foreach ($files as $file) {
            self::assertNotSame('', trim((string) file_get_contents($file)), $file . ' is empty');
        }
    }

    // the command line

    /**
     *  The bug this whole file starts from. `docs/CODING_STANDARDS.md` told people to
     * pass `-j N`; `mutate_main()` treated every non-dash argument as a source file, so the
     * `8` became a second source and Infection died on "--threads requires a value". The
     * `8` must land on the option, and the real path must survive alongside it.
     */
    public function testTheSpaceFormOfTheThreadFlagIsAValueAndNotASourcePath(): void
    {
        $invocation = MutateResolve::parseArguments(['src/Core/Utils/ByteFormatter.php', '-j', '8']);

        self::assertSame(8, $invocation->threads);
        self::assertSame(['src/Core/Utils/ByteFormatter.php'], $invocation->paths);
        self::assertSame([], $invocation->passthrough);
    }

    /**
     * @return iterable<string,array{list<string>,int}>
     */
    public static function threadFormProvider(): iterable
    {
        yield '-j N'         => [['-j', '8'], 8];
        yield '-jN'          => [['-j8'], 8];
        yield '--threads N'  => [['--threads', '8'], 8];
        yield '--threads=N'  => [['--threads=8'], 8];
        yield 'two digits'   => [['-j', '30'], 30];
    }

    /**
     * @param list<string> $argv
     */
    #[DataProvider('threadFormProvider')]
    public function testEveryDocumentedThreadFormIsAccepted(array $argv, int $expected): void
    {
        self::assertSame($expected, MutateResolve::parseArguments($argv)->threads);
    }

    /**
     * @return iterable<string,array{list<string>}>
     */
    public static function rejectedThreadProvider(): iterable
    {
        yield 'no value at all'   => [['-j']];
        yield 'value is an option' => [['-j', '--show-mutations']];
        yield 'max'               => [['-j', 'max']];
        yield 'zero'              => [['--threads=0']];
        yield 'negative'          => [['--threads', '-2']];
        yield 'not a number'      => [['-jeight']];
        // A value that CASTS to a usable int but is not one. Without the digits-only
        // guard these run silently at 8 threads; `(int)` is happy to read a prefix.
        yield 'a number with a tail' => [['-j', '8abc']];
        yield 'a decimal'            => [['--threads=8.5']];
        yield 'a signed number'      => [['-j', '+8']];
    }

    /**
     *  `max` is refused rather than forwarded: in Infection 0.35.3 it resolves to ONE
     * thread on the development host while the core counter reports 32, and a starved run scores
     * timeouts as kills. Zero is refused for the same reason.
     *
     * @param list<string> $argv
     */
    #[DataProvider('rejectedThreadProvider')]
    public function testAThreadCountThatWouldStarveTheRunIsRefused(array $argv): void
    {
        $this->expectException(MutateUsageException::class);

        MutateResolve::parseArguments($argv);
    }

    public function testTheBaseRefIsReadFromTheAttachedForm(): void
    {
        self::assertSame('HEAD~3', MutateResolve::parseArguments(['--base=HEAD~3'])->base);
        self::assertSame('develop', MutateResolve::parseArguments([])->base);
    }

    /**
     * @return iterable<string,array{string}>
     */
    public static function attachedValueOnlyProvider(): iterable
    {
        yield '--base'  => ['--base'];
        yield '--tests' => ['--tests'];
    }

    /**
     *  The space form is refused, unlike `-j`. `--base master` is indistinguishable from
     * "a flag, plus a source path", so it used to mutate a file called `master`, find
     * nothing, and report that the branch changed no code.
     */
    #[DataProvider('attachedValueOnlyProvider')]
    public function testTheSpaceFormOfBaseAndTestsIsRefusedRatherThanReadAsAPath(string $option): void
    {
        $this->expectException(MutateUsageException::class);
        $this->expectExceptionMessageMatches('/needs its value attached with `=`/');

        MutateResolve::parseArguments([$option, 'master']);
    }

    public function testAnEmptyOptionValueIsRefused(): void
    {
        $this->expectException(MutateUsageException::class);

        MutateResolve::parseArguments(['--base=']);
    }

    public function testTestPathsAreRepeatableAndNormalized(): void
    {
        $invocation = MutateResolve::parseArguments([
            'src/Core/Utils/Json.php',
            '--tests=tests/Unit/Core/Utils/JsonTest.php',
            '--tests=tests\\Unit\\Core\\Utils\\JsonArrayStreamTest.php',
        ]);

        self::assertSame([
            'tests/Unit/Core/Utils/JsonTest.php',
            'tests/Unit/Core/Utils/JsonArrayStreamTest.php',
        ], $invocation->extraTests);
        self::assertSame(['src/Core/Utils/Json.php'], $invocation->paths);
    }

    public function testUnknownOptionsGoToInfectionUntouched(): void
    {
        $invocation = MutateResolve::parseArguments(['--show-mutations', '--noop', 'src/X.php']);

        self::assertSame(['--show-mutations', '--noop'], $invocation->passthrough);
        self::assertSame(['src/X.php'], $invocation->paths);
        self::assertNull($invocation->threads);
    }

    public function testATrailingSlashOnADirectoryTargetIsStripped(): void
    {
        self::assertSame(['src/Core/Utils'], MutateResolve::parseArguments(['src/Core/Utils/'])->paths);
        self::assertSame(['src/Core/Utils'], MutateResolve::parseArguments(['src\\Core\\Utils'])->paths);
    }

    // the PHPUnit options handed onward

    /**
     *  One option, never two. Infection keeps the LAST `--test-framework-options` it is
     * given, so a user-supplied one used to displace ours and take the mirrored test list
     * with it. Running the entire 12k-test suite under Xdebug to mutate one file.
     */
    public function testAUserSuppliedTestFrameworkOptionIsMergedRatherThanAppendedTwice(): void
    {
        $options = MutateResolve::testFrameworkOptions(
            ['tests/Unit/Core/Utils/ByteFormatterTest.php'],
            '--stop-on-failure',
        );

        self::assertSame(
            '--order-by=default --stop-on-failure tests/Unit/Core/Utils/ByteFormatterTest.php',
            $options,
        );
        self::assertSame(1, substr_count($options, '--order-by=default'));
    }

    public function testTheOrderFlagAndTheTestPathsSurviveWithNoUserOptions(): void
    {
        self::assertSame(
            '--order-by=default tests/Unit/A/OneTest.php tests/Unit/A/TwoTest.php',
            MutateResolve::testFrameworkOptions(['tests/Unit/A/OneTest.php', 'tests/Unit/A/TwoTest.php'], null),
        );
        self::assertSame(
            '--order-by=default tests/Unit/A/OneTest.php',
            MutateResolve::testFrameworkOptions(['tests/Unit/A/OneTest.php'], '   '),
        );
    }

    public function testBothFormsOfTheUserOptionAreRead(): void
    {
        self::assertSame(
            '--stop-on-failure',
            MutateResolve::parseArguments(['--test-framework-options=--stop-on-failure'])->testFrameworkOptions,
        );
        self::assertSame(
            '--stop-on-failure',
            MutateResolve::parseArguments(['--test-framework-options', '--stop-on-failure'])->testFrameworkOptions,
        );
    }

    // test <-> source mapping

    public function testAMirroredTestMapsBackToItsSubject(): void
    {
        $root = $this->tree([
            'src/Core/Utils/ByteFormatter.php',
            'tests/Unit/Core/Utils/ByteFormatterTest.php',
        ]);

        self::assertSame(
            'src/Core/Utils/ByteFormatter.php',
            MutateResolve::testToSource($root, 'tests/Unit/Core/Utils/ByteFormatterTest.php'),
        );
    }

    /**
     * The suite holds focused files (`CommandRunnerMissingToolTest`) whose name is not a
     * clean `<Class>Test`, so the fallback takes the longest class basename the test name
     * starts with. `CommandRunner`, not `Command`.
     */
    public function testAFocusedTestFallsBackToTheLongestMatchingClass(): void
    {
        $root = $this->tree([
            'src/Core/Process/Command.php',
            'src/Core/Process/CommandRunner.php',
            'tests/Unit/Core/Process/CommandRunnerMissingToolTest.php',
        ]);

        self::assertSame(
            'src/Core/Process/CommandRunner.php',
            MutateResolve::testToSource($root, 'tests/Unit/Core/Process/CommandRunnerMissingToolTest.php'),
        );
    }

    /**
     *  254 of the 1,230 test files in this tree map to nothing. `tests/Unit/Web/Views`
     * (54), `tests/Unit/PHPStan` (47), `tests/Unit/Deployment` (22) and more. They must
     * report as unmapped, not as "no code changed": those two sentences send the reader
     * to opposite places.
     */
    public function testATestWithNoMirroredDirectoryMapsToNothing(): void
    {
        $root = $this->tree([
            'src/Core/Utils/ByteFormatter.php',
            'tests/Unit/PHPStan/Rules/ResultMustBeHandledRuleTest.php',
        ]);

        self::assertNull(
            MutateResolve::testToSource($root, 'tests/Unit/PHPStan/Rules/ResultMustBeHandledRuleTest.php'),
        );
    }

    public function testAFileOutsideTheTestTreeIsNotATest(): void
    {
        $root = $this->tree(['src/Core/Utils/ByteFormatter.php']);

        self::assertNull(MutateResolve::testToSource($root, 'src/Core/Utils/ByteFormatter.php'));
        self::assertNull(MutateResolve::testToSource($root, 'tests/Support/Fixtures/Helper.php'));
    }

    /**
     *  The sibling sweep, kept as a test because it is a KNOWN behavior rather than a bug
     * that got fixed: the glob is a prefix match, so `Json.php` pulls in
     * `JsonArrayStreamTest.php`, which tests a different class. The tool runs anyway and
     * catches the consequence afterwards, in `MutateResolve::summaryRefusal()`.
     */
    public function testTheMirroredGlobSweepsASiblingsTests(): void
    {
        $root = $this->tree([
            'src/Core/Utils/Json.php',
            'src/Core/Utils/JsonArrayStream.php',
            'tests/Unit/Core/Utils/JsonArrayStreamTest.php',
        ]);

        self::assertSame(
            ['tests/Unit/Core/Utils/JsonArrayStreamTest.php'],
            MutateResolve::mirroredTests($root, ['src/Core/Utils/Json.php']),
        );
    }

    public function testADirectoryTargetSweepsBothSuiteDirectories(): void
    {
        $root = $this->tree([
            'src/Core/Utils/ByteFormatter.php',
            'tests/Unit/Core/Utils/ByteFormatterTest.php',
            'tests/Integration/Core/Utils/ByteFormatterIntegrationTest.php',
        ]);

        self::assertSame(
            ['tests/Integration/Core/Utils', 'tests/Unit/Core/Utils'],
            MutateResolve::mirroredTests($root, ['src/Core/Utils']),
        );
    }

    public function testFocusedSiblingsOfTheSameClassAreAllIncluded(): void
    {
        $root = $this->tree([
            'src/Core/Http/HttpClient.php',
            'tests/Unit/Core/Http/HttpClientTest.php',
            'tests/Unit/Core/Http/HttpClientConcurrentTest.php',
        ]);

        self::assertSame([
            'tests/Unit/Core/Http/HttpClientConcurrentTest.php',
            'tests/Unit/Core/Http/HttpClientTest.php',
        ], MutateResolve::mirroredTests($root, ['src/Core/Http/HttpClient.php']));
    }

    // tools/ maps by name

    /**
     * `tools/` is in Infection's source scope because two of its files are library halves
     * with real tests. It has no namespace and no mirror directory, so the map is the
     * kebab basename read as PascalCase. Both ways.
     */
    public function testAToolsLibraryHalfAndItsTestFindEachOther(): void
    {
        $root = $this->tree([
            'tools/mutate-resolve.php',
            'tools/mutate.php',
            'tests/Unit/Tools/MutateResolveTest.php',
        ]);

        self::assertSame(
            'tools/mutate-resolve.php',
            MutateResolve::testToSource($root, 'tests/Unit/Tools/MutateResolveTest.php'),
        );
        self::assertSame(
            ['tests/Unit/Tools/MutateResolveTest.php'],
            MutateResolve::mirroredTests($root, ['tools/mutate-resolve.php']),
        );
    }

    /**
     *  `uniqueKey()`. The guard, both ways round, and the return that is not a fall-through.
     *
     * Found by the round-8-a compare and then by hand: `1177:LogicalNot` and
     * `1178:ReturnRemoval` both survived the whole suite. Nothing asked what this does with a
     * key that is FREE, which is the case it answers 99% of the time; the suffix path below
     * it was exercised and the plain path was not, so inverting the guard changed only the
     * behavior nothing looked at.
     *
     * What it costs is a lost mutant. This is the function that keeps two mutants of one
     * statement apart in a snapshot. The same duplication trap 21 is about. So a collision
     * here silently drops one of them from the run, and a dropped mutant compares as new
     * coverage rather than as a mutant that was held.
     */
    public function testAFreeKeyIsUsedAsItIsAndATakenOneGetsTheNextSuffix(): void
    {
        $record = new MutantRecord('src/A.php', 10, 'Plus', 'aaa', 'escaped');
        $key = 'src/A.php|10|Plus|aaa';

        self::assertSame($key, MutateResolve::uniqueKey([], $record), 'a free key is returned unchanged');
        self::assertSame($key . '#2', MutateResolve::uniqueKey([$key => $record], $record));
        self::assertSame(
            $key . '#3',
            MutateResolve::uniqueKey([$key => $record, $key . '#2' => $record], $record),
        );
    }

    /**
     *  `583:PregMatchRemoveCaret` and `583:PregMatchRemoveDollar`. The test path is matched
     * whole, at both ends.
     *
     * Both halves fail the same way and it is the expensive way: a path that is not a test
     * file maps to a source file anyway, and the run mutates something nobody wrote a test
     * for while reporting a clean score for it. Unanchored at the start, anything ENDING in a
     * test path counts. A vendored copy, a backup directory; unanchored at the end, anything
     * beginning with one. An editor's `.php.bak`, an `.orig` left by a merge.
     */
    public function testOnlyAPathThatIsWhollyATestFileMapsToASource(): void
    {
        $root = $this->tree(['src/Alpha.php', 'tests/Unit/AlphaTest.php']);

        self::assertSame('src/Alpha.php', MutateResolve::testToSource($root, 'tests/Unit/AlphaTest.php'));
        self::assertNull(
            MutateResolve::testToSource($root, 'vendor/other/tests/Unit/AlphaTest.php'),
            'a vendored copy is not this suite',
        );
        self::assertNull(
            MutateResolve::testToSource($root, 'tests/Unit/AlphaTest.php.bak'),
            'a backup is not a test file',
        );
    }

    /**
     *  `600:UnwrapRtrim`. A class at the root of `src/` maps to `src/X.php`, not `src//X.php`.
     *
     * The directory half is empty for a root-level class, so the join has to trim. A doubled
     * slash still opens on every filesystem this runs on, which is exactly why nothing caught
     * it: the path is only wrong where it is COMPARED. `--capture`'s snapshot keys a mutant
     * by its file, so two runs either side of this would key the same mutant differently and
     * report the whole file as vanished plus revealed.
     */
    public function testARootLevelClassMapsToASinglySlashedPath(): void
    {
        $root = $this->tree(['src/AlphaService.php', 'tests/Unit/AlphaServiceFocusedTest.php']);

        self::assertSame(
            'src/AlphaService.php',
            MutateResolve::testToSource($root, 'tests/Unit/AlphaServiceFocusedTest.php'),
        );
    }

    /**
     *  `609:LogicalOr` and `615:GreaterThan`. The prefix fallback reads `.php` files only,
     * and the LONGEST match wins.
     *
     * The fallback exists for focused test files (`CommandRunnerMissingToolTest` ->
     * `CommandRunner`), and it scans a directory. Turning the guard's `||` into `&&` lets
     * every non-source file in that directory compete, so a README or a `.txt` beside the
     * class answers for it. `AlphaBeta.txt` here becomes a source path that does not exist.
     * Turning the length comparison around picks the SHORTEST prefix instead, which is
     * `Alpha` for a test whose subject is `AlphaBeta`: mutation then runs against a sibling
     * class and reports its score under the changed file's name.
     */
    public function testTheFallbackReadsSourceFilesOnlyAndPrefersTheLongestPrefix(): void
    {
        $root = $this->tree([
            'src/Alpha.php',
            'src/AlphaBeta.php',
            // A non-source file whose stripped name IS a longer prefix. The only shape that
            // shows the guard doing anything.
            'src/AlphaBetaFoc.txt',
            // Two source files that are NOT prefixes: one shorter than the answer and one
            // longer, so neither `&&` in the three-part condition can be widened to `||`
            // without the wrong file winning.
            'src/Zeta.php',
            'src/ZetaOmegaLongEnoughToWin.php',
            'tests/Unit/AlphaBetaFocusedTest.php',
        ]);

        self::assertSame(
            'src/AlphaBeta.php',
            MutateResolve::testToSource($root, 'tests/Unit/AlphaBetaFocusedTest.php'),
        );
    }

    /**
     *  `692` and `701` `PregMatchRemoveCaret` / `PregMatchRemoveDollar`. The mirror runs
     * from a source path matched whole, in both the `tools/` and the `src/` branch.
     *
     * The two branches map in opposite ways. `tools/` is exact, `src/` globs a prefix. So a
     * path that reaches the wrong one does not fail, it answers. A vendored `src/…` path
     * unanchored at the front, or an `src/Alpha.php.orig` unanchored at the back, both come
     * back with the real class's tests attached to a file that is not it.
     */
    public function testOnlyAPathThatIsWhollyASourceFileGetsMirroredTests(): void
    {
        $root = $this->tree([
            'src/Alpha.php',
            'tests/Unit/AlphaTest.php',
            'tools/mutate-resolve.php',
            'tests/Unit/Tools/MutateResolveTest.php',
        ]);

        self::assertSame(
            ['tests/Unit/AlphaTest.php'],
            MutateResolve::mirroredTests($root, ['src/Alpha.php']),
            'the ordinary case still maps',
        );
        self::assertSame([], MutateResolve::mirroredTests($root, ['vendor/pkg/src/Alpha.php']));
        self::assertSame([], MutateResolve::mirroredTests($root, ['src/Alpha.php.orig']));
        self::assertSame([], MutateResolve::mirroredTests($root, ['vendor/pkg/tools/mutate-resolve.php']));
        self::assertSame([], MutateResolve::mirroredTests($root, ['tools/mutate-resolve.php.orig']));
    }

    /**
     * `comment-only-diff.php` reads as `CommentOnlyDiff`, which prefixes `CommentOnlyDiffGitTest`,
     * so the src/-style "longest prefix wins" fallback would mutate that entry point. The tools/
     * map is exact for that reason, and an unmatched pair is reported as unmapped, which is what
     * `--tests=` exists to answer.
     */
    public function testAToolsTestWhoseNameDoesNotMatchItsScriptIsUnmappedRatherThanMisdirected(): void
    {
        $root = $this->tree([
            'tools/comment-only-diff.php',
            'tools/comment-diff.php',
            'tests/Unit/Tools/CommentOnlyDiffGitTest.php',
        ]);

        self::assertNull(MutateResolve::testToSource($root, 'tests/Unit/Tools/CommentOnlyDiffGitTest.php'));
        self::assertSame([], MutateResolve::mirroredTests($root, ['tools/comment-diff.php']));
    }

    /**
     * An entry-point script has no test, and must not borrow its library half's.
     */
    public function testAToolsEntryPointDoesNotSweepItsLibraryHalvesTest(): void
    {
        $root = $this->tree([
            'tools/mutate.php',
            'tools/mutate-resolve.php',
            'tests/Unit/Tools/MutateResolveTest.php',
        ]);

        self::assertSame([], MutateResolve::mirroredTests($root, ['tools/mutate.php']));
    }

    public function testAChangedToolsFileIsASourceToMutate(): void
    {
        $root = $this->tree(['tools/mutate-resolve.php']);

        $partition = MutateResolve::partitionChanged($root, ['tools/mutate-resolve.php']);

        self::assertSame(['tools/mutate-resolve.php'], $partition['sources']);
        self::assertSame([], $partition['unmapped']);
    }

    // what changed, and what it means

    /**
     *  `--diff-filter=AMR`, with the R. A file that was renamed AND modified reports as
     * `R`, so an `AM` filter silently dropped exactly the change most in need of
     * re-proving; `--name-only` prints the NEW path, which is the one that exists.
     */
    public function testTheChangedFilesQueryKeepsRenames(): void
    {
        $command = MutateResolve::changedFilesCommand('abc123');

        self::assertContains('--diff-filter=AMR', $command);
        self::assertContains('--name-only', $command);
        self::assertContains('abc123', $command);
        self::assertSame(
            ['diff', '--name-only', '--diff-filter=AMR', 'abc123', '--', 'src', 'tests', 'tools'],
            $command,
        );
    }

    /**
     * A renamed-and-modified source arrives under its new path and is mutated there.
     */
    public function testARenamedSourceIsMutatedUnderItsNewPath(): void
    {
        $root = $this->tree([
            'src/Core/Utils/ByteFormatter.php',
            'tests/Unit/Core/Utils/ByteFormatterTest.php',
        ]);

        $partition = MutateResolve::partitionChanged($root, [
            'src/Core/Utils/ByteFormatter.php',   // the new path git printed for the rename
            'src/Core/Utils/SizeFormatter.php',   // the old path, which no longer exists
        ]);

        self::assertSame(['src/Core/Utils/ByteFormatter.php'], $partition['sources']);
        self::assertSame([], $partition['unmapped']);
    }

    public function testAChangedTestContributesItsSubjectAndAChangedSourceItself(): void
    {
        $root = $this->tree([
            'src/Core/Utils/ByteFormatter.php',
            'src/Core/Utils/Cast.php',
            'tests/Unit/Core/Utils/ByteFormatterTest.php',
        ]);

        $partition = MutateResolve::partitionChanged($root, [
            'tests/Unit/Core/Utils/ByteFormatterTest.php',
            'src/Core/Utils/Cast.php',
            'README.md',
        ]);

        self::assertSame(
            ['src/Core/Utils/ByteFormatter.php', 'src/Core/Utils/Cast.php'],
            $partition['sources'],
        );
        self::assertSame([], $partition['unmapped']);
    }

    public function testAChangedTestThatMapsToNothingIsReportedSeparately(): void
    {
        $root = $this->tree(['src/Core/Utils/ByteFormatter.php']);

        $partition = MutateResolve::partitionChanged($root, [
            'tests/Unit/Web/Views/MediaTableViewTest.php',
            'tests/Unit/Deployment/CaddyfileTest.php',
        ]);

        self::assertSame([], $partition['sources']);
        self::assertSame([
            'tests/Unit/Deployment/CaddyfileTest.php',
            'tests/Unit/Web/Views/MediaTableViewTest.php',
        ], $partition['unmapped']);
    }

    // the summary Infection wrote

    public function testACleanRunIsReadInFull(): void
    {
        $summary = MutateResolve::parseSummary(self::fixture('summary-clean.log'));

        self::assertSame(26, $summary->total);
        self::assertSame(26, $summary->killedByTestFramework);
        self::assertSame(0, $summary->escaped);
        self::assertSame(0, $summary->timedOut);
        self::assertSame(0, $summary->notCovered);
        self::assertSame([], $summary->other);
    }

    public function testARunWithEscapesAndIgnoresKeepsEveryCounter(): void
    {
        $summary = MutateResolve::parseSummary(self::fixture('summary-escapes.log'));

        self::assertSame(126, $summary->total);
        self::assertSame(104, $summary->killedByTestFramework);
        self::assertSame(21, $summary->escaped);
        self::assertSame(1, $summary->ignored);
    }

    public function testACounterThisToolHasNeverSeenIsKeptRatherThanDropped(): void
    {
        $summary = MutateResolve::parseSummary(self::fixture('summary-unknown-counter.log'));

        self::assertSame(['Killed by Mago' => 3], $summary->other);
        self::assertSame(26, $summary->total);
    }

    /**
     * A killed run leaves a half-written summary, and "0 escaped" from it reads as a pass.
     */
    public function testATruncatedSummaryThrowsRatherThanReadingAsZeros(): void
    {
        $this->expectException(MutateParseException::class);
        $this->expectExceptionMessageMatches('/missing the counter/');

        MutateResolve::parseSummary(self::fixture('summary-truncated.log'));
    }

    public function testAnAbsentSummaryThrows(): void
    {
        $this->expectException(MutateParseException::class);

        MutateResolve::parseSummary('');
    }

    public function testTwoRunsWrittenToOneFileThrow(): void
    {
        $this->expectException(MutateParseException::class);
        $this->expectExceptionMessageMatches('/twice/');

        MutateResolve::parseSummary(self::fixture('summary-two-runs.log'));
    }

    public function testTheTimeoutRatioIsTakenFromTheTotal(): void
    {
        $summary = MutateResolve::parseSummary(self::fixture('summary-timeouts.log'));

        self::assertSame(135, $summary->total);
        self::assertSame(14, $summary->timedOut);
        self::assertEqualsWithDelta(14 / 135, $summary->timeoutRatio(), 1.0e-9);
        self::assertSame(0.0, self::summary(total: 0)->timeoutRatio());
    }

    // the verdict, and the refusals

    public function testACompletedRunWithKillsIsNotRefused(): void
    {
        self::assertNull(MutateResolve::summaryRefusal(MutateResolve::parseSummary(self::fixture('summary-clean.log'))));
        self::assertNull(MutateResolve::summaryRefusal(MutateResolve::parseSummary(self::fixture('summary-escapes.log'))));
    }

    /**
     *  Infection exits 0 here and prints "[OK] No source code from the diff was executed
     * by the test framework" in a green box. Measured on this tree: `src/Tasks/Plans/
     * TrackSpec.php`, `src/Core/Diagnostics/PortListener.php` and 12 more resolve only to a
     * sibling's tests and land exactly here.
     */
    public function testARunThatGeneratedNoMutantsIsRefusedAndNamesTheTarget(): void
    {
        $refusal = MutateResolve::summaryRefusal(
            MutateResolve::parseSummary(self::fixture('summary-nothing-generated.log')),
            ['src/Tasks/Plans/TrackSpec.php'],
        );

        self::assertNotNull($refusal);
        self::assertStringContainsString('NOTHING WAS PROVED', $refusal);
        self::assertStringContainsString('NO mutants at all', $refusal);
        self::assertStringContainsString('src/Tasks/Plans/TrackSpec.php', $refusal);
    }

    public function testARunInWhichNothingWasCoveredIsRefusedAndPointsAtTheTestsOption(): void
    {
        $refusal = MutateResolve::summaryRefusal(MutateResolve::parseSummary(self::fixture('summary-all-uncovered.log')));

        self::assertNotNull($refusal);
        self::assertStringContainsString('NOTHING WAS PROVED', $refusal);
        self::assertStringContainsString('All 26 mutants came back NOT COVERED', $refusal);
        self::assertStringContainsString('--tests=', $refusal);
    }

    /**
     *  The timeout line comes FIRST, above any count of kills, because Infection scores a
     * timed-out mutant as killed. The run that established this timed out 1,829 of 2,784
     * and announced 100% MSI.
     */
    public function testTheTimeoutRatioIsReportedBeforeTheScore(): void
    {
        $lines = MutateResolve::summaryLines(MutateResolve::parseSummary(self::fixture('summary-clean.log')));

        self::assertStringContainsString('timed out 0 of 26', $lines[0]);
        self::assertStringContainsString('scored as KILLED', $lines[0]);
        self::assertStringContainsString('0 escaped, 26 killed', implode("\n", $lines));
    }

    public function testATimeoutRatioAboveOnePercentIsShoutedAbout(): void
    {
        $report = implode("\n", MutateResolve::summaryLines(MutateResolve::parseSummary(self::fixture('summary-timeouts.log'))));

        self::assertStringContainsString('10.4% OF MUTANTS TIMED OUT', $report);
        self::assertStringContainsString('the score above is inflated', $report);
    }

    public function testATimeoutRatioAtOrBelowOnePercentIsReportedWithoutTheBanner(): void
    {
        $atTheLine = implode("\n", MutateResolve::summaryLines(self::summary(total: 100, timedOut: 1)));
        $overIt = implode("\n", MutateResolve::summaryLines(self::summary(total: 100, timedOut: 2)));

        self::assertStringNotContainsString('OF MUTANTS TIMED OUT', $atTheLine);
        self::assertStringContainsString('timed out 1 of 100 (1.0%)', $atTheLine);
        self::assertStringContainsString('OF MUTANTS TIMED OUT', $overIt);
    }

    /**
     *  The escaped count comes from `summary.log`, never from counting `escaped.log`.
     * that file holds three sections (Escaped / Timed Out / Skipped) and a grep over the
     * whole of it reads about a third too high. Trap 11 in the audit doc.
     */
    public function testTheEscapedCountIsTheSummarysAndTheLogIsPointedAtItsFirstSection(): void
    {
        $report = implode("\n", MutateResolve::summaryLines(MutateResolve::parseSummary(self::fixture('summary-escapes.log'))));

        self::assertStringContainsString('21 escaped, 104 killed, 1 ignored, 0 not covered (of 126).', $report);
        self::assertStringContainsString('its FIRST section only', $report);
    }

    public function testACleanRunIsNotToldToGoReadTheEscapeLog(): void
    {
        $report = implode("\n", MutateResolve::summaryLines(MutateResolve::parseSummary(self::fixture('summary-clean.log'))));

        self::assertStringNotContainsString('escaped.log', $report);
    }

    // nothing to mutate

    public function testNoChangesAtAllStillSaysItIsNotAPass(): void
    {
        $message = MutateResolve::noSourcesMessage('master', []);

        self::assertStringContainsString('NOTHING WAS MUTATED — this is not a pass.', $message);
        self::assertStringContainsString("No src/*.php file changed against 'master'", $message);
    }

    /**
     *  The message this replaced. A changed test that maps to nothing used to produce "No
     * src/*.php file changed against master", which is true and useless. It sends you to
     * look at git when the answer is to name the subject.
     */
    public function testChangedTestsThatMapToNothingAreListedWithTheFix(): void
    {
        $message = MutateResolve::noSourcesMessage('master', [
            'tests/Unit/Web/Views/MediaTableViewTest.php',
            'tests/Unit/PHPStan/Rules/ResultMustBeHandledRuleTest.php',
        ]);

        self::assertStringContainsString('2 changed test file(s) map to no src file', $message);
        self::assertStringContainsString('tests/Unit/Web/Views/MediaTableViewTest.php', $message);
        self::assertStringContainsString('tests/Unit/PHPStan/Rules/ResultMustBeHandledRuleTest.php', $message);
        self::assertStringContainsString(
            '--tests=tests/Unit/Web/Views/MediaTableViewTest.php',
            $message,
        );
        self::assertStringNotContainsString('No src/*.php file changed', $message);
    }

    // threads

    /**
     * @return iterable<string,array{int,int}>
     */
    public static function coreCountProvider(): iterable
    {
        yield 'a big box leaves two'          => [32, 30];
        yield 'eight leaves two'              => [8, 6];
        yield 'just above the small boundary' => [5, 3];
        yield 'four is the small boundary'    => [4, 3];
        yield 'three leaves one'              => [3, 2];
        yield 'two keeps both'                => [2, 2];
        yield 'one'                           => [1, 1];
        yield 'undetectable'                  => [0, 1];
    }

    /**
     *  Three bands: two cores of headroom above four, ONE at three or four, and NONE at two
     * or fewer. A flat `cores - 2` is not headroom on a small machine, it is most of it.
     * round 7-d measured the same file at 1m 36s on 8 threads against 12m 16s on 1.
     *
     * Every boundary is pinned because every one of them is silent. Four landing on two is a
     * run half as fast as it needs to be; one landing on zero is a run Infection refuses
     * outright; and `two keeps both` is the row the previous rule failed. `cores - 1` at two
     * cores is 1, and so is `max(1, cores - 2)`, so the band added for small machines left
     * the smallest one serial. The arithmetic agreed with itself and the fixture agreed
     * with the arithmetic. It reads as a boundary now because it is one.
     */
    #[DataProvider('coreCountProvider')]
    public function testTheThreadCountKeepsLessBackOnASmallerBoxAndNeverReachesZero(int $cores, int $expected): void
    {
        self::assertSame($expected, MutateResolve::threadCount($cores));
    }

    // Infection's JSON report, read into mutants

    /**
     * The fixture floor for the JSON half, for the same reason as the summary corpus above:
     * a missing fixture makes every assertion below read an empty file and pass.
     */
    public function testTheMutantsJsonCorpusIsPresent(): void
    {
        $files = glob(__DIR__ . '/fixtures/mutate/mutants-*.json') ?: [];

        self::assertGreaterThanOrEqual(
            9,
            count($files),
            'the mutants.json fixture corpus has collapsed — the tests below would be reading nothing',
        );
    }

    /**
     *  Every one of Infection's eight result lists is read. A list this tool skipped would
     * make its mutants ABSENT rather than present-with-a-status, and an absent mutant compares
     * as new coverage (the denominator effect) instead of as a mutant that was held.
     */
    public function testEveryResultListIsRead(): void
    {
        $mutants = self::parseFixture('mutants-before.json');

        $statuses = [];
        foreach ($mutants as $mutant) {
            $statuses[$mutant->status] = ($statuses[$mutant->status] ?? 0) + 1;
        }
        ksort($statuses);

        self::assertSame(
            [
                'errored'                => 1,
                'escaped'                => 4,
                'ignored'                => 1,
                'killed'                 => 2,
                'killedByStaticAnalysis' => 1,
                'syntaxError'            => 1,
                'timedOut'               => 1,
                'uncovered'              => 1,
            ],
            $statuses,
        );
    }

    public function testInfectionsAbsolutePathsComeOutRepoRelative(): void
    {
        $mutants = self::parseFixture('mutants-before.json');
        $files   = [];

        foreach ($mutants as $mutant) {
            $files[$mutant->file] = true;
        }
        ksort($files);

        self::assertSame(
            ['src/Demo/Calculator.php', 'src/Demo/Formatter.php'],
            array_keys($files),
        );
    }

    /**
     * Infection on Windows prints backslashes; the key has to be one string either way, or
     * the same mutant captured from two shells never matches itself.
     */
    public function testAWindowsPathIsNormalizedAndRelativized(): void
    {
        self::assertSame(
            'src/Core/Utils/ByteFormatter.php',
            MutateResolve::relativePath('C:\\tree\\src\\Core\\Utils\\ByteFormatter.php', 'C:/tree'),
        );
    }

    public function testAPathOutsideTheTreeIsKeptWholeRatherThanRewritten(): void
    {
        self::assertSame(
            '/elsewhere/src/Thing.php',
            MutateResolve::relativePath('/elsewhere/src/Thing.php', '/tree'),
        );
    }

    /**
     *  The whole point of the parse refusals. A run killed while writing its report leaves
     * valid JSON up to the cut; read leniently it is a snapshot with fewer escapes than the
     * run had, which is a baseline that makes the NEXT run look like an improvement.
     */
    public function testATruncatedReportIsRefused(): void
    {
        $this->expectException(MutateParseException::class);
        $this->expectExceptionMessage('not readable JSON');

        self::parseFixture('mutants-truncated.json');
    }

    public function testAReportWithNoStatsBlockIsRefused(): void
    {
        $this->expectException(MutateParseException::class);
        $this->expectExceptionMessage('no "stats" block');

        self::parseFixture('mutants-no-stats.json');
    }

    public function testAMissingCounterIsRefused(): void
    {
        $this->expectException(MutateParseException::class);
        $this->expectExceptionMessage('escapedCount');

        self::parseFixture('mutants-missing-stat.json');
    }

    /**
     * A renamed list in a future Infection reads as "no mutants of that status", which is
     * exactly the silent-absence failure this whole file exists to refuse.
     */
    public function testARenamedResultListIsRefused(): void
    {
        $this->expectException(MutateParseException::class);
        $this->expectExceptionMessage('"timeouted" list');

        self::parseFixture('mutants-missing-list.json');
    }

    public function testAListThatDisagreesWithItsCounterIsRefused(): void
    {
        $this->expectException(MutateParseException::class);
        $this->expectExceptionMessage('escapedCount');

        self::parseFixture('mutants-count-mismatch.json');
    }

    /**
     *  The one mismatch that is NOT damage: with `--only-covered` Infection writes
     * `notCoveredCount` and an empty `uncovered` list on purpose.
     */
    public function testAnEmptyUncoveredListAgainstANonZeroCounterIsAccepted(): void
    {
        $mutants = self::parseFixture('mutants-only-covered.json');

        self::assertCount(2, $mutants);
    }

    public function testAMutantWithNoLineIsRefused(): void
    {
        $this->expectException(MutateParseException::class);
        $this->expectExceptionMessage('originalStartLine');

        self::parseFixture('mutants-no-line.json');
    }

    /**
     * Two mutants really can share (file, line, mutator, mutated source). One line holding
     * two identical sub-expressions does it. Neither may be dropped: a merged pair loses an
     * escape, and a lost escape reads as a kill.
     */
    public function testTwoIndistinguishableMutantsBothSurvive(): void
    {
        $entry = [
            'mutator' => [
                'mutatorName'        => 'Plus',
                'originalSourceCode' => '$a + $b + $c',
                'mutatedSourceCode'  => '$a - $b + $c',
                'originalFilePath'   => '/tree/src/Demo/Twin.php',
                'originalStartLine'  => 7,
            ],
            'diff'          => '',
            'processOutput' => '',
        ];

        $report = self::emptyReport();
        $report['escaped'] = [$entry, $entry];
        $report['stats']['escapedCount']      = 2;
        $report['stats']['totalMutantsCount'] = 2;

        ['mutants' => $mutants] = MutantSnapshot::parseInfectionJson(
            (string) json_encode($report),
            '/tree',
        );

        self::assertCount(2, $mutants);
    }

    // the key a mutant is diffed by

    /**
     * @return array<string,array{MutantRecord}>
     */
    public static function differingMutantProvider(): array
    {
        return [
            'another file'    => [new MutantRecord('src/Other.php', 20, 'Plus', 'aaa', 'escaped')],
            'another line'    => [new MutantRecord('src/Demo.php', 21, 'Plus', 'aaa', 'escaped')],
            'another mutator' => [new MutantRecord('src/Demo.php', 20, 'Minus', 'aaa', 'escaped')],
            'another mutant'  => [new MutantRecord('src/Demo.php', 20, 'Plus', 'bbb', 'escaped')],
        ];
    }

    /**
     *  Each of the four parts is load-bearing. Drop the line and every mutant on a file
     * collapses into one; drop the sha and two different mutators-worth of edits on one line
     * become the same mutant, so "newly escaped" silently pairs with the wrong before.
     */
    #[DataProvider('differingMutantProvider')]
    public function testTheKeyIsAllFourPartsOfTheIdentity(MutantRecord $other): void
    {
        $mutant = new MutantRecord('src/Demo.php', 20, 'Plus', 'aaa', 'killed');

        self::assertNotSame($mutant->key(), $other->key());
    }

    /**
     * The status is deliberately NOT in the key. It is the thing being compared.
     */
    public function testTheStatusIsNotPartOfTheKey(): void
    {
        $before = new MutantRecord('src/Demo.php', 20, 'Plus', 'aaa', 'killed');
        $after  = new MutantRecord('src/Demo.php', 20, 'Plus', 'aaa', 'escaped');

        self::assertSame($before->key(), $after->key());
    }

    /**
     *  Without this, adding a test above a function shifts every mutant in it and the whole
     * file reports as escapes that vanished. A wall of findings off an edit that changed
     * no behavior at all.
     */
    public function testTheMovedKeyIgnoresTheLineAndNothingElse(): void
    {
        $mutant = new MutantRecord('src/Demo.php', 20, 'Plus', 'aaa', 'escaped');

        self::assertSame(
            $mutant->movedKey(),
            (new MutantRecord('src/Demo.php', 34, 'Plus', 'aaa', 'escaped'))->movedKey(),
        );
        self::assertNotSame(
            $mutant->movedKey(),
            (new MutantRecord('src/Demo.php', 34, 'Plus', 'bbb', 'escaped'))->movedKey(),
        );
    }

    public function testDescribeIsTheNamedMutantFormTheAuditRoundsDiffBy(): void
    {
        self::assertSame(
            'src/Core/Utils/ByteFormatter.php:24:DecrementInteger',
            (new MutantRecord('src/Core/Utils/ByteFormatter.php', 24, 'DecrementInteger', 'x', 'escaped'))
                ->describe(),
        );
    }

    // the snapshot on disk

    /**
     * @return array<string,array{int,int,float}>
     */
    public static function timeoutRatioProvider(): array
    {
        return [
            'nothing generated' => [0, 0, 0.0],
            'none timed out'    => [26, 0, 0.0],
            'the 1% line'       => [100, 1, 0.01],
            'the contended run' => [2784, 1829, 0.6570],
        ];
    }

    #[DataProvider('timeoutRatioProvider')]
    public function testTheTimeoutRatioIsTimeoutsOverTotal(int $total, int $timedOut, float $expected): void
    {
        $snapshot = self::snapshot('x', [], ['totalMutantsCount' => $total, 'timeOutCount' => $timedOut]);

        self::assertEqualsWithDelta($expected, $snapshot->timeoutRatio(), 0.0001);
    }

    public function testASnapshotSurvivesItsOwnArrayForm(): void
    {
        ['stats' => $stats, 'mutants' => $mutants] = MutantSnapshot::parseInfectionJson(
            self::fixture('mutants-before.json'),
            '/tree',
        );

        $original = new MutantSnapshot(
            'before',
            '2026-09-02T10:00:00+00:00',
            '/tree',
            ['src/Demo'],
            12,
            'abc123',
            'claude/x',
            2,
            $stats,
            $mutants,
        );

        $restored = MutantSnapshot::fromArray($original->toArray());

        self::assertSame($original->label, $restored->label);
        self::assertSame($original->targets, $restored->targets);
        self::assertSame($original->threads, $restored->threads);
        self::assertSame($original->gitHead, $restored->gitHead);
        self::assertSame($original->gitDirty, $restored->gitDirty);
        self::assertSame($original->stat('escapedCount'), $restored->stat('escapedCount'));
        self::assertSame(array_keys($original->mutants), array_keys($restored->mutants));
    }

    public function testASnapshotFromAnotherVersionOfTheToolIsRefused(): void
    {
        $snapshot = self::snapshot('before', [])->toArray();
        $snapshot['schema'] = MUTATE_SNAPSHOT_SCHEMA + 1;

        $this->expectException(MutateParseException::class);
        $this->expectExceptionMessage('Re-capture both snapshots');

        MutantSnapshot::fromArray($snapshot);
    }

    public function testASnapshotWithNoMutantsListIsRefused(): void
    {
        $snapshot = self::snapshot('before', [])->toArray();
        unset($snapshot['mutants']);

        $this->expectException(MutateParseException::class);
        $this->expectExceptionMessage('nothing to diff');

        MutantSnapshot::fromArray($snapshot);
    }

    public function testARecordedMutantMissingPartOfItsKeyIsRefused(): void
    {
        $snapshot = self::snapshot('before', [new MutantRecord('src/A.php', 1, 'Plus', 'sha', 'escaped')])
            ->toArray();

        $mutants = $snapshot['mutants'];
        self::assertIsArray($mutants);
        $first = $mutants[0];
        self::assertIsArray($first);
        unset($first['sha']);
        $snapshot['mutants'] = [$first];

        $this->expectException(MutateParseException::class);
        $this->expectExceptionMessage('cannot be keyed');

        MutantSnapshot::fromArray($snapshot);
    }

    /**
     *  `targets` is what was ASKED for; `files()` is what was actually mutated. A directory
     * target whose files were all filtered contributes nothing, and comparing against the ask
     * would call every one of its mutants "present in both runs".
     */
    public function testTheFileSetComesFromTheMutantsNotTheTargets(): void
    {
        $snapshot = self::snapshot(
            'x',
            [new MutantRecord('src/Demo/Calculator.php', 20, 'Plus', 'a', 'escaped')],
            [],
            ['src/Demo', 'src/Other'],
        );

        self::assertSame(['src/Demo/Calculator.php'], $snapshot->files());
    }

    // the four buckets of a comparison

    /**
     *  THE regression, and the only bucket that exits 1: a mutant the suite held is loose.
     */
    public function testAMutantThatWasKilledAndNowEscapesIsTheRegression(): void
    {
        $result = self::compareFixtures();

        self::assertSame(['src/Demo/Calculator.php:25:LessThan (was killed)  +  return $a <= $b;'], $result->newlyEscaped);
        self::assertSame(1, $result->exitCode());
    }

    /**
     * The claim a mutation round is actually making. "my test killed X".
     */
    public function testAMutantThatEscapedAndIsNowKilledIsReportedAsNewlyKilled(): void
    {
        $result = self::compareFixtures();

        self::assertSame(['src/Demo/Calculator.php:20:Plus (now killed)  +  return $a - $b;'], $result->newlyKilled);
    }

    /**
     * @return array<string,array{string,string}>
     */
    public static function vanishedProvider(): array
    {
        return [
            'the line moved'          => ['src/Demo/Calculator.php:31:GreaterThan', 'the line moved to 34'],
            'no longer generated'     => ['src/Demo/Calculator.php:44:Minus', 'no longer generated'],
            'the file was not in it'  => ['src/Demo/Formatter.php:12:Concat', 'its file was not mutated'],
        ];
    }

    /**
     *  An escape that vanished is NOT a kill. An unmutated line is not a held one. And the
     * three reasons want three different responses from the reader, so the report says which.
     */
    #[DataProvider('vanishedProvider')]
    public function testAnEscapeThatVanishedSaysWhy(string $mutant, string $reason): void
    {
        $result = self::compareFixtures();

        $found = array_values(array_filter(
            $result->vanished,
            static fn(string $line): bool => str_starts_with($line, $mutant . ' '),
        ));

        self::assertCount(1, $found, implode("\n", $result->vanished));
        self::assertStringContainsString($reason, $found[0]);
    }

    /**
     *  Round 3's denominator effect, and the reason this tool exists: with
     * `--only-covering-test-cases` a test that reaches a line for the first time CREATES
     * mutants there, so escapes can rise off a change that is entirely good. Not a regression,
     * and it must not set exit 1.
     */
    public function testAMutantRevealedByNewCoverageIsNotARegression(): void
    {
        $result = self::compareFixtures();

        self::assertCount(2, $result->revealed);
        self::assertStringStartsWith('src/Demo/Calculator.php:50:Plus', $result->revealed[0]);
        self::assertStringStartsWith('src/Demo/Calculator.php:51:Minus', $result->revealed[1]);

        foreach ($result->revealed as $line) {
            self::assertStringContainsString('the file went 11 -> 12 mutants', $line);
            self::assertStringContainsString('a test reached new lines', $line);
        }

        self::assertSame(['src/Demo/Calculator.php:25:LessThan (was killed)  +  return $a <= $b;'], $result->newlyEscaped);
    }

    /**
     * The other half of the same distinction: a file whose mutant total did NOT rise did not
     * gain coverage, so a new escape in it means the CODE moved. Read that one.
     */
    public function testARevealedMutantInAFileThatGainedNoMutantsIsCalledOut(): void
    {
        $before = self::snapshot('before', [
            new MutantRecord('src/A.php', 10, 'Plus', 'aaa', 'killed'),
        ]);
        $after = self::snapshot('after', [
            new MutantRecord('src/A.php', 11, 'Minus', 'bbb', 'escaped'),
        ]);

        $result = MutantComparison::of($before, $after);

        self::assertCount(1, $result->revealed);
        self::assertStringContainsString('the CODE moved, not the coverage', $result->revealed[0]);
        self::assertSame(0, $result->exitCode());
    }

    // when it refuses to answer

    public function testTwoRunsPointedAtDifferentTargetsAreNotComparable(): void
    {
        $before = self::snapshot('before', [], [], ['src/Core/Utils']);
        $after  = self::snapshot('after', [], [], ['src/Tasks']);

        $result = MutantComparison::of($before, $after);

        self::assertCount(1, $result->blockers);
        self::assertStringContainsString('different targets', $result->blockers[0]);
        self::assertSame(2, $result->exitCode());
    }

    public function testTwoRunsOnDifferentCommitsAreNotComparable(): void
    {
        $result = MutantComparison::of(
            self::snapshot('before', [], [], ['src'], 'aaaaaaaaaaaa'),
            self::snapshot('after', [], [], ['src'], 'bbbbbbbbbbbb'),
        );

        self::assertCount(1, $result->blockers);
        self::assertStringContainsString('different commits', $result->blockers[0]);
        self::assertSame(2, $result->exitCode());
    }

    public function testAllowMovedTurnsTheDifferentCommitBlockerIntoANote(): void
    {
        $result = MutantComparison::of(
            self::snapshot('before', [], [], ['src'], 'aaaaaaaaaaaa'),
            self::snapshot('after', [], [], ['src'], 'bbbbbbbbbbbb'),
            ['allow_moved' => true],
        );

        self::assertSame([], $result->blockers);
        self::assertCount(1, $result->notes);
        self::assertStringContainsString('--allow-moved', $result->notes[0]);
        self::assertSame(0, $result->exitCode());
    }

    /**
     *  Trap 1, at the comparison. Infection scores a timed-out mutant as KILLED, so a run
     * that timed out more than the 1% line has kills that may be starvation. And "0 newly
     * escaped, 40 newly killed" off a contended box is the single most flattering wrong
     * answer this tool could give.
     */
    public function testARunWhoseTimeoutsRoseCannotBeCalledBetter(): void
    {
        $before = self::snapshot('before', [], ['totalMutantsCount' => 100, 'timeOutCount' => 0]);
        $after  = self::snapshot('after', [], ['totalMutantsCount' => 100, 'timeOutCount' => 5]);

        $result = MutantComparison::of($before, $after);

        self::assertTrue($result->timeoutsInflated);
        self::assertSame(2, $result->exitCode());
    }

    public function testATimeoutRatioAtOrUnderOnePercentIsNotInflation(): void
    {
        $before = self::snapshot('before', [], ['totalMutantsCount' => 100, 'timeOutCount' => 0]);
        $after  = self::snapshot('after', [], ['totalMutantsCount' => 100, 'timeOutCount' => 1]);

        self::assertFalse(MutantComparison::of($before, $after)->timeoutsInflated);
    }

    /**
     * Being unable to call a run BETTER is not a reason to go quiet about it being WORSE.
     */
    public function testARealRegressionOutranksAnInflatedTimeoutRatio(): void
    {
        $before = self::snapshot(
            'before',
            [new MutantRecord('src/A.php', 10, 'Plus', 'aaa', 'killed')],
            ['totalMutantsCount' => 100, 'timeOutCount' => 0],
        );
        $after = self::snapshot(
            'after',
            [new MutantRecord('src/A.php', 10, 'Plus', 'aaa', 'escaped')],
            ['totalMutantsCount' => 100, 'timeOutCount' => 5],
        );

        $result = MutantComparison::of($before, $after);

        self::assertTrue($result->timeoutsInflated);
        self::assertSame(1, $result->exitCode());
    }

    /**
     * An incomparable pair outranks both: "these do not describe the same thing" makes every
     * finding under it meaningless rather than merely uncertain.
     */
    public function testABlockerOutranksARegression(): void
    {
        $before = self::snapshot(
            'before',
            [new MutantRecord('src/A.php', 10, 'Plus', 'aaa', 'killed')],
            [],
            ['src/A.php'],
        );
        $after = self::snapshot(
            'after',
            [new MutantRecord('src/A.php', 10, 'Plus', 'aaa', 'escaped')],
            [],
            ['src/B.php'],
        );

        self::assertSame(2, MutantComparison::of($before, $after)->exitCode());
        self::assertSame([], MutantComparison::of($before, $after)->newlyEscaped);
    }

    public function testTransposedCapturesAreNotedRatherThanGuessedAt(): void
    {
        $before = self::snapshot('before', [], [], ['src'], 'aaa', '2026-09-02T12:00:00+00:00');
        $after  = self::snapshot('after', [], [], ['src'], 'aaa', '2026-09-02T11:00:00+00:00');

        $result = MutantComparison::of($before, $after);

        self::assertCount(1, $result->notes);
        self::assertStringContainsString('check the argument order', $result->notes[0]);
    }

    /**
     *  Both ratios above every finding. Trap 1 decides whether the numbers under it mean
     * anything, and a reader who meets it after the verdict has already formed one.
     */
    public function testBothTimeoutRatiosArePrintedBeforeAnyFinding(): void
    {
        $before = self::snapshot('before', [], ['totalMutantsCount' => 200, 'timeOutCount' => 4]);
        $after  = self::snapshot('after', [], ['totalMutantsCount' => 200, 'timeOutCount' => 20]);

        $lines = MutateResolve::comparisonLines($before, $after, MutantComparison::of($before, $after));

        self::assertStringContainsString('timed out 4 (2.0%)', $lines[0]);
        self::assertStringContainsString('timed out 20 (10.0%)', $lines[1]);
    }

    /**
     *  Regression, measured 2026-09-02: the two counts on the OK verdict were transposed,
     * so a run reporting "0 revealed, 49 vanished" actually had 49 revealed and 0 vanished.
     * They are the two buckets this class exists to keep apart. Revealed is new coverage,
     * vanished is a mutant no longer generated. So reading one as the other inverts what
     * the run said. Nothing asserted this line until now.
     */
    public function testTheOkVerdictCountsRevealedAndVanishedTheRightWayRound(): void
    {
        $before = self::snapshot('before', [
            // Escaped before, and its line is no longer mutated at all . vanished.
            new MutantRecord('src/Gone.php', 5, 'Plus', 'gone', 'escaped'),
        ]);
        $after = self::snapshot('after', [
            // Not in the before run at all . revealed. Two of them, so the counts differ.
            new MutantRecord('src/New.php', 7, 'Plus', 'new1', 'escaped'),
            new MutantRecord('src/New.php', 9, 'Minus', 'new2', 'escaped'),
        ]);

        $result = MutantComparison::of($before, $after);
        self::assertCount(2, $result->revealed);
        self::assertCount(1, $result->vanished);

        $lines = MutateResolve::comparisonLines($before, $after, $result);
        self::assertStringContainsString(
            '2 revealed, 1 vanished',
            $lines[count($lines) - 1],
        );
    }

    public function testTheVerdictLineNamesWhichRefusalItIs(): void
    {
        $before = self::snapshot('before', [], [], ['src/A.php']);
        $after  = self::snapshot('after', [], [], ['src/B.php']);
        $lines  = MutateResolve::comparisonLines($before, $after, MutantComparison::of($before, $after));

        self::assertNotSame([], $lines);
        self::assertStringContainsString('NOT COMPARABLE', $lines[count($lines) - 1]);
    }

    // labels and snapshot paths

    /**
     * @return array<string,array{string}>
     */
    public static function badLabelProvider(): array
    {
        return [
            'empty'          => [''],
            'a slash'        => ['before/after'],
            'a leading dash' => ['-before'],
            'a space'        => ['my label'],
            'ends in .json'  => ['before.json'],
        ];
    }

    #[DataProvider('badLabelProvider')]
    public function testABadLabelIsRefused(string $label): void
    {
        $this->expectException(MutateUsageException::class);

        MutateResolve::assertLabel($label);
    }

    /**
     *  `.json` gets its own message. `--compare` reads an argument ending in `.json` as a
     * PATH, so `--capture=before.json` writes mutate-before.json.json and `--compare
     * before.json` then looks for a file that is not there. A snapshot you took and can
     * never diff.
     */
    public function testALabelEndingInJsonSaysWhyItCannot(): void
    {
        $this->expectException(MutateUsageException::class);
        $this->expectExceptionMessage('reads an argument ending in `.json` as a path');

        MutateResolve::assertLabel('before.json');
    }

    public function testAnOrdinaryLabelIsAccepted(): void
    {
        MutateResolve::assertLabel('wo2-before_1.2');

        self::assertSame(
            '/tree/var/local/gate/mutate-wo2-before_1.2.json',
            MutateResolve::snapshotPath(MutateResolve::snapshotDir('/tree'), 'wo2-before_1.2'),
        );
    }

    public function testALabelBecomesAPrefixedFileInTheGateHome(): void
    {
        self::assertSame(
            '/tree/var/local/gate/mutate-before.json',
            MutateResolve::snapshotPath(MutateResolve::snapshotDir('/tree'), 'before'),
        );
    }

    /**
     * The `mutate-` prefix tells a mutation snapshot from any other file of its directory.
     */
    public function testAMutationSnapshotCarriesItsPrefix(): void
    {
        self::assertStringNotContainsString(
            '/gate/before.json',
            MutateResolve::snapshotPath(MutateResolve::snapshotDir('/tree'), 'before'),
        );
    }

    /**
     * @return array<string,array{string}>
     */
    public static function snapshotReferenceProvider(): array
    {
        return [
            'a relative path' => ['var/local/gate/mutate-x.json'],
            'a bare .json'    => ['mutate-x.json'],
        ];
    }

    #[DataProvider('snapshotReferenceProvider')]
    public function testAReferenceThatIsAPathIsTakenAsWritten(string $reference): void
    {
        self::assertSame($reference, MutateResolve::snapshotPath('/tree/var/local/gate', $reference));
    }

    public function testAnExplicitSnapshotDirectoryWins(): void
    {
        self::assertSame('/elsewhere', MutateResolve::snapshotDir('/tree', '/elsewhere/'));
    }

    // the command line for capture and compare

    public function testCaptureTakesItsLabelAndTheTargetsAlongside(): void
    {
        $invocation = MutateResolve::parseArguments(['--capture=before', 'src/Core/Utils/ByteFormatter.php']);

        self::assertSame('before', $invocation->captureLabel);
        self::assertSame(['src/Core/Utils/ByteFormatter.php'], $invocation->paths);
        self::assertSame([], $invocation->compare);
    }

    /**
     * Same rule as `--base` and `--tests`: the space form is a bare flag plus a source path,
     * so the label would silently become a file to mutate.
     */
    public function testCaptureRefusesTheSpaceForm(): void
    {
        $this->expectException(MutateUsageException::class);
        $this->expectExceptionMessage('needs its value attached with `=`');

        MutateResolve::parseArguments(['--capture', 'before', 'src/Core/Utils']);
    }

    public function testCompareTakesItsTwoSnapshotsAsPositionals(): void
    {
        $invocation = MutateResolve::parseArguments(['--compare', 'before', 'after']);

        self::assertSame(['before', 'after'], $invocation->compare);
        self::assertSame([], $invocation->paths);
        self::assertNull($invocation->captureLabel);
    }

    /**
     * @return array<string,array{list<string>}>
     */
    public static function badCompareProvider(): array
    {
        return [
            'none'  => [['--compare']],
            'one'   => [['--compare', 'before']],
            'three' => [['--compare', 'before', 'after', 'later']],
        ];
    }

    /**
     * @param list<string> $argv
     */
    #[DataProvider('badCompareProvider')]
    public function testCompareRefusesAnythingButTwoSnapshots(array $argv): void
    {
        $this->expectException(MutateUsageException::class);
        $this->expectExceptionMessage('exactly two snapshots');

        MutateResolve::parseArguments($argv);
    }

    public function testCaptureAndCompareTogetherAreRefused(): void
    {
        $this->expectException(MutateUsageException::class);
        $this->expectExceptionMessage('two different jobs');

        MutateResolve::parseArguments(['--capture=before', '--compare', 'a', 'b']);
    }

    /**
     *  `--compare` runs nothing, so a `-j 8` on it would be silently ignored. And someone
     * who typed it believes the comparison was re-measured at 8 threads.
     */
    public function testCompareRefusesOptionsThatOnlyMeanSomethingToARun(): void
    {
        $this->expectException(MutateUsageException::class);
        $this->expectExceptionMessage('nothing to act on');

        MutateResolve::parseArguments(['--compare', 'a', 'b', '-j', '8']);
    }

    public function testAllowMovedWithoutCompareIsRefused(): void
    {
        $this->expectException(MutateUsageException::class);
        $this->expectExceptionMessage('--allow-moved only means something to --compare');

        MutateResolve::parseArguments(['--allow-moved', 'src/Core/Utils']);
    }

    public function testOverwriteWithoutCaptureIsRefused(): void
    {
        $this->expectException(MutateUsageException::class);
        $this->expectExceptionMessage('--overwrite only means something with --capture');

        MutateResolve::parseArguments(['--overwrite', 'src/Core/Utils']);
    }

    public function testOverwriteRidesAlongsideACapture(): void
    {
        $invocation = MutateResolve::parseArguments(['--capture=before', '--overwrite', 'src/Core/Utils']);

        self::assertTrue($invocation->overwrite);
        self::assertSame(['src/Core/Utils'], $invocation->paths);
    }

    public function testSnapshotDirRefusesTheSpaceForm(): void
    {
        $this->expectException(MutateUsageException::class);
        $this->expectExceptionMessage('--snapshot-dir needs its value attached');

        MutateResolve::parseArguments(['--capture=x', '--snapshot-dir', '/tmp/x', 'src']);
    }

    public function testSnapshotDirIsCarried(): void
    {
        $invocation = MutateResolve::parseArguments(['--compare', 'a', 'b', '--snapshot-dir=/tmp/snaps/']);

        self::assertSame('/tmp/snaps', $invocation->snapshotDir);
    }

    /**
     *  A label the tool will not accept must be refused BEFORE Infection runs, not after: a
     * capture is minutes, and a refusal at the end loses the run.
     */
    public function testABadCaptureLabelIsRefusedAtParseTime(): void
    {
        $this->expectException(MutateUsageException::class);

        MutateResolve::parseArguments(['--capture=before.json', 'src/Core/Utils']);
    }

    // the signature: a mutant's own replacement text

    /**
     *  The measured surprise behind `MutateResolve::mutantSignature()`. `mutatedSourceCode` is the
     * ENTIRE mutated file, not the mutated node. 71,394 bytes for every one of the 270
     * mutants of this tool's own parser. Hashed whole, a comment added at the bottom of a file
     * re-keys every mutant in it, and the next comparison reports the whole file as escapes
     * that vanished plus an equal pile of revealed ones.
     */
    public function testAMutantKeepsItsKeyWhenTheFileChangesElsewhere(): void
    {
        $before = MutateResolve::mutantSignature(
            "@@ @@\n-        return \$a + \$b;\n+        return \$a - \$b;\n",
            '<?php // the whole file, before an unrelated edit',
        );
        $after = MutateResolve::mutantSignature(
            "@@ @@\n-        return \$a + \$b;\n+        return \$a - \$b;\n",
            '<?php // the whole file, after an unrelated edit somewhere else entirely',
        );

        self::assertSame($before, $after);
    }

    /** Distinct removals retain separate identities when a comment also changes. */
    public function testDifferentRemovedArmsKeepDistinctSignatures(): void
    {
        $first = "@@ @@\n-            'misc' => '9',\n-            default => '5', // medium\n+            default => '5',\n";
        $second = "@@ @@\n-            'format_profile' => '3',\n-            default => '5', // medium\n+            default => '5',\n";

        self::assertNotSame(
            MutateResolve::mutantSignature($first, 'first mutated file'),
            MutateResolve::mutantSignature($second, 'second mutated file'),
        );
    }

    /** A pure removal depends on the edit rather than unrelated file content. */
    public function testARemovalKeepsItsKeyWhenTheFileChangesElsewhere(): void
    {
        $diff = "@@ -10,2 +10,1 @@\n-    removed();\n context\n";

        self::assertSame(
            MutateResolve::mutantSignature($diff, 'before unrelated edit'),
            MutateResolve::mutantSignature($diff, 'after unrelated edit'),
        );
        self::assertNotSame(
            MutateResolve::mutantSignature($diff, 'same file'),
            MutateResolve::mutantSignature("@@ @@\n-    other();\n", 'same file'),
        );
    }

    /** Edit direction, context, headers and line endings preserve the intended identity. */
    public function testSignatureUsesSignedChangesWithoutDiffMetadata(): void
    {
        self::assertNotSame(
            MutateResolve::mutantSignature("@@ @@\n-line\n", 'x'),
            MutateResolve::mutantSignature("@@ @@\n+line\n", 'x'),
        );
        self::assertSame(
            MutateResolve::mutantSignature("@@ @@\n-old\n+new\n", 'x'),
            MutateResolve::mutantSignature("--- Original\r\n+++ New\r\n@@ -10 +11 @@\r\n context\r\n-old\r\n+new\r\n", 'y'),
        );
    }

    /** Snapshots with addition-only signatures cannot take part in a comparison. */
    public function testSnapshotWithAdditionOnlySignaturesRequiresRecapture(): void
    {
        $snapshot = self::snapshot('before', [])->toArray();
        $snapshot['schema'] = 2;

        $this->expectException(MutateParseException::class);
        $this->expectExceptionMessage('mutant signatures are incompatible. Re-capture both snapshots');

        MutantSnapshot::fromArray($snapshot);
    }

    /**
     * Two mutants of one mutator on one line are told apart by exactly this.
     */
    public function testTwoDifferentReplacementsSignDifferently(): void
    {
        self::assertNotSame(
            MutateResolve::mutantSignature("@@ @@\n+        return \$a - \$b;\n", 'x'),
            MutateResolve::mutantSignature("@@ @@\n+        return \$a * \$b;\n", 'x'),
        );
    }

    /**
     * The `+++` line is a file name, not part of the edit. Counting it would make the key
     * depend on what the producer called the file.
     */
    public function testTheDiffHeaderIsNotPartOfTheSignature(): void
    {
        self::assertSame(
            MutateResolve::mutantSignature("@@ @@\n+        return 1;\n", 'x'),
            MutateResolve::mutantSignature("--- Original\n+++ New\n@@ @@\n+        return 1;\n", 'x'),
        );
    }

    /**
     *  A report with no diff still has to key each mutant apart. A constant here would merge
     * every one of them into a single entry, and a merged mutant is an escape that vanished.
     */
    public function testAMutantWithNoDiffFallsBackToTheWholeFile(): void
    {
        self::assertSame(sha1('<?php 1;'), MutateResolve::mutantSignature('', '<?php 1;'));
        self::assertNotSame(
            MutateResolve::mutantSignature('', '<?php 1;'),
            MutateResolve::mutantSignature('', '<?php 2;'),
        );
    }

    // the key's separators, which are load-bearing

    /**
     *  The classic composite-key collision. Without the `|` between the parts,
     * `(A.php, 1, "2Plus")` and `(A.php, 12, "Plus")` both spell `A.php12Plus`. Two different
     * mutants that then compare as one, so one of them silently loses its before-state.
     */
    public function testTheKeySeparatorsKeepAdjacentPartsApart(): void
    {
        self::assertNotSame(
            (new MutantRecord('A.php', 1, '2Plus', 'sha', 'escaped'))->key(),
            (new MutantRecord('A.php', 12, 'Plus', 'sha', 'escaped'))->key(),
        );
        self::assertNotSame(
            (new MutantRecord('A.php', 1, 'Plus', '9sha', 'escaped'))->key(),
            (new MutantRecord('A.php', 1, 'Plus9', 'sha', 'escaped'))->key(),
        );
    }

    public function testTheMovedKeysSeparatorsKeepAdjacentPartsApart(): void
    {
        self::assertNotSame(
            (new MutantRecord('A.php', 1, 'Plus', '9sha', 'escaped'))->movedKey(),
            (new MutantRecord('A.php', 2, 'Plus9', 'sha', 'escaped'))->movedKey(),
        );
        self::assertNotSame(
            (new MutantRecord('A.phpX', 1, 'Plus', 'sha', 'escaped'))->movedKey(),
            (new MutantRecord('A.php', 1, 'XPlus', 'sha', 'escaped'))->movedKey(),
        );
    }

    // reading a snapshot back, part by part

    /**
     *  0, not 1 and not -1. A counter Infection never wrote is absent, and a default that is
     * not zero makes an empty run report work it never did.
     */
    public function testACounterThatWasNeverRecordedReadsAsZero(): void
    {
        self::assertSame(0, self::snapshot('x', [])->stat('aCounterNoInfectionEverWrote'));
    }

    /**
     * The file list is sorted, because the report is read by a person and an unstable order
     * makes two identical runs look different.
     */
    public function testTheFileListIsSorted(): void
    {
        $snapshot = self::snapshot('x', [
            new MutantRecord('src/Z.php', 1, 'Plus', 'a', 'escaped'),
            new MutantRecord('src/A.php', 1, 'Plus', 'b', 'escaped'),
        ]);

        self::assertSame(['src/A.php', 'src/Z.php'], $snapshot->files());
    }

    /**
     * Every file, with its own count. This is what tells the denominator effect (a file that
     * gained mutants) from a code change (one that did not).
     */
    public function testTheMutantsAreCountedPerFileNotJustListed(): void
    {
        $snapshot = self::snapshot('x', [
            new MutantRecord('src/A.php', 1, 'Plus', 'a', 'escaped'),
            new MutantRecord('src/A.php', 2, 'Plus', 'b', 'escaped'),
            new MutantRecord('src/Z.php', 1, 'Plus', 'c', 'killed'),
        ]);

        self::assertSame(['src/A.php' => 2, 'src/Z.php' => 1], $snapshot->countByFile());
    }

    /**
     *  The clock, the tree and the branch survive the round trip too. `captured_at` is what
     * the transposition note reads; without it in the file, a snapshot pair read back from
     * disk can never notice it was diffed backwards.
     */
    public function testTheConditionsOfTheRunSurviveTheRoundTrip(): void
    {
        $original = self::snapshot('before', [], [], ['src'], 'abcdef', '2026-09-02T09:30:00+00:00');
        $restored = MutantSnapshot::fromArray($original->toArray());

        self::assertSame('2026-09-02T09:30:00+00:00', $restored->capturedAt);
        self::assertSame('/tree', $restored->tree);
        self::assertSame('claude/x', $restored->gitBranch);
    }

    /**
     * The ratio is written into the file as well as computed, so the snapshot can be read by
     * a person (or `jq`) without re-deriving trap 1's number.
     */
    public function testTheTimeoutRatioIsWrittenIntoTheSnapshot(): void
    {
        $snapshot = self::snapshot('x', [], ['totalMutantsCount' => 200, 'timeOutCount' => 10]);

        self::assertSame(0.05, $snapshot->toArray()['timeout_ratio']);
    }

    /**
     * The refusal names the schema it found, not just the one it wanted. Otherwise there is
     * nothing to tell "this is old" from "this is not a snapshot at all".
     */
    public function testTheSchemaRefusalNamesWhatItFound(): void
    {
        $snapshot = self::snapshot('before', [])->toArray();
        $snapshot['schema'] = 99;

        $this->expectException(MutateParseException::class);
        $this->expectExceptionMessage('schema 99');

        MutantSnapshot::fromArray($snapshot);
    }

    /**
     * @return array<string,array{mixed,?int}>
     */
    public static function threadsProvider(): array
    {
        return [
            'a number'      => [12, 12],
            'absent'        => [null, null],
            'a string'      => ['12', null],
            'a float'       => [12.0, null],
        ];
    }

    /**
     *  `threads` is only ever displayed, so a wrong type here cannot be caught downstream.
     * it has to be refused on the way in or it becomes a TypeError in the middle of a compare.
     */
    #[DataProvider('threadsProvider')]
    public function testThreadsIsReadOnlyWhenItReallyIsAWholeNumber(mixed $written, ?int $expected): void
    {
        $snapshot = self::snapshot('before', [])->toArray();
        $snapshot['threads'] = $written;

        self::assertSame($expected, MutantSnapshot::fromArray($snapshot)->threads);
    }

    public function testASnapshotWithNoGitBlockReadsAsAnUnknownCleanTree(): void
    {
        $snapshot = self::snapshot('before', [])->toArray();
        unset($snapshot['git']);

        $restored = MutantSnapshot::fromArray($snapshot);

        self::assertSame('', $restored->gitHead);
        self::assertSame(0, $restored->gitDirty);
    }

    /**
     *  The float counters are checked too. `msi` is not cross-checked by any result list, so
     * a report whose msi arrived as a string is caught here or nowhere. And "nowhere" means a
     * snapshot whose score is a string that compares as 0.
     */
    public function testAFloatCounterThatIsNotANumberIsRefused(): void
    {
        $report = self::emptyReport();
        $report['stats']['msi'] = 0;
        $withStringMsi = $report;
        $withStringMsi['stats']['msi'] = '100';

        // The honest baseline: the same report with a real number parses.
        ['stats' => $stats] = MutantSnapshot::parseInfectionJson((string) json_encode($report), '/tree');
        self::assertSame(0, $stats['msi']);

        $this->expectException(MutateParseException::class);
        $this->expectExceptionMessage('msi');

        MutantSnapshot::parseInfectionJson((string) json_encode($withStringMsi), '/tree');
    }

    // what a blocker prints, and what it suppresses

    /**
     *  The commits are abbreviated to twelve, which is the length every other tool in this
     * repository prints. Abbreviating to eleven or thirteen is not cosmetic: it is the string
     * a reader pastes into `git show`.
     */
    public function testTheBlockerAbbreviatesBothCommitsToTwelve(): void
    {
        $result = MutantComparison::of(
            self::snapshot('before', [], [], ['src'], '0123456789abcdef0123456789abcdef01234567'),
            self::snapshot('after', [], [], ['src'], 'fedcba9876543210fedcba9876543210fedcba98'),
        );

        self::assertCount(1, $result->blockers);
        self::assertStringContainsString('0123456789ab', $result->blockers[0]);
        self::assertStringNotContainsString('0123456789abc', $result->blockers[0]);
        self::assertStringContainsString('fedcba987654', $result->blockers[0]);
    }

    public function testASnapshotWithNoCommitSaysSoRatherThanPrintingNothing(): void
    {
        $result = MutantComparison::of(
            self::snapshot('before', [], [], ['src'], ''),
            self::snapshot('after', [], [], ['src'], 'abcdef012345'),
        );

        self::assertCount(1, $result->blockers);
        self::assertStringContainsString('(no git)', $result->blockers[0]);
    }

    /**
     *  A blocked comparison never claims the timeouts were fine either. It did not look: the
     * two runs are not comparable, so every number under the header is unread, and a
     * "timeouts are healthy" banner over an unread pair is a claim nobody made.
     */
    public function testABlockedComparisonMakesNoClaimAboutTimeouts(): void
    {
        $result = MutantComparison::of(
            self::snapshot('before', [], ['totalMutantsCount' => 100, 'timeOutCount' => 0], ['src/A.php']),
            self::snapshot('after', [], ['totalMutantsCount' => 100, 'timeOutCount' => 50], ['src/B.php']),
        );

        self::assertNotSame([], $result->blockers);
        self::assertFalse($result->timeoutsInflated);
    }

    /**
     *  Each finding once. The two loops both know about moved lines, and without the
     * early exits a mutant matched in the first loop is looked at again by the moved branch.
     * which finds ITSELF one line over and lists the same finding twice.
     */
    public function testNoFindingIsReportedTwice(): void
    {
        $result = self::compareFixtures();

        foreach ([$result->newlyEscaped, $result->newlyKilled, $result->vanished, $result->revealed] as $bucket) {
            self::assertSame(array_values(array_unique($bucket)), $bucket);
        }
    }

    /**
     * A mutant that escaped before and escapes now is not news, in any bucket.
     */
    public function testAMutantThatEscapedBeforeAndStillEscapesIsNotReported(): void
    {
        $mutant = new MutantRecord('src/A.php', 10, 'Plus', 'aaa', 'escaped');
        $result = MutantComparison::of(
            self::snapshot('before', [$mutant]),
            self::snapshot('after', [$mutant]),
        );

        self::assertSame([], $result->newlyEscaped);
        self::assertSame([], $result->newlyKilled);
        self::assertSame([], $result->vanished);
        self::assertSame([], $result->revealed);
        self::assertSame(0, $result->exitCode());
    }

    /**
     *  A mutant that was KILLED and now escapes one line further down is still the
     * regression. The pairing that keeps a moved escape quiet must not keep this one quiet.
     */
    public function testAKilledMutantThatEscapesAtANewLineIsStillARegression(): void
    {
        $result = MutantComparison::of(
            self::snapshot('before', [new MutantRecord('src/A.php', 10, 'Plus', 'aaa', 'killed')]),
            self::snapshot('after', [new MutantRecord('src/A.php', 14, 'Plus', 'aaa', 'escaped')]),
        );

        self::assertCount(1, $result->newlyEscaped);
        self::assertStringContainsString('was killed, at line 10', $result->newlyEscaped[0]);
        self::assertSame(1, $result->exitCode());
    }

    /**
     *  Regression, measured 2026-09-02: one FILE can hold the same statement twice, and the
     * two copies share a line-less identity. `MediaTableRepository` has
     * `$overLimit = count($values) > $limit;` at line 2111 and again at 2191. A test that
     * reached the second copy for the first time was paired against the still-killed first
     * copy and reported as "2191 escaped, was killed at line 2111". A REGRESSION, exit 1,
     * off a change that held everything it had held. Twice in one round, on two files.
     *
     * A candidate the other run still holds AT ITS OWN LINE did not move, so it can never be
     * the far end of a move.
     */
    public function testACopyStillHeldAtItsOwnLineIsNotTreatedAsHavingMoved(): void
    {
        $firstCopy = new MutantRecord('src/A.php', 10, 'GreaterThan', 'aaa', 'killed');

        $result = MutantComparison::of(
            self::snapshot('before', [$firstCopy]),
            // The first copy is still killed exactly where it was; the second copy of the
            // same statement, twenty lines down, is reached for the first time.
            self::snapshot('after', [
                new MutantRecord('src/A.php', 30, 'GreaterThan', 'aaa', 'escaped'),
                $firstCopy,
            ]),
        );

        self::assertSame([], $result->newlyEscaped, 'new coverage of a second copy is not a regression');
        self::assertCount(1, $result->revealed);
        self::assertStringContainsString('src/A.php:30:GreaterThan', $result->revealed[0]);
        self::assertSame(0, $result->exitCode());
    }

    /**
     * The move pairing still works when the copy really is gone from its old line. And it
     * works for EVERY mutant that moved, not just the first. Adding a test above a function
     * shifts all of its mutants at once, which is the case the pairing exists for.
     */
    public function testEveryMutantThatMovedIsPairedAcrossTheMoveNotJustTheFirst(): void
    {
        $result = MutantComparison::of(
            self::snapshot('before', [
                new MutantRecord('src/A.php', 10, 'GreaterThan', 'aaa', 'killed'),
                new MutantRecord('src/A.php', 12, 'Plus', 'bbb', 'killed'),
            ]),
            self::snapshot('after', [
                new MutantRecord('src/A.php', 30, 'GreaterThan', 'aaa', 'escaped'),
                new MutantRecord('src/A.php', 32, 'Plus', 'bbb', 'escaped'),
            ]),
        );

        self::assertCount(2, $result->newlyEscaped);
        self::assertSame([], $result->revealed, 'a moved mutant is not new coverage');
    }

    /**
     * The mirror: an escape whose line moved and which is now killed there is a KILL, not a
     * disappearance. Reporting it as vanished would hide the thing a test just achieved.
     */
    public function testAnEscapeThatMovedAndIsNowKilledCountsAsKilled(): void
    {
        $result = MutantComparison::of(
            self::snapshot('before', [new MutantRecord('src/A.php', 10, 'Plus', 'aaa', 'escaped')]),
            self::snapshot('after', [new MutantRecord('src/A.php', 14, 'Plus', 'aaa', 'killed')]),
        );

        self::assertSame([], $result->vanished);
        self::assertCount(1, $result->newlyKilled);
        self::assertStringContainsString('line moved to 14', $result->newlyKilled[0]);
    }

    // the rest of the key, and the order things come out in

    /**
     * The third boundary: without the separator between them, `("A.php1", 2)` and
     * `("A.php", 12)` both spell `A.php12`.
     */
    public function testTheKeyKeepsTheFileAndTheLineApart(): void
    {
        self::assertNotSame(
            (new MutantRecord('A.php1', 2, 'Plus', 'sha', 'escaped'))->key(),
            (new MutantRecord('A.php', 12, 'Plus', 'sha', 'escaped'))->key(),
        );
    }

    /**
     *  The moved key drops the LINE and nothing else. Dropping the file with it would make
     * one mutator's mutant in `A.php` "the same mutant, moved" as its twin in `B.php`, and the
     * comparison would then quietly file a real regression as a line shift.
     */
    public function testTheMovedKeyStillDistinguishesTheFile(): void
    {
        self::assertNotSame(
            (new MutantRecord('src/A.php', 10, 'Plus', 'sha', 'escaped'))->movedKey(),
            (new MutantRecord('src/B.php', 10, 'Plus', 'sha', 'escaped'))->movedKey(),
        );
    }

    public function testTheMovedKeyStillDistinguishesTheMutator(): void
    {
        self::assertNotSame(
            (new MutantRecord('src/A.php', 10, 'Plus', 'sha', 'escaped'))->movedKey(),
            (new MutantRecord('src/A.php', 10, 'Minus', 'sha', 'escaped'))->movedKey(),
        );
    }

    /**
     * @return array<string,array{string}>
     */
    public static function requiredMutantFieldProvider(): array
    {
        return [
            'file'    => ['file'],
            'mutator' => ['mutator'],
            'sha'     => ['sha'],
            'status'  => ['status'],
        ];
    }

    /**
     *  All four, one at a time. A row missing any of them cannot be keyed, and a mutant that
     * cannot be keyed drops out of BOTH sides of the diff. It is neither an escape that
     * vanished nor one that was revealed, it is simply not counted.
     */
    #[DataProvider('requiredMutantFieldProvider')]
    public function testEveryRecordedFieldIsRequired(string $field): void
    {
        $snapshot = self::snapshot('before', [new MutantRecord('src/A.php', 1, 'Plus', 'sha', 'escaped')])
            ->toArray();

        $mutants = $snapshot['mutants'];
        self::assertIsArray($mutants);
        $first = $mutants[0];
        self::assertIsArray($first);
        unset($first[$field]);
        $snapshot['mutants'] = [$first];

        $this->expectException(MutateParseException::class);

        MutantSnapshot::fromArray($snapshot);
    }

    /**
     *  Two candidates for one move is not a move. And the report says which of the two
     * things it does not know.
     *
     * One mutator with one replacement, at two lines, is two mutants sharing a line-less key.
     * Naming the first of them is deterministic but arbitrary: nothing in the data says the
     * before mutant became THAT one. So the pairing is refused, and the reason names the
     * ambiguity rather than claiming the mutant is no longer generated. A wording that would
     * send the reader hunting for a coverage loss that did not happen.
     */
    public function testAMoveWithTwoCandidatesIsReportedAsUndecidedRatherThanGuessed(): void
    {
        $result = MutantComparison::of(
            self::snapshot('before', [new MutantRecord('src/A.php', 10, 'Plus', 'aaa', 'escaped')]),
            self::snapshot('after', [
                new MutantRecord('src/A.php', 14, 'Plus', 'aaa', 'escaped'),
                new MutantRecord('src/A.php', 20, 'Plus', 'aaa', 'escaped'),
            ]),
        );

        self::assertCount(1, $result->vanished);
        self::assertStringContainsString('more than one line', $result->vanished[0]);
        self::assertStringNotContainsString('no longer generated', $result->vanished[0]);
        self::assertSame([], $result->newlyKilled, 'an undecidable move is never a claim');
    }

    /**
     *  Measured regression, round 8-a. Moving `tools/mutate-resolve.php`'s 37 plain
     * functions onto a class made every mutant in them visible for the first time (trap 12):
     * 6 `Continue_` mutants before, all killed, 28 after. Nothing was anchored. The whole
     * file moved. So round 7-e's anchoring clause could not apply, and the first killed
     * `Continue_` answered for all thirteen escaping new ones: `RESULT: REGRESSION`, 17 of
     * them, on a change that held everything it held.
     *
     * Removals make it structural rather than rare: a mutant whose diff has no `+` line
     * hashes the empty string, so every `ReturnRemoval` in a file is one key by construction.
     */
    public function testNewMutantsSharingAKilledMutantsSignatureAreNotARegression(): void
    {
        $result = MutantComparison::of(
            self::snapshot('before', [new MutantRecord('src/A.php', 10, 'Continue_', 'ccc', 'killed')]),
            self::snapshot('after', [
                new MutantRecord('src/A.php', 40, 'Continue_', 'ccc', 'escaped'),
                new MutantRecord('src/A.php', 55, 'Continue_', 'ccc', 'escaped'),
            ]),
        );

        self::assertSame([], $result->newlyEscaped, 'new coverage is not a mutant coming loose');
        self::assertSame(0, $result->exitCode());
        self::assertCount(2, $result->revealed);
        self::assertStringContainsString('more than one line', $result->revealed[0]);
    }

    /**
     *  The loop skips a non-escaped mutant; it does not STOP at one. Infection's JSON happens
     * to list every escape before every kill, so a `break` here survives the fixtures and
     * loses every finding after the first killed mutant on a real report.
     */
    public function testAnEscapeListedAfterAKilledMutantIsStillFound(): void
    {
        $before = self::snapshot('before', [
            new MutantRecord('src/A.php', 10, 'Plus', 'aaa', 'killed'),
            new MutantRecord('src/A.php', 20, 'Minus', 'bbb', 'killed'),
        ]);
        $after = self::snapshot('after', [
            new MutantRecord('src/A.php', 10, 'Plus', 'aaa', 'killed'),
            new MutantRecord('src/A.php', 20, 'Minus', 'bbb', 'escaped'),
        ]);

        $result = MutantComparison::of($before, $after);

        self::assertSame(['src/A.php:20:Minus (was killed)'], $result->newlyEscaped);
    }

    /**
     * A run pointed at nothing recorded is a real state. `--compare` must name it rather than
     * printing an empty gap where a target list should be.
     */
    public function testABlockerNamesAnEmptyTargetListRatherThanPrintingNothing(): void
    {
        $result = MutantComparison::of(
            self::snapshot('before', [], [], []),
            self::snapshot('after', [], [], ['src/Core/Utils']),
        );

        self::assertCount(1, $result->blockers);
        self::assertStringContainsString('(none recorded)', $result->blockers[0]);
        self::assertStringContainsString('src/Core/Utils', $result->blockers[0]);

        $reversed = MutantComparison::of(
            self::snapshot('before', [], [], ['src/Core/Utils']),
            self::snapshot('after', [], [], []),
        );

        self::assertStringContainsString('(none recorded)', $reversed->blockers[0]);
    }

    /**
     * Both sides, not just the first: the after commit is the one you go and look at.
     */
    public function testBothCommitsAreAbbreviatedToTheSameTwelve(): void
    {
        $result = MutantComparison::of(
            self::snapshot('before', [], [], ['src'], '0123456789abcdef0123456789abcdef01234567'),
            self::snapshot('after', [], [], ['src'], 'fedcba9876543210fedcba9876543210fedcba98'),
        );

        self::assertStringNotContainsString('fedcba9876543', $result->blockers[0]);
        self::assertStringContainsString('fedcba987654', $result->blockers[0]);
    }

    /**
     *  An unreadable clock is not evidence of anything. `strtotime()` returns false for a
     * `captured_at` this tool cannot parse, and false compares as 0, which is BEFORE every
     * real timestamp, so a snapshot with a damaged clock would accuse every pair it is in of
     * being transposed.
     */
    public function testAnUnreadableCaptureClockIsNotReadAsATransposition(): void
    {
        $result = MutantComparison::of(
            self::snapshot('before', [], [], ['src'], 'abc', '2026-09-02T12:00:00+00:00'),
            self::snapshot('after', [], [], ['src'], 'abc', 'not a timestamp at all'),
        );

        self::assertSame([], $result->notes);
    }

    /**
     *  Every bucket sorted, because the report is diffed BY EYE against the last one. Left in
     * Infection's own order two runs of the same code print the same findings in different
     * places, and the reader has to re-read all of them to see that nothing changed.
     */
    public function testEveryBucketComesOutSorted(): void
    {
        $before = self::snapshot('before', [
            new MutantRecord('src/A.php', 20, 'Zeta', 's1', 'killed'),
            new MutantRecord('src/A.php', 10, 'Alpha', 's2', 'killed'),
            new MutantRecord('src/B.php', 20, 'Zeta', 's3', 'escaped'),
            new MutantRecord('src/B.php', 10, 'Alpha', 's4', 'escaped'),
            new MutantRecord('src/C.php', 20, 'Zeta', 's5', 'escaped'),
            new MutantRecord('src/C.php', 10, 'Alpha', 's6', 'escaped'),
            new MutantRecord('src/D.php', 99, 'Keeps', 's7', 'killed'),
        ]);
        $after = self::snapshot('after', [
            new MutantRecord('src/A.php', 20, 'Zeta', 's1', 'escaped'),
            new MutantRecord('src/A.php', 10, 'Alpha', 's2', 'escaped'),
            new MutantRecord('src/B.php', 20, 'Zeta', 's3', 'killed'),
            new MutantRecord('src/B.php', 10, 'Alpha', 's4', 'killed'),
            new MutantRecord('src/C.php', 30, 'Gamma', 's8', 'killed'),
            new MutantRecord('src/D.php', 99, 'Keeps', 's7', 'killed'),
            new MutantRecord('src/D.php', 20, 'Zeta', 's9', 'escaped'),
            new MutantRecord('src/D.php', 10, 'Alpha', 's10', 'escaped'),
        ]);

        $result = MutantComparison::of($before, $after);

        foreach (
            [
                'newlyEscaped' => $result->newlyEscaped,
                'newlyKilled'  => $result->newlyKilled,
                'vanished'     => $result->vanished,
                'revealed'     => $result->revealed,
            ] as $name => $bucket
        ) {
            self::assertCount(2, $bucket, $name . ' must hold two entries or this proves nothing');

            $sorted = $bucket;
            sort($sorted);

            self::assertSame($sorted, $bucket, $name . ' came out in the order Infection listed it');
        }
    }

    // reading a report too big for the default limit

    /**
     *  Regression, measured 2026-09-02: capturing `src/Web/Repositories/MediaTableRepository.php`
     * (2,263 lines) made Infection write a 260 MB `mutants.json`. The report carries the
     * whole mutated file per mutant. And `file_get_contents()` on it died with
     * "Allowed memory size of 134217728 bytes exhausted". The Infection run had already
     * finished and printed its score, so what the operator saw was a completed run whose
     * snapshot silently never appeared.
     */
    #[DataProvider('memoryLimitCases')]
    public function testTheJsonReadRaisesTheLimitOnlyWhenTheReportNeedsIt(
        int $reportBytes,
        string $currentLimit,
        ?int $expected,
    ): void {
        self::assertSame($expected, MutantSnapshot::jsonMemoryLimit($reportBytes, $currentLimit));
    }

    /** @return array<string, array{int, string, int|null}> */
    public static function memoryLimitCases(): array
    {
        $mb = 1024 * 1024;

        return [
            // The measured incident: 260 MB of JSON under PHP's CLI default.
            'the report that broke it' => [260 * $mb, '128M', 780 * $mb],
            // A report small enough that three times its size is under the floor leaves the
            // limit alone whenever the process already has the floor.
            'small report, ample limit' => [4 * $mb, '512M', null],
            'small report, default limit' => [4 * $mb, '128M', 256 * $mb],
            // Unlimited must never be "raised". That would LOWER it to a finite number.
            'unlimited stays unlimited' => [260 * $mb, '-1', null],
            'unreadable limit is left alone' => [260 * $mb, 'lots', null],
            // Exactly enough is enough. Raising to the number it already has would print a
            // line saying something happened when nothing did.
            'a limit exactly at the floor is left alone' => [4 * $mb, '256M', null],
            // Bytes, kilobytes and gigabytes are all legal memory_limit spellings.
            'a plain byte count is understood' => [260 * $mb, (string) (2 * 1024 * $mb), null],
            'kilobytes are understood' => [260 * $mb, '1048576K', null],
            'gigabytes are understood' => [260 * $mb, '1G', null],
            'gigabytes that are still too small' => [500 * $mb, '1G', 1500 * $mb],
        ];
    }

    /**
     *  A raise the FLOOR demanded is housekeeping; a raise the REPORT demanded is news.
     *
     * The floor (256 MB) is larger than PHP's own CLI default, so every ordinary capture on
     * the development host raises the limit. And announced it, with the report's own size rounded down
     * to "0MB": `raised memory_limit to 256MB to read a 0MB JSON report`, printed beside the
     * score of every run. A line that names a problem the operator does not have is how the
     * one run where the size really is the story stops being read.
     */
    #[DataProvider('raiseAnnouncementCases')]
    public function testOnlyAReportDrivenRaiseIsWorthAnnouncing(int $reportBytes, bool $expected): void
    {
        self::assertSame($expected, MutantSnapshot::jsonRaiseIsWorthReporting($reportBytes));
    }

    /** @return array<string, array{int, bool}> */
    public static function raiseAnnouncementCases(): array
    {
        $mb = 1024 * 1024;

        return [
            // The everyday capture: the floor is the whole reason the limit moved.
            'an ordinary report' => [2 * $mb, false],
            'no report at all'   => [0, false],
            'a negative size'    => [-1, false],
            // Three times the report is exactly the floor. Still the floor's doing.
            'exactly at the floor' => [intdiv(256 * $mb, 3), false],
            // One byte more and the report is what set the number.
            'one byte past the floor' => [intdiv(256 * $mb, 3) + 1, true],
            // The measured incident, which is the run this line exists to be read on.
            'the report that broke it' => [260 * $mb, true],
        ];
    }

    public function testAMemoryLimitParsesToBytesByItsSuffix(): void
    {
        self::assertSame(134217728, MutantSnapshot::parseMemoryLimit('128M'));
        self::assertSame(134217728, MutantSnapshot::parseMemoryLimit('134217728'));
        self::assertSame(1024, MutantSnapshot::parseMemoryLimit('1K'));
        self::assertSame(1073741824, MutantSnapshot::parseMemoryLimit('1g'));
        self::assertSame(0, MutantSnapshot::parseMemoryLimit('0'));
        self::assertSame(134217728, MutantSnapshot::parseMemoryLimit('  128M  '), 'padded by an ini file');
        self::assertNull(MutantSnapshot::parseMemoryLimit('-1'), 'unlimited');
        self::assertNull(MutantSnapshot::parseMemoryLimit(''), 'empty');
        self::assertNull(MutantSnapshot::parseMemoryLimit('12MB'), 'not a memory_limit spelling');
        self::assertNull(MutantSnapshot::parseMemoryLimit('about 128M'), 'the number must be the WHOLE value');
    }

    // helpers for the snapshot half

    /**
     * @return array<string,MutantRecord>
     */
    private static function parseFixture(string $name): array
    {
        return MutantSnapshot::parseInfectionJson(self::fixture($name), '/tree')['mutants'];
    }

    /**
     * The before/after pair the four-bucket tests share.
     */
    private static function compareFixtures(): MutantComparison
    {
        $before = self::snapshotFromFixture('before', 'mutants-before.json');
        $after  = self::snapshotFromFixture('after', 'mutants-after.json');

        return MutantComparison::of($before, $after);
    }

    private static function snapshotFromFixture(string $label, string $name): MutantSnapshot
    {
        ['stats' => $stats, 'mutants' => $mutants] = MutantSnapshot::parseInfectionJson(
            self::fixture($name),
            '/tree',
        );

        return new MutantSnapshot(
            $label,
            '2026-09-02T10:00:00+00:00',
            '/tree',
            ['src/Demo'],
            12,
            'abc123',
            'claude/x',
            0,
            $stats,
            $mutants,
        );
    }

    /**
     * @param  list<MutantRecord>     $mutants
     * @param  array<string,int>      $stats
     * @param  list<string>           $targets
     */
    private static function snapshot(
        string $label,
        array $mutants,
        array $stats = [],
        array $targets = ['src'],
        string $head = 'abc123',
        string $capturedAt = '2026-09-02T10:00:00+00:00',
    ): MutantSnapshot {
        $keyed = [];
        foreach ($mutants as $mutant) {
            $keyed[MutateResolve::uniqueKey($keyed, $mutant)] = $mutant;
        }

        return new MutantSnapshot(
            $label,
            $capturedAt,
            '/tree',
            $targets,
            12,
            $head,
            'claude/x',
            0,
            $stats + ['totalMutantsCount' => count($mutants), 'timeOutCount' => 0, 'escapedCount' => 0],
            $keyed,
        );
    }

    /**
     * An Infection report with every list present and empty. The shape a hand-built one has
     * to have, since a missing list is refused.
     *
     * @return array{
     *     stats: array<string,float|int>,
     *     escaped: list<mixed>,
     *     timeouted: list<mixed>,
     *     killed: list<mixed>,
     *     killedByStaticAnalysis: list<mixed>,
     *     errored: list<mixed>,
     *     syntaxErrors: list<mixed>,
     *     uncovered: list<mixed>,
     *     ignored: list<mixed>
     * }
     */
    private static function emptyReport(): array
    {
        return [
            'stats' => [
                'totalMutantsCount'           => 0,
                'killedCount'                 => 0,
                'killedByStaticAnalysisCount' => 0,
                'notCoveredCount'             => 0,
                'escapedCount'                => 0,
                'errorCount'                  => 0,
                'syntaxErrorCount'            => 0,
                'skippedCount'                => 0,
                'ignoredCount'                => 0,
                'timeOutCount'                => 0,
                'msi'                         => 0.0,
                'mutationCodeCoverage'        => 0.0,
                'coveredCodeMsi'              => 0.0,
            ],
            'escaped'                => [],
            'timeouted'              => [],
            'killed'                 => [],
            'killedByStaticAnalysis' => [],
            'errored'                => [],
            'syntaxErrors'           => [],
            'uncovered'              => [],
            'ignored'                => [],
        ];
    }

    // VOID kills: a "kill" in which no test ever ran (trap 20)

    /**
     * The four messages sebastian/cli-parser can print. Each is PHPUnit declining a command
     * line. It exits non-zero having run nothing, and Infection reads non-zero as a kill.
     *
     * @return array<string,array{string}>
     */
    public static function startupRefusalProvider(): array
    {
        return [
            'the measured one'   => ['Required argument for option "--filter" is missing'],
            'unknown option'     => ['Unknown option "--filtr"'],
            'unknown, with hint' => ['Unknown option "--filtr". Most similar options are --filter'],
            'ambiguous'          => ['Option "--f" is ambiguous. Similar options are: --filter, --fail'],
            'argument refused'   => ['Option "--filter" does not allow an argument'],
        ];
    }

    #[DataProvider('startupRefusalProvider')]
    public function testAPhpUnitThatRefusedItsCommandLineIsVoid(string $refusal): void
    {
        self::assertTrue(MutateResolve::isVoidTestRun(
            "PHPUnit 13.3.2 by Sebastian Bergmann and contributors.\n\n" . $refusal,
        ));
    }

    /**
     *  Void shape 2: the process never started, so it printed nothing. Infection captures the
     * mutant process's stdout and stderr, and PHPUnit prints its banner before it does anything
     * else. So an empty output is not a quiet test run, it is the absence of a run.
     *
     * Measured rather than reasoned: the same target had 148 empty-output kills unpatched
     * and 0 patched (and 0 on Linux), while the genuine crashes below rose 7 . 13, because
     * mutants that had been scored kills without running finally ran.
     */
    public function testAKillThatPrintedNothingAtAllIsVoid(): void
    {
        self::assertTrue(MutateResolve::isVoidTestRun(''));
    }

    /**
     *  And the cell that must NOT be voided: a mutant that killed the interpreter is killed.
     * It is distinguishable because it comes WITH output. PHPUnit got far enough to say so.
     *
     * @return array<string,array{string}>
     */
    public static function genuineKillWithoutATestLineProvider(): array
    {
        return [
            'the interpreter died' => [
                "PHPUnit 13.3.2 by Sebastian Bergmann and contributors.\n\nRuntime:       PHP 8.5.7\n\n"
                . 'Fatal error: Premature end of PHP process when running Tests\Unit\X::testY.',
            ],
            'a banner and no more' => ["PHPUnit 13.3.2 by Sebastian Bergmann and contributors.\n\nRuntime: PHP 8.5.7\n"],
        ];
    }

    #[DataProvider('genuineKillWithoutATestLineProvider')]
    public function testAKillWithNoTestLineButNoRefusalIsNotVoid(string $output): void
    {
        self::assertFalse(MutateResolve::isVoidTestRun($output));
    }

    public function testAnOrdinaryKillIsNotVoid(): void
    {
        self::assertFalse(MutateResolve::isVoidTestRun(
            "PHPUnit 13.3.2 by Sebastian Bergmann and contributors.\n\nF\n\n"
            . 'Tests: 27, Assertions: 27, Failures: 27.',
        ));
    }

    /**
     * Belt and braces: an output carrying BOTH a refusal and a completed run is left alone.
     * Voiding it would throw away a verdict the run actually reached.
     */
    public function testAnOutputThatBothRefusedAndRanIsNotVoid(): void
    {
        self::assertFalse(MutateResolve::isVoidTestRun(
            "PHPUnit 13.3.2 by Sebastian Bergmann and contributors.\n\n"
            . "Unknown option \"--x\"\n\nOK (5 tests, 16 assertions)",
        ));
    }

    // void shape 3: every test ran, and passed

    /**
     * The PHPUnit header every shape-3 output opens with. Real, from a Debian 13 lab clone;
     * only the tmp path is shortened.
     */
    private const string PHPUNIT_HEADER = "PHPUnit 13.3.2 by Sebastian Bergmann and contributors.\n\n"
        . "Runtime:       PHP 8.5.10\nConfiguration: /tree/phpunitConfiguration.aaa.infection.xml\n\n";

    /**
     *  Trap 24, and the reason it is a void and not a kill. This is the captured stdout of
     * `SubFixerOptions.php:147:IncrementInteger` on the Linux run of 2026-09-03: 358 of 358
     * tests ran, every one passed, and the output simply stops. `Tests\Support\DataRoot\
     * FailOnStrayDataRootSubscriber::notify()` called `exit(1)` from PHPUnit's
     * `ExecutionFinished` event. After the last test, before the summary printer. And wrote
     * its report to STDERR, which Infection does not keep. So nothing in what WAS kept says
     * the tests passed, and Infection's `testsPass()` needs to read `OK (` to call a mutant
     * escaped. The mutant escaped; it was scored a kill.
     */
    public function testARunThatPassedEveryTestAndPrintedNoSummaryIsVoid(): void
    {
        self::assertTrue(MutateResolve::isVoidTestRun(
            self::PHPUNIT_HEADER
            . "...............................................................  63 / 358 ( 17%)\n"
            . "............................................................... 126 / 358 ( 35%)\n"
            . "............................................................... 189 / 358 ( 52%)\n"
            . "............................................................... 252 / 358 ( 70%)\n"
            . "............................................................... 315 / 358 ( 83%)\n"
            . '...........................................                     358 / 358 (100%)',
        ));
    }

    /**
     *  THE GUARD THAT KEEPS THIS OFF A REAL KILL, and the one case that proves it is needed:
     * a completed progress line is NOT enough. This is
     * `SubFixerArgvParser.php:105:TrueValue` from the same run. One covering test, it FAILED,
     * and the run reached `1 / 1 (100%)` all the same. Voiding on "reached 100% with no
     * summary" alone would throw away a mutant the suite genuinely caught. The predicate is
     * "the progress region contains no LETTER", and the `F` is the letter.
     */
    public function testARunThatReachedTheEndWithAFailingTestIsAKillNotAVoid(): void
    {
        self::assertFalse(MutateResolve::isVoidTestRun(
            self::PHPUNIT_HEADER
            . 'F                                                                   1 / 1 (100%)',
        ));
    }

    /**
     * The other half of the same claim: the stream must have REACHED the end. A process that
     * died at 52% ran no complete suite, so nothing in it says the mutant escaped either. It
     * is a kill this tool has no grounds to overturn.
     */
    public function testAnAllPassingRunThatStoppedMidSuiteIsNotVoid(): void
    {
        self::assertFalse(MutateResolve::isVoidTestRun(
            self::PHPUNIT_HEADER
            . "...............................................................  63 / 358 ( 17%)\n"
            . '............................................................... 189 / 358 ( 52%)',
        ));
    }

    /**
     * Shape 3 is anchored to PHPUnit's own `Configuration:` header, which is what says a
     * PHPUnit really started and where its progress begins. Without that line there is no
     * progress region to read, and a tail that merely LOOKS like one must not be believed.
     * otherwise the shape would start swallowing output this tool has never seen.
     *
     * @return array<string,array{string}>
     */
    public static function noProgressRegionProvider(): array
    {
        return [
            // Against `isTruncatedPassingRun:1390 ReturnRemoval`: with the early return gone
            // the offset search falls back to the first newline in the output, and this
            // shape (a progress region with no `Configuration:` line above it, which is
            // what `--no-configuration` prints) would read as a complete passing run.
            'no header, but a line above it' => ["Runtime:       PHP 8.5.10\n"
                . '.....                                                               5 / 5 (100%)'],
            'no header at all'      => ['.....                                    5 / 5 (100%)'],
            'a banner and no more'  => ["PHPUnit 13.3.2 by Sebastian Bergmann and contributors.\n\nRuntime: PHP 8.5.10\n"],
            'header, nothing after' => ["PHPUnit 13.3.2\n\nConfiguration: /tree/x.xml"],
            'header, empty after'   => ["PHPUnit 13.3.2\n\nConfiguration: /tree/x.xml\n\n   \n"],
        ];
    }

    #[DataProvider('noProgressRegionProvider')]
    public function testAnOutputWithNoPhpUnitProgressRegionIsNotVoidByShapeThree(string $output): void
    {
        self::assertFalse(MutateResolve::isTruncatedPassingRun($output));
    }

    /**
     * And the ordinary end of a passing run, which shape 3 must never touch: the summary IS
     * there, so Infection read it, so the mutant was already scored ESCAPED and never reaches
     * this predicate at all.
     */
    public function testACompletedPassingRunWithItsSummaryIsNotVoid(): void
    {
        self::assertFalse(MutateResolve::isVoidTestRun(
            self::PHPUNIT_HEADER
            . ".....                                                               5 / 5 (100%)\n\n"
            . "Time: 00:00.004, Memory: 26.00 MB\n\nOK (5 tests, 12 assertions)",
        ));
    }

    /**
     *  VOID SHAPE 4. Trap 24 with its cause in hand.
     *
     * The stray-data-root guard now prints its report to STDOUT, which Infection keeps, so
     * the captured output of one of these kills names the offending test instead of simply
     * stopping mid-line. This is the same ending shape 3 infers, said out loud.
     *
     * It is also why the two changes had to land together: shape 3's predicate is "the
     * progress region contains NO LETTER", and this report puts several hundred letters
     * into exactly that region. Moving the message to stdout without this shape would have
     * quietly turned every one of these voids back into a scored kill.
     */
    public function testARunEndedByTheStrayDataRootGuardIsVoidAndSaysWhy(): void
    {
        $output = self::PHPUNIT_HEADER
            . "...............................................................  63 / 358 ( 17%)\n"
            . "...........................................                     358 / 358 (100%)\n"
            . "\nSTRAY DATA ROOT — this test run created /home/lab/scripts/data\n"
            . "\n  Created by:\n"
            . "    - Tests\\Unit\\MediaProcessing\\Subtitles\\Fixing\\SrtFileTest::testProcess\n"
            . "\n  Contents: config.json, databases, logs, runtime\n";

        self::assertTrue(MutateResolve::isVoidTestRun($output));
        self::assertTrue(MutateResolve::carriesStrayDataRootReport($output));

        // And shape 3 no longer recognizes it, which is the point of adding shape 4.
        self::assertFalse(MutateResolve::isTruncatedPassingRun($output));
    }

    /**
     *  THE GUARD THAT KEEPS SHAPE 4 OFF A REAL KILL, and it is the same one shape 1 needs.
     * `StrayDataRootWatchTest` asserts this message verbatim, so a mutant of the report puts
     * the banner into a FAILING test's diff. Output that carries the phrase and a perfectly
     * ordinary summary. When the guard actually fires there is no summary, because it exits
     * before the printer; that second clause is the whole difference.
     */
    public function testAFailingTestThatMerelyQuotesTheGuardsBannerIsAKillNotAVoid(): void
    {
        $output = self::PHPUNIT_HEADER
            . "F                                                                   1 / 1 (100%)\n"
            . "\nThere was 1 failure:\n\n1) Tests\\Unit\\Support\\DataRoot\\StrayDataRootWatchTest::testMessage\n"
            . "Failed asserting that two strings are equal.\n"
            . "--- Expected\n+++ Actual\n"
            . "-STRAY DATA ROOT — this test run created /tree/data\n"
            . "+STRAY DATA ROOT — this test run created /tree/dat\n"
            . "\nFAILURES!\nTests: 1, Assertions: 1, Failures: 1.\n";

        self::assertFalse(MutateResolve::carriesStrayDataRootReport($output));
        self::assertFalse(MutateResolve::isVoidTestRun($output));
    }

    /**
     * Against `carriesStrayDataRootReport`'s line anchor: the banner is recognized at the
     * start of a line, not anywhere in the stream. Prose that mentions the guard. A test
     * name, a comment echoed by a data provider is not a guard that fired.
     */
    public function testTheBannerIsOnlyRecognizedAtTheStartOfALine(): void
    {
        self::assertFalse(MutateResolve::carriesStrayDataRootReport(
            self::PHPUNIT_HEADER
            . "..                                                                  2 / 2 (100%)\n"
            . 'the report said STRAY DATA ROOT — this test run created /tree/data',
        ));
    }

    /**
     * Against `isTruncatedPassingRun:1399 IncrementInteger`. The `+ 1` that steps past the
     * header line's own newline. At `+ 2` the FIRST character of the progress is dropped, and
     * a run whose very first test failed then reads as a clean sweep. Real PHPUnit pads that
     * position with a blank line, which is exactly why the predicate must not lean on the
     * padding: one character of banner drift and every `F`-on-the-first-test kill goes void.
     */
    public function testTheFirstCharacterOfTheProgressIsRead(): void
    {
        self::assertFalse(MutateResolve::isTruncatedPassingRun(
            "PHPUnit 13.3.2 by Sebastian Bergmann and contributors.\n"
            . "Configuration: /tree/phpunitConfiguration.aaa.infection.xml\n"
            . 'F                                                                   1 / 1 (100%)',
        ));
    }

    /**
     * Against `isTruncatedPassingRun:1399 UnwrapTrim`. The final-progress-line check is
     * anchored to the end of the region, and `$` tolerates exactly one trailing newline. So an
     * output that ends with a blank line, which is an ordinary way for a captured stream to
     * end, stops matching the moment the `trim()` goes.
     */
    public function testAProgressRegionWithTrailingBlankLinesStillReadsAsComplete(): void
    {
        self::assertTrue(MutateResolve::isTruncatedPassingRun(
            self::PHPUNIT_HEADER
            . ".....                                                               5 / 5 (100%)\n\n",
        ));
    }

    /**
     *  Against `isTruncatedPassingRun:1403 PregMatchRemoveDollar`, and the single most
     * important thing this predicate must not do. Un-anchor the "no letters" check and it only
     * looks at the START of the progress. So a run that printed dots, then a PHP warning, then
     * more dots to 100% would be voided with the warning still in it. The whole safety argument
     * is that PHPUnit and PHP say why they stopped IN WORDS, and a word anywhere in the region
     * is enough to disqualify it.
     */
    public function testAWarningPrintedMidRunIsNotVoidedAwayByATrailingHundredPercent(): void
    {
        self::assertFalse(MutateResolve::isTruncatedPassingRun(
            self::PHPUNIT_HEADER
            . "...............................................................  63 / 358 ( 17%)\n"
            . "PHP Warning:  opendir(/tree/data): Failed to open directory in /tree/src/Demo.php on line 5\n"
            . '............................................................... 358 / 358 (100%)',
        ));
    }

    /**
     * Against `isTruncatedPassingRun:1409 PregMatchRemoveDollar`. It is the LAST line that says
     * the run reached its end; a `(100%)` with more progress printed after it is some earlier
     * suite finishing, and the process still died before the summary of the one that mattered.
     */
    public function testAHundredPercentThatIsNotTheLastThingPrintedIsNotTheEndOfTheRun(): void
    {
        self::assertFalse(MutateResolve::isTruncatedPassingRun(
            self::PHPUNIT_HEADER
            . ".....                                                               5 / 5 (100%)\n"
            . '...............................................................  63 / 358 ( 17%)',
        ));
    }

    /**
     * The whole discrimination, through the JSON reader, off one recorded run. Both kills in
     * this fixture reached `(100%)`; only one of them ever said how it went.
     */
    public function testTheJsonReaderVoidsOnlyTheTruncatedPassingKill(): void
    {
        self::assertSame(
            [
                'src/Demo/SubFixerOptions.php:150'    => 'escaped',
                'src/Demo/SubFixerOptions.php:147'    => 'void',
                'src/Demo/SubFixerArgvParser.php:105' => 'killed',
                'src/Demo/SubFixerOptions.php:148'    => 'killed',
            ],
            self::statusesByName('mutants-truncated-passing-kills.json'),
            'the all-passing run that reached 100% is void; the failing one and the half-run one are kills',
        );
    }

    /**
     * The whole point of the status: it comes out of the report, not out of a count. All four
     * shapes of a killed entry go through the reader together, because telling them apart is
     * the only thing that makes the kill count mean anything.
     */
    public function testTheJsonReaderRelabelsBothVoidShapesAndLeavesTheRealKillsAlone(): void
    {
        self::assertSame(
            [
                'src/Demo/SrtLine.php:333'               => 'escaped',
                'src/Demo/SrtLine.php:333#2'             => 'killed',
                'src/Demo/ConsoleReportPrinter.php:118'  => 'void',
                'src/Demo/ConsoleReportPrinter.php:140'  => 'void',
                'src/Demo/BreakLines.php:65'             => 'void',
                'src/Demo/SplitLines.php:77'             => 'killed',
            ],
            self::statusesByName('mutants-void-kills.json'),
            'the two refusals and the silent one are void; the failing run and the fatal are kills',
        );
    }

    public function testAVoidMutantIsCountedByTheSnapshotAndNotByTheKilledList(): void
    {
        $snapshot = self::snapshotFromFixture('run', 'mutants-void-kills.json');

        self::assertSame(3, $snapshot->voidCount());
        self::assertCount(2, $snapshot->withStatus('killed'));
        self::assertCount(1, $snapshot->withStatus('escaped'));
    }

    /**
     *  The headline number. `summary.log` says 3,471 killed and cannot say that 1,086 of them
     * ran nothing, so the kill count is printed net of the void ones with the subtraction shown.
     */
    public function testTheSummarySubtractsVoidKillsAndSaysSo(): void
    {
        $report = implode("\n", MutateResolve::summaryLines(
            new MutateSummary(4375, 3471, 0, 0, 0, 904, 0, 0, 0, 0, []),
            1086,
        ));

        self::assertStringContainsString('1086 KILLS ARE VOID', $report);
        self::assertStringContainsString('PHPUnit reached no verdict on them', $report);
        self::assertStringContainsString('traps 20 and 24', $report);
        self::assertStringContainsString('904 escaped, 2385 killed (1086 void kills subtracted)', $report);
    }

    /**
     *  Zero is a RESULT and it is printed. Saying nothing left the reader unable to tell a run
     * whose void kills were counted and came to none from a run in which nobody counted them.
     * and the second is exactly the run whose kill count should not be trusted.
     */
    public function testTheSummarySaysZeroOutLoudWhenNoKillIsVoid(): void
    {
        $report = implode("\n", MutateResolve::summaryLines(
            new MutateSummary(10, 8, 0, 0, 0, 2, 0, 0, 0, 0, []),
            0,
        ));

        self::assertStringContainsString('mutate: 0 kills are VOID.', $report);
        self::assertStringNotContainsString('KILLS ARE VOID', $report);
        self::assertStringNotContainsString('subtracted', $report);
        self::assertStringContainsString('2 escaped, 8 killed,', $report);
    }

    /**
     * The third answer. Without a JSON report nothing counted the void kills, so the kill count
     * on the next line is Infection's own. Claiming zero over it would be the fabrication the
     * line exists to prevent.
     */
    public function testAnAbsentJsonReportSaysVoidKillsWereNotCheckedRatherThanZero(): void
    {
        $report = implode("\n", MutateResolve::summaryLines(
            new MutateSummary(10, 8, 0, 0, 0, 2, 0, 0, 0, 0, []),
        ));

        self::assertStringContainsString('NOT CHECKED', $report);
        self::assertStringNotContainsString('0 kills are VOID', $report);
        self::assertStringContainsString('2 escaped, 8 killed,', $report);
    }

    /**
     * The verdict is printed ABOVE the score in every one of its three forms. A reader who
     * stops at the summary line has already passed it.
     */
    public function testTheVoidVerdictIsPrintedAboveTheScoreInEveryForm(): void
    {
        $summary = new MutateSummary(10, 8, 0, 0, 0, 2, 0, 0, 0, 0, []);

        foreach ([null, 0, 3] as $void) {
            $lines = MutateResolve::summaryLines($summary, $void);

            $verdict = self::firstLineMatching($lines, 'VOID');
            $score   = self::firstLineMatching($lines, 'escaped,');

            self::assertLessThan(
                $score,
                $verdict,
                'the VOID verdict is missing or below the score for ' . var_export($void, true),
            );
        }
    }

    /**
     * End to end from a real report shape: a run in which every kill ran a test reaches the zero
     * line through MutantSnapshot::voidCount(), not through a hand-passed 0.
     */
    public function testAReportWhoseKillsAllRanATestReportsZeroVoidKills(): void
    {
        $snapshot = self::snapshotFromFixture('run', 'mutants-no-void-kills.json');

        self::assertSame(0, $snapshot->voidCount());
        self::assertCount(3, $snapshot->withStatus('killed'));

        $report = implode("\n", MutateResolve::summaryLines(
            new MutateSummary(4, 3, 0, 0, 0, 1, 0, 0, 0, 0, []),
            $snapshot->voidCount(),
        ));

        self::assertStringContainsString('mutate: 0 kills are VOID.', $report);
        self::assertStringContainsString('1 escaped, 3 killed,', $report);
    }

    /**
     * @param list<string> $lines
     */
    private static function firstLineMatching(array $lines, string $needle): int
    {
        foreach ($lines as $index => $line) {
            if (str_contains($line, $needle)) {
                return $index;
            }
        }

        return PHP_INT_MAX;
    }

    // VOID in a comparison: a verdict neither side can supply

    /**
     * A mutant the BASELINE scored void, escaping now, is not a regression: the baseline never
     * ran a test for it. Stored as one, it would exit 1 off a tree nobody touched.
     */
    public function testAMutantVoidBeforeAndEscapingNowIsUnreadableRatherThanARegression(): void
    {
        $result = self::compareVoid('void', 'escaped');

        self::assertSame([], $result->newlyEscaped);
        self::assertCount(1, $result->unreadable);
        self::assertStringContainsString('cannot be called a regression', $result->unreadable[0]);
        self::assertSame(0, $result->exitCode());
    }

    /**
     * And the flattering direction: a mutant that escaped before and is "killed" now by a
     * PHPUnit that refused its command line is not a kill any test may claim.
     */
    public function testAMutantEscapedBeforeAndVoidNowIsUnreadableRatherThanAKill(): void
    {
        $result = self::compareVoid('escaped', 'void');

        self::assertSame([], $result->newlyKilled);
        self::assertCount(1, $result->unreadable);
        self::assertStringContainsString('cannot be called a kill', $result->unreadable[0]);
    }

    /**
     * The same pairing when the line moved. The branch that reads the OTHER index.
     */
    public function testAVoidVerdictIsUnreadableAcrossAMovedLineToo(): void
    {
        $before = self::snapshot('before', [new MutantRecord('src/A.php', 10, 'Plus', 'aaa', 'void', '+1')]);
        $after  = self::snapshot('after', [new MutantRecord('src/A.php', 14, 'Plus', 'aaa', 'escaped', '+1')]);

        $result = MutantComparison::of($before, $after);

        self::assertSame([], $result->newlyEscaped);
        self::assertCount(1, $result->unreadable);
        self::assertStringContainsString('VOID at line 10', $result->unreadable[0]);
    }

    public function testAComparisonNamesTheVoidCountOnEitherSideEvenWithNoOverlap(): void
    {
        $before = self::snapshot('before', [new MutantRecord('src/A.php', 10, 'Plus', 'aaa', 'void', '+1')]);
        $after  = self::snapshot('after', [new MutantRecord('src/A.php', 10, 'Plus', 'bbb', 'escaped', '+2')]);

        $notes = implode("\n", MutantComparison::of($before, $after)->notes);

        self::assertStringContainsString("the before run 'before' holds 1 VOID kill(s)", $notes);
        self::assertStringNotContainsString("the after run", $notes);
    }

    public function testTheComparisonReportPrintsTheUnreadableBucketAndTheVoidColumn(): void
    {
        $before = self::snapshot('before', [new MutantRecord('src/A.php', 10, 'Plus', 'aaa', 'void', '+1')]);
        $after  = self::snapshot('after', [new MutantRecord('src/A.php', 10, 'Plus', 'aaa', 'escaped', '+1')]);

        $report = implode("\n", MutateResolve::comparisonLines(
            $before,
            $after,
            MutantComparison::of($before, $after),
        ));

        self::assertStringContainsString('VOID 1', $report);
        self::assertStringContainsString('UNREADABLE', $report);
        self::assertStringContainsString('have NO verdict on one side (VOID)', $report);
    }

    // naming a mutant: the `+` line that tells two of them apart

    /**
     *  The correction to trap 19. `SrtLine.php:333` holds two `LogicalOr` mutants. The two
     * `||` of one condition. And `file:line:mutator` names them identically, so a round reads
     * one finding twice. The replacement text is what separates them.
     */
    public function testTwoMutantsOfOneMutatorOnOneLineDescribeDifferently(): void
    {
        $names = [];

        foreach (self::parseFixture('mutants-void-kills.json') as $mutant) {
            if ($mutant->file === 'src/Demo/SrtLine.php') {
                $names[] = $mutant->describe();
            }
        }

        self::assertCount(2, $names);
        self::assertNotSame($names[0], $names[1], 'the two || of line 333 must not print as one entry');
        self::assertStringContainsString('if ($a || $b && $c) {', $names[0]);
        self::assertStringContainsString('if ($a && $b || $c) {', $names[1]);
    }

    public function testAVerdictNoteSitsBeforeTheReplacementSoNeitherReadsAsTheOther(): void
    {
        $record = new MutantRecord('src/A.php', 7, 'Plus', 'sha', 'escaped', 'return $a - $b;');

        self::assertSame('src/A.php:7:Plus (now killed)  +  return $a - $b;', $record->describe('(now killed)'));
        self::assertSame('src/A.php:7:Plus  +  return $a - $b;', $record->describe());
    }

    /**
     * A removal mutant adds no line, so it prints its name alone, which is the honest record:
     * removals really are indistinguishable by replacement text.
     */
    public function testARemovalMutantDescribesWithoutAReplacement(): void
    {
        self::assertSame('', MutateResolve::mutantReplacement("@@ @@\n-        return \$a;\n"));
        self::assertSame(
            'src/A.php:7:ReturnRemoval',
            (new MutantRecord('src/A.php', 7, 'ReturnRemoval', 'sha', 'escaped'))->describe(),
        );
    }

    public function testALongReplacementIsTruncatedToOneReadableLine(): void
    {
        $long = MutateResolve::mutantReplacement("@@ @@\n+" . str_repeat('x', 200) . "\n");

        self::assertSame(MUTATE_REPLACEMENT_WIDTH, mb_strlen($long));
        self::assertStringEndsWith('…', $long);
    }

    /**
     *  MEASURED on the first real run, and it cost the whole snapshot. Truncating at 72 BYTES
     * landed inside a multi-byte sequence in one of 4,375 mutants, and `json_encode()` refuses
     * the entire document for a single malformed string. So a four-minute run stored nothing,
     * from what looked like a formatting decision.
     */
    public function testALongReplacementIsNeverCutInsideAMultiByteCharacter(): void
    {
        $wide = MutateResolve::mutantReplacement(
            "@@ @@\n+" . str_repeat('é', MUTATE_REPLACEMENT_WIDTH + 20) . "\n",
        );

        self::assertTrue(mb_check_encoding($wide, 'UTF-8'), 'the cut fell inside a character');
        self::assertIsString(json_encode([$wide]));
        self::assertSame(MUTATE_REPLACEMENT_WIDTH, mb_strlen($wide));
    }

    /**
     * And a source file that is not UTF-8 in the first place. This repo keeps cp1252 and
     * mixed-encoding fixtures on purpose. Degrades to a substitute rather than to no snapshot.
     */
    public function testAReplacementFromNonUtf8SourceIsStillEncodable(): void
    {
        $raw = MutateResolve::mutantReplacement("@@ @@\n+\$x = 'caf\xe9';\n");

        self::assertTrue(mb_check_encoding($raw, 'UTF-8'));
        self::assertIsString(json_encode([$raw]));
    }

    /**
     * The whole point, end to end: every record of a real report must survive `json_encode()`,
     * because a snapshot is JSON and one bad string refuses all of it.
     */
    public function testEveryRecordOfAFixtureReportEncodesAsJson(): void
    {
        foreach (['mutants-before.json', 'mutants-after.json', 'mutants-void-kills.json'] as $fixture) {
            $rows = array_map(
                static fn(MutantRecord $record): array => $record->toArray(),
                self::parseFixture($fixture),
            );

            self::assertIsString(json_encode($rows), $fixture . ' produced a record JSON refuses');
        }
    }

    /**
     * Written against `mutantReplacement:1376 MBString` (`mb_strlen` -> `strlen`), which the
     * suite let through: the cut itself is `mb_substr`, so a byte-wise *length* still produced
     * valid UTF-8 and every earlier test passed. What it breaks is the THRESHOLD. A short
     * accented line counts double and gets truncated for no reason.
     */
    public function testAShortMultiByteReplacementIsNotTruncatedByItsBYTELength(): void
    {
        $forty = str_repeat('é', 40);

        self::assertSame($forty, MutateResolve::mutantReplacement("@@ @@\n+" . $forty . "\n"));
    }

    /** Against `mutantReplacement:1376 GreaterThan` (`>` -> `>=`): the boundary is not truncated. */
    public function testAReplacementOfExactlyTheWidthIsKeptWhole(): void
    {
        $exact = str_repeat('x', MUTATE_REPLACEMENT_WIDTH);

        self::assertSame($exact, MutateResolve::mutantReplacement("@@ @@\n+" . $exact . "\n"));
    }

    /** Against `mutantReplacement:1377 IncrementInteger` (`mb_substr(…, 0, …)` -> `1`). */
    public function testATruncatedReplacementKeepsItsFirstCharacter(): void
    {
        $long = MutateResolve::mutantReplacement("@@ @@\n+return " . str_repeat('x', 200) . ";\n");

        self::assertStringStartsWith('return xxx', $long);
    }

    /**
     * Against `isVoidTestRun:1225 PregMatchRemoveCaret`. The `^` on the "a test ran" check.
     * PHPUnit echoes the option it refused, and an option name can contain `OK`, so without the
     * anchor the refusal reads as evidence that a test ran and the void kill goes uncounted.
     */
    public function testTheRanCheckOnlyBelievesAMarkerAtTheStartOfALine(): void
    {
        self::assertTrue(MutateResolve::isVoidTestRun(
            "PHPUnit 13.3.2 by Sebastian Bergmann and contributors.\n\n"
            . 'Unknown option "--stop-on-failure-OK"',
        ));
    }

    /** Against `addedLines:1331 PublicVisibility`. It is part of this class's surface. */
    public function testTheAddedLinesOfADiffAreReadableOnTheirOwn(): void
    {
        self::assertSame(
            ['+one', '  two'],
            MutateResolve::addedLines("@@ @@\n-gone\n++one\n+++ not-a-line\n+  two\n context\n"),
        );
    }

    public function testAMultiLineReplacementCollapsesToOneLine(): void
    {
        self::assertSame(
            'if ($a) { return 1; }',
            MutateResolve::mutantReplacement("@@ @@\n+if (\$a) {\n+    return 1;\n+}\n"),
        );
    }

    // refusing to store a baseline whose kills are void

    public function testAVoidFreeRunIsNotRefused(): void
    {
        self::assertNull(MutateResolve::voidRefusal(0, 4375, 'before', ['src/Demo']));
    }

    public function testARunWithVoidKillsIsRefusedAsABaseline(): void
    {
        $refusal = (string) MutateResolve::voidRefusal(1086, 4375, 'before', ['src/MediaProcessing/Subtitles/Fixing']);

        self::assertStringContainsString('NO SNAPSHOT WAS WRITTEN', $refusal);
        self::assertStringContainsString('1086 of 4375', $refusal);
        self::assertStringContainsString('trap 20', $refusal);
        self::assertStringContainsString('--allow-void', $refusal);
        self::assertStringContainsString('src/MediaProcessing/Subtitles/Fixing', $refusal);
    }

    public function testAllowVoidIsAcceptedOnACaptureAndCarried(): void
    {
        $invocation = MutateResolve::parseArguments(['--capture=unpatched', '--allow-void', 'src/Demo']);

        self::assertTrue($invocation->allowVoid);
        self::assertSame('unpatched', $invocation->captureLabel);
    }

    public function testAllowVoidWithoutACaptureIsRefused(): void
    {
        $this->expectException(MutateUsageException::class);
        $this->expectExceptionMessageMatches('/--allow-void only means something with --capture/');

        MutateResolve::parseArguments(['--allow-void', 'src/Demo']);
    }

    /**
     * Including on a `--compare`, which is the shape that returns before the capture guards.
     */
    public function testAllowVoidOnACompareIsRefused(): void
    {
        $this->expectException(MutateUsageException::class);
        $this->expectExceptionMessageMatches('/--allow-void only means something with --capture/');

        MutateResolve::parseArguments(['--compare', 'before', 'after', '--allow-void']);
    }

    // the tool's own escaped list, named unambiguously

    /**
     *  Infection's `escaped.log` is three sections deep (trap 11) and names a mutant by file
     * and line only (trap 19). This one is escapes and nothing else, each with what it wrote.
     */
    public function testTheEscapedListingHoldsOnlyEscapesAndNamesWhatEachWrote(): void
    {
        $listing = MutateResolve::escapedListing(self::parseFixture('mutants-void-kills.json'));

        self::assertSame(
            ['src/Demo/SrtLine.php:333:LogicalOr  +  if ($a || $b && $c) {'],
            $listing,
            'the void kills, the real kill and the fatal are all absent; the escape carries its + line',
        );
    }

    /**
     * Against `escapedListing:969 FunctionCallRemoval` (the `sort()`) and `:971 ArrayOneItem`
     * (return only the first). A listing that keeps Infection's own order is not diffable
     * between two runs, and one that keeps a single entry is worse than none.
     */
    public function testTheEscapedListingHoldsEveryEscapeInSortedOrder(): void
    {
        $listing = MutateResolve::escapedListing([
            'z' => new MutantRecord('src/Z.php', 9, 'Plus', 'z', 'escaped', 'return 2;'),
            'a' => new MutantRecord('src/A.php', 1, 'Minus', 'a', 'escaped', 'return 1;'),
            'm' => new MutantRecord('src/M.php', 5, 'Plus', 'm', 'killed', 'return 3;'),
        ]);

        self::assertSame(
            [
                'src/A.php:1:Minus  +  return 1;',
                'src/Z.php:9:Plus  +  return 2;',
            ],
            $listing,
        );
    }

    public function testTheEscapedListingIsEmptyWhenNothingEscaped(): void
    {
        self::assertSame([], MutateResolve::escapedListing([
            'src/A.php|1|Plus|a' => new MutantRecord('src/A.php', 1, 'Plus', 'a', 'killed', '+1'),
            'src/A.php|2|Plus|b' => new MutantRecord('src/A.php', 2, 'Plus', 'b', 'void', '+2'),
        ]));
    }

    /** @return list<array{list<string>, int|null, string|null}> */
    public static function optionsBeforeTargetCases(): array
    {
        return [
            [['-j', '1'], 1, null], [['--threads', '1'], 1, null],
            [['-j1'], 1, null], [['--threads=1'], 1, null],
            [['--test-framework-options', '--stop-on-failure'], null, '--stop-on-failure'],
            [['--test-framework-options=--stop-on-failure'], null, '--stop-on-failure'],
        ];
    }

    /**
     * Retains sources and subsequent options after consuming an option value.
     * @param list<string> $prefix
     */
    #[DataProvider('optionsBeforeTargetCases')]
    public function testRunOptionsDoNotStopArgumentParsing(array $prefix, ?int $threads, ?string $options): void
    {
        $invocation = MutateResolve::parseArguments(array_merge($prefix, ['tools/mutate-resolve.php', '--no-progress']));
        self::assertSame(['tools/mutate-resolve.php'], $invocation->paths);
        self::assertSame(['--no-progress'], $invocation->passthrough);
        self::assertSame($threads, $invocation->threads);
        self::assertSame($options, $invocation->testFrameworkOptions);
        self::assertFalse($invocation->allowMoved);
    }

    /** Carries capture controls without losing the following target. */
    public function testCaptureControlsContinueThroughTheTarget(): void
    {
        $invocation = MutateResolve::parseArguments([
            '--capture=after', '--overwrite', '--allow-void', '--tests=tests/Unit/Tools/SubcleanerScoringTest.php',
            '--snapshot-dir=var/local/captures', 'tools/subcleaner-scoring.php',
        ]);
        self::assertSame('after', $invocation->captureLabel);
        self::assertTrue($invocation->overwrite);
        self::assertTrue($invocation->allowVoid);
        self::assertSame(['tests/Unit/Tools/SubcleanerScoringTest.php'], $invocation->extraTests);
        self::assertSame('var/local/captures', $invocation->snapshotDir);
        self::assertSame(['tools/subcleaner-scoring.php'], $invocation->paths);
        self::assertFalse($invocation->allowMoved);
    }

    /** Consumes one space-form value and leaves the next argument available. */
    public function testSpaceFormValueAdvancesTheCursorOnce(): void
    {
        $index = 0;
        self::assertSame('value', MutateResolve::takeValue(['--option', 'value', 'target'], $index, '--option'));
        self::assertSame(1, $index);
        self::assertSame('value', MutateResolve::assertValue('value', '--option'));
        self::assertSame(1, MutateResolve::assertThreadCount('1', '-j'));
        self::assertSame('/scratch/file', MutateResolve::normalizePath('\\scratch\\file\\'));
        self::assertSame(['src', 'tests', 'tools'], MutateResolve::sourceRoots());
        self::assertSame('MutateResolve', MutateResolve::toolsClassName('mutate-resolve'));
        self::assertSame('--order-by=default --stop-on-failure tests/A.php', MutateResolve::testFrameworkOptions(['tests/A.php'], '  --stop-on-failure  '));
    }

    /** @return list<array{string}> */
    public static function integerCounterCases(): array
    {
        return array_map(static fn(string $name): array => [$name], [
            'totalMutantsCount', 'killedCount', 'killedByStaticAnalysisCount', 'notCoveredCount',
            'escapedCount', 'errorCount', 'syntaxErrorCount', 'skippedCount', 'ignoredCount', 'timeOutCount',
        ]);
    }

    /** Refuses a fractional value in each integer report counter. */
    #[DataProvider('integerCounterCases')]
    public function testEachIntegerCounterRefusesAFraction(string $counter): void
    {
        $report = self::emptyReport();
        $report['stats'][$counter] = 0.5;
        $this->expectException(MutateParseException::class);
        $this->expectExceptionMessage($counter);

        MutantSnapshot::parseInfectionJson((string) json_encode($report), '/tree');
    }

    /** @return list<array{string, mixed}> */
    public static function malformedMutatorFieldCases(): array
    {
        $cases = [];
        foreach (['mutatorName', 'originalFilePath', 'mutatedSourceCode'] as $field) {
            foreach ([null, '', 4] as $value) {
                $cases[] = [$field, $value];
            }
        }

        return $cases;
    }

    /** Refuses every unusable field that identifies an Infection mutant. */
    #[DataProvider('malformedMutatorFieldCases')]
    public function testMutatorIdentityFieldsMustBeNonemptyStrings(string $field, mixed $value): void
    {
        $entry = ['mutator' => [
            'mutatorName' => 'Plus', 'originalFilePath' => '/tree/src/A.php',
            'mutatedSourceCode' => 'changed', 'originalStartLine' => 1,
        ]];
        $entry['mutator'][$field] = $value;
        $this->expectException(MutateParseException::class);

        MutateResolve::mutantFromJson($entry, 'escaped', '/tree');
    }

    /** Preserves numeric counters and compacts only string metadata. */
    public function testSnapshotMetadataFiltersMixedValues(): void
    {
        self::assertSame(['second', 'first'], MutateResolve::snapshotStrings(['targets' => [5 => 'second', true, 3, 'first']], 'targets'));
        self::assertSame([], MutateResolve::snapshotStrings(['targets' => 'wrong'], 'targets'));
        self::assertSame(
            ['integer' => 7, 'fraction' => 1.5],
            MutateResolve::snapshotNumbers(['integer' => 7, 'fraction' => 1.5, 'numeric' => '7', 'flag' => true, 3 => 4, 'array' => []]),
        );
        self::assertSame('src/A.php', MutateResolve::relativePath('c:\\TREE\\src\\A.php', 'C:\\tree\\'));
        self::assertSame('C:/scratch', MutateResolve::snapshotDir('/tree', 'C:\\scratch\\'));
        self::assertSame('C:/tree/var/local/gate', MutateResolve::snapshotDir('C:\\tree\\'));
        self::assertSame('C:/scratch/run', MutateResolve::snapshotPath('/tree', 'C:\\scratch\\run'));
    }

    /** Infection's working files go under the system temp, one folder per tree, never into the checkout. */
    public function testInfectionWorksInAFolderOfItsTreeUnderTheSystemTemp(): void
    {
        $first = MutateResolve::infectionTempDir('S:\\Windows\\Temp\\', 'S:\\Worktrees\\feature');

        self::assertStringStartsWith('S:/Windows/Temp/tabularr-mutate/feature-', $first);
        self::assertSame($first, MutateResolve::infectionTempDir('S:/Windows/Temp', 's:/worktrees/FEATURE/'), 'One tree, however it is spelled.');
        self::assertNotSame($first, MutateResolve::infectionTempDir('S:/Windows/Temp', 'D:/other/feature'), 'Two trees with one folder name.');
    }

    /** An unchanged timeout ratio is not a claim of improvement. */
    public function testEqualAndLowerTimeoutRatiosAreNotInflated(): void
    {
        $before = self::snapshot('before', [], ['totalMutantsCount' => 100, 'timeOutCount' => 5]);
        self::assertFalse(MutateResolve::timeoutsInflated($before, self::snapshot('after', [], ['totalMutantsCount' => 200, 'timeOutCount' => 10])));
        self::assertFalse(MutateResolve::timeoutsInflated($before, self::snapshot('after', [], ['totalMutantsCount' => 100, 'timeOutCount' => 4])));
    }

    /** Adds both kill sources and subtracts only the counted VOID results. */
    public function testSummaryUsesBothKillSourcesAndCarriesUnknownCounters(): void
    {
        $summary = new MutateSummary(100, 30, 7, 0, 0, 30, 20, 0, 13, 0, ['Extra' => 4]);
        $lines = MutateResolve::summaryLines($summary, 3);
        self::assertContains('mutate: 30 escaped, 34 killed (3 void kills subtracted), 13 ignored, 0 not covered (of 100).', $lines);
        self::assertContains('mutate: summary.log also reported "Extra: 4".', $lines);
        self::assertStringContainsString('(20.0%)', $lines[0]);
    }

    /** Reads the numeric prefix independently from the optional memory unit. */
    public function testPaddedAndLowercaseMemoryLimitsKeepTheirMagnitude(): void
    {
        self::assertSame(128 * 1024 * 1024, MutantSnapshot::parseMemoryLimit(' 128m '));
        self::assertSame(1024, MutantSnapshot::parseMemoryLimit('1k'));
        self::assertSame(2 * 1024 * 1024 * 1024, MutantSnapshot::parseMemoryLimit('2g'));
    }

    /** Keeps every ambiguous signature while continuing beyond anchored mutants. */
    public function testAmbiguityCollectsMultipleIndependentSignatures(): void
    {
        $anchor = new MutantRecord('src/A.php', 1, 'Plus', 'anchor', 'killed');
        $snapshot = self::snapshot('before', [
            $anchor,
            new MutantRecord('src/A.php', 2, 'Plus', 'a', 'escaped'),
            new MutantRecord('src/A.php', 3, 'Plus', 'a', 'escaped'),
            new MutantRecord('src/A.php', 4, 'Plus', 'b', 'escaped'),
            new MutantRecord('src/A.php', 5, 'Plus', 'b', 'escaped'),
        ]);
        $anchored = [$anchor->key() => $anchor];
        self::assertSame(['src/A.php|Plus|a' => true, 'src/A.php|Plus|b' => true], $snapshot->ambiguousMovedKeys($anchored));
        self::assertSame([], $snapshot->movedIndex($anchored));
    }

    /** Rejects an uncovered list that is present but incomplete. */
    public function testNonemptyUncoveredListsMustMatchTheirCounter(): void
    {
        $this->expectException(MutateParseException::class);

        MutateResolve::assertListCount('uncovered', 1, ['notCoveredCount' => 2], 'notCoveredCount');
    }

    /** Rejects uppercase JSON labels before a snapshot path is built. */
    public function testUppercaseSnapshotExtensionsAreRefused(): void
    {
        $this->expectException(MutateUsageException::class);
        $this->expectExceptionMessage('Use `before` instead.');

        MutateResolve::assertLabel('before.JSON');
    }


    /** Trims counter labels and continues after unknown counters. */
    public function testSummaryPaddingAndUnknownLabelsDoNotHideLaterCounters(): void
    {
        $text = str_replace(':', ' : ', self::fixture('summary-clean.log'));
        $text = "Future : 3\n" . str_replace("\n", " \t\n  ", $text) . "\nLater : 4\n";
        $summary = MutateResolve::parseSummary($text);
        self::assertSame(26, $summary->total);
        self::assertSame(26, $summary->killedByTestFramework);
        self::assertSame(0, $summary->escaped);
        self::assertSame(['Future' => 3, 'Later' => 4], $summary->other);
    }

    // helpers

    /**
     * The status of every mutant in a fixture, keyed by `file:line` with the tool's own
     * collision suffix, so a fixture holding two mutants on one line stays legible.
     *
     * @return array<string,string>
     */
    private static function statusesByName(string $fixture): array
    {
        $seen = [];
        $out  = [];

        foreach (self::parseFixture($fixture) as $mutant) {
            $name = $mutant->file . ':' . $mutant->line;

            if (array_key_exists($name, $seen)) {
                $name .= '#' . ++$seen[$mutant->file . ':' . $mutant->line];
            } else {
                $seen[$name] = 1;
            }

            $out[$name] = $mutant->status;
        }

        return $out;
    }

    /**
     * One mutant, at one line, with the given status on each side.
     */
    private static function compareVoid(string $beforeStatus, string $afterStatus): MutantComparison
    {
        return MutantComparison::of(
            self::snapshot('before', [new MutantRecord('src/A.php', 10, 'Plus', 'aaa', $beforeStatus, '+1')]),
            self::snapshot('after', [new MutantRecord('src/A.php', 10, 'Plus', 'aaa', $afterStatus, '+1')]),
        );
    }


    private static function fixture(string $name): string
    {
        $path = __DIR__ . '/fixtures/mutate/' . $name;

        self::assertFileExists($path);

        return (string) file_get_contents($path);
    }

    /**
     * A summary with only the counters a test cares about set.
     */
    private static function summary(int $total = 0, int $timedOut = 0, int $escaped = 0, int $notCovered = 0): MutateSummary
    {
        return new MutateSummary($total, 0, 0, 0, 0, $escaped, $timedOut, 0, 0, $notCovered, []);
    }

    /**
     * A throwaway source tree: empty files at the given repo-relative paths.
     *
     * Built rather than committed. A fixture tree of fake `src/*.php` and `*Test.php`
     * files inside `tests/` would be swept up by the suite's own conventions checks.
     *
     * @param list<string> $paths
     */
    private function tree(array $paths): string
    {
        $root = $this->createTemporaryDirectory('mutate-resolve') . '/mutate-resolve';

        self::assertTrue(mkdir($root, 0o777, true), 'could not create ' . $root);

        $this->scratch[] = $root;

        foreach ($paths as $path) {
            $full = $root . '/' . $path;
            $directory = dirname($full);

            if (!is_dir($directory)) {
                self::assertTrue(mkdir($directory, 0o777, true), 'could not create ' . $directory);
            }

            self::assertNotFalse(file_put_contents($full, "<?php\n"), 'could not write ' . $full);
        }

        return str_replace('\\', '/', $root);
    }

    private static function removeTree(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        $entries = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($entries as $entry) {
            if (!$entry instanceof SplFileInfo) {
                continue;
            }

            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }

        rmdir($directory);
    }
}
