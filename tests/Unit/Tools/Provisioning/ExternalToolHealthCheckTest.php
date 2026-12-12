<?php

declare(strict_types=1);

namespace Tests\Unit\Tools\Provisioning;

use App\Config\AppDataRoot;
use App\Core\Health\HealthIssue;
use App\Core\Health\HealthSeverity;
use App\Core\Process\ExternalTool;
use App\Tools\Provisioning\ExternalToolHealthCheck;
use App\Tools\Provisioning\ManagedToolPaths;
use App\Tools\Provisioning\ToolPackage;
use PHPUnit\Framework\TestCase;
use Tests\Support\ManagedTools;
use Tests\Support\PortableExecutable;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\ToolAvailabilityFactory;
use Tests\Support\ToolPaths;

/**
 * The health check that turns "return code: 127, hours later" into a named warning.
 *
 * Like {@see \Tests\Unit\Core\Process\ToolLocatorTest}, every case plants a real file on a real PATH: the point of
 * this check is that its verdict agrees with what the OS would do, and a mocked locator
 * would assert only that the class can read its own stub.
 */
final class ExternalToolHealthCheckTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $binDir = '';
    private ?string $originalPath = null;

    protected function setUp(): void
    {
        $this->binDir = $this->createTemporaryDirectory('tool-health');

        $current = getenv('PATH');
        $this->originalPath = is_string($current) ? $current : '';
        // REPLACED, never prepended. The development host has a real ffprobe, and prepending would
        // make "reports every tool as missing" a claim about the machine.
        putenv('PATH=' . $this->binDir);
    }

    protected function tearDown(): void
    {
        putenv('PATH=' . ($this->originalPath ?? ''));
    }

    /** A file the OS would actually run under $name, honoring the platform's extension rule. */
    private function plant(string $name): string
    {
        $path = $this->binDir . DIRECTORY_SEPARATOR . $name
            . (DIRECTORY_SEPARATOR === '\\' ? '.exe' : '');
        file_put_contents($path, '');
        chmod($path, 0o755);

        return (string) realpath($path);
    }

    /** @param array<string, string> $configuredPaths */
    private function check(array $configuredPaths = []): ExternalToolHealthCheck
    {
        return new ExternalToolHealthCheck(ToolAvailabilityFactory::configured($configuredPaths));
    }

    /** One install brings every tool of a package, so a missing package is one issue and its action is the install. */
    public function testReportsEveryPackageOnceWhenNoToolIsInstalled(): void
    {
        $issues = $this->check()->issues();

        self::assertSame(
            ['tools.ffmpeg', 'tools.mediainfo', 'tools.mkvtoolnix'],
            array_map(static fn(HealthIssue $i): string => $i->key, $issues),
        );
        self::assertSame('FFmpeg cannot run', $issues[0]->title);
        self::assertSame(
            'FFmpeg is not installed, or not on this machine\'s PATH. It is needed for this: '
            . ExternalTool::Ffmpeg->purpose() . ' ' . ExternalTool::Ffprobe->purpose(),
            $issues[0]->message,
        );
        self::assertSame(DIRECTORY_SEPARATOR === '\\' ? 'Install FFmpeg' : 'Set Its Location', $issues[0]->actionLabel);
    }

    /** A package that is partly there names the programs that are missing. */
    public function testNamesOnlyTheMissingProgramsOfAPackage(): void
    {
        $this->plant('mkvmerge');

        $issue = null;
        foreach ($this->check()->issues() as $candidate) {
            if ($candidate->key === 'tools.mkvtoolnix') {
                $issue = $candidate;
            }
        }

        self::assertNotNull($issue);
        self::assertSame('mkvextract and mkvpropedit cannot run', $issue->title);
        self::assertStringStartsWith('mkvextract and mkvpropedit are not installed', $issue->message);
        self::assertStringNotContainsString(ExternalTool::MkvMerge->purpose(), $issue->message);
    }

    /** A wrong path is fixed where the path is set, so it stays an issue of its own beside the install. */
    public function testAWrongPathKeepsItsOwnIssueAndAction(): void
    {
        $issues = $this->check(['ffmpeg' => $this->binDir . DIRECTORY_SEPARATOR . 'nope'])->issues();

        self::assertSame(['tool.ffmpeg', 'tools.ffmpeg'], [$issues[0]->key, $issues[1]->key]);
        self::assertSame('Set Its Location', $issues[0]->actionLabel);
        self::assertSame('FFprobe cannot run', $issues[1]->title);
    }

    /**
     * A missing binary is never an error. The app still starts, browses and scans; only
     * the feature that needs the tool refuses. Making any of these red would put a red
     * badge on a perfectly serviceable install and teach its owner to ignore red.
     */
    public function testEveryToolIssueIsAWarningNotAnError(): void
    {
        foreach ($this->check()->issues() as $issue) {
            self::assertSame(HealthSeverity::Warning, $issue->severity);
        }
    }

    /**
     * The two faults need opposite fixes. Install it / correct a typo. So they must not
     * collapse into one "not found" sentence. The configured branch also quotes the path
     * back, because a path that looks right on screen and is wrong on disk is the entire
     * failure mode.
     */
    public function testDistinguishesAWrongConfiguredPathFromNothingOnPath(): void
    {
        $bogus = $this->binDir . DIRECTORY_SEPARATOR . 'nope' . DIRECTORY_SEPARATOR . 'ffmpeg';
        $configured = $this->check(['ffmpeg' => $bogus]);

        $issue = null;
        foreach ($configured->issues() as $candidate) {
            if ($candidate->key === 'tool.ffmpeg') {
                $issue = $candidate;
            }
        }

        self::assertNotNull($issue);
        self::assertStringContainsString('configured for FFmpeg', $issue->message);
        self::assertStringContainsString($bogus, $issue->message);
        self::assertStringNotContainsString('not on this machine', $issue->message);

        $unconfigured = $this->check()->issues()[0];
        self::assertStringContainsString('not on this machine', $unconfigured->message);
    }

    /** A configured path that does exist is found, and reports nothing. */
    public function testAConfiguredPathThatExistsIsAccepted(): void
    {
        $planted = $this->plant('mediainfo');

        $keys = array_map(
            static fn(object $i): string => $i->key,
            $this->check(['mediainfo' => $planted])->issues(),
        );

        self::assertNotContains('tool.mediainfo', $keys);
    }

    /**
     * A GUI build is a third fault, and neither existing sentence describes it.
     *
     * The desktop MediaInfo installer writes a `MediaInfo.exe` with the CLI's filename,
     * so the tool is refused. Correctly, since running it opens a window instead of
     * writing JSON. But "MediaInfo is not installed" is then read by somebody looking at
     * MediaInfo in their Start menu, and sends them to install what they already have.
     * The message must name the file it refused and say which build is wanted.
     */
    public function testNamesTheGuiBuildItRefusedRatherThanClaimingNothingIsInstalled(): void
    {
        $gui = PortableExecutable::plant($this->binDir, 'mediainfo', PortableExecutable::SUBSYSTEM_GUI);

        $issue = $this->issueFor($this->check(), ExternalTool::MediaInfo);

        self::assertNotNull($issue, 'a refused GUI build is still a missing tool');
        self::assertStringContainsString($gui, $issue->message, 'the message must name the file');
        self::assertStringContainsString('desktop application', $issue->message);
        self::assertStringNotContainsString('is not installed', $issue->message);
    }

    /** The console build produces no issue at all. The rule rejects a subsystem, not a header. */
    public function testAConsoleBuildIsAccepted(): void
    {
        PortableExecutable::plant($this->binDir, 'mediainfo', PortableExecutable::SUBSYSTEM_CONSOLE);

        self::assertNull($this->issueFor($this->check(), ExternalTool::MediaInfo));
    }

    /**
     * The copy Tabularr installed whose program an antivirus emptied is there, so it is not
     * called missing. Its row says it is an empty file, and its action installs it again.
     */
    public function testAnEmptiedInstalledCopySaysItIsAnEmptyFileAndOffersTheInstall(): void
    {
        $managed = $this->createTemporaryDirectory('tool-health-managed') . DIRECTORY_SEPARATOR . 'MediaInfo.exe';
        file_put_contents($managed, '');
        chmod($managed, 0o755);
        $check = new ExternalToolHealthCheck(ToolAvailabilityFactory::over(ToolPaths::settings([]), ManagedTools::at(['mediainfo' => $managed])));

        $issue = $this->issueFor($check, ExternalTool::MediaInfo);

        self::assertNotNull($issue);
        self::assertSame('MediaInfo cannot run', $issue->title);
        self::assertSame(
            'The MediaInfo program at ' . $managed . ' is an empty file, so it cannot run. It is needed for this: ' . ExternalTool::MediaInfo->purpose(),
            $issue->message,
        );
        self::assertSame(DIRECTORY_SEPARATOR === '\\' ? 'Install MediaInfo' : 'Set Its Location', $issue->actionLabel);
    }

    /**
     * Programs missing from a copy Tabularr installed are named as missing from that copy,
     * because the copy is installed and saying that it is not would send the reader looking for
     * the wrong fault.
     */
    public function testProgramsMissingFromTheCopyTabularrInstalledAreNamedAsMissingFromIt(): void
    {
        $previous = getenv(AppDataRoot::ENV_VAR);
        putenv(AppDataRoot::ENV_VAR . '=' . $this->createTemporaryDirectory('tool-health-root'));
        AppDataRoot::resetForTests();
        try {
            mkdir(ManagedToolPaths::packageDir(ToolPackage::MkvToolNix), 0777, true);
            file_put_contents(ManagedToolPaths::markerPath(ToolPackage::MkvToolNix), json_encode(['version' => '104.0']));
            $this->plant('mkvmerge');

            $issue = null;
            foreach ($this->check()->issues() as $candidate) {
                if ($candidate->key === 'tools.mkvtoolnix') {
                    $issue = $candidate;
                }
            }

            self::assertNotNull($issue);
            self::assertSame('mkvextract and mkvpropedit cannot run', $issue->title);
            self::assertSame(
                'The copy of MKVToolNix that Tabularr installed is missing these programs: mkvextract and mkvpropedit. It is needed for this: '
                . ExternalTool::MkvExtract->purpose() . ' ' . ExternalTool::MkvPropEdit->purpose(),
                $issue->message,
            );
        } finally {
            putenv($previous === false ? AppDataRoot::ENV_VAR : AppDataRoot::ENV_VAR . '=' . $previous);
            AppDataRoot::resetForTests();
        }
    }

    private function issueFor(ExternalToolHealthCheck $check, ExternalTool $tool): ?HealthIssue
    {
        foreach ($check->issues() as $issue) {
            if ($issue->key === 'tool.' . $tool->value) {
                return $issue;
            }
        }

        return null;
    }

    /** Every issue must send the reader somewhere they can act. */
    public function testEveryIssuePointsAtTheExternalToolsSettings(): void
    {
        foreach ($this->check()->issues() as $issue) {
            self::assertTrue($issue->hasAction());
            self::assertSame('/settings/tools#external-tools', $issue->actionUrl);
        }
    }
}
