<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Http;

use App\Connections\Registry\ConnectionHttp;
use App\Core\Http\HttpClient;
use PHPUnit\Framework\TestCase;
use SensitiveParameterValue;
use Tests\Support\Http\BuildsDestinationPolicy;
use Tests\Support\Http\ScriptedTlsPolicy;
use Tests\Support\Logging\BacktraceLogger;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Outbound\SendsRequestsOnlyToItsOwnListeners;

/**
 * Pins that a POST body, which carries TheTVDB's key at its login, never shows in a stack frame.
 *
 * The logger records the backtrace at the line a failed JSON encode logs, which runs under
 * every frame the body passes through, so a frame missing its attribute shows the key.
 */
final class HttpClientSensitiveBodyTest extends TestCase
{
    use SendsRequestsOnlyToItsOwnListeners;
    use BuildsDestinationPolicy;

    private const string SECRET = 'sensitive-body-secret-0123456789';

    /** Each frame the body passes through, and the position of the body among its arguments. */
    private const array BODY_FRAMES = [
        HttpClient::class . '::buildHandle' => 3,
        HttpClient::class . '::request' => 3,
        HttpClient::class . '::post' => 2,
        ConnectionHttp::class . '::testPost' => 2,
    ];

    public function testNoFrameUnderATestPostHoldsTheBody(): void
    {
        $logger = new BacktraceLogger();
        $http = new ConnectionHttp(new HttpClient($logger, new ScriptedTlsPolicy(true), self::destinationPolicy()), new SpyLogger());

        $sent = $http->testPost('https://provider.test/login', ['Accept: application/json'], ['apikey' => self::SECRET, 'unencodable' => NAN], []);

        self::assertTrue($sent->isSuccess());
        self::assertFalse($sent->getValue()['ok'], 'The body that cannot be encoded is never sent.');
        $seen = [];
        foreach ($logger->frames as $frame) {
            $name = ($frame['class'] ?? '') . '::' . $frame['function'];
            $args = $frame['args'] ?? [];
            self::assertFalse(self::holdsSecret($args), $name . ' holds the body in its arguments.');
            if (isset(self::BODY_FRAMES[$name])) {
                self::assertInstanceOf(SensitiveParameterValue::class, $args[self::BODY_FRAMES[$name]] ?? null, $name . ' does not mark its body.');
                $seen[] = $name;
            }
        }
        self::assertEqualsCanonicalizing(array_keys(self::BODY_FRAMES), $seen, 'The log line ran under every frame the body passes through.');
    }

    private static function holdsSecret(mixed $value): bool
    {
        if (is_string($value)) {
            return str_contains($value, self::SECRET);
        }
        if (is_array($value)) {
            foreach ($value as $item) {
                if (self::holdsSecret($item)) {
                    return true;
                }
            }
        }

        return false;
    }
}
