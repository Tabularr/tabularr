<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Api\V1;

use App\Auth\ApiToken;
use App\Web\Api\V1\V1Caller;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\OpenApiResponseValidator;

/**
 * The caller's `name` and a file release's `releaseSource` replace `label` and `source`, and
 * the description refuses a response that still carries a former name.
 */
final class RenamedResponseFieldsTest extends TestCase
{
    public function testTheCallerCarriesItsTokenNameAndTheFormerLabelIsRefused(): void
    {
        $caller = json_decode((string) json_encode(V1Caller::session()->toArray()));

        self::assertSame([], OpenApiResponseValidator::schemaErrors($caller, '/components/schemas/Caller'));
        self::assertSame(['type', 'name', 'scopes'], array_keys(V1Caller::session()->toArray()));
        self::assertNotSame([], OpenApiResponseValidator::schemaErrors((object) ['type' => 'token', 'label' => 'Script', 'scopes' => []], '/components/schemas/Caller'));
    }

    public function testATokenCallerIsNamedAfterTheToken(): void
    {
        $token = new ApiToken(1, 'Script', 'not-a-real-token', ['system:read'], null, null, '2026-11-25 00:00:00', '2026-11-25 00:00:00');

        self::assertSame(['type' => 'token', 'name' => 'Script', 'scopes' => ['system:read']], V1Caller::token($token)->toArray());
    }

    public function testAReleaseCarriesItsReleaseSourceAndTheFormerSourceIsRefused(): void
    {
        $release = ['resolution' => 2160, 'qualityName' => 'Remux-2160p', 'streamingService' => null, 'releaseGroup' => null, 'edition' => null, 'proper' => false, 'repack' => false, 'version' => null, 'edited' => false];

        self::assertSame([], OpenApiResponseValidator::schemaErrors((object) (['releaseSource' => 'bluray'] + $release), '/components/schemas/FileRelease'));
        self::assertNotSame([], OpenApiResponseValidator::schemaErrors((object) (['source' => 'bluray'] + $release), '/components/schemas/FileRelease'));
    }
}
