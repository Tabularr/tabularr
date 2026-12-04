<?php

declare(strict_types=1);

namespace App\Web\Api\V1\Idempotency;

use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;

/** A key an earlier request took: the fingerprint it was sent with, and its answer once it has one. */
final readonly class IdempotencyRecord
{
    /** @param array<string, string> $headers */
    public function __construct(
        public string $fingerprint,
        public ?int $status,
        public array $headers,
        public string $body,
    ) {}

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        $headers = [];
        $decoded = Json::decodeValue(RowCast::string($row['headers_json'] ?? ''), $jsonError);
        if (is_array($decoded)) {
            foreach ($decoded as $name => $value) {
                $headers[(string) $name] = Cast::toString($value);
            }
        }

        return new self(
            RowCast::string($row['fingerprint'] ?? ''),
            ($row['status'] ?? null) === null ? null : RowCast::int($row['status']),
            $headers,
            RowCast::string($row['body'] ?? ''),
        );
    }

    /** Whether the earlier request has answered, so its answer can be replayed. */
    public function isAnswered(): bool
    {
        return $this->status !== null;
    }
}
