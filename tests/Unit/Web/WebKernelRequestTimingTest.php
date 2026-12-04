<?php

declare(strict_types=1);

namespace Tests\Unit\Web;

use PHPUnit\Framework\TestCase;

/**
 * The slow request line names the status the request was answered with. Every call that logs a
 * request's timing passes the status of the response it returns, so a routed 500 is never
 * logged as 200.
 */
final class WebKernelRequestTimingTest extends TestCase
{
    public function testEveryTimedRequestLogsTheStatusOfItsResponse(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3) . '/src/Web/WebKernel.php');
        preg_match_all('/->logRequestTiming\(\$container, \$reqStart, \$request, ([^;]+)\);/', $source, $calls);

        self::assertNotEmpty($calls[1]);
        foreach ($calls[1] as $status) {
            self::assertMatchesRegularExpression('/^\$\w+->getStatusCode\(\)$/', $status, 'A timing line passes its response\'s status, not ' . $status);
        }
        self::assertSame(substr_count($source, '->logRequestTiming('), count($calls[1]), 'Every call has the shape this test reads.');
    }
}
