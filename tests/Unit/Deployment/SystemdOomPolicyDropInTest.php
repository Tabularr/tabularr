<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Keeps the packaged unit free of the directives that systemd 239, which Rocky 8 and AlmaLinux 8
 * run, does not know, because that systemd warns about each one on every reload and the warnings
 * reach the journal of every Rocky 8 install. `OOMPolicy=continue` still matters on systemd 243
 * and newer, so it lives in a drop-in, `tabularr.service.d/oom-policy.conf`. The .deb and the Arch
 * package install the drop-in as a file, because every system they install on runs systemd 243 or
 * newer. The .rpm serves Fedora and Rocky 9 as well as Rocky 8, so its `%post` writes the drop-in
 * only where the running systemd knows the directive, and lists it as `%ghost` so an erase takes
 * it away. The package carries no copy of the drop-in file, because its `deploy/` holds only what
 * the supervisor runs, so `%post` writes the file's directives itself, and a test here keeps the
 * two the same.
 */
final class SystemdOomPolicyDropInTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string UNIT = 'deploy/linux/tabularr.service';

    private const string DROP_IN = 'deploy/linux/tabularr.service.d/oom-policy.conf';

    private const string INSTALLED_DROP_IN = '/usr/lib/systemd/system/tabularr.service.d/oom-policy.conf';

    /** The directives systemd 239 does not know, each with the systemd version that brought it. */
    private const array NEWER_THAN_239 = [
        'OOMPolicy' => 243,
        'FinalKillSignal' => 243,
    ];

    public function testTheUnitNamesNoDirectiveThatSystemd239DoesNotKnow(): void
    {
        $found = [];
        foreach (explode("\n", $this->read(self::UNIT)) as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
                continue;
            }
            $key = (string) strstr($line, '=', true);
            if (array_key_exists($key, self::NEWER_THAN_239)) {
                $found[] = $line;
            }
        }

        self::assertSame([], $found, 'systemd 239 warns about these on every reload of a Rocky 8 install.');
    }

    public function testTheDropInKeepsTheServiceRunningWhenTheKernelEndsAToolForMemory(): void
    {
        self::assertSame(['[Service]', 'OOMPolicy=continue'], $this->directives($this->read(self::DROP_IN)));
    }

    public function testTheDebAndTheArchPackageInstallTheDropInBesideTheUnit(): void
    {
        foreach (['deploy/debian/build-deb.sh', 'deploy/arch/build-arch.sh'] as $builder) {
            self::assertMatchesRegularExpression(
                '#install -D -m 0644 "\$APP_ROOT/' . preg_quote(self::DROP_IN, '#') . '" \\\\\n\s+"\$STAGE' . preg_quote(self::INSTALLED_DROP_IN, '#') . '"#',
                $this->read($builder),
                $builder . ' does not install the drop-in, so its install loses OOMPolicy=continue.',
            );
        }
    }

    public function testTheRpmOwnsTheDropInAsAGhostAndWritesItBeforeTheReload(): void
    {
        $spec = $this->read('deploy/rpm/tabularr.spec');
        self::assertStringContainsString("%dir /usr/lib/systemd/system/tabularr.service.d\n", $spec);
        self::assertStringContainsString('%ghost ' . self::INSTALLED_DROP_IN . "\n", $spec);

        self::assertSame(1, preg_match('/^%post\n(.*?)^%preun\n/ms', $spec, $match));
        $post = $match[1] ?? '';
        $place = strpos($post, 'OOM_DROP_IN=' . self::INSTALLED_DROP_IN . "\n");
        $reload = strpos($post, 'systemctl daemon-reload');
        self::assertIsInt($place, '%post does not write the drop-in.');
        self::assertIsInt($reload);
        self::assertLessThan($reload, $place, 'The drop-in is written after the reload that reads it.');

        // rpmbuild wants every %ghost path in the build root, so the builder stages an empty one.
        self::assertStringContainsString('"$STAGE' . self::INSTALLED_DROP_IN . '"', $this->read('deploy/rpm/build-rpm.sh'));
    }

    /**
     * The block of the spec's `%post` that writes the drop-in, run under bash with a stand-in
     * `systemctl` for each version: systemd 243 and newer get the directives the drop-in file in the
     * repository holds, and an older systemd gets none and loses one an earlier install left.
     */
    public function testTheRpmWritesTheDropInOnlyWhereSystemdKnowsTheDirective(): void
    {
        $bash = self::findBash();
        if ($bash === null) {
            self::markTestSkipped('No bash on this machine.');
        }
        self::assertSame(1, preg_match('/^OOM_DROP_IN=.*?^fi$/ms', $this->read('deploy/rpm/tabularr.spec'), $match));
        $block = $match[0] ?? '';
        $work = strtr($this->createTemporaryDirectory('oom-policy'), chr(92), '/');
        mkdir($work . '/bin', 0700);
        $placed = $work . '/root' . self::INSTALLED_DROP_IN;
        mkdir(dirname($placed), 0700, true);
        $script = $work . '/place.sh';
        file_put_contents($script, str_replace(self::INSTALLED_DROP_IN, $this->posix($placed), $block) . "\n");

        foreach ([
            ['systemd 252 (252-51.el9_6)', true],
            ['systemd 239 (239-82.el8_10.5)', false],
            ['systemd 258 (258.2-1.fc44)', true],
            ['systemd 243', true],
            ['systemd 242', false],
            ['systemd 255 (255.4-1ubuntu8.17)', true],
            ['systemd 262 (262.1-1-arch)', true],
            // A systemctl that prints no version, as where it cannot reach a running systemd.
            ['', false],
        ] as [$version, $expected]) {
            file_put_contents($work . '/bin/systemctl', $version === ''
                ? "#!/bin/sh\nexit 1\n"
                : "#!/bin/sh\n[ \"\$1\" = --version ] && echo '{$version}' && echo '+PAM +AUDIT'\n");
            chmod($work . '/bin/systemctl', 0755);
            // A drop-in an earlier install left, which an older systemd has to lose.
            file_put_contents($placed, "[Service]\nOOMPolicy=continue\n");

            $run = new Process([
                $bash, '-c', 'PATH="$1:/usr/bin:/bin"; export PATH; set -e; . "$2"', 'post',
                $this->posix($work . '/bin'), $this->posix($script),
            ]);
            $run->run();

            self::assertSame(0, $run->getExitCode(), $version . ': ' . $run->getErrorOutput());
            self::assertSame($expected, is_file($placed), $version);
            if ($expected) {
                self::assertSame($this->directives($this->read(self::DROP_IN)), $this->directives((string) file_get_contents($placed)), $version);
            }
        }
    }

    /** @return list<string> The lines of a unit file that are neither blank nor comments. */
    private function directives(string $file): array
    {
        return array_values(array_filter(
            array_map('trim', explode("\n", $file)),
            static fn(string $line): bool => $line !== '' && !str_starts_with($line, '#'),
        ));
    }

    private function read(string $relative): string
    {
        $path = dirname(__DIR__, 3) . '/' . $relative;
        self::assertFileExists($path);

        return (string) file_get_contents($path);
    }

    /** A Windows drive path as bash spells it. */
    private function posix(string $path): string
    {
        return (string) preg_replace_callback('#^([A-Za-z]):#', static fn(array $drive): string => '/' . strtolower($drive[1]), $path);
    }

    private static function findBash(): ?string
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
