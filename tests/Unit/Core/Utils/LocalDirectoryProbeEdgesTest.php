<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Utils;

use App\Core\Utils\LocalDirectoryProbe;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The edges of {@see LocalDirectoryProbe::exists()}'s bare-drive-letter rule.
 *
 * {@see LocalDirectoryProbeTest} proves the rule works for `C:`; what it does not ask is
 * where the rule stops. The pattern is anchored at both ends, and both anchors are
 * load-bearing in the same direction. They keep the `/` from being appended to a path
 * that is not a bare drive letter. `Z:/Videos` with a slash pushed onto it is
 * `Z:/Videos/`, which is harmless; `//nas/media:` or a POSIX directory whose name happens
 * to end in a colon is not, and neither is the assignment being `=` instead of `.=`, which
 * would turn every drive-letter probe into a probe of the filesystem root. Answering
 * true for every letter on the machine, including the ones that are not mounted.
 *
 * That last one is the mutant worth the file: {@see \App\Core\Utils\PathReachability} is
 * built on top of this answer, so a probe that says "yes" to everything turns every
 * unreachable-share diagnosis into silence.
 */
final class LocalDirectoryProbeEdgesTest extends TestCase
{
    private LocalDirectoryProbe $probe;

    protected function setUp(): void
    {
        $this->probe = new LocalDirectoryProbe();
    }

    /**
     *  A path that is not a *bare* drive letter is probed as it stands. Every one of
     * these matches the drive-letter pattern with one anchor removed, so each is a mutant
     * that would otherwise have a slash appended. Or, with the assignment mutated, be
     * replaced outright by the root.
     *
     * @param non-empty-string $path
     */
    #[DataProvider('notABareDriveLetterProvider')]
    public function testAPathThatIsNotABareDriveLetterIsNotTreatedAsADriveRoot(string $path): void
    {
        self::assertFalse(
            $this->probe->exists($path),
            'Nothing here names a directory, and none of it may be rewritten into one that does.',
        );
    }

    /** @return iterable<string, array{string}> */
    public static function notABareDriveLetterProvider(): iterable
    {
        // Loses to a missing `$`: the pattern would match the leading `Z:` and stop.
        yield 'a drive letter with a path'  => ['Z:/no-such-folder-9d1f'];
        yield 'a drive letter with a name'  => ['Z:no-such-folder-9d1f'];
        // Loses to a missing `^`: the pattern would match the trailing colon group.
        //
        //  Deliberately all *local* spellings. The obvious sibling case. A UNC path
        // whose last segment ends in a colon. Costs a measured 20.4 s here, because
        // `is_dir('//nas/…')` on Windows resolves the host before it answers. One probe
        // is longer than this whole file's budget, and the anchor it would exercise is
        // the same one the two local cases below already pin.
        yield 'a folder whose name ends in a colon'  => ['/tmp/no-such-9d1f/Q:'];
        yield 'a relative folder ending in a colon'  => ['no-such-9d1f/Q:'];
        yield 'two drive letters'                    => ['C:Z:'];
    }

    /**
     * A blank path is never a directory, whatever it is padded with.
     *
     *  The early `return false` this exercises is an optimization, not a rule: with
     * it removed, `''` falls through to the pattern (no match) and then to `is_dir('')`,
     * which is false as well. So the `ReturnRemoval` mutant on it is equivalent by
     * construction and no assertion here kills it. What the guard buys is not answering
     * the question, which is worth having on a settings page that validates as the
     * operator types, and is not observable from the answer. Recorded rather than chased.
     */
    public function testABlankPathIsNeverADirectoryHoweverItIsPadded(): void
    {
        foreach (['', ' ', "\t", "\n", "  \r\n "] as $blank) {
            self::assertFalse($this->probe->exists($blank));
        }
    }

    /**
     *  The path is trimmed before it is probed, so a directory pasted with a trailing
     * newline, which is what a copy out of a terminal or a text file carries is found
     * rather than reported missing. This is the same string that reaches
     * {@see \App\Config\Loading\ConfigNormalizer}'s save-time rejection, so an untrimmed
     * probe refuses a library path that is perfectly good.
     */
    public function testSurroundingWhitespaceIsTrimmedBeforeTheProbe(): void
    {
        $real = sys_get_temp_dir();

        self::assertTrue($this->probe->exists($real));
        foreach ([" $real", "$real ", "\t$real\n", "  $real  "] as $padded) {
            self::assertTrue(
                $this->probe->exists($padded),
                'A path pasted with whitespace around it is the same path.',
            );
        }
    }

    /**
     * A bare drive letter is probed with the slash the question needs, and the trimming
     * happens first so ` C: ` is still recognized as one.
     *
     * This asserts the *answer*, which on the development host is true either way: `is_dir('X:')` asks
     * about the current directory on drive X, and a process that has never set one gets
     * that drive's root. So measured on PHP 8.5.7 here (2026-09-02), every one of the
     * twelve mounted letters answers `true` to both `X:` and `X:/`. The rule is
     * therefore pinned where it is visible instead:
     * {@see testTheProbeIsAskedAboutTheDriveRootNotTheCurrentDirectoryOnTheDrive()} asserts
     * the string `exists()` hands to the filesystem.
     */
    public function testABareDriveLetterIsRecognizedAfterTrimmingAndInEitherCase(): void
    {
        if (DIRECTORY_SEPARATOR !== '\\') {
            self::markTestSkipped('Drive letters are a Windows spelling.');
        }

        foreach (['C:', ' C: ', 'c:', "\tc:\n"] as $spelling) {
            self::assertTrue(
                $this->probe->exists($spelling),
                'A mounted drive must be found however the letter was spelled or padded.',
            );
        }
    }

    /**
     * And an *unmapped* letter still answers false. This is the assertion the `$probe = '/'`
     * mutant dies on: replacing the letter with the root makes every letter on the machine
     * report as present, which is exactly the state
     * {@see \App\Core\Utils\PathReachability} exists to describe.
     */
    public function testALetterThatIsNotMountedIsStillAbsentEvenThoughTheRootExists(): void
    {
        if (DIRECTORY_SEPARATOR !== '\\') {
            self::markTestSkipped('Drive letters are a Windows spelling.');
        }

        $unmapped = null;
        foreach (range('Z', 'D') as $letter) {
            if (!is_dir($letter . ':/')) {
                $unmapped = $letter;
                break;
            }
        }

        if ($unmapped === null) {
            self::markTestSkipped('The development host has every drive letter from D to Z mounted.');
        }

        self::assertFalse($this->probe->exists($unmapped . ':'));
        self::assertTrue(is_dir('/'), 'the root does exist — which is the point of the previous line');
    }

    /**
     *  What the filesystem is actually asked. The answer cannot show this: every
     * mounted letter on this host says `true` to `C:` and to `C:/` alike, so the whole
     * drive-letter rule. Its `^`, its `$`, and the `.=` that appends the slash. Is
     * invisible from `exists()`'s return value here, and the three mutants on that pattern
     * survived every honest assertion for exactly that reason.
     *
     * The injected `is_dir` closes it: the question is recorded, so the test can say that
     * a bare `C:` becomes `C:/` and that nothing else is rewritten. That is the rule, and
     * it now holds on any host.
     *
     * @param non-empty-string $given
     * @param non-empty-string $asked
     */
    #[DataProvider('probedSpellingProvider')]
    public function testTheProbeIsAskedAboutTheDriveRootNotTheCurrentDirectoryOnTheDrive(
        string $given,
        string $asked,
    ): void {
        $seen = [];
        $probe = new LocalDirectoryProbe(static function (string $path) use (&$seen): bool {
            $seen[] = $path;
            return true;
        });

        self::assertTrue($probe->exists($given));
        self::assertSame([$asked], $seen, 'the filesystem must be asked about exactly this path');
    }

    /** @return iterable<string, array{string, string}> */
    public static function probedSpellingProvider(): iterable
    {
        // The rule: a BARE drive letter, and nothing else, gains the slash.
        yield 'a bare drive letter'          => ['C:', 'C:/'];
        yield 'a lowercase drive letter'     => ['c:', 'c:/'];
        yield 'a padded drive letter'        => [" C:\t", 'C:/'];
        // Loses to a dropped `$`: the pattern would match the leading `C:` and append.
        yield 'a drive letter with a path'   => ['C:/x', 'C:/x'];
        yield 'a drive letter with a name'   => ['C:x', 'C:x'];
        // Loses to a dropped `^`: the pattern would match the trailing colon group.
        yield 'a posix path'                 => ['/srv', '/srv'];
        yield 'a name ending in a colon'     => ['/srv/Q:', '/srv/Q:'];
        yield 'two drive letters'            => ['C:Z:', 'C:Z:'];
    }

    /**
     * And the seam is a seam, not a fork: whatever it answers is what `exists()` answers.
     * Without this, a probe wired to say "no" could still be short-circuited by a rule of
     * its own and nobody would know.
     */
    public function testTheAnswerIsWhateverTheInjectedFilesystemSays(): void
    {
        $absent = new LocalDirectoryProbe(static fn(string $path): bool => false);

        self::assertFalse($absent->exists('C:'));
        self::assertFalse($absent->exists(sys_get_temp_dir()));
    }

    /**
     * The default wiring still reaches the real disk. The constructor argument is a test
     * seam, not a new way to configure the app, and a `null` default that quietly answered
     * `false` would disable every path check in production.
     */
    public function testTheDefaultProbeAsksTheRealFilesystem(): void
    {
        self::assertTrue((new LocalDirectoryProbe())->exists(sys_get_temp_dir()));
        self::assertFalse((new LocalDirectoryProbe())->exists(sys_get_temp_dir() . '/no-such-9d1f'));
    }

    /**
     * The reason half of the probe is delegated, not re-implemented. Two classes deciding
     * separately what an unreachable path means is how the sentence and the verdict drift
     * apart.
     */
    public function testTheUnreachableReasonIsWhatPathReachabilitySays(): void
    {
        $path = 'Z:/no-such-folder-9d1f';

        self::assertSame(
            \App\Core\Utils\PathReachability::explain($path),
            $this->probe->unreachableReason($path),
        );
    }
}
