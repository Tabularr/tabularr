<?php

declare(strict_types=1);

namespace Tests\Unit\Config\Loading;

use App\Config\AppDataRoot;
use App\Config\Config;
use App\Config\Loading\DatabaseDirectoryPreflight;
use App\Config\Loading\DirectoryValidator;
use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Diagnostics\FilesystemTypeReader;
use App\Core\Files\AppDirectories;
use App\Core\Files\ConfiguredMounts;
use App\Core\Files\DirectoryWriteProbe;
use App\Core\Files\WriteProbeResult;
use App\Core\Files\WriteProbeStatus;
use App\Core\Lifecycle\LaunchId;
use App\Core\Lifecycle\LaunchLatch;
use App\Core\Logging\BootError;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\PathReachability;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\HeldPathAnswerProbe;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class DirectoryValidatorTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $tempRoot;
    private string $dataRoot;
    /** @var array<int, string> */
    private array $originalArgv = [];
    /**
 * Every line the validator reported, captured off the real STDERR.
 *
 * The capture is not a convenience. It is what makes this file mutatable.
 * `DirectoryValidator` reports every refusal through {@see BootError::log()}, which always
 * writes to stderr because a detached worker's stderr redirect is its log. Run unredirected,
 * this file put 2,232 bytes there, and Infection reads a non-empty STDERR as a failing suite:
 * it refused `src/Config/Loading` outright while PHPUnit printed `OK` two lines above the
 * refusal (docs/TESTING.md "Mutation testing traps", trap 8), so four of the directory's five
 * files could be graded and this one could not. Capturing keeps the lines assertable instead
 * of merely silencing them.
 *
 * @var list<string>
 */
    private array $bootErrorLines = [];

    protected function setUp(): void
    {
        $this->tempRoot = $this->createTemporaryDirectory('dirvalidator');

        // Pin the data root inside the fixture: the validator creates the root's
        // subdirectories, which must never land in the real <app>/data.
        $this->dataRoot = $this->tempRoot . '/root';
        putenv(AppDataRoot::ENV_VAR . '=' . $this->dataRoot);
        AppDataRoot::resetForTests();

        /** @var array<int, string> $argv */
        $argv = $GLOBALS['argv'] ?? [];
        $this->originalArgv = $argv;
        $GLOBALS['argv'] = ['bin/mediainfo-sync'];

        $this->bootErrorLines = [];
        BootError::setStderrSink(function (string $text): void {
            $this->bootErrorLines[] = $text;
        });
    }

    protected function tearDown(): void
    {
        // Static, process-wide: a leaked sink silences boot errors for every later test.
        BootError::setStderrSink(null);
        LaunchId::overrideForTests(null);
        $GLOBALS['argv'] = $this->originalArgv;
        putenv(AppDataRoot::ENV_VAR);
        AppDataRoot::resetForTests();
    }

    /**
 * @param array<string, mixed> $globalConfig
 * @param list<array<string, mixed>> $libraries
 * @param list<array<string, mixed>> $connections
 */
    private function buildConfig(array $globalConfig, array $libraries = [], array $connections = []): Config
    {
        $configPath = $this->tempRoot . '/config.json';
        file_put_contents($configPath, json_encode([
            'schema_version' => 2,
            'global_config'  => $globalConfig,
            'connections'    => $connections,
            'libraries'      => $libraries,
            'defaults'       => ['mediainfo_workers' => 1],
        ], JSON_THROW_ON_ERROR));

        return new Config([], $configPath);
    }

    /** Everything the validator reported, as one string. */
    private function reported(): string
    {
        return implode('', $this->bootErrorLines);
    }

    /** The app starts and says which library, in the sentence a save has. */
    public function testALibraryPathThatNamesNoFolderIsAWarningAndNoRefusalToStart(): void
    {
        $config = $this->buildConfig([], [
            ['id' => 'films', 'name' => 'Films', 'paths' => [['path' => ' /', 'media_type' => 'movie'], ['path' => $this->tempRoot, 'media_type' => 'movie']]],
        ]);

        $result = (new DirectoryValidator())->validate($config);

        self::assertFalse($result->isFailure() && str_contains($result->getMessage(), 'Library path'));
        self::assertStringContainsString('Library path cannot be empty for library: films', $this->reported());
    }

    public function testValidConfigurationPasses(): void
    {
        foreach (['logs', 'db', 'trash', 'temp'] as $sub) {
            mkdir($this->tempRoot . '/' . $sub, 0777, true);
        }
        $config = $this->buildConfig([
            'log_dir'   => $this->tempRoot . '/logs',
            'db_dir'    => $this->tempRoot . '/db',
            'trash_dir' => $this->tempRoot . '/trash',
            'temp_dir'  => $this->tempRoot . '/temp',
        ]);

        $result = (new DirectoryValidator())->validate($config);
        $this->assertTrue($result->isSuccess());
    }

    /**
 * A CIFS/SMB database directory fails the boot gate. The shape this covers is the
 * .deb, the tarball and every CLI entry point; `bin/provision.php` runs the same check
 * earlier for the container, where it is the only place a refusal reaches `docker logs`.
 *
 * The mount table is a fixture rather than the machine's own: the assertion is about
 * the gate's verdict, and taking it from the host would make this test pass or fail by
 * where the developer's temp directory happens to live.
 */
    public function testACifsDatabaseDirectoryFailsTheGate(): void
    {
        foreach (['logs', 'db'] as $sub) {
            mkdir($this->tempRoot . '/' . $sub, 0777, true);
        }
        $config = $this->buildConfig([
            'log_dir' => $this->tempRoot . '/logs',
            'db_dir'  => $this->tempRoot . '/db',
        ]);

        $mountsPath = $this->tempRoot . '/mounts';
        file_put_contents($mountsPath, implode("\n", [
            '/dev/sda2 / ext4 rw 0 0',
            '//nas/share ' . PathNormalizer::normalize($this->tempRoot . '/db') . ' cifs rw 0 0',
        ]) . "\n");

        $validator = new DirectoryValidator(
            new DatabaseDirectoryPreflight(new FilesystemTypeReader($mountsPath, HostPlatform::Linux)),
        );

        $this->assertTrue($validator->validate($config)->isFailure());
    }

    /**
     * The database under its old file name alone fails the gate before anything opens it, so
     * a CLI run stops with the instruction rather than creating an empty database.
     */
    public function testADatabaseUnderItsOldFileNameAloneFailsTheGate(): void
    {
        foreach (['logs', 'db'] as $sub) {
            mkdir($this->tempRoot . '/' . $sub, 0777, true);
        }
        file_put_contents($this->tempRoot . '/db/' . DatabaseDirectoryPreflight::RENAMED_DATABASE_FILE, 'x');
        $config = $this->buildConfig([
            'log_dir' => $this->tempRoot . '/logs',
            'db_dir'  => $this->tempRoot . '/db',
        ]);
        $previous = getenv(MainDatabase::PATH_ENVIRONMENT_VARIABLE);
        putenv(MainDatabase::PATH_ENVIRONMENT_VARIABLE);
        try {
            $result = (new DirectoryValidator())->validate($config);
        } finally {
            putenv(MainDatabase::PATH_ENVIRONMENT_VARIABLE . ($previous === false ? '' : '=' . $previous));
        }

        $this->assertTrue($result->isFailure());
        $this->assertStringContainsString('rename media_library.db to tabularr.db', $this->reported());
        $this->assertFileDoesNotExist($this->tempRoot . '/db/' . MainDatabase::DEFAULT_FILE_NAME);
    }

    /** An NFS database directory is a warning, so the boot gate still passes. */
    public function testAnNfsDatabaseDirectoryDoesNotFailTheGate(): void
    {
        foreach (['logs', 'db'] as $sub) {
            mkdir($this->tempRoot . '/' . $sub, 0777, true);
        }
        $config = $this->buildConfig([
            'log_dir' => $this->tempRoot . '/logs',
            'db_dir'  => $this->tempRoot . '/db',
        ]);

        $mountsPath = $this->tempRoot . '/mounts';
        file_put_contents($mountsPath, implode("\n", [
            '/dev/sda2 / ext4 rw 0 0',
            '192.0.2.10:/tank ' . PathNormalizer::normalize($this->tempRoot . '/db') . ' nfs4 rw 0 0',
        ]) . "\n");

        $validator = new DirectoryValidator(
            new DatabaseDirectoryPreflight(new FilesystemTypeReader($mountsPath, HostPlatform::Linux)),
        );

        $this->assertTrue($validator->validate($config)->isSuccess());
    }

    public function testMissingExplicitDirectoryFails(): void
    {
        mkdir($this->tempRoot . '/logs', 0777, true);
        $config = $this->buildConfig([
            'log_dir' => $this->tempRoot . '/logs',
            'db_dir'  => $this->tempRoot . '/nonexistent-db',
        ]);

        $result = (new DirectoryValidator())->validate($config);
        $this->assertTrue($result->isFailure());
    }

    /**
 * A missing library path must NOT fail the boot.
 *
 * On CLI a failure here is `exit(1)` from Bootstrap::initialize(), which happens before
 * the container exists and therefore before TaskWorkerRunner can install the guard that
 * marks a job failed. A task worker spawned for a library scan died right there: the job
 * stayed `starting`, the UI showed a scan running, and nothing ever reported an error.
 * The "hang" this behavior was changed for. Media lives on mounts that can be offline
 * or belong to another machine, and refusing to run a scan over them is the scanner's
 * job (see {@see \App\Library\Scanner\ScanScopeResolver}), where it can be reported.
 */
    public function testMissingLibraryPathIsAWarningNotABootFailure(): void
    {
        mkdir($this->tempRoot . '/logs', 0777, true);
        $config = $this->buildConfig(
            ['log_dir' => $this->tempRoot . '/logs'],
            [['id' => 'a', 'name' => 'A', 'paths' => [['path' => $this->tempRoot . '/no-such-media', 'media_type' => 'movie']]]],
        );

        $result = (new DirectoryValidator())->validate($config);
        $this->assertTrue($result->isSuccess());
    }

    /** The app's own directories stay fatal. Their absence really does break the process. */
    public function testMissingAppDirectoryStillFailsEvenAlongsideAMissingLibraryPath(): void
    {
        mkdir($this->tempRoot . '/logs', 0777, true);
        $config = $this->buildConfig(
            [
                'log_dir' => $this->tempRoot . '/logs',
                'db_dir'  => $this->tempRoot . '/nonexistent-db',
            ],
            [['id' => 'a', 'name' => 'A', 'paths' => [['path' => $this->tempRoot . '/no-such-media', 'media_type' => 'movie']]]],
        );

        $result = (new DirectoryValidator())->validate($config);
        $this->assertTrue($result->isFailure());
    }

    public function testCreatesDataSubdirectories(): void
    {
        $config = $this->buildConfig([]);

        $result = (new DirectoryValidator())->validate($config);

        $this->assertTrue($result->isSuccess());
        foreach (['logs', 'databases', 'temp', 'transcode', 'backups', 'runtime', 'tasks'] as $sub) {
            $this->assertDirectoryExists($this->dataRoot . '/' . $sub);
        }
        // Trash is disabled until the user configures trash_dir. Never auto-created.
        $this->assertDirectoryDoesNotExist($this->dataRoot . '/trash');
    }

    /**
 * A data subdirectory that already exists is skipped. And skipping it does not
 * abandon the ones after it.
 *
 * The partial state is the normal one, not the exotic one: every boot after the first
 * finds the root and all six subdirectories present, and a *restore* or an upgrade
 * finds some of them. A `break` in place of the `continue` means the tree is completed
 * only on a boot that starts from nothing. So the very first run passes and the run
 * that has to repair a half-restored data root silently creates nothing.
 *
 * Kills `DirectoryValidator:179:Continue_`.
 */
    public function testTheDataTreeIsCompletedWhenPartOfItAlreadyExists(): void
    {
        // Root and the first subdirectory present; the remaining five are not.
        mkdir($this->dataRoot . '/logs', 0777, true);

        $result = (new DirectoryValidator())->validate($this->buildConfig([]));

        self::assertTrue($result->isSuccess());
        foreach (['databases', 'temp', 'transcode', 'backups', 'runtime'] as $sub) {
            self::assertDirectoryExists(
                $this->dataRoot . '/' . $sub,
                'an existing sibling must not stop the sweep',
            );
        }
    }


    // What the validator SAYS. Reachable only through the stderr seam


    /**
 * Every configured directory is checked by name, and every missing one is named.
 *
 * The verdict alone cannot see this: `$hasFatal` is one boolean for six directories,
 * so dropping `'Log'` from the map, deleting the log call, or turning the loop's
 * `continue` into a `break` all leave a failing Result behind and a boot that reports
 * half of what is wrong. That is the difference between an operator fixing one
 * directory and fixing all of them. On a headless CLI boot this line is all they get.
 *
 * Kills `DirectoryValidator:90:ArrayItemRemoval` (the `Log` row dropped),
 * `:103:MethodCallRemoval` (no line at all) and `:105:Continue_` (`break`. The first
 * missing directory is the last one reported).
 */
    public function testEveryMissingConfiguredDirectoryIsNamedNotJustTheFirst(): void
    {
        $config = $this->buildConfig([
            'log_dir' => $this->tempRoot . '/no-such-logs',
            'db_dir'  => $this->tempRoot . '/no-such-db',
        ]);

        $result = (new DirectoryValidator())->validate($config);

        self::assertTrue($result->isFailure());
        $reported = $this->reported();
        self::assertStringContainsString('Log folder does not exist: ' . PathNormalizer::forDisplay($this->tempRoot . '/no-such-logs'), $reported);
        self::assertStringContainsString('Db folder does not exist: ' . PathNormalizer::forDisplay($this->tempRoot . '/no-such-db'), $reported);
    }

    /**
 * An unset directory is SKIPPED, and skipping it does not end the sweep.
 *
 * `trash_dir` is the one getter with no data-root fallback. Trash stays disabled
 * until the user points it at the media filesystem. So `''` reaches this loop on
 * every default install, and it sits fourth of six. A `break` there would take
 * `Temp` and `Transcode` with it on every boot that has ever run.
 *
 * Kills `DirectoryValidator:100:Continue_`.
 */
    public function testAnUnsetDirectoryIsSkippedWithoutEndingTheSweep(): void
    {
        mkdir($this->tempRoot . '/logs', 0777, true);
        $config = $this->buildConfig([
            'log_dir'   => $this->tempRoot . '/logs',
            'db_dir'    => $this->tempRoot . '/logs',
            'trash_dir' => '',
            'temp_dir'  => $this->tempRoot . '/no-such-temp',
        ]);

        $result = (new DirectoryValidator())->validate($config);

        self::assertTrue($result->isFailure(), 'a folder AFTER the unset one must still be checked');
        self::assertStringContainsString('Temp folder does not exist', $this->reported());
        self::assertStringNotContainsString('Trash folder', $this->reported(), 'an unset folder is not a missing one');
    }

    /**
 * A directory that IS writable is not reported as unwritable.
 *
 * The negation is invisible to the verdict. An unwritable directory is a WARNING,
 * not fatal. So the only symptom of a flipped test is a boot log that cries wolf
 * about every directory on a healthy install.
 *
 * Kills `DirectoryValidator:107:LogicalNot`.
 */
    public function testAWritableDirectoryIsNotReportedAsUnwritable(): void
    {
        foreach (['logs', 'db'] as $sub) {
            mkdir($this->tempRoot . '/' . $sub, 0777, true);
        }
        $config = $this->buildConfig([
            'log_dir' => $this->tempRoot . '/logs',
            'db_dir'  => $this->tempRoot . '/db',
        ]);

        self::assertTrue((new DirectoryValidator())->validate($config)->isSuccess());
        self::assertStringNotContainsString('is not writable', $this->reported());
    }

    /**
 * The database preflight's finding is reported, and its severity follows `refuses`.
 *
 * A CIFS database directory does not fail, it HANGS: the app creates a 0-byte database
 * and never serves. This line is the only warning anybody gets, and the ERROR/WARNING
 * split is what separates "the app refused to start, here is why" from a note beside a
 * boot that continued. Swapping them logs a refusal at WARNING, where
 * `BootErrorHealthCheck` and every log filter treat it as advisory.
 *
 * Kills `DirectoryValidator:85:MethodCallRemoval` and `:85:Ternary`.
 */
    public function testThePreflightFindingIsLoggedAtTheSeverityItsRefusalImplies(): void
    {
        foreach (['logs', 'db'] as $sub) {
            mkdir($this->tempRoot . '/' . $sub, 0777, true);
        }
        $config = $this->buildConfig([
            'log_dir' => $this->tempRoot . '/logs',
            'db_dir'  => $this->tempRoot . '/db',
        ]);

        $mountsPath = $this->tempRoot . '/mounts';
        file_put_contents($mountsPath, implode("\n", [
            '/dev/sda2 / ext4 rw 0 0',
            '//nas/share ' . PathNormalizer::normalize($this->tempRoot . '/db') . ' cifs rw 0 0',
        ]) . "\n");

        $refusing = new DirectoryValidator(
            new DatabaseDirectoryPreflight(new FilesystemTypeReader($mountsPath, HostPlatform::Linux)),
        );
        self::assertTrue($refusing->validate($config)->isFailure());
        self::assertMatchesRegularExpression('/^\[ERROR\]/', $this->reported(), 'a refusal is an ERROR');

        $this->bootErrorLines = [];
        file_put_contents($mountsPath, implode("\n", [
            '/dev/sda2 / ext4 rw 0 0',
            '192.0.2.10:/tank ' . PathNormalizer::normalize($this->tempRoot . '/db') . ' nfs4 rw 0 0',
        ]) . "\n");

        $warning = new DirectoryValidator(
            new DatabaseDirectoryPreflight(new FilesystemTypeReader($mountsPath, HostPlatform::Linux)),
        );
        self::assertTrue($warning->validate($config)->isSuccess());
        self::assertMatchesRegularExpression('/^\[WARNING\]/', $this->reported(), 'a non-refusing finding is a WARNING');
    }

    /**
 * Every missing library path is reported. All of them, as WARNINGs.
 *
 * This whole branch is invisible to the Result by design: a missing library path is
 * never fatal (see the test above), so the warning IS the behavior. Nothing in this
 * file could see it before the stderr seam existed, which is why the library loop had
 * nine surviving mutants that each silence it a different way: never entering either
 * loop, inverting the skip guard, inverting the `is_dir` test, deleting the log call,
 * and stopping after the first path.
 *
 * Kills `DirectoryValidator:64:Coalesce` (the libraries never reach the normalizer),
 * `:132`/`:133:Foreach_`, `:135:Identical`, `:135:LogicalOrNegation`,
 * `:135:LogicalOrAllSubExprNegation`, `:138:LogicalNot`, `:144:MethodCallRemoval`
 * and `:153:Continue_`.
 */
    public function testEveryMissingLibraryPathIsReportedAsAWarning(): void
    {
        mkdir($this->tempRoot . '/logs', 0777, true);
        // The normalizer canonicalizes separators before the validator ever sees a path,
        // so the message names the normalized spelling. Assert against that, not against
        // the Windows-flavored string this test typed in.
        $first  = PathNormalizer::normalize($this->tempRoot . '/no-such-media-one');
        $second = PathNormalizer::normalize($this->tempRoot . '/no-such-media-two');
        $config = $this->buildConfig(
            ['log_dir' => $this->tempRoot . '/logs'],
            [['id' => 'a', 'name' => 'A', 'paths' => [
                ['path' => $first, 'media_type' => 'movie'],
                ['path' => $second, 'media_type' => 'movie'],
            ]]],
        );

        self::assertTrue((new DirectoryValidator())->validate($config)->isSuccess());

        $reported = $this->reported();
        self::assertStringContainsString('Library path does not exist: ' . PathNormalizer::forDisplay($first), $reported);
        self::assertStringContainsString('Library path does not exist: ' . PathNormalizer::forDisplay($second), $reported);
        self::assertSame(2, substr_count($reported, 'Library path does not exist'), 'one line per path, no more');
        self::assertStringNotContainsString('[ERROR]', $reported, 'a missing library path is never an error');
    }

    /**
     * A library path or trash directory under an automount still idle after the probe asked
     * it is a share that failed to mount. Each further question asks systemd for another
     * mount, and on Debian 13 on 2026-11-11 this check and its reason asked four more times per
     * process. The path is reported as not mounted and asked nothing more.
     */
    public function testAPathUnderAnIdleAutomountIsReportedAndNotAsked(): void
    {
        mkdir($this->tempRoot . '/logs', 0777, true);
        $point = PathNormalizer::normalize($this->tempRoot . '/auto');
        $library = $point . '/Films';
        $trash = $point . '/.trash';
        $table = $this->tempRoot . '/mounts';
        file_put_contents($table, "/dev/sda1 / ext4 rw 0 0
systemd-1 {$point} autofs rw,relatime,fd=60,direct 0 0
");
        $config = $this->buildConfig(
            ['log_dir' => $this->tempRoot . '/logs', 'trash_dir' => $trash],
            [['id' => 'a', 'name' => 'A', 'paths' => [['path' => $library, 'media_type' => 'movie']]]],
        );

        $result = (new DirectoryValidator(configuredMounts: new ConfiguredMounts('/nonexistent/fstab', $table)))->validate($config);

        self::assertTrue($result->isSuccess());
        $reported = $this->reported();
        self::assertStringContainsString('Library path did not mount: ' . PathNormalizer::forDisplay($library) . '. The share mounted on demand at ' . PathNormalizer::forDisplay($point) . ' did not mount', $reported);
        self::assertStringContainsString('Trash folder did not mount: ' . PathNormalizer::forDisplay($trash) . '.', $reported);
        self::assertStringNotContainsString('does not exist', $reported);
        self::assertStringNotContainsString('[ERROR]', $reported);
    }

    /** A library path that DOES exist produces no line at all. */
    public function testAnExistingLibraryPathIsNotReported(): void
    {
        mkdir($this->tempRoot . '/logs', 0777, true);
        mkdir($this->tempRoot . '/media', 0777, true);
        $config = $this->buildConfig(
            ['log_dir' => $this->tempRoot . '/logs'],
            [['id' => 'a', 'name' => 'A', 'paths' => [['path' => $this->tempRoot . '/media', 'media_type' => 'movie']]]],
        );

        self::assertTrue((new DirectoryValidator())->validate($config)->isSuccess());
        self::assertStringNotContainsString('Library path does not exist', $this->reported());
    }

    /**
 * The reason is appended to the path, in that order, behind its own separator.
 *
 * "Does not exist" is true of a misspelled folder, a mapped network drive that exists
 * only for the person who typed it, and a mount whose whole subtree is gone. Three
 * different things to do about it. The sentence {@see PathReachability} produces is the
 * half that says which, so a message that drops it, reorders it, or emits a bare
 * `. ` is the failure this line exists to prevent.
 *
 * Kills `DirectoryValidator:148:Ternary`, `:148:Concat` and both
 * `:148:ConcatOperandRemoval`.
 */
    public function testTheUnreachabilityReasonIsAppendedAfterThePath(): void
    {
        mkdir($this->tempRoot . '/logs', 0777, true);
        $missing = PathNormalizer::normalize($this->tempRoot . '/no-such-media');
        $reason  = PathReachability::explain($missing, mountsUnknown: true);
        self::assertNotSame('', $reason, 'this case needs a path the explainer has something to say about');

        $config = $this->buildConfig(
            ['log_dir' => $this->tempRoot . '/logs'],
            [['id' => 'a', 'name' => 'A', 'paths' => [['path' => $missing, 'media_type' => 'movie']]]],
        );

        // The verdict is not what this case is about. A missing library path is never
        // fatal. But a Result may not be dropped on the floor either.
        self::assertTrue((new DirectoryValidator())->validate($config)->isSuccess());

        self::assertStringContainsString(
            'Library path does not exist: ' . PathNormalizer::forDisplay($missing) . '. ' . $reason,
            $this->reported(),
        );
    }

    /**
     * A library folder that is missing below a folder that exists is a renamed folder or a share
     * mounted above it that is away, and only the scan's record of the mounts it saw tells the
     * two apart. That record is in the database, which this check runs before, so the line at
     * the start of every process names both and leaves the verdict to the library scan. On guest
     * 802 on 2026-12-03 the start said "probably renamed" about a library under a share mounted
     * by hand that had unmounted, while the scan's own line said nothing was mounted there.
     */
    public function testAFolderMissingBelowOneThatExistsIsNotCalledRenamedAtTheStart(): void
    {
        mkdir($this->tempRoot . '/logs', 0777, true);
        mkdir($this->tempRoot . '/above', 0777, true);
        $missing = PathNormalizer::normalize($this->tempRoot . '/above/Delay');
        $config = $this->buildConfig(
            ['log_dir' => $this->tempRoot . '/logs'],
            [['id' => 'a', 'name' => 'A', 'paths' => [['path' => $missing, 'media_type' => 'movie']]]],
        );

        self::assertTrue((new DirectoryValidator())->validate($config)->isSuccess());

        $reported = $this->reported();
        self::assertStringContainsString('Library path does not exist: ' . PathNormalizer::forDisplay($missing) . '.', $reported);
        self::assertStringNotContainsString('probably renamed', $reported);
        self::assertStringContainsString('a share mounted on ' . PathNormalizer::forDisplay(PathNormalizer::normalize($this->tempRoot . '/above')) . ' is not mounted now', $reported);
        self::assertStringContainsString('the next library scan of it says which', $reported);
    }

    /**
 * A connection reaches the library normalizer, which is what lets a path claim one.
 *
 * `normalizeLibraryPaths()` rejects a `connection_config_key` it cannot resolve, and
 * `validate()` turns that rejection into a thrown `RuntimeException`. A hard boot
 * failure. So handing the normalizer an empty connection map breaks exactly the
 * installs that have Servarr configured, and every test that omits connections passes
 * regardless.
 *
 * Kills `DirectoryValidator:60:Coalesce` (`$document['connections'] ?? []` swapped to
 * `[] ?? $document['connections']`, which is always `[]`).
 */
    public function testADeclaredConnectionIsAvailableToTheLibraryPathsThatClaimIt(): void
    {
        mkdir($this->tempRoot . '/logs', 0777, true);
        mkdir($this->tempRoot . '/media', 0777, true);
        $config = $this->buildConfig(
            ['log_dir' => $this->tempRoot . '/logs'],
            [['id' => 'a', 'name' => 'A', 'paths' => [[
                'path'                  => $this->tempRoot . '/media',
                'media_type'            => 'series',
                'connection_config_key' => 'sonarr_main',
            ]]]],
            [['id' => 'sonarr_main', 'type' => 'sonarr', 'address' => '127.0.0.1', 'port' => 8989]],
        );

        self::assertTrue((new DirectoryValidator())->validate($config)->isSuccess());
    }

    /** A config.json that lost its connections still starts, so Settings can name them. */
    public function testALibraryPathThatNamesAMissingConnectionStarts(): void
    {
        mkdir($this->tempRoot . '/logs', 0777, true);
        mkdir($this->tempRoot . '/media', 0777, true);
        $config = $this->buildConfig(
            ['log_dir' => $this->tempRoot . '/logs'],
            [['id' => 'a', 'name' => 'A', 'paths' => [[
                'path'          => $this->tempRoot . '/media',
                'media_type'    => 'series',
                'connection_id' => 'sonarr_main',
                'media_servers' => ['plex_main'],
            ]]]],
        );

        self::assertTrue((new DirectoryValidator())->validate($config)->isSuccess());
    }

    /**
 * A data directory that cannot be created is reported, once per directory.
 *
 * The guard is `!@mkdir(...) && !is_dir($dir)`. The `@` and the second half exist so a
 * directory another process created in the same instant is not reported as a failure.
 * Every way of breaking that pair silences the report entirely, and this is the only
 * line an install with an unwritable data root ever produces: the validator returns
 * SUCCESS here (a data subdirectory it could not create is a warning, not the fatal
 * "configured directory missing" above), so the Result cannot see it either.
 *
 * The parent is a regular FILE, which is the one way to make `mkdir` fail identically
 * on Windows and Linux without depending on permissions the test runner may hold.
 *
 * Kills both `DirectoryValidator:181:LogicalNot`, `:181:LogicalAndNegation` and
 * `:181:LogicalAndAllSubExprNegation`.
 */
    public function testADataDirectoryThatCannotBeCreatedIsReported(): void
    {
        $blocker = $this->tempRoot . '/blocker';
        file_put_contents($blocker, 'not a folder');

        putenv(AppDataRoot::ENV_VAR . '=' . $blocker . '/root');
        AppDataRoot::resetForTests();

        mkdir($this->tempRoot . '/logs', 0777, true);
        $config = $this->buildConfig([
            'log_dir' => $this->tempRoot . '/logs',
            'db_dir'  => $this->tempRoot . '/logs',
        ]);

        // The verdict says only that SOMETHING under the data root is missing: the
        // uncreatable subdirectories are also the fallback targets of `db_backup_dir`,
        // `temp_dir` and `transcode_dir`, so the loop above reports them as missing
        // configured directories and the boot is refused. Which of the seven creations
        // failed, and that they failed to be CREATED rather than merely being absent,
        // is in the lines and nowhere else.
        self::assertTrue((new DirectoryValidator())->validate($config)->isFailure());

        $reported = $this->reported();
        self::assertStringContainsString('Failed to create folder: ' . PathNormalizer::forDisplay($blocker . '/root'), $reported);
        self::assertStringContainsString('Failed to create folder: ' . PathNormalizer::forDisplay($blocker . '/root/logs'), $reported);
        self::assertStringContainsString('[WARNING]', $reported, 'an uncreatable data subdirectory is a warning');
    }

    /**
     * Every app directory this install has is measured, including the runtime directory,
     * which is not configurable and so is absent from the configured list.
     *
     * Trash is absent here because this fixture leaves it unset, which is the shipped
     * default. An unconfigured directory is not probed, because there is nothing to probe.
     */
    public function testEveryConfiguredDirectoryAndTheRuntimeDirectoryIsProbed(): void
    {
        foreach (['logs', 'db', 'temp'] as $sub) {
            mkdir($this->tempRoot . '/' . $sub, 0777, true);
        }
        $config = $this->buildConfig([
            'log_dir'  => $this->tempRoot . '/logs',
            'db_dir'   => $this->tempRoot . '/db',
            'temp_dir' => $this->tempRoot . '/temp',
        ]);

        $validator = new DirectoryValidator();
        self::assertTrue($validator->validate($config)->isSuccess());

        $probed = array_keys($validator->writeProbes());
        sort($probed);
        self::assertSame(['Db', 'DbBackup', 'Log', 'Runtime', 'Temp', 'Transcode'], $probed);
        foreach ($validator->writeProbes() as $label => $probe) {
            self::assertTrue($probe->isWritable(), $label . ' should have probed writable.');
        }
    }

    /** Nothing is probed before validate() runs, so nobody can store a verdict never taken. */
    public function testNothingIsProbedBeforeValidateRuns(): void
    {
        self::assertSame([], (new DirectoryValidator())->writeProbes());
    }

    /**
     * The probe writes a file and takes it away again.
     *
     * A leftover per directory per boot is the difference between measuring writability and
     * littering the install with the evidence that it was measured.
     */
    public function testTheProbeLeavesNothingBehindInTheDirectoriesItMeasured(): void
    {
        mkdir($this->tempRoot . '/logs', 0777, true);
        $config = $this->buildConfig(['log_dir' => $this->tempRoot . '/logs']);

        self::assertTrue((new DirectoryValidator())->validate($config)->isSuccess());

        self::assertSame(
            [],
            array_values(array_diff((array) scandir($this->tempRoot . '/logs'), ['.', '..'])),
        );
    }

    /**
     * A directory that refuses a write is reported with the operating system's own reason,
     * and never stops the boot.
     *
     * Refusing to boot over the transcode directory would take the Status page that names
     * the fault down with it, so the line is a WARNING and the features refuse by name.
     */
    public function testAnUnwritableDirectoryIsAWarningNamingTheReasonAndIsNeverFatal(): void
    {
        foreach (['logs', 'db', 'transcode'] as $sub) {
            mkdir($this->tempRoot . '/' . $sub, 0777, true);
        }
        $config = $this->buildConfig([
            'log_dir'       => $this->tempRoot . '/logs',
            'db_dir'        => $this->tempRoot . '/db',
            'transcode_dir' => $this->tempRoot . '/transcode',
        ]);

        $validator = new DirectoryValidator(
            new DatabaseDirectoryPreflight(),
            $this->probeRefusing($this->tempRoot . '/transcode', 'Permission denied'),
        );

        self::assertTrue($validator->validate($config)->isSuccess(), 'an unwritable folder never stops the boot');
        self::assertStringContainsString('[WARNING]', $this->reported());
        self::assertStringContainsString('Transcode folder is not writable', $this->reported());
        self::assertStringContainsString('Permission denied', $this->reported());
        self::assertSame(
            WriteProbeStatus::NotWritable,
            $validator->writeProbes()['Transcode']->status,
            'the verdict is held for the store, not only logged',
        );
    }

    /**
     * The two directories the app cannot run correctly without are reported as errors, so
     * the row they become is red and the line an operator greps for says ERROR.
     */
    public function testAnUnwritableDatabaseDirectoryIsAnError(): void
    {
        foreach (['logs', 'db'] as $sub) {
            mkdir($this->tempRoot . '/' . $sub, 0777, true);
        }
        $config = $this->buildConfig([
            'log_dir' => $this->tempRoot . '/logs',
            'db_dir'  => $this->tempRoot . '/db',
        ]);

        $validator = new DirectoryValidator(
            new DatabaseDirectoryPreflight(),
            $this->probeRefusing($this->tempRoot . '/db', 'Read-only file system'),
        );

        self::assertTrue($validator->validate($config)->isSuccess());
        self::assertStringContainsString('[ERROR]', $this->reported());
        self::assertStringContainsString('Db folder is not writable', $this->reported());
    }

    /** A refusal the probe found no reason for still says which directory refused. */
    public function testARefusalWithNoDetailStillNamesTheDirectory(): void
    {
        foreach (['logs', 'db'] as $sub) {
            mkdir($this->tempRoot . '/' . $sub, 0777, true);
        }
        $config = $this->buildConfig([
            'log_dir' => $this->tempRoot . '/logs',
            'db_dir'  => $this->tempRoot . '/db',
        ]);

        $validator = new DirectoryValidator(
            new DatabaseDirectoryPreflight(),
            $this->probeRefusing($this->tempRoot . '/logs', ''),
        );

        self::assertTrue($validator->validate($config)->isSuccess());
        self::assertStringContainsString('Log folder is not writable: ', $this->reported());
        self::assertStringNotContainsString('Log folder is not writable: ' . PathNormalizer::normalize($this->tempRoot . '/logs') . '.', $this->reported());
    }

    /**
     * A directory that is not there is never probed, because the existence check has already
     * answered, and that fault is fatal rather than a refusal.
     */
    public function testAMissingDirectoryIsNotProbed(): void
    {
        mkdir($this->tempRoot . '/logs', 0777, true);
        $config = $this->buildConfig([
            'log_dir' => $this->tempRoot . '/logs',
            'db_dir'  => $this->tempRoot . '/nowhere',
        ]);

        $validator = new DirectoryValidator();

        self::assertTrue($validator->validate($config)->isFailure());
        self::assertArrayNotHasKey('Db', $validator->writeProbes());
    }

    /**
     * Only the runtime directory's probe asks who owns the file it wrote, and a squashing
     * export there is an ERROR line naming the folder, the uids, the session fallback and the
     * export option. It never stops the boot, because the app runs with its sessions in temp.
     */
    public function testARuntimeDirectoryThatGivesItsFilesAwayIsAnErrorNamingTheFix(): void
    {
        foreach (['logs', 'db'] as $sub) {
            mkdir($this->tempRoot . '/' . $sub, 0777, true);
        }
        $config = $this->buildConfig([
            'log_dir' => $this->tempRoot . '/logs',
            'db_dir'  => $this->tempRoot . '/db',
        ]);
        $probe = new class extends DirectoryWriteProbe {
            /** @var list<string> */
            public array $askedOwnership = [];

            public function probe(string $directory, bool $requireOwnership = false): WriteProbeResult
            {
                if (!$requireOwnership) {
                    return WriteProbeResult::writable(1);
                }
                $this->askedOwnership[] = PathNormalizer::normalize($directory);

                return WriteProbeResult::notOwned('a file Tabularr creates there belongs to uid 1500, and Tabularr runs as uid 987', 2);
            }
        };

        $validator = new DirectoryValidator(new DatabaseDirectoryPreflight(), $probe);

        self::assertTrue($validator->validate($config)->isSuccess());
        self::assertSame([PathNormalizer::normalize($config->getDataDir() . '/runtime')], $probe->askedOwnership);
        self::assertSame(WriteProbeStatus::NotOwned, $validator->writeProbes()['Runtime']->status);
        self::assertStringContainsString('[ERROR]', $this->reported());
        self::assertStringContainsString('Runtime folder gives the files Tabularr creates to another account', $this->reported());
        self::assertStringContainsString('A file Tabularr creates there belongs to uid 1500, and Tabularr runs as uid 987', $this->reported());
        self::assertStringContainsString('kept in the system temp folder instead', $this->reported());
        self::assertStringContainsString('anonuid and anongid', $this->reported());
    }

    /** A probe that refuses exactly one directory and passes every other one. */
    private function probeRefusing(string $directory, string $detail): DirectoryWriteProbe
    {
        return new class (PathNormalizer::normalize($directory), $detail) extends DirectoryWriteProbe {
            public function __construct(
                private readonly string $refused,
                private readonly string $detail,
            ) {}

            public function probe(string $directory, bool $requireOwnership = false): WriteProbeResult
            {
                return PathNormalizer::normalize($directory) === $this->refused
                    ? WriteProbeResult::notWritable($this->detail, 3)
                    : WriteProbeResult::writable(1);
            }
        };
    }

    public function testMissingConfiguredTrashWarnsWhileMissingLogIsFatal(): void
    {
        $trash = $this->tempRoot . '/offline-trash';
        $result = (new DirectoryValidator())->validate($this->buildConfig(['trash_dir' => $trash]));
        self::assertTrue($result->isSuccess());
        self::assertStringContainsString('[WARNING]', $this->reported());
        self::assertStringContainsString('Trash folder does not exist: ' . PathNormalizer::forDisplay($trash), $this->reported());
        self::assertDirectoryDoesNotExist($trash);
        $result = (new DirectoryValidator())->validate($this->buildConfig(['log_dir' => $this->tempRoot . '/missing-log']));
        self::assertTrue($result->isFailure());
        self::assertStringContainsString('[ERROR]', $this->reported());
    }
    /**
     * A library path on a share that does not answer is skipped with one warning, and this
     * process never stats it itself, because that stat waits in the kernel for as long as
     * the share is silent. The path does not exist either, so an in-process check would have
     * said so, and the absence of that line is the proof it was not made.
     *
     * The process that claims the silence hands the warning to the logger, which makes it the
     * start's one Events row, so the boot line is not written here as well.
     */
    public function testASilentLibraryPathIsSkippedWithOneWarningAndNotCheckedHere(): void
    {
        mkdir($this->tempRoot . '/logs', 0777, true);
        $silent = PathNormalizer::normalize($this->tempRoot . '/silent-share/Movies');
        $config = $this->buildConfig(
            ['log_dir' => $this->tempRoot . '/logs'],
            [['id' => 'a', 'name' => 'A', 'paths' => [['path' => $silent, 'media_type' => 'movie']]]],
        );

        $validator = new DirectoryValidator(pathAnswerProbe: new HeldPathAnswerProbe([$silent => 1]));
        $result = $validator->validate($config);

        self::assertTrue($result->isSuccess());
        self::assertSame(PathNormalizer::forDisplay($silent) . ' did not answer within 3 seconds, so this start skipped checking it.', $validator->silenceWarning());
        $reported = $this->reported();
        self::assertStringNotContainsString('did not answer', $reported);
        self::assertStringNotContainsString('Library path does not exist', $reported);
    }

    /**
     * Every process of one start meets the same silence. The first to claim it reports it at
     * warning through the logger, and every later one writes the same line at notice, which
     * is no Events row.
     */
    public function testOneProcessOfAStartWarnsAndTheRestWriteANotice(): void
    {
        mkdir($this->tempRoot . '/logs', 0777, true);
        $silent = PathNormalizer::normalize($this->tempRoot . '/silent-share/Movies');
        $config = $this->buildConfig(
            ['log_dir' => $this->tempRoot . '/logs'],
            [['id' => 'a', 'name' => 'A', 'paths' => [['path' => $silent, 'media_type' => 'movie']]]],
        );
        $latches = $this->tempRoot . '/runtime/launch-latches';
        LaunchId::overrideForTests('launch-one');
        $boot = static fn(): DirectoryValidator => new DirectoryValidator(
            pathAnswerProbe: new HeldPathAnswerProbe([$silent => 1]),
            launchLatch: new LaunchLatch($latches),
        );

        $first = $boot();
        self::assertTrue($first->validate($config)->isSuccess());
        $second = $boot();
        self::assertTrue($second->validate($config)->isSuccess());
        $third = $boot();
        self::assertTrue($third->validate($config)->isSuccess());

        self::assertStringContainsString('did not answer', $first->silenceWarning());
        self::assertSame('', $second->silenceWarning());
        self::assertSame('', $third->silenceWarning());
        $reported = $this->reported();
        self::assertSame(2, substr_count($reported, '[NOTICE]'));
        self::assertSame(2, substr_count($reported, PathNormalizer::forDisplay($silent) . ' did not answer within 3 seconds,'));
        self::assertStringNotContainsString('[WARNING]', $reported);

        LaunchId::overrideForTests('launch-two');
        $afterRestart = $boot();
        self::assertTrue($afterRestart->validate($config)->isSuccess());
        self::assertStringContainsString('did not answer', $afterRestart->silenceWarning(), 'a new start reports again');
    }

    /** A fatal boot stops before the logger takes the warning, so the validator writes it. */
    public function testAFatalBootWritesTheSilenceItself(): void
    {
        $silent = PathNormalizer::normalize($this->tempRoot . '/silent-share/Movies');
        $config = $this->buildConfig(
            ['log_dir' => $this->tempRoot . '/missing-log'],
            [['id' => 'a', 'name' => 'A', 'paths' => [['path' => $silent, 'media_type' => 'movie']]]],
        );

        $validator = new DirectoryValidator(pathAnswerProbe: new HeldPathAnswerProbe([$silent => 1]));

        self::assertTrue($validator->validate($config)->isFailure());
        self::assertSame('', $validator->silenceWarning());
        self::assertStringContainsString('[WARNING]', $this->reported());
        self::assertStringContainsString(PathNormalizer::forDisplay($silent) . ' did not answer within 3 seconds,', $this->reported());
    }

    /** A silent path stops the asking, so the paths after it are named and left unchecked too. */
    public function testThePathsAfterASilentOneAreNamedAndLeftUnchecked(): void
    {
        mkdir($this->tempRoot . '/logs', 0777, true);
        $first = PathNormalizer::normalize($this->tempRoot . '/silent-share/Movies');
        $second = PathNormalizer::normalize($this->tempRoot . '/silent-share/Series');
        $third = PathNormalizer::normalize($this->tempRoot . '/silent-share/Music');
        $config = $this->buildConfig(
            ['log_dir' => $this->tempRoot . '/logs'],
            [['id' => 'a', 'name' => 'A', 'paths' => [
                ['path' => $first, 'media_type' => 'movie'],
                ['path' => $second, 'media_type' => 'movie'],
                ['path' => $third, 'media_type' => 'movie'],
            ]]],
        );

        $validator = new DirectoryValidator(pathAnswerProbe: new HeldPathAnswerProbe([$first => 1]));
        self::assertTrue($validator->validate($config)->isSuccess());

        self::assertSame(
            PathNormalizer::forDisplay($first) . ' did not answer within 3 seconds, so this start skipped checking it. It also skipped ' . PathNormalizer::forDisplay($second) . ' and ' . PathNormalizer::forDisplay($third)
                . ', because it checks the paths one after another and stops at the first that does not answer.',
            $validator->silenceWarning(),
            'one line for the whole silence',
        );
        self::assertStringNotContainsString('Library path does not exist', $this->reported());
    }

    /**
     * A boot gives the child's start only the patience, because every process start waits on
     * it. A child not started by then leaves the paths unchecked with one notice, which is no
     * Events row and blames no share, and no path is stated in this process.
     */
    public function testABootWhoseChildDoesNotStartInTimeSkipsThePathsWithANotice(): void
    {
        mkdir($this->tempRoot . '/logs', 0777, true);
        $path = PathNormalizer::normalize($this->tempRoot . '/share/Movies');
        $probe = new HeldPathAnswerProbe(started: false);
        $config = $this->buildConfig(
            ['log_dir' => $this->tempRoot . '/logs'],
            [['id' => 'a', 'name' => 'A', 'paths' => [['path' => $path, 'media_type' => 'movie']]]],
        );

        $validator = new DirectoryValidator(pathAnswerProbe: $probe);

        self::assertTrue($validator->validate($config)->isSuccess());
        self::assertSame(SettingsRegistry::PATH_ANSWER_PATIENCE_SECONDS, $probe->starts[0]);
        self::assertSame('', $validator->silenceWarning());
        $reported = $this->reported();
        self::assertSame(1, substr_count($reported, '[NOTICE]'));
        self::assertMatchesRegularExpression(
            '~This start skipped checking [^
]*' . preg_quote(PathNormalizer::forDisplay($path), '~') . ', because the process that asks whether they answer did not start within 3 seconds\.~',
            $reported,
        );
        self::assertStringNotContainsString('[WARNING]', $reported);
        self::assertStringNotContainsString('Library path does not exist', $reported);
    }

    /** A boot never waits longer than the patience: the first silence ends the asking. */
    public function testABootGivesUpOnTheFirstSilence(): void
    {
        mkdir($this->tempRoot . '/logs', 0777, true);
        $silent = PathNormalizer::normalize($this->tempRoot . '/silent-share/Movies');
        $probe = new HeldPathAnswerProbe([$silent => 5]);
        $config = $this->buildConfig(
            ['log_dir' => $this->tempRoot . '/logs'],
            [['id' => 'a', 'name' => 'A', 'paths' => [['path' => $silent, 'media_type' => 'movie']]]],
        );

        self::assertTrue((new DirectoryValidator(pathAnswerProbe: $probe))->validate($config)->isSuccess());

        self::assertSame([[$silent, SettingsRegistry::PATH_ANSWER_PATIENCE_SECONDS]], $probe->silences);
    }

    /**
     * A silent trash directory is neither checked nor written into, so a boot records no
     * verdict for it rather than one it could not have measured.
     */
    public function testASilentTrashDirectoryIsNeitherCheckedNorWriteProbed(): void
    {
        $trash = $this->tempRoot . '/silent-share/Trash';
        $config = $this->buildConfig(['trash_dir' => $trash]);
        $asked = AppDirectories::probed($config)['Trash'];

        $validator = new DirectoryValidator(pathAnswerProbe: new HeldPathAnswerProbe([$asked => 1]));
        $result = $validator->validate($config);

        self::assertTrue($result->isSuccess());
        self::assertStringContainsString(PathNormalizer::forDisplay($asked) . ' did not answer within 3 seconds,', $validator->silenceWarning());
        self::assertStringNotContainsString('Trash folder does not exist', $this->reported());
        self::assertArrayNotHasKey('Trash', $validator->writeProbes());
    }

    /** The trash is asked first, then each library path, with the shared patience. */
    public function testTheTrashIsAskedFirstThenEachLibraryPath(): void
    {
        mkdir($this->tempRoot . '/movies', 0777, true);
        mkdir($this->tempRoot . '/series', 0777, true);
        mkdir($this->tempRoot . '/trash', 0777, true);
        $movies = PathNormalizer::normalize($this->tempRoot . '/movies');
        $series = PathNormalizer::normalize($this->tempRoot . '/series');
        $config = $this->buildConfig(
            ['trash_dir' => $this->tempRoot . '/trash'],
            [
                ['id' => 'a', 'name' => 'A', 'paths' => [['path' => $movies, 'media_type' => 'movie']]],
                ['id' => 'b', 'name' => 'B', 'paths' => [['path' => $series, 'media_type' => 'movie']]],
            ],
        );
        $probe = new HeldPathAnswerProbe();

        self::assertTrue((new DirectoryValidator(pathAnswerProbe: $probe))->validate($config)->isSuccess());

        self::assertSame(
            [['paths' => [AppDirectories::probed($config)['Trash'], $movies, $series], 'patience' => SettingsRegistry::PATH_ANSWER_PATIENCE_SECONDS]],
            $probe->asked,
        );
    }

    /** A share that answers is checked here as before, so a missing folder is still reported. */
    public function testAnAnsweringPathIsStillCheckedHere(): void
    {
        mkdir($this->tempRoot . '/logs', 0777, true);
        $missing = PathNormalizer::normalize($this->tempRoot . '/no-such-media');
        $config = $this->buildConfig(
            ['log_dir' => $this->tempRoot . '/logs'],
            [['id' => 'a', 'name' => 'A', 'paths' => [['path' => $missing, 'media_type' => 'movie']]]],
        );

        self::assertTrue((new DirectoryValidator(pathAnswerProbe: new HeldPathAnswerProbe()))->validate($config)->isSuccess());

        self::assertStringContainsString('Library path does not exist: ' . PathNormalizer::forDisplay($missing), $this->reported());
        self::assertStringNotContainsString('did not answer', $this->reported());
    }
}
