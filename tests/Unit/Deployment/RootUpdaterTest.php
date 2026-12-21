<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use App\Core\AppVersion;
use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TabularrRootUpdater;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\Updates\ThrowawaySigningKey;

require_once dirname(__DIR__, 3) . '/deploy/tabularr-update.php';

/**
 * The root updater the Linux packages run when the app asks for an update, deploy/tabularr-update.php.
 *
 * It runs as root, so every case here is about what it refuses as much as what it installs: a feed
 * no release key signed, an older feed, a release that is not newer, a download whose SHA-256 is
 * another, and updates turned off. Each case builds a program folder whose AppVersion.php and key
 * list are the package's, a feed the throwaway key signs, and a package manager that records what
 * it was asked to run.
 */
final class RootUpdaterTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string INSTALLED = '0.2.0.100-beta';

    private const string RELEASE = '0.3.0.200-beta';

    private string $root;

    private ThrowawaySigningKey $key;

    /** @var list<list<string>> */
    private array $ran = [];

    /** @var array<string, int> The time each address was given to answer in, in seconds. */
    private array $timeouts = [];

    /** @var array<string, string> What each address serves. */
    private array $served = [];

    private string $issued = '2026-12-19T00:00:00Z';

    /** @var list<string> The output of `apt-cache policy tabularr`. */
    private array $policy = [];

    private string $packageKind = 'deb';

    private int $installExit = 0;

    /** How often the download of the package says that it is still at work. */
    private int $aliveCalls = 0;

    /** How often it was said, each a `started` in the outcome file. */
    private int $startedAgain = 0;

    protected function setUp(): void
    {
        $this->root = $this->createTemporaryDirectory('root-updater');
        foreach (['program/src/Core', 'program/src/Updates', 'data', 'request', 'outcomes', 'bin'] as $folder) {
            mkdir($this->root . '/' . $folder, 0o777, true);
        }
        $this->key = new ThrowawaySigningKey();
        file_put_contents($this->root . '/program/src/Updates/release-signing-keys.txt', "# The keys\n" . $this->key->line() . "\n");
        $this->stamp(self::INSTALLED);
        $this->served[TabularrRootUpdater::FEED] = $this->feed(self::RELEASE);
        $this->served['https://example.test/Tabularr.0.3.0.200-beta.amd64.deb'] = 'the new package';
    }

    public function testItInstallsTheNewerSignedReleaseFromTheCheckedDownload(): void
    {
        self::assertSame(0, $this->updater()->run());

        $install = $this->installCommand();
        self::assertSame(['apt-get', 'install', '-y'], array_slice($install, 0, 3));
        self::assertSame('Tabularr.0.3.0.200-beta.deb', basename((string) end($install)));
        self::assertSame("installed\n" . self::RELEASE . "\n", $this->outcome());
        self::assertSame([], glob($this->root . '/cache/*') ?: [], 'The download folder is emptied.');
    }

    /** The app's task waits for `checked`, which is written once the download passed and before the install. */
    public function testItSaysCheckedBeforeThePackageManagerRuns(): void
    {
        $outcomes = [];
        $this->updater(sleep: function () use (&$outcomes): void {
            $outcomes[] = $this->outcome();
        })->run();

        self::assertSame(["checked\n" . self::RELEASE . "\n"], $outcomes);
    }

    public function testItInstallsFromThePackageRepositoryWhereItOffersTheRelease(): void
    {
        $this->policy = ['tabularr:', '  Installed: 0.2.0.100~beta', '  Candidate: 0.3.0.200~beta', '  Version table:', '     0.3.0.200~beta 500', '        500 https://packages.tabularr.com/apt stable/main amd64 Packages'];

        $this->updater()->run();

        self::assertSame('tabularr=0.3.0.200~beta', $this->lastArgument());
        self::assertNotContains('https://example.test/Tabularr.0.3.0.200-beta.amd64.deb', $this->fetched());
    }

    /** @return iterable<string, array{string, bool, list<string>}> */
    public static function rpmHosts(): iterable
    {
        yield 'dnf with the repository' => ['dnf', true, ['dnf', '-y', 'install', 'tabularr-0.3.0.200~beta']];
        yield 'dnf with the file' => ['dnf', false, ['dnf', '-y', 'install', 'FILE']];
        yield 'zypper' => ['zypper', false, ['zypper', '--non-interactive', 'install', 'FILE']];
    }

    /** @param list<string> $expected */
    #[DataProvider('rpmHosts')]
    public function testAnRpmIsInstalledWithItsHostsPackageManager(string $manager, bool $offered, array $expected): void
    {
        $this->packageKind = 'rpm';
        touch($this->root . '/bin/' . $manager);
        $this->served = [TabularrRootUpdater::FEED => $this->feed(self::RELEASE), 'https://example.test/Tabularr.0.3.0.200-beta.x86_64.rpm' => 'the new package'];
        $this->policy = $offered ? ['tabularr-0:0.3.0.200~beta-1.fc44.x86_64'] : [];

        $this->updater()->run();

        $install = $this->installCommand();
        if (end($expected) === 'FILE') {
            self::assertSame('Tabularr.0.3.0.200-beta.rpm', basename((string) end($install)));
            array_pop($install);
            array_pop($expected);
        }
        self::assertSame($expected, $install);
    }

    public function testAnArchPackageIsInstalledWithPacman(): void
    {
        $this->packageKind = 'arch';
        $this->served = [TabularrRootUpdater::FEED => $this->feed(self::RELEASE), 'https://example.test/Tabularr.0.3.0.200-beta.x86_64.pkg.tar.zst' => 'the new package'];

        $this->updater()->run();

        self::assertSame(['pacman', '-U', '--noconfirm'], array_slice($this->installCommand(), 0, 3));
    }

    /** @return iterable<string, array{Closure(self): void, string}> */
    public static function refusals(): iterable
    {
        yield 'a feed with no signature' => [static function (self $test): void {
            $test->served[TabularrRootUpdater::FEED] = (string) json_encode(['payload' => base64_encode('{}'), 'signatures' => []]);
        }, 'The update feed is not signed, so nothing was installed.'];
        yield 'a feed another key signed' => [static function (self $test): void {
            $test->served[TabularrRootUpdater::FEED] = ThrowawaySigningKey::feed($test->list(self::RELEASE), $test->issued, [new ThrowawaySigningKey()]);
        }, 'The update feed is not signed by a key this package trusts, so nothing was installed.'];
        yield 'a feed changed after it was signed' => [static function (self $test): void {
            $document = json_decode($test->feed(self::RELEASE), true);
            self::assertIsArray($document);
            self::assertIsString($document['payload'] ?? null);
            $document['payload'] = base64_encode(str_replace('0.3.0.200', '0.3.0.201', (string) base64_decode($document['payload'])));
            $test->served[TabularrRootUpdater::FEED] = (string) json_encode($document);
        }, 'The update feed is not signed by a key this package trusts, so nothing was installed.'];
        yield 'a feed with no time' => [static function (self $test): void {
            $test->issued = 'yesterday';
            $test->served[TabularrRootUpdater::FEED] = $test->feed(self::RELEASE);
        }, 'The update feed does not say when it was signed, so nothing was installed.'];
        yield 'the installed release' => [static function (self $test): void {
            $test->served[TabularrRootUpdater::FEED] = $test->feed(self::INSTALLED);
        }, self::INSTALLED . ' is already the newest release on the beta channel, so nothing was installed.'];
        yield 'an older release' => [static function (self $test): void {
            $test->served[TabularrRootUpdater::FEED] = $test->feed('0.1.0.50-beta');
        }, self::INSTALLED . ' is newer than 0.1.0.50-beta, the newest release on the beta channel, so nothing was installed.'];
        yield 'a download with another SHA-256' => [static function (self $test): void {
            $test->served['https://example.test/Tabularr.0.3.0.200-beta.amd64.deb'] = 'another file';
        }, 'The downloaded file of 0.3.0.200-beta does not match the SHA-256 the update feed names (expected '
            . hash('sha256', 'the new package') . ', got ' . hash('sha256', 'another file') . '). It was deleted, and nothing was installed.'];
        yield 'update checks turned off' => [static function (self $test): void {
            file_put_contents($test->root . '/data/config.json', '{"global_config": {"updates.feed_url": "off"}}');
        }, 'Update checks are off, because updates.feed_url in config.json is off, so nothing was installed.'];
        yield 'a feed address that is not HTTPS' => [static function (self $test): void {
            file_put_contents($test->root . '/data/config.json', '{"global_config": {"updates.feed_url": "http://example.test/updates.json"}}');
        }, 'The update feed in config.json is not an HTTPS address, so nothing was installed.'];
    }

    /** @param Closure(self): void $break */
    #[DataProvider('refusals')]
    public function testItRefusesAndInstallsNothing(Closure $break, string $reason): void
    {
        $break($this);

        self::assertSame(0, $this->updater()->run());

        self::assertSame([], $this->installs());
        self::assertSame("refused\n" . $reason . "\n", $this->outcome());
        self::assertSame([], glob($this->root . '/cache/*') ?: []);
    }

    /** An older feed than one it accepted is refused, as the app refuses one, so a feed held back offers nothing. */
    public function testAnOlderFeedThanOneAcceptedIsRefused(): void
    {
        $this->served[TabularrRootUpdater::FEED] = $this->feed(self::INSTALLED);
        $this->updater()->run();
        $this->issued = '2026-12-18T00:00:00Z';
        $this->served[TabularrRootUpdater::FEED] = $this->feed(self::RELEASE);

        $this->updater()->run();

        self::assertSame([], $this->installs());
        self::assertSame("refused\nThe update feed is older than one this updater already accepted, so nothing was installed.\n", $this->outcome());
    }

    /** A feed only the older key signed is refused once one the newer key signed was accepted. */
    public function testAFeedOfAReplacedKeyIsRefused(): void
    {
        $newer = new ThrowawaySigningKey('newer');
        file_put_contents($this->root . '/program/src/Updates/release-signing-keys.txt', $this->key->line() . "\n" . $newer->line() . "\n");
        $this->served[TabularrRootUpdater::FEED] = ThrowawaySigningKey::feed($this->list(self::INSTALLED), $this->issued, [$newer]);
        $this->updater()->run();
        $this->served[TabularrRootUpdater::FEED] = $this->feed(self::RELEASE);

        $this->updater()->run();

        self::assertSame("refused\nThe update feed is signed with a key that was replaced, so nothing was installed.\n", $this->outcome());
    }

    /** The service account names a channel and nothing more, and a request that is no channel name means the build's own. */
    public function testTheRequestNamesTheChannel(): void
    {
        $list = ['schema' => 1, 'channels' => ['beta' => $this->entry(self::RELEASE), 'stable' => $this->entry('0.4.0.300')]];
        $this->served[TabularrRootUpdater::FEED] = ThrowawaySigningKey::feed($list, $this->issued, [$this->key]);
        $this->served['https://example.test/Tabularr.0.4.0.300.amd64.deb'] = 'the new package';

        file_put_contents($this->root . '/request/update-request', "stable\n");
        $this->updater()->run();
        self::assertSame('Tabularr.0.4.0.300.deb', basename($this->lastArgument()));
        self::assertFileDoesNotExist($this->root . '/request/update-request');

        $this->stamp(self::INSTALLED);
        $this->ran = [];
        file_put_contents($this->root . '/request/update-request', '../../etc/passwd');
        $this->updater()->run();
        self::assertSame('Tabularr.0.3.0.200-beta.deb', basename($this->lastArgument()));
    }

    /** The outcome carries back the token of the request it answers, so the app never reads an earlier answer as this one's. */
    public function testTheOutcomeCarriesTheRequestsToken(): void
    {
        file_put_contents($this->root . '/request/update-request', "beta\n" . str_repeat('a1', 16) . "\n");

        $this->updater()->run();

        self::assertSame("installed\n" . self::RELEASE . "\n" . str_repeat('a1', 16) . "\n", $this->outcome());
    }

    /** A token that is not 32 hexadecimal digits is not carried back. */
    public function testATokenThatIsNoTokenIsNotCarried(): void
    {
        file_put_contents($this->root . '/request/update-request', "beta\n/etc/shadow\n");

        $this->updater()->run();

        self::assertSame("installed\n" . self::RELEASE . "\n", $this->outcome());
    }

    /**
     * A request that is not a short plain file is no request the app writes, so nothing is installed,
     * and a folder in its place leaves nothing behind that stops the next request from being taken.
     */
    public function testARequestThatIsNoShortPlainFileInstallsNothingAndTheNextOneIsTaken(): void
    {
        mkdir($this->root . '/request/update-request');
        file_put_contents($this->root . '/request/update-request/inside', 'x');

        self::assertSame(0, $this->updater()->run());

        self::assertSame([], $this->installs());
        self::assertSame("refused\nThe update request is not one Tabularr writes, so nothing was installed.\n", $this->outcome());
        self::assertFileDoesNotExist($this->root . '/request/update-request');

        file_put_contents($this->root . '/request/update-request', "beta\n" . str_repeat('b2', 16) . "\n" . str_repeat('x', 200));
        $this->updater()->run();
        self::assertSame([], $this->installs(), 'A request longer than the app writes is refused too.');

        file_put_contents($this->root . '/request/update-request', "beta\n" . str_repeat('c3', 16) . "\n");
        $this->updater()->run();
        self::assertSame("installed\n" . self::RELEASE . "\n" . str_repeat('c3', 16) . "\n", $this->outcome());
        self::assertSame([], glob($this->root . '/outcomes/request*') ?: [], 'No taken request is left in the outcome folder.');
    }

    /**
     * A request that is a link, or a second name of another file, is refused without reading what
     * it leads to, so a short file only root may read never reaches an outcome the app reads.
     */
    public function testARequestThatLeadsToAnotherFileIsRefusedUnread(): void
    {
        $elsewhere = $this->root . '/elsewhere.txt';
        file_put_contents($elsewhere, "beta\n" . str_repeat('d4', 16) . "\n");
        if (!@symlink($elsewhere, $this->root . '/request/update-request')) {
            self::markTestSkipped('This system does not let the test make a link.');
        }

        self::assertSame(0, $this->updater()->run());
        self::assertSame([], $this->installs());
        self::assertSame("refused\nThe update request is not one Tabularr writes, so nothing was installed.\n", $this->outcome());

        self::assertTrue(link($elsewhere, $this->root . '/request/update-request'));
        $this->updater()->run();
        self::assertSame([], $this->installs(), 'A second name of another file is refused too.');
        self::assertStringNotContainsString(str_repeat('d4', 16), $this->outcome());
        self::assertFileExists($elsewhere, 'What the request led to is left alone.');
    }

    /** A request that is a named pipe is refused without being opened, so the updater never waits on it. */
    public function testARequestThatIsANamedPipeIsRefusedWithoutWaiting(): void
    {
        if (!function_exists('posix_mkfifo')) {
            self::markTestSkipped('Named pipes are made only where PHP has the POSIX functions.');
        }
        self::assertTrue(posix_mkfifo($this->root . '/request/update-request', 0o600));

        self::assertSame(0, $this->updater()->run());

        self::assertSame([], $this->installs());
        self::assertSame("refused\nThe update request is not one Tabularr writes, so nothing was installed.\n", $this->outcome());
    }

    /**
     * The app reads its tasks again once the updater says it checked the release, because one may
     * have started during the download, and a stop it writes with the request's token in the time
     * the updater waits keeps the package manager from running. A stop with another token is no stop.
     */
    public function testTheAppsStopAfterCheckedInstallsNothing(): void
    {
        $token = str_repeat('e5', 16);
        file_put_contents($this->root . '/request/update-request', "beta\n" . str_repeat('f6', 16) . "\n");
        $this->updater(function (): void {
            file_put_contents($this->root . '/request/update-stop', str_repeat('00', 16) . "\n");
        })->run();
        self::assertCount(1, $this->installs(), 'A stop with another token stops nothing.');

        $this->stamp(self::INSTALLED);
        $this->ran = [];
        file_put_contents($this->root . '/request/update-request', "beta\n" . $token . "\n");
        self::assertSame(0, $this->updater(function () use ($token): void {
            file_put_contents($this->root . '/request/update-stop', $token . "\n");
        })->run());

        self::assertSame([], $this->installs());
        self::assertSame("refused\nTabularr stopped the update before it was installed, because a task started while the update was downloaded.\n" . $token . "\n", $this->outcome());
        self::assertFileDoesNotExist($this->root . '/request/update-stop');
    }

    /** An error nothing above foresaw still ends in an outcome, so the app is not left waiting for one that never comes. */
    public function testAnUnforeseenErrorStillSaysWhy(): void
    {
        file_put_contents($this->root . '/request/update-request', "beta\n" . str_repeat('d4', 16) . "\n");

        $updater = new TabularrRootUpdater(
            $this->paths(),
            // An error of PHP's own, which no code of the updater raises on purpose.
            static fn(): string => (string) intdiv(1, 0),
            fn(array $command): array => [0, ''],
            static function (): void {},
        );

        self::assertSame(1, $updater->run());
        self::assertStringStartsWith("failed\nThe updater stopped on an error it did not expect: Division by zero", $this->outcome());
        self::assertStringEndsWith(str_repeat('d4', 16) . "\n", $this->outcome());
    }

    /** The feed is a small document, so a host that answers it slowly is given up on in minutes, as the app gives up on it. */
    public function testTheFeedIsGivenUpOnSoonerThanThePackage(): void
    {
        $this->updater()->run();

        self::assertLessThanOrEqual(120, $this->timeouts[TabularrRootUpdater::FEED] ?? PHP_INT_MAX);
        self::assertGreaterThan(0, $this->timeouts[TabularrRootUpdater::FEED] ?? 0);
        // The package has no time limit as a whole, and a minute standing still ends its download.
        self::assertSame(0, $this->timeouts['https://example.test/Tabularr.0.3.0.200-beta.amd64.deb'] ?? -1);
    }

    /** While the package downloads, the updater says `started` again, so the app knows it is still at work. */
    public function testItSaysItIsStillAtWorkWhileThePackageDownloads(): void
    {
        $this->aliveCalls = 2;
        $this->updater()->run();

        self::assertSame(2, $this->startedAgain);
    }

    /** A download that stood still for a minute says so in the words the app's own download uses. */
    public function testAPackageDownloadThatStoodStillSaysSo(): void
    {
        $this->served['https://example.test/Tabularr.0.3.0.200-beta.amd64.deb'] = TabularrRootUpdater::STOOD_STILL;

        self::assertSame(1, $this->updater()->run());
        self::assertSame(
            "failed\nThe download of Tabularr 0.3.0.200-beta stood still for a minute, so it was stopped and nothing was installed."
            . " Check the connection of this computer to the internet, and then choose Install Update again.\n",
            $this->outcomeWithoutToken(),
        );
    }

    /** A package manager that fails is a failure with its last words, and the service is started again. */
    public function testAFailedInstallSaysWhyAndStartsTheServiceAgain(): void
    {
        $this->installExit = 100;

        self::assertSame(1, $this->updater()->run());

        self::assertSame("failed\nThe package manager did not install 0.3.0.200-beta. It said: Reading package lists... E: Sub-process /usr/bin/dpkg returned an error code (1)\n", $this->outcome());
        self::assertContains(['systemctl', 'start', 'tabularr.service'], $this->ran);
    }

    /** The outcome is named by the version that was installed when the update started, as Setup's is on Windows. */
    public function testTheOutcomeIsNamedByTheVersionItStartedFrom(): void
    {
        $this->updater()->run();

        self::assertSame(['outcome-0.2.0.100-beta.txt'], array_map(basename(...), glob($this->root . '/outcomes/outcome-*') ?: []));
    }

    /** @return iterable<string, array{string, string}> */
    public static function versionPairs(): iterable
    {
        yield 'a build' => ['0.2.0.25459-beta', '0.2.0.23410-beta'];
        yield 'a minor' => ['0.3.0-beta', '0.2.9.99999-beta'];
        yield 'the same' => ['1.0.0', '1.0.0'];
        yield 'a leading v' => ['v1.2.3', '1.2.4'];
        yield 'a channel only' => ['1.0.0-beta', '1.0.0'];
    }

    /** The updater orders versions as the app does, so the two never disagree about what is newer. */
    #[DataProvider('versionPairs')]
    public function testItOrdersVersionsAsTheAppDoes(string $a, string $b): void
    {
        self::assertSame(AppVersion::compare($a, $b), TabularrRootUpdater::compare($a, $b));
        self::assertSame(AppVersion::compare($b, $a), TabularrRootUpdater::compare($b, $a));
    }

    /** @return array<string, mixed> */
    public function list(string $version): array
    {
        return ['schema' => 1, 'channels' => ['beta' => $this->entry($version)]];
    }

    /** @return array<string, mixed> One channel's release, whose files all hold 'the new package'. */
    private function entry(string $version): array
    {
        $file = static fn(string $name, string $content): array => ['url' => 'https://example.test/' . $name, 'sha256' => hash('sha256', $content), 'size' => strlen($content)];

        return ['version' => $version, 'files' => [
            'deb'  => $file("Tabularr.{$version}.amd64.deb", 'the new package'),
            'rpm'  => $file("Tabularr.{$version}.x86_64.rpm", 'the new package'),
            'arch' => $file("Tabularr.{$version}.x86_64.pkg.tar.zst", 'the new package'),
        ]];
    }

    /** The last argument of the last install command, which names what it installs. */
    private function lastArgument(): string
    {
        $installs = $this->installs();
        $last = end($installs);

        return $last === false ? '' : (string) end($last);
    }

    public function feed(string $version): string
    {
        return ThrowawaySigningKey::feed($this->list($version), $this->issued, [$this->key]);
    }

    private function stamp(string $version): void
    {
        [$numbers, $channel] = array_pad(explode('-', $version, 2), 2, '');
        $parts = explode('.', $numbers);
        file_put_contents($this->root . '/program/src/Core/AppVersion.php', sprintf(
            "<?php\nfinal class AppVersion\n{\n    public const string VERSION = '%s';\n    public const string BUILD = '%s';\n    public const string CHANNEL = '%s';\n}\n",
            implode('.', array_slice($parts, 0, 3)),
            $parts[3] ?? '',
            $channel,
        ));
    }

    /** @return array<string, string> */
    private function paths(): array
    {
        return [
            'program'  => $this->root . '/program',
            'request'  => $this->root . '/request/update-request',
            'stop'     => $this->root . '/request/update-stop',
            'outcomes' => $this->root . '/outcomes',
            'state'    => $this->root . '/state',
            'cache'    => $this->root . '/cache',
            'bin'      => $this->root . '/bin',
            'data'     => $this->root . '/data',
        ];
    }

    /** @param (Closure(int): void)|null $sleep */
    private function updater(?Closure $sleep = null): TabularrRootUpdater
    {
        return new TabularrRootUpdater(
            $this->paths(),
            function (string $url, string $target, int $maxBytes, int $timeoutSeconds = 0, ?Closure $alive = null): ?string {
                $this->ran[] = ['fetch', $url];
                $this->timeouts[$url] = $timeoutSeconds;
                if (!isset($this->served[$url])) {
                    return 'HTTP 404';
                }
                if ($this->served[$url] === TabularrRootUpdater::STOOD_STILL) {
                    return TabularrRootUpdater::STOOD_STILL;
                }
                for ($call = 0; $call < $this->aliveCalls && $alive !== null; $call++) {
                    @unlink($this->outcomeFile());
                    $alive();
                    $this->startedAgain += str_starts_with((string) @file_get_contents($this->outcomeFile()), "started\n") ? 1 : 0;
                }
                file_put_contents($target, $this->served[$url]);

                return null;
            },
            function (array $command): array {
                $command = array_values(array_map(static fn(mixed $part): string => is_string($part) ? $part : '', $command));
                $this->ran[] = $command;

                return match (true) {
                    $command[0] === 'dpkg-query' => [$this->packageKind === 'deb' ? 0 : 1, $this->packageKind === 'deb' ? 'install ok installed' : ''],
                    $command[0] === 'rpm'        => [$this->packageKind === 'rpm' ? 0 : 1, ''],
                    $command[0] === 'pacman' && $command[1] === '-Q' => [$this->packageKind === 'arch' ? 0 : 1, ''],
                    $command[0] === 'apt-cache'  => [0, implode("\n", $this->policy)],
                    $command[1] === '-q'         => [$this->policy === [] ? 1 : 0, implode("\n", $this->policy)],
                    $command[0] === 'systemctl'  => [$command[1] === 'is-active' ? 3 : 0, ''],
                    in_array('install', $command, true) || $command[1] === '-U' => $this->install(),
                    default                      => [0, ''],
                };
            },
            $sleep ?? static function (): void {},
        );
    }

    /** @return array{int, string} */
    private function install(): array
    {
        if ($this->installExit !== 0) {
            return [$this->installExit, "Reading package lists...\nE: Sub-process /usr/bin/dpkg returned an error code (1)"];
        }
        $last = end($this->ran);
        $named = $last === false ? '' : (string) end($last);
        $this->stamp(str_contains($named, '0.4.0.300') ? '0.4.0.300' : self::RELEASE);

        return [0, ''];
    }

    /** @return array<int, list<string>> */
    private function installs(): array
    {
        return array_filter($this->ran, static fn(array $command): bool => $command[0] !== 'fetch'
            && (($command[1] ?? '') === '-U' || (in_array('install', $command, true) && $command[0] !== 'rpm')));
    }

    /** @return list<string> */
    private function installCommand(): array
    {
        $installs = $this->installs();
        self::assertCount(1, $installs);

        return array_values($installs)[0];
    }

    /** @return list<string> */
    private function fetched(): array
    {
        return array_column(array_filter($this->ran, static fn(array $command): bool => $command[0] === 'fetch'), 1);
    }

    private function outcome(): string
    {
        return (string) @file_get_contents($this->outcomeFile());
    }

    private function outcomeFile(): string
    {
        return $this->root . '/outcomes/outcome-' . self::INSTALLED . '.txt';
    }

    /** The outcome's state and detail, without the request's token. */
    private function outcomeWithoutToken(): string
    {
        $lines = explode("\n", $this->outcome());

        return $lines[0] . "\n" . ($lines[1] ?? '') . "\n";
    }
}
