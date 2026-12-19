<?php

declare(strict_types=1);

namespace App\Web\Api\V1\Http;

use App\Core\Utils\NameMark;

/**
 * One invalid field in a v1 request. `field` is a JSON Pointer into the body, such as
 * `/targetPaths`, or the name of a query parameter, such as `limit`.
 */
final readonly class FieldError
{
    public function __construct(
        public string $field,
        public string $code,
        public string $message,
    ) {}

    /** The JSON Pointer of RFC 6901 to a member of the body, given the names on the way to it. */
    public static function pointer(string|int ...$names): string
    {
        return implode('', array_map(
            static fn(string|int $name): string => '/' . str_replace(['~', '/'], ['~0', '~1'], (string) $name),
            $names,
        ));
    }

    /** @return array{field: string, code: string, message: string} */
    public function toArray(): array
    {
        return ['field' => $this->field, 'code' => $this->code, 'message' => NameMark::plain($this->message)];
    }
}
