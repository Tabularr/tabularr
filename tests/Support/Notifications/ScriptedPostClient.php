<?php

declare(strict_types=1);

namespace Tests\Support\Notifications;

use App\Core\Http\HttpClient;
use App\Core\Http\OutboundDestinationPolicy;
use App\Core\Http\TlsVerificationPolicy;
use App\Core\Logging\LoggerInterface;

/**
 * An HttpClient whose {@see postEach()} answers from a script and records every round, so a
 * test reads which deliveries went out together and in what order.
 *
 * @phpstan-import-type HttpResponse from HttpClient
 */
final class ScriptedPostClient extends HttpClient
{
    /** @var list<array<int, array{url: string, headers: list<string>, body: string}>> each round's requests by delivery row id, in order */
    public array $rounds = [];

    /** @var \Closure(string $url, string $body): int the status each request is answered with */
    private \Closure $status;

    /** @param (\Closure(string, string): int)|null $status 204 for every request when null */
    public function __construct(LoggerInterface $logger, TlsVerificationPolicy $tls, OutboundDestinationPolicy $destinations, ?\Closure $status = null)
    {
        parent::__construct($logger, $tls, $destinations);
        $this->status = $status ?? static fn(): int => 204;
    }

    /** @param \Closure(string, string): int $status */
    public function answerWith(\Closure $status): void
    {
        $this->status = $status;
    }

    public function postEach(#[\SensitiveParameter] array $requests, array $options = []): array
    {
        $this->rounds[] = $requests;
        $responses = [];
        foreach ($requests as $key => $request) {
            $status = ($this->status)($request['url'], $request['body']);
            $responses[$key] = [
                'ok'           => $status > 0 && $status < 400,
                'status'       => $status,
                'body'         => '',
                'error'        => $status === 0 ? 'Connection refused' : null,
                'errno'        => $status === 0 ? 7 : 0,
                'content_type' => '',
                'headers'      => [],
                'duration_ms'  => 3,
            ];
        }

        return $responses;
    }

    /**
     * The delivery row id of every request in every round, which the sender keys each
     * request by.
     *
     * @return list<list<int>>
     */
    public function deliveryIdsByRound(): array
    {
        return array_map(static fn(array $round): array => array_keys($round), $this->rounds);
    }

    /**
     * The `webhook-id` of every request in every round.
     *
     * @return list<list<string>>
     */
    public function messageIdsByRound(): array
    {
        return array_map(static fn(array $round): array => array_values(array_map(static function (array $request): string {
            foreach ($request['headers'] as $header) {
                if (str_starts_with($header, 'webhook-id: ')) {
                    return substr($header, 12);
                }
            }

            return '';
        }, $round)), $this->rounds);
    }
}
