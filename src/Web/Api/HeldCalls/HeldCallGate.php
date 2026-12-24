<?php

declare(strict_types=1);

namespace App\Web\Api\HeldCalls;

use App\Config\SettingsRegistry;
use App\Core\Background\WorkPause;
use App\Core\Background\WorkPauseReason;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Cast;
use App\Web\Api\V1\Http\ErrorCode;
use App\Web\Api\V1\Http\Problem;
use App\Web\Api\V1\Http\V1Responder;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Routing\HookRoutes;
use App\Web\Runtime\SaveDuringCompactionGate;
use App\Web\Security\PublicRouteRegistry;

/**
 * Answers a call of another app that arrives while Tabularr can take none, because a database is
 * compacted or a package replaces the program.
 *
 * - A call of a trigger is kept and answered 200, and {@see HeldCallsDuty} takes it up afterwards.
 *   Sonarr, Radarr, Lidarr, and Bazarr send a webhook once and never again, so a refusal would lose
 *   it, and Bazarr takes every other status for a failure.
 * - A change through the public API waits only for a short compaction, as
 *   {@see WorkPause::waitForCompaction()} says, and is otherwise answered 503 with `Retry-After`,
 *   which its caller, a script that needs the real answer, acts on.
 *
 * A call can arrive when the package has removed the program's files, so each worker loads what
 * keeping one takes at its start, see {@see HeldCallClasses}.
 *
 * Every other request goes on, and so does a read, a search sent as a POST included, because a
 * compaction keeps nobody from reading.
 */
final readonly class HeldCallGate
{
    /** The largest body of a call that is kept. A larger one goes on as any call does. */
    private const int BODY_MAX_BYTES = 2 * 1024 * 1024;

    /** The routes of the public API that write runtime.db as well. Every other one writes the main database alone. */
    private const string TRIGGERS = '/api/v1/triggers';

    /** @var \Closure(): array{server: array<string, mixed>, post: array<string, mixed>, headers: array<string, mixed>|null, body: string} */
    private \Closure $raw;

    /** @param null|\Closure(): array{server: array<string, mixed>, post: array<string, mixed>, headers: array<string, mixed>|null, body: string} $raw The request as PHP holds it, which a test passes. */
    public function __construct(
        private WorkPause $pause,
        private HeldCallStore $calls,
        private LoggerInterface $logger,
        ?\Closure $raw = null,
    ) {
        $this->raw = $raw ?? self::ofThisRequest(...);
    }

    /** The answer to a call that cannot be taken now, or null for a request that goes on. */
    public function answer(Request $request): ?Response
    {
        if (str_starts_with($request->getPath(), HookRoutes::TRIGGER_PREFIX) && $request->bodyBytes() <= self::BODY_MAX_BYTES) {
            return $this->pause->reason() === null ? null : $this->keep($request);
        }
        if (str_starts_with($request->getPath(), PublicRouteRegistry::BEARER_PREFIX)
            && !in_array($request->getMethod(), ['GET', 'HEAD', 'OPTIONS'], true) && !str_ends_with($request->getPath(), '/search')
            && $this->pause->reason() === WorkPauseReason::DatabaseCompaction
            && !self::isStopOfATask($request->getPath())
            && !$this->pause->takesWrites(str_starts_with($request->getPath(), self::TRIGGERS))) {
            return self::comeBack($request, SaveDuringCompactionGate::SENTENCE);
        }

        return null;
    }

    private function keep(Request $request): Response
    {
        $raw = ($this->raw)();
        if (!$this->calls->keep([...$raw, 'query' => $request->getQueryParams()])) {
            $this->logger->warning('A call of another app could not be kept until Tabularr can take it, so it was told to come back.', LogCategory::forClass(self::class));

            return self::comeBack($request, 'Tabularr can change nothing for the moment.');
        }
        $this->logger->debug('A call of another app waits until Tabularr can take it.', LogCategory::forClass(self::class));

        return V1Responder::data($request, ['held' => true, 'message' => 'Tabularr takes this call up in a moment.']);
    }

    /** Whether the call stops a task, which says for itself why it cannot, see {@see \App\Tasks\Execution\TaskLifecycleService::cancel()}. */
    private static function isStopOfATask(string $path): bool
    {
        return preg_match('#^/api/v1/jobs/[^/]+/cancel$#', $path) === 1;
    }

    private static function comeBack(Request $request, string $why): Response
    {
        return V1Responder::problem($request, new Problem(
            ErrorCode::Unavailable,
            $why . ' Send the request again after the time in Retry-After.',
            retryAfterSeconds: SettingsRegistry::API_COMPACTION_RETRY_AFTER_SECONDS,
        ));
    }

    /** @return array{server: array<string, mixed>, post: array<string, mixed>, headers: array<string, mixed>|null, body: string} */
    private static function ofThisRequest(): array
    {
        /** @var array<string, mixed> $server */
        $server = $_SERVER;
        /** @var array<string, mixed> $post */
        $post = $_POST;

        return [
            'server' => array_filter($server, static fn(mixed $value, string $name): bool => is_scalar($value) && self::describesTheCall($name), ARRAY_FILTER_USE_BOTH),
            'post' => $post,
            'headers' => function_exists('getallheaders') ? Cast::toStringKeyedArray(getallheaders()) : null,
            'body' => (string) file_get_contents('php://input', length: self::BODY_MAX_BYTES),
        ];
    }

    /** Whether a server variable says something about the call, rather than about the server's own environment. */
    private static function describesTheCall(string $name): bool
    {
        return str_starts_with($name, 'HTTP_') || str_starts_with($name, 'REMOTE_') || str_starts_with($name, 'CONTENT_')
            || str_starts_with($name, 'SERVER_') || in_array($name, ['REQUEST_METHOD', 'REQUEST_URI', 'QUERY_STRING', 'HTTPS'], true);
    }
}
