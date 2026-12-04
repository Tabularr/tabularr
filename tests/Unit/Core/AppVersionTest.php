<?php

declare(strict_types=1);

namespace Tests\Unit\Core;

use App\Config\SettingsRegistry;
use App\Core\AppVersion;
use App\Core\Lifecycle\CommitStamp;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AppVersionTest extends TestCase
{
    public function testInitialsMatchTheVersionTagPrefixDefault(): void
    {
        self::assertSame('TB', AppVersion::INITIALS);
        self::assertSame(AppVersion::INITIALS, SettingsRegistry::defaultFor('tasks.version_tag.prefix'));
    }

    public function testVersionIsSemVerCore(): void
    {
        // MAJOR.MINOR.PATCH, digits only. The channel lives in CHANNEL, never here.
        self::assertMatchesRegularExpression('/^\d+\.\d+\.\d+$/', AppVersion::VERSION);
    }

    public function testChannelIsEmptyOrLowercaseIdentifier(): void
    {
        // SemVer pre-release identifier: alphanumerics and hyphens, no dots needed here.
        self::assertMatchesRegularExpression('/^[a-z0-9-]*$/', AppVersion::CHANNEL);
    }

    public function testFullIsValidSemVer(): void
    {
        // Core version, an optional build number, then optionally exactly one pre-release
        // identifier (the channel). A checkout that carries a stamp file reports the
        // four-part form; one that does not reports three parts. The joining mechanics
        // are an implementation detail (see testComposeFull* below).
        self::assertMatchesRegularExpression('/^\d+\.\d+\.\d+(\.\d+)?(-[a-z0-9-]+)?$/', AppVersion::full());
        self::assertStringStartsWith(AppVersion::VERSION, AppVersion::full());
    }

    public function testBuildIsDigitsOrEmpty(): void
    {
        // Digits or nothing. Asserted as a pattern rather than as `=== ''` on purpose:
        // PHPStan folds class constants here (treatPhpDocTypesAsCertain is off), so a
        // direct comparison against the literal is reported as an impossible condition
        // and fails the build. The same trap CHANNEL's docblock warns about.
        //
        // That the COMMITTED value is empty is a separate promise, and a stronger one
        // than this: it is asserted against the file's source text by
        // Tests\Unit\Deployment\VersionStampTest, which is also what pins the pattern
        // the packaging scripts stamp through.
        self::assertMatchesRegularExpression('/^\d*$/', AppVersion::BUILD);
    }

    /**
     * The four shapes {@see AppVersion::composeFull()} has to produce.
     *
     * Only the first is ever executed by a checkout, which is exactly why the other three
     * are here: the stamped forms are what every released artifact reports, and without
     * this they would first run on release day.
     *
     * @return array<string, array{string, string, string, string}>
     */
    public static function composeProvider(): array
    {
        return [
            // version    build     channel    expected
            'checkout'          => ['0.1.0', '', 'beta', '0.1.0-beta'],
            'stamped beta'      => ['0.1.0', '1845', 'beta', '0.1.0.1845-beta'],
            'stamped stable'    => ['1.0.0', '2544', '', '1.0.0.2544'],
            'stable checkout'   => ['1.0.0', '', '', '1.0.0'],
        ];
    }

    #[DataProvider('composeProvider')]
    public function testComposeFullJoinsOnlyThePartsThatArePresent(
        string $version,
        string $build,
        string $channel,
        string $expected,
    ): void {
        self::assertSame($expected, AppVersion::composeFull($version, $build, $channel));
    }

    public function testComposeFullIsWhatFullReturns(): void
    {
        // full() composes VERSION + the resolved-or-empty number (packaged constant, else
        // stamp-file count, else '') + CHANNEL. Passing BUILD (empty in every checkout.
        // VersionStampTest holds that) would miss the fourth segment unpackaged installs
        // now carry. Passing build() would inject the word `dev` when the number is missing.
        self::assertSame(
            AppVersion::composeFull(AppVersion::VERSION, CommitStamp::build(), AppVersion::CHANNEL),
            AppVersion::full(),
        );
    }

    #[DataProvider('composeProvider')]
    public function testComposedVersionsStayFilenameSafeAndComparable(
        string $version,
        string $build,
        string $channel,
        string $expected,
    ): void {
        // Two promises the stamped forms have to keep, since backup filenames embed this
        // verbatim and the update check parses it: it survives BackupService's
        // [^a-zA-Z0-9._-] sanitizer, and it still compares as its own build of its release,
        // whatever its channel.
        self::assertMatchesRegularExpression('/^[a-zA-Z0-9._-]+$/', $expected);
        $build = AppVersion::composeFull($version, $build, '');
        self::assertSame(0, AppVersion::compare($expected, $build), "{$expected} is build {$build}");
    }

    public function testDisplayIsVPrefixedFull(): void
    {
        self::assertSame('v' . AppVersion::full(), AppVersion::display());
    }

    /**
     * {@see AppVersion::commit()} always names something.
     *
     * Every surface that shows a commit calls it. The startup banner, Settings → Status,
     * `GET /api/v1/system/status`, `run.php --version`. And each of them renders the value into
     * a sentence. An empty string would produce `commit: , channel: beta`, so the floor is
     * that *some* word always comes back, whatever the machine can or cannot answer.
     */
    public function testCommitAlwaysNamesSomething(): void
    {
        self::assertNotSame('', AppVersion::commit());
    }

    /**
     * A tree that carries a stamp reports it, rather than the word `dev`.
     *
     * This is the regression the whole mechanism exists for. `AppVersion::COMMIT` is empty
     * in everything that was not packaged, so the surfaces used to print `dev` on every
     * machine at every commit: identical for all of them, and therefore an answer to
     * nothing. A log from a server. A plain file copy of a checkout. Could not be
     * tied to any commit at all.
     *
     * The stamp is read straight from the tree rather than compared against `git`, because
     * the deployments this exists for have no git and the file is legitimately a little
     * stale in the ones that do. Skipped where this tree carries no stamp (a clone whose
     * hooks were never registered, an export), because `dev` is the correct answer
     * there. {@see testCommitAlwaysNamesSomething()} is what still holds.
     */
    public function testCommitNamesTheStampTheTreeCarries(): void
    {
        $stamp = CommitStamp::commit();
        if ($stamp === '') {
            self::markTestSkipped('This tree carries no commit stamp — `dev` is correct here.');
        }

        self::assertSame($stamp, AppVersion::commit());
        self::assertNotSame(AppVersion::UNSTAMPED, AppVersion::commit());
    }

    /**
     * A tree that carries a stamp reports its count in {@see AppVersion::build()} and
     * inside {@see AppVersion::full()}.
     *
     * This is the regression the two-line stamp exists for. `AppVersion::BUILD` is empty
     * in everything that was not packaged, so the surfaces used to print `dev` for the
     * build and a three-part version on every unpackaged install. Including the live
     * server, a plain file copy of a checkout. The stamp file now carries the same
     * `rev-list --count` packaging would have written, so those installs report the
     * four-part form of the commit they are on.
     *
     * The stamp is read straight from the tree rather than compared against `git`, because
     * the deployments this exists for have no git and the file is legitimately a little
     * stale in the ones that do. Skipped where this tree carries no build stamp (a clone
     * whose hooks were never registered, an export, a leftover one-line file), because
     * `dev` is the correct answer there. {@see testTheUnstampedLabelNeverAppearsInTheVersionString()}
     * is what still holds for `full()`.
     */
    public function testAStampedTreeReportsItsCountInBuildAndFull(): void
    {
        $count = CommitStamp::build();
        if ($count === '') {
            self::markTestSkipped('This tree carries no build stamp — `dev` is correct here.');
        }

        self::assertSame($count, AppVersion::build());
        self::assertNotSame(AppVersion::UNSTAMPED, AppVersion::build());
        self::assertSame(
            AppVersion::composeFull(AppVersion::VERSION, $count, AppVersion::CHANNEL),
            AppVersion::full(),
        );
    }

    /**
     * No application code reads the raw stamp constants to show someone a build.
     *
     * This is the regression itself, as a gate. `AppVersion::COMMIT` is empty in every
     * source tree, so a surface that reads it directly *works*. It prints `dev`, looks
     * deliberate, and passes review. While quietly being unable to name a build on any
     * unpackaged install. Five surfaces did exactly that. Nothing about the constant's
     * type or a test of its own behavior can catch the next one; only "who is allowed to
     * read it" can, so that is what is asserted.
     *
     * {@see AppVersion} itself is exempt (it is where the fallback lives), as is
     * `deploy/`. The packaging scripts write the constant and must name it.
     */
    public function testNoSurfaceReadsTheRawStampConstants(): void
    {
        $root = dirname(__DIR__, 3);
        $offenders = [];

        /** @var iterable<\SplFileInfo> $files */
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root . '/src', \FilesystemIterator::SKIP_DOTS),
        );

        foreach ($files as $file) {
            if ($file->getExtension() !== 'php' || $file->getFilename() === 'AppVersion.php') {
                continue;
            }
            $source = self::codeWithoutComments((string) file_get_contents($file->getPathname()));
            if (preg_match('/AppVersion::(COMMIT|BUILD)\b/', $source) === 1) {
                $offenders[] = substr($file->getPathname(), strlen($root) + 1);
            }
        }

        self::assertSame(
            [],
            $offenders,
            "These read AppVersion::COMMIT/BUILD directly. The constants are empty in every\n"
            . "checkout, so this prints \"dev\" on every unpackaged install and can never name\n"
            . "the build. Call AppVersion::commit() / AppVersion::build() instead:\n  "
            . implode("\n  ", $offenders),
        );
    }

    /**
     * The file's executable text, with comments and docblocks removed.
     *
     * Documentation is allowed. And expected. To name the constants: CommitStamp's own
     * docblock explains what it is a fallback *for*, and the surfaces carry `@see` links
     * warning the next reader off the raw value. Scanning raw text would flag exactly the
     * comments that exist to prevent the bug.
     */
    private static function codeWithoutComments(string $source): string
    {
        $code = '';
        foreach (token_get_all($source) as $token) {
            if (is_array($token)) {
                if ($token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT) {
                    continue;
                }
                $code .= $token[1];
                continue;
            }
            $code .= $token;
        }

        return $code;
    }

    /**
     * The label never leaks into the version itself.
     *
     * `full()` is parsed. By the update check, by the installer's Pascal mirror, and by
     * BackupService's filename sanitizer. So a `dev` appearing inside it would be read as
     * a version segment. The two stay strictly separate: composeFull() drops an empty
     * build, and the stamp labels are only ever rendered for a human.
     */
    public function testTheUnstampedLabelNeverAppearsInTheVersionString(): void
    {
        self::assertStringNotContainsString(AppVersion::UNSTAMPED, AppVersion::full());
        self::assertStringNotContainsString(
            AppVersion::UNSTAMPED,
            AppVersion::composeFull(AppVersion::VERSION, '', AppVersion::CHANNEL),
        );
    }

    public function testFullIsFilenameSafe(): void
    {
        // Backup filenames embed this verbatim; it must survive BackupService's
        // [^a-zA-Z0-9._-] sanitizer unchanged or names would silently mutate.
        self::assertMatchesRegularExpression('/^[a-zA-Z0-9._-]+$/', AppVersion::full());
    }

    /**
     * The ordering table, and the authority for it.
     *
     * The Inno Pascal `CompareVersions` in `deploy/windows/installer/version-compare.iss`
     * has to answer the same questions before any PHP exists on the target machine, so these
     * exact rows are run through it by `version-compare-check.iss` and the two lists are held
     * identical by {@see \Tests\Unit\Deployment\VersionCompareParityTest}. Add a row here
     * first. That test fails until the Pascal harness gains it too.
     *
     * @return array<string, array{string, string, int}>
     */
    public static function versionOrderingProvider(): array
    {
        return [
            'identical'                 => ['0.1.0-beta', '0.1.0-beta', 0],
            'patch is newer'            => ['0.1.1-beta', '0.1.0-beta', 1],
            'patch is older'            => ['0.1.0-beta', '0.1.1-beta', -1],
            'minor beats patch'         => ['0.2.0-beta', '0.1.9-beta', 1],
            'major beats minor'         => ['1.0.0', '0.99.99', 1],
            // Numeric, not lexical: the string comparison this replaces put "0.9.0"
            // after "0.10.0", which is the whole reason the triple is parsed.
            'ten sorts above nine'      => ['0.10.0-beta', '0.9.0-beta', 1],
            // The deliberate blind spot. See AppVersion::compare()'s docblock. A channel
            // change is the same release, so neither side is offered an "update".
            'channel is ignored'        => ['0.1.0', '0.1.0-beta', 0],
            'channel differs, not core' => ['0.2.0-alpha', '0.1.0-beta', 1],
            // Manifest authors will eventually write the display form.
            'v prefix tolerated'        => ['v0.2.0', '0.1.0', 1],
            'build metadata ignored'    => ['0.1.0+build9', '0.1.0', 0],
            // The fourth segment, AppVersion::BUILD, stamped into every packaged build. When the
            // three release numbers are equal, the higher build number is the newer release, so a
            // release built again with the same version, such as one rebuilt to add a signature,
            // reaches installs through the update check. These rows prove it in both languages.
            'higher build is newer'     => ['0.1.0.19583-beta', '0.1.0.19574-beta', 1],
            'equal build is the same'   => ['0.1.0.19574-beta', '0.1.0.19574-beta', 0],
            'lower build is older'      => ['0.1.0.19574-beta', '0.1.0.19583-beta', -1],
            'build without channel'     => ['0.1.0.2000', '0.1.0.1845', 1],
            // A missing build number is 0, so a stamped build is newer than the bare release,
            // which is what a checkout with no stamp file reports.
            'stamped build beats bare release' => ['0.1.0.1845-beta', '0.1.0-beta', 1],
            // The channel is still ignored when both carry a build number.
            'channel is ignored beside a build' => ['0.1.0.1845', '0.1.0.1845-beta', 0],
            // The direction that would actually hurt: a big build number must never
            // outrank a real patch bump, or the newest build of 0.1.0 would look newer
            // than 0.1.1 and the update check would sit on a released fix forever.
            'patch beats any build'     => ['0.1.1.5', '0.1.0.9999', 1],
            // Junk in the fourth segment reads as 0, the same as a missing build number.
            'unreadable build is zero'  => ['0.1.0.abc', '0.1.0', 0],
            // A build number too long for the Pascal mirror's Integer reads as 0 on both sides.
            'overflowing build is refused' => ['0.1.0.99999999999', '0.1.0.1', -1],
            // Only four segments are read, so a fifth never decides.
            'fifth segment is ignored'  => ['0.1.0.5.9', '0.1.0.5', 0],
            // Missing segments are zero, so a two-part version is a real release.
            'short form is padded'      => ['0.2', '0.1.9', 1],
            // Garbage sorts as 0.0.0. The oldest thing there is, so a broken feed can
            // never be read as offering something newer.
            'garbage is the oldest'     => ['not-a-version', '0.0.1', -1],
            'empty is the oldest'       => ['', '0.0.1', -1],
            // The three rows below are here because the Pascal side accepted them and this
            // side did not (or the reverse), which was measured against the compiled
            // comparator rather than reasoned about. Each is a shape a hand-edited manifest
            // can produce, and each used to sort DIFFERENTLY in the wizard than in the app.
            //
            // Delphi's StrToIntDef reads '$FF' and '0xFF' as hex (255) and accepts a leading
            // sign; ctype_digit never has. Both sides now refuse all three, so they are
            // 0.0.0. The oldest thing there is.
            'hex segment is not a number'   => ['1.$FF.0', '1.10.0', -1],
            'signed segment is not a number' => ['1.+3.0', '1.1.0', -1],
            // The one that mattered: StrToIntDef overflows a 32-bit Integer and answers 0,
            // where PHP would have taken the whole number happily. So a feed publishing this
            // was the NEWEST release to the app and the OLDEST to the installer. The app
            // would offer the update, and setup.exe would call it a downgrade.
            'overflowing segment is refused' => ['1.99999999999.0', '1.1.0', -1],
        ];
    }

    #[DataProvider('versionOrderingProvider')]
    public function testCompareOrdersByNumericCore(string $a, string $b, int $expected): void
    {
        self::assertSame($expected, AppVersion::compare($a, $b), "{$a} vs {$b}");
        // Antisymmetry, asserted rather than assumed: a comparator that is not the
        // negation of itself sorts differently depending on argument order, and the
        // update check calls it in one direction only, so nothing else would notice.
        self::assertSame(-$expected, AppVersion::compare($b, $a), "{$b} vs {$a}");
    }

    public function testIsNewerThanIsStrict(): void
    {
        self::assertTrue(AppVersion::isNewerThan('0.2.0-beta', '0.1.0-beta'));
        self::assertFalse(AppVersion::isNewerThan('0.1.0-beta', '0.1.0-beta'));
        self::assertFalse(AppVersion::isNewerThan('0.0.9-beta', '0.1.0-beta'));
    }

    /**
     * The update check's question for two builds of one release: only a higher build number is
     * offered, so the installed build itself and an older rebuild are not.
     */
    public function testIsNewerThanOffersOnlyAHigherBuildOfTheSameRelease(): void
    {
        self::assertTrue(AppVersion::isNewerThan('0.1.0.19583-beta', '0.1.0.19574-beta'), 'a higher build number');
        self::assertFalse(AppVersion::isNewerThan('0.1.0.19574-beta', '0.1.0.19574-beta'), 'an equal build number');
        self::assertFalse(AppVersion::isNewerThan('0.1.0.19570-beta', '0.1.0.19574-beta'), 'a lower build number');
    }

    public function testIsNewerThanDefaultsToThisBuild(): void
    {
        self::assertFalse(AppVersion::isNewerThan(AppVersion::full()));
        // 999.0.0 is newer than anything this app will ship, so this row stays true
        // across every future release bump.
        self::assertTrue(AppVersion::isNewerThan('999.0.0'));
    }

    /**
     *  Against `AppVersion:344 Coalesce`, which swaps the operands of
     * `$current ?? self::full()` and so ignores the caller's `$current` entirely.
     *
     * `testIsNewerThanDefaultsToThisBuild()` cannot see that. It passes no `$current`,
     * which is the case the mutant gets right. This one passes a `$current` that is newer
     * than anything this app will ship, so answering against `full()` instead gives the
     * opposite verdict. Getting it wrong means the update check compares a feed version
     * against the running build when it was explicitly asked to compare against something
     * else, and "is this an update?" is the question that launches an installer.
     */
    public function testIsNewerThanUsesTheCurrentItWasGivenAndNotThisBuild(): void
    {
        self::assertFalse(
            AppVersion::isNewerThan('9.9.9', '999.0.0'),
            '9.9.9 is older than the 999.0.0 it was compared against, whatever this build is',
        );
        self::assertTrue(AppVersion::isNewerThan('999.0.0', '9.9.9'));
    }

    /**
     *  Against `AppVersion:365` `UnwrapTrim` and `UnwrapLtrim`. The two cleanups a
     * version string gets before it is split, and each is load-bearing on its own.
     *
     * `display()` emits a leading `v`, and a feed author will eventually copy that form
     * into a manifest; surrounding whitespace is what a hand-edited JSON field carries.
     * Either survivor makes the first segment non-numeric, and a non-numeric segment reads
     * as 0. So `v1.2.3` would sort as `0.2.3`, older than almost everything, and a real
     * update would silently never be offered.
     */
    public function testALeadingVAndSurroundingWhitespaceAreNotPartOfTheVersion(): void
    {
        self::assertSame(0, AppVersion::compare('  v1.2.3  ', '1.2.3'), 'a padded, v-prefixed version is the same release');
        self::assertSame(0, AppVersion::compare('V1.2.3', '1.2.3'), 'display() may emit either case');
        self::assertSame(1, AppVersion::compare('  v1.2.3  ', '1.2.2'));
    }

    /**
     *  Against `AppVersion:399 UnwrapTrim`. The trim inside `segment()`, which is a
     * different one from the trim above: this is per-SEGMENT, after the split.
     *
     * A version whose segments carry inner spaces (`1. 2.3`) is exactly what a manifest
     * written by hand looks like. Without the trim, `ctype_digit(' 2')` is false and that
     * segment reads as 0, so the release sorts as `1.0.3`.
     */
    public function testSegmentsAreTrimmedAfterTheSplit(): void
    {
        self::assertSame(0, AppVersion::compare('1. 2.3', '1.2.3'));
        self::assertSame(0, AppVersion::compare("1.	2.3", '1.2.3'));
    }

    /**
     *  Against `AppVersion:401` `LessThanOrEqualTo` (`<=` → `<`) and `DecrementInteger`
     * (9 → 8). The two ways to move the digit cap by one, both of which reject a segment
     * the rule admits.
     *
     * The cap exists so an absurd segment reads as 0 rather than as a number; the boundary
     * is what says nine digits is still a version. Asserted from BOTH sides, because a cap
     * that only ever rejects is half-tested: a nine-digit segment must count, and a
     * ten-digit one must not.
     */
    public function testTheSegmentDigitCapIsInclusiveAtNineDigits(): void
    {
        self::assertSame(1, AppVersion::compare('1.123456789.0', '1.0.0'), 'nine digits is still a version');
        self::assertSame(0, AppVersion::compare('1.1234567890.0', '1.0.0'), 'ten digits stops being one, and reads as 0');
    }
}
