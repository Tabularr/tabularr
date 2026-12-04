<?php

declare(strict_types=1);

namespace Tests\Unit\Backup\SupportExport;

use App\Backup\SupportExport\StoredSecrets;
use App\Core\Database\SqliteConnection;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The second barrier of a support export: a stored secret is replaced by its value, in every form a
 * log line or a JSON document writes it in, and nothing shorter than a value can be told apart by.
 * Every value here is a made-up stand-in.
 */
final class StoredSecretsTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** A key with no shape, such as the 32 hexadecimal characters of a Bazarr key, is found by its value. */
    public function testABareKeyIsReplacedWhereverItStands(): void
    {
        $secrets = new StoredSecrets();
        $secrets->add('0f1e2d3c4b5a69788796a5b4c3d2e1f0');

        $text = 'Bazarr refused the settings (HTTP 406): auth.apikey 0f1e2d3c4b5a69788796a5b4c3d2e1f0 is not valid.';

        self::assertSame('Bazarr refused the settings (HTTP 406): auth.apikey [redacted] is not valid.', $secrets->redact($text));
    }

    /** A value is replaced as it is, URL-encoded, and escaped for JSON, which are the forms a log and a message keep. */
    public function testEveryFormOfAValueIsReplaced(): void
    {
        $value = 'stand/in+key=with spaces&é';
        $secrets = new StoredSecrets();
        $secrets->add($value);
        $forms = [
            $value,
            rawurlencode($value),
            urlencode($value),
            substr((string) json_encode($value), 1, -1),
            substr((string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 1, -1),
        ];

        foreach ($forms as $form) {
            self::assertSame('before [redacted] after', $secrets->redact('before ' . $form . ' after'), 'The form ' . $form . ' stayed.');
        }
    }

    /**
     * A value is replaced in every form Tabularr's own writers give it: JSON with each set of flags
     * the code uses, a JSON document kept as a string inside another one, an address turned into
     * JSON, and an HTML page a service answered with that repeats it. The search agrees each time.
     */
    public function testEveryEncodingTabularrWritesIsReplaced(): void
    {
        $value = 'Stand/In+Sécret&"<x>\'\\9';
        $secrets = new StoredSecrets();
        $secrets->add($value);
        $hex = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
        $forms = [];
        foreach ([0, JSON_UNESCAPED_SLASHES, JSON_UNESCAPED_UNICODE, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE, JSON_UNESCAPED_SLASHES | $hex] as $flags) {
            $forms['json ' . $flags] = substr((string) json_encode($value, $flags), 1, -1);
            foreach ([0, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE] as $outer) {
                $forms['json ' . $flags . ' inside json ' . $outer] = substr((string) json_encode((string) json_encode(['key' => $value], $flags), $outer), 1, -1);
            }
        }
        $forms['an address in json'] = substr((string) json_encode('https://x.test/?k=' . rawurlencode($value)), 1, -1);
        $forms['html'] = htmlspecialchars($value, ENT_QUOTES);
        $forms['html5'] = htmlspecialchars($value, ENT_QUOTES | ENT_HTML5);

        foreach ($forms as $name => $form) {
            $text = 'before ' . $form . ' after';
            $redacted = $secrets->redact($text);
            self::assertStringNotContainsString($form, $redacted, 'The form "' . $name . '" stayed.');
            self::assertTrue($secrets->holds($text), 'The search missed the form "' . $name . '".');
        }
    }

    /**
     * A value that a writer cut short and marked with an ellipsis keeps the part before the cut, as a
     * log line Tabularr shortens to 140 characters with "...", a text shortened with "…", and a stack
     * trace that shows the first 15 characters of an argument. That part is replaced once it is as
     * long as the shortest value replaced, and ordinary text with an ellipsis stays as it is.
     */
    public function testAValueCutShortBeforeAnEllipsisIsReplaced(): void
    {
        $key = 'f00dfeedcafe4b1d9a8e7c6b5a493827';
        $secrets = new StoredSecrets();
        $secrets->add($key);
        $logLine = mb_substr('Sonarr answered: ' . str_repeat('x', 110) . $key . ' and more', 0, 140) . '...';
        $cuts = [
            'a log line cut at 140 characters' => $logLine,
            'a text cut with one character' => mb_strimwidth('The key ' . $key, 0, 25, '…'),
            'a stack trace argument' => "#0 /app/src/Example.php(12): App\\Example->call('" . substr($key, 0, 15) . "...')",
        ];

        foreach ($cuts as $name => $text) {
            $redacted = $secrets->redact($text);
            self::assertStringNotContainsString(substr($key, 0, StoredSecrets::SHORTEST), $redacted, 'The cut in ' . $name . ' kept the start of the key.');
            self::assertTrue($secrets->holds($text), 'The search missed the cut in ' . $name . '.');
        }
        foreach (['Loading...', 'f00dfee... is seven characters', 'f00dfeedcafe and more...', 'The scan…'] as $ordinary) {
            self::assertSame($ordinary, $secrets->redact($ordinary));
            self::assertFalse($secrets->holds($ordinary), 'The search found a key in ' . $ordinary);
        }
    }

    /** The search answers yes exactly where the replacement changes the text, for every form of a value. */
    public function testTheSearchAgreesWithTheReplacement(): void
    {
        $value = 'stand/in+key=with spaces&é';
        $secrets = new StoredSecrets();
        $secrets->add($value);
        $texts = [
            'nothing held here', '', 'stand/in+key=with', $value, rawurlencode($value), urlencode($value),
            substr((string) json_encode($value), 1, -1), '~' . $value . '~', 'prefix ' . rawurlencode($value) . ' suffix',
        ];

        foreach ($texts as $text) {
            self::assertSame($secrets->redact($text) !== $text, $secrets->holds($text), 'The search and the replacement disagree on ' . $text);
        }
    }

    /** A list longer than one search pattern holds is searched in full, so the last value is found too. */
    public function testALongListIsSearchedToItsLastValue(): void
    {
        $secrets = new StoredSecrets();
        for ($i = 0; $i < 1000; $i++) {
            $secrets->add(sprintf('stand-in-value-%04d', $i));
        }

        self::assertTrue($secrets->holds('the last one is stand-in-value-0999 here'));
        self::assertFalse($secrets->holds('stand-in-value-10000 is not one, nor stand-in-value-'));
    }

    /** A JSON document keeps its shape when a value inside it is replaced. */
    public function testAJsonDocumentStaysValid(): void
    {
        $secrets = new StoredSecrets();
        $secrets->add('https://hooks.example.test/stand-in/0123456789abcdef');
        $json = (string) json_encode(['message' => 'Sent to https://hooks.example.test/stand-in/0123456789abcdef and refused.']);

        $redacted = $secrets->redact($json);

        self::assertTrue(json_validate($redacted));
        self::assertSame(['message' => 'Sent to [redacted] and refused.'], json_decode($redacted, true));
    }

    /** A value shorter than the limit also turns up in ordinary text, so it is left out. */
    public function testAShortValueIsLeftOut(): void
    {
        $secrets = new StoredSecrets();
        $secrets->add('1234567');
        $secrets->add('   ');

        self::assertTrue($secrets->isEmpty());
        self::assertSame('Copied 1234567 bytes.', $secrets->redact('Copied 1234567 bytes.'));
    }

    /**
     * A notification address hides its token in its path, and an Authorization header its credential
     * after the scheme, so both are found on their own, while the ordinary words of the address stay.
     */
    public function testANotificationTargetGivesUpItsAddressPartsAndItsHeaderCredential(): void
    {
        $token = 'StandInWebhookToken_0123456789abcdefghijABCDEFGHIJ';
        $bearer = 'stand-in-bearer-0123456789';
        $topicKey = 'stand-in-query-key-0123456789';
        $secrets = new StoredSecrets();
        $secrets->addNotificationSecrets((string) json_encode([
            'url'     => 'https://discord.example.test/api/webhooks/112233445566778899/' . $token . '?key=' . $topicKey,
            'headers' => ['Authorization' => 'Bearer ' . $bearer],
            'signing' => 'stand-in-signing-secret',
        ]));

        $text = "token $token, bearer $bearer, key $topicKey, signing stand-in-signing-secret, through api/webhooks";

        self::assertSame('token [redacted], bearer [redacted], key [redacted], signing [redacted], through api/webhooks', $secrets->redact($text));
    }

    /** A dump of the object names how many values it holds and none of them. */
    public function testADumpShowsOnlyHowManyValuesItHolds(): void
    {
        $secrets = new StoredSecrets();
        $secrets->add('stand-in-dumped-value-0123');

        $dump = print_r($secrets, true);

        self::assertStringNotContainsString('stand-in-dumped-value-0123', $dump);
        self::assertStringContainsString('[values] => 1', $dump);
    }

    /** The stored values are read from each table that holds one, and a table an older database lacks is skipped. */
    public function testItReadsTheStoredValuesAndSkipsAnAbsentTable(): void
    {
        $db = new SqliteConnection(':memory:');
        $db->exec("CREATE TABLE connections (api_key TEXT NOT NULL DEFAULT '')");
        $db->exec("INSERT INTO connections (api_key) VALUES ('stand-in-connection-key-01'), ('')");
        $db->exec('CREATE TABLE api_tokens (token TEXT NOT NULL)');
        $db->exec("INSERT INTO api_tokens (token) VALUES ('stand-in-api-token-0123')");

        $secrets = new StoredSecrets();

        self::assertTrue($secrets->readFrom($db, new SpyLogger()));
        self::assertSame(2, $secrets->count());
        self::assertSame('[redacted] [redacted]', $secrets->redact('stand-in-connection-key-01 stand-in-api-token-0123'));
        $db->close();
    }

    /**
     * A password a person wrote into a connection's address, such as `http://admin:password@host` in its
     * web address, is a stored secret too, so it is replaced wherever a text repeats it, in each form,
     * and so is the password in an address that a JSON document keeps with escaped slashes. The user
     * name alone is no secret and stays.
     */
    public function testItReadsThePasswordAPersonWroteIntoAConnectionsAddress(): void
    {
        $db = new SqliteConnection(':memory:');
        $db->exec("CREATE TABLE connections (api_key TEXT NOT NULL DEFAULT '', address TEXT, base_url TEXT, web_url TEXT, properties_json TEXT)");
        $db->exec("INSERT INTO connections (api_key, address, base_url, web_url, properties_json) VALUES
            ('', '192.168.1.10', '/sonarr', 'http://admin:stand-in-web-pass1@192.168.1.10:8989/', '{}'),
            ('', 'plex.home', '', '', '{\"uri\":\"https:\\/\\/owner:stand-in-uri-pass2@plex.home:32400\"}'),
            ('', 'radarr.home', '', 'http://onlyauser@radarr.home:7878/', '{}')");

        $secrets = new StoredSecrets();

        self::assertTrue($secrets->readFrom($db, new SpyLogger()));
        self::assertSame(
            'Sonarr at admin [redacted] and owner [redacted], encoded [redacted], onlyauser stays.',
            $secrets->redact('Sonarr at admin stand-in-web-pass1 and owner stand-in-uri-pass2, encoded ' . rawurlencode('stand-in-web-pass1') . ', onlyauser stays.'),
        );
        $db->close();
    }

    /**
     * The login tokens metadata providers issued, which runtime.db keeps, are read from the runtime
     * schema of the live database, so a token that is no JWT is found by its value too.
     */
    public function testItReadsTheMetadataProviderLoginTokensFromTheRuntimeSchema(): void
    {
        $db = new SqliteConnection(':memory:');
        $db->exec("ATTACH DATABASE ':memory:' AS runtime");
        $db->exec('CREATE TABLE runtime.metadataprovider_tokens (service TEXT, key_hash TEXT, token TEXT NOT NULL, issued_at TEXT, expires_at TEXT)');
        $db->exec("INSERT INTO runtime.metadataprovider_tokens (service, key_hash, token, issued_at, expires_at) VALUES ('tvdb', 'h', 'stand-in-opaque-login-token-0123', '', '')");

        $secrets = new StoredSecrets();

        self::assertTrue($secrets->readFrom($db, new SpyLogger(), 'runtime'));
        self::assertSame('token [redacted]', $secrets->redact('token stand-in-opaque-login-token-0123'));
        $db->close();
    }

    /** A table that is there and cannot be read is reported, so the caller knows a value may be missing. */
    public function testATableThatCannotBeReadIsReported(): void
    {
        $db = new SqliteConnection(':memory:');
        $db->exec('CREATE TABLE connections (name TEXT)');

        self::assertFalse((new StoredSecrets())->readFrom($db, new SpyLogger()));
        $db->close();
    }

    /**
     * The secrets the data root keeps in files are read too: every secret-named value in config.json,
     * the Mercure keys among them, the Plex provider's secret and signing key, and a claim code that
     * still waits. A setting that is no secret, such as a folder, stays as it is.
     */
    public function testItReadsTheSecretsTheDataRootKeepsInFiles(): void
    {
        $root = $this->createTemporaryDirectory('stored-secrets-files');
        mkdir($root . '/runtime');
        $publisher = 'StandInPublisherJwtKey0123456789abcdefABCDEF+/ghij';
        $subscriber = 'StandInSubscriberJwtKey0123456789abcdefABCDEF+/gh';
        $hubToken = 'stand-in.mercure-jwt.0123456789';
        $configKey = 'stand-in-config-connection-key';
        file_put_contents($root . '/config.json', json_encode([
            'global_config' => [
                'mercure_publisher_jwt_key'  => $publisher,
                'mercure_subscriber_jwt_key' => $subscriber,
                'mercure_jwt'                => $hubToken,
                'log_dir'                    => 'C:/stand-in/long-log-folder',
                'server.port'                => 7676,
            ],
            'connections' => ['sonarr' => ['name' => 'Sonarr Stand-In Name', 'api_key' => $configKey]],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        $providerSecret = 'StandInProviderSecret_0123456789abcdefghijk';
        $signingKey = str_repeat('5a', 32);
        file_put_contents($root . '/runtime/plex-provider.json', json_encode(['secret' => $providerSecret, 'signing_key' => $signingKey, 'replaced' => []], JSON_THROW_ON_ERROR));
        file_put_contents($root . '/claim-code.txt', "ABCD-EFGH-JKLM-NPQR\n");

        $secrets = new StoredSecrets();

        self::assertTrue($secrets->readFiles($root . '/config.json', $root . '/runtime/plex-provider.json', $root . '/claim-code.txt'));
        $text = "$publisher $subscriber $hubToken $configKey /provider/$providerSecret/library $signingKey ABCD-EFGH-JKLM-NPQR ABCDEFGHJKLMNPQR "
            . 'C:/stand-in/long-log-folder Sonarr Stand-In Name';
        self::assertSame(
            str_repeat('[redacted] ', 4) . '/provider/[redacted]/library [redacted] [redacted] [redacted] C:/stand-in/long-log-folder Sonarr Stand-In Name',
            $secrets->redact($text),
        );
    }

    /** A data root without the key file or a claim code is no failure, because a fresh install has neither. */
    public function testAbsentDataRootFilesAreNoFailure(): void
    {
        $root = $this->createTemporaryDirectory('stored-secrets-absent');

        $secrets = new StoredSecrets();

        self::assertTrue($secrets->readFiles($root . '/config.json', $root . '/runtime/plex-provider.json', $root . '/claim-code.txt'));
        self::assertTrue($secrets->isEmpty());
    }

    /** A config.json that is there and cannot be read as a document is reported, so the caller knows a value may be missing. */
    public function testAConfigFileThatCannotBeReadIsReported(): void
    {
        $root = $this->createTemporaryDirectory('stored-secrets-broken');
        file_put_contents($root . '/config.json', '{"global_config": {"mercure_publisher_jwt_key": "StandInKey0123456789"');

        self::assertFalse((new StoredSecrets())->readFiles($root . '/config.json', $root . '/plex-provider.json', $root . '/claim-code.txt'));
    }
}
