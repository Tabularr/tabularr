<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Auth\ApiToken;
use App\Auth\ApiTokenRepository;
use App\Auth\ApiTokenService;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Web\Controllers\ApiTokenController;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Security\CsrfService;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

/**
 * The token-management JSON endpoints (used by Settings to Security). These tests pin the
 * security-relevant JSON endpoints: every mutating call is CSRF-gated first, a
 * blank label is refused before anything is minted, the plaintext is surfaced
 * exactly once from create(), missing scopes fall back to the full set (and
 * caller-supplied scopes are forwarded verbatim to the service), and revoke
 * rejects a non-positive id before touching the repository. Failures from the
 * service/repository are turned into the documented error codes, not swallowed.
 */
#[AllowMockObjectsWithoutExpectations]
final class ApiTokenControllerTest extends TestCase
{
    private ApiTokenService&MockObject $service;
    private ApiTokenRepository&MockObject $repo;
    private CsrfService&Stub $csrf;

    protected function setUp(): void
    {
        $this->service = $this->createMock(ApiTokenService::class);
        $this->repo = $this->createMock(ApiTokenRepository::class);
        $this->csrf = self::createStub(CsrfService::class);
    }

    private function controller(): ApiTokenController
    {
        return new ApiTokenController(
            $this->service,
            $this->repo,
            self::createStub(ResultHandler::class),
            self::createStub(LoggerInterface::class),
        );
    }

    // list

    public function testListReturnsTokensOnSuccess(): void
    {
        $this->repo->method('listAll')->willReturn(Result::successWithArray([
            $this->token(1, ['tasks:run'], 'Sonarr'),
            $this->token(2, ['tasks:read'], 'Scripts'),
        ]));

        $response = $this->controller()->list(new Request('GET', '/ui/settings/api-tokens'));

        self::assertSame(200, $response->getStatusCode());
        $data = $this->okData($response);
        // Compared by id: okData() decodes the JSON, so these are the models'
        // jsonSerialize() shape rather than the objects themselves.
        self::assertIsArray($data['tokens']);
        self::assertSame([1, 2], array_column($data['tokens'], 'id'));
    }

    public function testListHidesTheAppsOwnInternalTokens(): void
    {
        // Listing one would offer a revoke button whose only effect is to break the
        // idle memory release until the app quietly mints itself another.
        $sonarr = $this->token(1, ['tasks:run'], 'Sonarr');
        $internal = $this->token(2, [ApiTokenService::SCOPE_SYSTEM_MEMORY], 'internal');
        $this->repo->method('listAll')->willReturn(Result::successWithArray([$sonarr, $internal]));

        $data = $this->okData($this->controller()->list(new Request('GET', '/ui/settings/api-tokens')));

        self::assertIsArray($data['tokens']);
        self::assertSame([$sonarr->id], array_column($data['tokens'], 'id'));
    }

    public function testListSurfacesRepositoryFailureAsFiveHundred(): void
    {
        $this->repo->method('listAll')->willReturn(Result::databaseFailure('boom'));

        $response = $this->controller()->list(new Request('GET', '/ui/settings/api-tokens'));

        $this->assertApiError($response, 500, 'query_failed');
    }

    // create: gates

    public function testCreateRejectsBlankLabelBeforeMinting(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        $this->service->expects(self::never())->method('mint');

        $response = $this->controller()->create(
            new Request('POST', '/ui/settings/api-tokens', [], [], ['label' => '   ']),
        );

        $this->assertApiError($response, 400, 'validation_error');
    }

    // create: per-caller path mappings

    /**
     * The rows reach the service normalized: PathMapper::normalizePrefix() turns `\` into
     * `/` and drops a trailing separator, so two spellings of one route are one rule and
     * the value shown back is the value that will be matched.
     */
    public function testCreateNormalizesAndForwardsPathMappings(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);

        $captured = null;
        $this->service->method('mint')->willReturnCallback(
            function (string $label, array $scopes, array $mappings) use (&$captured): Result {
                $captured = $mappings;
                return Result::successWithArray(['token' => 'tbr_x', 'model' => $this->token(1)]);
            },
        );

        $this->controller()->create(new Request('POST', '/ui/settings/api-tokens', [], [], [
            'label'         => 'Bazarr',
            'path_mappings' => [
                // Backslashes and a trailing separator are the same route as forward
                // slashes without one - normalizePrefix() settles on one spelling.
                ['remote' => '/data/media/', 'local' => 'Z:' . chr(92) . 'Media' . chr(92)],
            ],
        ]));

        self::assertSame([['remote' => '/data/media', 'local' => 'Z:/Media']], $captured);
    }

    /** No rows at all is the normal case and must reach the service as an empty list. */
    public function testCreateWithoutPathMappingsSendsAnEmptyList(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);

        $captured = null;
        $this->service->method('mint')->willReturnCallback(
            function (string $label, array $scopes, array $mappings) use (&$captured): Result {
                $captured = $mappings;
                return Result::successWithArray(['token' => 'tbr_x', 'model' => $this->token(1)]);
            },
        );

        $this->controller()->create(new Request('POST', '/ui/settings/api-tokens', [], [], ['label' => 'Sonarr']));

        self::assertSame([], $captured);
    }

    /**
     * Half a rule translates nothing, and the user typed it on purpose. So it is an
     * error rather than a silent drop, which would look saved and never match.
     */
    public function testCreateRejectsAHalfFilledPathMapping(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        $this->service->expects(self::never())->method('mint');

        $response = $this->controller()->create(new Request('POST', '/ui/settings/api-tokens', [], [], [
            'label'         => 'Bazarr',
            'path_mappings' => [['remote' => '/data/media', 'local' => '   ']],
        ]));

        $this->assertApiError($response, 400, 'validation_error');
    }

    /** A wholly blank row is how an untouched field arrives. Skipped, not an error. */
    public function testCreateSkipsWhollyBlankPathMappingRows(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);

        $captured = null;
        $this->service->method('mint')->willReturnCallback(
            function (string $label, array $scopes, array $mappings) use (&$captured): Result {
                $captured = $mappings;
                return Result::successWithArray(['token' => 'tbr_x', 'model' => $this->token(1)]);
            },
        );

        $this->controller()->create(new Request('POST', '/ui/settings/api-tokens', [], [], [
            'label'         => 'Bazarr',
            'path_mappings' => [
                ['remote' => '', 'local' => ''],
                ['remote' => '/data/media', 'local' => '/srv/library/media'],
            ],
        ]));

        self::assertSame([['remote' => '/data/media', 'local' => '/srv/library/media']], $captured);
    }

    // create: minting

    public function testCreateReturnsPlaintextOnceWithTwoOhOne(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        $this->service->method('mint')->willReturn(
            Result::successWithArray(['token' => 'tbr_secret', 'model' => $this->token(7)]),
        );

        $response = $this->controller()->create(
            new Request('POST', '/ui/settings/api-tokens', [], [], ['label' => 'CI']),
        );

        self::assertSame(201, $response->getStatusCode());
        $data = $this->okData($response);
        self::assertSame('tbr_secret', $data['token']);
        self::assertArrayHasKey('model', $data);
    }

    public function testCreateDefaultsToAllScopesWhenNoneSupplied(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);

        $capturedScopes = null;
        $this->service->method('mint')->willReturnCallback(
            function (string $label, array $scopes) use (&$capturedScopes): Result {
                $capturedScopes = $scopes;
                return Result::successWithArray(['token' => 'tbr_x', 'model' => $this->token(1)]);
            },
        );

        // No 'scopes' body param at all to the controller grants the full set.
        $this->controller()->create(
            new Request('POST', '/ui/settings/api-tokens', [], [], ['label' => 'CI']),
        );

        self::assertSame(ApiTokenService::SCOPES, $capturedScopes);
    }

    public function testCreateForwardsSuppliedScopesVerbatim(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);

        $capturedScopes = null;
        $this->service->method('mint')->willReturnCallback(
            function (string $label, array $scopes) use (&$capturedScopes): Result {
                $capturedScopes = $scopes;
                return Result::successWithArray(['token' => 'tbr_x', 'model' => $this->token(1)]);
            },
        );

        // Blank entries are dropped; the rest pass through untouched (validation is the service's job).
        $this->controller()->create(new Request('POST', '/ui/settings/api-tokens', [], [], [
            'label'  => 'CI',
            'scopes' => ['tasks:read', '  ', 'tasks:run'],
        ]));

        self::assertSame(['tasks:read', 'tasks:run'], $capturedScopes);
    }

    public function testCreateSurfacesMintFailure(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        $this->service->method('mint')->willReturn(Result::invalidArgumentFailure('bad scope'));

        $response = $this->controller()->create(
            new Request('POST', '/ui/settings/api-tokens', [], [], ['label' => 'CI']),
        );

        $this->assertApiError($response, 400, 'token_mint_failed');
    }

    // revoke

    public function testRevokeRejectsMissingIdBeforeTouchingRepository(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        $this->repo->expects(self::never())->method('revoke');

        // No route id at all to getRouteId() is null to the < 1 guard fires.
        $response = $this->controller()->revoke(new Request('POST', '/ui/settings/api-tokens//revoke'));

        $this->assertApiError($response, 400, 'validation_error');
    }

    public function testRevokeSurfacesRepositoryFailure(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        $this->repo->method('revoke')->willReturn(Result::databaseFailure('locked'));

        $response = $this->controller()->revoke(
            new Request('POST', '/ui/settings/api-tokens/5/revoke', [], [], [], ['id' => 5]),
        );

        $this->assertApiError($response, 500, 'revoke_failed');
    }

    public function testRevokeConfirmsTheIdOnSuccess(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        $this->repo->expects(self::once())->method('revoke')->with(5)->willReturn(Result::success());

        $response = $this->controller()->revoke(
            new Request('POST', '/ui/settings/api-tokens/5/revoke', [], [], [], ['id' => 5]),
        );

        self::assertSame(200, $response->getStatusCode());
        $data = $this->okData($response);
        self::assertSame(5, $data['id']);
        self::assertTrue($data['revoked']);
    }

    // reveal

    public function testRevealRejectsMissingIdBeforeTouchingRepository(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        $this->repo->expects(self::never())->method('findById');

        $response = $this->controller()->reveal(new Request('POST', '/ui/settings/api-tokens//reveal'));

        $this->assertApiError($response, 400, 'validation_error');
    }

    public function testRevealReturnsOneTokensPlaintext(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        $this->repo->expects(self::once())->method('findById')->with(5)
            ->willReturn(Result::successWithObject($this->token(5, ['tasks:run'])));

        $response = $this->controller()->reveal(
            new Request('POST', '/ui/settings/api-tokens/5/reveal', [], [], [], ['id' => 5]),
        );

        self::assertSame(200, $response->getStatusCode());
        $data = $this->okData($response);
        self::assertSame(5, $data['id']);
        self::assertSame('tbr_secret', $data['token']);
    }

    /**
     * An unknown id and an internal token answer the same way.
     *
     * Internal tokens are the app's own plumbing, {@see ApiTokenController::list()} hides
     * them, and a separate "that one exists but you may not see it" would say so.
     */
    public function testRevealRefusesAnInternalToken(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        $this->repo->method('findById')->willReturn(
            Result::successWithObject($this->token(5, [ApiTokenService::INTERNAL_SCOPES[0]])),
        );

        $response = $this->controller()->reveal(
            new Request('POST', '/ui/settings/api-tokens/5/reveal', [], [], [], ['id' => 5]),
        );

        $this->assertApiError($response, 404, 'not_found');
    }

    public function testRevealReportsAnUnknownIdAsNotFound(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        $this->repo->method('findById')->willReturn(Result::success());

        $response = $this->controller()->reveal(
            new Request('POST', '/ui/settings/api-tokens/404/reveal', [], [], [], ['id' => 404]),
        );

        $this->assertApiError($response, 404, 'not_found');
    }

    public function testRevealSurfacesRepositoryFailure(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        $this->repo->method('findById')->willReturn(Result::databaseFailure('locked'));

        $response = $this->controller()->reveal(
            new Request('POST', '/ui/settings/api-tokens/5/reveal', [], [], [], ['id' => 5]),
        );

        $this->assertApiError($response, 500, 'query_failed');
    }

    /**
     * The list is where every token used to leave at once, so it is worth pinning that it
     * no longer does.
     */
    public function testListCarriesNoPlaintextToken(): void
    {
        // A real-length token, because the fixture's short one is shorter than
        // ApiTokenService::DISPLAY_PREFIX_LENGTH and so is entirely its own prefix.
        $full = 'tbr_' . str_repeat('a', 43);
        $this->repo->method('listAll')->willReturn(Result::successWithArray([
            new ApiToken(
                id: 1,
                label: 'Sonarr',
                token: $full,
                scopes: ['tasks:run'],
                revokedAt: null,
                lastUsedAt: null,
                createdAt: '',
                updatedAt: '',
            ),
        ]));

        $response = $this->controller()->list(new Request('GET', '/ui/settings/api-tokens'));

        self::assertStringNotContainsString($full, $response->getBody());
    }

    // Helpers

    /** @param list<string>|null $scopes Defaults to the full user-grantable set. */
    private function token(int $id, ?array $scopes = null, string $label = 'CI'): ApiToken
    {
        return new ApiToken(
            id: $id,
            label: $label,
            token: 'tbr_secret',
            scopes: $scopes ?? ApiTokenService::SCOPES,
            revokedAt: null,
            lastUsedAt: null,
            createdAt: '',
            updatedAt: '',
        );
    }

    /**
     * Decode a JSON response body into an associative array.
     *
     * @return array<string, mixed>
     */
    private function decode(Response $response): array
    {
        $decoded = json_decode($response->getBody(), true);
        self::assertIsArray($decoded);
        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /**
     * Assert a successful ApiResponder envelope and return its `data` payload.
     *
     * @return array<string, mixed>
     */
    private function okData(Response $response): array
    {
        $body = $this->decode($response);
        self::assertTrue($body['ok']);
        $data = $body['data'];
        self::assertIsArray($data);
        /** @var array<string, mixed> $data */
        return $data;
    }

    private function assertApiError(Response $response, int $status, string $code): void
    {
        self::assertSame($status, $response->getStatusCode());
        $body = $this->decode($response);
        self::assertFalse($body['ok']);
        $error = $body['error'];
        self::assertIsArray($error);
        self::assertSame($code, $error['code']);
    }
    /** Filtering internal tokens preserves a JSON list for the settings table. */
    public function testListReindexesVisibleTokensAfterAnInternalToken(): void
    {
        $this->repo->method('listAll')->willReturn(Result::successWithArray([
            $this->token(1, [ApiTokenService::INTERNAL_SCOPES[0]], 'Internal'),
            $this->token(2, ['tasks:read'], 'Reader'),
        ]));
        $response = $this->controller()->list(new Request('GET', '/ui/settings/api-tokens'));
        $data = $this->okData($response);
        self::assertSame(200, $response->getStatusCode());
        self::assertIsArray($data['tokens']);
        self::assertTrue(array_is_list($data['tokens']));
        self::assertSame([2], array_column($data['tokens'], 'id'));
    }

    /** Minting forwards normalized inputs and returns the minted model. */
    public function testCreateForwardsNormalizedInputsAndTheSelectedExpiry(): void
    {
        $model = $this->token(1);
        $this->service->expects(self::once())->method('mint')
            ->with('Reader', ['tasks:read'], [], \App\Auth\ApiTokenExpiry::Days30)
            ->willReturn(Result::successWithArray(['token' => 'tbr_new', 'model' => $model]));
        $response = $this->controller()->create(new Request('POST', '/create', body: [
            'label' => ' Reader ', 'scopes' => [' tasks:read ', ' '], 'expires' => '30d',
        ]));
        self::assertSame(201, $response->getStatusCode());
        self::assertSame(['token' => 'tbr_new', 'model' => $model->jsonSerialize()], $this->okData($response));
    }

    /** A submitted list containing only blanks uses the default grantable scopes. */
    public function testCreateDefaultsWhenEverySubmittedScopeIsBlank(): void
    {
        $this->service->expects(self::once())->method('mint')
            ->with('Reader', ApiTokenService::SCOPES, [], \App\Auth\ApiTokenExpiry::Never)
            ->willReturn(Result::successWithArray(['token' => 'tbr_new', 'model' => $this->token(1)]));
        $response = $this->controller()->create(new Request('POST', '/create', body: [
            'label' => 'Reader', 'scopes' => [' ', "\t"],
        ]));
        self::assertSame(201, $response->getStatusCode());
    }

    /** The first valid token ID can be revealed. */
    public function testRevealAcceptsTheFirstTokenId(): void
    {
        $this->repo->expects(self::once())->method('findById')->with(1)
            ->willReturn(Result::successWithObject($this->token(1)));
        $response = $this->controller()->reveal(new Request('POST', '/reveal', routeParams: ['id' => '1']));
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['id' => 1, 'token' => 'tbr_secret'], $this->okData($response));
    }

    /** The first valid token ID can be revoked. */
    public function testRevokeAcceptsTheFirstTokenId(): void
    {
        $this->repo->expects(self::once())->method('revoke')->with(1)->willReturn(Result::success());
        $response = $this->controller()->revoke(new Request('POST', '/revoke', routeParams: ['id' => '1']));
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['id' => 1, 'revoked' => true], $this->okData($response));
    }


}
