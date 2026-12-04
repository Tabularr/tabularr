<?php

declare(strict_types=1);

/**
 * A child process that sends one GET to the URL in its first argument through Tabularr's own
 * HTTP client and prints the answer's `ok` and `error` as JSON.
 *
 * `ChildProcessesSendNoRequestTest` starts it the way a test starts any child, with the
 * environment the test process holds, so the child refuses the request exactly when the test
 * harness put `APP_DISABLE_OUTBOUND_REQUESTS` into that environment.
 */

use Tests\Support\Http\OneRequest;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

echo json_encode(OneRequest::send((string) ($argv[1] ?? ''))), "\n";
