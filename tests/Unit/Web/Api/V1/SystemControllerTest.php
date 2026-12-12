<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Api\V1;

use App\Auth\ApiToken;
use App\Auth\ApiTokenService;
use App\Core\Health\HealthIssue;
use App\Core\Health\HealthSeverity;
use App\Core\Health\SystemHealthService;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Web\Api\ApiAuthGuard;
use App\Web\Api\ApiAuthResult;
use App\Web\Api\V1\Controllers\SystemController;
use App\Web\Api\V1\V1Auth;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Services\SystemSummaryReader;
use PHPUnit\Framework\TestCase;
use Tests\Support\InMemoryNoticeRepository;
use Tests\Support\StubHealthCheck;
use Tests\Support\Web\OpenApiResponseValidator;

/**
 * `GET /api/v1/system/status` answers the build and the caller, `GET /api/v1/system/health` the
 * issues Settings, Status lists, `GET /api/v1/system/summary` refuses as the others do, and
 * every answer, refusals included, matches its schema in `api/openapi.yaml`.
 */
final class SystemControllerTest extends TestCase
{
    public function testTheSessionHoldsEveryScope(): void
    {
        $response = $this->callStatus(new Request('GET', '/api/v1/system/status'), null);

        self::assertSame(200, $response->getStatusCode());
        $caller = $this->data($response)['caller'];
        self::assertSame(['type' => 'session', 'name' => '', 'scopes' => ApiTokenService::SCOPES], $caller);
        OpenApiResponseValidator::assertMatches($response, '/system/status', 'GET');
    }

    public function testATokenIsNamedWithItsScopes(): void
    {
        $token = new ApiToken(3, 'Dashboard', 'tbr_dashboard', ['system:read', 'library:read'], null, null, '', '');

        $response = $this->callStatus($this->tokenRequest(), ApiAuthResult::success($token));

        self::assertSame(200, $response->getStatusCode());
        $data = $this->data($response);
        self::assertSame(['type' => 'token', 'name' => 'Dashboard', 'scopes' => ['system:read', 'library:read']], $data['caller']);
        self::assertSame(['version' => 'v1', 'stability' => SystemController::STABILITY], $data['api']);
        self::assertIsString($data['time']);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $data['time']);
        OpenApiResponseValidator::assertMatches($response, '/system/status', 'GET');
    }

    public function testATokenWithoutTheScopeIsForbidden(): void
    {
        $token = new ApiToken(3, 'Sonarr', 'tbr_sonarr', ['tasks:run'], null, null, '', '');

        $response = $this->callStatus($this->tokenRequest(), ApiAuthResult::forbidden($token, 'lacks system:read'));

        self::assertSame(403, $response->getStatusCode());
        self::assertSame('forbidden', $this->problem($response)['code']);
        OpenApiResponseValidator::assertMatches($response, '/system/status', 'GET');
    }

    public function testAnUnknownTokenIsUnauthenticated(): void
    {
        $request = $this->tokenRequest();

        $response = $this->callStatus($request, ApiAuthResult::unauthenticated(ApiAuthGuard::INVALID_TOKEN));

        self::assertSame(401, $response->getStatusCode());
        $problem = $this->problem($response);
        self::assertSame('unauthenticated', $problem['code']);
        self::assertSame($request->requestId(), $problem['requestId']);
        self::assertSame($request->requestId(), $response->getHeaders()['X-Request-Id']);
        OpenApiResponseValidator::assertMatches($response, '/system/status', 'GET');
    }

    public function testAThrottledAddressIsToldWhenToComeBack(): void
    {
        $response = $this->callStatus($this->tokenRequest(), ApiAuthResult::throttled('Too many', 900));

        self::assertSame(429, $response->getStatusCode());
        self::assertSame('900', $response->getHeaders()['Retry-After']);
        OpenApiResponseValidator::assertMatches($response, '/system/status', 'GET');
    }

    private function tokenRequest(): Request
    {
        return new Request('GET', '/api/v1/system/status', [], ['Authorization' => 'Bearer tbr_presented']);
    }

    private function callStatus(Request $request, ?ApiAuthResult $auth): Response
    {
        $guard = self::createStub(ApiAuthGuard::class);
        if ($auth !== null) {
            $guard->method('authenticate')->willReturn($auth);
        }

        return $this->controller($guard, [])->status($request);
    }

    /** Neither read takes a query parameter, so a stray one is refused rather than ignored. */
    public function testAnUnknownParameterIsRefused(): void
    {
        $controller = $this->controller(self::createStub(ApiAuthGuard::class), []);

        $status = $controller->status(new Request('GET', '/api/v1/system/status', ['verbose' => 'true']));
        $health = $controller->health(new Request('GET', '/api/v1/system/health', ['severity' => 'error']));

        self::assertSame([400, 400], [$status->getStatusCode(), $health->getStatusCode()]);
        OpenApiResponseValidator::assertMatches($status, '/system/status', 'GET');
        OpenApiResponseValidator::assertMatches($health, '/system/health', 'GET');
    }

    public function testHealthIsOkWithNoIssue(): void
    {
        $response = $this->controller(self::createStub(ApiAuthGuard::class), [])->health(new Request('GET', '/api/v1/system/health'));

        self::assertSame(['status' => 'ok', 'issues' => []], $this->data($response));
        OpenApiResponseValidator::assertMatches($response, '/system/health', 'GET');
    }

    public function testHealthNamesTheWorstIssueFirst(): void
    {
        $issues = [
            new HealthIssue('tool.ffmpeg', HealthSeverity::Warning, 'FFmpeg is missing', 'Conversions refuse to run. Install FFmpeg.', '/settings/tools', 'Tools'),
            new HealthIssue('schema.migration_failed', HealthSeverity::Error, 'The database upgrade failed', 'Restart the app to retry it.'),
        ];
        $response = $this->controller(self::createStub(ApiAuthGuard::class), $issues)->health(new Request('GET', '/api/v1/system/health'));

        self::assertSame([
            'status' => 'error',
            'issues' => [
                ['key' => 'schema.migration_failed', 'severity' => 'error', 'title' => 'The database upgrade failed', 'message' => 'Restart the app to retry it.'],
                ['key' => 'tool.ffmpeg', 'severity' => 'warning', 'title' => 'FFmpeg is missing', 'message' => 'Conversions refuse to run. Install FFmpeg.'],
            ],
        ], $this->data($response));
        OpenApiResponseValidator::assertMatches($response, '/system/health', 'GET');
    }

    /** A reminder is listed with its own severity and leaves the status ok, because it is no problem. */
    public function testAReminderAloneLeavesTheStatusOk(): void
    {
        $issues = [new HealthIssue('security.authentication_off', HealthSeverity::Reminder, 'No password is set', 'Set a password.')];
        $response = $this->controller(self::createStub(ApiAuthGuard::class), $issues)->health(new Request('GET', '/api/v1/system/health'));

        self::assertSame([
            'status' => 'ok',
            'issues' => [['key' => 'security.authentication_off', 'severity' => 'reminder', 'title' => 'No password is set', 'message' => 'Set a password.']],
        ], $this->data($response));
        OpenApiResponseValidator::assertMatches($response, '/system/health', 'GET');
    }

    /**
     * Claims audit 2026-12-12, finding 6: a check that could not read what it looks at keeps the
     * status from reading `ok`, because nobody knows then that all is well, and a problem still
     * outranks it.
     */
    public function testACheckThatCouldNotRunIsNotOk(): void
    {
        $notChecked = HealthIssue::notChecked('connections.unavailable', 'Could not check the connections', 'the record', 'a connection stopped answering');
        $response = $this->controller(self::createStub(ApiAuthGuard::class), [$notChecked])->health(new Request('GET', '/api/v1/system/health'));

        $data = $this->data($response);
        self::assertSame('not_checked', $data['status'] ?? null);
        OpenApiResponseValidator::assertMatches($response, '/system/health', 'GET');

        $warning = new HealthIssue('tool.ffmpeg', HealthSeverity::Warning, 'FFmpeg is missing', 'Install FFmpeg.');
        $both = $this->controller(self::createStub(ApiAuthGuard::class), [$warning, $notChecked])->health(new Request('GET', '/api/v1/system/health'));
        self::assertSame('warning', $this->data($both)['status'] ?? null);
    }

    public function testTheSummaryNeedsSystemRead(): void
    {
        $guard = self::createStub(ApiAuthGuard::class);
        $token = new ApiToken(6, 'Dashboard', 'tbr_presented', ['library:read', 'tasks:read'], null, null, '', '');
        $guard->method('authenticate')->willReturn(ApiAuthResult::forbidden($token, 'lacks system:read'));

        $response = $this->controller($guard, [])->summary(new Request('GET', '/api/v1/system/summary', [], ['Authorization' => 'Bearer tbr_presented']));

        self::assertSame(403, $response->getStatusCode());
        OpenApiResponseValidator::assertMatches($response, '/system/summary', 'GET');
    }

    public function testASummaryTheDatabaseCannotServeIsAnInternalError(): void
    {
        $reader = self::createStub(SystemSummaryReader::class);
        $reader->method('read')->willReturn(Result::databaseFailure('locked'));
        $health = new SystemHealthService([], new InMemoryNoticeRepository(), new ResultHandler(self::createStub(LoggerInterface::class)));

        $response = (new SystemController(new V1Auth(self::createStub(ApiAuthGuard::class)), $health, $reader))->summary(new Request('GET', '/api/v1/system/summary'));

        self::assertSame(500, $response->getStatusCode());
        self::assertSame('internal_error', $this->problem($response)['code']);
        OpenApiResponseValidator::assertMatches($response, '/system/summary', 'GET');
    }

    public function testHealthNeedsSystemRead(): void
    {
        $guard = self::createStub(ApiAuthGuard::class);
        $token = new ApiToken(5, 'Script', 'tbr_presented', ['library:read'], null, null, '', '');
        $guard->method('authenticate')->willReturn(ApiAuthResult::forbidden($token, 'lacks system:read'));

        $response = $this->controller($guard, [])->health(new Request('GET', '/api/v1/system/health', [], ['Authorization' => 'Bearer tbr_presented']));

        self::assertSame(403, $response->getStatusCode());
        OpenApiResponseValidator::assertMatches($response, '/system/health', 'GET');
    }

    /** @param list<HealthIssue> $issues */
    private function controller(ApiAuthGuard $guard, array $issues): SystemController
    {
        $health = new SystemHealthService([new StubHealthCheck($issues)], new InMemoryNoticeRepository(), new ResultHandler(self::createStub(LoggerInterface::class)));

        return new SystemController(new V1Auth($guard), $health, self::createStub(SystemSummaryReader::class));
    }

    /** @return array<string, mixed> */
    private function data(Response $response): array
    {
        $body = json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertIsArray($body['data']);

        /** @var array<string, mixed> */
        return $body['data'];
    }

    /** @return array<string, mixed> */
    private function problem(Response $response): array
    {
        self::assertStringStartsWith('application/problem+json', $response->getHeaders()['Content-Type'] ?? '');
        $body = json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($body);

        /** @var array<string, mixed> */
        return $body;
    }
}
