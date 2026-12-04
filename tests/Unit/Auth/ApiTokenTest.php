<?php

declare(strict_types=1);

namespace Tests\Unit\Auth;

use App\Auth\ApiToken;
use App\Core\Utils\DbClock;
use PHPUnit\Framework\TestCase;

/**
 * Covers {@see ApiToken}. The typed api_tokens row.
 *
 * Pinned: fromRow()'s scope CSV decoding (trim, drop blanks, reindex), the revoked/scope
 * predicates, the derived display prefix, and the jsonSerialize() shape. Which
 * deliberately exposes the full token, the way Sonarr/Radarr expose an API key.
 */
final class ApiTokenTest extends TestCase
{
    use \Tests\Support\DataRoot\PinsADataRootForDiagnostics;

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private static function row(array $overrides = []): array
    {
        return $overrides + [
            'id'           => 7,
            'label'        => 'CI token',
            'token'        => 'secret-token-value',
            'scopes'       => 'read,write',
            'revoked_at'   => null,
            'last_used_at' => null,
            'created_at'   => '2026-07-18 00:00:00',
            'updated_at'   => '2026-07-18 00:00:00',
        ];
    }

    public function testFromRowMapsColumnsToTypedFields(): void
    {
        $token = ApiToken::fromRow(self::row());

        self::assertSame(7, $token->id);
        self::assertSame('CI token', $token->label);
        self::assertSame('secret-token-value', $token->token);
        self::assertSame(['read', 'write'], $token->scopes);
    }

    public function testScopeCsvIsTrimmedBlanksDroppedAndReindexed(): void
    {
        // " read , , write ,," -> ['read','write'] with contiguous integer keys.
        $token = ApiToken::fromRow(self::row(['scopes' => ' read , , write ,,']));

        self::assertSame(['read', 'write'], $token->scopes);
    }

    public function testAnEmptyScopeStringDecodesToNoScopes(): void
    {
        self::assertSame([], ApiToken::fromRow(self::row(['scopes' => '   ']))->scopes);
    }

    public function testIsRevokedReflectsTheRevokedAtColumn(): void
    {
        self::assertFalse(ApiToken::fromRow(self::row(['revoked_at' => null]))->isRevoked());
        self::assertTrue(
            ApiToken::fromRow(self::row(['revoked_at' => '2026-07-18 12:00:00']))->isRevoked(),
        );
    }

    public function testHasScopeIsAStrictMembershipTest(): void
    {
        $token = ApiToken::fromRow(self::row(['scopes' => 'read,write']));

        self::assertTrue($token->hasScope('read'));
        self::assertTrue($token->hasScope('write'));
        self::assertFalse($token->hasScope('delete'));
        // Strict comparison. A scope is a string, not loosely matched.
        self::assertFalse($token->hasScope('rea'));
    }

    /**
     * The display prefix is DERIVED from the token, never read back from a column.
     * a stored copy could only ever drift from the token it claims to describe.
     */
    public function testDisplayPrefixIsDerivedFromTheTokenItself(): void
    {
        self::assertSame('secret-token', ApiToken::fromRow(self::row())->displayPrefix());
        self::assertSame('short', ApiToken::fromRow(self::row(['token' => 'short']))->displayPrefix());
    }

    /**
     * The JSON shape carries the identifying prefix and never the token.
     *
     * A list that carried every plaintext put the whole set in reach of anything that
     * could make one request, which is what `/ui/settings/api-tokens/{id}/reveal` exists
     * to replace. The token is still re-displayable, one at a time and only when asked
     * for.
     */
    public function testJsonSerializeCarriesThePrefixAndNotTheToken(): void
    {
        $json = ApiToken::fromRow(self::row(['revoked_at' => '2026-07-18 12:00:00']))->jsonSerialize();

        self::assertArrayNotHasKey('token', $json);
        self::assertSame('secret-token', $json['token_prefix']);
        self::assertNotContains('secret-token-value', $json, 'the token must not reach the JSON under any key');
        // isRevoked() is projected onto the 'revoked' boolean.
        self::assertTrue($json['revoked']);
        self::assertSame('2026-07-18 12:00:00', $json['revoked_at']);
        // updated_at is not part of the frontend shape.
        self::assertArrayNotHasKey('updated_at', $json);
    }

    /** The caller's own path dialect round-trips out of the JSON column. */
    public function testFromRowDecodesPathMappings(): void
    {
        $token = ApiToken::fromRow([
            'id'            => 1,
            'label'         => 'Bazarr',
            'token'         => 'tbr_x',
            'scopes'        => 'tasks:run',
            'path_mappings_json' => '[{"remote":"/data/media","local":"/srv/library/media"}]',
            'created_at'    => '2026-08-23 00:00:00',
            'updated_at'    => '2026-08-23 00:00:00',
        ]);

        self::assertSame([['remote' => '/data/media', 'local' => '/srv/library/media']], $token->pathMappings);
    }

    /**
     * A blank, malformed, or half-filled column degrades to "no dialect of its own".
     * which is what every token held before the column existed. Failing the request
     * instead would take an app offline over a bad row it cannot see or fix.
     */
    public function testMalformedPathMappingsDecodeToNoRules(): void
    {
        foreach (['', '   ', 'not json', '{"remote":"/a"}', '[{"remote":"/a"}]', '[{"local":"/b"}]', '["x"]'] as $stored) {
            $token = ApiToken::fromRow([
                'id'            => 1,
                'label'         => 'Bazarr',
                'token'         => 'tbr_x',
                'scopes'        => 'tasks:run',
                'path_mappings_json' => $stored,
                'created_at'    => '',
                'updated_at'    => '',
            ]);

            self::assertSame([], $token->pathMappings, 'stored value: ' . $stored);
        }
    }

    /** A token minted before v68 has no column at all and must still build. */
    public function testFromRowWithoutThePathMappingsColumn(): void
    {
        $token = ApiToken::fromRow([
            'id'         => 1,
            'label'      => 'Sonarr',
            'token'      => 'tbr_x',
            'scopes'     => 'tasks:run',
            'created_at' => '',
            'updated_at' => '',
        ]);

        self::assertSame([], $token->pathMappings);
    }

    /** The expiry instant itself is outside the token's usable lifetime. */
    public function testTheExactExpiryInstantIsExpired(): void
    {
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $now = time();
            $token = ApiToken::fromRow(self::row(['expires_at' => DbClock::fromTimestamp($now)]));
            $expired = $token->isExpired();
            if (time() === $now) {
                self::assertTrue($expired);
                return;
            }
        }

        self::fail('Every expiry observation crosses a clock second.');
    }

    /** Revocation and expiry independently disable a credential. */
    public function testRevocationAndExpiryEachMakeATokenUnusable(): void
    {
        foreach ([
            ['revoked_at' => '2000-01-01 00:00:00'],
            ['expires_at' => '2000-01-01 00:00:00'],
            ['expires_at' => 'unreadable'],
        ] as $overrides) {
            self::assertFalse(ApiToken::fromRow(self::row($overrides))->isUsable());
        }

        self::assertTrue(ApiToken::fromRow(self::row(['expires_at' => '2999-01-01 00:00:00']))->isUsable());
    }

    /** The public token shape keeps metadata while withholding the secret. */
    public function testSerializationPreservesEveryPublicField(): void
    {
        $mappings = [['remote' => '/caller', 'local' => '/library']];
        $token = ApiToken::fromRow(self::row([
            'expires_at' => '2000-01-01 00:00:00',
            'last_used_at' => '2026-07-19 01:02:03',
            'path_mappings_json' => json_encode($mappings),
        ]));

        self::assertSame([
            'id' => 7,
            'label' => 'CI token',
            'token_prefix' => 'secret-token',
            'scopes' => ['read', 'write'],
            'revoked' => false,
            'revoked_at' => null,
            'expired' => true,
            'expires_at' => '2000-01-01 00:00:00',
            'last_used_at' => '2026-07-19 01:02:03',
            'created_at' => '2026-07-18 00:00:00',
            'path_mappings' => $mappings,
        ], $token->jsonSerialize());
        self::assertSame('2026-07-18 00:00:00', $token->updatedAt);
    }

    /** Invalid mapping entries leave later valid rules available in order. */
    public function testMappingValidationContinuesToLaterUsableRules(): void
    {
        $stored = json_encode([
            'invalid entry',
            ['remote' => 1, 'local' => '/wrong'],
            ['remote' => '/wrong', 'local' => false],
            ['remote' => '  ', 'local' => '/wrong'],
            ['remote' => '/wrong', 'local' => "\t"],
            ['remote' => ' /caller/one ', 'local' => ' /library/one '],
            ['remote' => '/incomplete'],
            ['remote' => '/caller/two', 'local' => '/library/two'],
        ]);

        self::assertSame([
            ['remote' => '/caller/one', 'local' => '/library/one'],
            ['remote' => '/caller/two', 'local' => '/library/two'],
        ], ApiToken::fromRow(self::row(['path_mappings_json' => $stored]))->pathMappings);
    }
}
