<?php

declare(strict_types=1);

namespace Tests\Unit\Backup\SettingsBundle;

use App\Auth\UserRepository;
use App\Backup\SettingsBundle\ConfigBundleSection;
use App\Backup\SettingsBundle\MachineBundleSection;
use App\Config\AppSettingsRepository;
use App\Config\Config;
use App\Config\Deployment\ListenScope;
use App\Config\Loading\ConfigDocumentLoader;
use App\Config\Loading\ConfigNormalizer;
use App\Config\SettingsRegistry;
use App\Config\SettingsStoreReader;
use App\Config\Writing\ConfigJsonStore;
use App\Core\Cache\VersionedCache;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Lifecycle\InstallShape;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Process\ToolLocator;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\Library\Exclusions\AppFolder;
use App\Library\Exclusions\AppFolderPlaces;
use App\Web\Security\AuthMethod;
use App\Web\Security\AuthPolicy;
use App\Web\Security\AuthRequirement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\ProbeGuardFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Every config.json setting has one place in a bundle: shareable, sealed with this machine's
 * settings, or never carried. A key added later fails here until it is placed.
 */
final class MachineBundleSectionTest extends TestCase
{
    use CreatesTemporaryDirectories;


    private string $configPath = '';

    protected function tearDown(): void
    {
        putenv(InstallShape::ENV);
        parent::tearDown();
    }

    /**
     * A port from another installation arrives with the other server settings. The hub follows
     * server.port, so a config.json that still names the old hub address on another port keeps
     * nothing local.
     */
    public function testAnotherPortArrivesWithTheOtherServerSettings(): void
    {
        $skipped = [];
        $result = $this->section(['mercure_hub_url' => 'http://127.0.0.1:7676/.well-known/mercure'])
            ->import(['global' => ['server.port' => 9000, 'server.worker_count' => 3, 'library_read_only' => false]], $skipped);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(3, $result->getValue());
        self::assertSame(['server.port' => 9000, 'server.worker_count' => 3, 'library_read_only' => false], $this->stored(['server.port', 'server.worker_count', 'library_read_only']));
        self::assertSame(['Server settings take effect when Tabularr restarts, and Tabularr then listens on port 9000 instead of 7676.'], $skipped);
    }

    public function testServerSettingsTheRenderAcceptsAreWritten(): void
    {
        $skipped = [];
        $result = $this->section()->import(['global' => ['server.port' => 7676, 'server.worker_count' => 3]], $skipped);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(2, $result->getValue());
        self::assertSame(['server.port' => 7676, 'server.worker_count' => 3], $this->stored(['server.port', 'server.worker_count']));
        self::assertSame(['Server settings take effect when Tabularr restarts.'], $skipped);
    }

    /** Any number of workers starts beside any number of threads, and one past the bounds is held to them. */
    public function testWorkersArriveWhateverTheThreads(): void
    {
        $skipped = [];
        $result = $this->section()->import(['global' => ['server.worker_count' => 99, 'server.memory_limit_mb' => 512]], $skipped);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['server.worker_count' => 32, 'server.memory_limit_mb' => 512], $this->stored(['server.worker_count', 'server.memory_limit_mb']));
        self::assertSame(['Server settings take effect when Tabularr restarts.'], $skipped);
    }

    /** Rules that would refuse the importing device stay local together, and the rest is written. */
    public function testRulesThatWouldRefuseTheImporterStayLocal(): void
    {
        $asked = [];
        $refusal = static function (string $method, string $access, string $proxies, string $networks) use (&$asked): string {
            $asked[] = [$method, $access, $proxies, $networks];
            return 'This server accepts connections from its local network only.';
        };
        $skipped = [];
        $result = $this->section()->import(['global' => [
            'security_network_access'  => 'local_only',
            'security_trusted_proxies' => '10.9.8.0/24',
            'library_read_only'        => false,
        ]], $skipped, $refusal);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(1, $result->getValue());
        self::assertSame([['forms', 'local_only', '10.9.8.0/24', '']], $asked);
        self::assertSame(['security_network_access' => 'anywhere', 'library_read_only' => false], $this->stored(['security_network_access', 'security_trusted_proxies', 'library_read_only']));
        self::assertSame(["Sign-in and network rules stay as configured here, because the file's rules would refuse the device importing it. This server accepts connections from its local network only. Change them under " . NameMark::of(SettingsPath::Security->value) . "."], $skipped);
    }

    /** A Desktop Server that serves the network keeps its sign-in when the file would let network devices in without it. */
    public function testADesktopServerOnTheNetworkKeepsItsSignIn(): void
    {
        putenv(InstallShape::ENV . '=desktop');
        $skipped = [];
        $result = $this->section([ListenScope::SETTING => 'network'])->import(['global' => [
            'security_authentication_method' => 'none',
            'security_network_access'        => 'local_only',
            'library_read_only'              => false,
        ]], $skipped, static fn(): ?string => null);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(1, $result->getValue());
        self::assertSame(
            ['security_authentication_method' => 'forms', 'security_network_access' => 'anywhere', 'library_read_only' => false],
            $this->stored(['security_authentication_method', 'security_network_access', 'library_read_only']),
        );
        self::assertSame(["Sign-in and network rules stay as configured here, because other devices reach Tabularr and the file's rules would let them use it without signing in. Set Reachable From to This Computer Only under " . NameMark::of(SettingsPath::Security->value) . " first."], $skipped);
    }

    /** Letting local addresses skip sign-in is the same opening as turning it off. */
    public function testADesktopServerOnTheNetworkKeepsSignInForLocalAddresses(): void
    {
        putenv(InstallShape::ENV . '=desktop');
        $skipped = [];
        $result = $this->section([ListenScope::SETTING => 'network'])->import(['global' => [
            'security_authentication_required' => 'disabled_for_local_addresses',
        ]], $skipped);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(0, $result->getValue());
        self::assertSame([], $this->stored(['security_authentication_required']));
        self::assertCount(1, $skipped);
    }

    /** The same file is written where nothing but this computer reaches the app, or outside a Desktop Server. */
    public function testSignInIsWrittenWhereNoNetworkDeviceReachesADesktopServer(): void
    {
        $file = ['global' => ['security_authentication_required' => 'disabled_for_local_addresses']];

        putenv(InstallShape::ENV . '=desktop');
        $skipped = [];
        $result = $this->section([ListenScope::SETTING => 'this_computer'])->import($file, $skipped);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(1, $result->getValue());
        self::assertSame(['security_authentication_required' => 'disabled_for_local_addresses'], $this->stored(['security_authentication_required']));

        putenv(InstallShape::ENV);
        $skipped = [];
        $result = $this->section([ListenScope::SETTING => 'network'])->import($file, $skipped);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(1, $result->getValue());
        self::assertSame([], $skipped);
    }

    /** @return iterable<string, array{string, string}> */
    public static function signInRules(): iterable
    {
        foreach (AuthMethod::cases() as $method) {
            foreach (AuthRequirement::cases() as $requirement) {
                yield $method->value . ' and ' . $requirement->value => [$method->value, $requirement->value];
                yield $method->value . ' and ' . $requirement->value . ' as written by hand' => [' ' . strtoupper($method->value), strtoupper($requirement->value) . ' '];
            }
        }
    }

    /** The import keeps exactly the rules that leave a network device signed out, as the sign-in policy reads them. */
    #[DataProvider('signInRules')]
    public function testTheImportReadsSignInAsThePolicyDoes(string $method, string $requirement): void
    {
        $skipped = [];
        $accepted = MachineBundleSection::keepSignInADesktopNetworkNeeds(
            ['security_authentication_method' => $method, 'security_authentication_required' => $requirement],
            [ListenScope::SETTING => 'network'],
            true,
            $skipped,
        );
        $signsIn = (new AuthPolicy(AuthMethod::fromSetting($method), AuthRequirement::fromSetting($requirement), [], 0))->networkVisitorsSignIn();

        self::assertSame($signsIn, $accepted !== [], $method . ' / ' . $requirement);
        self::assertSame($signsIn ? [] : [true], array_map(static fn(): bool => true, $skipped));
    }

    /**
     * In a container the port Tabularr listens on is the one the container publishes, so a file
     * from another install would move Tabularr to a port nobody can reach. The port stays, the
     * reason is named, and the other server settings still travel.
     */
    public function testInAContainerThePortStaysAsConfiguredHere(): void
    {
        $skipped = [];
        $accepted = MachineBundleSection::keepPortOutsideAContainer(['server.port' => 8123, 'server.worker_count' => 4], true, $skipped);

        self::assertSame(['server.worker_count' => 4], $accepted);
        self::assertCount(1, $skipped);
        self::assertStringContainsString('container', $skipped[0]);

        $skipped = [];
        self::assertSame(
            ['server.port' => 8123],
            MachineBundleSection::keepPortOutsideAContainer(['server.port' => 8123], false, $skipped),
            'outside a container the port travels between two installs of the same shape',
        );
        self::assertSame([], $skipped);
    }

    /** A value the policy cannot read never counts as signing in. */
    public function testAnUnreadableSignInMethodStaysLocal(): void
    {
        $skipped = [];
        $accepted = MachineBundleSection::keepSignInADesktopNetworkNeeds(
            ['security_authentication_method' => 'passkey'],
            [ListenScope::SETTING => 'network', 'security_authentication_method' => 'forms'],
            true,
            $skipped,
        );

        self::assertSame([], $accepted);
        self::assertCount(1, $skipped);
    }

    /** @return iterable<string, array{string, string, bool, bool}> */
    public static function networkAccessOverPlainHttp(): iterable
    {
        yield 'Anywhere over plain HTTP' => ['anywhere', 'local_only', true, false];
        yield 'Anywhere as written by hand' => [' ANYWHERE ', 'local_only', true, false];
        yield 'Anywhere over HTTPS' => ['anywhere', 'local_only', false, true];
        yield 'Anywhere already stored here' => ['anywhere', 'Anywhere', true, true];
        yield 'Local Network Only' => ['local_only', 'anywhere', true, true];
        yield 'an unknown value, which reads as the default' => ['everywhere', 'local_only', true, true];
    }

    /** Network Access Anywhere over plain HTTP needs a confirmation, which only the Security page asks. */
    #[DataProvider('networkAccessOverPlainHttp')]
    public function testNetworkAccessAnywhereOverPlainHttpStaysLocal(string $file, string $local, bool $overPlainHttp, bool $written): void
    {
        $skipped = [];
        $accepted = MachineBundleSection::keepNetworkAccessPlainHttpLeavesLocal(
            ['security_network_access' => $file, 'security_trusted_proxies' => '10.9.8.0/24'],
            ['security_network_access' => $local],
            $overPlainHttp,
            $skipped,
        );

        self::assertSame($written, array_key_exists('security_network_access', $accepted));
        self::assertSame('10.9.8.0/24', $accepted['security_trusted_proxies']);
        self::assertSame($written ? [] : [
            NameMark::fromStars('*Network Access* stays as configured here, because Tabularr is served over plain HTTP, so passwords from other networks would travel unencrypted. ')
            . NameMark::fromStars('To open it anyway, choose *Anywhere* under ') . NameMark::of(SettingsPath::Security->value) . ', save, and confirm.',
        ], $skipped);
    }

    /** The rest of the network rules still travel when Network Access stays local. */
    public function testAnImportOverPlainHttpKeepsOnlyNetworkAccess(): void
    {
        $file = ['global' => ['security_network_access' => 'anywhere', 'security_trusted_proxies' => '10.9.8.0/24']];
        $skipped = [];
        $result = $this->section(['security_network_access' => 'local_only'])->import($file, $skipped, static fn(): ?string => null, true);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(1, $result->getValue());
        self::assertSame(
            ['security_network_access' => 'local_only', 'security_trusted_proxies' => '10.9.8.0/24'],
            $this->stored(['security_network_access', 'security_trusted_proxies']),
        );
        self::assertCount(1, $skipped);
        self::assertStringContainsString('save, and confirm', $skipped[0]);

        $skipped = [];
        $result = $this->section(['security_network_access' => 'local_only'])->import($file, $skipped, static fn(): ?string => null);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame('anywhere', $this->stored(['security_network_access'])['security_network_access']);
        self::assertSame([], $skipped);
    }

    public function testRulesThatServeTheImporterAreWritten(): void
    {
        $skipped = [];
        $result = $this->section()->import(['global' => ['security_trusted_proxies' => '10.9.8.0/24']], $skipped, static fn(): ?string => null);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(1, $result->getValue());
        self::assertSame(['security_trusted_proxies' => '10.9.8.0/24'], $this->stored(['security_trusted_proxies']));
    }

    /**
     * The section over a temporary config.json for an installation with an account, sign-in
     * on, and open to every network.
     *
     * @param array<string, string> $local more of this installation's `global_config`
     */
    private function section(array $local = [], ?AppFolderPlaces $places = null): MachineBundleSection
    {
        $this->configPath = $this->createTemporaryDirectory('machine-bundle-test') . '/config.json';
        file_put_contents($this->configPath, (string) json_encode([
            'schema_version' => 3,
            'global_config'  => [
                'db_dir'                         => 'C:/local/databases',
                'security_authentication_method' => 'forms',
                'security_network_access'        => 'anywhere',
                'server.port'                    => 7676,
                ...$local,
            ],
        ]));
        $config = self::createStub(Config::class);
        $config->method('getConfigJsonPath')->willReturn($this->configPath);
        $resultHandler = new ResultHandler(self::createStub(LoggerInterface::class));
        $versionedCache = self::createStub(VersionedCache::class);
        $versionedCache->method('bump')->willReturn(Result::success());
        $users = self::createStub(UserRepository::class);
        $users->method('countAll')->willReturn(Result::successWithInt(1));

        return new MachineBundleSection(
            $config,
            new SettingsStoreReader(self::createStub(AppSettingsRepository::class), new ConfigDocumentLoader(), $config, $resultHandler),
            new ConfigJsonStore(new ConfigDocumentLoader(), new ConfigNormalizer(), $versionedCache, $resultHandler),
            $places === null ? self::createStub(UnreachableRootGuard::class) : ProbeGuardFactory::probesEverything(),
            // No tool path is imported here, so the locator is never asked.
            (new \ReflectionClass(ToolLocator::class))->newInstanceWithoutConstructor(),
            $users,
            $resultHandler,
            $places ?? self::createStub(AppFolderPlaces::class),
        );
    }

    /**
     * The named keys config.json now holds.
     *
     * @param list<string> $keys
     * @return array<string, mixed>
     */
    private function stored(array $keys): array
    {
        $document = json_decode((string) file_get_contents($this->configPath), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($document);
        self::assertIsArray($document['global_config']);

        return array_intersect_key($document['global_config'], array_flip($keys));
    }

    public function testEveryFileBackedSettingIsPlacedOnce(): void
    {
        $placed = [
            ...ConfigBundleSection::PORTABLE_GLOBAL_KEYS,
            ...MachineBundleSection::machineGlobalKeys(),
            ...MachineBundleSection::NEVER_TRAVELS,
        ];

        self::assertSame(array_unique($placed), $placed, 'A key is placed in two lists.');
        self::assertSame([], array_values(array_diff(SettingsRegistry::fileBackedKeys(), $placed)), 'A config.json setting is in no list.');
    }

    public function testTheHubKeysTheDatabaseFolderAndTheHandEditedKeysNeverTravel(): void
    {
        foreach (['db_dir', 'mercure_jwt', 'mercure_publisher_jwt_key', 'mercure_subscriber_jwt_key', ...SettingsRegistry::HAND_EDITED_KEYS] as $key) {
            self::assertContains($key, MachineBundleSection::NEVER_TRAVELS);
            self::assertNotContains($key, MachineBundleSection::machineGlobalKeys());
        }
    }

    public function testACustomPlacementStaysBehindWithItsMissingFolder(): void
    {
        [$accepted, $kept] = MachineBundleSection::keepPlacementWithItsFolder(
            ['temp_placement' => 'custom', 'server.port' => 8000],
            ['temp_dir' => 'temp_dir /srv/only-on-source'],
        );

        self::assertSame(['server.port' => 8000], $accepted);
        self::assertSame(NameMark::fromStars('*Working File Location*, which needs that *Temp Folder*'), $kept['temp_placement']);
        self::assertSame(
            [['temp_placement' => 'custom'], []],
            MachineBundleSection::keepPlacementWithItsFolder(['temp_placement' => 'custom'], []),
        );
    }

    /** The import notes name a folder this machine lacks as the settings pages name it. */
    public function testAMissingFolderIsNamedAsItsSetting(): void
    {
        $skipped = [];
        $result = $this->section()->import(['global' => ['trash_dir' => '/srv/only-on-source']], $skipped);

        self::assertTrue($result->isSuccess());
        self::assertSame(
            ["These keep this installation's values, because this machine does not have the folder or tool: Trash Folder /srv/only-on-source."],
            $skipped,
        );
    }

    /** A folder Settings would refuse is refused from a file too. */
    public function testAFolderThatIsALibrarysIsLeftOut(): void
    {
        $folder = strtr($this->createTemporaryDirectory('library'), DIRECTORY_SEPARATOR, '/');
        $places = self::createStub(AppFolderPlaces::class);
        $places->method('refusal')->willReturnCallback(static fn(AppFolder $kind, string $path): ?string => $kind === AppFolder::Trash ? 'It is a library.' : null);
        $skipped = [];

        self::assertTrue($this->section(places: $places)->import(['global' => ['trash_dir' => $folder, 'transcode_dir' => $folder]], $skipped)->isSuccess());

        self::assertSame(['transcode_dir' => $folder], $this->stored(['trash_dir', 'transcode_dir']));
        self::assertStringContainsString('Trash Folder ' . $folder, implode(' ', $skipped));
    }

    public function testTheMachineGroupCarriesFoldersServerAndSignIn(): void
    {
        $keys = MachineBundleSection::machineGlobalKeys();

        foreach (['log_dir', 'trash_dir', 'server.port', 'security_authentication_method', 'security_trusted_proxies', 'tools.ffmpeg_path'] as $key) {
            self::assertContains($key, $keys);
        }
    }
}
