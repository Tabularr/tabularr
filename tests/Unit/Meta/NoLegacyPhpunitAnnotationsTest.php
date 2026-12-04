<?php

declare(strict_types=1);

namespace Tests\Unit\Meta;

use FilesystemIterator;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Keeps PHPUnit's doc-comment metadata out of the suite.
 *
 * PHPUnit 10.5 honors both the `@annotation` and `#[Attribute]` spellings; 11 drops the
 * annotations. Most of them fail loudly when ignored. A test with an unread
 * `@dataProvider` immediately errors on its missing arguments. Two do not:
 *
 *  - `@runTestsInSeparateProcesses` / `@preserveGlobalState`. The classes carrying them
 *    manipulate `$_SESSION`, headers and superglobals. Ignored, nothing errors: the tests
 *    start sharing one process, and whichever runs second inherits the first one's
 *    session. That surfaces as an unrelated test failing intermittently, days later.
 *  - `@doesNotPerformAssertions`. Ignored, the test becomes "risky" rather than failing,
 *    which is easy to scroll past in a green run.
 *
 * AuthGuardTest runs in 6.2s with the attributes, 6.2s with the old annotations, and
 * 1.9s with the isolation removed altogether. The attribute form is still spawning
 * processes.
 */
final class NoLegacyPhpunitAnnotationsTest extends TestCase
{
    /**
     * Metadata PHPUnit reads from doc-comments today and drops in 11. Each maps to the
     * attribute that replaces it, so the failure message can say what to write instead.
     *
     * @var array<string, string>
     */
    private const array REPLACEMENTS = [
        'dataProvider'                 => "#[DataProvider('name')]",
        'testWith'                     => '#[TestWith([...])]',
        'depends'                      => "#[Depends('testName')]",
        'group'                        => "#[Group('name')]",
        'covers'                       => "#[CoversClass(Foo::class)]",
        'coversNothing'                => '#[CoversNothing]',
        'uses'                         => '#[UsesClass(Foo::class)]',
        'doesNotPerformAssertions'     => '#[DoesNotPerformAssertions]',
        'runInSeparateProcess'         => '#[RunInSeparateProcess]',
        'runTestsInSeparateProcesses'  => '#[RunTestsInSeparateProcesses]',
        'preserveGlobalState'          => '#[PreserveGlobalState(false)]',
        'backupGlobals'                => '#[BackupGlobals(true)]',
        'backupStaticAttributes'       => '#[BackupStaticProperties(true)]',
        'requires'                     => '#[RequiresPhp(...)] / #[RequiresPhpExtension(...)]',
        'testdox'                      => "#[TestDox('...')]",
        'ticket'                       => "#[Ticket('...')]",
    ];

    /** A floor, so a broken scan cannot report the suite clean having read nothing. */
    private const int MINIMUM_TEST_FILES = 700;

    /**
     * Matches an annotation in either docblock spelling; `%s` takes the annotation name.
     *
     * The original pattern anchored on a continuation line (`^\s*\*`), so it read only the
     * multi-line form. And three one-line docblocks, opening delimiter and annotation on
     * the same line, sat in the suite the whole time this gate reported it clean. The
     * alternation on the opening delimiter is what catches those. Prose stays excluded on
     * both branches, which is the other half of the bargain: only whitespace may
     * stand between the delimiter and the `@`, so a sentence mentioning `@group` is not an
     * offense. That narrowness is deliberate. A gate that flags its own documentation
     * gets switched off within a week.
     */
    private const string ANNOTATION_PATTERN = '/(?:^\s*\*|\/\*\*)\s*@%s\b/m';

    public function testNoTestUsesMetadataThatPhpunitElevenDrops(): void
    {
        $offenders = [];
        foreach ($this->testFiles() as $path => $source) {
            foreach (self::REPLACEMENTS as $annotation => $attribute) {
                if (preg_match(sprintf(self::ANNOTATION_PATTERN, $annotation), $source) === 1) {
                    $offenders[] = $path . ' → @' . $annotation . ', use ' . $attribute;
                }
            }
        }

        self::assertSame([], $offenders, implode("\n", array_merge(
            ['PHPUnit 11 ignores these doc-comment annotations. Use the attribute instead:'],
            $offenders,
            ['', 'The isolation ones fail SILENTLY when ignored — the tests just start sharing a process.'],
        )));
    }

    /**
     * The floor. Without it a mistyped directory makes every assertion above vacuously
     * true, and the gate reports the suite clean having opened nothing.
     */
    public function testTheScanActuallyReadsTheSuite(): void
    {
        $files = $this->testFiles();

        self::assertGreaterThanOrEqual(
            self::MINIMUM_TEST_FILES,
            count($files),
            sprintf('Only %d test files scanned; the scan has collapsed.', count($files)),
        );
    }

    /**
     * The detector has to still detect. Run it against sources that do offend.
     *
     * Both docblock spellings are asserted because only one of them used to be, and the
     * spelling that went unchecked is the one three files were actually written in. The
     * two negative cases pin the narrowness the pattern trades for that reach.
     *
     * The offending fixtures interpolate the annotation name rather than spelling it out:
     * this file is itself part of the suite the scan above walks, and a fixture written
     * literally would make this class its own first offender.
     */
    public function testTheDetectorCatchesAnAnnotationItShouldReject(): void
    {
        $name = 'dataProvider';
        $pattern = sprintf(self::ANNOTATION_PATTERN, $name);

        $multiLine = "<?php\nclass X {\n    /**\n     * @{$name} cases\n     */\n    public function t(): void {}\n}\n";
        $singleLine = "<?php\nclass X {\n    /** @{$name} cases */\n    public function t(): void {}\n}\n";
        $clean = "<?php\nclass X {\n    #[DataProvider('cases')]\n    public function t(): void {}\n}\n";
        $prose = "<?php\nclass X {\n    /** The `@{$name}` this replaced named a method. */\n    public function t(): void {}\n}\n";

        self::assertSame(1, preg_match($pattern, $multiLine), 'the multi-line docblock form');
        self::assertSame(1, preg_match($pattern, $singleLine), 'the single-line docblock form');
        self::assertSame(0, preg_match($pattern, $clean), 'the attribute form is not an offense');
        self::assertSame(0, preg_match($pattern, $prose), 'prose naming an annotation is not an offense');
    }

    /**
     * The attribute form is really applied, not merely present. Reflection is the cheap
     * half of the check; the expensive half. That PHPUnit still forks a process. Was
     * measured by hand and is recorded in this class's docblock.
     */
    public function testTheConvertedIsolationAttributesAreVisibleToReflection(): void
    {
        $reflection = new \ReflectionClass(\Tests\Unit\Web\Security\AuthGuardTest::class);

        self::assertNotSame([], $reflection->getAttributes(RunTestsInSeparateProcesses::class));
        self::assertNotSame([], $reflection->getAttributes(PreserveGlobalState::class));
    }

    /**
     * Every test file's source, keyed by repo-relative path.
     *
     * @return array<string, string>
     */
    private function testFiles(): array
    {
        $root = dirname(__DIR__, 2);
        $found = [];

        $entries = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        );
        foreach ($entries as $entry) {
            if (!$entry instanceof SplFileInfo || $entry->getExtension() !== 'php') {
                continue;
            }
            $source = @file_get_contents($entry->getPathname());
            if ($source === false) {
                continue;
            }
            $relative = str_replace('\\', '/', $entry->getPathname());
            $found[substr($relative, strpos($relative, '/tests/') + 1)] = $source;
        }

        return $found;
    }
}
