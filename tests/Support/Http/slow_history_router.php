<?php

declare(strict_types=1);

/**
 * A `php -S` router that stands in for a media manager's `/history/since`, for
 * {@see \Tests\Integration\Connections\Servarr\ServarrHistoryFeedTimeLimitTest}.
 *
 * Under `/slow/` it begins a 200 answer at once and sends its last byte 3 seconds later. Under
 * `/late/` it sends nothing for 3 seconds and then the whole answer, as Sonarr 4 does, which
 * began a day of 100,349 records after 75 seconds on the lab's guest. Under `/error/` it answers
 * 500 at once. The path ends in `/history/since`, so the router reads the answer it is to give
 * from the part of the address before it.
 */

$uri = $_SERVER['REQUEST_URI'] ?? '';
$uri = is_string($uri) ? $uri : '';
if (str_contains($uri, '/error/')) {
    http_response_code(500);
    echo 'error';

    return;
}
if (str_contains($uri, '/late/')) {
    sleep(3);
}
header('Content-Type: application/json');
echo '[{"id":1,"eventType":"grabbed","date":"2026-11-21T07:20:05Z","sourceTitle":"Show.S01E01"}';
flush();
sleep(3);
echo ']';
