<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The helper polkit runs as root to read a fresh install's claim code.
 *
 * The real script runs in bash with the system's programs stubbed on PATH, so what it reads, as
 * whom, and what it prints are its own. The stubs stand in for systemd and for the change of
 * account, which the tests read from what the script asked for.
 */
final class LinuxClaimHelperTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string CODE = 'ABCD-EFGH-JKLM-NPQ2';

    /** @var array{?string}|null What was found, once it was looked for. */
    private static ?array $foundBash = null;

    private string $bash;

    private string $work;

    private ?Process $server = null;

    protected function setUp(): void
    {
        $bash = self::findBash();
        if ($bash === null) {
            self::markTestSkipped('No bash on this machine.');
        }
        $this->bash = $bash;
        $this->work = strtr($this->createTemporaryDirectory('claim'), chr(92), '/');
        mkdir($this->work . '/bin', 0700);
        mkdir($this->work . '/data', 0700);

        // systemd-run keeps its own words and runs the rest, with the script that comes on stdin.
        $this->stub(
            'systemd-run',
            'while [ "$1" != "--" ]; do printf "%s\n" "$1" >>"' . $this->work . '/unit"; shift; done; shift; exec "$@"',
        );
    }

    protected function tearDown(): void
    {
        // The stand-in is ended by the id it gave, because exec leaves Windows' own bash process.
        if ($this->server !== null) {
            (new Process([$this->bash, '-c', 'kill "$(cat "$0")"', $this->work . '/pid']))->run();
            $this->server->stop(0);
        }
    }

    public function testTheCodeIsReadAsTheServiceAccountFromTheRunningServersDataRoot(): void
    {
        file_put_contents($this->work . '/data/claim-code.txt', self::CODE . "\n");
        $this->runServer();

        $helper = $this->runHelper();

        self::assertSame(0, $helper->getExitCode(), $helper->getErrorOutput());
        self::assertSame(self::CODE . "\n", $helper->getOutput());
        $asked = (string) file_get_contents($this->work . '/unit');
        $words = ['--pipe', '--wait', '--collect', '--property=User=tabularr', '--property=Group=tabularr',
            '--property=NoNewPrivileges=yes', '--property=RuntimeMaxSec=10', '--property=KillSignal=SIGKILL'];
        foreach ($words as $word) {
            self::assertSame(2, substr_count($asked, $word . "\n"), $word . ' is missing from a read.');
        }
        self::assertStringNotContainsString(self::CODE, $asked, 'The code is on no command line.');
    }

    /**
     * What the service account owns is named only in the script systemd runs as that account. Root
     * asks systemd for the process and reads nothing of it.
     */
    public function testNothingOfTheServiceAccountsIsReadAsRoot(): void
    {
        $script = (string) preg_replace('/^\s*#.*$/m', '', $this->script());
        self::assertMatchesRegularExpression("/<<'SCRIPT'\n.*\nSCRIPT\n/s", $script);
        $root = (string) preg_replace("/<<'SCRIPT'\n.*\nSCRIPT\n/s", '', $script);

        foreach (['/proc/', 'data_dir', 'claim-code.txt', 'TABULARR_DATA_DIR', 'eval', '/etc'] as $word) {
            self::assertStringNotContainsString($word, $root, 'Root names ' . $word . '.');
        }
        self::assertStringContainsString('code="$(as_account print | head -c 64)"', $root, 'Root takes no more than a code.');
        self::assertStringContainsString('head -c 131072 "/proc/$1/environ"', $script, 'An endless environment is cut.');
    }

    /**
     * What is printed has a code's exact shape, so a link the service account planted in the
     * file's place prints nothing of the file it leads to. One Server serves every case, because
     * a run starts a dozen processes and Windows starts them slowly.
     */
    public function testAnythingButACodeIsNotPrinted(): void
    {
        $this->runServer();

        foreach ([
            "root:x:0:0:root:/root:/bin/bash\n",
            "ABCD-EFGH-JKLM-NPQ1\n",
            "A-AA-AAAA-AAAA-AAAA\n",
            self::CODE . "\nmore\n",
        ] as $contents) {
            file_put_contents($this->work . '/data/claim-code.txt', $contents);
            $helper = $this->runHelper();

            self::assertSame(4, $helper->getExitCode(), $contents);
            self::assertSame('', $helper->getOutput(), $contents);
            self::assertSame("The claim code file does not hold a claim code.\n", $helper->getErrorOutput(), $contents);
        }

        unlink($this->work . '/data/claim-code.txt');
        self::assertSame(3, $this->runHelper()->getExitCode(), 'An install with no code was claimed.');
    }

    /** A data root that cannot be reached, or a unit that cannot be run, is no claimed install. */
    public function testAReadThatFailsIsNotAClaimedInstall(): void
    {
        $this->runServer($this->work . '/gone');
        $helper = $this->runHelper();
        self::assertSame(4, $helper->getExitCode());
        self::assertSame("Tabularr Server's data folder could not be opened.\n", $helper->getErrorOutput());

        // systemd answers 1 for a unit it could not run, and 127 stands for no such program.
        foreach (['1', '127', '126', '143'] as $status) {
            $this->stub('systemd-run', 'exit ' . $status);
            $helper = $this->runHelper();
            self::assertSame(4, $helper->getExitCode(), $status);
            self::assertSame("Tabularr Server's data folder could not be read.\n", $helper->getErrorOutput());
        }
    }

    public function testAServerThatDoesNotRunHasNoCode(): void
    {
        foreach (['echo 0', 'exit 127'] as $answer) {
            $this->stub('systemctl', $answer);
            $helper = $this->runHelper();

            self::assertSame(4, $helper->getExitCode(), $answer);
            self::assertSame("Tabularr Server is not running.\n", $helper->getErrorOutput());
        }
    }

    /** A caller chooses nothing: no argument is taken, and its own TABULARR_DATA_DIR is not read. */
    public function testTheCallerChoosesNothing(): void
    {
        $refused = $this->runHelper(['/etc/shadow']);
        self::assertSame(2, $refused->getExitCode());
        self::assertSame('', $refused->getOutput());

        file_put_contents($this->work . '/data/claim-code.txt', self::CODE . "\n");
        mkdir($this->work . '/data/own');
        $this->runServer();

        $helper = $this->runHelper([], ['TABULARR_DATA_DIR' => $this->posix($this->work . '/data/own')]);
        self::assertSame(self::CODE . "\n", $helper->getOutput());
    }

    private function runServer(?string $dataDir = null): void
    {
        // A running process with the Server's environment, whose own id the systemctl stub names.
        $this->server = new Process(
            [$this->bash, '-c', 'echo $$ >"' . $this->work . '/pid.tmp"; mv "' . $this->work . '/pid.tmp" "' . $this->work . '/pid"; exec sleep 600'],
            null,
            ['TABULARR_DATA_DIR' => $this->posix($dataDir ?? $this->work . '/data')],
        );
        $this->server->disableOutput();
        $this->server->start();
        $until = microtime(true) + 60;
        while (!is_file($this->work . '/pid') && microtime(true) < $until) {
            usleep(20_000);
        }
        self::assertFileExists($this->work . '/pid', 'The stand-in for the Server runs.');
        $this->stub('systemctl', 'cat "' . $this->work . '/pid"');
    }

    /**
     * @param list<string>          $arguments
     * @param array<string, string> $environment
     */
    private function runHelper(array $arguments = [], array $environment = []): Process
    {
        // In dash where there is one, which is /bin/sh on Debian and Ubuntu.
        $command = 'PATH="' . $this->posix($this->work . '/bin') . ':/usr/bin:/bin"; export PATH; '
            . 'shell="$(command -v dash)" || shell=bash; exec "$shell" "$0" "$@"';
        $helper = new Process(
            [$this->bash, '-c', $command, dirname(__DIR__, 3) . '/deploy/linux/tabularr-claim.sh', ...$arguments],
            null,
            $environment,
        );
        $helper->setTimeout(300);
        $helper->run();

        return $helper;
    }

    private function stub(string $name, string $body): void
    {
        file_put_contents($this->work . '/bin/' . $name, "#!/bin/sh\n" . $body . "\n");
        chmod($this->work . '/bin/' . $name, 0755);
    }

    /** A Windows drive path as bash's PATH spells it. */
    private function posix(string $path): string
    {
        return (string) preg_replace_callback('#^([A-Za-z]):#', static fn(array $drive): string => '/' . strtolower($drive[1]), $path);
    }

    private function script(): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3) . '/deploy/linux/tabularr-claim.sh');
    }

    private static function findBash(): ?string
    {
        self::$foundBash ??= [self::lookForBash()];

        return self::$foundBash[0];
    }

    private static function lookForBash(): ?string
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            foreach (['/bin/bash', '/usr/bin/bash'] as $candidate) {
                if (is_executable($candidate)) {
                    return $candidate;
                }
            }

            return null;
        }

        // Git for Windows carries a bash, and the one on PATH may be WSL's.
        $git = (new ExecutableFinder())->find('git');
        if ($git === null) {
            return null;
        }
        $git = new Process([$git, '--exec-path']);
        $git->run();
        $candidate = dirname(trim($git->getOutput()), 3) . '/bin/bash.exe';

        return is_file($candidate) ? $candidate : null;
    }
}
