<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Runs `deploy/docker/entrypoint.sh` under bash for what every start does before it serves.
 *
 * A start restores config.json to mode 600 and names the runtime for the app. `stat`, `chmod`,
 * `getent` and `timeout` are fakes, and the three `/proc` tables and Podman's marker are files, so
 * a host whose filesystem has no modes and no container proves the same thing as a Linux one.
 */
final class ContainerEntrypointStartTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string FAKE_FRANKENPHP = <<<'SH'
        #!/bin/sh
        case "$2" in
            */provision.php)
                echo "provision says this"
                [ -z "${FAKE_PROVISION_REPORT:-}" ] || echo "$FAKE_PROVISION_REPORT"
                [ -z "${FAKE_CLAIM_CODE:-}" ] || echo "$FAKE_CLAIM_CODE" > "$TABULARR_DATA_DIR/claim-code.txt"
                [ -z "${FAKE_PROVISION_WARNING:-}" ] || echo "$FAKE_PROVISION_WARNING" >&2
                exit "${FAKE_PROVISION_EXIT:-0}"
                ;;
            */render-caddyfile.php) echo "render says this" ;;
            */holds-data.php) exit "${FAKE_HOLDS_DATA_EXIT:-0}" ;;
            */healthcheck.php)
                [ "${3:-}" != --port ] || { echo "${FAKE_PORT:-7676}"; exit 0; }
                [ -z "${FAKE_HEALTH:-}" ] || { echo "$FAKE_HEALTH" >&2; exit 1; }
                ;;
        esac
        exit 0

        SH;

    /** Records what the app would inherit. */
    private const string FAKE_SUPERVISOR = <<<'SH'
        #!/bin/sh
        umask > "$TABULARR_DATA_DIR/umask-seen"
        echo "${APP_CONTAINER_RUNTIME:-none}" > "$TABULARR_DATA_DIR/runtime-seen"
        echo "${APP_CONTAINER_DATA:-none} ${APP_LIFECYCLE_PROVISIONED:-none}" > "$TABULARR_DATA_DIR/data-seen"
        echo "${APP_CONTAINER_ID:-none}" > "$TABULARR_DATA_DIR/started-seen"
        echo "${APP_CONTAINER_VOLUME:-none}" > "$TABULARR_DATA_DIR/volume-seen"
        exit 0

        SH;

    private const string FAKE_STAT = <<<'SH'
        #!/bin/sh
        printf '%s\n' "$FAKE_MODE"

        SH;

    private const string FAKE_CHMOD = <<<'SH'
        #!/bin/sh
        [ -z "${FAKE_CHMOD_FAILS:-}" ] || exit 1
        echo "$1" >> "$TABULARR_DATA_DIR/chmods"

        SH;

    private const string FAKE_GETENT = <<<'SH'
        #!/bin/sh
        case " ${FAKE_DNS_NAMES:-} " in
            *" $2 "*) echo "192.168.65.1 $2"; exit 0 ;;
        esac
        exit 2

        SH;

    /** Drops the cap and runs the lookup. */
    private const string FAKE_TIMEOUT = <<<'SH'
        #!/bin/sh
        shift
        exec "$@"

        SH;

    private string $bash;
    private string $root;
    private string $dataDir;
    private string $entrypoint;
    private string $mounts;
    private string $mountInfo;
    private string $fibTrie;
    private string $podmanMarker;
    private string $resolvConf;

    protected function setUp(): void
    {
        $bash = ContainerEntrypointRefusalTest::bash();
        if ($bash === null) {
            self::markTestSkipped('No bash on this host to run deploy/docker/entrypoint.sh with.');
        }
        $this->bash = $bash;

        $this->root = $this->createTemporaryDirectory('container-entrypoint-start');
        $this->dataDir = $this->root . '/data';
        mkdir($this->dataDir, 0o777, true);
        mkdir($this->root . '/app/deploy', 0o777, true);
        mkdir($this->root . '/bin');

        $this->writeExecutable($this->root . '/frankenphp', self::FAKE_FRANKENPHP);
        $this->writeExecutable($this->root . '/app/deploy/run-app.sh', self::FAKE_SUPERVISOR);
        $this->writeExecutable($this->root . '/bin/stat', self::FAKE_STAT);
        $this->writeExecutable($this->root . '/bin/chmod', self::FAKE_CHMOD);
        $this->writeExecutable($this->root . '/bin/getent', self::FAKE_GETENT);
        $this->writeExecutable($this->root . '/bin/timeout', self::FAKE_TIMEOUT);

        $this->mounts = $this->root . '/mounts';
        $this->mountInfo = $this->root . '/mountinfo';
        file_put_contents($this->mounts, "overlay / overlay rw 0 0\n");
        file_put_contents($this->mountInfo, "475 363 0:85 / / rw - overlay overlay rw,upperdir=/var/lib/containerd/x\n");
        $this->fibTrie = $this->root . '/fib_trie';
        $this->podmanMarker = $this->root . '/containerenv';
        $this->resolvConf = $this->root . '/resolv.conf';
        file_put_contents($this->fibTrie, self::fibTrie('172.18.0.2'));

        $source = file_get_contents(dirname(__DIR__, 3) . '/deploy/docker/entrypoint.sh');
        self::assertIsString($source);
        $this->entrypoint = $this->root . '/entrypoint.sh';
        file_put_contents($this->entrypoint, $this->pointAtFakes($source));
    }

    public function testAStartRestoresALooseConfigFile(): void
    {
        $this->writeConfig();

        [$exit, $output] = $this->start(['FAKE_MODE' => '755']);

        self::assertSame(0, $exit, $output);
        self::assertSame(['600'], $this->chmods());
        self::assertStringContainsString('to other accounts (mode 600, was 755)', $output);
        self::assertFileExists($this->dataDir . '/runtime-seen', 'The supervisor must still start.');
    }

    public function testAConfigFileAlreadyAt600IsLeftAlone(): void
    {
        $this->writeConfig();

        [$exit, $output] = $this->start(['FAKE_MODE' => '600']);

        self::assertSame(0, $exit, $output);
        self::assertSame([], $this->chmods());
        self::assertStringNotContainsString('mode 600', $output);
    }

    public function testNoConfigFileIsNotAnError(): void
    {
        [$exit, $output] = $this->start(['FAKE_MODE' => '755']);

        self::assertSame(0, $exit, $output);
        self::assertSame([], $this->chmods());
    }

    public function testARefusedProvisionStillRestoresTheMode(): void
    {
        $this->writeConfig();

        [$exit, $output] = $this->start(['FAKE_MODE' => '755', 'FAKE_PROVISION_EXIT' => '78']);

        self::assertSame(78, $exit, $output);
        self::assertSame(['600'], $this->chmods());
    }

    public function testAChmodThatFailsWarnsAndStillStarts(): void
    {
        $this->writeConfig();

        [$exit, $output] = $this->start(['FAKE_MODE' => '755', 'FAKE_CHMOD_FAILS' => '1']);

        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('may not change that (mode ', $output);
        self::assertFileExists($this->dataDir . '/runtime-seen', 'A file it can still read must not stop the app.');
    }

    public function testAMountedConfigFileIsNeverChangedAndALooseOneIsNamed(): void
    {
        $this->writeConfig();
        file_put_contents($this->mounts, sprintf("/dev/sda1 %s/config.json ext4 rw 0 0\n", ContainerEntrypointRefusalTest::posixPath($this->dataDir)), FILE_APPEND);

        [$exit, $output] = $this->start(['FAKE_MODE' => '644']);

        self::assertSame(0, $exit, $output);
        self::assertSame([], $this->chmods());
        self::assertStringContainsString('(mode 644). You mounted that file', $output);
        self::assertStringContainsString('chmod 600', $output);
    }

    public function testAMountedConfigFileAlreadyPrivateSaysNothing(): void
    {
        $this->writeConfig();
        file_put_contents($this->mounts, sprintf("/dev/sda1 %s/config.json ext4 rw 0 0\n", ContainerEntrypointRefusalTest::posixPath($this->dataDir)), FILE_APPEND);

        [$exit, $output] = $this->start(['FAKE_MODE' => '600']);

        self::assertSame(0, $exit, $output);
        self::assertStringNotContainsString('You mounted that file', $output);
    }

    public function testASymlinkedConfigFileIsNeverFollowed(): void
    {
        $target = $this->root . '/elsewhere.json';
        file_put_contents($target, '{}');
        if (!@symlink($target, $this->dataDir . '/config.json')) {
            self::markTestSkipped('This host cannot create a symlink.');
        }

        [$exit, $output] = $this->start(['FAKE_MODE' => '755']);

        self::assertSame(0, $exit, $output);
        self::assertSame([], $this->chmods());
    }

    /** @return iterable<string, array{0: array<string, string>, 1: string|null, 2: string, 3?: bool, 4?: string}> */
    public static function runtimes(): iterable
    {
        yield 'nothing marks the runtime, as on Docker Engine' => [[], null, 'none'];
        yield 'the name Podman and a Compose file can both add' => [['FAKE_DNS_NAMES' => 'host.docker.internal'], null, 'none'];
        yield 'one of the two names' => [['FAKE_DNS_NAMES' => 'gateway.docker.internal'], null, 'none'];
        yield 'the other of the two names' => [['FAKE_DNS_NAMES' => 'vm.docker.internal'], null, 'none'];
        yield 'a value in a Compose file with nothing behind it' => [['APP_CONTAINER_RUNTIME' => 'docker-desktop'], null, 'none'];
        yield "Docker Desktop's image store" => [[], 'upperdir=/var/lib/desktop-containerd/daemon/x', 'docker-desktop'];
        yield 'an older Docker Desktop image store' => [['FAKE_DNS_NAMES' => 'vm.docker.internal gateway.docker.internal'], null, 'docker-desktop'];
        yield 'Podman on pasta, which keeps each address' => [['FAKE_DNS_NAMES' => 'host.docker.internal'], null, 'podman', true, '192.168.1.67'];
        yield "Podman on slirp4netns, which relays from 10.0.2.100" => [[], null, 'podman-slirp4netns', true, '10.0.2.100'];
        yield 'a slirp4netns address without Podman' => [[], null, 'none', false, '10.0.2.100'];
        yield 'Podman holding an address that only starts like the relay' => [[], null, 'podman', true, '10.0.2.1000'];
    }

    /** @param array<string, string> $env */
    #[DataProvider('runtimes')]
    public function testAStartNamesTheRuntimeForTheApp(array $env, ?string $mountLine, string $expected, bool $podman = false, string $address = '172.18.0.2'): void
    {
        if ($mountLine !== null) {
            file_put_contents($this->mountInfo, "475 363 0:85 / / rw - overlay overlay rw,{$mountLine}\n");
        }
        if ($podman) {
            file_put_contents($this->podmanMarker, "engine=\"podman-4.9.3\"\n");
        }
        file_put_contents($this->fibTrie, self::fibTrie($address));

        [$exit, $output] = $this->start($env + ['FAKE_MODE' => '600']);

        self::assertSame(0, $exit, $output);
        self::assertSame($expected . "\n", file_get_contents($this->dataDir . '/runtime-seen'));
        self::assertSame($expected === 'docker-desktop', str_contains($output, 'Docker Desktop gives every visitor the same address'));
        self::assertSame($expected === 'podman-slirp4netns', str_contains($output, "Podman's slirp4netns network gives every visitor the address 10.0.2.100"));
    }

    private const string ANONYMOUS = '0f1e2d3c4b5a69788796a5b4c3d2e1f00f1e2d3c4b5a69788796a5b4c3d2e1f0';

    /** The ID Docker gave the Run-button container on the lab guest, which it also gives as the host name. */
    private const string CONTAINER_ID = '6349f15d0ae8';

    /**
     * The mount table of a container, one line per extra mount, with `{data}` for the data root.
     *
     * @return iterable<string, array{0: list<string>, 1: string, 2: list<string>, 3?: list<string>}>
     */
    public static function dataMounts(): iterable
    {
        $anonymous = '500 475 8:1 /var/lib/docker/volumes/' . self::ANONYMOUS . '/_data {data} rw,relatime master:1 - ext4 /dev/sda1 rw';
        $media = '501 475 8:1 /srv/media /media rw,relatime master:1 - ext4 /dev/sda1 rw';

        yield 'a folder' => [
            ['500 475 8:1 /home/lab/t/data {data} rw,relatime master:1 - ext4 /dev/sda1 rw', $media],
            'kept',
            ['are in {data}, the folder you mounted there.'],
        ];
        yield 'a folder with no optional fields' => [
            ['500 475 8:1 /home/lab/t/data {data} rw,relatime - ext4 /dev/sda1 rw'],
            'kept',
            ['are in {data}, the folder you mounted there.'],
        ];
        yield 'a named volume' => [
            ['500 475 8:1 /var/lib/docker/volumes/t_tabularr-data/_data {data} rw,relatime master:1 - ext4 /dev/sda1 rw'],
            'kept',
            ['are in {data}, the volume t_tabularr-data.'],
        ];
        yield 'a named volume of rootless Podman' => [
            ['500 475 8:1 /home/lab/.local/share/containers/storage/volumes/tabularr-data/_data {data} rw,nosuid,nodev,relatime - ext4 /dev/sda1 rw'],
            'kept',
            ['are in {data}, the volume tabularr-data.'],
        ];
        yield 'a folder that only looks like a volume' => [
            ['500 475 8:1 /srv/app/_data {data} rw,relatime - ext4 /dev/sda1 rw'],
            'kept',
            ['are in {data}, the folder you mounted there.'],
        ];
        yield "the image's own volume" => [
            [$anonymous, $media],
            'anonymous',
            ['WARNING: {data} is on a volume without a name, which Docker made because this container was started with no volume for {data}.', 'A new container does not get this volume back', 'This container mounts /media.', '- ./data:{data}'],
            ['no folder or volume is mounted'],
        ];
        yield 'the folder mounted at another path' => [
            [$anonymous, '502 475 8:1 /home/lab/t/data /dat rw,relatime master:1 - ext4 /dev/sda1 rw', $media],
            'anonymous',
            ['WARNING: {data} is on a volume without a name', 'This container mounts /dat, /media.'],
        ];
        yield 'a folder mounted below the data root' => [
            [$anonymous, '502 500 8:1 /home/lab/t/db {data}/databases rw,relatime master:1 - ext4 /dev/sda1 rw'],
            'anonymous',
            ['WARNING: {data} is on a volume without a name', 'This container mounts {data}/databases.'],
        ];
        yield 'a folder mounted above the data root' => [
            ['500 475 8:1 /home/lab/t/app {parent} rw,relatime master:1 - ext4 /dev/sda1 rw'],
            'kept',
            ['are in {data}, inside the folder you mounted at {parent}.'],
        ];
        yield 'a folder on top of the volume' => [
            [$anonymous, '502 475 8:1 /home/lab/t/data {data} rw,relatime master:1 - ext4 /dev/sda1 rw'],
            'kept',
            ['are in {data}, the folder you mounted there.'],
        ];
        yield 'a folder whose path starts like the data root' => [
            ['502 475 8:1 /home/lab/t/data {data}2 rw,relatime master:1 - ext4 /dev/sda1 rw'],
            'unmounted',
            ['WARNING: no folder or volume is mounted at {data}', 'This container mounts {data}2.'],
        ];
        yield 'nothing at all' => [
            [],
            'unmounted',
            ['WARNING: no folder or volume is mounted at {data}'],
            ['This container mounts'],
        ];
        yield 'memory' => [
            ['500 475 0:60 / {data} rw,relatime - tmpfs tmpfs rw,size=65536k'],
            'memory',
            ['WARNING: {data} is kept in memory (tmpfs)', 'lost when this container stops'],
        ];
        yield "the runtime's own mounts" => [
            [
                $anonymous,
                '503 475 0:61 / /dev/shm rw - tmpfs shm rw',
                '504 475 8:1 /var/lib/docker/containers/x/hosts /etc/hosts rw - ext4 /dev/sda1 rw',
                '505 475 0:62 / /run/.containerenv rw - tmpfs tmpfs rw',
            ],
            'anonymous',
            ['WARNING: {data} is on a volume without a name'],
            ['This container mounts'],
        ];
        // The kernel's escape is three digits, and a digit that follows belongs to the name.
        yield 'a path with a space before a digit' => [
            [$anonymous, '502 475 8:1 /home/lab/Movies\\0401080p /media/Movies\\0401080p rw - ext4 /dev/sda1 rw'],
            'anonymous',
            ['This container mounts /media/Movies 1080p.'],
        ];
        yield 'a path with a space' => [
            [$anonymous, '502 475 8:1 /home/lab/my\040data /my\040data rw - ext4 /dev/sda1 rw'],
            'anonymous',
            ['This container mounts /my data.'],
        ];
    }

    /**
     * @param list<string> $mounts
     * @param list<string> $said
     * @param list<string> $unsaid
     */
    #[DataProvider('dataMounts')]
    public function testAStartTellsWhatKeepsTheDataRoot(array $mounts, string $expected, array $said, array $unsaid = []): void
    {
        $this->writeMounts($mounts);

        [$exit, $output] = $this->start(['FAKE_MODE' => '600', 'FAKE_CLAIM_CODE' => 'ABCD-EFGH-JKLM-NPQR']);

        self::assertSame(0, $exit, $output);
        self::assertSame($expected . " 1\n", file_get_contents($this->dataDir . '/data-seen'));
        foreach ($said as $text) {
            self::assertStringContainsString($this->placed($text), $output);
        }
        foreach ($unsaid as $text) {
            self::assertStringNotContainsString($text, $output);
        }
        self::assertSame($expected === 'kept', !str_contains($output, 'WARNING'), $output);
    }

    public function testAMountTableThatCannotBeReadSaysNothing(): void
    {
        unlink($this->mountInfo);

        [$exit, $output] = $this->start(['FAKE_MODE' => '600']);

        self::assertSame(0, $exit, $output);
        self::assertSame("unknown 1\n", file_get_contents($this->dataDir . '/data-seen'));
        self::assertStringNotContainsString('WARNING', $output);
    }

    /** A tmpfs is replaced, because a second mount at its path is a Compose error. */
    public function testAMemoryMountIsReplacedRatherThanAddedTo(): void
    {
        $this->writeMounts(['500 475 0:60 / {data} rw,relatime - tmpfs tmpfs rw,size=65536k']);

        [, $fresh] = $this->start(['FAKE_MODE' => '600', 'FAKE_CLAIM_CODE' => 'ABCD-EFGH-JKLM-NPQR']);
        self::assertStringContainsString($this->placed('replace what mounts {data} with this line under volumes in compose.yaml:'), $fresh);
        self::assertStringNotContainsString('add this line', $fresh);

        unlink($this->dataDir . '/claim-code.txt');
        $this->writeConfig();
        [, $held] = $this->start(['FAKE_MODE' => '600']);
        self::assertStringContainsString('Make a backup under Settings → Backups', $held);
        self::assertStringContainsString($this->placed('replace what mounts {data} with this line under volumes in compose.yaml:'), $held);
        self::assertStringNotContainsString('add this line', $held);
    }

    /** A server that never answers leaves the code and the place, and says nothing of an address. */
    public function testAServerThatNeverAnswersStillLeavesTheCode(): void
    {
        $this->writeMounts(['500 475 8:1 /home/lab/t/data {data} rw,relatime master:1 - ext4 /dev/sda1 rw']);
        $this->writeExecutable($this->root . '/bin/sleep', "#!/bin/sh\nexit 0\n");

        [$exit, $output] = $this->start([
            'FAKE_MODE'       => '600',
            'FAKE_CLAIM_CODE' => 'ABCD-EFGH-JKLM-NPQR',
            'FAKE_HEALTH'     => 'healthcheck: Tabularr answered with HTTP 502 at http://127.0.0.1:7676/api/health',
        ]);

        self::assertSame(0, $exit, $output);
        self::assertStringNotContainsString('Tabularr is running', $output);
        $lines = explode("
", trim($output));
        self::assertSame($this->placed('[entrypoint] Its settings, databases, and logs are in {data}, the folder you mounted there.'), end($lines));
        self::assertSame(1, substr_count($output, 'claim code ABCD-EFGH-JKLM-NPQR'));
    }

    public function testAPhpWarningOfProvisioningStaysInTheLog(): void
    {
        [$exit, $output] = $this->start(['FAKE_MODE' => '600', 'FAKE_PROVISION_REPORT' => 'Warning: something PHP said in /app/bin/provision.php on line 3']);

        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('Warning: something PHP said', $output);
        self::assertStringNotContainsString('provision says this', $output);
    }

    /** @return iterable<string, array{string}> */
    public static function readOnlyMounts(): iterable
    {
        yield 'the mount' => ['500 475 8:1 /home/lab/t/data {data} ro,relatime master:1 - ext4 /dev/sda1 rw'];
        yield 'its filesystem' => ['500 475 8:1 /home/lab/t/data {data} rw,relatime master:1 - ext4 /dev/sda1 ro,errors=remount-ro'];
    }

    #[DataProvider('readOnlyMounts')]
    public function testAReadOnlyDataRootIsRefusedByName(string $mount): void
    {
        $this->writeMounts([$mount]);

        [$exit, $output] = $this->start(['FAKE_MODE' => '600']);

        self::assertSame(78, $exit, $output);
        self::assertStringContainsString($this->placed('FATAL: the data folder {data} is mounted read-only.'), $output);
        self::assertStringContainsString('Remove `:ro`', $output);
    }

    /** A container that is read-only itself has no read-only mount at the data root. */
    public function testAReadOnlyContainerIsNotAReadOnlyMount(): void
    {
        file_put_contents($this->mountInfo, "475 363 0:85 / / ro,relatime - overlay overlay rw,upperdir=/x\n");

        [$exit, $output] = $this->start(['FAKE_MODE' => '600']);

        self::assertSame(0, $exit, $output);
        self::assertStringNotContainsString('mounted read-only', $output);
    }

    /**
     * A new install with no claim code, as the claim code is off by default, holds nothing on its
     * first start, so it is given the line to add and is not told to copy anything out. Its next
     * start has the config.json that the first one made, so it holds data.
     */
    public function testANewInstallWithoutAClaimCodeIsGivenTheLineFirst(): void
    {
        $this->writeMounts(['500 475 0:60 / {data} rw,relatime - tmpfs tmpfs rw,size=65536k']);

        [$exit, $fresh] = $this->start(['FAKE_MODE' => '600']);

        self::assertSame(0, $exit, $fresh);
        self::assertStringContainsString($this->placed('replace what mounts {data} with this line under volumes in compose.yaml:'), $fresh);
        self::assertStringNotContainsString('Make a backup under Settings → Backups', $fresh);
        self::assertStringNotContainsStringIgnoringCase('claim', $fresh);

        $this->writeConfig();
        [, $held] = $this->start(['FAKE_MODE' => '600']);
        self::assertStringContainsString('Make a backup under Settings → Backups', $held);
    }

    public function testAnInstallThatHoldsDataIsToldToCopyItOutFirst(): void
    {
        $this->writeConfig();

        [$exit, $output] = $this->start(['FAKE_MODE' => '600']);

        self::assertSame(0, $exit, $output);
        $copy = strpos($output, $this->placed('docker cp tabularr:{data}/. ./data'));
        $line = strpos($output, $this->placed('- ./data:{data}'));
        self::assertIsInt($copy, $output);
        self::assertIsInt($line, $output);
        self::assertLessThan($line, $copy);
        self::assertStringContainsString('docker compose stop', $output);
    }

    /**
     * A container that Docker Desktop's Run button started has no compose.yaml and a name Docker
     * made up, so the log names it by its ID, which Docker gives it as its host name, and copies its
     * volume into one with a name. Its /etc/resolv.conf names the host's server, as on the default
     * bridge, and the app is given the ID so its pages say the same. Deleting the container on Docker
     * Desktop's Containers page deletes its volume without a name too, so no step names that volume.
     */
    public function testARunButtonContainerThatHoldsDataIsMovedByItsId(): void
    {
        $this->startOnDockerDesktop("nameserver 192.168.65.7\n");
        $this->writeConfig();

        [$exit, $output] = $this->start(['FAKE_MODE' => '600', 'HOSTNAME' => self::CONTAINER_ID]);

        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('WARNING:     docker stop ' . self::CONTAINER_ID, $output);
        self::assertStringContainsString($this->placed(
            'WARNING:     docker run --rm --volumes-from ' . self::CONTAINER_ID . ' -v tabularr-data:/copy --entrypoint cp $(docker inspect --format "{{.Config.Image}}" '
            . self::CONTAINER_ID . ') -a {data}/. /copy',
        ), $output);
        self::assertStringContainsString("Open a terminal with the >_ button at the bottom right of Docker Desktop's window", $output);
        self::assertStringContainsString($this->placed("type tabularr-data in the Host path field and {data} in the Container path field"), $output);
        self::assertStringContainsString('where its Container ID is ' . self::CONTAINER_ID . ', and Docker Desktop deletes the volume without a name with it.', $output);
        self::assertStringNotContainsString('Volumes page', $output);
        self::assertStringNotContainsString('docker compose', $output);
        self::assertStringNotContainsString('compose.yaml:', $output);
        self::assertSame(self::CONTAINER_ID, trim((string) file_get_contents($this->dataDir . '/started-seen')));
    }

    /** The same container started from compose.yaml sits on a network of its own and keeps the steps for compose.yaml. */
    public function testAComposeContainerOnDockerDesktopKeepsTheComposeSteps(): void
    {
        $this->startOnDockerDesktop("nameserver 127.0.0.11\noptions ndots:0\n");
        $this->writeConfig();

        [$exit, $output] = $this->start(['FAKE_MODE' => '600', 'HOSTNAME' => self::CONTAINER_ID]);

        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('docker compose stop', $output);
        self::assertStringNotContainsString('docker stop ' . self::CONTAINER_ID, $output);
        self::assertSame('none', trim((string) file_get_contents($this->dataDir . '/started-seen')));
    }

    /** @return iterable<string, array{string, string}> */
    public static function notARunButtonContainer(): iterable
    {
        yield 'a host name of its own' => ["nameserver 192.168.65.7\n", 'tabularr'];
        yield 'a host name one digit short of an id' => ["nameserver 192.168.65.7\n", substr(self::CONTAINER_ID, 1)];
        yield 'no resolv.conf to read' => ['', self::CONTAINER_ID];
    }

    /** Without an ID to name, or without a way to tell, the log keeps the steps for compose.yaml. */
    #[DataProvider('notARunButtonContainer')]
    public function testAContainerItCannotNameKeepsTheComposeSteps(string $resolvConf, string $hostName): void
    {
        $this->startOnDockerDesktop($resolvConf);
        $this->writeConfig();

        [$exit, $output] = $this->start(['FAKE_MODE' => '600', 'HOSTNAME' => $hostName]);

        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('docker compose stop', $output);
        self::assertStringNotContainsString('--volumes-from', $output);
        self::assertSame('none', trim((string) file_get_contents($this->dataDir . '/started-seen')));
    }

    /**
     * A container that was restarted before anyone set it up has a settings file and no library or
     * connection, so it is given the line to add rather than told that it holds data.
     */
    public function testARestartedInstallWithNoLibraryAndNoConnectionIsGivenTheLineFirst(): void
    {
        $this->writeConfig();

        [$exit, $output] = $this->start(['FAKE_MODE' => '600', 'FAKE_HOLDS_DATA_EXIT' => '3']);

        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('Before you set anything up, add this line under volumes in compose.yaml:', $output);
        self::assertStringNotContainsString('This install holds data', $output);
        self::assertStringNotContainsString('docker compose stop', $output);
    }

    /** A settings file that cannot be read counts as data, because the steps that copy it out lose nothing. */
    public function testAnInstallWhoseSettingsCannotBeReadCountsAsHoldingData(): void
    {
        $this->writeConfig();

        [$exit, $output] = $this->start(['FAKE_MODE' => '600', 'FAKE_HOLDS_DATA_EXIT' => '1']);

        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('This install holds data', $output);
    }

    /**
     * A container that a plain `docker run` started on Docker Engine has no compose.yaml, so the log
     * names it by its ID in Docker's own words: pause it, copy its volume into a volume with a name,
     * remove it, start it again with the volume, and then delete the volume without a name.
     */
    public function testADockerRunContainerThatHoldsDataIsMovedByItsId(): void
    {
        $this->startOnDockerEngine("nameserver 192.168.1.1\n");
        $this->writeConfig();

        [$exit, $output] = $this->start(['FAKE_MODE' => '600', 'HOSTNAME' => self::CONTAINER_ID]);

        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('This install holds data, and this container was started with docker run rather than from compose.yaml.', $output);
        self::assertStringContainsString('WARNING:     docker pause ' . self::CONTAINER_ID, $output);
        self::assertStringContainsString($this->placed(
            'WARNING:     docker run --rm --volumes-from ' . self::CONTAINER_ID . ' -v tabularr-data:/copy --entrypoint cp $(docker inspect --format "{{.Config.Image}}" '
            . self::CONTAINER_ID . ') -a {data}/. /copy',
        ), $output);
        self::assertStringContainsString('WARNING:     docker rm -f ' . self::CONTAINER_ID, $output);
        self::assertStringContainsString($this->placed('start Tabularr again with the docker run command you started this container with, with -v tabularr-data:{data} added to it.'), $output);
        self::assertStringContainsString('WARNING:     docker volume rm ' . self::ANONYMOUS, $output);
        self::assertStringNotContainsString('docker compose', $output);
        self::assertStringNotContainsString('docker stop', $output);
        self::assertStringNotContainsString('Docker Desktop', $output);
        self::assertSame(self::CONTAINER_ID, trim((string) file_get_contents($this->dataDir . '/started-seen')));
        self::assertSame(self::ANONYMOUS, trim((string) file_get_contents($this->dataDir . '/volume-seen')));
    }

    /** The same container before anyone set it up is removed with its volume and started again with one that has a name. */
    public function testAFreshDockerRunContainerIsStartedAgainWithAVolume(): void
    {
        $this->startOnDockerEngine("nameserver 192.168.1.1\n");

        [$exit, $output] = $this->start(['FAKE_MODE' => '600', 'HOSTNAME' => self::CONTAINER_ID]);

        self::assertSame(0, $exit, $output);
        self::assertStringContainsString($this->placed(
            'Before you set anything up, remove this container and its volume without a name with this command, and start Tabularr again with the docker run command you started it with, with -v tabularr-data:{data} added to it:',
        ), $output);
        self::assertStringContainsString('WARNING:     docker rm -f -v ' . self::CONTAINER_ID, $output);
        self::assertStringNotContainsString('volumes in compose.yaml', $output);
        self::assertStringNotContainsString('tabularr.container', $output);
    }

    /**
     * Under Podman the same container may come from a tabularr.container without the line
     * Environment=TABULARR_QUADLET=1, which looks the same, so that file's two lines and commands
     * follow the podman run steps. A quadlet's restart replaces the container and its volume.
     */
    public function testAFreshPodmanContainerWithoutTheQuadletsLineIsToldBothWays(): void
    {
        $this->writeMounts(['500 475 0:44 /home/lab/.local/share/containers/storage/volumes/' . self::ANONYMOUS . '/_data {data} rw,relatime - ext4 /dev/sda1 rw']);
        file_put_contents($this->podmanMarker, "engine=\"podman-5.4.2\"\n");

        [$exit, $output] = $this->start(['FAKE_MODE' => '600', 'HOSTNAME' => self::CONTAINER_ID]);

        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('WARNING:     podman rm -f -v ' . self::CONTAINER_ID, $output);
        self::assertStringContainsString('If a tabularr.container file starts this container, add these two lines under [Container] in that file instead, and then run the two commands after them:', $output);
        self::assertStringContainsString($this->placed('WARNING:     Volume=tabularr-data:{data}'), $output);
        self::assertStringContainsString('WARNING:     Environment=TABULARR_QUADLET=1', $output);
        self::assertStringContainsString('WARNING:     systemctl --user daemon-reload', $output);
    }

    /**
     * A container that `podman run` started is named by its ID in Podman's own words. Podman shows a
     * container nothing of the quadlet that started it, so one from a tabularr.container without the
     * line Environment=TABULARR_QUADLET=1 looks the same, and the log gives that file's two lines and
     * commands as well, and says that the file's restart loses the data.
     */
    public function testAPodmanRunContainerThatHoldsDataIsMovedByItsId(): void
    {
        $this->writeMounts(['500 475 0:44 /home/lab/.local/share/containers/storage/volumes/' . self::ANONYMOUS . '/_data {data} rw,relatime - ext4 /dev/sda1 rw']);
        file_put_contents($this->podmanMarker, "engine=\"podman-5.4.2\"\n");
        $this->writeConfig();

        [$exit, $output] = $this->start(['FAKE_MODE' => '600', 'HOSTNAME' => self::CONTAINER_ID]);

        self::assertSame(0, $exit, $output);
        self::assertStringContainsString(
            'This install holds data, and this container was started with podman run, or from a tabularr.container file without the line Environment=TABULARR_QUADLET=1, which tells Tabularr that the file starts it, because Podman shows a container nothing of the file.',
            $output,
        );
        self::assertStringContainsString('WARNING:     podman pause ' . self::CONTAINER_ID, $output);
        self::assertStringContainsString('$(podman inspect --format "{{.Config.Image}}" ' . self::CONTAINER_ID . ')', $output);
        self::assertStringContainsString('WARNING:     podman rm -f ' . self::CONTAINER_ID, $output);
        self::assertStringContainsString('WARNING:     podman volume rm ' . self::ANONYMOUS, $output);
        self::assertStringContainsString('If a tabularr.container file starts this container, it removes the container each time it stops, so a restart or a reboot loses them too.', $output);
        self::assertStringContainsString('If a tabularr.container file starts this container, add these two lines under [Container] in that file instead, after the three commands above, and then run the two commands after them:', $output);
        self::assertStringContainsString($this->placed('WARNING:     Volume=tabularr-data:{data}'), $output);
        self::assertStringContainsString('WARNING:     Environment=TABULARR_QUADLET=1', $output);
        self::assertStringContainsString('WARNING:     systemctl --user restart tabularr', $output);
        self::assertStringNotContainsString('A quadlet removes the container', $output);
    }

    /** A quadlet sets TABULARR_QUADLET, so its container keeps the quadlet's steps. */
    public function testAQuadletOnAVolumeWithoutANameKeepsItsOwnSteps(): void
    {
        $this->writeMounts(['500 475 0:44 /home/lab/.local/share/containers/storage/volumes/' . self::ANONYMOUS . '/_data {data} rw,relatime - ext4 /dev/sda1 rw']);
        file_put_contents($this->podmanMarker, "engine=\"podman-5.4.2\"\n");
        $this->writeConfig();

        [$exit, $output] = $this->start(['FAKE_MODE' => '600', 'HOSTNAME' => self::CONTAINER_ID, 'TABULARR_QUADLET' => '1']);

        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('A quadlet removes the container each time it stops', $output);
        self::assertStringContainsString('podman pause tabularr', $output);
        self::assertStringContainsString('under [Container] in tabularr.container', $output);
        self::assertSame('none', trim((string) file_get_contents($this->dataDir . '/started-seen')));
    }

    /**
     * Podman mounts a quadlet's tmpfs for root, which Tabularr's account may not write, and a tmpfs
     * loses everything at a stop anyway, so the refusal names the volume line rather than chown.
     */
    public function testARootOwnedTmpfsUnderAQuadletIsSentToAVolume(): void
    {
        $this->writeMounts(['500 475 0:60 / {data} rw,relatime - tmpfs tmpfs rw,size=65536k']);
        file_put_contents($this->podmanMarker, "engine=\"podman-5.4.2\"\n");

        [$exit, $output] = $this->start(['FAKE_MODE' => '600', 'FAKE_UNWRITABLE' => '1', 'TABULARR_QUADLET' => '1']);

        self::assertSame(78, $exit, $output);
        self::assertStringContainsString($this->placed('may not write the data folder {data}, which is kept in memory (tmpfs) and belongs to root.'), $output);
        self::assertStringContainsString($this->placed('In tabularr.container, replace the line Tmpfs={data} with this line:'), $output);
        self::assertStringContainsString($this->placed('    Volume=tabularr-data:{data}'), $output);
        self::assertStringContainsString('    systemctl --user restart tabularr', $output);
        self::assertStringNotContainsString('chown', $output);
        self::assertStringNotContainsString('PUID', $output);
    }

    /** The same tmpfs under `podman run` and under Docker names the line of that shape. */
    public function testARootOwnedTmpfsElsewhereIsSentToTheLineOfItsShape(): void
    {
        $this->writeMounts(['500 475 0:60 / {data} rw,relatime - tmpfs tmpfs rw,size=65536k']);
        file_put_contents($this->podmanMarker, "engine=\"podman-5.4.2\"\n");

        [$exit, $podman] = $this->start(['FAKE_MODE' => '600', 'FAKE_UNWRITABLE' => '1']);

        self::assertSame(78, $exit, $podman);
        self::assertStringContainsString($this->placed('replace --tmpfs {data} with'), $podman);
        self::assertStringContainsString($this->placed('-v tabularr-data:{data}'), $podman);
        // A quadlet saved without TABULARR_QUADLET looks the same, so its two lines are named too.
        self::assertStringContainsString($this->placed('If a tabularr.container file starts this container, replace the line Tmpfs={data} in it with the line Volume=tabularr-data:{data}, add the line Environment=TABULARR_QUADLET=1 under [Container], and run:'), $podman);

        unlink($this->podmanMarker);
        [$exit, $docker] = $this->start(['FAKE_MODE' => '600', 'FAKE_UNWRITABLE' => '1']);

        self::assertSame(78, $exit, $docker);
        self::assertStringContainsString($this->placed('In compose.yaml, replace what mounts {data} with this line under volumes:'), $docker);
        self::assertStringContainsString($this->placed('    - ./data:{data}'), $docker);
        self::assertStringNotContainsString('chown', $podman . $docker);
    }

    /**
     * Memory goes with the container, so its data is copied while Tabularr runs into the
     * container's own disk and out from there, because `docker cp` does not read a tmpfs. Nothing
     * asks to download a backup, which Tabularr cannot do.
     */
    public function testAMemoryMountThatHoldsDataIsCopiedWhileItRuns(): void
    {
        $this->writeMounts(['500 475 0:60 / {data} rw,relatime - tmpfs tmpfs rw,size=65536k']);
        $this->writeConfig();

        [$exit, $output] = $this->start(['FAKE_MODE' => '600']);

        self::assertSame(0, $exit, $output);
        $copy = strpos($output, $this->placed('WARNING:     docker exec tabularr cp -a {data}/. /tmp/tabularr-data'));
        $out = strpos($output, 'WARNING:     docker cp tabularr:/tmp/tabularr-data/. ./data');
        $line = strpos($output, $this->placed('WARNING:     - ./data:{data}'));
        $apply = strpos($output, 'WARNING:     docker compose up -d');
        self::assertIsInt($copy, $output);
        self::assertIsInt($out, $output);
        self::assertIsInt($line, $output);
        self::assertIsInt($apply, $output);
        self::assertTrue($copy < $out && $out < $line && $line < $apply, $output);
        self::assertStringContainsString('Make a backup under Settings → Backups first', $output);
        self::assertStringNotContainsString('download', $output);
        self::assertStringNotContainsString('docker compose stop', $output);
    }

    public function testAQuadletThatHoldsDataIsPausedRatherThanStopped(): void
    {
        $this->writeConfig();
        file_put_contents($this->podmanMarker, "engine=\"podman-5.4.2\"\n");

        [$exit, $output] = $this->start(['FAKE_MODE' => '600']);

        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('podman pause tabularr', $output);
        self::assertStringContainsString($this->placed('podman cp tabularr:{data}/. ~/tabularr-data'), $output);
        self::assertStringContainsString($this->placed('Volume=%h/tabularr-data:{data}'), $output);
        self::assertStringContainsString('A quadlet removes the container each time it stops', $output);
        self::assertStringNotContainsString('podman stop', $output);
    }

    public function testAFreshQuadletIsGivenItsOwnLine(): void
    {
        file_put_contents($this->podmanMarker, "engine=\"podman-5.4.2\"\n");

        [$exit, $output] = $this->start(['FAKE_MODE' => '600', 'FAKE_CLAIM_CODE' => 'ABCD-EFGH-JKLM-NPQR']);

        self::assertSame(0, $exit, $output);
        self::assertStringContainsString($this->placed('Volume=tabularr-data:{data}'), $output);
        self::assertStringNotContainsString('podman pause', $output);
        // The command that prints the code again is Podman's own under Podman.
        self::assertStringContainsString($this->placed('This command prints it again: podman exec tabularr cat {data}/claim-code.txt'), $output);
        self::assertStringNotContainsString('docker exec', $output);
    }

    /**
     * The app inherits a umask that keeps other accounts of the host out of what it creates, as the
     * Linux packages' service does, because a container's own umask leaves a new log file 0644.
     */
    public function testTheAppCreatesItsFilesForItsOwnAccountAndGroupAlone(): void
    {
        $this->writeConfig();

        [$exit, $output] = $this->start(['FAKE_MODE' => '600']);

        self::assertSame(0, $exit, $output);
        self::assertSame('0027', trim((string) file_get_contents($this->dataDir . '/umask-seen')));
        self::assertStringContainsString('UMask=0027', (string) file_get_contents(dirname(__DIR__, 3) . '/deploy/linux/tabularr.service'));
    }

    /** The logs an earlier version left readable by everyone are closed at a start, and nothing else is touched. */
    public function testAStartClosesTheLogsAnEarlierVersionLeftOpen(): void
    {
        $this->writeConfig();
        mkdir($this->dataDir . '/logs/tasks', 0777, true);
        file_put_contents($this->dataDir . '/logs/app.log', "a line\n");
        file_put_contents($this->dataDir . '/logs/tasks/scan.log', "a line\n");
        // find reads each mode from the host's own filesystem, so the test replaces it and keeps what it was asked.
        $this->writeExecutable($this->root . '/bin/find', "#!/bin/sh\necho \"\$*\" > \"\$TABULARR_DATA_DIR/find-asked\"\n");

        [$exit, $output] = $this->start(['FAKE_MODE' => '600']);

        self::assertSame(0, $exit, $output);
        self::assertSame(
            ContainerEntrypointRefusalTest::posixPath($this->dataDir) . '/logs ( -type f -o -type d ) -perm /007 -exec chmod o-rwx {} +',
            trim((string) file_get_contents($this->dataDir . '/find-asked')),
        );
    }

    /** The last lines are the address, the claim code once, and the place, in that order. */
    public function testAStartEndsWithWhatAUserNeeds(): void
    {
        $this->writeMounts(['500 475 8:1 /home/lab/t/data {data} rw,relatime master:1 - ext4 /dev/sda1 rw']);

        [$exit, $output] = $this->start(['FAKE_MODE' => '600', 'FAKE_CLAIM_CODE' => 'ABCD-EFGH-JKLM-NPQR']);

        self::assertSame(0, $exit, $output);
        $lines = explode("\n", trim($output));
        self::assertSame([
            self::RUNNING,
            '[entrypoint] A container cannot see which ports were published for it, so if that address does not answer, look in the PORTS column of `docker ps`, which is empty for a container started without a published port.',
            'Tabularr asks for claim code ABCD-EFGH-JKLM-NPQR when it is first opened.',
            $this->placed('This command prints it again: docker exec tabularr cat {data}/claim-code.txt'),
            $this->placed('[entrypoint] Its settings, databases, and logs are in {data}, the folder you mounted there.'),
        ], array_slice($lines, -5), $output);
        self::assertSame(1, substr_count($output, 'claim code'), $output);
        self::assertStringNotContainsString('provision says this', $output);
        self::assertStringNotContainsString('render says this', $output);
        self::assertStringContainsString($this->placed('Created the settings file, {data}/config.json.'), $output);
    }

    private const string RUNNING = '[entrypoint] Tabularr is running, and it listens on port 7676 inside this container. A browser reaches it only at a port of this computer that was published for the container, such as http://localhost:7676 for a container started with `-p 7676:7676` or with the ports line of compose.yaml.';

    private const string DESKTOP_ROOT = "475 363 0:85 / / rw - overlay overlay rw,upperdir=/var/lib/desktop-containerd/daemon/x\n";

    /**
     * A container cannot see its published ports, so the address is given as an example of one,
     * with the port Tabularr listens on inside, and the place that lists the published ones.
     *
     * Under Podman the example names the quadlet's line, because a quadlet has no compose.yaml.
     *
     * @return iterable<string, array{0: bool, 1: bool, 2: string, 3: string}>
     */
    public static function addressLines(): iterable
    {
        yield 'Docker Engine' => [false, false, 'look in the PORTS column of `docker ps`, which is empty for a container started without a published port.', self::RUNNING];
        yield 'Podman' => [
            false,
            true,
            'look in the PORTS column of `podman ps`, which is empty for a container started without a published port.',
            '[entrypoint] Tabularr is running, and it listens on port 7676 inside this container. A browser reaches it only at a port of this computer that was published for the container, such as http://localhost:7676 for a container started with `-p 7676:7676` or with the line `PublishPort=7676:7676` in tabularr.container.',
        ];
        yield 'Docker Desktop' => [
            true,
            false,
            "look in the Port(s) column of Docker Desktop's Containers page, which is empty for a container started without a published port."
                . ' The Run button on the Images page publishes a port only when a host port is typed under Optional settings.',
            self::RUNNING,
        ];
    }

    #[DataProvider('addressLines')]
    public function testTheAddressSaysWhereThePublishedPortsAreListed(bool $dockerDesktop, bool $podman, string $said, string $running): void
    {
        if ($dockerDesktop) {
            file_put_contents($this->mountInfo, self::DESKTOP_ROOT);
        }
        if ($podman) {
            file_put_contents($this->podmanMarker, "engine=\"podman-5.4.2\"\n");
        }

        [$exit, $output] = $this->start(['FAKE_MODE' => '600']);

        self::assertSame(0, $exit, $output);
        self::assertStringContainsString($running . "\n", $output);
        self::assertStringContainsString('[entrypoint] A container cannot see which ports were published for it, so if that address does not answer, ' . $said . "\n", $output);
        self::assertStringNotContainsString('the port you published', $output);
    }

    /** A port set in config.json is the one Tabularr listens on inside, so the example publishes it. */
    public function testTheAddressNamesThePortSetInTheSettings(): void
    {
        [$exit, $output] = $this->start(['FAKE_MODE' => '600', 'FAKE_PORT' => '8181']);

        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('it listens on port 8181 inside this container.', $output);
        self::assertStringContainsString('such as http://localhost:7676 for a container started with `-p 7676:8181`', $output);
    }

    /**
     * Docker Desktop's Run button makes the image's volume without a name, and its person has no
     * compose.yaml, so a new install is told what to type in that dialog as well.
     */
    public function testDockerDesktopsRunButtonIsGivenItsOwnFields(): void
    {
        $volume = '464 455 8:64 /data/docker/volumes/' . self::ANONYMOUS . '/_data {data} rw,relatime master:29 - ext4 /dev/sde rw';
        file_put_contents($this->mountInfo, self::DESKTOP_ROOT . $this->placed($volume) . "\n");

        [$exit, $fresh] = $this->start(['FAKE_MODE' => '600']);

        self::assertSame(0, $exit, $fresh);
        self::assertStringContainsString($this->placed('WARNING: {data} is on a volume without a name, which Docker made because this container was started with no volume for {data}.'), $fresh);
        self::assertStringContainsString(
            $this->placed("WARNING: If you started this container from the Run button on Docker Desktop's Images page rather than from compose.yaml, remove it and start a new one from the image. Under Optional settings, type tabularr-data in the Host path field and {data} in the Container path field, and a port such as 7676 in the Host port field."),
            $fresh,
        );

        $this->writeConfig();
        [, $held] = $this->start(['FAKE_MODE' => '600']);
        self::assertStringNotContainsString('Run button on Docker Desktop', $held);
    }

    public function testAClaimedInstallIsAskedForNoCode(): void
    {
        $this->writeConfig();

        [$exit, $output] = $this->start(['FAKE_MODE' => '600']);

        self::assertSame(0, $exit, $output);
        self::assertStringNotContainsString('claim code', $output);
        self::assertStringNotContainsString('Created the settings file', $output);
    }

    public function testAProvisioningWarningStaysInTheLog(): void
    {
        [$exit, $output] = $this->start(['FAKE_MODE' => '600', 'FAKE_PROVISION_WARNING' => 'provision: WARNING: on an NFS mount']);

        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('provision: WARNING: on an NFS mount', $output);
    }

    public function testAFailedProvisionPrintsItsReport(): void
    {
        [$exit, $output] = $this->start(['FAKE_MODE' => '600', 'FAKE_PROVISION_EXIT' => '1']);

        self::assertSame(78, $exit, $output);
        self::assertStringContainsString('provision says this', $output);
        self::assertStringNotContainsString('Tabularr is running', $output);
    }

    public function testAnAppThatWaitsForAPersonIsNamedBeforeTheAddress(): void
    {
        [$exit, $output] = $this->start([
            'FAKE_MODE'   => '600',
            'FAKE_HEALTH' => 'healthcheck: Tabularr is waiting for you, because a database update failed. Open it to see what to do.',
        ]);

        self::assertSame(0, $exit, $output);
        $reason = strpos($output, '[entrypoint] WARNING: Tabularr is waiting for you, because a database update failed.');
        $address = strpos($output, 'A browser reaches it only at a port of this computer');
        self::assertIsInt($reason, $output);
        self::assertIsInt($address, $output);
        self::assertLessThan($address, $reason);
    }

    public function testAShutDownFromTheMenuParksUnderStayDown(): void
    {
        mkdir($this->dataDir . '/runtime');
        file_put_contents($this->dataDir . '/runtime/shutdown-intent', "2026-11-24T02:55:40Z\n");
        // The park's first sleep stops it, because nothing else in this test would.
        $this->writeExecutable($this->root . '/bin/sleep', "#!/bin/sh\nkill -TERM \"\$PPID\"\n");

        [$exit, $output] = $this->start(['FAKE_MODE' => '600', 'TABULARR_STAY_DOWN' => '1']);

        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('Tabularr was shut down from its menu at 2026-11-24T02:55:40Z, so this container is up but serves nothing.', $output);
        self::assertStringContainsString('To start Tabularr, restart the container', $output);
        self::assertFileDoesNotExist($this->dataDir . '/runtime/shutdown-intent', 'The record is used once.');
        self::assertFileDoesNotExist($this->dataDir . '/runtime-seen', 'A parked container starts no server.');
    }

    public function testAShutDownWithoutStayDownStartsAsUsual(): void
    {
        mkdir($this->dataDir . '/runtime');
        file_put_contents($this->dataDir . '/runtime/shutdown-intent', "2026-11-24T02:55:40Z\n");

        [$exit, $output] = $this->start(['FAKE_MODE' => '600']);

        self::assertSame(0, $exit, $output);
        self::assertFileExists($this->dataDir . '/runtime-seen');
        self::assertFileDoesNotExist($this->dataDir . '/runtime/shutdown-intent');
    }

    /**
     * A start under Docker Desktop's image store with the data root on a volume without a name,
     * and with this /etc/resolv.conf, or none when it is empty.
     */
    private function startOnDockerDesktop(string $resolvConf): void
    {
        $this->writeMounts(['500 475 8:1 /data/docker/volumes/' . self::ANONYMOUS . '/_data {data} rw,relatime master:1 - ext4 /dev/sda1 rw']);
        file_put_contents($this->mountInfo, str_replace('upperdir=/var/lib/containerd/x', 'upperdir=/var/lib/desktop-containerd/daemon/x', (string) file_get_contents($this->mountInfo)));
        if ($resolvConf !== '') {
            file_put_contents($this->resolvConf, $resolvConf);
        }
    }

    /** Starts as Docker Engine starts a container on a volume without a name, with this /etc/resolv.conf. */
    private function startOnDockerEngine(string $resolvConf): void
    {
        $this->writeMounts(['500 475 8:1 /var/lib/docker/volumes/' . self::ANONYMOUS . '/_data {data} rw,relatime master:1 - ext4 /dev/sda1 rw']);
        file_put_contents($this->resolvConf, $resolvConf);
    }

    /** @param list<string> $mounts */
    private function writeMounts(array $mounts): void
    {
        $table = "475 363 0:85 / / rw,relatime - overlay overlay rw,upperdir=/var/lib/containerd/x\n";
        foreach ($mounts as $mount) {
            $table .= $this->placed($mount) . "\n";
        }
        file_put_contents($this->mountInfo, $table);
    }

    private function placed(string $text): string
    {
        $data = ContainerEntrypointRefusalTest::posixPath($this->dataDir);

        return str_replace(['{data}', '{parent}'], [$data, dirname($data)], $text);
    }

    /** The kernel's fib_trie for a container holding this one address besides loopback. */
    private static function fibTrie(string $address): string
    {
        return "Main:\n  +-- 0.0.0.0/0 3 0 5\n     |-- 0.0.0.0\n        /0 universe UNICAST\n"
            . "     |-- {$address}\n        /32 host LOCAL\n"
            . "Local:\n  +-- 127.0.0.0/8 2 0 2\n     |-- 127.0.0.1\n        /32 host LOCAL\n";
    }

    private function writeConfig(): void
    {
        file_put_contents($this->dataDir . '/config.json', '{}');
    }

    /** @return list<string> */
    private function chmods(): array
    {
        $path = $this->dataDir . '/chmods';

        return is_file($path) ? (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []) : [];
    }

    /**
     * @param array<string, string> $env
     * @return array{int, string}
     */
    private function start(array $env): array
    {
        $cleared = [
            'TABULARR_STAY_DOWN' => false, 'APP_LIFECYCLE_PROVISIONED' => false, 'APP_CONTAINER_DATA' => false,
            'PUID' => false, 'PGID' => false, 'APP_ENTRYPOINT_DROPPED' => false,
            'APP_CONTAINER_ID' => false, 'APP_CONTAINER_VOLUME' => false, 'TABULARR_QUADLET' => false,
        ];
        $process = new Process(
            // cat ends once the waiting process of the entrypoint has printed the last lines too.
            [$this->bash, '-c', 'PATH="$FAKE_BIN:$PATH" "$BASH" "$ENTRYPOINT" 2>&1 | cat; exit "${PIPESTATUS[0]}"'],
            null,
            [
                'TABULARR_DATA_DIR'   => ContainerEntrypointRefusalTest::posixPath($this->dataDir),
                'FAKE_BIN'   => ContainerEntrypointRefusalTest::posixPath($this->root . '/bin'),
                'ENTRYPOINT' => ContainerEntrypointRefusalTest::posixPath($this->entrypoint),
            ] + $env + $cleared + ['APP_CONTAINER_RUNTIME' => false],
        );
        $process->setTimeout(60);
        $process->run();

        return [(int) $process->getExitCode(), $process->getOutput() . $process->getErrorOutput()];
    }

    private function pointAtFakes(string $source): string
    {
        $replacements = [
            "\nAPP_DIR=/app\n"                         => "\nAPP_DIR='" . ContainerEntrypointRefusalTest::posixPath($this->root . '/app') . "'\n",
            "\nFRANKENPHP=/usr/local/bin/frankenphp\n" => "\nFRANKENPHP='" . ContainerEntrypointRefusalTest::posixPath($this->root . '/frankenphp') . "'\n",
            'done </proc/self/mounts'                  => "done <'" . ContainerEntrypointRefusalTest::posixPath($this->mounts) . "'",
            '/proc/self/mountinfo'                     => ContainerEntrypointRefusalTest::posixPath($this->mountInfo),
            '/proc/net/fib_trie 2>/dev/null'           => "'" . ContainerEntrypointRefusalTest::posixPath($this->fibTrie) . "' 2>/dev/null",
            '[ -e /run/.containerenv ]'                => "[ -e '" . ContainerEntrypointRefusalTest::posixPath($this->podmanMarker) . "' ]",
            '/etc/resolv.conf'                         => "'" . ContainerEntrypointRefusalTest::posixPath($this->resolvConf) . "'",
            // No folder on Windows refuses a write, so a test names the data root unwritable.
            'if [ ! -w "$TABULARR_DATA_DIR" ] && [ "$data_kind" = memory ]; then' => 'if { [ -n "${FAKE_UNWRITABLE:-}" ] || [ ! -w "$TABULARR_DATA_DIR" ]; } && [ "$data_kind" = memory ]; then',
        ];
        foreach ($replacements as $text => $replacement) {
            self::assertStringContainsString($text, $source, 'The entrypoint no longer holds ' . trim($text) . '.');
            $source = str_replace($text, $replacement, $source);
        }

        return $source;
    }

    private function writeExecutable(string $path, string $contents): void
    {
        file_put_contents($path, $contents);
        chmod($path, 0o755);
    }
}
