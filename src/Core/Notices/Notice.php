<?php

declare(strict_types=1);

namespace App\Core\Notices;

use App\Core\Utils\RowCast;

/**
 * One `notices` row, keyed on its key without the kind's prefix.
 *
 * A dismissal has {@see self::$dismissedAt} and no {@see self::$raisedAt}. An owed refresh
 * has {@see self::$raisedAt}, and {@see self::$dismissedAt} once the user dismisses it.
 * {@see self::$fingerprint} is the occurrence a health check compares, or a help tip's version.
 */
final readonly class Notice
{
    public function __construct(
        public NoticeKind $kind,
        public string $key,
        public string $fingerprint,
        public ?string $payloadJson,
        public ?string $raisedAt,
        public ?string $dismissedAt,
    ) {}

    /**
     * @param array<string, mixed> $row a raw SQLite associative row whose key starts with the kind's prefix
     */
    public static function fromRow(array $row, NoticeKind $kind): self
    {
        return new self(
            kind       : $kind,
            key        : substr(RowCast::string($row['notice_key'] ?? null), strlen($kind->prefix())),
            fingerprint: RowCast::string($row['fingerprint'] ?? null),
            payloadJson: RowCast::nullableString($row['payload_json'] ?? null),
            raisedAt   : RowCast::nullableString($row['raised_at'] ?? null),
            dismissedAt: RowCast::nullableString($row['dismissed_at'] ?? null),
        );
    }
}
