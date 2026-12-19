<?php

declare(strict_types=1);

namespace Tests\Integration\Backup\SettingsBundle;

use App\Auth\ApiToken;
use App\Auth\ApiTokenRepository;
use App\Auth\ApiTokenService;
use App\Auth\SystemApiTokenProvider;
use App\Auth\User;
use App\Auth\UserRepository;
use App\Backup\SettingsBundle\SecretsBundleSection;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Services\LibrariesAndConnectionsSave;
use App\Notifications\NotificationTargetRepository;
use App\Tasks\Triggers\TriggerRepository;
use App\Tasks\User\Subtitles\CleanSubtitleFiles;
use Tests\Support\Backup\RecordingConnectionServingSave;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Web\ControllerDatabaseTest;

/**
 * The sealed secrets group on real repositories: what an installation holds leaves in the
 * export, and an import onto an installation with the same names puts it back.
 */
final class SecretsBundleSectionTest extends ControllerDatabaseTest
{
    private const string URL = 'https://hooks.example.test/private-path-7a1b';
    private const string TOKEN = 'tbr_0123456789abcdef0123456789abcdef0123456789abcdef';

    public function testEverySecretRoundTripsOntoTheSameNames(): void
    {
        $targets = $this->service(NotificationTargetRepository::class);
        $target = $targets->create('Home Automation', 'webhook', true, [], ['url' => self::URL, 'signingSecret' => 'whsec_AAAA']);
        self::assertTrue($target->isSuccess(), $target->getMessage());
        $hash = password_hash('old installation password', PASSWORD_DEFAULT);
        self::assertTrue($this->service(UserRepository::class)->upsertCredential('owner', $hash)->isSuccess());
        $token = $this->service(ApiTokenRepository::class)->create('Sonarr', self::TOKEN, ['triggers:fire'], [['remote' => '/tv', 'local' => '/media/tv']], null);
        self::assertTrue($token->isSuccess(), $token->getMessage());
        $trigger = $this->service(TriggerRepository::class)->create('Sonarr imports', 'sonarr', TaskKeys::of(CleanSubtitleFiles::class), [], $token->getValue(), true);
        self::assertTrue($trigger->isSuccess(), $trigger->getMessage());

        $exported = $this->section()->export();
        self::assertTrue($exported->isSuccess(), $exported->getMessage());
        /** @var array<string, mixed> $section */
        $section = json_decode((string) json_encode($exported->getValue()), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($section);
        self::assertSame(['username' => 'owner', 'password_hash' => $hash], $section['account']);

        // The receiving installation: the same target and trigger names, arrived from the
        // shareable groups without their secrets, and its own first-run account.
        $this->db->exec('DELETE FROM triggers');
        $this->db->exec('DELETE FROM api_tokens');
        $this->db->exec('DELETE FROM users');
        $this->db->exec("UPDATE notification_targets SET secrets_json = '{}', is_enabled = 0");
        self::assertTrue($this->service(UserRepository::class)->upsertCredential('admin', password_hash('fresh install', PASSWORD_DEFAULT))->isSuccess());
        self::assertTrue($this->service(TriggerRepository::class)->create('Sonarr imports', 'sonarr', TaskKeys::of(CleanSubtitleFiles::class), [], null, false)->isSuccess());

        $skipped = [];
        $imported = $this->section()->import($section, $skipped);

        self::assertTrue($imported->isSuccess(), $imported->getMessage());
        self::assertSame(['connections' => 0, 'notifications' => 1, 'account' => 1, 'api_tokens' => 1, 'triggers' => 1, 'keyed' => []], $imported->getValue());
        $arrived = $targets->find($target->getValue());
        self::assertTrue($arrived->isSuccess());
        self::assertSame([true, ['url' => self::URL, 'signingSecret' => 'whsec_AAAA']], [$arrived->getValue()?->isEnabled, $arrived->getValue()?->secrets]);
        $account = $this->service(UserRepository::class)->findFirst()->getValue();
        self::assertInstanceOf(User::class, $account);
        self::assertSame('owner', $account->username);
        self::assertTrue(password_verify('old installation password', $account->passwordHash));
        self::assertSame(1, $this->service(UserRepository::class)->countAll()->getValue());
        $verified = $this->service(ApiTokenService::class)->verify(self::TOKEN);
        self::assertTrue($verified->isSuccess(), $verified->getMessage());
        self::assertSame([['remote' => '/tv', 'local' => '/media/tv']], $verified->getValue()->pathMappings);
        $id = $this->service(TriggerRepository::class)->findIdByName('Sonarr imports')->getValue();
        $stored = $this->service(TriggerRepository::class)->getById($id)->getValue();
        self::assertSame([$verified->getValue()->id, true], [$stored->tokenId, $stored->isEnabled]);
        self::assertSame(['The sign-in account is now "owner", with the password it had on the installation that exported this file.'], $skipped);
    }

    public function testInternalAndRevokedTokensStayBehind(): void
    {
        $repository = $this->service(ApiTokenRepository::class);
        self::assertTrue($this->service(SystemApiTokenProvider::class)->memoryReleaseToken()->isSuccess());
        $revoked = $repository->create('Old', self::TOKEN, ['triggers:fire'], [], null);
        self::assertTrue($revoked->isSuccess());
        self::assertTrue($repository->revoke($revoked->getValue())->isSuccess());

        $exported = $this->section()->export();

        self::assertTrue($exported->isSuccess(), $exported->getMessage());
        self::assertSame([], $exported->getValue()['api_tokens']);
        $all = $repository->listAll()->getValue();
        self::assertCount(2, $all);
        self::assertTrue(array_any($all, static fn(ApiToken $token): bool => $token->isInternal()));
    }

    public function testASecretWithNothingToAttachToIsNamedAndDropped(): void
    {
        $skipped = [];

        $imported = $this->section()->import([
            'connections'   => [['id' => 'sonarr', 'name' => 'Sonarr', 'api_key' => 'abc', 'enabled' => true]],
            'notifications' => [['name' => 'Missing', 'kind' => 'webhook', 'secrets' => ['url' => self::URL], 'enabled' => true]],
            'triggers'      => [['name' => 'Missing trigger', 'token' => self::TOKEN, 'enabled' => true]],
        ], $skipped);

        self::assertTrue($imported->isSuccess(), $imported->getMessage());
        self::assertSame(['connections' => 0, 'notifications' => 0, 'account' => 0, 'api_tokens' => 0, 'triggers' => 0, 'keyed' => []], $imported->getValue());
        self::assertCount(3, $skipped);
        self::assertStringContainsString('connection "Sonarr"', $skipped[0]);
        self::assertStringContainsString('notification target "Missing"', $skipped[1]);
        self::assertStringContainsString('trigger "Missing trigger"', $skipped[2]);
    }

    /** A file from before tokens started with tbr_ brings none of its tokens in. */
    public function testATokenWithoutTheCurrentPrefixIsLeftOut(): void
    {
        $old = 'old_0123456789abcdef0123456789abcdef0123456789abcdef';
        self::assertTrue($this->service(TriggerRepository::class)->create('Sonarr imports', 'sonarr', TaskKeys::of(CleanSubtitleFiles::class), [], null, false)->isSuccess());
        $skipped = [];

        $imported = $this->section()->import([
            'api_tokens' => [['label' => 'Sonarr', 'token' => $old, 'scopes' => ['triggers:fire']]],
            'triggers'   => [['name' => 'Sonarr imports', 'token' => $old, 'enabled' => true]],
        ], $skipped);

        self::assertTrue($imported->isSuccess(), $imported->getMessage());
        self::assertSame(0, $imported->getValue()['api_tokens']);
        self::assertSame(0, $imported->getValue()['triggers']);
        self::assertSame([], $this->service(ApiTokenRepository::class)->listAll()->getValue());
        self::assertCount(2, $skipped);
        self::assertStringContainsString('API token "Sonarr" was left out, because a token made before tbr_ no longer works', $skipped[0]);
        self::assertStringContainsString('The token of trigger "Sonarr imports" was left out', $skipped[1]);
    }

    public function testAnUnreadablePasswordHashLeavesTheAccountAlone(): void
    {
        self::assertTrue($this->service(UserRepository::class)->upsertCredential('admin', password_hash('local', PASSWORD_DEFAULT))->isSuccess());
        $skipped = [];

        $imported = $this->section()->import(['account' => ['username' => 'owner', 'password_hash' => 'not-a-hash']], $skipped);

        self::assertTrue($imported->isSuccess(), $imported->getMessage());
        $account = $this->service(UserRepository::class)->findFirst()->getValue();
        self::assertInstanceOf(User::class, $account);
        self::assertSame('admin', $account->username);
        self::assertSame(['The sign-in account was left out, because this installation cannot read its password hash.'], $skipped);
    }

    /**
     * A Tdarr with no key travels on, and a Sonarr still holding the template's placeholder
     * stays behind, so the switch of a service that needs no key arrives as it was. The save
     * sits inside the bracket a settings page save uses, so a connection it turns back on
     * starts each library it serves unfilled.
     */
    public function testAConnectionThatNeedsNoKeyCarriesItsSwitch(): void
    {
        $tdarr = new Connection('tdarr_main', 'Tdarr Main', 'tdarr', true, 'nas.local', 8265, false, '', '', '');
        $sonarr = new Connection('sonarr_main', 'Sonarr Main', 'sonarr', true, 'nas.local', 8989, false, '', Connection::PLACEHOLDER_API_KEY, '');
        $exported = $this->sectionOver([$tdarr, $sonarr])->export();
        self::assertTrue($exported->isSuccess(), $exported->getMessage());
        self::assertSame([['id' => 'tdarr_main', 'name' => 'Tdarr Main', 'api_key' => '', 'enabled' => true]], $exported->getValue()['connections']);

        // The receiving installation, after the shareable group brought both in switched off.
        $saved = [];
        $skipped = [];
        $events = [];
        $imported = $this->sectionOver([
            new Connection('tdarr_main', 'Tdarr Main', 'tdarr', false, 'nas.local', 8265, false, '', '', ''),
            new Connection('sonarr_main', 'Sonarr Main', 'sonarr', false, 'nas.local', 8989, false, '', '', ''),
        ], $saved, $events)->import(['connections' => [
            ['id' => 'tdarr_main', 'name' => 'Tdarr Main', 'api_key' => '', 'enabled' => true],
            ['id' => 'sonarr_main', 'name' => 'Sonarr Main', 'api_key' => '', 'enabled' => true],
        ]], $skipped);

        self::assertTrue($imported->isSuccess(), $imported->getMessage());
        self::assertSame(['Tdarr Main'], $imported->getValue()['keyed']);
        self::assertTrue($saved['tdarr_main']['enabled']);
        self::assertSame('', $saved['tdarr_main']['api_key']);
        self::assertFalse($saved['sonarr_main']['enabled']);
        self::assertSame([], $skipped);
        self::assertSame(['before', 'connections', 'after'], $events);
    }

    /**
     * The section over a fixed set of connections, with each save of them captured, and the
     * saves and the first-fill bracket around them written to `$events` in order.
     *
     * @param list<Connection> $connections
     * @param array<string, array<string, mixed>> $saved
     * @param list<string> $events
     */
    private function sectionOver(array $connections, array &$saved = [], array &$events = []): SecretsBundleSection
    {
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('getConnections')->willReturn($connections);
        $sync = self::createStub(LibrariesAndConnectionsSave::class);
        $sync->method('saveConnections')->willReturnCallback(static function (array $payload) use (&$saved, &$events): Result {
            $saved = $payload;
            $events[] = 'connections';
            return Result::success();
        });

        return new SecretsBundleSection(
            $registry,
            $sync,
            $this->service(NotificationTargetRepository::class),
            $this->service(UserRepository::class),
            $this->service(ApiTokenRepository::class),
            $this->service(ApiTokenService::class),
            $this->service(TriggerRepository::class),
            $this->service(ResultHandler::class),
            new RecordingConnectionServingSave($events),
        );
    }

    private function section(): SecretsBundleSection
    {
        return $this->service(SecretsBundleSection::class);
    }
}
