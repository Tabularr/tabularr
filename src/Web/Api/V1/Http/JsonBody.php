<?php

declare(strict_types=1);

namespace App\Web\Api\V1\Http;

use App\Web\Http\Request;

/**
 * The JSON object a v1 write sends, with every field it names checked against the fields
 * the operation accepts.
 *
 * An unknown field is refused rather than ignored, so a typo such as `targetPath` is
 * reported instead of running the task over its whole scope. See docs/API.md "Names and
 * values". A `PATCH` body is a JSON Merge Patch, sent as
 * `application/merge-patch+json` or as `application/json`.
 */
final class JsonBody
{
    public const string MERGE_PATCH = 'application/merge-patch+json';

    /**
     * @param list<string> $accepted
     * @return array<string, mixed>|Problem
     */
    public static function fromRequest(Request $request, array $accepted): array|Problem
    {
        $mediaType = Request::mediaType((string) $request->getHeader('Content-Type', ''));
        if ($request->getMethod() === 'PATCH' && $mediaType !== 'application/json' && $mediaType !== self::MERGE_PATCH) {
            return new Problem(ErrorCode::BadRequest, 'The body is a JSON Merge Patch sent as ' . self::MERGE_PATCH . '.');
        }
        if ($request->getMethod() !== 'PATCH' && $mediaType !== 'application/json') {
            return new Problem(ErrorCode::BadRequest, 'The body is a JSON object sent as application/json.');
        }
        $body = $request->getBodyParams();
        if ($request->hasUnreadableJsonBody() || ($body !== [] && array_is_list($body))) {
            return new Problem(ErrorCode::BadRequest, 'The body is not a JSON object.');
        }

        $errors = [];
        foreach (array_keys($body) as $field) {
            if (!in_array((string) $field, $accepted, true)) {
                $errors[] = new FieldError(FieldError::pointer($field), 'unknown_field', sprintf('%s is not a field this operation takes.', $field));
            }
        }
        if ($errors !== []) {
            $takes = $accepted === [] ? 'This operation takes no body.' : sprintf('The body takes %s.', implode(', ', $accepted));

            return new Problem(ErrorCode::ValidationFailed, $takes, $errors);
        }

        return $body;
    }

    /**
     * The body of an operation whose fields are all optional, where a request with no body reads
     * as an empty object, whatever `Content-Type` it names.
     *
     * @param list<string> $accepted
     * @return array<string, mixed>|Problem
     */
    public static function optionalFromRequest(Request $request, array $accepted): array|Problem
    {
        if ($request->bodyBytes() === 0 && $request->getBodyParams() === []) {
            return [];
        }

        return self::fromRequest($request, $accepted);
    }

    /**
     * The problem that refuses the body of an operation that takes none, or null when the request
     * sends none or an empty object. A caller that puts a filter in the body of a `GET` is told,
     * rather than answered as if it had sent none.
     */
    public static function refuseAny(Request $request): ?Problem
    {
        if ($request->hasUnreadableJsonBody()) {
            return new Problem(ErrorCode::BadRequest, 'This operation takes no body.');
        }
        $errors = array_map(
            static fn(int|string $field): FieldError => new FieldError(FieldError::pointer($field), 'unknown_field', sprintf('%s is not a field this operation takes.', $field)),
            array_keys($request->getBodyParams()),
        );

        return $errors === [] ? null : new Problem(ErrorCode::ValidationFailed, 'This operation takes no body.', $errors);
    }
}
