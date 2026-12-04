<?php

declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Web\Presenters\InlineStatus;

/** Starts tracking the directory measurement whose launch returned this fragment. */
$jobId = Cast::toInt($jobId ?? 0);

echo InlineStatus::html('Measuring directory sizes.', attributes: [
    'data-on-mount' => 'storage.watch-measurement',
    'data-job-id' => (string) $jobId,
]);
