<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\ReadsFolders;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * What the package repository asks of a user's system, and what the packages and the key script
 * may do to it.
 */
#[ReadsFolders('deploy/repository')]
final class PackageRepositoryFilesTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testAptTrustsTheKeyForThisRepositoryAlone(): void
    {
        $sources = $this->read('deploy/repository/templates/tabularr.sources');

        self::assertMatchesRegularExpression('#^Signed-By: /etc/apt/keyrings/tabularr\.gpg$#m', $sources);
        self::assertMatchesRegularExpression('#^URIs: \{\{BASE_URL\}\}/apt$#m', $sources);
        self::assertDoesNotMatchRegularExpression('/^Trusted:|allow-insecure/im', $sources);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function rpmRepositoryFiles(): iterable
    {
        yield 'dnf' => ['tabularr.repo'];
        yield 'zypper' => ['tabularr-opensuse.repo'];
    }

    #[DataProvider('rpmRepositoryFiles')]
    public function testDnfAndZypperCheckTheIndexAndEveryPackage(string $file): void
    {
        $repo = $this->section($file);

        self::assertSame('1', $repo['gpgcheck'] ?? null);
        self::assertSame('1', $repo['repo_gpgcheck'] ?? null);
        self::assertSame('{{BASE_URL}}/rpm/$basearch', $repo['baseurl'] ?? null, 'An arm64 computer would need another file.');
    }

    public function testZypperChecksEachPackagesOwnSignatureAsWell(): void
    {
        $repo = $this->section('tabularr-opensuse.repo');

        // zypper checks a package's own signature only when the list of versions has none, unless
        // pkg_gpgcheck says to, so without it a package signed by another key installs from a
        // signed list. dnf checks both with gpgcheck alone.
        self::assertSame('1', $repo['pkg_gpgcheck'] ?? null);
    }

    public function testDnfReadsTheKeyFromTheFileTheFirstCommandSaves(): void
    {
        $repo = $this->section('tabularr.repo');

        self::assertSame('file:///etc/pki/rpm-gpg/RPM-GPG-KEY-tabularr', $repo['gpgkey'] ?? null, 'A second address makes dnf ask about a key it already took.');
        self::assertSame('1', $repo['auto_import_local_keys'] ?? null, 'GNOME Software on Fedora answers no to the key question and leaves the repository out.');
    }

    /**
     * dnf keeps a repository's list of versions for 48 hours when the file names no
     * metadata_expire, so `dnf upgrade` and the software center would miss a new release for up to
     * two days. Fedora's dnf5 timer runs `dnf5 makecache` every three hours plus up to an hour, and
     * that command fetches only a list that has expired, so a list kept for longer than three hours
     * lets the timer pass over a release for as long as the list is kept plus four hours. Two hours
     * makes every run of the timer fetch the list, so a computer's own timer finds a release within
     * four hours, and dnf 4's timer on Rocky, which fetches every three hours whatever the list's age,
     * within five.
     */
    public function testDnfLooksForANewReleaseWithinHours(): void
    {
        $repo = $this->section('tabularr.repo');

        self::assertSame('2h', $repo['metadata_expire'] ?? null, 'A longer time lets the dnf5 timer, which runs every three hours, pass over a release.');
    }

    /**
     * The guide's own upgrade command fetches the newest list of versions first, so a person who
     * runs it right after a release gets that release, whatever list dnf kept.
     */
    public function testTheGuidesUpgradeCommandFetchesTheNewestList(): void
    {
        $guide = $this->read('site/content/guides/getting-started/fedora-rocky-and-rhel.md');

        self::assertMatchesRegularExpression('/^\$ sudo dnf upgrade --refresh$/m', $guide);
        self::assertDoesNotMatchRegularExpression('/^\$ sudo dnf upgrade$/m', $guide, 'A plain dnf upgrade can use a list of versions from before the release.');
    }

    public function testACacheKeepsNoIndexAndKeepsWhatNeverChanges(): void
    {
        $rules = $this->read('deploy/repository/templates/htaccess');

        self::assertStringContainsString('Header set Cache-Control "no-store"', $rules);
        self::assertSame(1, preg_match('#FilesMatch "(\^\[0-9a-f\].+)"#', $rules, $hashed));
        $hashed = '~' . ($hashed[1] ?? '') . '~';
        self::assertSame(1, preg_match($hashed, str_repeat('a', 64) . '-primary.xml.gz'));
        self::assertSame(1, preg_match($hashed, str_repeat('a', 64)));
        foreach (['InRelease', 'Release', 'Packages.gz', 'repomd.xml', 'published.json', 'tabularr.gpg'] as $index) {
            self::assertSame(0, preg_match($hashed, $index), $index);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function packageScripts(): iterable
    {
        foreach (['deploy/debian/postinst', 'deploy/debian/prerm', 'deploy/debian/postrm', 'deploy/rpm/tabularr.spec'] as $script) {
            yield $script => [$script];
        }
    }

    #[DataProvider('packageScripts')]
    public function testNoPackageAddsTheRepository(string $script): void
    {
        $text = $this->read($script);

        foreach (['sources.list', 'yum.repos.d', 'zypper addrepo', 'apt-key', 'rpm --import', 'rpmkeys', 'packages.tabularr.com'] as $forbidden) {
            self::assertStringNotContainsString($forbidden, $text, "{$script} touches the system's repositories.");
        }
    }

    /**
     * wget empties the file it saves to before it asks the host, and curl writes into it as the
     * bytes come. So each setup file is saved under another name, and a finished download is moved.
     */
    public function testADownloadThatFailsLeavesTheSetupFileInPlace(): void
    {
        $root  = dirname(__DIR__, 3) . '/';
        $found = [];
        foreach (glob($root . '{README.md,docs/*.md,deploy/repository/templates/*,site/content/releases.yaml,site/content/guides/*/*.md,site/content/manual/*/*.md}', GLOB_BRACE) ?: [] as $file) {
            foreach (explode("\n", html_entity_decode((string) file_get_contents($file))) as $line) {
                if (preg_match('#(?:wget|curl) .*(?:packages\.tabularr\.com|\{\{BASE_URL\}\})/#', $line) !== 1) {
                    continue;
                }
                self::assertMatchesRegularExpression('#sudo (?:wget -O|curl -fo) (/etc/\S+)\.new \S+ && sudo mv \1\.new \1$#', rtrim(str_replace(['<pre><code>', '</code></pre>'], '', $line)), substr($file, strlen($root)));
                $found[] = $file;
            }
        }
        self::assertCount(12, $found, 'Four commands in each of the repository page and releases.yaml, and two in each of the guides.');
    }

    public function testNothingUsesAptKeyOrTurnsACheckOff(): void
    {
        $root = dirname(__DIR__, 3) . '/';
        foreach (glob($root . '{deploy/repository/*,deploy/repository/templates/*,site/content/guides/getting-started/*.md,site/content/releases.yaml}', GLOB_BRACE) ?: [] as $file) {
            if (!is_file($file)) {
                continue;
            }
            $text = (string) file_get_contents($file);
            foreach (['apt-key', 'trusted=yes', '--allow-unauthenticated', '--nogpgcheck', '--no-gpg-checks', 'gpgcheck=0', '--no-check-certificate', 'curl -k'] as $forbidden) {
                self::assertStringNotContainsString($forbidden, $text, substr($file, strlen($root)) . ' weakens a check.');
            }
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function keyrings(): iterable
    {
        yield 'the .deb and apt' => ['deploy/debian/postinst', 'tabularr.gpg'];
        yield 'the .rpm and dnf' => ['deploy/rpm/tabularr.spec', 'tabularr.asc'];
    }

    /**
     * The refresh runs as it is in the script, on copies of the two folders.
     */
    #[DataProvider('keyrings')]
    public function testAnUpgradeReplacesOnlyAKeyTheRepositoryPublishedEarlier(string $script, string $name): void
    {
        $bash = self::bash();
        if ($bash === null) {
            self::markTestSkipped('No bash on this host.');
        }
        $text  = $this->read($script);
        $start = strpos($text, "KEYRING=/etc/");
        self::assertNotFalse($start);
        $end = strpos($text, "\nfi\n", $start);
        self::assertNotFalse($end);
        $folder = $this->createTemporaryDirectory('keyring');
        $block  = substr($text, $start, $end - $start + 4);
        $block  = (string) preg_replace('#^KEYRING=.*$#m', 'KEYRING=etc/key', $block);
        $block  = (string) preg_replace('#^KEYRING_SHIPPED=.*$#m', 'KEYRING_SHIPPED=shipped', $block);
        self::assertStringNotContainsString('%', $block, 'rpm would expand a macro in this.');
        mkdir($folder . '/etc');
        mkdir($folder . '/shipped');
        file_put_contents($folder . '/shipped/' . $name, 'new key');
        file_put_contents($folder . '/shipped/superseded.txt', hash('sha256', 'old key') . "\n");
        $run = function (?string $held) use ($bash, $block, $folder): ?string {
            $file = $folder . '/etc/key';
            is_file($file) && unlink($file);
            $held === null || file_put_contents($file, $held);
            $process = new Process([$bash, '-c', "set -e\nlog() { echo \"\$*\"; }\n" . $block], $folder);
            $process->setTimeout(60);
            $process->run();
            self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
            self::assertFileDoesNotExist($file . '.new');

            return is_file($file) ? (string) file_get_contents($file) : null;
        };

        self::assertSame('new key', $run('old key'));
        self::assertSame('a key of the user', $run('a key of the user'));
        self::assertSame('new key', $run('new key'));
        self::assertNull($run(null), 'A package created the key file, which adds trust nobody asked for.');
    }

    public function testAnUploadRefusesALayoutThatIsOlderThanTheFolder(): void
    {
        $bash = self::bash();
        if ($bash === null) {
            self::markTestSkipped('No bash on this host.');
        }
        $folder = $this->createTemporaryDirectory('upload');
        foreach (['public', 'upload/1-packages', 'upload/2-indexes', 'upload/3-switch', 'bin'] as $path) {
            mkdir($folder . '/' . $path, 0o777, true);
        }
        file_put_contents($folder . '/public/published.json', 'new');
        file_put_contents($folder . '/upload/3-switch/published.json', 'old');
        file_put_contents($folder . '/bin/rsync', "#!/bin/sh\necho sent\n");
        chmod($folder . '/bin/rsync', 0o755);
        $upload = str_replace('\\', '/', dirname(__DIR__, 3)) . '/deploy/repository/upload.sh';
        $run    = static function () use ($bash, $upload, $folder): Process {
            $process = new Process([$bash, '-c', 'PATH="$PWD/bin:$PATH" exec bash "$1" --output . --to user@host:folder', 'bash', $upload], $folder);
            $process->setTimeout(60);
            $process->run();

            return $process;
        };

        $stale = $run();
        self::assertNotSame(0, $stale->getExitCode());
        self::assertStringContainsString('is older than', $stale->getErrorOutput());
        self::assertStringNotContainsString('sent', $stale->getOutput());

        file_put_contents($folder . '/upload/3-switch/published.json', 'new');
        $whole = $run();
        self::assertSame(0, $whole->getExitCode(), $whole->getErrorOutput());
        self::assertSame(3, substr_count($whole->getOutput(), "sent\n"));
    }

    public function testThePublicKeyFilesNeverHoldASecret(): void
    {
        $folder = dirname(__DIR__, 3) . '/deploy/repository';
        foreach (glob($folder . '/keys/*') ?: [] as $file) {
            self::assertContains(basename($file), ['tabularr.gpg', 'tabularr.asc', 'superseded.txt']);
            self::assertStringNotContainsString('PRIVATE KEY', (string) file_get_contents($file), basename($file));
        }
        self::assertMatchesRegularExpression('/--export-options export-minimal/', $this->read('deploy/repository/make-key.sh'));
    }

    /**
     * The `[tabularr]` section of a repository file.
     *
     * @return array<array-key, mixed>
     */
    private function section(string $file): array
    {
        $sections = parse_ini_string($this->read('deploy/repository/templates/' . $file), true, INI_SCANNER_RAW);
        self::assertIsArray($sections);
        $section = $sections['tabularr'] ?? null;
        self::assertIsArray($section);

        return $section;
    }

    private function read(string $relative): string
    {
        $path = dirname(__DIR__, 3) . '/' . $relative;
        self::assertFileExists($path);

        return (string) file_get_contents($path);
    }

    /** Git for Windows' bash on Windows, and the system bash elsewhere. */
    private static function bash(): ?string
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            foreach (['/bin/bash', '/usr/bin/bash'] as $candidate) {
                if (is_executable($candidate)) {
                    return $candidate;
                }
            }

            return null;
        }

        $git = new Process(['git', '--exec-path']);
        $git->run();
        if (!$git->isSuccessful()) {
            return null;
        }
        $candidate = dirname(trim($git->getOutput()), 3) . '/bin/bash.exe';

        return is_file($candidate) ? $candidate : null;
    }
}
