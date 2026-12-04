<?php

declare(strict_types=1);

namespace App\MediaProcessing\Pipeline\Utils;

use App\Core\Database\PathScopeCondition;
use App\Core\Database\SqlFragment;

/**
 * The two halves of a query-mode path filter, which must travel together.
 *
 * `$where` is the predicate, and `$mediaFilesIndexHint` is the `INDEXED BY` clause the
 * consuming task interpolates directly after `FROM media_files mf`. The hint is a hard
 * constraint, valid only when the predicate carries at least one folder range for the
 * forced index to seek; see {@see PathScopeCondition::LIVE_SCOPE_INDEX_HINT}. The named
 * constructor encodes that, so a caller cannot pair a hint with a predicate that cannot
 * honor it.
 *
 * A value object. The named constructor builds it with `new`, which the
 * `NoNewOfInjectableClassRule` allowlist entry covers, in the same pattern as
 * {@see \App\ImageCache\ArtworkCacheEntry}.
 */
final class PathFilterClause
{
    private function __construct(
        public readonly SqlFragment $where,
        public readonly string $mediaFilesIndexHint,
    ) {}

    /** A filter with at least one folder range, which the forced index can seek. */
    public static function seekable(SqlFragment $where): self
    {
        return new self($where, PathScopeCondition::LIVE_SCOPE_INDEX_HINT);
    }
}
