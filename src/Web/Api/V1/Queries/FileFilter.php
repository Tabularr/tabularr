<?php

declare(strict_types=1);

namespace App\Web\Api\V1\Queries;

/**
 * The filters `GET /api/v1/files` and a title's files take. A null field does not filter.
 */
final readonly class FileFilter
{
    public const string STATE_LIVE = 'live';

    public const string STATE_DELETED = 'deleted';

    public const string STATE_ALL = 'all';

    public const array STATES = [self::STATE_LIVE, self::STATE_DELETED, self::STATE_ALL];

    public function __construct(
        public string $state = self::STATE_LIVE,
        public ?int $libraryId = null,
        public ?int $titleId = null,
        public ?int $itemId = null,
        public ?string $extension = null,
    ) {}
}
