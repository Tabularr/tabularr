<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Core\Lifecycle\LaunchId;
use App\Web\Http\Response;

/**
 * The one shape of `/api/health`, for the router, the migration gate and the kernel's refusals
 * before the container exists.
 *
 * The status code is the verdict an uptime monitor reads. It is 200 while the app serves
 * requests or runs a migration that ends by itself, and 503 while it waits for a person. The
 * body says why in `status` and `storage`, and `service` names the app, so a probe that must
 * tell the app's 503 from a reverse proxy's reads the body as well.
 */
final class HealthResponse
{
    /** What `service` says, and what a probe matches to know the answer came from this app. */
    public const string SERVICE = 'tabularr';

    /**
     * `$storage` is null when the answer comes before the boot probe has run, and the key is
     * then left out rather than claiming a verdict nobody reached.
     */
    public static function build(string $status, bool $waitsForAPerson, ?string $storage): Response
    {
        $body = [
            'ok'      => !$waitsForAPerson,
            'service' => self::SERVICE,
            'status'  => $status,
        ];
        if ($storage !== null) {
            $body['storage'] = $storage;
        }
        $body['time'] = date(DATE_ATOM);
        // Which launch of the server answered. The restart overlay compares this against the
        // id the page was served with and reloads when they differ, which is what lets it
        // notice a restart it never caught the app down for. It is empty when nothing is
        // supervising, and the overlay then falls back to its down-then-up rule.
        $body['launch'] = LaunchId::current();

        return Response::json($body, $waitsForAPerson ? 503 : 200)
            ->withHeader('Cache-Control', 'no-store');
    }
}
