<?php

declare(strict_types=1);

namespace Tests\Unit\Tools;

use App\Core\Platform\HostPlatform;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PreviewServer;
use Tests\Support\Temp\CreatesTemporaryDirectories;

require_once __DIR__ . '/../../../tools/preview-server-core.php';

/**
 * The rules of `tools/preview-server.php`, which `.claude/launch.json` starts every app preview
 * through. A wrong main checkout sends a worktree's preview to an empty data root, and a missing
 * switch lets one act on the user's services.
 */
final class PreviewServerTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** @return array<string, array{string, ?string}> */
    public static function commonDirs(): array
    {
        return [
            'main checkout'           => ["C:/work/tabularr/.git\n", 'C:/work/tabularr'],
            'backslashes'             => ['C:\\work\\tabularr\\.git', 'C:/work/tabularr'],
            'trailing separator'      => ['/srv/tabularr/.git/', '/srv/tabularr'],
            'bare repository'         => ['/srv/tabularr.git', null],
            'worktree git dir'        => ['C:/work/tabularr/.git/worktrees/feature', null],
            'empty output'            => ["\n", null],
        ];
    }

    #[DataProvider('commonDirs')]
    public function testMainCheckoutIsTheFolderHoldingTheSharedGitDirectory(string $commonDir, ?string $expected): void
    {
        self::assertSame($expected, PreviewServer::mainCheckout($commonDir));
    }

    /**
     * A worktree gets only tracked files, so the launch file is tracked, and the agent state
     * beside it is not. The file is public, so it names no machine's folder.
     */
    public function testTheLaunchFileIsTheOneTrackedAgentFileAndNamesNoMachine(): void
    {
        $root = dirname(__DIR__, 3);
        exec('git -C ' . escapeshellarg($root) . ' ls-files -- .claude 2>&1', $tracked, $status);
        if ($status !== 0) {
            self::markTestSkipped('git ls-files is unavailable here, so no tracked file can be read.');
        }
        self::assertSame(['.claude/launch.json'], $tracked);

        $launch = (string) file_get_contents($root . '/.claude/launch.json');
        self::assertStringContainsString('tools/preview-server.php', $launch);
        self::assertDoesNotMatchRegularExpression('~\b[A-Za-z]:[/\\\\]|/home/|/Users/|/srv/~', $launch);
    }

    public function testDataRootDefaultsToTheMainCheckoutsDataFolder(): void
    {
        self::assertSame(
            'C:/work/tabularr/data',
            PreviewServer::dataRoot('', 'C:/work/tabularr', HostPlatform::Windows, ''),
        );
        self::assertSame(
            '/srv/tabularr/data',
            PreviewServer::dataRoot('  ', '/srv/tabularr', HostPlatform::Linux, '/home/dev'),
        );
    }

    public function testDataDirInTheEnvironmentWins(): void
    {
        self::assertSame(
            'D:/other/data',
            PreviewServer::dataRoot(' D:/other/data ', 'C:/work/tabularr', HostPlatform::Windows, ''),
        );
    }

    public function testOnlyAWorktreeOnTheDefaultRootNeedsAnExistingRoot(): void
    {
        self::assertTrue(PreviewServer::needsExistingRoot('', 'S:/trees/feature', 'C:/work/tabularr', true));
        self::assertFalse(PreviewServer::needsExistingRoot('', 'C:/work/tabularr', 'C:/work/tabularr', true));
        self::assertFalse(PreviewServer::needsExistingRoot('C:/temp/fresh', 'S:/trees/feature', 'C:/work/tabularr', true));
    }

    /** `tabularr-master` serves the main checkout's code from any worktree, so that code is the main checkout's. */
    public function testTheCodeRootIsTheMainCheckoutWhenTheCommandNamesIt(): void
    {
        $plain = ['php', '-S', '127.0.0.1:8811', '-t', 'web', 'web/router.php'];
        $main = ['php', '-S', '127.0.0.1:8481', '-t', '{main}/web', '{main}/web/router.php'];

        self::assertSame('S:/trees/feature', PreviewServer::codeRoot($plain, 'S:/trees/feature', 'C:/work/tabularr'));
        self::assertSame('C:/work/tabularr', PreviewServer::codeRoot($main, 'S:/trees/feature', 'C:/work/tabularr'));
    }

    /**
     * Only a worktree's code on the main checkout's own data root borrows the shared copy. The
     * main checkout's own preview, and a worktree on a private root, are left as they are.
     */
    public function testOnlyAWorktreeOnTheMainCheckoutsRootBorrowsIt(): void
    {
        $platform = HostPlatform::Windows;

        self::assertTrue(PreviewServer::borrowsMainRoot('C:/work/tabularr/data', 'S:/trees/feature', 'C:/work/tabularr', $platform, '', true));
        self::assertTrue(PreviewServer::borrowsMainRoot('c:\\Work\\Tabularr\\data\\', 'S:/trees/feature', 'C:/work/tabularr', $platform, '', true));
        self::assertFalse(PreviewServer::borrowsMainRoot('C:/work/tabularr/data', 'C:/work/tabularr', 'C:/work/tabularr', $platform, '', true));
        self::assertFalse(PreviewServer::borrowsMainRoot('S:/temp/tabularr-preview-data/feature', 'S:/trees/feature', 'C:/work/tabularr', $platform, '', true));
        self::assertTrue(PreviewServer::borrowsMainRoot('/home/me/Library/Application Support/Tabularr', '/trees/feature', '/work/tabularr', HostPlatform::MacOs, '/home/me', false));
    }

    public function testTheDatabasePathResolvesAsTheAppResolvesIt(): void
    {
        $config = '{"global_config": {"db_dir": "C:/home/me/databases/"}}';

        self::assertSame('C:/home/me/databases/tabularr.db', PreviewServer::databasePath('C:/work/tabularr/data', $config, ''));
        self::assertSame('C:/work/tabularr/data/databases/tabularr.db', PreviewServer::databasePath('C:/work/tabularr/data/', '{"global_config": {"db_dir": ""}}', ''));
        self::assertSame('C:/work/tabularr/data/databases/tabularr.db', PreviewServer::databasePath('C:/work/tabularr/data', '', ''));
        self::assertSame('C:/work/var/local/tabularr.db', PreviewServer::databasePath('C:/work/tabularr/data', $config, ' C:/work/var/local/tabularr.db '));
        self::assertSame('C:/home/me/databases/tabularr.db', PreviewServer::databasePath('C:/work/tabularr/data', "\u{FEFF}" . $config, ''));
    }

    /**
     * A database `TABULARR_DB_PATH` names on the main checkout's data root is told apart from the
     * root's own copy by path, and the refusal names both and the private root to use instead.
     */
    public function testAnotherDatabaseOnTheMainRootIsToldApartAndRefusedByName(): void
    {
        self::assertTrue(PreviewServer::samePath('C:/home/me/databases/tabularr.db', 'c:\\Home\\me\\databases\\tabularr.db', true));
        self::assertFalse(PreviewServer::samePath('C:/work/var/local/tabularr.db', 'C:/home/me/databases/tabularr.db', true));

        $refusal = PreviewServer::otherDatabaseRefusal('C:/work/var/local/tabularr.db', 'C:/work/tabularr/data');

        self::assertStringContainsString('TABULARR_DB_PATH names C:/work/var/local/tabularr.db, which is not the database copy of the main checkout\'s data root, C:/work/tabularr/data,', $refusal);
        self::assertStringContainsString('--data-root=<folder>', $refusal);
    }

    public function testTheTrunksBlobsAreReadFromItsTreeListing(): void
    {
        $listing = "100644 blob 1111111111111111111111111111111111111111\tsrc/Core/Database/Migration/Steps/V311EpisodeTitleMatches.php\r\n"
            . "100644 blob 2222222222222222222222222222222222222222\tsrc/Core/Database/Migration/Steps/V310Other.php\n"
            . "040000 tree 3333333333333333333333333333333333333333\tsrc/Core/Database/Migration/Steps/Nested\n";

        self::assertSame([
            'src/Core/Database/Migration/Steps/V311EpisodeTitleMatches.php' => '1111111111111111111111111111111111111111',
            'src/Core/Database/Migration/Steps/V310Other.php' => '2222222222222222222222222222222222222222',
        ], PreviewServer::treeBlobs($listing));
    }

    public function testAStepFileIsNamedRelativeToTheCheckout(): void
    {
        self::assertSame('src/Core/Database/Migration/Steps/V1.php', PreviewServer::relativeTo('S:\\Trees\\feature', 's:/trees/feature/src/Core/Database/Migration/Steps/V1.php', true));
        self::assertNull(PreviewServer::relativeTo('/trees/feature', '/trees/Feature/src/V1.php', false));
        self::assertNull(PreviewServer::relativeTo('/trees/feature', '/trees/feature-two/src/V1.php', false));
    }

    /**
     * A step develop has, with the same contents, may run. A step develop lacks, and a step with
     * develop's version number but other contents, as two branches each hold a different step
     * 311, may not, and neither may a step outside the checkout.
     */
    public function testOnlyStepsTheTrunkHoldsWithTheSameContentsMayRun(): void
    {
        $trunk = ['Steps/V310Landed.php' => 'aaa', 'Steps/V311EpisodeTitleMatches.php' => 'bbb'];
        $steps = [
            'V310Landed' => 'Steps/V310Landed.php',
            'V311StagedSplitReviewRows' => 'Steps/V311StagedSplitReviewRows.php',
            'V311EpisodeTitleMatches' => 'Steps/V311EpisodeTitleMatches.php',
            'Elsewhere' => null,
        ];
        $tree = [
            'Steps/V310Landed.php' => 'aaa',
            'Steps/V311StagedSplitReviewRows.php' => 'ccc',
            'Steps/V311EpisodeTitleMatches.php' => 'edited',
        ];

        self::assertSame(
            ['V311StagedSplitReviewRows', 'V311EpisodeTitleMatches', 'Elsewhere'],
            PreviewServer::stepsTrunkLacks($steps, $trunk, $tree),
        );
        self::assertSame([], PreviewServer::stepsTrunkLacks(['V310Landed' => 'Steps/V310Landed.php'], $trunk, $tree));
    }

    public function testTheMainCheckoutMatchesAcrossSeparatorsAndCaseWhereTheHostIgnoresCase(): void
    {
        self::assertFalse(PreviewServer::needsExistingRoot('', 'c:\\Work\\Tabularr\\', 'C:/work/tabularr', true));
        self::assertTrue(PreviewServer::needsExistingRoot('', '/srv/Tabularr', '/srv/tabularr', false));
    }

    public function testAPreviewAskedForNothingSendsRunsAndPublishesNothing(): void
    {
        self::assertSame([
            'MERCURE_PUBLISH_ENABLED' => '0',
            'MERCURE_SUBSCRIBE_URL' => '/.well-known/mercure',
            'APP_DISABLE_OUTBOUND_REQUESTS' => '1',
            'APP_STAND_IN_SERVICES' => '',
            'APP_DISABLE_JOBS' => '1',
            'APP_DISABLE_BACKGROUND_RUNNER' => '1',
        ], PreviewServer::environment($this->asked()));
    }

    public function testWithServicesAllowsRequestsAndNoJob(): void
    {
        $environment = PreviewServer::environment($this->asked('--with-services'));

        self::assertArrayNotHasKey('APP_DISABLE_OUTBOUND_REQUESTS', $environment);
        self::assertSame('1', $environment['APP_DISABLE_JOBS']);
        self::assertSame('1', $environment['APP_DISABLE_BACKGROUND_RUNNER']);
    }

    /** A runner whose requests were refused would record every connection as down. */
    public function testWithJobsAllowsRequestsToo(): void
    {
        self::assertSame(
            ['MERCURE_PUBLISH_ENABLED' => '0', 'MERCURE_SUBSCRIBE_URL' => '/.well-known/mercure'],
            PreviewServer::environment($this->asked('--with-jobs')),
        );
    }

    /** Setup looks for services on this computer's default ports, which here are real ones. */
    public function testAStandInHoldsRequestsToItselfEvenWithJobs(): void
    {
        $environment = PreviewServer::environment($this->asked('--with-jobs', '--stand-in=127.0.0.1:8372', '--stand-in=127.0.0.1:8373'));

        self::assertSame('1', $environment['APP_DISABLE_OUTBOUND_REQUESTS']);
        self::assertSame('127.0.0.1:8372,127.0.0.1:8373', $environment['APP_STAND_IN_SERVICES']);
        self::assertArrayNotHasKey('APP_DISABLE_JOBS', $environment);
        self::assertIsString(PreviewServer::options(['--stand-in=localhost:8372'], 'S:/trees/feature'), 'A name could resolve elsewhere.');
    }

    public function testDataRootIsReadFromTheCheckoutUnlessItIsAbsolute(): void
    {
        self::assertSame('S:/trees/feature/var/local/preview-data', $this->asked('--data-root=var/local/preview-data')['dataRoot']);
        self::assertSame('D:/private', $this->asked('--data-root=D:\\private')['dataRoot']);
        self::assertSame('/srv/private', $this->asked('--data-root=/srv/private')['dataRoot']);
    }

    /** A scratch data root belongs under the system temp, one per tree, never inside the checkout. */
    public function testDataRootNamesTheSystemTempAndTheTreeByPlaceholder(): void
    {
        $asked = PreviewServer::options(['--data-root={temp}/tabularr-preview-data/{tree}'], 'S:/trees/feature', 'S:\\Windows\\Temp\\');
        self::assertIsArray($asked);
        self::assertSame('S:/Windows/Temp/tabularr-preview-data/feature', $asked['dataRoot']);

        $asked = PreviewServer::options(['--data-root={temp}/tabularr-preview-data/{tree}'], '/home/dev/tabularr/', '/tmp');
        self::assertIsArray($asked);
        self::assertSame('/tmp/tabularr-preview-data/tabularr', $asked['dataRoot']);
    }

    /** A tool's scratch for one tree goes under the system temp, apart from every other tree's. */
    public function testATreesScratchFolderIsUnderTheSystemTemp(): void
    {
        $folder = PreviewServer::treeTempFolder('S:/Windows/Temp/', 'dev-server', 'S:/Worktrees/feature');

        self::assertStringStartsWith('S:/Windows/Temp/tabularr-dev-server/feature-', $folder);
        self::assertSame($folder, PreviewServer::treeTempFolder('S:/Windows/Temp', 'dev-server', 's:/worktrees/FEATURE/'));
        self::assertNotSame($folder, PreviewServer::treeTempFolder('S:/Windows/Temp', 'dev-server', 'D:/other/feature'));
    }

    /**
     * The default port is an installed app's, and a runner on that port would reach it. A new root
     * starts read only, as a new install does, and holds throwaway data, so an update on it makes
     * no backup first.
     */
    public function testANewPrivateRootNamesThePreviewsOwnPort(): void
    {
        $expected = ['server.port' => 8371, 'server.worker_mode' => false, 'library_read_only' => true, 'development_mode' => true, 'skip_update_backup' => true];

        self::assertSame($expected, PreviewServer::privateConfig(['php', '-d', 'memory_limit=1G', '-S', '127.0.0.1:8371', '-t', 'web'])['global_config'] ?? null);
        self::assertSame($expected, PreviewServer::privateConfig(['php', 'tools/dev-server.php', '--port=8371', '--watch'])['global_config'] ?? null);
        self::assertNull(PreviewServer::privateConfig(['php', 'script.php']));
    }

    /** A misspelled option is refused, because a preview that ignored one would do what it was told not to. */
    public function testAnUnknownOptionIsRefused(): void
    {
        foreach (['--with-service', '--data-root=', 'php'] as $option) {
            $refusal = PreviewServer::options([$option], 'S:/trees/feature');
            self::assertIsString($refusal);
            self::assertStringStartsWith($option . ' is not an option.', $refusal);
        }
    }

    /** Every app entry on the shared data root starts through the tool with no option. */
    public function testOnlyThePrivateEntryOfLaunchJsonAllowsAnything(): void
    {
        $launch = json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/.claude/launch.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($launch);
        self::assertIsArray($launch['configurations']);

        $options = [];
        foreach ($launch['configurations'] as $entry) {
            self::assertIsArray($entry);
            self::assertIsString($entry['name']);
            self::assertIsArray($entry['runtimeArgs']);
            $arguments = array_values(array_filter($entry['runtimeArgs'], 'is_string'));
            if (in_array($entry['name'], ['site-web', 'presets-web', 'feedback-web', 'stand-in-service'], true)) {
                continue;
            }
            self::assertSame('tools/preview-server.php', $arguments[0], $entry['name']);
            $separator = array_search('--', $arguments, true);
            self::assertIsInt($separator, $entry['name']);
            $options[$entry['name']] = array_slice($arguments, 1, $separator - 1);
        }

        self::assertNotSame([], $options);
        self::assertSame(
            ['tabularr-private' => ['--data-root={temp}/tabularr-preview-data/{tree}', '--with-jobs', '--stand-in=127.0.0.1:8372']],
            array_filter($options),
        );
    }

    /** The tool hands its command the environment it was asked for, and a child inherits it. */
    public function testTheStartedCommandSeesTheSwitches(): void
    {
        $seen = $this->environmentOfStartedCommand([]);
        self::assertSame(['1', '1', '1', '0'], $seen['switches']);
        self::assertSame($seen['dataRoot'], $seen['dataDir']);

        $seen = $this->environmentOfStartedCommand(['--with-jobs']);
        self::assertSame(['', '', '', '0'], $seen['switches']);
    }

    /**
     * @param list<string> $options
     * @return array{switches: list<string>, dataDir: string, dataRoot: string}
     */
    private function environmentOfStartedCommand(array $options): array
    {
        $dataRoot = str_replace('\\', '/', sys_get_temp_dir()) . '/preview-server-test';
        $names = ['APP_DISABLE_OUTBOUND_REQUESTS', 'APP_DISABLE_JOBS', 'APP_DISABLE_BACKGROUND_RUNNER', 'MERCURE_PUBLISH_ENABLED', 'TABULARR_DATA_DIR'];
        $code = 'foreach (' . var_export($names, true) . ' as $name) { fwrite(STDOUT, getenv($name) . PHP_EOL); }';
        $script = $this->createTemporaryDirectory('preview-server') . '/print-environment.php';
        file_put_contents($script, '<?php ' . $code);

        // The tool is started without the switches the test harness keeps, so what the command
        // sees is what the tool set.
        $environment = array_diff_key(getenv(), array_flip($names));
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__, 3) . '/tools/preview-server.php', ...$options, '--data-root=' . $dataRoot, '--', 'php', $script],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            dirname(__DIR__, 3),
            $environment,
        );
        self::assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), $errors);

        $lines = array_map('trim', explode("\n", rtrim($output)));
        self::assertCount(5, $lines, $output . $errors);

        return ['switches' => array_slice($lines, 0, 4), 'dataDir' => $lines[4], 'dataRoot' => $dataRoot];
    }

    /** @return array{services: bool, jobs: bool, dataRoot: string, standIns: list<string>} */
    private function asked(string ...$options): array
    {
        $asked = PreviewServer::options(array_values($options), 'S:/trees/feature');
        self::assertIsArray($asked);

        return $asked;
    }

    /**
     * A preview's PHP runs with FFI on, so on Windows it reads the memory and a process's life
     * from kernel32. With the development php.ini's `ffi.enable=preload`, `php -S` has no FFI
     * and starts PowerShell for the memory on every request, which took 0.8 seconds on an idle
     * Windows guest and 5 to 16 seconds on a loaded one.
     */
    public function testAPhpCommandRunsWithFfiOnAndAnotherCommandIsLeftAlone(): void
    {
        self::assertSame(
            ['php', '-d', 'ffi.enable=1', '-d', 'memory_limit=1G', '-S', '127.0.0.1:8811', '-t', 'web', 'web/router.php'],
            PreviewServer::withFfi(['php', '-d', 'memory_limit=1G', '-S', '127.0.0.1:8811', '-t', 'web', 'web/router.php']),
        );
        self::assertSame(
            ['C:/php/php.exe', '-d', 'ffi.enable=1', 'tools/dev-server.php'],
            PreviewServer::withFfi(['C:/php/php.exe', 'tools/dev-server.php']),
        );
        self::assertSame(['npm', 'run', 'dev'], PreviewServer::withFfi(['npm', 'run', 'dev']));
    }

    /**
     * The command the tool starts runs with FFI on, where PHP's own default, and the development
     * php.ini, leave it at `preload`, which keeps it off in a web request.
     */
    public function testTheStartedPhpHasFfiOn(): void
    {
        $script = $this->createTemporaryDirectory('preview-server-ffi') . '/print-ffi.php';
        file_put_contents($script, '<?php fwrite(STDOUT, (string) ini_get("ffi.enable"));');
        $dataRoot = str_replace('\\', '/', sys_get_temp_dir()) . '/preview-server-test';
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__, 3) . '/tools/preview-server.php', '--data-root=' . $dataRoot, '--', 'php', $script],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            dirname(__DIR__, 3),
        );
        self::assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), $errors);

        self::assertSame('1', $output, $errors);
    }

    public function testExpandReplacesEveryMainPlaceholder(): void
    {
        self::assertSame(
            ['php', '-S', '127.0.0.1:8481', '-t', 'C:/work/tabularr/web', 'C:/work/tabularr/web/router.php'],
            PreviewServer::expand(
                ['php', '-S', '127.0.0.1:8481', '-t', '{main}/web', '{main}/web/router.php'],
                'C:/work/tabularr',
            ),
        );
    }

    public function testExpandLeavesACommandWithoutPlaceholdersAlone(): void
    {
        $command = ['php', '-S', '127.0.0.1:8811', '-t', 'web', 'web/router.php'];

        self::assertSame($command, PreviewServer::expand($command, 'C:/work/tabularr'));
    }
}
