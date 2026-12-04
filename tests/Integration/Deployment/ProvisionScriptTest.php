<?php

declare(strict_types=1);

namespace Tests\Integration\Deployment;

use App\Config\Deployment\CaddyfileSettingsFactory;
use App\Config\Deployment\ClaimCodeCommand;
use App\Config\Deployment\ClaimCodeSwitch;
use App\Config\Deployment\ListenScopeNotice;
use App\Config\Deployment\RetiredClaimCodeNotice;
use App\Core\Lifecycle\DesktopServer;
use App\Core\Lifecycle\InstallShape;
use App\Core\Platform\HostPlatform;
use App\Core\Process\ProcessEnvironment;
use App\Core\Utils\PathNormalizer;
use App\Realtime\Mercure\MercureTopics;
use PHPUnit\Framework\TestCase;
use Tests\Support\Json\JsonErrorText;
use Tests\Support\Temp\CreatesDirectoryLinks;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * bin/provision.php then bin/render-caddyfile.php, the sequence every install shape runs
 * before it starts the server.
 */
final class ProvisionScriptTest extends TestCase
{
    use CreatesDirectoryLinks;
    use CreatesTemporaryDirectories;

    private const string REPO_ROOT = __DIR__ . '/../../..';

    /** The launcher's variables of an install whose claim code was turned on before its first start. */
    private const array CLAIM_CODE_ON = [ClaimCodeSwitch::ENV_VAR => '1'];

    /** No claim code variable, whatever the process running the tests has. */
    private const array CLAIM_CODE_UNSET = [ClaimCodeSwitch::ENV_VAR => ''];

    /**
     * A configured install provisions nothing, and its Caddyfile puts the admin endpoint on a
     * socket in the runtime folder. A retired admin port left in config.json is not read.
     */
    public function testAnInstallRendersItsAdminEndpointAsASocket(): void
    {
        $root = $this->dataRoot(['server.admin_port' => 2019]);

        [$code, $output] = $this->runScript($root, 'provision.php');
        self::assertSame(0, $code, $output);
        self::assertSame('The settings file already has its security keys.', trim($output));

        [$code, $output] = $this->runScript($root, 'render-caddyfile.php', ['--write']);
        self::assertSame(0, $code, $output);
        self::assertStringContainsString(
            $this->adminLine($root),
            (string) file_get_contents($root . '/runtime/Caddyfile'),
        );
        self::assertStringNotContainsString('2019', (string) file_get_contents($root . '/runtime/Caddyfile'));
    }

    /**
     * Setup's port switch saves the port through provision, which writes config.json as Tabularr
     * does and keeps every other key, the libraries and the connections included.
     */
    public function testAPortSetsServerPortAndKeepsEveryOtherKey(): void
    {
        $root = $this->dataRoot(['server.port' => 7676, 'general.date_format' => 'iso', 'a_key_this_version_does_not_know' => ['kept' => true]]);
        $document = json_decode((string) file_get_contents($root . '/config.json'), true, 32, JSON_THROW_ON_ERROR);
        self::assertIsArray($document);
        $document['libraries'] = [['name' => 'Movies', 'paths' => ['D:\\Movies']]];
        $document['connections'] = ['sonarr' => ['type' => 'sonarr', 'url' => 'http://127.0.0.1:8989']];
        file_put_contents($root . '/config.json', json_encode($document, JSON_THROW_ON_ERROR));

        [$code, $output] = $this->runScript($root, 'provision.php', ['--port=7677']);

        self::assertSame(0, $code, $output);
        $written = json_decode((string) file_get_contents($root . '/config.json'), true, 32, JSON_THROW_ON_ERROR);
        self::assertIsArray($written);
        $global = $written['global_config'] ?? null;
        self::assertIsArray($global);
        self::assertSame(7677, $global['server.port'] ?? null);
        $expected = $document['global_config'] ?? null;
        self::assertIsArray($expected);
        $expected['server.port'] = 7677;
        $document['global_config'] = $expected;
        self::assertSame($document, $written);
        self::assertStringEndsWith("}\n", (string) file_get_contents($root . '/config.json'));
    }

    /** A port that is not one leaves config.json as it was, byte for byte, and says why. */
    public function testAPortThatIsNotOneChangesNothing(): void
    {
        $root = $this->dataRoot(['server.port' => 7676]);
        $before = (string) file_get_contents($root . '/config.json');

        foreach (['--port=0', '--port=65536', '--port=76x', '--port='] as $argument) {
            [$code, $output] = $this->runScript($root, 'provision.php', [$argument]);

            self::assertSame(2, $code, $argument . ': ' . $output);
            self::assertStringContainsString('--port takes a port from 1 to 65535', $output);
            self::assertSame($before, (string) file_get_contents($root . '/config.json'), $argument);
        }
    }

    /** A config.json that cannot be replaced is kept as it was, and no temporary file is left beside it. */
    public function testAConfigJsonThatCannotBeReplacedLeavesNoTemporaryFile(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('A read-only file refuses a rename over it on Windows only.');
        }
        $root = $this->dataRoot(['server.port' => 7676]);
        $before = (string) file_get_contents($root . '/config.json');
        chmod($root . '/config.json', 0o444);

        try {
            [$code, $output] = $this->runScript($root, 'provision.php', ['--port=7677']);
            $left = glob($root . '/config.json.provision-*') ?: [];
            foreach ($left as $file) {
                chmod($file, 0o644);
            }
        } finally {
            chmod($root . '/config.json', 0o644);
        }

        self::assertSame(1, $code, $output);
        self::assertStringContainsString('could not save its settings file', $output);
        self::assertSame([], $left);
        self::assertSame($before, (string) file_get_contents($root . '/config.json'));
    }

    /** A fresh data root is seeded from a template that names no admin port. */
    public function testAFreshInstallRendersTheAdminSocket(): void
    {
        $root = $this->createTemporaryDirectory('provision-fresh');

        [$code, $output] = $this->runScript($root, 'provision.php');
        self::assertSame(0, $code, $output);
        self::assertArrayNotHasKey('server.admin_port', $this->globalConfig($root));

        [$code, $output] = $this->runScript($root, 'render-caddyfile.php', ['--write']);
        self::assertSame(0, $code, $output);
        self::assertStringContainsString(
            $this->adminLine($root),
            (string) file_get_contents($root . '/runtime/Caddyfile'),
        );
    }

    /** A new install asks for no claim code, and its output says nothing about one. */
    public function testANewInstallAsksForNoClaimCodeByDefault(): void
    {
        $root = $this->createTemporaryDirectory('provision-new');

        [$code, $output] = $this->runScript($root, 'provision.php', [], self::CLAIM_CODE_UNSET);
        self::assertSame(0, $code, $output);
        self::assertFileDoesNotExist($root . '/claim-code.txt');
        self::assertStringNotContainsStringIgnoringCase('claim', $output);
        self::assertStringContainsString('Created the settings file, ', $output);
        self::assertFalse($this->globalConfig($root)[ClaimCodeSwitch::SETTING] ?? null, 'The template keeps the claim code off.');
    }

    /**
     * With the switch on, a new install waits for a claim code, prints it on every run, and keeps
     * the same one. It keeps the switch in config.json, so a later start without the variable
     * still waits for the code.
     */
    public function testANewInstallWithTheSwitchOnWaitsForTheSameClaimCodeOnEveryRun(): void
    {
        $root = $this->createTemporaryDirectory('provision-claim');

        [$code, $first] = $this->runScript($root, 'provision.php', [], self::CLAIM_CODE_ON);
        self::assertSame(0, $code, $first);
        self::assertFileExists($root . '/claim-code.txt');
        self::assertSame(1, preg_match('/claim code ([2-9A-Z]{4}(?:-[2-9A-Z]{4}){3}) when it is first opened\./', $first, $printed), $first);
        $claimCode = $printed[1] ?? '';
        self::assertTrue($this->globalConfig($root)[ClaimCodeSwitch::SETTING] ?? null, 'the switch is kept in config.json');

        [$code, $second] = $this->runScript($root, 'provision.php', [], self::CLAIM_CODE_UNSET);
        self::assertSame(0, $code, $second);
        self::assertStringContainsString('Tabularr asks for claim code ' . $claimCode . ' when it is first opened.', $second);
        foreach ([$first, $second] as $printed) {
            // The command of the system the test runs on, which is the one the claim page names there.
            self::assertStringContainsString(
                'This command prints it again: ' . ClaimCodeCommand::forFile($root . '/claim-code.txt', HostPlatform::current(), (string) getenv('HOME')) . "\n",
                str_replace("\r\n", "\n", $printed),
            );
            self::assertStringNotContainsString('It is also in', $printed);
        }
        self::assertStringContainsString('Created the settings file, ', $first);
        self::assertStringNotContainsString('Created the settings file', $second);
        self::assertSame($claimCode . "\n", file_get_contents($root . '/claim-code.txt'));
        if (PHP_OS_FAMILY !== 'Windows') {
            self::assertSame(0600, fileperms($root . '/claim-code.txt') & 0777);
        }
    }

    /**
     * An install that waits for a code nobody entered, made before the switch existed, opens like
     * a new install: the code is removed, nothing about it is printed, and the removal is recorded
     * for the Events page.
     */
    public function testAnUnenteredClaimCodeIsRemovedWhileTheSwitchIsOff(): void
    {
        $root = $this->dataRoot([]);
        file_put_contents($root . '/claim-code.txt', "ABCD-EFGH-JKLM-NPQR\n");

        [$code, $output] = $this->runScript($root, 'provision.php', [], self::CLAIM_CODE_UNSET);
        self::assertSame(0, $code, $output);
        self::assertFileDoesNotExist($root . '/claim-code.txt');
        self::assertStringNotContainsString('ABCD', $output);
        self::assertStringNotContainsStringIgnoringCase('claim code', $output);
        self::assertNotSame('', RetiredClaimCodeNotice::atPath($root . '/runtime')->retiredAt());

        // A second run has nothing left to remove and keeps the first notice.
        $notice = RetiredClaimCodeNotice::atPath($root . '/runtime')->retiredAt();
        [$code, $again] = $this->runScript($root, 'provision.php', [], self::CLAIM_CODE_UNSET);
        self::assertSame(0, $code, $again);
        self::assertSame($notice, RetiredClaimCodeNotice::atPath($root . '/runtime')->retiredAt());
    }

    /** The variable at 0 wins over a switch config.json keeps, so a pending code goes. */
    public function testTheVariableTurnsOffASwitchConfigJsonKeeps(): void
    {
        $root = $this->dataRoot([ClaimCodeSwitch::SETTING => true]);
        file_put_contents($root . '/claim-code.txt', "ABCD-EFGH-JKLM-NPQR\n");

        [$code, $kept] = $this->runScript($root, 'provision.php', [], self::CLAIM_CODE_UNSET);
        self::assertSame(0, $code, $kept);
        self::assertStringContainsString('Tabularr asks for claim code ABCD-EFGH-JKLM-NPQR when it is first opened.', $kept);

        [$code, $output] = $this->runScript($root, 'provision.php', [], [ClaimCodeSwitch::ENV_VAR => '0']);
        self::assertSame(0, $code, $output);
        self::assertFileDoesNotExist($root . '/claim-code.txt');
        self::assertStringNotContainsStringIgnoringCase('claim code', $output);
    }

    /** A claimed install with the switch on mints no new code, because it has a config.json. */
    public function testAClaimedInstallWithTheSwitchOnStaysClaimed(): void
    {
        $root = $this->dataRoot([ClaimCodeSwitch::SETTING => true]);

        [$code, $output] = $this->runScript($root, 'provision.php', [], self::CLAIM_CODE_ON);
        self::assertSame(0, $code, $output);
        self::assertFileDoesNotExist($root . '/claim-code.txt');
        self::assertStringNotContainsStringIgnoringCase('claim', $output);
    }

    /**
     * A code that is kept because the variable turned the claim code on stays through a later
     * start that has no variable, which is the Windows service after Setup ran with /CLAIMCODE
     * over an install whose settings file already existed.
     */
    public function testACodeTheVariableKeptStaysThroughAStartWithoutTheVariable(): void
    {
        $root = $this->dataRoot([]);
        file_put_contents($root . '/claim-code.txt', "ABCD-EFGH-JKLM-NPQR\n");

        [$code, $kept] = $this->runScript($root, 'provision.php', [], self::CLAIM_CODE_ON);
        self::assertSame(0, $code, $kept);
        self::assertStringContainsString('Tabularr asks for claim code ABCD-EFGH-JKLM-NPQR when it is first opened.', $kept);
        self::assertTrue($this->globalConfig($root)[ClaimCodeSwitch::SETTING] ?? null, 'the switch is kept in config.json');

        [$code, $later] = $this->runScript($root, 'provision.php', [], self::CLAIM_CODE_UNSET);
        self::assertSame(0, $code, $later);
        self::assertFileExists($root . '/claim-code.txt');
        self::assertStringContainsString('Tabularr asks for claim code ABCD-EFGH-JKLM-NPQR when it is first opened.', $later);
        self::assertSame('', RetiredClaimCodeNotice::atPath($root . '/runtime')->retiredAt());
    }

    /**
     * A value of the variable that is not one of the eight words turns the claim code on, and the
     * output names the value and says so, so a person who mistyped it learns what it did.
     */
    public function testAValueOfTheVariableOutsideTheWordsTurnsTheClaimCodeOnAndIsNamed(): void
    {
        $root = $this->createTemporaryDirectory('provision-unlisted');

        [$code, $output] = $this->runScript($root, 'provision.php', [], [ClaimCodeSwitch::ENV_VAR => '1 # on']);
        self::assertSame(0, $code, $output);
        self::assertStringContainsString(
            'TABULARR_CLAIM_CODE holds "1 # on", which is not one of the four words that turn the claim code off, '
            . 'so Tabularr turns the claim code on. The claim code is off only when the variable holds 0, false, no, or off.',
            $output,
        );
        self::assertFileExists($root . '/claim-code.txt', 'A new install with the value waits for a claim code.');
        self::assertTrue($this->globalConfig($root)[ClaimCodeSwitch::SETTING] ?? null, 'The switch is stored while the code waits.');
        self::assertStringContainsString('Tabularr asks for claim code', $output);

        [$code, $read] = $this->runScript($root, 'provision.php', [], [ClaimCodeSwitch::ENV_VAR => ' Yes ']);
        self::assertSame(0, $code, $read);
        self::assertStringNotContainsString('is not one of the four words', $read);
        [$code, $empty] = $this->runScript($root, 'provision.php', [], [ClaimCodeSwitch::ENV_VAR => '']);
        self::assertSame(0, $code, $empty);
        self::assertStringNotContainsString('is not one of the four words', $empty);
    }

    /** An install DATA_DIR names is not opened, and the output says which root is. */
    public function testAnInstallDataDirNamesIsSaidToBeUnread(): void
    {
        $root = $this->dataRoot([]);
        $named = $this->dataRoot([]);

        [$code, $output] = $this->runScript($root, 'provision.php', [], ['DATA_DIR' => $named . '/']);

        self::assertSame(0, $code, $output);
        self::assertStringContainsString(
            'DATA_DIR names ' . PathNormalizer::forDisplay($named) . ', and Tabularr reads TABULARR_DATA_DIR instead. Its data folder is '
            . PathNormalizer::forDisplay($root) . '.',
            $output,
        );
    }

    /** DATA_DIR is a name other programs use, so a folder that is no other install's says nothing. */
    public function testADataDirThatIsNotAnotherInstallSaysNothing(): void
    {
        $root = $this->dataRoot([]);

        foreach ([$root, $this->createTemporaryDirectory('provision-foreign')] as $named) {
            [$code, $output] = $this->runScript($root, 'provision.php', [], ['DATA_DIR' => $named]);

            self::assertSame(0, $code, $output);
            self::assertSame('The settings file already has its security keys.', trim($output));
        }
    }

    /** A settings file that is not JSON names the file, the error, and the way out. */
    public function testASettingsFileThatIsNotJsonIsNamed(): void
    {
        $root = $this->createTemporaryDirectory('provision-broken');
        file_put_contents($root . '/config.json', '{"global_config": ');

        [$code, $output] = $this->runScript($root, 'provision.php');

        self::assertSame(1, $code, $output);
        self::assertMatchesRegularExpression(
            '~^Tabularr cannot read its settings file, .*config\.json: ' . preg_quote(JsonErrorText::of('{"global_config": '), '~') . '\. Correct the file, or put a backup of it back, and start Tabularr again\.$~m',
            $output,
        );
    }

    /**
     * A settings file that cannot be created names its folder and what to check. A link into a
     * folder that is gone stands at its path, which no account can create a file through.
     */
    public function testASettingsFileThatCannotBeCreatedNamesItsFolder(): void
    {
        $root = $this->createTemporaryDirectory('provision-no-file');
        $gone = $this->createTemporaryDirectory('provision-link-target');
        mkdir($gone . '/inside');
        $this->createDirectoryLink(PHP_OS_FAMILY === 'Windows' ? 'junction' : 'symlink', $gone . '/inside', $root . '/config.json');
        rmdir($gone . '/inside');
        rmdir($gone);

        [$code, $output] = $this->runScript($root, 'provision.php');

        self::assertSame(1, $code, $output);
        self::assertStringContainsString(
            'Tabularr could not save its settings file in ' . PathNormalizer::forDisplay($root)
            . '. Check that the disk is not full and that the account Tabularr runs as may write that folder.',
            $output,
        );
        self::assertStringNotContainsString('Failed to create', $output);
    }

    /** Keys filled into a file that was there update it, and only a new file is called created. */
    public function testASettingsFileThatWasThereIsUpdated(): void
    {
        $root = $this->createTemporaryDirectory('provision-empty-keys');
        file_put_contents($root . '/config.json', '{"global_config": {}}');

        [$code, $output] = $this->runScript($root, 'provision.php');

        self::assertSame(0, $code, $output);
        self::assertStringContainsString('Updated the settings file, ', $output);
        self::assertStringNotContainsString('jwt_key', $output);
    }

    /**
     * A person who set server.port to another port starts Tabularr with that one edit. The start
     * before the render moves Tabularr Address from the port the last render served, and says so.
     */
    public function testTabularrAddressFollowsAPortChangedSinceTheLastRender(): void
    {
        $root = $this->dataRoot(['server.port' => 7777, 'server.app_address' => 'http://127.0.0.1:7676']);
        mkdir($root . '/runtime');
        file_put_contents($root . '/runtime/Caddyfile', "{\n\tadmin off\n}\n\n:7676 {\n\tbind 127.0.0.1 [::1]\n}\n");

        [$code, $output] = $this->runScript($root, 'provision.php');

        self::assertSame(0, $code, $output);
        self::assertSame('http://127.0.0.1:7777', $this->globalConfig($root)['server.app_address']);
        self::assertStringContainsString('Tabularr Address is now http://127.0.0.1:7777, because server.port changed from 7676 to 7777.', $output);

        [$code, $output] = $this->runScript($root, 'provision.php');
        self::assertSame(0, $code, $output);
        self::assertStringNotContainsString('Tabularr Address is now', $output, 'The second start before a render moves nothing again.');
    }

    /**
     * A start after a port change records it for Settings, Status, which offers to move the webhooks
     * Setup added, also when no address in config.json named the old port. A container records none,
     * because its host keeps the port a person opens.
     */
    public function testAStartAfterAPortChangeRecordsItForTheWebhooks(): void
    {
        $root = $this->dataRoot(['server.port' => 7677, 'server.app_address' => 'https://tabularr.example.test']);
        mkdir($root . '/runtime');
        file_put_contents($root . '/runtime/Caddyfile', "{\n\tadmin off\n}\n\n:7676 {\n\tbind 127.0.0.1 [::1]\n}\n");

        [$code, $output] = $this->runScript($root, 'provision.php');

        self::assertSame(0, $code, $output);
        $recorded = json_decode((string) @file_get_contents($root . '/runtime/port-changed.json'), true);
        self::assertIsArray($recorded, $output);
        self::assertSame([7676], $recorded['from']);
        self::assertSame(7677, $recorded['to']);
        self::assertSame('https://tabularr.example.test', $this->globalConfig($root)['server.app_address']);
    }

    /** An install that already has a config.json, as every upgrade does, is never held for a claim. */
    public function testAnUpgradedInstallNeverWaitsForAClaim(): void
    {
        $root = $this->dataRoot([]);

        [$code, $output] = $this->runScript($root, 'provision.php');
        self::assertSame(0, $code, $output);
        self::assertFileDoesNotExist($root . '/claim-code.txt');
        self::assertStringNotContainsString('claim', $output);
    }

    /**
     * An upgraded Desktop install that a device on the network could use without signing in
     * moves to this computer once, records the move for its notice, and binds loopback.
     */
    public function testAnUpgradedDesktopInstallWithoutNetworkSignInMovesToThisComputerOnce(): void
    {
        foreach ([
            'sign-in off'           => ['security_authentication_method' => 'none', 'security_authentication_required' => 'enabled'],
            'local addresses skip'  => ['security_authentication_method' => 'forms', 'security_authentication_required' => 'disabled_for_local_addresses'],
        ] as $case => $settings) {
            $root = $this->dataRoot($settings);

            [$code, $output] = $this->runScript($root, 'provision.php', [], [InstallShape::ENV => 'desktop']);
            self::assertSame(0, $code, $output);
            self::assertStringContainsString('other devices no longer reach Tabularr', $output, $case);
            self::assertSame('this_computer', $this->globalConfig($root)['server.listen'] ?? null, $case);
            $notice = $root . '/runtime/' . ListenScopeNotice::FILE_NAME;
            self::assertFileExists($notice, $case);
            $movedAt = (string) file_get_contents($notice);

            [$code, $again] = $this->runScript($root, 'provision.php', [], [InstallShape::ENV => 'desktop']);
            self::assertSame(0, $code, $again);
            self::assertSame('The settings file already has its security keys.', trim($again), $case);
            self::assertSame($movedAt, file_get_contents($notice), $case);

            [$code, $output] = $this->runScript($root, 'render-caddyfile.php', ['--write'], [InstallShape::ENV => 'desktop']);
            self::assertSame(0, $code, $output);
            self::assertStringContainsString("\tbind 127.0.0.1 [::1]\n", (string) file_get_contents($root . '/runtime/Caddyfile'), $case);
        }
    }

    /** An upgraded Desktop install whose every network visitor signs in keeps every interface. */
    public function testAnUpgradedDesktopInstallWhoseNetworkSignsInKeepsTheNetwork(): void
    {
        $root = $this->dataRoot(['security_authentication_method' => 'forms', 'security_authentication_required' => 'enabled']);

        [$code, $output] = $this->runScript($root, 'provision.php', [], [DesktopServer::MACOS_ENV => '1']);
        self::assertSame(0, $code, $output);
        self::assertSame('network', $this->globalConfig($root)['server.listen'] ?? null);
        self::assertFileDoesNotExist($root . '/runtime/' . ListenScopeNotice::FILE_NAME);

        [$code, $output] = $this->runScript($root, 'render-caddyfile.php', ['--write'], [DesktopServer::MACOS_ENV => '1']);
        self::assertSame(0, $code, $output);
        self::assertStringNotContainsString('bind ', (string) file_get_contents($root . '/runtime/Caddyfile'));
    }

    /** A fresh Desktop install answers this computer only, with no notice of a move. */
    public function testAFreshDesktopInstallAnswersThisComputerWithoutANotice(): void
    {
        $root = $this->createTemporaryDirectory('provision-desktop-fresh');

        [$code, $output] = $this->runScript($root, 'provision.php', [], [InstallShape::ENV => 'desktop']);
        self::assertSame(0, $code, $output);
        self::assertSame('this_computer', $this->globalConfig($root)['server.listen'] ?? null);
        self::assertFileDoesNotExist($root . '/runtime/' . ListenScopeNotice::FILE_NAME);
        self::assertStringNotContainsString('no longer reach', $output);
    }

    /** A service, a package or a container is never decided and keeps every interface. */
    public function testAnInstallThatIsNotADesktopServerKeepsEveryInterface(): void
    {
        $root = $this->dataRoot(['server.listen' => 'this_computer']);

        [$code, $output] = $this->runScript($root, 'provision.php', [], [InstallShape::ENV => 'service']);
        self::assertSame(0, $code, $output);
        self::assertStringContainsString('already has its security keys', $output);

        [$code, $output] = $this->runScript($root, 'render-caddyfile.php', ['--write'], [InstallShape::ENV => 'service']);
        self::assertSame(0, $code, $output);
        self::assertStringNotContainsString('bind ', (string) file_get_contents($root . '/runtime/Caddyfile'));
    }

    /**
     * Every start begins with an empty live updates history, and the one an earlier version
     * left in Caddy's data folder inside the data root goes with it. A file outside the data
     * root is another program's and stays.
     */
    public function testAStartEmptiesTheLiveUpdatesHistory(): void
    {
        $root = $this->dataRoot([]);
        $outside = $this->createTemporaryDirectory('provision-outside');
        mkdir($root . '/runtime', 0o700, true);
        mkdir($root . '/.local/share/caddy', 0o700, true);
        mkdir($outside . '/caddy', 0o700, true);
        file_put_contents($root . '/runtime/mercure-history.db', str_repeat('h', 4096));
        file_put_contents($root . '/.local/share/caddy/mercure.db', str_repeat('m', 3 * 1048576));
        file_put_contents($root . '/.local/share/caddy/instance.uuid', 'kept');
        file_put_contents($outside . '/caddy/mercure.db', 'another program');

        [$code, $output] = $this->runScript($root, 'provision.php', [], ['XDG_DATA_HOME' => $root . '/.local/share']);
        self::assertSame(0, $code, $output);
        self::assertFileDoesNotExist($root . '/runtime/mercure-history.db');
        self::assertFileDoesNotExist($root . '/.local/share/caddy/mercure.db');
        self::assertFileExists($root . '/.local/share/caddy/instance.uuid');
        self::assertStringContainsString('(3.00 MB)', $output);

        [$code, $output] = $this->runScript($root, 'provision.php', [], ['XDG_DATA_HOME' => $outside]);
        self::assertSame(0, $code, $output);
        self::assertSame('another program', file_get_contents($outside . '/caddy/mercure.db'));
        self::assertSame('The settings file already has its security keys.', trim($output));
    }

    /**
     * An earlier version's hub kept its history in the Caddy folder of the account the server
     * ran as, outside the data root. The installer's run, as another account, leaves a note,
     * and the first start as the server's account deletes the file.
     */
    public function testAnEarlierHistoryInTheAccountsCaddyFolderGoesAtTheServersStart(): void
    {
        $root = $this->dataRoot([]);
        $account = $this->createTemporaryDirectory('provision-account');
        $old = $this->accountHistory($account);
        $this->earlierInstall($root, $old, MercureTopics::tasks());

        [$code, $output] = $this->runScript($root, 'provision.php', [], $this->account($root, $account, false));
        self::assertSame(0, $code, $output);
        self::assertFileExists($old, 'The installer runs as another account, so it leaves the file.');

        [$code, $output] = $this->runScript($root, 'render-caddyfile.php', ['--write']);
        self::assertSame(0, $code, $output);

        [$code, $output] = $this->runScript($root, 'provision.php', [], $this->account($root, $account, true));
        self::assertSame(0, $code, $output);
        self::assertFileDoesNotExist($old);
        self::assertStringContainsString('Deleted the live updates history an earlier version kept at', $output);

        [$code, $output] = $this->runScript($root, 'provision.php', [], $this->account($root, $account, true));
        self::assertSame('The settings file already has its security keys.', trim($output));
    }

    /** A Mercure history of another program in that folder stays. */
    public function testAnotherProgramsHistoryInTheAccountsCaddyFolderStays(): void
    {
        $root = $this->dataRoot([]);
        $account = $this->createTemporaryDirectory('provision-account');
        $old = $this->accountHistory($account);
        $this->earlierInstall($root, $old, '/orders');

        [$code, $output] = $this->runScript($root, 'provision.php', [], $this->account($root, $account, true));
        self::assertSame(0, $code, $output);
        self::assertFileExists($old);
    }

    /** A data root whose Caddyfile already named the history never touches the account's folder. */
    public function testAnInstallThatNamedItsHistoryLeavesTheAccountsCaddyFolder(): void
    {
        $root = $this->dataRoot([]);
        $account = $this->createTemporaryDirectory('provision-account');
        $old = $this->accountHistory($account);
        $this->earlierInstall($root, $old, MercureTopics::tasks());
        [$code, $output] = $this->runScript($root, 'render-caddyfile.php', ['--write']);
        self::assertSame(0, $code, $output);

        [$code, $output] = $this->runScript($root, 'provision.php', [], $this->account($root, $account, true));
        self::assertSame(0, $code, $output);
        self::assertFileExists($old);
    }

    /** Where Caddy keeps an account's data with no XDG_DATA_HOME, for the platform running the test. */
    private function accountHistory(string $account): string
    {
        return match (HostPlatform::current()) {
            HostPlatform::Windows => $account . '/AppData/Roaming/Caddy/mercure.db',
            HostPlatform::MacOs   => $account . '/Library/Application Support/Caddy/mercure.db',
            default               => $account . '/.local/share/caddy/mercure.db',
        };
    }

    /**
     * What an install from before this version leaves: a rendered Caddyfile whose hub names no
     * history file, and a Bolt history of the given topic in the account's Caddy folder.
     */
    private function earlierInstall(string $root, string $history, string $topic): void
    {
        mkdir($root . '/runtime', 0o700, true);
        file_put_contents($root . '/runtime/Caddyfile', "# GENERATED FILE — do not edit. Your changes will be overwritten.\n"
            . "# Rendered from Caddyfile.template by:  php bin/render-caddyfile.php --write\n"
            . ":7676 {\n\tmercure {\n\t\ttransport bolt {\n\t\t\tsize 1000\n\t\t}\n\t\tsubscriptions\n\t}\n}\n");
        mkdir(dirname($history), 0o700, true);
        $meta = str_repeat("\0", 16) . pack('VVV', 0xED0CDAED, 2, 4096);
        file_put_contents($history, str_pad($meta, 8192, "\0")
            . '{"Data":"{}","ID":"urn:uuid:1","Type":"task.progress","Topics":["' . $topic . '"],"Private":false}');
    }

    /**
     * The environment of a run as the account the server runs as, which its supervisor marks,
     * or as the installer's account.
     *
     * @return array<string, string>
     */
    private function account(string $root, string $home, bool $server): array
    {
        return [
            'HOME'                     => $home,
            'APPDATA'                  => $home . '/AppData/Roaming',
            'XDG_DATA_HOME'            => $root . '/runtime',
            'APP_LIFECYCLE_SUPERVISED' => $server ? '1' : '',
        ];
    }

    /** The admin line a data root renders, which is `off` when its socket path is too long. */
    private function adminLine(string $root): string
    {
        $socket = CaddyfileSettingsFactory::adminSocket($root . '/runtime/admin.sock');

        return $socket === null ? "\tadmin off\n" : "\tadmin \"unix/{$socket}|0600\"\n";
    }

    /**
     * A data root holding a config.json with both hub keys set and the given settings.
     *
     * @param array<string, mixed> $settings
     */
    private function dataRoot(array $settings): string
    {
        $root = $this->createTemporaryDirectory('provision');
        file_put_contents($root . '/config.json', json_encode(['global_config' => [
            'mercure_publisher_jwt_key'  => str_repeat('p', 48),
            'mercure_subscriber_jwt_key' => str_repeat('s', 48),
            ...$settings,
        ]], JSON_THROW_ON_ERROR));

        return $root;
    }

    /** @return array<string, mixed> */
    private function globalConfig(string $root): array
    {
        $document = json_decode((string) file_get_contents($root . '/config.json'), true, 32, JSON_THROW_ON_ERROR);
        self::assertIsArray($document);
        $globalConfig = $document['global_config'] ?? null;
        self::assertIsArray($globalConfig);
        /** @var array<string, mixed> $globalConfig */

        return $globalConfig;
    }

    /**
     * @param list<string> $arguments
     * @param array<string, string> $launcher What the launcher exports, such as the install shape.
     * @return array{int, string}
     */
    private function runScript(string $root, string $script, array $arguments = [], array $launcher = []): array
    {
        $environment = ProcessEnvironment::forChild(['TABULARR_DATA_DIR' => $root, ...$launcher]);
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

        return [proc_close($process), $output];
    }
}
