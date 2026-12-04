<?php

declare(strict_types=1);

// The worker whose ParaTest token is WATCHDOG_FIXTURE_STALL_TOKEN stalls before its first test for
// two minutes, as the startup hang does. It first marks in WATCHDOG_FIXTURE_READY_DIR that it
// stalls. ParaTest's own process loads this file too, and only a worker has a TEST_TOKEN.
$token = getenv('TEST_TOKEN');
if (is_string($token) && $token !== '' && getenv('WATCHDOG_FIXTURE_STALL_TOKEN') === $token) {
    $ready = getenv('WATCHDOG_FIXTURE_READY_DIR');
    if (is_string($ready) && $ready !== '') {
        touch($ready . '/worker_' . $token . '.stalled');
    }
    $end = time() + 120;
    while (time() < $end) {
        sleep(1);
    }
}
