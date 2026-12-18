<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use App\Config\Model\Library;
use App\Config\Model\LibraryPath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\Process\RunsPowerShell;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Setup names each library the Windows service cannot see before it switches to the service.
 *
 * The rule is Pascal in `service-reach.iss`, which no PHP can run. `service-reach-check.iss`
 * compiles it into a checker that runs a table of cases, and this test requires the rows that
 * state the rule, so the table cannot stop covering them. It does not run ISCC, for the reason
 * {@see VersionCompareParityTest} gives. The lister is PowerShell, and runs here for real.
 */
final class ServiceLibraryReachTest extends TestCase
{
    use CreatesTemporaryDirectories;
    use RunsPowerShell;

    private const string ISS = 'deploy/windows/installer/tabularr.iss';
    private const string RULE = 'deploy/windows/installer/service-reach.iss';
    private const string CHECK = 'deploy/windows/installer/service-reach-check.iss';
    private const string LISTER = 'deploy/windows/installer/list-library-paths.ps1';
    private const string BUILD = 'deploy/windows/installer/build-installer.ps1';

    private function read(string $relative): string
    {
        $path = dirname(__DIR__, 3) . '/' . $relative;
        self::assertFileExists($path, "{$relative} has moved, so this gate checks nothing.");

        return (string) file_get_contents($path);
    }

    /**
     * The `Check(...)` calls in the checker, as path, global letters and expected.
     *
     * @return list<array{string, string, bool}>
     */
    private function pathRows(): array
    {
        preg_match_all(
            "/^\\s+Check\\('([^']*)', '([^']*)', (True|False)\\);/m",
            $this->read(self::CHECK),
            $matches,
            PREG_SET_ORDER,
        );

        return array_map(static fn(array $match): array => [$match[1], $match[2], $match[3] === 'True'], $matches);
    }

    /**
     * The `CheckLine(...)` calls in the checker, as name, path, remote path, global letters and
     * the expected line.
     *
     * @return list<array{string, string, string, string, string}>
     */
    private function lineRows(): array
    {
        preg_match_all(
            "/^\\s+CheckLine\\('([^']*)', '([^']*)', '([^']*)', '([^']*)', '([^']*)'\\);/m",
            $this->read(self::CHECK),
            $matches,
            PREG_SET_ORDER,
        );

        return array_map(static fn(array $match): array => array_slice($match, 1, 5), $matches);
    }

    /** @return iterable<string, array{array{string, string, bool}}> */
    public static function requiredPathRows(): iterable
    {
        yield 'a mapped drive is out of reach' => [['X:/Movies', 'C', true]];
        yield 'a typed backslash spelling is the same path' => [['X:\\Movies', 'C', true]];
        yield 'a local disk is in reach' => [['C:/Media/Movies', 'C', false]];
        yield 'a lower-case letter matches a global letter' => [['x:/Movies', 'CX', false]];
        yield 'a UNC path is left to the share' => [['//nas/media/Movies', 'C', false]];
        yield 'a POSIX path names no drive' => [['/media/Movies', 'C', false]];
        yield 'a colon later in a path names no drive' => [['Movies/X:/Films', 'C', false]];
        yield 'a bare drive is out of reach' => [['X:', 'C', true]];
    }

    /** @return iterable<string, array{array{string, string, string, string, string}}> */
    public static function requiredLineRows(): iterable
    {
        yield 'the line names the library and its path' => [['Movies', 'X:/Movies', '', 'C', 'Movies: X:\\Movies']];
        yield 'the line names the share behind the letter' => [['Movies', 'X:/Movies', '\\\\nas\\media', 'C', 'Movies: X:\\Movies, which is \\\\nas\\media\\Movies']];
        yield 'a path in reach has no line' => [['Movies', 'C:/Media/Movies', '', 'C', '']];
    }

    public function testTheCheckerHasATable(): void
    {
        self::assertGreaterThanOrEqual(10, count($this->pathRows()), 'service-reach-check.iss lost its Check() rows.');
        self::assertGreaterThanOrEqual(3, count($this->lineRows()), 'service-reach-check.iss lost its CheckLine() rows.');
        self::assertStringContainsString('CheckSystemDriveIsGlobal();', $this->read(self::CHECK));
    }

    /** @param array{string, string, bool} $row */
    #[DataProvider('requiredPathRows')]
    public function testTheCheckerRunsThePathRow(array $row): void
    {
        self::assertContains($row, $this->pathRows(), 'service-reach-check.iss no longer runs this case.');
    }

    /** @param array{string, string, string, string, string} $row */
    #[DataProvider('requiredLineRows')]
    public function testTheCheckerRunsTheLineRow(array $row): void
    {
        self::assertContains($row, $this->lineRows(), 'service-reach-check.iss no longer runs this case.');
    }

    /** The service's view is the global namespace, asked once per letter. */
    public function testTheRuleAsksTheGlobalNamespace(): void
    {
        $rule = $this->read(self::RULE);

        self::assertStringContainsString("external 'QueryDosDeviceW@kernel32.dll stdcall'", $rule);
        self::assertStringContainsString("QueryDosDeviceW('Global\\' + Letter + ':'", $rule);
    }

    /**
     * Leaving the shape page for the service asks first, and No stays on the page.
     *
     * The question comes before the tools are examined, and never on a silent install, where a
     * message box waits for a click that cannot come.
     */
    public function testLeavingTheShapePageForTheServiceAsksFirst(): void
    {
        $iss = $this->read(self::ISS);

        self::assertStringContainsString('#include "service-reach.iss"', $iss);
        if (preg_match('/function NextButtonClick\(CurPageID: Integer\): Boolean;.*?\nend;/s', $iss, $matches) !== 1) {
            self::fail('NextButtonClick is gone from tabularr.iss.');
        }
        $body = $matches[0];
        $ask = strpos($body, 'if ShapeIsService() and not WizardSilent and not ConfirmServiceReach() then');
        $tools = strpos($body, 'ExamineTools();');
        self::assertIsInt($ask, 'Leaving the shape page for the service no longer asks about the libraries it cannot see.');
        self::assertIsInt($tools);
        self::assertLessThan($tools, $ask);
        self::assertMatchesRegularExpression('/ConfirmServiceReach\(\) then\s*begin\s*Result := False;/', $body);
    }

    /** The warning names both ways out, in the words the guides use. */
    public function testTheWarningNamesBothRemedies(): void
    {
        $iss = $this->read(self::ISS);
        if (preg_match('/function ServiceReachWarning\(.*?\nend;/s', $iss, $matches) !== 1) {
            self::fail('ServiceReachWarning is gone from tabularr.iss.');
        }

        self::assertStringContainsString("'The Windows service cannot see '", $matches[0]);
        self::assertStringContainsString('\\\\server\\share\\Movies', $matches[0]);
        self::assertStringContainsString('In My Windows Account', $matches[0]);
        self::assertStringContainsString("'Use the Windows service anyway?'", $iss);
        self::assertStringContainsString('MB_YESNO or MB_DEFBUTTON2', $iss, 'No is the default answer.');
    }

    /** A silent install has nobody to ask, so the list goes to the Setup log. */
    public function testASilentInstallLogsTheList(): void
    {
        self::assertStringContainsString(
            "if WizardSilent and ShapeIsService() and (ServiceReachList() <> '') then",
            $this->read(self::ISS),
        );
    }

    /**
     * The lister reads the libraries from the copy Tabularr writes beside config.json, or from
     * config.json while there is no copy yet, and a data root with neither lists nothing.
     */
    public function testTheListerReadsTheCopyOfTheLibraries(): void
    {
        $root = $this->createTemporaryDirectory('library-lister');
        $report = $root . DIRECTORY_SEPARATOR . 'report.txt';
        $list = function () use ($root, $report): array {
            [$code, $errors] = $this->runPowerShellScript(self::LISTER, ['-DataDir', $root, '-Report', $report]);
            self::assertSame(0, $code, $errors);

            return array_values(array_filter(array_map('trim', file($report) ?: []), static fn(string $line): bool => $line !== '' && $line !== "\u{FEFF}"));
        };
        self::assertSame([], $list());

        file_put_contents($root . DIRECTORY_SEPARATOR . 'config.json', json_encode([
            'schema_version' => 4, 'global_config' => new \stdClass(), 'libraries' => [['id' => 'shows', 'name' => 'Shows', 'paths' => [['path' => 'X:/Shows']]]],
        ], JSON_THROW_ON_ERROR));
        self::assertSame(["\u{FEFF}Shows\tX:/Shows"], $list());

        file_put_contents($root . DIRECTORY_SEPARATOR . 'libraries-and-connections.json', json_encode([
            'format' => 1, 'connections' => new \stdClass(), 'libraries' => [['id' => 'movies', 'name' => 'Movies', 'paths' => [['path' => 'X:/Movies']]]],
        ], JSON_THROW_ON_ERROR));
        self::assertSame(["\u{FEFF}Movies\tX:/Movies"], $list());
    }

    /** setup.exe carries the lister, and the build keeps it in the staged installer folder. */
    public function testSetupCarriesTheLister(): void
    {
        self::assertStringContainsString(
            'Source: "{#StageDir}\\deploy\\windows\\installer\\list-library-paths.ps1"; Flags: dontcopy noencryption',
            $this->read(self::ISS),
        );
        self::assertStringContainsString("ExtractTemporaryFile('list-library-paths.ps1');", $this->read(self::ISS));
        self::assertMatchesRegularExpression("/-notin @\\([^)]*'list-library-paths\\.ps1'/", $this->read(self::BUILD));
    }

    /** The lister reads the libraries config.json holds, written the way the app writes them. */
    public function testTheListerWritesEachLibraryPathWithItsName(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('list-library-paths.ps1 runs under Windows PowerShell.');
        }

        $dataDir = $this->createTemporaryDirectory('service-reach-data');
        $config = ['libraries' => [
            (new Library('films', 'Films Français', '', [
                new LibraryPath('X:/Films', 'movie', 1, null, false),
                new LibraryPath('//nas/films', 'movie', 1, null, false),
            ]))->toConfigArray(),
            (new Library('tv', '', '', [new LibraryPath('C:/TV', 'series', 1, null, false)]))->toConfigArray(),
        ]];
        file_put_contents($dataDir . '/config.json', json_encode($config, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        [$code, $lines] = $this->runLister($dataDir);

        self::assertSame(0, $code);
        self::assertSame(["Films Français\tX:/Films", "Films Français\t//nas/films", "tv\tC:/TV"], $lines);
    }

    /** No config.json is a fresh install, and an unreadable one is no list rather than a stop. */
    public function testTheListerWritesNothingWithoutAReadableConfig(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('list-library-paths.ps1 runs under Windows PowerShell.');
        }

        $dataDir = $this->createTemporaryDirectory('service-reach-empty');
        self::assertSame([0, []], $this->runLister($dataDir));

        file_put_contents($dataDir . '/config.json', '{not json');
        self::assertSame([2, []], $this->runLister($dataDir));
    }

    /** @return array{int, list<string>} The exit code and the report's lines. */
    private function runLister(string $dataDir): array
    {
        $report = $dataDir . '/report.txt';
        $process = new Process([
            'powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass',
            '-File', dirname(__DIR__, 3) . '/' . self::LISTER,
            '-DataDir', $dataDir,
            '-Report', $report,
        ]);
        $process->setTimeout(null);
        $process->run();

        $text = (string) file_get_contents($report);
        self::assertStringStartsWith("\u{FEFF}", $text, 'LoadStringsFromFile needs the byte order mark to read a name as UTF-8.');
        $text = substr($text, 3);
        $lines = $text === '' ? [] : explode("\r\n", rtrim($text, "\r\n"));

        return [(int) $process->getExitCode(), $lines];
    }
}
