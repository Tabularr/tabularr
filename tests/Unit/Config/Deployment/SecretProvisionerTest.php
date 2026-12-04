<?php

declare(strict_types=1);

namespace Tests\Unit\Config\Deployment;

use App\Config\Deployment\SecretProvisioner;
use PHPUnit\Framework\TestCase;

/**
 * The per-install secrets have to be minted exactly once, per install, and never
 * disturbed afterwards.
 *
 * What these guard, in order of how expensive the mistake is:
 *
 * - Overwriting a live key. A provisioner that re-mints on every run would rotate the
 * hub's signing key out from under a rendered Caddyfile on every service start. The app
 * would sign with one value and the hub verify with another, and the symptom is "the UI
 * is fine but live updates stopped". The hardest class of failure in this app to trace.
 * {@see testExistingSecretsAreNeverTouched} and {@see testProvisioningIsIdempotent}.
 * - Minting one value for both keys. Publisher and subscriber must be independent;
 * a subscriber key that equals the publisher key hands anyone who can subscribe the
 * ability to publish. {@see testBothKeysGetDistinctValues}.
 * - Treating whitespace as a value. CaddyfileRenderer trims before deciding a key is
 * empty, so a `" "` that survived provisioning would be refused at render time instead
 *. An install that fails at the *next* step, blaming the wrong one.
 * {@see testWhitespaceOnlySecretsAreTreatedAsEmpty}.
 *
 * The byte source is injected throughout so the assertions can be exact. Production uses
 * `random_bytes`; {@see testDefaultByteSourceProducesDistinctUsableSecrets} is the one case
 * that exercises the real thing.
 */
final class SecretProvisionerTest extends TestCase
{
    /** Call counter for {@see countingBytes}, reset before each test. */
    private static int $byteSourceCall = 0;

    protected function setUp(): void
    {
        self::$byteSourceCall = 0;
    }

    /**
 * A deterministic stand-in for random_bytes that yields a different byte per call, so
 * two keys minted in one pass are distinguishable without being unpredictable.
 *
 * A named method rather than an inline closure so the precise types survive: passed as
 * `self::countingBytes(...)`, the first-class callable carries this docblock's
 * positive-int/non-empty-string signature, which is what SecretProvisioner's byte
 * source requires (it is typed to match random_bytes exactly).
 *
 * @param positive-int $length
 * @return non-empty-string
 */
    private static function countingBytes(int $length): string
    {
        self::$byteSourceCall++;

        // Wrapped into the printable range: the counter is unbounded and chr() takes
        // 0-255. 26 distinct values is ample for the two keys minted in one pass.
        return str_repeat(chr(65 + (self::$byteSourceCall % 26)), $length);
    }

    public function testEmptySecretsAreMinted(): void
    {
        $provisioner = new SecretProvisioner(self::countingBytes(...));

        $result = $provisioner->provision([
            'global_config' => [
                'mercure_publisher_jwt_key' => '',
                'mercure_subscriber_jwt_key' => '',
            ],
        ]);

        self::assertTrue($result->changed());
        self::assertSame(
            ['mercure_publisher_jwt_key', 'mercure_subscriber_jwt_key'],
            $result->mintedKeys,
        );

        $globalConfig = $result->document['global_config'];
        self::assertIsArray($globalConfig);
        self::assertNotSame('', $globalConfig['mercure_publisher_jwt_key']);
        self::assertNotSame('', $globalConfig['mercure_subscriber_jwt_key']);
    }

    public function testMissingKeysAreMintedNotJustEmptyOnes(): void
    {
        // A config.json predating these keys has them absent rather than blank. Both must
        // count as "needs a secret", or an older install provisions to a document that
        // still cannot render.
        $provisioner = new SecretProvisioner(self::countingBytes(...));

        $result = $provisioner->provision(['global_config' => ['db_dir' => '']]);

        self::assertSame(
            ['mercure_publisher_jwt_key', 'mercure_subscriber_jwt_key'],
            $result->mintedKeys,
        );
        $globalConfig = $result->document['global_config'];
        self::assertIsArray($globalConfig);
        self::assertArrayHasKey('mercure_publisher_jwt_key', $globalConfig);
        // Untouched neighbors survive.
        self::assertSame('', $globalConfig['db_dir']);
    }

    public function testExistingSecretsAreNeverTouched(): void
    {
        $provisioner = new SecretProvisioner(self::countingBytes(...));

        $result = $provisioner->provision([
            'global_config' => [
                'mercure_publisher_jwt_key' => 'already-set-publisher',
                'mercure_subscriber_jwt_key' => 'already-set-subscriber',
            ],
        ]);

        self::assertFalse($result->changed());
        self::assertSame([], $result->mintedKeys);

        $globalConfig = $result->document['global_config'];
        self::assertIsArray($globalConfig);
        self::assertSame('already-set-publisher', $globalConfig['mercure_publisher_jwt_key']);
        self::assertSame('already-set-subscriber', $globalConfig['mercure_subscriber_jwt_key']);
    }

    public function testOnlyTheEmptyKeyIsMintedWhenTheOtherIsSet(): void
    {
        $provisioner = new SecretProvisioner(self::countingBytes(...));

        $result = $provisioner->provision([
            'global_config' => [
                'mercure_publisher_jwt_key' => 'keep-me',
                'mercure_subscriber_jwt_key' => '',
            ],
        ]);

        self::assertSame(['mercure_subscriber_jwt_key'], $result->mintedKeys);

        $globalConfig = $result->document['global_config'];
        self::assertIsArray($globalConfig);
        self::assertSame('keep-me', $globalConfig['mercure_publisher_jwt_key']);
        self::assertNotSame('', $globalConfig['mercure_subscriber_jwt_key']);
    }

    public function testWhitespaceOnlySecretsAreTreatedAsEmpty(): void
    {
        $provisioner = new SecretProvisioner(self::countingBytes(...));

        $result = $provisioner->provision([
            'global_config' => [
                'mercure_publisher_jwt_key' => '   ',
                'mercure_subscriber_jwt_key' => "\n",
            ],
        ]);

        self::assertSame(
            ['mercure_publisher_jwt_key', 'mercure_subscriber_jwt_key'],
            $result->mintedKeys,
        );
    }

    public function testBothKeysGetDistinctValues(): void
    {
        $provisioner = new SecretProvisioner(self::countingBytes(...));

        $result = $provisioner->provision(['global_config' => []]);

        $globalConfig = $result->document['global_config'];
        self::assertIsArray($globalConfig);
        self::assertNotSame(
            $globalConfig['mercure_publisher_jwt_key'],
            $globalConfig['mercure_subscriber_jwt_key'],
            'publisher and subscriber must be independent secrets',
        );
    }

    public function testProvisioningIsIdempotent(): void
    {
        // The property the installers rely on: provision runs on every service start
        // (systemd ExecStartPre, the container entrypoint), so a second pass over its own
        // output must be a no-op. Not merely "usually stable".
        $first = (new SecretProvisioner(self::countingBytes(...)))
            ->provision(['global_config' => []]);

        $second = (new SecretProvisioner(self::countingBytes(...)))
            ->provision($first->document);

        self::assertFalse($second->changed());
        self::assertSame($first->document, $second->document);
    }

    public function testMalformedGlobalConfigIsRecoveredRatherThanFatal(): void
    {
        // A hand-edited config.json can carry a scalar where the section belongs. That is
        // ConfigNormalizer's problem, not this class's. But it must not stop an install
        // from getting usable secrets.
        $provisioner = new SecretProvisioner(self::countingBytes(...));

        $result = $provisioner->provision(['global_config' => 'not-an-array']);

        self::assertTrue($result->changed());
        $globalConfig = $result->document['global_config'];
        self::assertIsArray($globalConfig);
        self::assertCount(2, $globalConfig);
    }

    public function testDocumentWithNoGlobalConfigSectionGainsOne(): void
    {
        $provisioner = new SecretProvisioner(self::countingBytes(...));

        $result = $provisioner->provision(['schema_version' => 3]);

        self::assertTrue($result->changed());
        self::assertSame(3, $result->document['schema_version']);
        self::assertIsArray($result->document['global_config']);
    }

    public function testRetiredNonJwtKeysAreNeitherFilledNorRemoved(): void
    {
        // Provisioning runs at INSTALL time, before the app has ever booted, and its whole
        // remit is filling empty secrets. Retiring the legacy pair is a config-document
        // migration that runs at boot (MercureLegacyKeyMigration). So a document still
        // carrying them must come out of here untouched in both directions: not minted
        // into (a second copy of a live secret nothing reads) and not deleted (that is the
        // migration's job, and this class does not restructure the document).
        $provisioner = new SecretProvisioner(self::countingBytes(...));

        $result = $provisioner->provision([
            'global_config' => [
                'mercure_publisher_key' => '',
                'mercure_subscriber_key' => '',
            ],
        ]);

        $globalConfig = $result->document['global_config'];
        self::assertIsArray($globalConfig);
        self::assertSame('', $globalConfig['mercure_publisher_key']);
        self::assertSame('', $globalConfig['mercure_subscriber_key']);
        self::assertNotContains('mercure_publisher_key', $result->mintedKeys);
        self::assertNotContains('mercure_subscriber_key', $result->mintedKeys);
    }

    public function testDefaultByteSourceProducesDistinctUsableSecrets(): void
    {
        // The one case that runs the real random_bytes: 48 bytes base64-encodes to 64
        // characters, which is the shape the Windows installer has been minting and what
        // an install provisioned by either route should be indistinguishable from.
        $result = (new SecretProvisioner())->provision(['global_config' => []]);

        $globalConfig = $result->document['global_config'];
        self::assertIsArray($globalConfig);
        $publisher = $globalConfig['mercure_publisher_jwt_key'];
        $subscriber = $globalConfig['mercure_subscriber_jwt_key'];

        self::assertIsString($publisher);
        self::assertIsString($subscriber);
        self::assertSame(64, strlen($publisher));
        self::assertNotSame($publisher, $subscriber);
        self::assertNotFalse(base64_decode($publisher, true));
    }

    /**
 * The injected byte source is the one that mints. Every test above
 * injects `countingBytes` but asserts only *shape*. A length, a difference, a
 * successful base64 decode. All of which real randomness satisfies too. So
 * `94:Coalesce`, which swaps the operands and pins the source to `random_bytes`
 * whatever the caller passed, survived them all. Asserting the exact minted value
 * is what makes the seam load-bearing.
 */
    public function testTheInjectedByteSourceIsWhatMints(): void
    {
        $provisioner = new SecretProvisioner(static fn(int $length): string => str_repeat('Z', $length));

        $result = $provisioner->provision(['global_config' => ['mercure_publisher_jwt_key' => '']]);

        $globalConfig = $result->document['global_config'];
        self::assertIsArray($globalConfig);
        self::assertSame(base64_encode(str_repeat('Z', 48)), $globalConfig['mercure_publisher_jwt_key']);
    }

}
