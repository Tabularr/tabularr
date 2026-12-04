<?php

declare(strict_types=1);

namespace App\Core\Process;

/**
 * The environment variables that hold a server and its children to their own pages.
 *
 * Each is a property of one process's job rather than of the installation, so it is no
 * setting: a preview shares its data root, and so its settings, with other servers.
 * `tools/preview-server.php` sets all three and the visual suite sets the first. No package,
 * installer, or service sets one, and an install that does has lost what the case names.
 */
enum ProcessSwitch: string
{
    /** No background runner starts, so no schedule, connection check, or folder watch runs. */
    case BackgroundRunner = 'APP_DISABLE_BACKGROUND_RUNNER';

    /** No job is queued or started, and no notification or script task check is sent out. */
    case Jobs = 'APP_DISABLE_JOBS';

    /** No HTTP request leaves, except to a stand-in service or for an icon from the two public catalogs. */
    case OutboundRequests = 'APP_DISABLE_OUTBOUND_REQUESTS';

    /**
     * Whether the variable switches its part off for this process.
     *
     * It is read fresh on every call, because a memoized answer on a long-lived object would
     * be state that outlives the request. `0` and `false` leave the part on, so a compose file
     * can spell either. `getenv()` reads it, since the name is upper case on every host.
     */
    public function isOff(): bool
    {
        $raw = strtolower(trim((string) getenv($this->value)));

        return $raw !== '' && $raw !== '0' && $raw !== 'false';
    }

    /** The sentence a refused launch, request, or start reports. */
    public function refusal(): string
    {
        return match ($this) {
            self::BackgroundRunner => 'Background runner disabled by ' . $this->value . '.',
            self::Jobs             => 'This server runs no jobs, because ' . $this->value . ' is set.',
            self::OutboundRequests => 'This server sends no requests, because ' . $this->value . ' is set.',
        };
    }
}
