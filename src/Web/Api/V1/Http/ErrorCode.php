<?php

declare(strict_types=1);

namespace App\Web\Api\V1\Http;

/**
 * Every `code` a v1 problem can carry, and the HTTP status each one answers with.
 *
 * A code is a stable value a client may branch on, so a case is never renamed once the API
 * is released. `api/openapi.yaml` lists the same values under `components.schemas.ErrorCode`,
 * and `OpenApiDocumentTest` fails when the two differ.
 */
enum ErrorCode: string
{
    case BadRequest = 'bad_request';
    case ValidationFailed = 'validation_failed';
    case TaskLaunchFailed = 'task_launch_failed';
    case Unauthenticated = 'unauthenticated';
    case Forbidden = 'forbidden';
    case CsrfFailed = 'csrf_failed';
    case NotFound = 'not_found';
    case MethodNotAllowed = 'method_not_allowed';
    case Conflict = 'conflict';
    case IdempotencyKeyInUse = 'idempotency_key_in_use';
    case ContentTooLarge = 'content_too_large';
    case IdempotencyKeyReused = 'idempotency_key_reused';
    case Throttled = 'throttled';
    case InternalError = 'internal_error';
    case AuthMisconfigured = 'auth_misconfigured';
    case Unavailable = 'unavailable';

    public function status(): int
    {
        return match ($this) {
            self::BadRequest, self::ValidationFailed, self::TaskLaunchFailed => 400,
            self::Unauthenticated => 401,
            self::Forbidden, self::CsrfFailed => 403,
            self::NotFound => 404,
            self::MethodNotAllowed => 405,
            self::Conflict, self::IdempotencyKeyInUse => 409,
            self::ContentTooLarge => 413,
            self::IdempotencyKeyReused => 422,
            self::Throttled => 429,
            self::InternalError => 500,
            self::AuthMisconfigured, self::Unavailable => 503,
        };
    }

    /** The status's reason phrase, which RFC 9457 asks for when `type` is `about:blank`. */
    public function title(): string
    {
        return match ($this->status()) {
            400 => 'Bad Request',
            401 => 'Unauthorized',
            403 => 'Forbidden',
            404 => 'Not Found',
            405 => 'Method Not Allowed',
            409 => 'Conflict',
            413 => 'Content Too Large',
            422 => 'Unprocessable Content',
            429 => 'Too Many Requests',
            500 => 'Internal Server Error',
            default => 'Service Unavailable',
        };
    }
}
