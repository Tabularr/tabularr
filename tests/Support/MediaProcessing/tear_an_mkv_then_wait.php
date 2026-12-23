<?php

declare(strict_types=1);

// Starts an edit of an MKV through the header keeper, takes its tracks out as mkvpropedit does before it writes
// them again, says so with a marker file, and waits to be killed there.
// Arguments: the video, the folder of the kept headers, and the marker file.

use App\Core\Models\Result;
use Tests\Support\MatroskaBytes;
use Tests\Support\MatroskaHeaderKeeperFactory;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

$given = array_map(static fn(mixed $argument): string => is_string($argument) ? $argument : '', is_array($_SERVER['argv'] ?? null) ? array_values($_SERVER['argv']) : []);
[$video, $keptIn, $marker] = [$given[1] ?? '', $given[2] ?? '', $given[3] ?? ''];

$edited = MatroskaHeaderKeeperFactory::create(keptIn: $keptIn)->edit($video, static function () use ($video, $marker): Result {
    $bytes = (string) file_get_contents($video);
    file_put_contents($video, substr_replace($bytes, "\xEC", (int) strpos($bytes, MatroskaBytes::TRACKS), 1));
    file_put_contents($marker, 'torn');
    sleep(60);

    return Result::success();
});
exit($edited->isSuccess() ? 0 : 1);
