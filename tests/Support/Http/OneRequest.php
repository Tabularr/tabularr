<?php

declare(strict_types=1);

namespace Tests\Support\Http;

use App\Config\Config;
use App\Core\Http\HttpClient;
use App\Core\Http\OutboundDestinationPolicy;
use App\Core\Http\TlsVerificationPolicy;
use App\Core\Net\PortHolder;
use App\Core\Net\ThisMachineNames;
use App\Core\Utils\SystemMonotonicClock;
use Tests\Support\Logging\SpyLogger;

/**
 * Sends one GET through Tabularr's own {@see HttpClient}, built without a data root, for
 * `send_one_request.php`, the child process `ChildProcessesSendNoRequestTest` starts.
 *
 * The client's two policies read only the certificate setting and the app's port, which the
 * stand-in `Config` answers, so the child needs no container. Whether the request leaves is the
 * client's own decision, which reads the outbound request switch in the child's environment.
 */
final class OneRequest
{
    private function __construct() {}

    /** @return array{ok: bool, error: string|null} */
    public static function send(string $url): array
    {
        $config = new class extends Config {
            public function __construct() {}

            public function getSecurityCertificateValidation(): string
            {
                return TlsVerificationPolicy::ENABLED;
            }

            public function fileSettingInt(string $key): int
            {
                return 0;
            }
        };
        $client = new HttpClient(
            new SpyLogger(),
            new TlsVerificationPolicy($config),
            new OutboundDestinationPolicy($config, new ThisMachineNames(new SystemMonotonicClock(), static fn(): array => []), new PortHolder(null)),
        );
        $answer = $client->get($url, [], ['connect_timeout' => 2, 'timeout' => 1, 'log_failure' => false]);

        return ['ok' => $answer['ok'], 'error' => $answer['error']];
    }
}
