<?php

declare(strict_types=1);

namespace App\Core;

use App\Core\Lifecycle\CommitStamp;

/**
 * The single authority for the application's version identity.
 *
 * The scheme is Semantic Versioning 2.0.0 with the release channel carried as the pre-release
 * identifier, as in `0.1.0-beta`, mirroring how Sonarr and Radarr pair a version with a
 * branch. Every release stays on the `beta` channel while the app is pre-1.0.
 * `docs/VERSIONING.md` is the standard for when each part moves and how a release is cut.
 *
 * This is not the database schema version. That is
 * {@see \App\Core\Database\Migration\SchemaMigrator}'s `SCHEMA_VERSION`, an independent integer
 * gated by `PRAGMA user_version`. The two move separately, and backups record both, through
 * BackupService.
 *
 * Anything that needs to say what version the app is, such as backup filenames, the API health
 * payload, the UI footer and the CLI `--version`, reads it from here rather than restating the
 * literal.
 */
final class AppVersion
{
    /**
     * The application's display name, and the single authority for it.
     *
     * The UI brand and the startup banner use it. Anything that names the app to a human reads
     * it from here, for the reason the version literal lives here: a second copy is a second
     * thing to forget when it changes.
     */
    public const string NAME = 'Tabularr';

    /**
     * The initials of {@see NAME}, used as the default version-tag prefix, as in `TBv1`.
     * {@see \App\Config\SettingsRegistry} pins `tasks.version_tag.prefix` to this.
     */
    public const string INITIALS = 'TB';

    /**
     * The project's website, and the single authority for its address.
     *
     * The Help page and the top bar's system menu link to it. `WebsiteAddressHasOneOwnerTest`
     * fails on a second copy of the address anywhere in the app.
     */
    public const string WEBSITE = 'https://tabularr.com';

    /** The website's changelog, the notes of every release, newest first. */
    public const string CHANGELOG_URL = self::WEBSITE . '/changelog';

    /** The website's download page, with each platform's file and steps. */
    public const string DOWNLOAD_URL = self::WEBSITE . '/download';

    /** The website's feedback form, which the website moves without a new release of the app. */
    public const string FEEDBACK_URL = self::WEBSITE . '/feedback';

    /**
     * The release feed a packaged build follows, a static file the website serves.
     *
     * {@see \App\Updates\UpdateSettings::feedUrl()} decides when it is used.
     */
    public const string UPDATE_FEED_URL = self::WEBSITE . '/updates.json';

    /** The public repository, whose releases hold every file {@see ReleaseFile} names. */
    public const string REPOSITORY_URL = 'https://github.com/tabularr/tabularr';

    /** The host that serves the package repositories, which deploy/repository builds. */
    public const string PACKAGE_HOST = 'packages.tabularr.com';

    /** The published container image without its tag, one name for every architecture. */
    public const string IMAGE = 'ghcr.io/tabularr/tabularr';

    /** The tag that moves to each new release, which an install pulls to update. */
    public const string IMAGE_TAG = 'latest';

    /**
     * The author the copyright notice names, under the years it covers.
     *
     * NOTICE, README.md, `deploy/debian/copyright` and Settings → Status state the same line,
     * and `LicenseDeclarationTest` holds them to these two constants.
     */
    public const string AUTHOR = 'Christian Malazarte';

    public const string COPYRIGHT_YEARS = '2023-2026';

    /** The license as an SPDX identifier, which every packaging manifest declares. */
    public const string LICENSE_SPDX = 'AGPL-3.0-or-later';

    /** Where Settings → Status sends a reader for the license text. */
    public const string LICENSE_URL = 'https://www.gnu.org/licenses/agpl-3.0.html';

    /** The SemVer core, major.minor.patch. Only a release commit bumps it. */
    public const string VERSION = '0.3.1';

    /**
     * The build number, which is the fourth segment, as in Sonarr's `4.0.10.2544`.
     *
     * It is empty in the repository and stays that way. The number is the count of commits
     * behind the build, from `git rev-list --count HEAD`. Packaging scripts write it into
     * their staged copy of this file, and the git hooks write the same count onto line 2 of
     * `.commit-stamp` whenever HEAD moves. {@see build()} and {@see full()} resolve the
     * packaged constant first and the stamp file otherwise, so a packaged build and a copied
     * checkout of the same commit report the same number, which is what makes the number mean
     * the same thing everywhere.
     *
     * Never read this constant to display a build. Call {@see build()}. The constant is half
     * the answer, because it is empty in everything the packaging scripts did not produce, and
     * the other half is the stamp file those trees carry, in
     * {@see \App\Core\Lifecycle\CommitStamp}. Reading the raw constant is what made every
     * checkout, and a server that runs one, log the same unidentifiable `dev`.
     *
     * Git history is the counter. Nothing increments a stored value, two builds of the same
     * commit are the same number, and the count of any past commit is still recoverable with
     * `git rev-list --count <sha>`.
     *
     * {@see compare()} reads this segment only when the three release numbers are equal, so a
     * higher build of the same release is newer and a higher release always wins. The `-beta`
     * channel suffix is independent of this digit.
     *
     * The folding caveat on {@see CHANNEL} applies to consumers here too. Never write
     * `BUILD === ''`, which is reported as an impossible condition. {@see composeFull()} does
     * the whole job branch-free, and a surface that wants to say "dev" for a missing number
     * calls {@see build()} rather than comparing this constant.
     */
    public const string BUILD = '';

    /**
     * The short commit hash this build was cut from, or `''` in a checkout.
     *
     * The packaging scripts stamp it alongside {@see BUILD}, and it is shown only as a
     * diagnostic, in Settings under Status, the startup banner, `GET /api/v1/system/status` and
     * `bin/run.php --version`, the way Plex's `1.41.3.9314-a0bfb8370` carries one. It is
     * absent from {@see full()}, because it is not ordered, not comparable, and has no
     * business in a filename or a version string that gets parsed.
     *
     * Never read this constant to display a commit. Call {@see commit()}. The constant is half
     * the answer, because it is empty in everything the packaging scripts did not produce, and
     * the other half is the stamp file those trees carry, in
     * {@see \App\Core\Lifecycle\CommitStamp}. Reading the raw constant is what made every
     * checkout, and a server that runs one, log the same unidentifiable `dev`.
     */
    public const string COMMIT = '';

    /**
     * What an unstamped {@see BUILD} or {@see COMMIT} is called when it is shown.
     *
     * A tree with neither a packaged stamp nor a stamp file has neither value, and every
     * surface that displays them has to say something. Naming it once stops each surface
     * choosing its own answer. Settings under Status alone had all three of `dev` for the
     * build, the view's generic dash fallback, and a Commit row that disappeared, for one and
     * the same state.
     */
    public const string UNSTAMPED = 'dev';

    /**
     * The release channel, appended as the SemVer pre-release identifier. It is `beta` for the
     * whole pre-1.0 phase and `''` once stable releases begin.
     *
     * PHPStan folds this literal, because `treatPhpDocTypesAsCertain` is off and no `@var` can
     * widen it, so a consumer must never branch on `CHANNEL === ''` or the branch is flagged
     * always-false. Build strings branch-free, as {@see full()} does.
     */
    public const string CHANNEL = 'beta';

    private function __construct() {}

    /**
     * The full version string. It is `0.1.0.1845-beta` when a build number is known and
     * `0.1.0-beta` otherwise.
     *
     * The fourth segment is the resolved number: the packaged {@see BUILD} when it is
     * non-empty, else the stamp-file count, else nothing. It is never {@see UNSTAMPED},
     * because this string is parsed by the update check, the installer's Pascal mirror and the
     * backup-filename sanitizer, so the word `dev` in it reads as a version segment.
     * {@see build()} is what a surface shows when it needs a human label for a missing number.
     *
     * {@see compare()} reads the fourth segment after the three release numbers. This method
     * fills in the missing digit rather than the `-beta` channel suffix, which is unchanged.
     */
    public static function full(): string
    {
        return self::composeFull(
            self::VERSION,
            self::stampedOrFallback(self::BUILD, CommitStamp::build(...)),
            self::CHANNEL,
        );
    }

    /**
     * The composition rule for a full version string, as a pure function of its parts.
     *
     * It is separate from {@see full()} because the interesting cases are the other values
     * this same code has to produce, being a stable channel, both a number and a channel, and
     * neither, and those are only reachable here. {@see full()} always passes the resolved
     * number of this tree, and this function is how the other three combinations are proven.
     *
     * It is branch-free, for the reason {@see CHANNEL} gives. An empty build leaves a trailing
     * `.` and an empty channel a trailing `-`, and each rtrim takes its own separator back
     * off, so all four combinations fall out of one expression with no comparison in it.
     */
    public static function composeFull(string $version, string $build, string $channel): string
    {
        return rtrim(rtrim($version . '.' . $build, '.') . '-' . $channel, '-');
    }

    /**
     * The commit this build is running, for every surface that shows one.
     *
     * It resolves in three steps, and the middle one is the point:
     *
     *  1. the packaged stamp, {@see COMMIT}, in anything that shipped through packaging;
     *  2. otherwise the stamp file the tree carries, {@see \App\Core\Lifecycle\CommitStamp},
     *     which is how a source tree, and any copy made from one, a server included,
     *     knows its own commit without a repository being present;
     *  3. otherwise {@see UNSTAMPED}, which then means nothing here can name this build rather
     *     than only that this was not packaged.
     *
     * Step 2 is what makes the value worth printing. Without it every unpackaged install
     * reported `dev`, so two logs from code weeks apart were indistinguishable and a bug
     * report from a source deployment could not be tied to any commit. It is a file rather
     * than a `git` call, for the reason CommitStamp's docblock gives.
     */
    public static function commit(): string
    {
        return self::resolveStamp(self::COMMIT, CommitStamp::commit(...));
    }

    /**
     * The build number this tree is running, for every surface that shows one.
     *
     * It resolves in three steps, mirroring {@see commit()}:
     *
     *  1. the packaged stamp, {@see BUILD}, in anything that shipped through packaging;
     *  2. otherwise the stamp file the tree carries,
     *     {@see \App\Core\Lifecycle\CommitStamp::build()}, on line 2 of `.commit-stamp`, holding
     *     the same `git rev-list --count HEAD` packaging would have written, so a copied
     *     checkout of commit N reports the same number as a package of commit N;
     *  3. otherwise {@see UNSTAMPED}.
     *
     * Step 1 short-circuits, so a packaged build never touches the filesystem. Both routes
     * derive from the same counter, which is why the number means the same thing everywhere.
     * {@see compare()} orders two builds of one release by this digit, and the `-beta` channel
     * suffix is independent of it.
     *
     * {@see full()} does not call this. It composes the raw resolved-or-empty number so the
     * label `dev` can never appear as a version segment.
     */
    public static function build(): string
    {
        return self::resolveStamp(self::BUILD, CommitStamp::build(...));
    }

    /**
     * The stamped value, else what `$fallback` can find, else `''` when neither can answer.
     *
     * It takes the stamped value as an argument rather than reading the constant, which is
     * what lets it exist. PHPStan folds a class constant to its literal, because
     * `treatPhpDocTypesAsCertain` is off and no `@var` can widen it, so `self::BUILD === ''`
     * is an impossible condition inside this class and fails the build. A parameter is an
     * ordinary runtime string, so the comparison is legal here. It is the trick
     * {@see composeFull()} uses to stay branch-free, arrived at from the other direction.
     *
     * `$fallback` is a closure rather than a value so a packaged build never pays for a lookup
     * it cannot need, because step 1 returns before anything touches the filesystem.
     *
     * It is distinct from {@see resolveStamp()} because {@see full()} must never contain
     * {@see UNSTAMPED}: that word is a human label and `full()` is parsed as a version.
     *
     * @param callable(): string $fallback
     */
    private static function stampedOrFallback(string $stamped, callable $fallback): string
    {
        if ($stamped !== '') {
            return $stamped;
        }

        return $fallback();
    }

    /**
     * A stamp as it reads to a human: the stamped value, else what `$fallback` can find, else
     * {@see UNSTAMPED}.
     *
     * @param callable(): string $fallback
     */
    private static function resolveStamp(string $stamped, callable $fallback): string
    {
        $resolved = self::stampedOrFallback($stamped, $fallback);

        return $resolved !== '' ? $resolved : self::UNSTAMPED;
    }

    /**
     * Whether a packaging script stamped this tree, so it is a build someone installed.
     *
     * A development checkout, a worktree, a test run and a copied source tree are not.
     */
    public static function isPackaged(): bool
    {
        return self::stampedOrFallback(self::BUILD, static fn(): string => '') !== '';
    }

    /** The display and filename form with the conventional `v` prefix, as in `v0.1.0-beta`. */
    public static function display(): string
    {
        return 'v' . self::full();
    }

    /**
     * The channel as a key, which is what the release feed and the settings page call it.
     *
     * It is the same value as {@see CHANNEL}, except that a stable build's empty channel
     * becomes `stable`. The channel is used as a JSON object key in `updates.json` and shown
     * to a user in the UI, and `""` is unusable as either.
     *
     * It is branch-free, for the reason {@see CHANNEL} gives. PHPStan folds the literal, so a
     * plain `CHANNEL === ''` is reported as an impossible condition and fails the build.
     * Appending the fallback and taking the second hyphen-delimited segment gets there with no
     * comparison: `0.1.0-beta` plus `-stable` yields `beta`, and a channel-less `0.1.0` plus
     * `-stable` yields `stable`.
     */
    public static function channelKey(): string
    {
        return explode('-', self::full() . '-' . self::STABLE_CHANNEL)[1];
    }

    /**
     * The channel key a build with no pre-release identifier follows.
     *
     * It is named here rather than in the update domain because it is a fact about this
     * class's own version scheme. It is the answer {@see channelKey()} gives when
     * {@see CHANNEL} is empty, and the manifest, the release procedure and the settings page
     * all have to agree on that spelling.
     */
    public const string STABLE_CHANNEL = 'stable';

    /**
     * Orders two version strings by their numeric SemVer core and then their build number, with
     * spaceship semantics: `-1` when `$a` is older, `0` when they are the same build, and `1`
     * when `$a` is newer.
     *
     * The channel is ignored. SemVer orders `0.2.0-beta` before `0.2.0`, and honoring that
     * here would be strictly correct and practically wrong for both callers. The update check
     * would offer `0.2.0` as an upgrade to someone on `0.2.0-beta`, which is the same build
     * one release-procedure step apart, and the installer would announce an upgrade for a
     * re-run of the same setup.exe with the channel dropped. Comparing only the numeric triple
     * makes a channel change read as the same release, which is what a human means by it. A
     * deliberate channel switch is not a version question but a different feed.
     *
     * The build number, the fourth segment, decides only when the three release numbers are
     * equal, so `0.1.0.2000` is newer than `0.1.0.1845` and `0.1.1.5` is newer than both. A
     * release built again with the same version, such as one rebuilt to add a signature, then
     * reaches installs through the update check, because {@see BUILD} is git's commit count
     * and a rebuild from a later commit has a higher one. The feed still lists only published
     * releases, so a rebuild is offered only when one is published. A missing build number is
     * 0, so a stamped build is newer than the bare release a checkout with no stamp file
     * reports, and a fifth segment is never read.
     *
     * Anything non-numeric in a segment reads as 0, and a missing segment is 0, so a malformed
     * feed version sorts as the oldest thing possible and is never offered as an update.
     * Failing towards no update available is the only safe direction, because the other one
     * launches an installer.
     *
     * This rule is written twice. `deploy\windows\installer\version-compare.iss` carries it in
     * Inno Pascal, as `CompareVersions`, because the wizard judges upgrade, downgrade or
     * reinstall before any PHP exists on the machine. That file is the only Pascal copy, and
     * the installer `#include`s it rather than restating it.
     *
     * Nothing executes Pascal in PHPUnit, so the two are held together by a gate rather than
     * by a promise to remember:
     *
     *  - {@see \Tests\Unit\Core\AppVersionTest::versionOrderingProvider()} is the fixture table
     *    and the authority for it;
     *  - `version-compare-check.iss` compiles a throwaway executable that runs those exact rows
     *    through the Pascal code and reports `PASS (n rows)`;
     *  - {@see \Tests\Unit\Deployment\VersionCompareParityTest} fails the build if either table
     *    gains, loses or edits a row without the other.
     *
     * Add the row here first, add it there, and re-run the prover.
     */
    public static function compare(string $a, string $b): int
    {
        return self::core($a) <=> self::core($b);
    }

    /**
     * Whether `$candidate` is a later release than `$current`, which is the update check's
     * whole question, named so a call site reads as the decision it is making rather than as
     * an unexplained `> 0`.
     *
     * `$current` defaults to this build.
     */
    public static function isNewerThan(string $candidate, ?string $current = null): bool
    {
        return self::compare($candidate, $current ?? self::full()) > 0;
    }

    /**
     * The numeric triple and the build number as a comparable list, so `'0.2.0.1845-beta'`
     * becomes `[0, 2, 0, 1845]` and `'0.2.0-beta'` becomes `[0, 2, 0, 0]`.
     *
     * PHP compares equal-length integer lists element by element, which is the ordering
     * wanted, so the whole comparison is one `<=>` in {@see compare()}.
     *
     * Exactly four segments are taken, so a fifth falls off here. The Pascal mirror reads the
     * same four, by looping its segment reader from 1 to 4.
     *
     * @return array{int, int, int, int}
     */
    private static function core(string $version): array
    {
        // Everything from the first '-', a pre-release, or '+', build metadata, sits outside
        // the core. A leading 'v' is accepted because display() emits one and a feed author
        // will eventually copy that form into a manifest.
        $core = ltrim(trim($version), 'vV');
        $core = (string) preg_replace('/[-+].*$/', '', $core);
        $parts = explode('.', $core);

        return [
            self::segment($parts[0] ?? ''),
            self::segment($parts[1] ?? ''),
            self::segment($parts[2] ?? ''),
            self::segment($parts[3] ?? ''),
        ];
    }

    /**
     * One dotted segment as a number, or 0 for anything that is not a plain run of at most
     * {@see MAX_SEGMENT_DIGITS} digits.
     *
     * Every clause here exists to agree with the Pascal mirror on a malformed segment, which
     * is the only place two implementations of one rule can quietly disagree, since the
     * well-formed cases were never in doubt. Each is measured against the real `StrToIntDef`
     * in `version-compare.iss` rather than assumed:
     *
     *  - `ctype_digit` rather than an `(int)` cast, because Pascal refuses a partly-numeric
     *    string, turning `1abc` into 0, where the cast takes its leading digits.
     *  - The length cap, because `StrToIntDef` parses into a 32-bit Integer and returns its
     *    default on overflow, so `99999999999` is 0 there and a very large number here. A
     *    hand-edited manifest could then sort as the newest release in PHP and the oldest in
     *    the wizard, which is the pair of answers that offers an update the installer calls a
     *    downgrade.
     *
     * Two cases go the other way, because Pascal's `StrToIntDef` accepts `$FF` and `0xFF` as
     * hex and a leading `+`, and they are refused on that side rather than admitted here. Nine
     * digits is far more version than anyone will ship, so the cap costs nothing real.
     */
    private static function segment(string $raw): int
    {
        $raw = trim($raw);

        return ctype_digit($raw) && strlen($raw) <= self::MAX_SEGMENT_DIGITS ? (int) $raw : 0;
    }

    /**
     * The most digits a version segment may have before it stops being a version.
     *
     * It is nine, because that is what fits in the 32-bit Integer the Pascal mirror parses
     * with, as {@see segment()} says. It is a parity constraint rather than a policy about
     * version numbers.
     */
    private const int MAX_SEGMENT_DIGITS = 9;
}
