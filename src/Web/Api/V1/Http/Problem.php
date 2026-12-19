<?php

declare(strict_types=1);

namespace App\Web\Api\V1\Http;

use App\Core\Utils\NameMark;

/**
 * A v1 error as a value, answered as RFC 9457 problem details by {@see V1Responder::problem()}.
 *
 * `type` is `about:blank`, so `title` is the status's reason phrase, and the stable `code`
 * is what a client branches on. See docs/API.md "Response shape".
 */
final readonly class Problem
{
    /**
     * @param list<FieldError> $errors
     * @param int $retryAfterSeconds Sent as `Retry-After` when above zero.
     */
    public function __construct(
        public ErrorCode $code,
        public string $detail,
        public array $errors = [],
        public int $retryAfterSeconds = 0,
    ) {}

    /** A `validation_failed` problem for one field. */
    public static function invalidField(string $field, string $code, string $message): self
    {
        return new self(ErrorCode::ValidationFailed, $message, [new FieldError($field, $code, $message)]);
    }

    public function status(): int
    {
        return $this->code->status();
    }

    /** @return array<string, mixed> */
    public function toArray(string $requestId): array
    {
        $body = [
            'type'      => 'about:blank',
            'title'     => $this->code->title(),
            'status'    => $this->status(),
            'code'      => $this->code->value,
            'detail'    => NameMark::plain($this->detail),
            'requestId' => $requestId,
        ];
        if ($this->errors !== []) {
            $body['errors'] = array_map(static fn(FieldError $error): array => $error->toArray(), $this->errors);
        }

        return $body;
    }
}
