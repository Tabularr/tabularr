<?php

declare(strict_types=1);

namespace Tests\Integration\Deployment;

use App\Config\Deployment\ClaimCodeCommand;
use App\Config\Deployment\ClaimCodeSwitch;
use App\Config\Deployment\InstallReportLayout;
use App\Config\Deployment\InstallReportNotes;
use App\Core\Platform\HostPlatform;
use App\Core\Process\ProcessEnvironment;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Json\JsonErrorText;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * bin/install-summary.php as a package's script runs it: each state's words and commands, the
 * claim code, the port and the folders this data root names, and whose answer counts.
 */
final class InstallSummaryScriptTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string REPO_ROOT = __DIR__ . '/../../..';

    private int $port;

    private const string WAITING = 'Tabularr Server is waiting, and starts by itself once the port is free.';

    /**
     * How long a server that a case started has to listen and to answer. The report ends its wait at
     * the first answer. Without a wait it asks once, for a moment, and a busy computer made a server that was
     * about to answer read as one that has not answered yet.
     */
    private const int ANSWER_SECONDS = 120;

    protected function setUp(): void
    {
        // A port nothing listens on, because other runs of this test may be at work beside it.
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($socket);
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        $this->port = (int) substr($name, (int) strrpos($name, ':') + 1);
    }

    /** @return iterable<string, array{string, list<string>, list<string>}> */
    public static function states(): iterable
    {
        yield 'the service failed' => ['failed', [
            'is installed, but it could not start.',
            'Read why       sudo journalctl -u tabularr -n 50 --no-pager',
            'Then start it  sudo systemctl start tabularr',
            'It opens at    http://localhost:{port}/',
        ], ['Open it at', '-u tabularr -e']];
        yield 'an administrator turned it off' => ['turned-off', [
            'It was left stopped, because its service is turned off on this computer.',
            'Start it       sudo systemctl enable --now tabularr',
            'It opens at    http://localhost:{port}/',
        ], ['Open it at']];
        yield 'it was stopped before' => ['stopped', [
            'It was left stopped, as it was before.',
            'Start it       sudo systemctl start tabularr',
        ], ['Open it at']];
        yield 'policy-rc.d allows no start' => ['not-allowed', [
            'It was not started, because /usr/sbin/policy-rc.d on this computer allows no',
            'Start it       sudo systemctl start tabularr',
            'It opens at    http://localhost:{port}/',
        ], ['Open it at', 'as it was before']];
        yield 'policy-rc.d allowed no restart after an upgrade' => ['not-restarted', [
            'is installed, but the server still runs the version that was installed before it, because /usr/sbin/policy-rc.d on this computer allows no service to restart now.',
            'Restart it     sudo systemctl restart tabularr',
            'It opens at    http://localhost:{port}/',
        ], ['Open it at', 'and running']];
        yield 'a fresh Arch install' => ['new', [
            'is installed. Start it now and at every boot with:',
            '    sudo systemctl enable --now tabularr',
            'Then open      http://localhost:{port}/',
        ], ['Open it at']];
    }

    /**
     * @param list<string> $said
     * @param list<string> $never
     */
    #[DataProvider('states')]
    public function testEachStateNamesItsOwnCommand(string $state, array $said, array $never): void
    {
        $root = $this->freshInstall();

        [$exit, $output] = $this->summary($root, ['--service=tabularr', '--state=' . $state]);

        self::assertSame(0, $exit, 'A state that asks nothing never fails an install.');
        $flat = $this->flat($output);
        foreach ($said as $text) {
            self::assertStringContainsString($this->flat($this->at($text)), $flat);
        }
        foreach ($never as $text) {
            self::assertStringNotContainsString($text, $output);
        }
        self::assertStringContainsString('See its state  systemctl status tabularr', $output);
        $this->assertNamesTheClaimCodeOf($root, $output);
    }

    /**
     * The claim code and its command are the last rows of the report in every state that has them.
     * What a package manager prints after the report, such as needrestart's summary, pushes the
     * report's top off the screen first, and the code is the one row a person has to act on.
     */
    public function testTheClaimCodeAndItsCommandAreTheLastRowsOfTheReport(): void
    {
        $root = $this->freshInstall();

        foreach (['failed', 'turned-off', 'stopped', 'new', 'running'] as $state) {
            [, $output] = $this->summary($root, ['--service=tabularr', '--state=' . $state, '--wait-seconds=0']);
            $rows = array_values(array_filter(explode("\n", $output), static fn(string $line): bool => trim($line) !== ''));

            self::assertGreaterThan(6, count($rows), $state);
            self::assertStringStartsWith('    Claim code     ', $rows[count($rows) - 3], $state . "\n" . $output);
            self::assertStringStartsWith('    Print it again sudo cat ', $rows[count($rows) - 2], $state);
            self::assertSame(str_repeat('-', 74), $rows[count($rows) - 1], $state);
            // A blank line sets the two rows apart from the rows above them.
            self::assertStringContainsString("\n\n    Claim code     ", $output, $state);
        }
    }

    /** Neither form can be opened, so neither names an address or the code the first page asks for. */
    public function testAnInstallNothingRunsNamesNoAddressAndNoCode(): void
    {
        $root = $this->freshInstall();

        [$exit, $refused] = $this->summary($root, ['--service=tabularr', '--state=not-set-up']);
        self::assertSame(0, $exit);
        self::assertStringContainsString('is installed, but it is not set up, for the reason printed above.', $this->flat($refused));

        [$exit, $noSystemd] = $this->summary($root, ['--state=no-systemd']);
        self::assertSame(0, $exit);
        self::assertStringContainsString(
            'It was not started, because this system does not run systemd, which starts it and keeps it running.',
            $this->flat($noSystemd),
        );
        self::assertStringNotContainsString('systemctl', $noSystemd);

        foreach ([$refused, $noSystemd] as $output) {
            self::assertStringNotContainsString('http://', $output);
            self::assertStringNotContainsString('Claim code', $output);
            self::assertStringContainsString('Data folder', $output);
        }
    }

    public function testAServerThatDoesNotAnswerYetIsNotCalledRunning(): void
    {
        [$exit, $output] = $this->summary($this->freshInstall(), ['--service=tabularr', '--wait-seconds=0']);

        self::assertSame(4, $exit);
        self::assertStringContainsString('is installed, but it has not answered yet.', $this->flat($output));
        self::assertStringContainsString($this->at('Try            http://localhost:{port}/   (it may still be starting)'), $output);
        self::assertStringContainsString('Read its log   sudo journalctl -u tabularr -n 50 --no-pager', $output);
    }

    /** run-app.sh writes the sentence, and the report reads it from the file the unit's folder holds. */
    public function testAServerThatWaitsForItsPortSaysSoAtOnce(): void
    {
        $root = $this->freshInstall();
        $issue = $root . '/startup-issue.txt';
        file_put_contents($issue, "Another program is using port {port}, so Tabularr cannot start.\n  " . self::WAITING . "\n");
        $began = microtime(true);

        [$exit, $output] = $this->summary($root, ['--service=tabularr', '--startup-issue=' . $issue, '--wait-seconds=20']);

        self::assertSame(4, $exit);
        self::assertLessThan(15.0, microtime(true) - $began, 'A wait that has an answer waits out no budget.');
        self::assertStringContainsString(
            $this->at('Another program is using port {port}, so Tabularr starts by itself once that port is free.'),
            $this->flat($output),
        );
        self::assertStringContainsString($this->at('It opens at    http://localhost:{port}/'), $output);
        $this->assertNamesTheClaimCodeOf($root, $output);

        self::assertStringContainsString(self::WAITING, (string) file_get_contents(self::REPO_ROOT . '/deploy/run-app.sh'));
        self::assertStringContainsString(self::WAITING, (string) file_get_contents(self::REPO_ROOT . '/bin/install-summary.php'));
    }

    /**
     * The service account's folder holds the startup issue, and what is not a file there is not read. A
     * pipe nobody writes to would keep the package manager that runs the report.
     */
    public function testAPipeInPlaceOfTheStartupIssueHoldsUpNoReport(): void
    {
        $root = $this->freshInstall();
        $holder = null;
        if (PHP_OS_FAMILY === 'Windows') {
            $pipe = 'tabularr-summary-' . bin2hex(random_bytes(6));
            $issue = '\\\\.\\pipe\\' . $pipe;
            $holder = proc_open(
                ['powershell.exe', '-NoProfile', '-NonInteractive', '-Command', "\$p = New-Object System.IO.Pipes.NamedPipeServerStream '{$pipe}'; 'ready'; \$p.WaitForConnection(); Start-Sleep 120"],
                [1 => ['pipe', 'w']],
                $pipes,
            );
            self::assertIsResource($holder);
            self::assertSame('ready', trim((string) fgets($pipes[1])));
        } else {
            $issue = $root . '/startup-issue.txt';
            self::assertTrue(posix_mkfifo($issue, 0600));
        }

        try {
            $began = microtime(true);
            [$exit, $output] = $this->summary($root, ['--service=tabularr', '--startup-issue=' . $issue, '--wait-seconds=0']);

            self::assertSame(4, $exit);
            self::assertLessThan(60.0, microtime(true) - $began);
            self::assertStringContainsString('is installed, but it has not answered yet.', $this->flat($output));
        } finally {
            if (is_resource($holder)) {
                proc_terminate($holder);
                proc_close($holder);
            }
        }
    }

    /** The holder of a taken port often answers HTTP too, and its answer is not this app's. */
    public function testOnlyThisAppsOwnHealthAnswerCountsAsRunning(): void
    {
        foreach ([
            '{"ok":true,"service":"tabularr","status":"ok"}' => 0,
            '{"ok":true,"service":"something-else"}'         => 4,
            '<html>It works!</html>'                         => 4,
        ] as $body => $expected) {
            $root = $this->freshInstall();
            $answer = $this->createTemporaryDirectory('install-summary-answer');
            file_put_contents($answer . '/router.php', '<?php echo ' . var_export($body, true) . ';');
            $server = proc_open(
                [PHP_BINARY, '-S', '127.0.0.1:' . $this->port, $answer . '/router.php'],
                [1 => ['file', $answer . '/out.txt', 'w'], 2 => ['file', $answer . '/err.txt', 'w']],
                $pipes,
            );
            self::assertIsResource($server);
            try {
                $this->waitForTheServer();
                [$exit, $output] = $this->summary($root, ['--service=tabularr', '--wait-seconds=' . ($expected === 0 ? self::ANSWER_SECONDS : 0)]);
            } finally {
                proc_terminate($server);
                proc_close($server);
            }

            self::assertSame($expected, $exit, $body . "\n" . $output);
            self::assertSame($expected === 0, str_contains($this->flat($output), 'is installed and running.'), $output);
            if ($expected === 0) {
                self::assertStringContainsString($this->at('Open it at     http://localhost:{port}/'), $output);
                $this->assertNamesTheClaimCodeOf($root, $output);
            }
        }
    }

    /**
     * An update's own start begins the update of the database, which took ten minutes on a
     * 6.6 GB library, so the report of such an update says what the address shows meanwhile.
     */
    public function testAServerThatIsUpdatingItsDatabaseSaysSoAndStillNamesItsAddress(): void
    {
        foreach ([
            '{"ok":true,"service":"tabularr","status":"running","storage":"ok"}' => true,
            '{"ok":true,"service":"tabularr","status":"idle","storage":"ok"}'    => false,
        ] as $body => $updating) {
            $root = $this->freshInstall();
            $answer = $this->createTemporaryDirectory('install-summary-update');
            file_put_contents($answer . '/router.php', '<?php echo ' . var_export($body, true) . ';');
            $server = proc_open(
                [PHP_BINARY, '-S', '127.0.0.1:' . $this->port, $answer . '/router.php'],
                [1 => ['file', $answer . '/out.txt', 'w'], 2 => ['file', $answer . '/err.txt', 'w']],
                $pipes,
            );
            self::assertIsResource($server);
            try {
                $this->waitForTheServer();
                [$exit, $output] = $this->summary($root, ['--service=tabularr', '--wait-seconds=' . self::ANSWER_SECONDS]);
            } finally {
                proc_terminate($server);
                proc_close($server);
            }

            self::assertSame(0, $exit, $output);
            self::assertStringContainsString('is installed and running.', $this->flat($output));
            self::assertSame(
                $updating,
                str_contains($this->flat($output), 'It is updating its database, which can take several minutes for a large library, and the address below shows the progress until it is done.'),
                $output,
            );
            self::assertStringContainsString($this->at('Open it at     http://localhost:{port}/'), $output);
        }
    }

    /** A moved database folder is the value that goes wrong without a word, so it has a row of its own. */
    public function testAFolderTheSettingsMovedHasARowOfItsOwn(): void
    {
        $root = $this->freshInstall(['db_dir' => '/srv/tabularr-databases']);

        [, $output] = $this->summary($root, ['--service=tabularr', '--state=new']);

        self::assertMatchesRegularExpression('~Data folder    \S+   \(settings and logs\)~', $output);
        self::assertStringContainsString('Databases      /srv/tabularr-databases', $output);

        [, $output] = $this->summary($this->freshInstall(), ['--service=tabularr', '--state=new']);
        self::assertMatchesRegularExpression('~Data folder    \S+   \(settings, data, and logs\)~', $output);
    }

    public function testASettingsFileThatCannotBeReadNamesTheFileAndTheError(): void
    {
        $root = $this->freshInstall();
        file_put_contents($root . '/config.json', '{"global_config": ');

        [$exit, $output] = $this->summary($root, ['--service=tabularr', '--state=failed']);

        self::assertSame(0, $exit);
        self::assertMatchesRegularExpression('~Could not read \S+/config\.json: ' . preg_quote(JsonErrorText::of('{"global_config": '), '~') . '\n~', $output);
        self::assertStringContainsString('The addresses and folders below are the defaults, not your settings.', $output);
        self::assertStringContainsString('http://localhost:7676/', $output);
    }

    /** A new install with the claim code off, as it is by default, has no code, and no state of its report names one. */
    public function testANewInstallWithTheClaimCodeOffSaysNothingOfACode(): void
    {
        $root = $this->freshInstall([], '');
        self::assertFileDoesNotExist($root . '/claim-code.txt');

        foreach (['failed', 'turned-off', 'stopped', 'new', 'running', 'no-systemd', 'not-set-up'] as $state) {
            [, $output] = $this->summary($root, ['--service=tabularr', '--state=' . $state, '--wait-seconds=0']);
            self::assertStringNotContainsString('laim', $output, $state);
        }
    }

    /** A claimed install has no code, and its report says nothing of one. */
    public function testAClaimedInstallSaysNothingOfACode(): void
    {
        $root = $this->freshInstall();
        unlink($root . '/claim-code.txt');

        [, $output] = $this->summary($root, ['--service=tabularr', '--state=turned-off']);

        self::assertStringNotContainsString('laim', $output);
    }

    /** Every line is under 80 columns, with the four characters dnf 5 puts before each, but for what a person copies. */
    public function testEveryLineFitsATerminalOfEightyColumns(): void
    {
        $root = $this->freshInstall();
        foreach (['failed', 'turned-off', 'stopped', 'no-systemd', 'not-set-up', 'running'] as $state) {
            [, $output] = $this->summary($root, ['--service=tabularr', '--state=' . $state, '--wait-seconds=0']);
            foreach (explode("\n", $output) as $line) {
                if (!str_contains($line, 'sudo') && !str_contains($line, 'Data folder')) {
                    self::assertLessThanOrEqual(76, strlen($line), $state . ': ' . $line);
                }
            }
        }
    }

    /**
     * The report's rows start in the column {@see InstallReportLayout} gives them, where the
     * firewall note it prints under the addresses starts too, the opening sentence two spaces
     * before them, and the rules are as wide as the layout's width, where that note ends.
     */
    public function testTheRowsStartInTheColumnOfTheLayoutThatTheFirewallNoteFollows(): void
    {
        $root = $this->freshInstall();
        foreach (['failed', 'turned-off', 'stopped', 'running'] as $state) {
            [, $output] = $this->summary($root, ['--service=tabularr', '--state=' . $state, '--wait-seconds=0']);
            $lines = explode("\n", $output);

            self::assertContains(str_repeat('-', InstallReportLayout::WIDTH), $lines, $state);
            $rows = array_filter($lines, static fn(string $line): bool => preg_match('/^ +(It opens at|Try|Data folder|See its state|Claim code) /', $line) === 1);
            self::assertGreaterThanOrEqual(3, count($rows), $state . "\n" . $output);
            foreach ($rows as $row) {
                self::assertStringStartsWith(InstallReportLayout::ROW_INDENT, $row, $state);
                self::assertNotSame(' ', $row[strlen(InstallReportLayout::ROW_INDENT)], $state . ': ' . $row);
            }
            $headline = array_values(array_filter($lines, static fn(string $line): bool => str_contains($line, ' is installed')))[0] ?? '';
            self::assertStringStartsWith(InstallReportLayout::HEADLINE_INDENT . 'Tabularr ', $headline, $state);
        }
    }

    /**
     * The notes in parentheses share one column within the report's width, or each sits three
     * spaces after its own value when sharing one would pass it.
     */
    public function testEveryNoteSitsInOneColumnOrThreeSpacesAfterItsValue(): void
    {
        foreach ([[], ['db_dir' => '/srv/tabularr-databases']] as $settings) {
            $root = $this->freshInstall($settings);
            foreach (['failed', 'turned-off', 'stopped', 'new', 'running', 'no-systemd'] as $state) {
                [, $output] = $this->summary($root, ['--service=tabularr', '--state=' . $state, '--wait-seconds=0']);
                $noted = array_values(array_filter(
                    explode("\n", $output),
                    static fn(string $line): bool => preg_match('/ \((?:from another computer|settings|the first page|it may still)/', $line) === 1,
                ));
                self::assertNotSame([], $noted, $state);

                $ownGap = array_filter($noted, static fn(string $line): bool => preg_match('/\S {3}\([^()]*\)$/', $line) === 1);
                $columns = array_unique(array_map(static fn(string $line): int => (int) strrpos($line, ' (') + 1, $noted));
                $oneColumn = count($columns) === 1
                    && array_filter($noted, static fn(string $line): bool => strlen($line) > 76) === [];
                self::assertTrue(count($ownGap) === count($noted) || $oneColumn, $state . "\n" . $output);
            }
        }
    }

    /**
     * The notes of an unclaimed install line up beside the address a home router most often gives,
     * one in 192.168.0.0/24 or 192.168.1.0/24 with a host number of up to three digits, both with
     * every folder where it is by default and with the databases moved.
     */
    public function testTheNotesOfATypicalHomeInstallLineUpInOneColumn(): void
    {
        foreach ([[], ['db_dir' => '/srv/tabularr-databases']] as $settings) {
            [, $output] = $this->summary($this->freshInstall($settings), ['--service=tabularr', '--state=new']);
            $notes = [];
            foreach (['Data folder', 'Claim code'] as $label) {
                self::assertSame(1, preg_match('~^    ' . $label . ' +(\S+)   (\([^()]*\))$~m', $output, $row), $output);
                // A package's data folder, in place of this test's own temporary one.
                $value = $label === 'Data folder' ? '/var/lib/tabularr' : ($row[1] ?? '');
                $notes[] = ['    ' . str_pad($label, 15) . $value, $row[2] ?? ''];
            }
            $address = ['                   http://192.168.1.254:7676/', '(from another computer)'];

            $lines = InstallReportNotes::align([$address, ...$notes], 76);

            $columns = array_unique(array_map(static fn(string $line): int => (int) strrpos($line, ' (') + 1, $lines));
            self::assertCount(1, $columns, implode("\n", $lines));
        }
    }

    private function assertNamesTheClaimCodeOf(string $root, string $output): void
    {
        $code = trim((string) file_get_contents($root . '/claim-code.txt'));
        self::assertStringContainsString('Claim code     ' . $code . '   (the first page asks for it)', $output);
        self::assertStringContainsString('Print it again ' . ClaimCodeCommand::forFile(str_replace('\\', '/', $root) . '/claim-code.txt', HostPlatform::Linux, ''), $output);
        self::assertStringContainsString('Print it again sudo cat ', $output);
    }

    /**
     * A data root as provisioning leaves it, on a port this test alone uses. The claim code is on
     * unless `$claimCode` is '', because most tests here read the rows it adds.
     *
     * @param array<string, mixed> $settings
     */
    private function freshInstall(array $settings = [], string $claimCode = '1'): string
    {
        $root = str_replace('\\', '/', $this->createTemporaryDirectory('install-summary'));
        [$exit, $output] = $this->runScript($root, 'provision.php', [], $claimCode);
        self::assertSame(0, $exit, $output);

        $document = json_decode((string) file_get_contents($root . '/config.json'), true, 32, JSON_THROW_ON_ERROR);
        self::assertIsArray($document);
        $global = $document['global_config'] ?? [];
        self::assertIsArray($global);
        $document['global_config'] = [...$global, 'server.port' => $this->port, ...$settings];
        file_put_contents($root . '/config.json', json_encode($document, JSON_THROW_ON_ERROR));

        return $root;
    }

    private function waitForTheServer(): void
    {
        $until = microtime(true) + self::ANSWER_SECONDS;
        while (microtime(true) < $until) {
            $socket = @fsockopen('127.0.0.1', $this->port, $code, $message, 0.5);
            if (is_resource($socket)) {
                fclose($socket);

                return;
            }
            usleep(100_000);
        }
        self::fail('The stand-in server did not start.');
    }

    private function at(string $text): string
    {
        return str_replace('{port}', (string) $this->port, $text);
    }

    /** The report as one line, because it wraps its sentences. */
    private function flat(string $text): string
    {
        return (string) preg_replace('/\s+/', ' ', $text);
    }

    /**
     * @param list<string> $arguments
     * @return array{int, string}
     */
    private function summary(string $root, array $arguments): array
    {
        return $this->runScript($root, 'install-summary.php', $arguments);
    }

    /**
     * @param list<string> $arguments
     * @return array{int, string}
     */
    private function runScript(string $root, string $script, array $arguments, string $claimCode = '1'): array
    {
        $environment = ProcessEnvironment::forChild(['TABULARR_DATA_DIR' => $root, ClaimCodeSwitch::ENV_VAR => $claimCode]);
        self::assertTrue($environment->isSuccess(), $environment->getMessage());
        $process = proc_open(
            [PHP_BINARY, self::REPO_ROOT . '/bin/' . $script, ...$arguments],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            $environment->getValue(),
        );
        self::assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), str_replace("\r\n", "\n", $output)];
    }
}
