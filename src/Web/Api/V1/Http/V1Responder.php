<?php

declare(strict_types=1);

namespace App\Web\Api\V1\Http;

use App\Core\Utils\Json;
use App\Core\Utils\NameMark;
use App\Web\Http\ContentDisposition;
use App\Web\Http\Request;
use App\Web\Http\Response;

/**
 * The only way a v1 endpoint answers, which keeps every v1 response in the shapes
 * docs/API.md "Response shape" fixes.
 *
 * A success is `{"data": …}`, a collection adds `page`, and an error is RFC 9457 problem
 * details. Every response carries `X-Request-Id`. `V1ControllerMustUseV1ResponderRule` holds
 * the v1 controllers to this class.
 */
final class V1Responder
{
    public const string REQUEST_ID_HEADER = 'X-Request-Id';

    /** Marks an answer replayed for an `Idempotency-Key` rather than produced again. */
    public const string REPLAYED_HEADER = 'Idempotent-Replayed';

    public static function data(Request $request, mixed $data, int $status = 200): Response
    {
        return self::encode($request, ['data' => $data], $status, 'application/json');
    }

    /**
     * A success whose action ran but runs worse than usual, with a sentence for each reason.
     *
     * @param list<string> $warnings
     */
    public static function dataWithWarnings(Request $request, mixed $data, array $warnings, int $status = 200): Response
    {
        return self::encode($request, ['data' => $data, 'warnings' => array_map(NameMark::plain(...), $warnings)], $status, 'application/json');
    }

    /** A success with no body, such as a `DELETE`. */
    public static function noContent(Request $request): Response
    {
        return new Response('', 204, [self::REQUEST_ID_HEADER => $request->requestId()]);
    }

    /**
     * A page of a list, with a sentence for each reason it lists less than it was asked for. A
     * page with none carries no `warnings`.
     *
     * @param list<mixed> $items
     * @param list<string> $warnings
     */
    public static function collection(Request $request, array $items, Page $page, array $warnings = []): Response
    {
        $body = ['data' => $items, 'page' => $page->toArray()];

        return self::encode($request, $warnings === [] ? $body : $body + ['warnings' => array_map(NameMark::plain(...), $warnings)], 200, 'application/json');
    }

    /** A JSON document served as it is, such as the OpenAPI description, with no `data` wrapper. */
    public static function document(Request $request, string $json): Response
    {
        return new Response($json, 200, [
            'Content-Type'          => 'application/json; charset=UTF-8',
            self::REQUEST_ID_HEADER => $request->requestId(),
        ]);
    }

    /**
     * An answer stored for an `Idempotency-Key`, sent again with this request's id and
     * `Idempotent-Replayed: true`.
     *
     * @param array<string, string> $headers
     */
    public static function replay(Request $request, int $status, array $headers, string $body): Response
    {
        return new Response($body, $status, $headers + [
            self::REQUEST_ID_HEADER => $request->requestId(),
            self::REPLAYED_HEADER   => 'true',
        ]);
    }

    /**
     * A file's bytes, whole or the one range `Range` names, offered under `$downloadName`.
     * A `HEAD` answers the headers alone. `$path` is one
     * {@see \App\Web\Services\Files\PlayableFileLocator} resolved.
     */
    public static function file(Request $request, string $path, string $contentType, string $downloadName): Response
    {
        $served = Response::serveFile($path, $contentType, 0, $request->getHeader('range'), resolved: true);
        $headers = $served->getHeaders() + [
            'Content-Disposition'   => ContentDisposition::attachment($downloadName),
            self::REQUEST_ID_HEADER => $request->requestId(),
        ];
        if ($request->isMethod('HEAD')) {
            return new Response('', $served->getStatusCode(), $headers);
        }
        $response = $served;
        foreach ($headers as $name => $value) {
            $response = $response->withHeader($name, $value);
        }

        return $response;
    }

    public static function problem(Request $request, Problem $problem): Response
    {
        $response = self::encode($request, $problem->toArray($request->requestId()), $problem->status(), 'application/problem+json');
        if ($problem->retryAfterSeconds > 0) {
            $response = $response->withHeader('Retry-After', (string) $problem->retryAfterSeconds);
        }

        return $response;
    }

    /**
     * A byte of a file name that is not UTF-8 is answered as U+FFFD, as docs/API.md "Paths are translated both ways" says.
     *
     * Every other character leaves as the body holds it, because a path, a file name, a folder name,
     * or a title may itself hold U+2061 or U+2062, the characters of a name's mark, and a caller that
     * sends such a path back must name the same file. Each resource writes the sentences Tabularr
     * wrote as plain words itself, as {@see NameMark::plain()} gives them.
     *
     * @param array<string, mixed> $body
     */
    private static function encode(Request $request, array $body, int $status, string $mediaType): Response
    {
        $json = Json::encodeDisplayValue($body);
        if ($json === null) {
            $failure = new Problem(ErrorCode::InternalError, 'The response could not be encoded as JSON.');
            $json = (string) Json::encodeValue($failure->toArray($request->requestId()));
            $status = $failure->status();
            $mediaType = 'application/problem+json';
        }

        return new Response($json, $status, [
            'Content-Type'           => $mediaType . '; charset=UTF-8',
            self::REQUEST_ID_HEADER  => $request->requestId(),
        ]);
    }
}
