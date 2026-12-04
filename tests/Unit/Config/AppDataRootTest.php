<?php

declare(strict_types=1);

namespace Tests\Unit\Config;

use App\Config\AppDataRoot;
use App\Core\Platform\HostPlatform;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Pins the data-root resolution: TABULARR_DATA_DIR when set, `<app>/data` otherwise.
 * And nothing else. The default arm is the contract that matters: a stock
 * install must land in one directory beside the program files with no
 * environment variable, no config key and no platform probing.
 *
 * The suite runs without process isolation, so every test MUST leave TABULARR_DATA_DIR
 * unset and the memoized state reset. SetUp/tearDown enforce both.
 */
final class AppDataRootTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $tempRoot;

    protected function setUp(): void
    {
        putenv(AppDataRoot::ENV_VAR);
        AppDataRoot::resetForTests();
        $this->tempRoot = $this->createTemporaryDirectory('appdataroot') . '/appdataroot';
    }

    protected function tearDown(): void
    {
        putenv(AppDataRoot::ENV_VAR);
        AppDataRoot::resetForTests();
    }

    public function testDefaultsToDataBesideTheProgramFiles(): void
    {
        $classFile = (string) (new \ReflectionClass(AppDataRoot::class))->getFileName();
        $appRoot = dirname($classFile, 3);

        $this->assertSame($appRoot . '/' . AppDataRoot::FOLDER_NAME, AppDataRoot::resolve());
        $this->assertSame($appRoot . '/data/config.json', AppDataRoot::configJsonPath());
        $this->assertSame($appRoot . '/data/runtime', AppDataRoot::runtimeDir());
    }

    /** The admin socket sits beside the Caddyfile, so it takes the runtime folder's access. */
    public function testTheAdminSocketIsInTheRuntimeFolder(): void
    {
        putenv(AppDataRoot::ENV_VAR . '=' . $this->tempRoot);

        $this->assertSame($this->tempRoot . '/runtime/admin.sock', AppDataRoot::adminSocketPath());
        $this->assertSame(dirname(AppDataRoot::caddyfilePath()), dirname(AppDataRoot::adminSocketPath()));
    }

    public function testTheDefaultIsDerivedFromTheProgramTreeNotTheWorkingDirectory(): void
    {
        AppDataRoot::setAppRootForTests('/opt/tabularr/');

        $this->assertSame('/opt/tabularr/data', AppDataRoot::resolve());
        $this->assertSame('/opt/tabularr/data/config.json', AppDataRoot::configJsonPath());
        $this->assertSame('/opt/tabularr/data/runtime', AppDataRoot::runtimeDir());
    }

    /** A Mac keeps its data where Mac apps do, because an upgrade replaces the program tree whole. */
    public function testTheMacDefaultIsApplicationSupportUnderHome(): void
    {
        $this->assertSame(
            '/Users/media/Library/Application Support/Tabularr',
            AppDataRoot::defaultRootFor(HostPlatform::MacOs, '/opt/homebrew/opt/tabularr/libexec', '/Users/media/'),
        );
    }

    public function testEveryOtherHostAndAMacWithNoHomeUseTheProgramTree(): void
    {
        $this->assertSame('/opt/tabularr/data', AppDataRoot::defaultRootFor(HostPlatform::Linux, '/opt/tabularr', '/home/media'));
        $this->assertSame('C:/Program Files/Tabularr/data', AppDataRoot::defaultRootFor(HostPlatform::Windows, 'C:/Program Files/Tabularr', 'C:/Users/media'));
        $this->assertSame('/Applications/x/data', AppDataRoot::defaultRootFor(HostPlatform::MacOs, '/Applications/x', ' '));
    }

    public function testEnvVarWinsAndTrailingSlashIsTrimmed(): void
    {
        putenv(AppDataRoot::ENV_VAR . '=' . $this->tempRoot . '/');

        $this->assertSame($this->tempRoot, AppDataRoot::resolve());
        $this->assertSame($this->tempRoot . '/config.json', AppDataRoot::configJsonPath());
        $this->assertSame($this->tempRoot . '/runtime', AppDataRoot::runtimeDir());
        $this->assertSame($this->tempRoot, dirname(AppDataRoot::tasksDir()));
        $this->assertSame('tasks', basename(AppDataRoot::tasksDir()));
        $this->assertSame($this->tempRoot . '/scripts', AppDataRoot::scriptsDir());
        $this->assertSame(['tasks', 'scripts'], AppDataRoot::HAND_FILLED_FOLDERS);
    }

    /**
 * A root-only `TABULARR_DATA_DIR` stays a path instead of trimming away to nothing.
 *
 * The separator trim above takes the whole string when the value *is* a separator,
 * and `resolve()` promises an absolute path that is never empty. Empty is the worst
 * way to break that promise rather than a merely wrong one: every other path in the
 * app is this value plus a suffix, so `''` does not fail anywhere. It silently
 * rebases the whole installation on the drive root, and
 * {@see \App\Tools\Provisioning\ToolInstaller} then aims a recursive delete there.
 *
 * `TABULARR_DATA_DIR=/` is not exotic: it is one keystroke from `/data` in a container env
 * file, and nothing downstream would report anything wrong.
 */
    public function testARootOnlyEnvVarDoesNotResolveToAnEmptyString(): void
    {
        foreach (['/', '\\', '//'] as $rootish) {
            putenv(AppDataRoot::ENV_VAR . '=' . $rootish);
            AppDataRoot::resetForTests();

            $resolved = AppDataRoot::resolve();

            $this->assertNotSame('', $resolved, "TABULARR_DATA_DIR={$rootish} resolved to an empty root.");
            $this->assertTrue(
                str_starts_with(AppDataRoot::configJsonPath(), $resolved),
                'Every derived path must still hang off the resolved root.',
            );
        }
    }

    public function testEnvVarBeatsTheDefault(): void
    {
        AppDataRoot::setAppRootForTests('/opt/tabularr');
        putenv(AppDataRoot::ENV_VAR . '=' . $this->tempRoot);

        $this->assertSame($this->tempRoot, AppDataRoot::resolve());
    }

    public function testAnInTreeConfigJsonIsOnlyASeedNeverTheLiveConfig(): void
    {
        $inTree = $this->makeSeedConfigFixture();
        AppDataRoot::setSeedConfigPathForTests($inTree);
        AppDataRoot::setAppRootForTests('/opt/tabularr');

        // The config the app actually reads is inside the root, not the in-tree file.
        $this->assertSame('/opt/tabularr/data/config.json', AppDataRoot::configJsonPath());
        $this->assertSame($inTree, AppDataRoot::seedTemplatePath());
    }

    public function testSeedTemplatePathIsNullWithoutAnInTreeConfig(): void
    {
        AppDataRoot::setSeedConfigPathForTests($this->tempRoot . '/does-not-exist/config.json');

        $this->assertNull(AppDataRoot::seedTemplatePath());
    }

    private function makeSeedConfigFixture(): string
    {
        if (!is_dir($this->tempRoot) && !mkdir($this->tempRoot, 0775, true) && !is_dir($this->tempRoot)) {
            $this->fail('Could not create temp fixture dir: ' . $this->tempRoot);
        }
        $path = $this->tempRoot . '/seed-config.json';
        file_put_contents($path, (string) json_encode(['global_config' => []]));

        return $path;
    }

    public function testWhitespaceIsTrimmedAndTheFirstResolvedRootStaysMemoized(): void
    {
        putenv(AppDataRoot::ENV_VAR . '=  ' . $this->tempRoot . "  \t");
        self::assertSame($this->tempRoot, AppDataRoot::resolve());
        putenv(AppDataRoot::ENV_VAR . '=' . $this->tempRoot . '/other');
        self::assertSame($this->tempRoot, AppDataRoot::resolve());
    }

}
