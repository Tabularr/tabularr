<?php

declare(strict_types=1);

namespace App\Web\Api;

use App\Auth\ApiCallSubject;
use App\Auth\ApiTokenService;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\ReaderMessage;
use App\Core\Net\AddressRedactor;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Tasks\Triggers\TriggerRefusalCause;
use App\Web\Http\ApiResponder;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Routing\HookRoutes;
use App\Web\Security\ApiTokenFingerprint;
use App\Web\Security\AuthPolicyFactory;
use App\Web\Security\LoginRateLimiter;

/**
 * Token authentication + scope authorization for the external HTTP API.
 *
 * It is the token-auth analog of {@see \App\Web\Security\CsrfService}. Every
 * `/api/v1/*` endpoint calls {@see authenticate()} first, as a browser endpoint calls
 * CsrfService::validateRequest(). The guard reads the standard
 * `Authorization: Bearer <token>` header, verifies it through {@see ApiTokenService},
 * and confirms the token holds the scope the endpoint requires. A narrowly-scoped Basic
 * fallback supports integrations that cannot send a Bearer header. A query-string token
 * is refused everywhere.
 *
 * It is also where a rejected token is counted, by its address and by its keyed fingerprint,
 * and where every rejection is logged. Both
 * belong here rather than in a controller for the reason the check itself does: this is
 * where all three token-authenticated surfaces meet, and a controller would cover one.
 * The log line names the address and the route and never the presented value, which is
 * still a secret somewhere even when it is not one here.
 */
class ApiAuthGuard
{
    /** The answer to a request that presented no token. */
    public const string MISSING_TOKEN = 'Missing API token.';

    /** The answer to a token that no stored token matches. */
    public const string INVALID_TOKEN = 'Invalid, revoked, or expired API token.';

    /** The answer to a request that carried its token only in the query string. */
    public const string QUERY_TOKEN = 'API token sent in the URL.';

    /** What a caller that sent `?token=` is told to do instead, in its answer and the log. */
    public const string QUERY_TOKEN_ADVICE = 'A token in the URL is never read. Send it as a Bearer header, or as the password with the username token.';

    public function __construct(
        private readonly ApiTokenService   $apiTokenService,
        private readonly ResultHandler     $resultHandler,
        private readonly LoginRateLimiter  $loginRateLimiter,
        private readonly AuthPolicyFactory $authPolicyFactory,
        private readonly ApiTokenFingerprint $fingerprint,
        private readonly LoggerInterface   $logger,
    ) {}

    /**
     * Authenticate the request and require a specific scope.
     *
     * Returns an {@see ApiAuthResult} the caller maps to an HTTP response. It never
     * throws, and an unknown token, a revoked one and an expired one all answer a flat
     * 401, so the result does not say which it was.
     *
     * A token in the query string is never read, on any route, because a sender stores
     * that URL and a proxy logs it. Such a request answers 401 and its log line says why.
     *
     * @param bool $allowBasicToken When true, `Authorization: Basic` is accepted when its
     *                              username is exactly `token`, and the password is the API token.
     *                              Only the trigger endpoint uses it, for the Servarr apps' and
     *                              Bazarr's webhooks.
     * @param (\Closure(): ApiCallSubject)|null $subject What the call asked for, which the guard
     *                              asks only after it refused the token and keeps beside the
     *                              failure for the lock warning. Without it the path decides,
     *                              see {@see subjectOf()}.
     */
    public function authenticate(
        Request $request,
        string $requiredScope,
        bool $allowBasicToken = false,
        ?\Closure $subject = null,
    ): ApiAuthResult {
        // Resolved once. It is read from the server parameters through the trusted-proxy
        // rules, and the throttle and the log line must name the same address.
        $clientIp = $this->clientIp();

        $bearer = $request->bearerToken();
        if ($bearer === '' && $allowBasicToken) {
            $bearer = self::basicToken($request);
        }
        if ($bearer === '' && trim($request->getStringQuery('token')) !== '') {
            // Not counted, like a missing token: nothing was checked, so nothing was guessed.
            return ApiAuthResult::unauthenticated(self::QUERY_TOKEN);
        }
        if ($bearer === '') {
            // Nothing was presented, so nothing was guessed. A caller that has not wired
            // its header up yet is a configuration mistake rather than an attempt, and
            // counting it would let one misconfigured integration throttle the address
            // every other caller behind the same proxy shares.
            return ApiAuthResult::unauthenticated(self::MISSING_TOKEN);
        }

        // Counted by the token's keyed fingerprint as well as by the address, so a stale token in
        // an old script locks only itself and the good callers at its address go on.
        $tokenBucket = $this->fingerprint->bucketOf($bearer);
        $throttleResult = $this->loginRateLimiter->checkApiToken($clientIp, $tokenBucket);
        $throttleResult->log($this->resultHandler, __METHOD__);
        if ($throttleResult->isFailure()) {
            // Checked before the lookup, so the throttle is not itself a way to time which
            // tokens exist, and so a caller under the rail costs no database read.
            return ApiAuthResult::throttled(
                ReaderMessage::of($throttleResult),
                $this->loginRateLimiter->apiTokenRetryAfterSeconds(),
            );
        }

        $verifyResult = $this->apiTokenService->verify($bearer)->log($this->resultHandler, __METHOD__);
        if ($verifyResult->isFailure()) {
            $this->loginRateLimiter->recordApiTokenFailure($clientIp, $subject !== null ? $subject() : self::subjectOf($request), $tokenBucket);
            return ApiAuthResult::unauthenticated(self::INVALID_TOKEN);
        }

        $this->loginRateLimiter->recordApiTokenSuccess($tokenBucket);

        $token = $verifyResult->getValue();
        if (!$token->hasScope($requiredScope)) {
            return ApiAuthResult::forbidden($token, 'API token lacks the required scope: ' . $requiredScope . '.');
        }

        // The token proves who is calling, so the body is read past the signed-out limit.
        $request->acceptBody();

        return ApiAuthResult::success($token);
    }

    /**
     * Whether the request carries a token the API accepts, in the header {@see authenticate()} reads.
     *
     * That is `Authorization: Bearer`, or Basic with the username `token` under the hooks. The
     * throttle is asked first and a wrong token counts, so this is no faster to guess with than
     * the API itself. {@see \App\Web\Security\HostNameGuard} asks it for a name it does not know.
     */
    public function carriesAValidToken(Request $request): bool
    {
        $presented = $request->bearerToken();
        if ($presented === '' && str_starts_with($request->getPath(), HookRoutes::PREFIX)) {
            $presented = self::basicToken($request);
        }
        if ($presented === '') {
            return false;
        }

        $clientIp = $this->clientIp();
        $tokenBucket = $this->fingerprint->bucketOf($presented);
        if ($this->loginRateLimiter->checkApiToken($clientIp, $tokenBucket)->log($this->resultHandler, __METHOD__)->isFailure()) {
            return false;
        }
        if ($this->apiTokenService->verify($presented)->log($this->resultHandler, __METHOD__)->isFailure()) {
            $this->loginRateLimiter->recordApiTokenFailure($clientIp, self::subjectOf($request), $tokenBucket);

            return false;
        }

        return true;
    }

    /**
     * Log the refusal and build the response it becomes.
     *
     * Every refused request passes through here, so there is one line per refusal whichever
     * controller asked. The line names the address, the method and the route, which is what
     * an operator reading a burst of them needs, and it carries no part of the presented
     * token.
     *
     * The response is built here rather than in each controller because a 429 that forgot
     * `Retry-After` tells a caller to stop without telling it for how long, and three copies
     * of that header is three chances to leave one out. No challenge header is sent with any
     * status: `WWW-Authenticate` on a 429 would invite the client to retry immediately,
     * which is the opposite of what the status says, and on a 401 it would prompt a browser
     * for credentials this API does not take.
     */
    public function denyResponse(Request $request, ApiAuthResult $auth): Response
    {
        $this->logger->warning($this->refusalLine($request, $auth), LogCategory::forClass(self::class));

        $response = ApiResponder::error($auth->error, $auth->status, $auth->errorCode);
        if ($auth->retryAfterSeconds > 0) {
            $response = $response->withHeader('Retry-After', (string) $auth->retryAfterSeconds);
        }

        return $response;
    }

    /**
     * Writes the one warning line every refused token request gets.
     *
     * The line names the address, the method and the route, and never the presented token.
     * An advice sentence a caller knows goes at its end, after the part a blocklist reads.
     */
    public function logRefusal(Request $request, ApiAuthResult $auth, string $advice = ''): void
    {
        $line = $this->refusalLine($request, $auth);
        $this->logger->warning($advice === '' ? $line : $line . ' ' . $advice, LogCategory::forClass(self::class));
    }

    /**
     * Why a request without a usable token was refused, as one sentence for a person.
     *
     * The Triggers page shows it beside a trigger's refused request, so it names the cause
     * and never the presented token.
     */
    public static function refusalReason(ApiAuthResult $auth): string
    {
        return match ($auth->error) {
            self::MISSING_TOKEN => 'The request carried no API token.',
            self::INVALID_TOKEN => 'The API token is invalid, revoked, or expired.',
            self::QUERY_TOKEN => 'The API token was sent in the URL, where it is never read.',
            default => $auth->error,
        };
    }

    /**
     * What a call asked for, read from its path alone: a trigger's address, the address that
     * Bazarr's Test button calls, another webhook, or the API. Only the trigger controller can
     * tell a trigger address that names no trigger, so it passes its own answer instead.
     */
    public static function subjectOf(Request $request): ApiCallSubject
    {
        $path = $request->getPath();

        return match (true) {
            str_starts_with($path, HookRoutes::PREFIX . 'triggers/') => ApiCallSubject::Trigger,
            $path === HookRoutes::STATS_PATH => ApiCallSubject::BazarrTest,
            str_starts_with($path, HookRoutes::PREFIX) => ApiCallSubject::Hook,
            default => ApiCallSubject::Api,
        };
    }

    /** {@see refusalReason()} as the cause the health list counts. */
    public static function refusalCause(ApiAuthResult $auth): TriggerRefusalCause
    {
        return match ($auth->error) {
            self::MISSING_TOKEN => TriggerRefusalCause::NoToken,
            self::QUERY_TOKEN => TriggerRefusalCause::UrlToken,
            default => TriggerRefusalCause::BadToken,
        };
    }

    /** The refusal line {@see logRefusal()} and {@see denyResponse()} write. */
    private function refusalLine(Request $request, ApiAuthResult $auth): string
    {
        $clientIp = $this->clientIp();
        $reason = match ($auth->error) {
            self::MISSING_TOKEN => 'no API token was sent.',
            self::INVALID_TOKEN => 'the API token is invalid, revoked, or expired.',
            self::QUERY_TOKEN => self::QUERY_TOKEN_ADVICE,
            default => $auth->error,
        };
        if ($auth->status === 401 && $auth->error === self::MISSING_TOKEN && $request->getPath() === HookRoutes::STATS_PATH) {
            $reason .= " Save Bazarr's webhook settings before pressing Test.";
        }

        // The phrase keeps the address whole in the log, so a blocklist can read it.
        return sprintf(
            AddressRedactor::API_TOKEN_REFUSED_FROM . '%s: %d %s for %s %s: %s',
            $clientIp !== '' ? $clientIp : 'an unknown address',
            $auth->status,
            $auth->errorCode,
            $request->getMethod(),
            self::routeOf($request),
            $reason,
        );
    }

    /**
     * The request's path with each part its caller chose as the route's own placeholder, so the
     * refusals of one route are one line. A part of digits stays, because it names the trigger and
     * {@see \App\Core\Events\EventEntry::matchKey()} leaves digits out.
     *
     * {@see Request::getPath()} holds no query string, so a refused `?token=` cannot arrive in it.
     */
    private static function routeOf(Request $request): string
    {
        $segments = explode('/', rtrim($request->getPath(), '/'));
        $last = count($segments) - 1;
        // From the right, where a route's parts follow its fixed ones.
        foreach (array_reverse($request->getRouteParams()) as $name => $value) {
            $text = Cast::toString($value);
            while ($last > 0 && $segments[$last] !== $text) {
                $last--;
            }
            if ($last > 0 && !ctype_digit($text)) {
                $segments[$last] = '{' . $name . '}';
            }
            $last--;
        }

        return implode('/', $segments);
    }

    /** The address the throttle counts and the log names, '' when it cannot be resolved. */
    private function clientIp(): string
    {
        return $this->authPolicyFactory->clientAddress($this->authPolicyFactory->current())->ip;
    }

    /**
     * Pull the API token from `Authorization: Basic`, where the username must be
     * the literal `token` and the password is the credential. The username gate keeps this
     * integration-only fallback distinct from the app's browser login credentials.
     */
    public static function basicToken(Request $request): string
    {
        $header = trim((string) $request->getHeader('Authorization', ''));
        if (preg_match('/^Basic\s+([^\s]+)$/i', $header, $matches) !== 1) {
            return '';
        }

        $decoded = base64_decode($matches[1], strict: true);
        if ($decoded === false || !str_contains($decoded, ':')) {
            return '';
        }

        [$username, $token] = explode(':', $decoded, 2);
        if ($username !== 'token') {
            return '';
        }

        return trim($token);
    }
}
