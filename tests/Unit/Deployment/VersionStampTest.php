<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use App\Core\AppVersion;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../tools/prepare-release-core.php';

/**
 * The build number is stamped in at package time, and this is what holds that arrangement
 * together.
 *
 * `AppVersion::BUILD` is the fourth version segment, as in `0.1.0.1845-beta`, the shape Sonarr
 * and Radarr ship. It is empty in the repository and written by the packaging scripts into their
 * staged copy. See AppVersion::BUILD's docblock for why that is the design rather than a stored
 * counter someone bumps.
 *
 * That design has three failure modes, none of which announce themselves:
 *
 * 1. The constant is reshaped and the stamp silently stops matching. Both build
 * scripts guard against it themselves (a hard failure when the pattern is missing),
 * but only when someone runs a build. Which happens on release day, from a machine
 * with Inno Setup or dpkg on it. This test is the same check on every run of the suite.
 * 2. A stamped value gets committed. Then every developer checkout claims to be a
 * released build, and the number means nothing because it no longer tracks the commit.
 * 3. A script starts stamping the repository copy instead of the stage, which is the
 * same thing as (2) but arrives by itself, on whichever machine cut the last build.
 *
 * So: the committed file must carry exactly one *empty* BUILD and COMMIT, both build
 * scripts must stamp, and both must write to their staged copy. The parity of the version
 * *comparison* across languages is a different gate. {@see VersionCompareParityTest}.
 */
final class VersionStampTest extends TestCase
{
    private function read(string $relative): string
    {
        $path = dirname(__DIR__, 3) . '/' . $relative;
        self::assertFileExists($path, "{$relative} has moved; this gate is now checking nothing.");

        return (string) file_get_contents($path);
    }

    /**
 * The committed constants are empty, and spelled the way the build scripts look for.
 *
 * One assertion covering two promises, because they are the same string: the pattern
 * the stamp anchors on is `const string BUILD = '';`, so finding exactly one proves
 * both that the anchor still exists and that nothing has been stamped into it.
 *
 * Asserted against the file's *source text* rather than against the constant, on
 * purpose. `AppVersion::BUILD === ''` cannot be written anywhere in this repository:
 * PHPStan runs with `treatPhpDocTypesAsCertain: false`, folds the class-constant
 * literal, and reports the comparison as an impossible condition. So the natural way
 * to write this check fails the build instead of running. Reading the bytes sidesteps
 * that, and is a stricter promise anyway: it is the committed file that must stay
 * empty, not merely the value this process happens to have loaded.
 */
    public function testTheCommittedVersionFileIsUnstamped(): void
    {
        $source = $this->read('src/Core/AppVersion.php');

        foreach (['BUILD', 'COMMIT'] as $constant) {
            self::assertSame(
                1,
                preg_match_all("/const string {$constant} = '';/", $source),
                sprintf(
                    "src/Core/AppVersion.php must contain exactly one `const string %s = '';`. "
                    . 'Either it now carries a stamped value — which would make every checkout claim '
                    . 'to be a released build — or the declaration was reshaped, in which case the '
                    . 'packaging scripts can no longer stamp it and would ship an unstamped version.',
                    $constant,
                ),
            );
        }
    }

    /**
     * Every target writes the record `tools/prepare-release.php` checks a release against, with the
     * full commit and whether the checkout was clean.
     */
    public function testEveryTargetWritesItsBuildRecord(): void
    {
        $source = $this->read('deploy/build.ps1');

        foreach (array_keys(\ReleaseInputs::KINDS) as $kind) {
            $call = str_starts_with($kind, 'docker-') ? 'Write-BuildRecord "docker-$Architecture"' : "Write-BuildRecord '{$kind}'";
            self::assertStringContainsString($call, $source, $kind);
        }
        foreach (['kind    = $kind', 'version = $script:buildFacts.Version', 'commit  = $script:buildFacts.FullCommit', 'clean   = $script:buildFacts.Clean', 'sha256  = (Get-FileHash', 'size    = $file.Length'] as $field) {
            self::assertStringContainsString($field, $source);
        }
        self::assertStringContainsString('rev-parse HEAD', $source);
        self::assertStringContainsString('status --porcelain', $source);
    }

    /** The image says what it is, so the release command can refuse an image of another build. */
    public function testTheImageIsLabeledWithItsVersionAndCommit(): void
    {
        $dockerfile = $this->read('deploy/docker/Dockerfile');

        self::assertStringContainsString('org.opencontainers.image.version="${APP_VERSION}"', $dockerfile);
        self::assertStringContainsString('org.opencontainers.image.revision="${COMMIT_HASH}"', $dockerfile);
        self::assertStringContainsString('org.opencontainers.image.source="' . AppVersion::REPOSITORY_URL . '"', $dockerfile);
        self::assertStringContainsString("--build-arg APP_VERSION='\$(\$script:buildFacts.Version)'", $this->read('deploy/build.ps1'));
    }

    /**
 * The container image stamps the copy it carries. And refuses to build unstamped.
 *
 * Not a row in {@see buildScriptProvider} even though it is the third shape, because
 * both of that provider's assertions would be wrong here. The Dockerfile does not. And
 * *cannot*. Count commits: `.git/` is excluded from the build context by `.dockerignore`,
 * so there is no repository inside the build to count. And it has no staging directory to
 * aim at, because `COPY src ./src` has already made the image's copy the staged copy.
 * The numbers arrive as build args from `deploy/build.ps1`, which computed them where git
 * works.
 *
 * It shipped unstamped. Every image built up to 2026-08-18 reported `0.1.0-beta`
 * with no build number and no commit, while the archive saved beside it was named for
 * build 1917. So the one shape whose version was never checked was the one that had
 * none. The .deb and the .rpm call an untraceable artifact a fatal build error; this is
 * that promise, for the third shape, plus the refusal that makes it a promise rather than
 * a hope.
 */
    public function testTheContainerImageStampsTheVersionItCopiedIn(): void
    {
        $source = $this->read('deploy/docker/Dockerfile');

        foreach (['BUILD_NUMBER', 'COMMIT_HASH'] as $argument) {
            self::assertMatchesRegularExpression(
                "/^ARG {$argument}$/m",
                $source,
                sprintf(
                    'The Dockerfile no longer declares ARG %s, so nothing can be handed in and the '
                    . 'image would carry the repository\'s empty version constants — an image that '
                    . 'cannot say which commit produced it.',
                    $argument,
                ),
            );
        }

        // constant => the build arg its value comes from.
        foreach (['BUILD' => 'BUILD_NUMBER', 'COMMIT' => 'COMMIT_HASH'] as $constant => $argument) {
            self::assertStringContainsString(
                "grep -q \"const string {$constant} = '';\" src/Core/AppVersion.php",
                $source,
                sprintf(
                    'The Dockerfile must GUARD its %s stamp with a grep before the sed. sed reports '
                    . 'success whether or not it substituted anything, so a reshaped constant would '
                    . 'produce an image that looks stamped and is not — silently, and only in this '
                    . 'shape.',
                    $constant,
                ),
            );
            self::assertStringContainsString(
                sprintf(
                    "s/const string %s = '';/const string %s = '\${%s}';/",
                    $constant,
                    $constant,
                    $argument,
                ),
                $source,
                sprintf(
                    'The Dockerfile no longer stamps %s into the copied AppVersion.php from %s.',
                    $constant,
                    $argument,
                ),
            );
        }

        // The refusal. Without it the args are optional, and a hand-run `docker build` with
        // no --build-arg produces exactly the untraceable image this test exists about.
        self::assertMatchesRegularExpression(
            '/if \[ -z "\$\{BUILD_NUMBER:-\}" \] \|\| \[ -z "\$\{COMMIT_HASH:-\}" \]; then/',
            $source,
            'The Dockerfile no longer FAILS when the build args are absent. Stamping an empty '
            . 'string is not a version, and a build that quietly produces one is how this shape '
            . 'came to ship unstamped in the first place.',
        );
    }

    /**
 * `deploy/build.ps1` is what actually supplies those args.
 *
 * The Dockerfile's refusal turns a missing value into a failed build rather than a bad
 * image, so this row is not about safety. It is about the build working at all. A
 * dropped `--build-arg` here breaks `-Target docker` outright, which is the good failure;
 * this test is what names the cause.
 */
    public function testTheDockerBuildPassesTheStampDown(): void
    {
        $source = $this->read('deploy/build.ps1');

        self::assertStringContainsString(
            "--build-arg BUILD_NUMBER='\$(\$script:buildFacts.Build)'",
            $source,
            'deploy/build.ps1 no longer passes BUILD_NUMBER to the container build. The Dockerfile '
            . 'requires it — it cannot count commits itself, because .git/ is not in the build '
            . 'context — so -Target docker would fail.',
        );
        self::assertStringContainsString(
            "--build-arg COMMIT_HASH='\$(\$script:buildFacts.Commit)'",
            $source,
            'deploy/build.ps1 no longer passes COMMIT_HASH to the container build.',
        );
    }

    /**
 * The packaging scripts, with the two things each must be seen doing.
 *
 * `anchor` is the spelling that script matches the constant with (a PowerShell regex on
 * one side, a plain grep pattern on the other), and `stageVariable` is the staging
 * directory its stamp target must be built from.
 *
 * `assignment` is written as each language spells the *left-hand side* of an
 * assignment, which is not the same as how it spells a reference: PowerShell keeps the
 * sigil (`$stagedVersionFile = …`), sh drops it (`STAGED_VERSION_FILE=…`). Getting that
 * wrong makes the row match nothing and the gate pass over a script it never checked.
 *
 * There are two rows, not three, and that is the point rather than an omission: the
 * `.deb` and the `.rpm` share one stager, so there is exactly one place on the Linux
 * side where a build number is derived and stamped. Adding a third row for
 * `build-rpm.sh` would gate a script that does neither.
 *
 * @return array<string, array{script: string, anchor: string, assignment: string, stageVariable: string}>
 */
    public static function buildScriptProvider(): array
    {
        return [
            'windows installer' => [
                'script'        => 'deploy/windows/installer/build-installer.ps1',
                'anchor'        => 'const\s+string\s+BUILD',
                'assignment'    => '$stagedVersionFile',
                'stageVariable' => '$stageDir',
            ],
            'linux packages (deb + rpm)' => [
                'script'        => 'deploy/linux/stage-payload.sh',
                'anchor'        => "const string BUILD = '';",
                'assignment'    => 'STAGED_VERSION_FILE',
                'stageVariable' => '$APP_STAGE',
            ],
        ];
    }

    /**
 * Every packaging script derives the build number from git rather than from a stored value.
 *
 * The counter is `git rev-list --count`, and that is a design decision rather than an
 * implementation detail: it is what makes the number monotonic without bookkeeping,
 * identical for two builds of one commit, and recoverable for any past commit. A script
 * that started reading a file or an environment variable instead would still produce a
 * number, and the number would quietly stop meaning "this commit".
 */
    #[DataProvider('buildScriptProvider')]
    public function testEveryBuildScriptCountsCommitsWithGit(
        string $script,
        string $anchor,
        string $assignment,
        string $stageVariable,
    ): void {
        $source = $this->read($script);

        self::assertStringContainsString(
            'rev-list --count HEAD',
            $source,
            "{$script} no longer counts commits with git. The build number is defined as "
            . '`git rev-list --count`; anything else is a different number wearing its name.',
        );
        self::assertStringContainsString(
            'rev-parse --short HEAD',
            $source,
            "{$script} no longer records the commit hash alongside the build number, so a "
            . 'packaged build could not name the tree it came from.',
        );
    }

    /**
 * Every packaging script stamps, and stamps the staged copy.
 *
 * The second half is the one that matters most and is the easiest to lose: staging is
 * a copy step, so writing to the source tree instead would work perfectly, produce a
 * correct installer, and leave the stamped value sitting in the working tree to be
 * committed by the next `git add`.
 */
    #[DataProvider('buildScriptProvider')]
    public function testEveryBuildScriptStampsTheStagedCopy(
        string $script,
        string $anchor,
        string $assignment,
        string $stageVariable,
    ): void {
        $source = $this->read($script);

        self::assertStringContainsString(
            $anchor,
            $source,
            "{$script} no longer matches the BUILD constant, so it cannot be stamping it. The "
            . 'build it produces would carry no build number at all.',
        );

        // The assignment that decides WHICH file gets rewritten. Both scripts make it once,
        // out of their staging directory. That is the whole guarantee that the repository
        // copy is never touched.
        self::assertMatchesRegularExpression(
            sprintf(
                '/%s\s*=\s*[^\r\n]*%s/',
                preg_quote($assignment, '/'),
                preg_quote($stageVariable, '/'),
            ),
            $source,
            sprintf(
                '%s must build its stamp target (%s) from %s, so the file it rewrites is the '
                . 'staged copy. A stamp aimed at the repository tree would leave a stamped '
                . 'AppVersion.php in the working tree for someone to commit, and every checkout '
                . 'would then claim to be a release.',
                $script,
                $assignment,
                $stageVariable,
            ),
        );
    }
}
