<?php

declare(strict_types=1);

namespace Tests\Support\Tasks;

use App\MediaProcessing\Pipeline\Utils\QueryPathFilter;
use App\Tasks\Facts\LiveFileQuery;
use Tests\Support\RunOptionsFactory;

/** Builds the search query service a query-mode finder takes, over the given run options. */
final class LiveFileQueryFactory
{
    /** @param array<string, mixed> $runOptions */
    public static function create(array $runOptions = []): LiveFileQuery
    {
        return new LiveFileQuery(RunOptionsFactory::with($runOptions), new QueryPathFilter());
    }
}
