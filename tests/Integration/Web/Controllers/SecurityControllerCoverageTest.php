<?php

declare(strict_types=1);

namespace Tests\Integration\Web\Controllers;

use App\Auth\ApiTokenService;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\ReaderMessage;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Web\Controllers\ApiTokenController;
use App\Web\Controllers\SecurityController;
use App\Web\Http\Request;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Web\SettingsControllerFixture;

/**
 * Pins Security responses and credential isolation against disposable stores.
 */
final class SecurityControllerCoverageTest extends SettingsControllerFixture
{
    protected function setUp(): void
    {
        parent::setUp();
        // A save from outside the local network meets the check that a save never refuses the
        // browser making it, so the saver is local.
        $_SERVER['REMOTE_ADDR'] = '192.168.1.20';
    }

    private const string PASSWORD = 'wo50-private-password';
    private const string TOKEN = 'tbr_01234567' . 'private-token-secret-wo50';

    /** Seeds credentials without putting their values into SQL text. */
    private function seedCredential(): void
    {
        $statement = $this->db->prepare('INSERT INTO users (username, password_hash) VALUES (:name, :hash)');
        if ($statement === false) {
            $this->service(LoggerInterface::class)->error($this->db->lastErrorMsg(), 'SecurityControllerCoverageTest');
            self::fail('The credential fixture cannot prepare its insert.');
        }
        $statement->bindValue(':name', 'owner', SQLITE3_TEXT);
        $statement->bindValue(':hash', password_hash(self::PASSWORD, PASSWORD_DEFAULT), SQLITE3_TEXT);
        $statement->execute();
    }

    /** @param array<string, string> $overrides */
    private function saveRequest(array $overrides = []): Request
    {
        return $this->post('/settings/security/save', array_replace([
            'authentication_method' => 'none',
            'authentication_required' => 'enabled',
            'certificate_validation' => 'enabled',
            'username' => 'owner',
            'password' => self::PASSWORD,
            'password_confirmation' => self::PASSWORD,
        ], $overrides));
    }

    /** @return array<string, array{array<string, string>, string}> */
    public static function refusedPasswords(): array
    {
        return [
            'mismatch' => [['password_confirmation' => 'other-password'], 'The passwords do not match.'],
            'missing username' => [['username' => ''], 'A username is required to set a password.'],
            'too short' => [['password' => 'short', 'password_confirmation' => 'short'], 'Password must be at least'],
            'too long' => [['password' => str_repeat('z', 73), 'password_confirmation' => str_repeat('z', 73)], 'Password must be 72 bytes or fewer'],
        ];
    }

    /** @param array<string, string> $overrides */
    #[DataProvider('refusedPasswords')]
    public function testPasswordRefusalsLeaveBothStoresUntouched(array $overrides, string $message): void
    {
        $before = file_get_contents($this->root . '/config.json');
        $response = $this->service(SecurityController::class)->save($this->saveRequest($overrides));
        self::assertSame([200, true, true, 0, $before], [
            $response->getStatusCode(),
            str_contains($response->getBody(), 'inline-status--error'),
            str_contains($response->getBody(), $message),
            $this->db->querySingle('SELECT COUNT(*) FROM users'),
            file_get_contents($this->root . '/config.json'),
        ]);
        $secrets = [self::PASSWORD, $overrides['password'] ?? self::PASSWORD, $overrides['password_confirmation'] ?? self::PASSWORD];
        self::assertSame([], array_values(array_filter($secrets, fn(string $secret): bool => str_contains($response->getBody() . $this->logs(), $secret))));
    }

    /** Against the real container, a remote saver under Local Network Only changes nothing. */
    public function testASaveFromOutsideTheLocalNetworkLeavesConfigUntouched(): void
    {
        $_SERVER['REMOTE_ADDR'] = '203.0.113.50';
        $before = file_get_contents($this->root . '/config.json');

        $response = $this->service(SecurityController::class)->save($this->saveRequest([
            'password' => '',
            'password_confirmation' => '',
            'network_access' => 'local_only',
        ]));

        self::assertStringContainsString('Not saved, because Local Network Only would refuse this device.', strip_tags($response->getBody()));
        self::assertSame($before, file_get_contents($this->root . '/config.json'));
    }

    /**
     * Against the real container, both network keys reach config.json and the page reads them back.
     */
    public function testNetworkAccessAndAllowedNetworksRoundTrip(): void
    {
        $this->seedCredential();

        $response = $this->service(SecurityController::class)->save($this->saveRequest([
            'authentication_method' => 'forms',
            'password' => '',
            'password_confirmation' => '',
            'network_access' => 'anywhere',
            'allowed_networks' => '100.64.0.0/10',
            'accept_plain_http' => '1',
        ]));

        self::assertStringContainsString('inline-status--success', $response->getBody());
        $global = Cast::toStringKeyedArray(Json::decodeObjectOrEmpty((string) file_get_contents($this->root . '/config.json'))['global_config'] ?? []);
        self::assertSame(['anywhere', '100.64.0.0/10'], [$global['security_network_access'] ?? null, $global['security_allowed_networks'] ?? null]);
    }

    public function testTheSecurityPageExcludesStoredSecretsAndInternalTokens(): void
    {
        $this->seedCredential();
        $statement = $this->db->prepare('INSERT INTO api_tokens (label, token, scopes) VALUES (:label, :token, :scopes)');
        if ($statement === false) {
            $this->service(LoggerInterface::class)->error($this->db->lastErrorMsg(), 'SecurityControllerCoverageTest');
            self::fail('The token fixture cannot prepare its insert.');
        }
        foreach ([['Visible token', self::TOKEN, 'tasks:read'], ['Hidden internal token', 'internal-secret-wo50', 'system:memory']] as [$label, $token, $scopes]) {
            $statement->bindValue(':label', $label, SQLITE3_TEXT);
            $statement->bindValue(':token', $token, SQLITE3_TEXT);
            $statement->bindValue(':scopes', $scopes, SQLITE3_TEXT);
            $statement->execute();
        }
        $this->replace(ViewRenderer::class, $this->realRenderer);
        $response = $this->service(SecurityController::class)->index(new Request('GET', '/settings/security'));
        self::assertSame([200, true, true, false, false, false, false], [
            $response->getStatusCode(),
            str_contains($response->getBody(), 'Visible token'),
            str_contains($response->getBody(), 'owner'),
            str_contains($response->getBody(), 'Hidden internal token'),
            str_contains($response->getBody() . $this->logs(), self::PASSWORD),
            str_contains($response->getBody() . $this->logs(), substr(self::TOKEN, ApiTokenService::DISPLAY_PREFIX_LENGTH)),
            str_contains($response->getBody() . $this->logs(), 'internal-secret-wo50'),
        ]);
    }

    public function testASuccessfulPasswordChangeStoresAHashAndLogsNoPassword(): void
    {
        $this->seedCredential();
        $before = Cast::toInt($this->db->querySingle('SELECT session_generation FROM users'));
        $response = $this->service(SecurityController::class)->save($this->saveRequest());
        $row = $this->arrayValue($this->db->querySingle('SELECT password_hash, session_generation FROM users', true));
        self::assertSame([200, true, true, true, true, false], [
            $response->getStatusCode(), str_contains($response->getBody(), 'inline-status--success'),
            password_verify(self::PASSWORD, Cast::toString($row['password_hash'])), Cast::toInt($row['session_generation']) > $before,
            str_contains($this->logs(), 'Security settings saved: sign-in method '),
            str_contains($response->getBody() . $this->logs(), self::PASSWORD),
        ]);
    }

    public function testTheSecurityPageDegradesWhenItsQueriesFail(): void
    {
        foreach (['users', 'api_tokens'] as $table) {
            $this->db->exec('DROP TABLE ' . $table);
        }
        $response = $this->service(SecurityController::class)->index(new Request('GET', '/settings/security'));
        $page = $this->rendered['pages/settings/security.php'];
        self::assertSame([200, 'rendered:layout.php', [], '', false], [
            $response->getStatusCode(), $response->getBody(), $page['tokens'],
            $page['username'], $page['hasCredential'],
        ]);
    }

    /** @return array<string, array{string, string}> */
    public static function storageFailures(): array
    {
        return [
            'credential lookup' => ['DROP TABLE users', 'Could not save the credential.'],
            'rename' => ["CREATE TRIGGER refuse_rename BEFORE UPDATE ON users BEGIN SELECT RAISE(ABORT, 'credential write refused'); END", 'Could not save the credential.'],
            'session write' => ["CREATE TRIGGER refuse_session BEFORE INSERT ON app_settings BEGIN SELECT RAISE(ABORT, 'session write refused'); END", 'Could not save the session settings.'],
        ];
    }

    #[DataProvider('storageFailures')]
    public function testStorageFailuresReturnAnErrorWithoutCredentials(string $sql, string $message): void
    {
        $this->seedCredential();
        $this->db->exec($sql);
        $response = $this->service(SecurityController::class)->save($this->saveRequest([
            'username' => 'renamed-owner', 'security.session_idle_minutes' => '45',
        ]));
        self::assertSame([200, true, false, true], [
            $response->getStatusCode(), str_contains($response->getBody(), $message),
            str_contains($response->getBody() . $this->logs(), self::PASSWORD),
            str_contains($response->getBody(), 'inline-status--error'),
        ]);
    }

    public function testAnUnreadablePolicyReturnsThePolicyFailureResponse(): void
    {
        file_put_contents($this->root . '/config.json', '{broken');
        $response = $this->service(SecurityController::class)->save($this->saveRequest());
        self::assertSame([200, true, false], [
            $response->getStatusCode(),
            str_contains($response->getBody(), 'Could not save the security settings.'),
            str_contains($response->getBody() . $this->logs(), self::PASSWORD),
        ]);
    }

    public function testTokenCreationListsOnlyMetadataAndRevocationDisablesTheToken(): void
    {
        $controller = $this->service(ApiTokenController::class);
        $created = $controller->create($this->post('/ui/settings/api-tokens', ['label' => 'Coverage token', 'scopes' => ['tasks:read']]));
        $payload = Json::decodeObjectOrEmpty($created->getBody());
        $data = $this->arrayValue($payload['data']);
        $model = $this->arrayValue($data['model']);
        $token = Cast::toString($data['token']);
        $id = Cast::toInt($model['id']);
        self::assertSame([201, true, 'Coverage token', ['tasks:read'], 1, $this->db->lastInsertRowID()], [
            $created->getStatusCode(), $payload['ok'], $model['label'], $model['scopes'], preg_match('/^tbr_[0-9a-f]{64}$/D', $token), $id,
        ]);
        $listed = $controller->list(new Request('GET', '/ui/settings/api-tokens'));
        $revoked = $controller->revoke(new Request('POST', '/ui/settings/api-tokens/' . $id . '/revoke', [], [], [], ['id' => (string) $id]));
        self::assertSame([200, ['ok' => true, 'data' => ['id' => $id, 'revoked' => true], 'error' => null]], $this->jsonResponse($revoked));
        self::assertSame([false, false, true], [
            str_contains($listed->getBody() . $revoked->getBody() . $this->logs(), substr($token, ApiTokenService::DISPLAY_PREFIX_LENGTH)),
            str_contains(substr($created->getBody(), (int) strpos($created->getBody(), '"model":')), '"token":'),
            $this->service(ApiTokenService::class)->verify($token)->isFailure(),
        ]);
    }

    /** @return array<string, array{string, bool, int, string, string}> */
    public static function tokenFailures(): array
    {
        return [
            'create without label' => ['create', false, 400, 'validation_error', 'A token needs a name.'],
            'revoke without id' => ['revoke', false, 400, 'validation_error', 'Invalid token ID.'],
            'create storage failure' => ['create', true, 400, 'token_mint_failed', ReaderMessage::DATABASE_ERROR],
            'revoke storage failure' => ['revoke', true, 500, 'revoke_failed', ReaderMessage::DATABASE_ERROR],
            'list storage failure' => ['list', true, 500, 'query_failed', ReaderMessage::DATABASE_ERROR],
        ];
    }

    #[DataProvider('tokenFailures')]
    public function testTokenFailuresReturnTheErrorEnvelopeWithoutSecrets(string $action, bool $dropTable, int $status, string $code, string $message): void
    {
        if ($dropTable) {
            $this->db->exec('DROP TABLE api_tokens');
        }
        $controller = $this->service(ApiTokenController::class);
        $response = match ($action) {
            'create' => $controller->create($this->post('/ui/settings/api-tokens', ['label' => $dropTable ? 'Coverage token' : ''])),
            'revoke' => $controller->revoke(new Request('POST', '/ui/settings/api-tokens/revoke', [], [], [], ['id' => $dropTable ? '1' : '0'])),
            'list' => $controller->list(new Request('GET', '/ui/settings/api-tokens')),
            default => self::fail('Unknown token failure fixture.'),
        };
        $payload = Json::decodeObjectOrEmpty($response->getBody());
        $error = $this->arrayValue($payload['error']);
        self::assertSame([$status, false, $code, [], $message, false, 0, true], [
            $response->getStatusCode(), $payload['ok'], $error['code'], $error['meta'],
            $error['message'], array_key_exists('data', $payload),
            preg_match('/tbr_[0-9a-f]{64}/', $response->getBody() . $this->logs()),
            str_contains($this->logs(), 'ApiTokenController'),
        ]);
    }
}
