<?php

declare(strict_types=1);

namespace App\Web\Api\V1\Idempotency;

use App\Core\Utils\Json;
use App\Core\Utils\ResultHandler;
use App\Web\Api\V1\Http\ErrorCode;
use App\Web\Api\V1\Http\Problem;
use App\Web\Api\V1\Http\V1Responder;
use App\Web\Api\V1\V1Caller;
use App\Web\Http\Request;
use App\Web\Http\Response;

/**
 * Runs a v1 write once per `Idempotency-Key`, so a script that retries after a lost answer
 * gets the first answer again rather than a second job or a second tag.
 *
 * A key belongs to its caller: a token, or the browser session. A request without the
 * header runs as it always does. A success is stored and replayed for a day. A refusal frees
 * the key, so the caller can fix the request and send it with the same key. A key sent again
 * with another method, path or body is refused, and so is a key whose first request is still
 * running.
 */
final class IdempotentRequests
{
    public const string HEADER = 'Idempotency-Key';

    public const int MAX_KEY_LENGTH = 255;

    /** The headers a stored answer keeps. The request id is the replaying request's own. */
    private const array KEPT_HEADERS = ['Content-Type', 'Location'];

    public function __construct(
        private readonly IdempotencyStore $store,
        private readonly ResultHandler $resultHandler,
    ) {}

    /** @param \Closure(): Response $handle */
    public function run(Request $request, V1Caller $caller, \Closure $handle): Response
    {
        $sent = $request->getHeader(self::HEADER);
        if ($sent === null) {
            return $handle();
        }
        $key = self::keyFrom($sent);
        if ($key === null) {
            return V1Responder::problem($request, new Problem(
                ErrorCode::BadRequest,
                sprintf('Idempotency-Key is 1 to %d visible ASCII characters.', self::MAX_KEY_LENGTH),
            ));
        }
        $owner = $caller->token === null ? V1Caller::KIND_SESSION : V1Caller::KIND_TOKEN . ':' . $caller->token->id;
        $fingerprint = self::fingerprint($request);

        $claim = $this->store->claim($owner, $key, $fingerprint, time())->log($this->resultHandler, __METHOD__);
        if ($claim->isInvalidArgumentFailure()) {
            return V1Responder::problem($request, new Problem(ErrorCode::IdempotencyKeyInUse, 'Other requests with this Idempotency-Key are running.', [], 1));
        }
        if ($claim->isFailure()) {
            return V1Responder::problem($request, new Problem(ErrorCode::InternalError, 'The Idempotency-Key could not be checked. The log names the request ID.'));
        }
        $earlier = $claim->getValue();
        if ($earlier !== null) {
            return self::answerAgain($request, $earlier, $fingerprint);
        }

        $response = $handle();
        $status = $response->getStatusCode();
        if ($status >= 200 && $status < 300) {
            $this->store->answer($owner, $key, $status, self::keptHeaders($response), $response->getBody())->log($this->resultHandler, __METHOD__);
        } else {
            $this->store->release($owner, $key)->log($this->resultHandler, __METHOD__);
        }

        return $response;
    }

    /** The answer for a key an earlier request took: its stored answer, or the refusal. */
    private static function answerAgain(Request $request, IdempotencyRecord $earlier, string $fingerprint): Response
    {
        if (!hash_equals($earlier->fingerprint, $fingerprint)) {
            return V1Responder::problem($request, new Problem(
                ErrorCode::IdempotencyKeyReused,
                'This Idempotency-Key was sent with another request. Send a new key for a new request.',
            ));
        }
        if (!$earlier->isAnswered()) {
            return V1Responder::problem($request, new Problem(
                ErrorCode::IdempotencyKeyInUse,
                'The first request with this Idempotency-Key is still running.',
                [],
                1,
            ));
        }

        return V1Responder::replay($request, (int) $earlier->status, $earlier->headers, $earlier->body);
    }

    /**
     * The key in the header, bare or as the quoted string the IETF draft writes, or null when
     * it is empty, too long or holds a character outside visible ASCII.
     */
    public static function keyFrom(string $header): ?string
    {
        $key = trim($header);
        if (strlen($key) >= 2 && str_starts_with($key, '"') && str_ends_with($key, '"')) {
            $key = substr($key, 1, -1);
        }

        return preg_match('/^[\x20-\x7E]{1,' . self::MAX_KEY_LENGTH . '}$/', $key) === 1 && trim($key) === $key ? $key : null;
    }

    /**
     * What makes two requests the same request: the method, the path and the decoded body.
     * An object's members are compared in any order, as JSON reads them.
     */
    public static function fingerprint(Request $request): string
    {
        return hash('sha256', $request->getMethod() . "\n" . $request->getPath() . "\n" . Json::encodeValue(self::canonical($request->getBodyParams())));
    }

    /** The value with every object's members sorted by name, and every list kept in order. */
    private static function canonical(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        $value = array_map(self::canonical(...), $value);
        if (!array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return $value;
    }

    /** @return array<string, string> */
    private static function keptHeaders(Response $response): array
    {
        return array_intersect_key($response->getHeaders(), array_flip(self::KEPT_HEADERS));
    }
}
